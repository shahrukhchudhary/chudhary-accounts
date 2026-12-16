<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $a = post('action');
        if ($a === 'add') {
            find_or_create_supplier(post('name'), post('phone'));
            audit('supplier', 'Added supplier ' . post('name'));
            flash('Supplier saved ✓');
        } elseif ($a === 'purchase') {
            $items = [];
            foreach ($_POST['item'] ?? [] as $i => $n) {
                if (trim($n) === '') continue;
                $items[] = ['item' => $n, 'qty' => $_POST['qty'][$i] ?? 0, 'cost' => $_POST['cost'][$i] ?? 0, 'sale_price' => $_POST['sale'][$i] ?? 0];
            }
            $r = record_purchase(post('supplier'), $items, post('method'), post('account'), post('date') ?: null);
            flash("Stock in from {$r['supplier']}: " . money($r['total']) . ' ✓');
        } elseif ($a === 'pay') {
            $r = pay_supplier(post('supplier'), post('amount'), post('account'), post('date') ?: null);
            flash("Paid {$r['supplier']} " . money($r['amount']) . " from {$r['account']} ✓ Still payable: " . money($r['still_payable']));
        }
    } catch (AccountingError $e) { flash($e->getMessage(), 'err'); }
    redirect('suppliers.php');
}

$rows = db()->query("SELECT s.*, COALESCE((SELECT SUM(credit - debit) FROM ca_journal_lines WHERE account_id = " . sys_account('ap') . " AND supplier_id = s.id), 0) bal
    FROM ca_suppliers s ORDER BY bal DESC, s.name")->fetchAll();
$items = db()->query("SELECT name, cost_price, sale_price FROM ca_items WHERE active = 1 ORDER BY name")->fetchAll();
$banks = bank_accounts();
$hist = db()->query("SELECT e.*, s.name sname FROM ca_journal_entries e LEFT JOIN ca_suppliers s ON s.id = e.ref_id WHERE e.ref_type IN ('purchase','supplier_payment') ORDER BY e.id DESC LIMIT 30")->fetchAll();
page_header('Suppliers');
?>
<datalist id="itemlist"><?php foreach ($items as $it): ?><option value="<?= e($it['name']) ?>" data-cost="<?= +$it['cost_price'] ?>"><?php endforeach; ?></datalist>
<datalist id="suplist"><?php foreach ($rows as $r): ?><option value="<?= e($r['name']) ?>"><?php endforeach; ?></datalist>

<details class="card mb"><summary>Stock in / purchase</summary>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="purchase">
    <div class="row"><div class="f"><label>Supplier</label><input name="supplier" list="suplist" required></div>
      <div class="f"><label>Date</label><input type="date" name="date" value="<?= today() ?>"></div></div>
    <label>Items</label>
    <div id="prows"><div class="items-row" style="grid-template-columns:2fr 1fr 1fr 1fr auto">
      <input name="item[]" list="itemlist" placeholder="Item" required>
      <input name="qty[]" type="number" step="any" placeholder="Qty" required>
      <input name="cost[]" type="number" step="any" placeholder="Unit cost" data-price="cost" required>
      <input name="sale[]" type="number" step="any" placeholder="Sale price (opt.)">
      <button type="button" class="btn-ghost sm" data-rm-row>✕</button></div></div>
    <button type="button" class="btn-ghost sm mb" data-add-row="#prows">+ Add item</button>
    <div class="row">
      <div class="f"><label>Payment</label><select name="method" id="pay_method"><option value="credit">Credit (payable)</option><option value="cash">Paid now</option></select></div>
      <div class="f" id="bank_wrap" style="display:none"><label>Paid from</label><select name="account"><?php foreach ($banks as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
    </div>
    <div class="between"><b>Total: <span id="total_out">Rs 0</span></b><button class="btn">Save stock in</button></div>
  </form>
</details>

<div class="grid g2 mb">
  <details class="card"><summary>Pay a supplier</summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="pay">
      <div class="row"><div class="f"><label>Supplier</label><select name="supplier"><?php foreach ($rows as $r): ?><option><?= e($r['name']) ?></option><?php endforeach; ?></select></div>
      <div class="f"><label>Amount</label><input type="number" step="any" name="amount" required></div></div>
      <div class="row"><div class="f"><label>From</label><select name="account"><?php foreach ($banks as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name']) ?> (<?= money(account_balance($b['id'])) ?>)</option><?php endforeach; ?></select></div>
      <div class="f"><label>Date</label><input type="date" name="date" value="<?= today() ?>"></div></div>
      <button class="btn">Pay</button></form>
  </details>
  <details class="card"><summary>Add supplier</summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add">
      <div class="f"><label>Name</label><input name="name" required></div>
      <div class="f"><label>Phone</label><input name="phone"></div>
      <button class="btn">Save</button></form>
  </details>
</div>

<div class="grid g2">
  <div class="card"><h2>Payables</h2><table>
    <tr><th>Supplier</th><th class="n">Payable</th></tr>
    <?php foreach ($rows as $r): ?><tr><td><b><?= e($r['name']) ?></b><br><small><?= e($r['phone']) ?></small></td><td class="n"><b><?= money($r['bal']) ?></b></td></tr><?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="2" class="muted">No suppliers yet.</td></tr><?php endif; ?>
  </table></div>
  <div class="card"><h2>Recent purchases &amp; payments</h2><table>
    <?php foreach ($hist as $h): ?><tr class="<?= $h['voided']?'void':'' ?>"><td><?= e($h['memo']) ?><br><small><?= date('d M y', strtotime($h['entry_date'])) ?></small></td></tr><?php endforeach; ?>
  </table></div>
</div>
<?php page_footer();
