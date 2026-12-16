<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
$p = financial_position();
$banks = bank_accounts();
$low = db()->query("SELECT name, qty, low_stock_at FROM ca_items WHERE active = 1 AND qty <= low_stock_at ORDER BY qty LIMIT 8")->fetchAll();
$due = db()->query("SELECT i.id, i.invoice_no, c.name, i.total - i.paid bal, i.due_date FROM ca_invoices i JOIN ca_customers c ON c.id = i.customer_id
    WHERE i.status IN ('unpaid','partial') ORDER BY i.due_date LIMIT 8")->fetchAll();
$recent = db()->query("SELECT * FROM ca_journal_entries ORDER BY id DESC LIMIT 8")->fetchAll();
// last 6 months sales for mini chart
$months = [];
for ($i = 5; $i >= 0; $i--) { $m = date('Y-m', strtotime("first day of -$i month")); $months[$m] = 0; }
$q = db()->prepare("SELECT DATE_FORMAT(e.entry_date,'%Y-%m') m, SUM(l.credit - l.debit) s FROM ca_journal_lines l JOIN ca_journal_entries e ON e.id = l.entry_id
    WHERE l.account_id = ? AND e.entry_date >= ? GROUP BY m");
$q->execute([sys_account('sales'), array_key_first($months) . '-01']);
foreach ($q->fetchAll() as $r) $months[$r['m']] = (float)$r['s'];
$max = max(1, max($months));

page_header('Home');
?>
<div class="grid g4 mb">
  <div class="card stat hero" style="grid-column:span 2">
    <div class="between"><small>Cash &amp; bank · <?= count($banks) ?> accounts</small>
      <span class="pill <?= is_balanced() ? 'ok' : 'bad' ?>"><?= is_balanced() ? 'Books balanced ✓' : 'Out of balance' ?></span></div>
    <div class="v"><?= money($p['cash_bank']) ?></div>
  </div>
  <div class="card stat"><small>Receivables</small><div class="v"><?= money($p['receivables']) ?></div></div>
  <div class="card stat"><small>Payables</small><div class="v"><?= money($p['payables']) ?></div></div>
  <div class="card stat"><small>Sales · <?= date('M') ?></small><div class="v pos"><?= money($p['sales_month']) ?></div></div>
  <div class="card stat"><small>Expenses · <?= date('M') ?></small><div class="v neg"><?= money($p['expenses_month']) ?></div></div>
  <div class="card stat"><small>Profit · <?= date('M') ?></small><div class="v <?= $p['profit_month'] >= 0 ? 'pos' : 'neg' ?>"><?= money($p['profit_month']) ?></div></div>
  <div class="card stat"><small>Stock value</small><div class="v"><?= money($p['stock_value']) ?></div></div>
</div>

<div class="grid g2 mb">
  <div class="card">
    <h2>Sales · last 6 months</h2>
    <div style="display:flex;align-items:flex-end;gap:10px;height:150px;padding-top:10px">
      <?php foreach ($months as $m => $v): ?>
        <div style="flex:1;text-align:center">
          <div title="<?= e(money($v)) ?>" style="height:<?= max(3, round($v / $max * 120)) ?>px;background:linear-gradient(180deg,#34d399,#16a34a);border-radius:8px 8px 3px 3px"></div>
          <small style="font-size:11px"><?= date('M', strtotime("$m-01")) ?></small>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="card">
    <h2>Bank balances</h2>
    <table><?php foreach ($banks as $b): ?>
      <tr><td><?= e($b['name']) ?> <small><?= e($b['currency']) ?></small></td><td class="n"><b><?= money(account_balance($b['id'])) ?></b></td></tr>
    <?php endforeach; ?></table>
  </div>
</div>

<div class="grid g3">
  <div class="card">
    <div class="between"><h2>Due from customers</h2><a href="customers.php" class="sm btn-ghost">All</a></div>
    <?php if (!$due): ?><p class="muted">No pending invoices 🎉</p><?php endif; ?>
    <table><?php foreach ($due as $d): $over = $d['due_date'] && $d['due_date'] < today(); ?>
      <tr><td><a href="invoice.php?id=<?= $d['id'] ?>"><?= e($d['invoice_no']) ?></a><br><small><?= e($d['name']) ?></small></td>
      <td class="n"><b><?= money($d['bal']) ?></b><br><span class="pill <?= $over ? 'bad' : 'warn' ?>"><?= $d['due_date'] ? date('d M', strtotime($d['due_date'])) : '—' ?></span></td></tr>
    <?php endforeach; ?></table>
  </div>
  <div class="card">
    <div class="between"><h2>Low stock</h2><a href="stock.php" class="sm btn-ghost">Stock</a></div>
    <?php if (!$low): ?><p class="muted">All items above minimum.</p><?php endif; ?>
    <table><?php foreach ($low as $l): ?>
      <tr><td><?= e($l['name']) ?></td><td class="n"><span class="pill bad"><?= +$l['qty'] ?> left</span></td></tr>
    <?php endforeach; ?></table>
  </div>
  <div class="card">
    <div class="between"><h2>Recent entries</h2><a href="journal.php" class="sm btn-ghost">Journal</a></div>
    <table><?php foreach ($recent as $r): ?>
      <tr class="<?= $r['voided'] ? 'void' : '' ?>"><td><?= e($r['memo']) ?><br><small><?= date('d M', strtotime($r['entry_date'])) ?></small> <?= $r['source'] === 'ai' ? '<span class="pill ai">AI</span>' : '' ?></td></tr>
    <?php endforeach; ?></table>
  </div>
</div>
<?php page_footer();
