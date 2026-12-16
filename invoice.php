<?php
// Invoice view. Logged-in users: ?id=  |  Customers (public link): ?t=token
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/whatsapp.php';

$public = isset($_GET['t']);
if ($public) {
    $s = db()->prepare("SELECT * FROM ca_invoices WHERE public_token = ?");
    $s->execute([$_GET['t']]);
} else {
    require_login();
    $s = db()->prepare("SELECT * FROM ca_invoices WHERE id = ?");
    $s->execute([(int)($_GET['id'] ?? 0)]);
}
$inv = $s->fetch();
if (!$inv) { http_response_code(404); die('Invoice not found.'); }

if (!$public && $_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $a = post('action');
        if ($a === 'whatsapp') {
            if (post('phone')) db()->prepare("UPDATE ca_customers SET phone = ? WHERE id = ?")->execute([post('phone'), $inv['customer_id']]);
            $r = send_invoice_whatsapp($inv['invoice_no']);
            if ($r['sent']) flash("Sent to {$r['to']} on WhatsApp ✓");
            else { header('Location: ' . $r['link']); exit; }
        } elseif ($a === 'payment') {
            $c = db()->query("SELECT name FROM ca_customers WHERE id = " . (int)$inv['customer_id'])->fetchColumn();
            receive_payment($c, post('amount'), post('account'), post('date') ?: null, 'web', $inv['invoice_no']);
            flash('Payment recorded ✓');
        } elseif ($a === 'void') {
            $eid = db()->query("SELECT id FROM ca_journal_entries WHERE ref_type = 'invoice' AND ref_id = {$inv['id']} AND reverses_id IS NULL AND voided = 0")->fetchColumn();
            if (!$eid) throw new AccountingError('Nothing to void.');
            void_entry($eid, post('reason') ?: 'Cancelled');
            flash('Invoice voided. Stock returned, entry reversed and kept in the log.', 'warn');
        }
    } catch (AccountingError $e) { flash($e->getMessage(), 'err'); }
    redirect('invoice.php?id=' . $inv['id']);
}

$c = db()->query("SELECT * FROM ca_customers WHERE id = " . (int)$inv['customer_id'])->fetch();
$lines = db()->prepare("SELECT * FROM ca_invoice_items WHERE invoice_id = ?");
$lines->execute([$inv['id']]);
$lines = $lines->fetchAll();
$bal = $inv['total'] - $inv['paid'];

if ($public) { ?><!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($inv['invoice_no']) ?> · <?= e(setting('company_name')) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/style.css?v=1"></head><body><div class="bg-blobs"></div><main style="padding:16px">
<?php } else { page_header($inv['invoice_no']); } ?>

<div class="noprint between mb" style="max-width:760px;margin-left:auto;margin-right:auto">
  <?php if (!$public): ?><a href="sales.php" class="btn-ghost sm">← Sales</a><?php else: ?><span></span><?php endif; ?>
  <button class="btn sm" onclick="window.print()">Download PDF / Print</button>
</div>

<div class="invoice">
  <div class="head">
    <div>
      <h1>INVOICE</h1>
      <b><?= e($inv['invoice_no']) ?></b><br>
      <small>Date: <?= date('d M Y', strtotime($inv['invoice_date'])) ?><?= $inv['due_date'] ? ' · Due: ' . date('d M Y', strtotime($inv['due_date'])) : '' ?></small>
    </div>
    <div class="right">
      <b style="font-size:17px"><?= e(setting('company_name')) ?></b><br>
      <small><?= nl2br(e(setting('company_address'))) ?><br><?= e(setting('company_phone')) ?></small>
    </div>
  </div>
  <div class="between mb">
    <div><small>Bill to</small><br><b><?= e($c['name']) ?></b><br><small><?= e($c['phone']) ?></small></div>
    <?php $pill = ['paid'=>'ok','partial'=>'warn','unpaid'=>'bad','void'=>'mute'][$inv['status']]; ?>
    <span class="pill <?= $pill ?>" style="font-size:14px;padding:5px 14px"><?= strtoupper($inv['status']) ?></span>
  </div>
  <table>
    <tr><th>#</th><th>Item</th><th class="n">Qty</th><th class="n">Price</th><th class="n">Amount</th></tr>
    <?php foreach ($lines as $i => $l): ?>
      <tr><td><?= $i + 1 ?></td><td><?= e($l['description']) ?></td><td class="n"><?= +$l['qty'] ?></td><td class="n"><?= money($l['price']) ?></td><td class="n"><?= money($l['qty'] * $l['price']) ?></td></tr>
    <?php endforeach; ?>
    <tr><td colspan="4" class="n"><b>Total</b></td><td class="n"><b><?= money($inv['total']) ?></b></td></tr>
    <tr><td colspan="4" class="n">Paid</td><td class="n"><?= money($inv['paid']) ?></td></tr>
    <tr><td colspan="4" class="n"><b>Balance due</b></td><td class="n"><b style="color:var(--red)"><?= money($inv['status'] === 'void' ? 0 : $bal) ?></b></td></tr>
  </table>
  <?php if ($inv['notes']): ?><p><small>Note: <?= e($inv['notes']) ?></small></p><?php endif; ?>
  <p style="text-align:center;margin-top:28px"><small>Thank you for your business!</small></p>
</div>

<?php if (!$public && $inv['status'] !== 'void'): ?>
<div class="grid g3 noprint" style="max-width:760px;margin:16px auto 0">
  <form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="whatsapp">
    <h2>Send on WhatsApp</h2>
    <div class="f"><input name="phone" value="<?= e($c['phone']) ?>" placeholder="03xx xxxxxxx" required></div>
    <button class="btn ok" style="width:100%">Send</button>
  </form>
  <?php if ($bal > 0): ?>
  <form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="payment">
    <h2>Receive payment</h2>
    <div class="f"><input type="number" step="any" name="amount" value="<?= +$bal ?>" required></div>
    <div class="f"><select name="account"><?php foreach (bank_accounts() as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
    <button class="btn" style="width:100%">Record</button>
  </form>
  <?php endif; ?>
  <form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="void">
    <h2>Cancel invoice</h2>
    <div class="f"><input name="reason" placeholder="Reason"></div>
    <button class="btn-ghost" style="width:100%" data-confirm="Void this invoice? Stock will be returned and a reversal entry posted.">Void</button>
  </form>
</div>
<?php endif; ?>

<?php if ($public) { echo '</main></body></html>'; } else { page_footer(); }
