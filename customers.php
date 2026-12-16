<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $a = post('action');
        if ($a === 'save') {
            if (post('id')) {
                db()->prepare("UPDATE ca_customers SET name = ?, phone = ?, address = ? WHERE id = ?")->execute([post('name'), post('phone') ?: null, post('address') ?: null, (int)post('id')]);
                audit('customer', 'Updated customer ' . post('name'));
            } else {
                find_or_create_customer(post('name'), post('phone'));
                audit('customer', 'Added customer ' . post('name'));
            }
            flash('Saved ✓');
        } elseif ($a === 'payment') {
            $r = receive_payment(post('customer'), post('amount'), post('account'), post('date') ?: null, 'web', post('note'));
            flash("Payment from {$r['customer']} recorded ✓ Balance now " . money($r['balance_due']));
        }
    } catch (AccountingError $e) { flash($e->getMessage(), 'err'); }
    redirect('customers.php' . (post('id') ? '?id=' . (int)post('id') : ''));
}

$id = (int)($_GET['id'] ?? 0);
if ($id) {
    $c = db()->query("SELECT * FROM ca_customers WHERE id = $id")->fetch();
    if (!$c) redirect('customers.php');
    $led = db()->prepare("SELECT e.id, e.entry_date, e.memo, e.voided, l.debit, l.credit FROM ca_journal_lines l JOIN ca_journal_entries e ON e.id = l.entry_id
        WHERE l.account_id = ? AND l.customer_id = ? ORDER BY e.entry_date, e.id");
    $led->execute([sys_account('ar'), $id]);
    $led = $led->fetchAll();
    $invs = db()->query("SELECT * FROM ca_invoices WHERE customer_id = $id ORDER BY id DESC")->fetchAll();
    page_header($c['name']);
    ?>
    <div class="grid g3 mb">
      <div class="card stat hero"><small>Balance due</small><div class="v"><?= money(customer_balance($id)) ?></div></div>
      <form method="post" class="card" style="grid-column:span 2"><?= csrf_field() ?>
        <input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $id ?>">
        <div class="row"><div class="f"><label>Name</label><input name="name" value="<?= e($c['name']) ?>"></div>
          <div class="f"><label>WhatsApp</label><input name="phone" value="<?= e($c['phone']) ?>"></div>
          <div class="f"><label>Address</label><input name="address" value="<?= e($c['address']) ?>"></div>
          <button class="btn-ghost f">Save</button></div>
      </form>
    </div>
    <div class="grid g2">
      <div class="card"><h2>Ledger (receivable)</h2><div class="tbl-wrap"><table>
        <tr><th>Date</th><th>Detail</th><th class="n">Dr</th><th class="n">Cr</th><th class="n">Balance</th></tr>
        <?php $b = 0; foreach ($led as $l): $b += $l['debit'] - $l['credit']; ?>
          <tr><td><?= date('d M y', strtotime($l['entry_date'])) ?></td><td><?= e($l['memo']) ?></td>
          <td class="n"><?= $l['debit'] > 0 ? money($l['debit']) : '' ?></td><td class="n"><?= $l['credit'] > 0 ? money($l['credit']) : '' ?></td><td class="n"><b><?= money($b) ?></b></td></tr>
        <?php endforeach; ?>
        <?php if (!$led): ?><tr><td colspan="5" class="muted">Only cash sales so far — nothing owed.</td></tr><?php endif; ?>
      </table></div></div>
      <div class="card"><h2>Invoices</h2><table>
        <?php foreach ($invs as $i): ?>
          <tr class="<?= $i['status']==='void'?'void':'' ?>"><td><a href="invoice.php?id=<?= $i['id'] ?>"><?= e($i['invoice_no']) ?></a><br><small><?= date('d M y', strtotime($i['invoice_date'])) ?></small></td>
          <td class="n"><?= money($i['total']) ?><br><span class="pill <?= ['paid'=>'ok','partial'=>'warn','unpaid'=>'bad','void'=>'mute'][$i['status']] ?>"><?= $i['status'] ?></span></td></tr>
        <?php endforeach; ?>
      </table></div>
    </div>
    <?php page_footer(); exit;
}

$rows = db()->query("SELECT c.*, COALESCE((SELECT SUM(debit - credit) FROM ca_journal_lines WHERE account_id = " . sys_account('ar') . " AND customer_id = c.id), 0) bal,
    (SELECT COUNT(*) FROM ca_invoices WHERE customer_id = c.id AND status <> 'void') n FROM ca_customers c ORDER BY bal DESC, c.name")->fetchAll();
page_header('Customers');
?>
<div class="grid g2 mb">
  <details class="card"><summary>Add customer</summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save">
      <div class="f"><label>Name</label><input name="name" required></div>
      <div class="f"><label>WhatsApp</label><input name="phone" placeholder="03xx xxxxxxx"></div>
      <button class="btn">Save</button></form>
  </details>
  <details class="card"><summary>Receive payment</summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="payment">
      <div class="row"><div class="f"><label>Customer</label><select name="customer"><?php foreach ($rows as $r): ?><option><?= e($r['name']) ?></option><?php endforeach; ?></select></div>
      <div class="f"><label>Amount</label><input type="number" step="any" name="amount" required></div></div>
      <div class="row"><div class="f"><label>Into</label><select name="account"><?php foreach (bank_accounts() as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
      <div class="f"><label>Date</label><input type="date" name="date" value="<?= today() ?>"></div></div>
      <button class="btn">Record</button></form>
  </details>
</div>
<div class="card"><div class="tbl-wrap"><table>
  <tr><th>Customer</th><th>WhatsApp</th><th class="n">Invoices</th><th class="n">Balance due</th></tr>
  <?php foreach ($rows as $r): ?>
    <tr><td><a href="?id=<?= $r['id'] ?>"><b><?= e($r['name']) ?></b></a></td><td><?= e($r['phone']) ?: '<small>—</small>' ?></td>
    <td class="n"><?= $r['n'] ?></td><td class="n"><b class="<?= $r['bal'] > 0 ? '' : 'muted' ?>"><?= money($r['bal']) ?></b></td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="4" class="muted">No customers yet.</td></tr><?php endif; ?>
</table></div></div>
<?php page_footer();
