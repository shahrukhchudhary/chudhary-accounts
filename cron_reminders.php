<?php
// WhatsApp payment reminders for due/overdue credit invoices.
// Hostinger cron (daily, e.g. 10:00):  php /home/USER/public_html/accounts/cron_reminders.php
// Or by URL:  https://yourdomain.com/accounts/cron_reminders.php?key=YOUR_CRON_KEY
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/whatsapp.php';

$cli = php_sapi_name() === 'cli';
if (!$cli) {
    $fromAdmin = current_user() && current_user()['role'] === 'admin' && isset($_GET['run']);
    if (!$fromAdmin && (!setting('cron_key') || !hash_equals(setting('cron_key'), (string)($_GET['key'] ?? '')))) {
        http_response_code(403); die('Forbidden');
    }
}

$days_before = 1; // also remind 1 day before due date
$s = db()->prepare("SELECT i.*, c.name cname, c.phone FROM ca_invoices i JOIN ca_customers c ON c.id = i.customer_id
    WHERE i.status IN ('unpaid','partial') AND i.due_date IS NOT NULL AND i.due_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
    AND (i.last_reminder IS NULL OR i.last_reminder <= DATE_SUB(CURDATE(), INTERVAL 3 DAY)) AND c.phone IS NOT NULL AND c.phone <> ''");
$s->execute([$days_before]);
$sent = 0; $failed = 0; $log = [];
foreach ($s->fetchAll() as $inv) {
    $bal = $inv['total'] - $inv['paid'];
    $msg = strtr(setting('reminder_message', 'Assalam o Alaikum {name}, invoice {invoice} (Rs {balance}) {due} ko due hai. {link}'), [
        '{name}' => $inv['cname'], '{invoice}' => $inv['invoice_no'],
        '{balance}' => number_format($bal), '{due}' => date('d M', strtotime($inv['due_date'])),
        '{link}' => invoice_public_url($inv), '{company}' => setting('company_name'),
    ]);
    $r = wa_send($inv['phone'], $msg);
    if ($r['sent']) {
        $sent++;
        db()->prepare("UPDATE ca_invoices SET last_reminder = CURDATE() WHERE id = ?")->execute([$inv['id']]);
        audit('reminder', "WhatsApp reminder sent to {$inv['cname']} for {$inv['invoice_no']} (" . money($bal) . ")", 'cron');
    } else {
        $failed++;
        $log[] = "{$inv['invoice_no']}: {$r['error']}";
    }
}
$out = "Reminders sent: $sent, failed: $failed" . ($log ? "\n" . implode("\n", $log) : '');
if ($cli || !isset($_GET['run'])) { echo $out . "\n"; exit; }
flash($out, $failed ? 'warn' : 'ok');
redirect('settings.php');
