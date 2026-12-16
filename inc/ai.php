<?php
// AI accountant agent: OpenAI chat completions with tool calling.
require_once __DIR__ . '/whatsapp.php';

$AGENT_CTX = ['receipt' => null, 'actions' => []];

function openai_call($path, $payload, $multipart = false) {
    $key = setting('openai_key');
    if (!$key) throw new AccountingError('OpenAI API key not set. Admin → Settings.');
    $ch = curl_init('https://api.openai.com/v1/' . $path);
    $headers = ['Authorization: Bearer ' . $key];
    if (!$multipart) { $headers[] = 'Content-Type: application/json'; $payload = json_encode($payload); }
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90,
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err) throw new AccountingError("OpenAI connection error: $err");
    $j = json_decode($res, true);
    if ($code >= 400) throw new AccountingError('OpenAI error: ' . ($j['error']['message'] ?? "HTTP $code"));
    return $j;
}

function transcribe_audio($tmp_path, $filename) {
    $j = openai_call('audio/transcriptions', [
        'file' => new CURLFile($tmp_path, null, $filename),
        'model' => 'whisper-1',
        'prompt' => 'Urdu, Roman Urdu, Punjabi or English accounting voice note. Names, rupees, lakh, hazar, cash, bank, udhaar.',
    ], true);
    return trim($j['text'] ?? '');
}

// ---------- Tool definitions ----------
function agent_tools() {
    $item_sale = ['type' => 'object', 'properties' => [
        'item' => ['type' => 'string', 'description' => 'Item name'],
        'qty' => ['type' => 'number'],
        'price' => ['type' => 'number', 'description' => 'Unit sale price in PKR'],
    ], 'required' => ['item', 'qty', 'price']];
    $item_buy = ['type' => 'object', 'properties' => [
        'item' => ['type' => 'string'], 'qty' => ['type' => 'number'],
        'cost' => ['type' => 'number', 'description' => 'Unit purchase cost'],
        'sale_price' => ['type' => 'number', 'description' => 'Optional selling price per unit'],
    ], 'required' => ['item', 'qty', 'cost']];
    $f = function ($name, $desc, $props, $req) {
        return ['type' => 'function', 'function' => ['name' => $name, 'description' => $desc,
            'parameters' => ['type' => 'object', 'properties' => (object)$props, 'required' => $req]]];
    };
    return [
        $f('record_sale', 'Record a sale and create an invoice. Stock is reduced automatically. Only call when payment method is known (cash, bank with account name, or credit).', [
            'customer' => ['type' => 'string'], 'phone' => ['type' => 'string', 'description' => 'Customer WhatsApp number if given'],
            'items' => ['type' => 'array', 'items' => $item_sale],
            'payment_method' => ['type' => 'string', 'enum' => ['cash', 'bank', 'credit']],
            'bank_account' => ['type' => 'string', 'description' => 'Required if payment_method is bank'],
            'due_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD for credit sales'],
            'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, default today'],
        ], ['customer', 'items', 'payment_method']),
        $f('receive_payment', 'Customer paid money against their balance.', [
            'customer' => ['type' => 'string'], 'amount' => ['type' => 'number'],
            'account' => ['type' => 'string', 'description' => 'cash or bank account name'],
            'date' => ['type' => 'string'],
        ], ['customer', 'amount', 'account']),
        $f('record_expense', 'Record a business expense (rent, electricity, fuel, ink, salary, etc.). Use category "Owner drawings" for personal withdrawals.', [
            'category' => ['type' => 'string'], 'amount' => ['type' => 'number'],
            'account' => ['type' => 'string', 'description' => 'cash or bank account name'],
            'vendor' => ['type' => 'string'], 'note' => ['type' => 'string'], 'date' => ['type' => 'string'],
        ], ['category', 'amount', 'account']),
        $f('record_purchase', 'Stock bought from a supplier (stock in). Increases inventory.', [
            'supplier' => ['type' => 'string'], 'items' => ['type' => 'array', 'items' => $item_buy],
            'payment_method' => ['type' => 'string', 'enum' => ['cash', 'bank', 'credit']],
            'account' => ['type' => 'string', 'description' => 'Required if cash/bank'],
            'date' => ['type' => 'string'],
        ], ['supplier', 'items', 'payment_method']),
        $f('pay_supplier', 'Pay money to a supplier against payables.', [
            'supplier' => ['type' => 'string'], 'amount' => ['type' => 'number'],
            'account' => ['type' => 'string'], 'date' => ['type' => 'string'],
        ], ['supplier', 'amount', 'account']),
        $f('transfer_funds', 'Move money between own cash/bank accounts.', [
            'from' => ['type' => 'string'], 'to' => ['type' => 'string'], 'amount' => ['type' => 'number'],
        ], ['from', 'to', 'amount']),
        $f('add_bank_account', 'Add a new bank or cash account, any country/currency.', [
            'name' => ['type' => 'string', 'description' => 'Short name, e.g. "Meezan Bank"'],
            'bank_name' => ['type' => 'string'], 'country' => ['type' => 'string'],
            'currency' => ['type' => 'string'], 'opening_balance' => ['type' => 'number'],
        ], ['name']),
        $f('save_customer_phone', 'Save or update a customer WhatsApp number.', [
            'customer' => ['type' => 'string'], 'phone' => ['type' => 'string'],
        ], ['customer', 'phone']),
        $f('send_invoice_whatsapp', 'Send an invoice to the customer on WhatsApp.', [
            'invoice_no' => ['type' => 'string', 'description' => 'e.g. INV-1002'],
        ], ['invoice_no']),
        $f('get_report', 'Look up numbers to answer questions.', [
            'type' => ['type' => 'string', 'enum' => ['financial_position', 'customer_balance', 'supplier_balance', 'stock', 'due_invoices', 'bank_balances', 'recent_entries', 'sales_summary', 'expense_summary']],
            'name' => ['type' => 'string', 'description' => 'Customer/supplier/item name when relevant'],
            'days' => ['type' => 'integer', 'description' => 'Look-back period for summaries, default 30'],
        ], ['type']),
        $f('audit_books', 'Review entries in a period and return items that look unusual (price below cost or far from normal, duplicates, big expenses). Use when asked to audit/check accounts.', [
            'from_date' => ['type' => 'string'], 'to_date' => ['type' => 'string'],
        ], []),
        $f('void_entry', 'Reverse (void) a journal entry. ONLY call after the user has explicitly confirmed which entry to void.', [
            'entry_id' => ['type' => 'integer'], 'reason' => ['type' => 'string'],
        ], ['entry_id', 'reason']),
    ];
}

