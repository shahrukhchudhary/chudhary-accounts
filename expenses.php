<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        if (post('action') === 'void') {
            $x = db()->prepare("SELECT entry_id FROM ca_expenses WHERE id = ?");
            $x->execute([(int)post('id')]);
            void_entry((int)$x->fetchColumn(), post('reason') ?: 'Deleted by user');
            flash('Expense voided (kept in audit log).', 'warn');
        } else {
            $receipt = null;
            if (!empty($_FILES['receipt']['tmp_name']) && is_uploaded_file($_FILES['receipt']['tmp_name'])) {
                $info = @getimagesize($_FILES['receipt']['tmp_name']);
                $isPdf = mime_content_type($_FILES['receipt']['tmp_name']) === 'application/pdf';
                if (!$info && !$isPdf) throw new AccountingError('Receipt must be an image or PDF.');
                $dir = __DIR__ . '/uploads/receipts';
                if (!is_dir($dir)) mkdir($dir, 0755, true);
                $fname = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . ($isPdf ? '.pdf' : image_type_to_extension($info[2]));
                move_uploaded_file($_FILES['receipt']['tmp_name'], "$dir/$fname");
                $receipt = 'uploads/receipts/' . $fname;
            }
            $r = record_expense(post('category'), post('amount'), post('account'), post('vendor'), post('note'), post('date') ?: null, $receipt);
            flash("{$r['category']} " . money($r['amount']) . " recorded ✓");
        }
    } catch (AccountingError $e) { flash($e->getMessage(), 'err'); }
    redirect('expenses.php');
}

$from = $_GET['from'] ?? date('Y-m-01');
$to = $_GET['to'] ?? today();
$s = db()->prepare("SELECT x.*, a.name acc FROM ca_expenses x JOIN ca_accounts a ON a.id = x.account_id WHERE x.expense_date BETWEEN ? AND ? ORDER BY x.expense_date DESC, x.id DESC");
$s->execute([$from, $to]);
$rows = $s->fetchAll();
$s = db()->prepare("SELECT category, SUM(amount) t FROM ca_expenses WHERE voided = 0 AND expense_date BETWEEN ? AND ? GROUP BY category ORDER BY t DESC");
$s->execute([$from, $to]);
$bycat = $s->fetchAll();
$cats = db()->query("SELECT DISTINCT category FROM ca_expenses UNION SELECT 'Rent' UNION SELECT 'Electricity' UNION SELECT 'Salaries' UNION SELECT 'Fuel' UNION SELECT 'Stationery' UNION SELECT 'Internet' UNION SELECT 'Owner drawings'")->fetchAll(PDO::FETCH_COLUMN);
$total = array_sum(array_column($bycat, 't'));
page_header('Expenses');
?>
<div class="grid g2 mb">
  <details class="card" open><summary>Add expense</summary>
    <form method="post" enctype="multipart/form-data"><?= csrf_field() ?>
      <div class="row"><div class="f"><label>Category</label><input name="category" list="cats" required></div>
        <div class="f"><label>Amount</label><input type="number" step="any" name="amount" required></div></div>
      <datalist id="cats"><?php foreach ($cats as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>
      <div class="row"><div class="f"><label>Paid from</label><select name="account"><?php foreach (bank_accounts() as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
        <div class="f"><label>Date</label><input type="date" name="date" value="<?= today() ?>"></div></div>
      <div class="row"><div class="f"><label>Vendor</label><input name="vendor"></div><div class="f"><label>Note</label><input name="note"></div></div>
      <div class="f"><label>Bill photo (optional)</label><input type="file" name="receipt" accept="image/*,application/pdf"></div>
      <div class="between"><button class="btn">Save</button><a href="agent.php" class="sm">📷 Let AI read the bill instead →</a></div>
    </form>
  </details>
  <div class="card">
    <div class="between"><h2>By category</h2><b><?= money($total) ?></b></div>
    <?php foreach ($bycat as $c): ?>
      <div style="margin-bottom:10px"><div class="between"><span><?= e($c['category']) ?></span><b><?= money($c['t']) ?></b></div>
      <div class="bar"><i style="width:<?= $total ? round($c['t'] / $total * 100) : 0 ?>%;background:linear-gradient(90deg,#fb923c,#d71f2b)"></i></div></div>
    <?php endforeach; ?>
    <?php if (!$bycat): ?><p class="muted">No expenses in this period.</p><?php endif; ?>
  </div>
</div>
<div class="card">
  <form class="row mb"><div class="f"><label>From</label><input type="date" name="from" value="<?= e($from) ?>"></div>
    <div class="f"><label>To</label><input type="date" name="to" value="<?= e($to) ?>"></div><button class="btn-ghost f">Filter</button></form>
  <div class="tbl-wrap"><table>
    <tr><th>Date</th><th>Category</th><th>Vendor / note</th><th>Paid from</th><th class="n">Amount</th><th></th></tr>
    <?php foreach ($rows as $r): ?>
      <tr class="<?= $r['voided'] ? 'void' : '' ?>">
        <td><?= date('d M', strtotime($r['expense_date'])) ?></td><td><?= e($r['category']) ?></td>
        <td><?= e(trim($r['vendor'] . ' ' . $r['note'])) ?> <?= $r['receipt_path'] ? '<a href="' . e($r['receipt_path']) . '" target="_blank">🧾</a>' : '' ?></td>
        <td><?= e($r['acc']) ?></td><td class="n"><b><?= money($r['amount']) ?></b></td>
        <td class="n"><?php if (!$r['voided']): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="void"><input type="hidden" name="id" value="<?= $r['id'] ?>">
          <button class="btn-ghost sm" data-confirm="Void this expense? It stays in the audit log.">Void</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
</div>
<?php page_footer();
