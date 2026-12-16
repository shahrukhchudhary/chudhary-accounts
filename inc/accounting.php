<?php
// Accounting engine: double-entry journal + business services.
// Every money movement goes through post_journal(), so books always balance.

class AccountingError extends Exception {}

function db() { global $pdo; return $pdo; }

// ---------- Lookups ----------
function sys_account($key) {
    static $c = [];
    if (!isset($c[$key])) {
        $s = db()->prepare("SELECT id FROM ca_accounts WHERE system_key = ?");
        $s->execute([$key]);
        $id = $s->fetchColumn();
        if (!$id) throw new AccountingError("System account '$key' missing. Re-import install.sql.");
        $c[$key] = (int)$id;
    }
    return $c[$key];
}

function bank_accounts() {
    return db()->query("SELECT * FROM ca_accounts WHERE is_bank = 1 AND active = 1 ORDER BY id")->fetchAll();
}

function account_balance($account_id) {
    $s = db()->prepare("SELECT a.type, COALESCE(SUM(l.debit),0) d, COALESCE(SUM(l.credit),0) c
        FROM ca_accounts a LEFT JOIN ca_journal_lines l ON l.account_id = a.id WHERE a.id = ? GROUP BY a.id, a.type");
    $s->execute([$account_id]);
    $r = $s->fetch();
    if (!$r) return 0;
    return in_array($r['type'], ['asset', 'expense']) ? $r['d'] - $r['c'] : $r['c'] - $r['d'];
}

function find_bank_account($ref) {
    $ref = trim((string)$ref);
    if ($ref === '' || preg_match('/^(cash|naqad|naqd|nakad)$/i', $ref)) return sys_account('cash');
    if (ctype_digit($ref)) {
        $s = db()->prepare("SELECT id FROM ca_accounts WHERE id = ? AND is_bank = 1");
        $s->execute([$ref]);
        if ($id = $s->fetchColumn()) return (int)$id;
    }
    $s = db()->prepare("SELECT id FROM ca_accounts WHERE is_bank = 1 AND active = 1 AND (name LIKE ? OR bank_name LIKE ?) ORDER BY id LIMIT 1");
    $s->execute(["%$ref%", "%$ref%"]);
    if ($id = $s->fetchColumn()) return (int)$id;
    throw new AccountingError("Bank/cash account '$ref' not found. Available: " .
        implode(', ', array_column(bank_accounts(), 'name')));
}

function find_or_create_customer($name, $phone = null) {
    $name = trim($name);
    if ($name === '') throw new AccountingError('Customer name is required.');
    $s = db()->prepare("SELECT * FROM ca_customers WHERE name = ? LIMIT 1");
    $s->execute([$name]);
    if ($c = $s->fetch()) {
        if ($phone && !$c['phone']) {
            db()->prepare("UPDATE ca_customers SET phone = ? WHERE id = ?")->execute([$phone, $c['id']]);
        }
        return (int)$c['id'];
    }
    db()->prepare("INSERT INTO ca_customers (name, phone) VALUES (?, ?)")->execute([$name, $phone ?: null]);
    return (int)db()->lastInsertId();
}

function find_or_create_supplier($name, $phone = null) {
    $name = trim($name);
    if ($name === '') throw new AccountingError('Supplier name is required.');
    $s = db()->prepare("SELECT id FROM ca_suppliers WHERE name = ? LIMIT 1");
    $s->execute([$name]);
    if ($id = $s->fetchColumn()) return (int)$id;
    db()->prepare("INSERT INTO ca_suppliers (name, phone) VALUES (?, ?)")->execute([$name, $phone ?: null]);
    return (int)db()->lastInsertId();
}

// Finds an item by id or name (exact, then singular/plural, then partial). Creates it if $create.
function find_item($ref, $create = false, $sale_price = 0, $cost = 0) {
    if (is_numeric($ref)) {
        $s = db()->prepare("SELECT * FROM ca_items WHERE id = ?");
        $s->execute([(int)$ref]);
        if ($r = $s->fetch()) return $r;
    }
    $name = trim((string)$ref);
    if ($name === '') throw new AccountingError('Item name is required.');
    $variants = array_unique([$name, rtrim($name, 's'), $name . 's']);
    foreach ($variants as $v) {
        $s = db()->prepare("SELECT * FROM ca_items WHERE name = ? AND active = 1 LIMIT 1");
        $s->execute([$v]);
        if ($r = $s->fetch()) return $r;
    }
    $s = db()->prepare("SELECT * FROM ca_items WHERE name LIKE ? AND active = 1 ORDER BY LENGTH(name) LIMIT 1");
    $s->execute(['%' . rtrim($name, 's') . '%']);
    if ($r = $s->fetch()) return $r;
    if (!$create) throw new AccountingError("Item '$name' not found in stock.");
    db()->prepare("INSERT INTO ca_items (name, sale_price, cost_price) VALUES (?, ?, ?)")
        ->execute([ucwords($name), $sale_price, $cost]);
    return find_item((int)db()->lastInsertId());
}

function expense_account($category) {
    $category = trim($category) ?: 'General expense';
    if (preg_match('/drawing|personal|ghar/i', $category)) return sys_account('drawings');
    $s = db()->prepare("SELECT id FROM ca_accounts WHERE type = 'expense' AND name = ? LIMIT 1");
    $s->execute([$category]);
    if ($id = $s->fetchColumn()) return (int)$id;
    db()->prepare("INSERT INTO ca_accounts (name, type) VALUES (?, 'expense')")->execute([ucfirst($category)]);
    return (int)db()->lastInsertId();
}

function customer_balance($customer_id) {
    $s = db()->prepare("SELECT COALESCE(SUM(debit - credit), 0) FROM ca_journal_lines WHERE account_id = ? AND customer_id = ?");
    $s->execute([sys_account('ar'), $customer_id]);
    return (float)$s->fetchColumn();
}

function supplier_balance($supplier_id) {
    $s = db()->prepare("SELECT COALESCE(SUM(credit - debit), 0) FROM ca_journal_lines WHERE account_id = ? AND supplier_id = ?");
    $s->execute([sys_account('ap'), $supplier_id]);
    return (float)$s->fetchColumn();
}

// ---------- Core posting ----------
// $lines: [['account_id'=>, 'debit'=>, 'credit'=>, 'customer_id'=>?, 'supplier_id'=>?], ...]
function post_journal($date, $memo, array $lines, $ref_type = null, $ref_id = null, $via = 'web', $reverses_id = null) {
    $d = 0; $c = 0;
    foreach ($lines as $l) { $d += round($l['debit'] ?? 0, 2); $c += round($l['credit'] ?? 0, 2); }
    if (abs($d - $c) > 0.009) throw new AccountingError("Entry not balanced (Dr $d / Cr $c).");
    if ($d <= 0) throw new AccountingError('Entry amount must be more than zero.');
    $u = current_user();
    db()->prepare("INSERT INTO ca_journal_entries (entry_date, memo, ref_type, ref_id, source, reverses_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$date ?: today(), mb_substr($memo, 0, 255), $ref_type, $ref_id, $via === 'ai' ? 'ai' : 'manual', $reverses_id, $u['id'] ?? null]);
    $entry_id = (int)db()->lastInsertId();
    $ins = db()->prepare("INSERT INTO ca_journal_lines (entry_id, account_id, debit, credit, customer_id, supplier_id) VALUES (?, ?, ?, ?, ?, ?)");
    foreach ($lines as $l) {
        if (round(($l['debit'] ?? 0) + ($l['credit'] ?? 0), 2) == 0) continue;
        $ins->execute([$entry_id, $l['account_id'], round($l['debit'] ?? 0, 2), round($l['credit'] ?? 0, 2),
            $l['customer_id'] ?? null, $l['supplier_id'] ?? null]);
    }
    return $entry_id;
}

function in_tx(callable $fn) {
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $r = $fn();
        if ($own) $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($own) $pdo->rollBack();
        throw $e;
    }
}

function stock_move($item_id, $qty_change, $reason, $ref_type = null, $ref_id = null) {
    db()->prepare("UPDATE ca_items SET qty = qty + ? WHERE id = ?")->execute([$qty_change, $item_id]);
    db()->prepare("INSERT INTO ca_stock_moves (item_id, qty_change, reason, ref_type, ref_id) VALUES (?, ?, ?, ?, ?)")
        ->execute([$item_id, $qty_change, $reason, $ref_type, $ref_id]);
}

// ---------- Sales ----------
// $items: [['item' => name|id, 'qty' => n, 'price' => unit price], ...]
// $method: cash | bank | credit
function create_sale($customer_name, array $items, $method = 'credit', $account = '', $due_date = null, $date = null, $phone = null, $via = 'web', $notes = null) {
    return in_tx(function () use ($customer_name, $items, $method, $account, $due_date, $date, $phone, $via, $notes) {
        $method = strtolower($method);
        if (!in_array($method, ['cash', 'bank', 'credit'])) throw new AccountingError('Payment method must be cash, bank or credit.');
        if (!$items) throw new AccountingError('Add at least one item.');
        $date = $date ?: today();
        $cid = find_or_create_customer($customer_name, $phone);
        $rows = []; $total = 0; $cogs = 0; $warnings = [];
        foreach ($items as $it) {
            $qty = (float)($it['qty'] ?? 0);
            $price = (float)($it['price'] ?? 0);
            if ($qty <= 0) throw new AccountingError('Quantity must be more than zero.');
            $item = find_item($it['item'] ?? '', true, $price);
            if ($price <= 0) $price = (float)$item['sale_price'];
            if ($price <= 0) throw new AccountingError("Price missing for {$item['name']}.");
            if ($item['qty'] < $qty) $warnings[] = "{$item['name']}: only {$item['qty']} in stock, sold $qty (stock is now negative).";
            $rows[] = ['item' => $item, 'qty' => $qty, 'price' => $price];
            $total += $qty * $price;
            $cogs += $qty * (float)$item['cost_price'];
        }
        if ($method === 'credit' && !$due_date) $due_date = date('Y-m-d', strtotime($date . ' +15 days'));
        $paid = $method === 'credit' ? 0 : $total;
        db()->prepare("INSERT INTO ca_invoices (invoice_no, customer_id, invoice_date, due_date, total, paid, payment_method, status, public_token, notes, created_by)
            VALUES ('TMP', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$cid, $date, $method === 'credit' ? $due_date : null, $total, $paid, $method,
                $method === 'credit' ? 'unpaid' : 'paid', bin2hex(random_bytes(12)), $notes, current_user()['id'] ?? null]);
        $inv_id = (int)db()->lastInsertId();
        $inv_no = 'INV-' . (1000 + $inv_id);
        db()->prepare("UPDATE ca_invoices SET invoice_no = ? WHERE id = ?")->execute([$inv_no, $inv_id]);
        $ii = db()->prepare("INSERT INTO ca_invoice_items (invoice_id, item_id, description, qty, price, cost) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($rows as $r) {
            $ii->execute([$inv_id, $r['item']['id'], $r['item']['name'], $r['qty'], $r['price'], $r['item']['cost_price']]);
            stock_move($r['item']['id'], -$r['qty'], 'sale', 'invoice', $inv_id);
        }
        if ($method === 'bank' && trim((string)$account) === '') throw new AccountingError('Which bank account received the money? Options: ' . implode(', ', array_column(bank_accounts(), 'name')));
        $debit_acc = $method === 'credit' ? sys_account('ar') : ($method === 'cash' && trim((string)$account) === '' ? sys_account('cash') : find_bank_account($account));
        $lines = [
            ['account_id' => $debit_acc, 'debit' => $total, 'customer_id' => $cid],
            ['account_id' => sys_account('sales'), 'credit' => $total, 'customer_id' => $cid],
        ];
        if ($cogs > 0) {
            $lines[] = ['account_id' => sys_account('cogs'), 'debit' => $cogs];
            $lines[] = ['account_id' => sys_account('inventory'), 'credit' => $cogs];
        }
        $cname = db()->query("SELECT name FROM ca_customers WHERE id = $cid")->fetchColumn();
        post_journal($date, "Sale $inv_no - $cname", $lines, 'invoice', $inv_id, $via);
        audit('sale', "$inv_no to $cname, " . money($total) . " ($method)", $via);
        return ['invoice_id' => $inv_id, 'invoice_no' => $inv_no, 'customer' => $cname, 'total' => $total,
            'method' => $method, 'due_date' => $method === 'credit' ? $due_date : null, 'warnings' => $warnings];
    });
}

// Re-allocates all customer payments across their credit invoices (oldest first).
function recalc_customer_invoices($customer_id) {
    $s = db()->prepare("SELECT COALESCE(SUM(l.credit - l.debit), 0) FROM ca_journal_lines l JOIN ca_journal_entries e ON e.id = l.entry_id
        WHERE l.account_id = ? AND l.customer_id = ? AND e.ref_type = 'payment' AND e.voided = 0 AND e.reverses_id IS NULL");
    $s->execute([sys_account('ar'), $customer_id]);
    $pool = max(0, (float)$s->fetchColumn());
    $s = db()->prepare("SELECT id, total FROM ca_invoices WHERE customer_id = ? AND payment_method = 'credit' AND status <> 'void' ORDER BY invoice_date, id");
    $s->execute([$customer_id]);
    $up = db()->prepare("UPDATE ca_invoices SET paid = ?, status = ? WHERE id = ?");
    foreach ($s->fetchAll() as $inv) {
        $p = min($pool, (float)$inv['total']);
        $pool -= $p;
        $status = $p >= $inv['total'] - 0.009 ? 'paid' : ($p > 0 ? 'partial' : 'unpaid');
        $up->execute([$p, $status, $inv['id']]);
    }
}

function receive_payment($customer_name, $amount, $account = 'cash', $date = null, $via = 'web', $note = '') {
    return in_tx(function () use ($customer_name, $amount, $account, $date, $via, $note) {
        $amount = round((float)$amount, 2);
        if ($amount <= 0) throw new AccountingError('Amount must be more than zero.');
        $s = db()->prepare("SELECT id, name FROM ca_customers WHERE name = ? OR name LIKE ? ORDER BY name = ? DESC LIMIT 1");
        $s->execute([$customer_name, "%$customer_name%", $customer_name]);
        $c = $s->fetch();
        if (!$c) throw new AccountingError("Customer '$customer_name' not found.");
        $acc = find_bank_account($account);
        $accname = db()->query("SELECT name FROM ca_accounts WHERE id = $acc")->fetchColumn();
        post_journal($date ?: today(), "Payment from {$c['name']}" . ($note ? " - $note" : ''), [
            ['account_id' => $acc, 'debit' => $amount, 'customer_id' => $c['id']],
            ['account_id' => sys_account('ar'), 'credit' => $amount, 'customer_id' => $c['id']],
        ], 'payment', $c['id'], $via);
        recalc_customer_invoices($c['id']);
        audit('payment_in', "{$c['name']} paid " . money($amount) . " into $accname", $via);
        return ['customer' => $c['name'], 'amount' => $amount, 'account' => $accname, 'balance_due' => customer_balance($c['id'])];
    });
}

// ---------- Expenses ----------
function record_expense($category, $amount, $account = 'cash', $vendor = '', $note = '', $date = null, $receipt = null, $via = 'web') {
    return in_tx(function () use ($category, $amount, $account, $vendor, $note, $date, $receipt, $via) {
        $amount = round((float)$amount, 2);
        if ($amount <= 0) throw new AccountingError('Amount must be more than zero.');
        $date = $date ?: today();
        $exp_acc = expense_account($category);
        $bank = find_bank_account($account);
        db()->prepare("INSERT INTO ca_expenses (expense_date, category, vendor, amount, account_id, note, receipt_path, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$date, ucfirst($category), $vendor ?: null, $amount, $bank, $note ?: null, $receipt, current_user()['id'] ?? null]);
        $id = (int)db()->lastInsertId();
        $eid = post_journal($date, "Expense: " . ucfirst($category) . ($vendor ? " ($vendor)" : '') . ($note ? " - $note" : ''), [
            ['account_id' => $exp_acc, 'debit' => $amount],
            ['account_id' => $bank, 'credit' => $amount],
        ], 'expense', $id, $via);
        db()->prepare("UPDATE ca_expenses SET entry_id = ? WHERE id = ?")->execute([$eid, $id]);
        $accname = db()->query("SELECT name FROM ca_accounts WHERE id = $bank")->fetchColumn();
        audit('expense', ucfirst($category) . ' ' . money($amount) . " from $accname" . ($vendor ? " ($vendor)" : ''), $via);
        return ['expense_id' => $id, 'category' => ucfirst($category), 'amount' => $amount, 'paid_from' => $accname];
    });
}

// ---------- Purchases (stock in) ----------
// $items: [['item' => name|id, 'qty' => n, 'cost' => unit cost, 'sale_price' => optional], ...]
function record_purchase($supplier_name, array $items, $method = 'credit', $account = '', $date = null, $via = 'web') {
    return in_tx(function () use ($supplier_name, $items, $method, $account, $date, $via) {
        if (!$items) throw new AccountingError('Add at least one item.');
        $method = strtolower($method);
        $sid = $supplier_name ? find_or_create_supplier($supplier_name) : null;
        if ($method === 'credit' && !$sid) throw new AccountingError('Supplier is required for credit purchases.');
        $total = 0; $desc = [];
        foreach ($items as $it) {
            $qty = (float)($it['qty'] ?? 0);
            $cost = (float)($it['cost'] ?? 0);
            if ($qty <= 0 || $cost < 0) throw new AccountingError('Quantity and cost are required.');
            $item = find_item($it['item'] ?? '', true, (float)($it['sale_price'] ?? 0), $cost);
            // weighted average cost
            $oldq = max(0, (float)$item['qty']);
            $newcost = ($oldq + $qty) > 0 ? (($oldq * $item['cost_price']) + ($qty * $cost)) / ($oldq + $qty) : $cost;
            db()->prepare("UPDATE ca_items SET cost_price = ?" . (!empty($it['sale_price']) ? ", sale_price = " . (float)$it['sale_price'] : '') . " WHERE id = ?")
                ->execute([round($newcost, 2), $item['id']]);
            stock_move($item['id'], $qty, 'purchase', 'purchase', $sid);
            $total += $qty * $cost;
            $desc[] = "{$item['name']} x$qty";
        }
        $credit_acc = $method === 'credit' ? sys_account('ap') : find_bank_account($account ?: 'cash');
        $sname = $sid ? db()->query("SELECT name FROM ca_suppliers WHERE id = $sid")->fetchColumn() : 'cash purchase';
        if ($total > 0) {
            post_journal($date ?: today(), "Purchase from $sname: " . implode(', ', $desc), [
                ['account_id' => sys_account('inventory'), 'debit' => $total, 'supplier_id' => $sid],
                ['account_id' => $credit_acc, 'credit' => $total, 'supplier_id' => $sid],
            ], 'purchase', $sid, $via);
        }
        audit('purchase', "Stock in from $sname: " . implode(', ', $desc) . ' = ' . money($total) . " ($method)", $via);
        return ['supplier' => $sname, 'total' => $total, 'items' => $desc, 'method' => $method];
    });
}

function pay_supplier($supplier_name, $amount, $account = 'cash', $date = null, $via = 'web') {
    return in_tx(function () use ($supplier_name, $amount, $account, $date, $via) {
        $amount = round((float)$amount, 2);
        if ($amount <= 0) throw new AccountingError('Amount must be more than zero.');
        $s = db()->prepare("SELECT id, name FROM ca_suppliers WHERE name = ? OR name LIKE ? ORDER BY name = ? DESC LIMIT 1");
        $s->execute([$supplier_name, "%$supplier_name%", $supplier_name]);
        $sup = $s->fetch();
        if (!$sup) throw new AccountingError("Supplier '$supplier_name' not found.");
        $acc = find_bank_account($account);
        $accname = db()->query("SELECT name FROM ca_accounts WHERE id = $acc")->fetchColumn();
        post_journal($date ?: today(), "Payment to {$sup['name']}", [
            ['account_id' => sys_account('ap'), 'debit' => $amount, 'supplier_id' => $sup['id']],
            ['account_id' => $acc, 'credit' => $amount, 'supplier_id' => $sup['id']],
        ], 'supplier_payment', $sup['id'], $via);
        audit('payment_out', "Paid {$sup['name']} " . money($amount) . " from $accname", $via);
        return ['supplier' => $sup['name'], 'amount' => $amount, 'account' => $accname, 'still_payable' => supplier_balance($sup['id'])];
    });
}

// ---------- Banking ----------
function add_bank_account($name, $bank_name = '', $country = 'Pakistan', $currency = 'PKR', $account_no = '', $opening = 0, $via = 'web') {
    return in_tx(function () use ($name, $bank_name, $country, $currency, $account_no, $opening, $via) {
        if (trim($name) === '') throw new AccountingError('Account name is required.');
        db()->prepare("INSERT INTO ca_accounts (name, type, is_bank, bank_name, country, currency, account_no) VALUES (?, 'asset', 1, ?, ?, ?, ?)")
            ->execute([$name, $bank_name ?: null, $country ?: null, strtoupper($currency ?: 'PKR'), $account_no ?: null]);
        $id = (int)db()->lastInsertId();
        if ((float)$opening > 0) {
            post_journal(today(), "Opening balance: $name", [
                ['account_id' => $id, 'debit' => $opening],
                ['account_id' => sys_account('capital'), 'credit' => $opening],
            ], 'opening', $id, $via);
        }
        audit('bank_add', "Added account $name ($country, $currency)" . ($opening > 0 ? ', opening ' . money($opening) : ''), $via);
        return ['account_id' => $id, 'name' => $name];
    });
}

function transfer_funds($from, $to, $amount, $date = null, $via = 'web', $note = '') {
    return in_tx(function () use ($from, $to, $amount, $date, $via, $note) {
        $amount = round((float)$amount, 2);
        $f = find_bank_account($from); $t = find_bank_account($to);
        if ($f === $t) throw new AccountingError('From and To accounts are the same.');
        $names = db()->query("SELECT id, name FROM ca_accounts WHERE id IN ($f, $t)")->fetchAll(PDO::FETCH_KEY_PAIR);
        post_journal($date ?: today(), "Transfer {$names[$f]} → {$names[$t]}" . ($note ? " - $note" : ''), [
            ['account_id' => $t, 'debit' => $amount],
            ['account_id' => $f, 'credit' => $amount],
        ], 'transfer', null, $via);
        audit('transfer', money($amount) . " {$names[$f]} → {$names[$t]}", $via);
        return ['from' => $names[$f], 'to' => $names[$t], 'amount' => $amount];
    });
}

// ---------- Void (never hard-delete: post a reversal and keep the log) ----------
function void_entry($entry_id, $reason = '', $via = 'web') {
    return in_tx(function () use ($entry_id, $reason, $via) {
        $s = db()->prepare("SELECT * FROM ca_journal_entries WHERE id = ? FOR UPDATE");
        $s->execute([$entry_id]);
        $e = $s->fetch();
        if (!$e) throw new AccountingError('Entry not found.');
        if ($e['voided']) throw new AccountingError('Entry already voided.');
        if ($e['reverses_id']) throw new AccountingError('This is itself a reversal entry.');
        $ls = db()->prepare("SELECT * FROM ca_journal_lines WHERE entry_id = ?");
        $ls->execute([$entry_id]);
        $lines = [];
        foreach ($ls->fetchAll() as $l) {
            $lines[] = ['account_id' => $l['account_id'], 'debit' => $l['credit'], 'credit' => $l['debit'],
                'customer_id' => $l['customer_id'], 'supplier_id' => $l['supplier_id']];
        }
        post_journal(today(), "VOID of #{$e['id']}: {$e['memo']}" . ($reason ? " ($reason)" : ''), $lines, $e['ref_type'], $e['ref_id'], $via, $e['id']);
        db()->prepare("UPDATE ca_journal_entries SET voided = 1 WHERE id = ?")->execute([$entry_id]);

        if ($e['ref_type'] === 'invoice') {
            db()->prepare("UPDATE ca_invoices SET status = 'void', paid = 0 WHERE id = ?")->execute([$e['ref_id']]);
            $it = db()->prepare("SELECT item_id, qty FROM ca_invoice_items WHERE invoice_id = ?");
            $it->execute([$e['ref_id']]);
            foreach ($it->fetchAll() as $r) stock_move($r['item_id'], $r['qty'], 'void sale', 'invoice', $e['ref_id']);
            $cid = db()->query("SELECT customer_id FROM ca_invoices WHERE id = " . (int)$e['ref_id'])->fetchColumn();
            recalc_customer_invoices($cid);
        } elseif ($e['ref_type'] === 'payment') {
            recalc_customer_invoices($e['ref_id']);
        } elseif ($e['ref_type'] === 'expense') {
            db()->prepare("UPDATE ca_expenses SET voided = 1 WHERE id = ?")->execute([$e['ref_id']]);
        }
        audit('void', "Voided entry #{$e['id']}: {$e['memo']}" . ($reason ? " — reason: $reason" : ''), $via);
        return ['voided' => $e['id'], 'memo' => $e['memo']];
    });
}

// ---------- Reports ----------
function financial_position() {
    $p = [];
    $p['cash_bank'] = (float)db()->query("SELECT COALESCE(SUM(l.debit - l.credit),0) FROM ca_journal_lines l JOIN ca_accounts a ON a.id = l.account_id WHERE a.is_bank = 1")->fetchColumn();
    $p['receivables'] = account_balance(sys_account('ar'));
    $p['payables'] = account_balance(sys_account('ap'));
    $p['stock_value'] = account_balance(sys_account('inventory'));
    $m1 = date('Y-m-01');
    $q = db()->prepare("SELECT COALESCE(SUM(l.credit - l.debit),0) FROM ca_journal_lines l JOIN ca_journal_entries e ON e.id = l.entry_id WHERE l.account_id = ? AND e.entry_date >= ?");
    $q->execute([sys_account('sales'), $m1]);
    $p['sales_month'] = (float)$q->fetchColumn();
    $q = db()->prepare("SELECT COALESCE(SUM(l.debit - l.credit),0) FROM ca_journal_lines l JOIN ca_journal_entries e ON e.id = l.entry_id JOIN ca_accounts a ON a.id = l.account_id
        WHERE a.type = 'expense' AND (a.system_key IS NULL OR a.system_key <> 'cogs') AND e.entry_date >= ?");
    $q->execute([$m1]);
    $p['expenses_month'] = (float)$q->fetchColumn();
    $q = db()->prepare("SELECT COALESCE(SUM(l.debit - l.credit),0) FROM ca_journal_lines l JOIN ca_journal_entries e ON e.id = l.entry_id WHERE l.account_id = ? AND e.entry_date >= ?");
    $q->execute([sys_account('cogs'), $m1]);
    $p['cogs_month'] = (float)$q->fetchColumn();
    $p['profit_month'] = $p['sales_month'] - $p['cogs_month'] - $p['expenses_month'];
    $p['drawings'] = 0.0 - account_balance(sys_account('drawings')) + 0.0;
    return $p;
}

function is_balanced() {
    $r = db()->query("SELECT COALESCE(SUM(debit),0) d, COALESCE(SUM(credit),0) c FROM ca_journal_lines")->fetch();
    return abs($r['d'] - $r['c']) < 0.01;
}