// ---------- Tool execution ----------
function agent_exec($name, $a) {
    global $AGENT_CTX;
    $v = 'ai';
    switch ($name) {
        case 'record_sale':
            $items = array_map(fn($i) => ['item' => $i['item'], 'qty' => $i['qty'], 'price' => $i['price']], $a['items'] ?? []);
            $r = create_sale($a['customer'], $items, $a['payment_method'], $a['bank_account'] ?? '', $a['due_date'] ?? null, $a['date'] ?? null, $a['phone'] ?? null, $v);
            $AGENT_CTX['actions'][] = ['type' => 'invoice', 'id' => $r['invoice_id'], 'no' => $r['invoice_no'], 'customer' => $r['customer'], 'total' => $r['total'], 'method' => $r['method']];
            return $r;
        case 'receive_payment':
            $r = receive_payment($a['customer'], $a['amount'], $a['account'] ?? 'cash', $a['date'] ?? null, $v);
            $AGENT_CTX['actions'][] = ['type' => 'entry', 'label' => "Payment in · {$r['customer']}", 'amount' => $r['amount'], 'sub' => $r['account']];
            return $r;
        case 'record_expense':
            $r = record_expense($a['category'], $a['amount'], $a['account'] ?? 'cash', $a['vendor'] ?? '', $a['note'] ?? '', $a['date'] ?? null, $AGENT_CTX['receipt'], $v);
            $AGENT_CTX['receipt'] = null;
            $AGENT_CTX['actions'][] = ['type' => 'entry', 'label' => "Expense · {$r['category']}", 'amount' => $r['amount'], 'sub' => $r['paid_from']];
            return $r;
        case 'record_purchase':
            $r = record_purchase($a['supplier'] ?? '', $a['items'] ?? [], $a['payment_method'] ?? 'credit', $a['account'] ?? '', $a['date'] ?? null, $v);
            $AGENT_CTX['actions'][] = ['type' => 'entry', 'label' => "Stock in · {$r['supplier']}", 'amount' => $r['total'], 'sub' => implode(', ', $r['items'])];
            return $r;
        case 'pay_supplier':
            $r = pay_supplier($a['supplier'], $a['amount'], $a['account'] ?? 'cash', $a['date'] ?? null, $v);
            $AGENT_CTX['actions'][] = ['type' => 'entry', 'label' => "Paid · {$r['supplier']}", 'amount' => $r['amount'], 'sub' => $r['account']];
            return $r;
        case 'transfer_funds':
            $r = transfer_funds($a['from'], $a['to'], $a['amount'], null, $v);
            $AGENT_CTX['actions'][] = ['type' => 'entry', 'label' => "Transfer", 'amount' => $r['amount'], 'sub' => "{$r['from']} → {$r['to']}"];
            return $r;
        case 'add_bank_account':
            return add_bank_account($a['name'], $a['bank_name'] ?? '', $a['country'] ?? 'Pakistan', $a['currency'] ?? 'PKR', '', $a['opening_balance'] ?? 0, $v);
        case 'save_customer_phone':
            $id = find_or_create_customer($a['customer']);
            db()->prepare("UPDATE ca_customers SET phone = ? WHERE id = ?")->execute([$a['phone'], $id]);
            audit('customer', "Saved phone for {$a['customer']}", $v);
            return ['ok' => true];
        case 'send_invoice_whatsapp':
            $r = send_invoice_whatsapp($a['invoice_no'], $v);
            $AGENT_CTX['actions'][] = ['type' => 'whatsapp', 'no' => $r['invoice_no'], 'to' => $r['to'], 'sent' => $r['sent'], 'link' => $r['link']];
            return $r;
        case 'get_report':
            return agent_report($a['type'], $a['name'] ?? '', (int)($a['days'] ?? 30));
        case 'audit_books':
            return agent_audit($a['from_date'] ?? date('Y-m-01'), $a['to_date'] ?? today());
        case 'void_entry':
            return void_entry((int)$a['entry_id'], $a['reason'] ?? '', $v);
    }
    throw new AccountingError("Unknown tool $name");
}

