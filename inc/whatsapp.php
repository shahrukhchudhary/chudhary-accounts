<?php
// WhatsApp sending via Ultramsg (optional). Falls back to a wa.me link.

function normalize_phone($phone) {
    $p = preg_replace('/\D+/', '', (string)$phone);
    if ($p === '') return '';
    if (strpos($p, '00') === 0) $p = substr($p, 2);
    if (strpos($p, '0') === 0 && strlen($p) === 11) $p = '92' . substr($p, 1);   // 03xx… → 923xx…
    if (strlen($p) === 10 && $p[0] === '3') $p = '92' . $p;
    return $p;
}

function wa_link($phone, $text) {
    return 'https://wa.me/' . normalize_phone($phone) . '?text=' . rawurlencode($text);
}

// Returns ['sent' => bool, 'link' => wa.me fallback, 'error' => ?]
function wa_send($phone, $text) {
    $to = normalize_phone($phone);
    $link = wa_link($phone, $text);
    if ($to === '') return ['sent' => false, 'link' => null, 'error' => 'No phone number saved.'];
    $inst = setting('ultramsg_instance');
    $tok = setting('ultramsg_token');
    if (!$inst || !$tok) return ['sent' => false, 'link' => $link, 'error' => 'Ultramsg not set up — use the link.'];
    $ch = curl_init("https://api.ultramsg.com/$inst/messages/chat");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['token' => $tok, 'to' => '+' . $to, 'body' => $text]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    $j = json_decode((string)$res, true);
    if ($err || !$j || (isset($j['error']))) {
        return ['sent' => false, 'link' => $link, 'error' => $err ?: (is_array($j['error'] ?? null) ? json_encode($j['error']) : ($j['error'] ?? 'Unknown Ultramsg error'))];
    }
    return ['sent' => true, 'link' => $link, 'error' => null];
}

function invoice_public_url($inv) {
    global $APP_URL;
    return rtrim($APP_URL, '/') . '/invoice.php?t=' . $inv['public_token'];
}

function send_invoice_whatsapp($invoice_no, $via = 'web') {
    $s = db()->prepare("SELECT i.*, c.name cname, c.phone FROM ca_invoices i JOIN ca_customers c ON c.id = i.customer_id WHERE i.invoice_no = ? OR i.id = ?");
    $s->execute([$invoice_no, (int)preg_replace('/\D/', '', $invoice_no) - 1000]);
    $inv = $s->fetch();
    if (!$inv) throw new AccountingError("Invoice $invoice_no not found.");
    if (!$inv['phone']) throw new AccountingError("No WhatsApp number saved for {$inv['cname']}. Please share the number.");
    $bal = $inv['total'] - $inv['paid'];
    $text = "Assalam o Alaikum {$inv['cname']},\n" . setting('company_name') . " invoice *{$inv['invoice_no']}*\n"
        . "Total: " . money($inv['total']) . ($bal > 0 ? "\nBalance due: " . money($bal) . ($inv['due_date'] ? " (due " . date('d M', strtotime($inv['due_date'])) . ")" : '') : "\nPaid ✓")
        . "\n\nView / download: " . invoice_public_url($inv) . "\n\nShukriya!";
    $r = wa_send($inv['phone'], $text);
    audit('whatsapp', "Invoice {$inv['invoice_no']} to {$inv['cname']}" . ($r['sent'] ? ' sent' : ' (link generated)'), $via);
    return ['invoice_no' => $inv['invoice_no'], 'to' => $inv['cname'], 'sent' => $r['sent'], 'link' => $r['link'], 'note' => $r['error']];
}
