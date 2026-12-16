<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $items = [];
        foreach ($_POST['item'] ?? [] as $i => $name) {
            if (trim($name) === '') continue;
            $items[] = ['item' => $name, 'qty' => $_POST['qty'][$i] ?? 0, 'price' => $_POST['price'][$i] ?? 0];
        }
        $r = create_sale(post('customer'), $items, post('method'), post('method') === 'credit' ? '' : post('account'),
            post('due_date') ?: null, post('date') ?: null, post('phone') ?: null, 'web', post('notes') ?: null);
        foreach ($r['warnings'] as $w) flash($w, 'warn');
        flash("{$r['invoice_no']} saved — " . money($r['total']));
        redirect('invoice.php?id=' . $r['invoice_id']);
    } catch (AccountingError $e) {
        flash($e->getMessage(), 'err');
        redirect('sales.php?new=1');
    }
}

$status = $_GET['status'] ?? '';
$q = trim($_GET['q'] ?? '');
$sql = "SELECT i.*, c.name cname FROM ca_invoices i JOIN ca_customers c ON c.id = i.customer_id WHERE 1";
$args = [];
if ($status) { $sql .= " AND i.status = ?"; $args[] = $status; }
if ($q !== '') { $sql .= " AND (c.name LIKE ? OR i.invoice_no LIKE ?)"; $args[] = "%$q%"; $args[] = "%$q%"; }
$sql .= " ORDER BY i.id DESC LIMIT 200";
$s = db()->prepare($sql); $s->execute($args);
$rows = $s->fetchAll();
$items = db()->query("SELECT name, sale_price, qty FROM ca_items WHERE active = 1 ORDER BY name")->fetchAll();
$customers = db()->query("SELECT name FROM ca_customers ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);

page_header('Sales & invoices');
?>
<details class="card mb" <?= isset($_GET['new']) ? 'open' : '' ?>>
  <summary>New sale / invoice</summary>
  <form method="post">
    <?= csrf_field() ?>
    <div class="row">
      <div class="f"><label>Customer</label><input name="customer" list="custlist" required></div>
      <div class="f"><label>WhatsApp (optional)</label><input name="phone" placeholder="03xx xxxxxxx"></div>
      <div class="f"><label>Date</label><input type="date" name="date" value="<?= today() ?>"></div>
    </div>
    <datalist id="custlist"><?php foreach ($customers as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>
    <datalist id="itemlist"><?php foreach ($items as $it): ?><option value="<?= e($it['name']) ?>" data-sale="<?= +$it['sale_price'] ?>"><?= +$it['qty'] ?> in stock</option><?php endforeach; ?></datalist>
    <label>Items</label>
    <div id="rows">
      <div class="items-row">
        <input name="item[]" list="itemlist" placeholder="Item" required>
        <input name="qty[]" type="number" step="any" min="0" placeholder="Qty" required>
        <input name="price[]" type="number" step="any" min="0" placeholder="Unit price" data-price="sale" required>
        <button type="button" class="btn-ghost sm" data-rm-row>✕</button>
      </div>
    </div>
    <button type="button" class="btn-ghost sm mb" data-add-row="#rows">+ Add item</button>
    <div class="row">
      <div class="f"><label>Payment</label>
        <select name="method" id="pay_method"><option value="cash">Cash / paid now</option><option value="bank">Bank</option><option value="credit">Credit (udhaar)</option></select></div>
      <div class="f" id="bank_wrap"><label>Received in</label>
        <select name="account"><?php foreach (bank_accounts() as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
      <div class="f" id="due_wrap" style="display:none"><label>Due date</label><input type="date" name="due_date" value="<?= date('Y-m-d', strtotime('+15 days')) ?>"></div>
    </div>
    <div class="f"><label>Notes</label><input name="notes"></div>
    <div class="between"><b>Total: <span id="total_out">Rs 0</span></b><button class="btn">Save invoice</button></div>
  </form>
</details>

<div class="card">
  <form class="row mb" method="get">
    <div class="f"><input name="q" value="<?= e($q) ?>" placeholder="Search customer or invoice #"></div>
    <div class="f" style="max-width:160px"><select name="status" onchange="this.form.submit()">
      <option value="">All</option><?php foreach (['unpaid','partial','paid','void'] as $st): ?><option <?= $status===$st?'selected':'' ?>><?= $st ?></option><?php endforeach; ?></select></div>
    <button class="btn-ghost">Search</button>
    <a href="?new=1" class="btn">+ New sale</a>
  </form>
  <div class="tbl-wrap"><table>
    <tr><th>Invoice</th><th>Customer</th><th>Date</th><th class="n">Total</th><th class="n">Balance</th><th>Status</th></tr>
    <?php foreach ($rows as $r): $pill = ['paid'=>'ok','partial'=>'warn','unpaid'=>'bad','void'=>'mute'][$r['status']]; ?>
    <tr class="<?= $r['status']==='void'?'void':'' ?>">
      <td><a href="invoice.php?id=<?= $r['id'] ?>"><b><?= e($r['invoice_no']) ?></b></a></td>
      <td><?= e($r['cname']) ?></td>
      <td><?= date('d M y', strtotime($r['invoice_date'])) ?></td>
      <td class="n"><?= money($r['total']) ?></td>
      <td class="n"><?= $r['status']==='void' ? '—' : money($r['total'] - $r['paid']) ?></td>
      <td><span class="pill <?= $pill ?>"><?= $r['status'] ?></span> <small><?= $r['payment_method'] ?></small></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="6" class="muted">No invoices yet. Add one above or ask the AI agent.</td></tr><?php endif; ?>
  </table></div>
</div>
<?php page_footer();