function agent_report($type, $name, $days) {
    $since = date('Y-m-d', strtotime("-$days days"));
    switch ($type) {
        case 'financial_position':
            return financial_position();
        case 'customer_balance':
            $s = db()->prepare("SELECT id, name, phone FROM ca_customers WHERE name LIKE ? LIMIT 10");
            $s->execute(["%$name%"]);
            $out = [];
            foreach ($s->fetchAll() as $c) {
                $inv = db()->prepare("SELECT invoice_no, total, paid, due_date, status FROM ca_invoices WHERE customer_id = ? AND status IN ('unpaid','partial') ORDER BY invoice_date");
                $inv->execute([$c['id']]);
                $out[] = ['customer' => $c['name'], 'phone' => $c['phone'], 'balance_due' => customer_balance($c['id']), 'open_invoices' => $inv->fetchAll()];
            }
            return $out ?: ['note' => 'No customer found'];
        case 'supplier_balance':
            $s = db()->prepare("SELECT id, name FROM ca_suppliers WHERE name LIKE ? LIMIT 10");
            $s->execute(["%$name%"]);
            return array_map(fn($x) => ['supplier' => $x['name'], 'payable' => supplier_balance($x['id'])], $s->fetchAll()) ?: ['note' => 'No supplier found'];
        case 'stock':
            $s = db()->prepare("SELECT name, qty, cost_price, sale_price, low_stock_at FROM ca_items WHERE active = 1 AND name LIKE ? ORDER BY name LIMIT 100");
            $s->execute(["%$name%"]);
            return $s->fetchAll();
        case 'due_invoices':
            return db()->query("SELECT i.invoice_no, c.name customer, i.total, i.paid, i.total - i.paid balance, i.due_date FROM ca_invoices i JOIN ca_customers c ON c.id = i.customer_id
                WHERE i.status IN ('unpaid','partial') ORDER BY i.due_date LIMIT 50")->fetchAll();
        case 'bank_balances':
            return array_map(fn($b) => ['account' => $b['name'], 'currency' => $b['currency'], 'balance' => account_balance($b['id'])], bank_accounts());
        case 'recent_entries':
            $s = db()->prepare("SELECT id, entry_date, memo, source, voided FROM ca_journal_entries WHERE entry_date >= ? ORDER BY id DESC LIMIT 40");
            $s->execute([$since]);
            return $s->fetchAll();
        case 'sales_summary':
            $s = db()->prepare("SELECT ii.description item, SUM(ii.qty) qty, SUM(ii.qty * ii.price) amount FROM ca_invoice_items ii JOIN ca_invoices i ON i.id = ii.invoice_id
                WHERE i.status <> 'void' AND i.invoice_date >= ? GROUP BY ii.description ORDER BY amount DESC");
            $s->execute([$since]);
            return ['since' => $since, 'by_item' => $s->fetchAll()];
        case 'expense_summary':
            $s = db()->prepare("SELECT category, SUM(amount) amount, COUNT(*) n FROM ca_expenses WHERE voided = 0 AND expense_date >= ? GROUP BY category ORDER BY amount DESC");
            $s->execute([$since]);
            return ['since' => $since, 'by_category' => $s->fetchAll()];
    }
    return ['error' => 'Unknown report'];
}

// Rule-based checks; the model then explains them in plain language.
function agent_audit($from, $to) {
    $flags = [];
    $s = db()->prepare("SELECT i.invoice_no, i.invoice_date, ii.description, ii.qty, ii.price, ii.cost, ii.item_id FROM ca_invoice_items ii JOIN ca_invoices i ON i.id = ii.invoice_id
        WHERE i.status <> 'void' AND i.invoice_date BETWEEN ? AND ?");
    $s->execute([$from, $to]);
    $lines = $s->fetchAll();
    $avg = [];
    foreach (db()->query("SELECT ii.item_id, AVG(ii.price) p, COUNT(*) n FROM ca_invoice_items ii JOIN ca_invoices i ON i.id = ii.invoice_id WHERE i.status <> 'void' GROUP BY ii.item_id") as $r) $avg[$r['item_id']] = $r;
    foreach ($lines as $l) {
        if ($l['cost'] > 0 && $l['price'] < $l['cost']) $flags[] = "{$l['invoice_no']} ({$l['invoice_date']}): {$l['description']} sold at {$l['price']} below cost {$l['cost']}";
        $a = $avg[$l['item_id']] ?? null;
        if ($a && $a['n'] >= 3 && abs($l['price'] - $a['p']) / max($a['p'], 1) > 0.4)
            $flags[] = "{$l['invoice_no']}: {$l['description']} price {$l['price']} is far from usual " . round($a['p']);
    }
    $s = db()->prepare("SELECT e.entry_date, SUM(l.debit) amt, COUNT(*) c, GROUP_CONCAT(e.id) ids, MIN(e.memo) memo FROM ca_journal_entries e JOIN ca_journal_lines l ON l.entry_id = e.id
        WHERE e.voided = 0 AND e.reverses_id IS NULL AND e.entry_date BETWEEN ? AND ? GROUP BY e.id");
    $s->execute([$from, $to]);
    $seen = [];
    $entries = $s->fetchAll();
    foreach ($entries as $e) {
        $k = $e['entry_date'] . '|' . $e['amt'] . '|' . preg_replace('/INV-\d+/', '', $e['memo']);
        if (isset($seen[$k])) $flags[] = "Possible duplicate: entries #{$seen[$k]} and #{$e['ids']} on {$e['entry_date']} ({$e['memo']}, {$e['amt']})";
        else $seen[$k] = $e['ids'];
    }
    $s = db()->prepare("SELECT category, amount, expense_date, id FROM ca_expenses WHERE voided = 0 AND expense_date BETWEEN ? AND ?");
    $s->execute([$from, $to]);
    $cat = [];
    foreach (db()->query("SELECT category, AVG(amount) a, COUNT(*) n FROM ca_expenses WHERE voided = 0 GROUP BY category") as $r) $cat[$r['category']] = $r;
    foreach ($s->fetchAll() as $x) {
        $c = $cat[$x['category']] ?? null;
        if ($c && $c['n'] >= 3 && $x['amount'] > 3 * $c['a']) $flags[] = "Expense {$x['category']} {$x['amount']} on {$x['expense_date']} is >3x the usual";
    }
    $neg = db()->query("SELECT name, qty FROM ca_items WHERE qty < 0")->fetchAll();
    foreach ($neg as $n) $flags[] = "Stock for {$n['name']} is negative ({$n['qty']}) — a purchase may be missing";
    return ['period' => "$from to $to", 'entries_checked' => count($entries), 'books_balanced' => is_balanced(), 'flags' => $flags];
}

// ---------- Main loop ----------
function agent_system_prompt() {
    $banks = implode(', ', array_map(fn($b) => "{$b['name']} ({$b['currency']})", bank_accounts()));
    $u = current_user();
    return "You are the AI accountant for " . setting('company_name') . ", a business in Pakistan. Today is " . date('l, d M Y') . ". You are talking to {$u['name']}.\n"
        . "Cash/bank accounts: $banks.\n"
        . "Rules:\n"
        . "- Reply in the user's language and script (English, Urdu, Roman Urdu, Punjabi). Keep replies short, WhatsApp style.\n"
        . "- Amounts are PKR. 1 lakh = 100,000. 'hazar' = 1,000. '10,000 wale' means unit price 10,000.\n"
        . "- Record entries with tools; never pretend something was saved. One voice note can contain several entries — record each.\n"
        . "- If something needed is missing (cash or bank? which bank? price?), ask one short question first. Credit sale = 'udhaar'/'credit'.\n"
        . "- If in doubt about a name, amount or anything unusual, confirm with the user before recording.\n"
        . "- For a bill/receipt photo: read vendor, date, items and total, then record it as an expense (or as a stock purchase if it is stock for resale). Ask how it was paid if not clear.\n"
        . "- After recording, confirm briefly with the key numbers (e.g. 'Tahir: 20 laptops × 10,000 = Rs 2,00,000, Meezan ✓').\n"
        . "- If the user gives a customer's phone, save it, then offer to send the invoice on WhatsApp.\n"
        . "- For audits, call audit_books and explain each flag in plain words. Never void entries without explicit confirmation.\n"
        . "- Use get_report to answer any question about balances, dues, stock or totals. Format money like Rs 2,00,000.";
}

function agent_run($user_text, $image_data_url = null, $receipt_path = null) {
    global $AGENT_CTX;
    $AGENT_CTX = ['receipt' => $receipt_path, 'actions' => []];
    $uid = current_user()['id'];

    $hist = db()->prepare("SELECT role, content FROM (SELECT * FROM ca_ai_messages WHERE user_id = ? ORDER BY id DESC LIMIT 20) t ORDER BY id");
    $hist->execute([$uid]);
    $messages = [['role' => 'system', 'content' => agent_system_prompt()]];
    foreach ($hist->fetchAll() as $h) $messages[] = ['role' => $h['role'], 'content' => $h['content']];

    if ($image_data_url) {
        $messages[] = ['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => $user_text ?: 'Is bill ko record kar do.'],
            ['type' => 'image_url', 'image_url' => ['url' => $image_data_url]],
        ]];
    } else {
        $messages[] = ['role' => 'user', 'content' => $user_text];
    }

    $reply = '';
    for ($i = 0; $i < 8; $i++) {
        $res = openai_call('chat/completions', [
            'model' => setting('openai_model', 'gpt-4o-mini'),
            'messages' => $messages,
            'tools' => agent_tools(),
            'temperature' => 0.2,
        ]);
        $msg = $res['choices'][0]['message'];
        if (empty($msg['tool_calls'])) { $reply = $msg['content'] ?? ''; break; }
        $messages[] = ['role' => 'assistant', 'content' => $msg['content'] ?? null, 'tool_calls' => $msg['tool_calls']];
        foreach ($msg['tool_calls'] as $tc) {
            $args = json_decode($tc['function']['arguments'] ?? '{}', true) ?: [];
            try {
                $out = agent_exec($tc['function']['name'], $args);
            } catch (Throwable $e) {
                $out = ['error' => $e->getMessage()];
            }
            $messages[] = ['role' => 'tool', 'tool_call_id' => $tc['id'], 'content' => json_encode($out, JSON_UNESCAPED_UNICODE)];
        }
    }
    if ($reply === '') $reply = 'Done.';
    db()->prepare("INSERT INTO ca_ai_messages (user_id, role, content) VALUES (?, 'user', ?)")->execute([$uid, ($image_data_url ? '[Bill photo] ' : '') . $user_text]);
    db()->prepare("INSERT INTO ca_ai_messages (user_id, role, content) VALUES (?, 'assistant', ?)")->execute([$uid, $reply]);
    return ['reply' => $reply, 'actions' => $AGENT_CTX['actions']];
}
