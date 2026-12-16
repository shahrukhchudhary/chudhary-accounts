<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        if (post('action') === 'void') {
            void_entry((int)post('id'), post('reason') ?: 'Voided from journal');
            flash('Entry reversed. Original kept in the log.', 'warn');
        } elseif (post('action') === 'manual') {
            $amt = (float)post('amount');
            if (post('dr') === post('cr')) throw new AccountingError('Debit and credit accounts must be different.');
            post_journal(post('date') ?: today(), post('memo') ?: 'Manual journal', [
                ['account_id' => (int)post('dr'), 'debit' => $amt],
                ['account_id' => (int)post('cr'), 'credit' => $amt],
            ], 'manual', null);
            audit('journal', 'Manual entry: ' . post('memo') . ' ' . money($amt));
            flash('Journal entry posted ✓');
        }
    } catch (AccountingError $e) { flash($e->getMessage(), 'err'); }
    redirect('journal.php');
}

$from = $_GET['from'] ?? date('Y-m-01', strtotime('-1 month'));
$to = $_GET['to'] ?? today();
$s = db()->prepare("SELECT e.*, u.name uname FROM ca_journal_entries e LEFT JOIN ca_users u ON u.id = e.created_by WHERE e.entry_date BETWEEN ? AND ? ORDER BY e.entry_date DESC, e.id DESC LIMIT 300");
$s->execute([$from, $to]);
$entries = $s->fetchAll();
$lines = [];
if ($entries) {
    $ids = implode(',', array_map('intval', array_column($entries, 'id')));
    foreach (db()->query("SELECT l.*, a.name FROM ca_journal_lines l JOIN ca_accounts a ON a.id = l.account_id WHERE l.entry_id IN ($ids) ORDER BY l.debit DESC, l.id") as $l) $lines[$l['entry_id']][] = $l;
}
$accounts = db()->query("SELECT id, name, type FROM ca_accounts WHERE active = 1 ORDER BY type, name")->fetchAll();
// trial balance
$tb = db()->query("SELECT a.name, a.type, COALESCE(SUM(l.debit),0) d, COALESCE(SUM(l.credit),0) c FROM ca_accounts a LEFT JOIN ca_journal_lines l ON l.account_id = a.id GROUP BY a.id, a.name, a.type HAVING d <> 0 OR c <> 0 ORDER BY FIELD(a.type,'asset','liability','equity','income','expense'), a.name")->fetchAll();
page_header('Journal');
?>
<div class="grid g2 mb">
  <details class="card"><summary>Manual journal entry</summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="manual">
      <div class="row"><div class="f"><label>Debit</label><select name="dr"><?php foreach ($accounts as $a): ?><option value="<?= $a['id'] ?>"><?= e($a['name']) ?> (<?= $a['type'] ?>)</option><?php endforeach; ?></select></div>
        <div class="f"><label>Credit</label><select name="cr"><?php foreach ($accounts as $a): ?><option value="<?= $a['id'] ?>"><?= e($a['name']) ?> (<?= $a['type'] ?>)</option><?php endforeach; ?></select></div></div>
      <div class="row"><div class="f"><label>Amount</label><input type="number" step="any" name="amount" required></div><div class="f"><label>Date</label><input type="date" name="date" value="<?= today() ?>"></div></div>
      <div class="f"><label>Memo</label><input name="memo" required></div>
      <button class="btn">Post</button>
    </form>
  </details>
  <details class="card"><summary>Trial balance</summary>
    <table><tr><th>Account</th><th class="n">Debit</th><th class="n">Credit</th></tr>
      <?php $td = $tc = 0; foreach ($tb as $t): $n = $t['d'] - $t['c']; $n > 0 ? $td += $n : $tc -= $n; ?>
        <tr><td><?= e($t['name']) ?> <small><?= $t['type'] ?></small></td><td class="n"><?= $n > 0 ? money($n) : '' ?></td><td class="n"><?= $n < 0 ? money(-$n) : '' ?></td></tr>
      <?php endforeach; ?>
      <tr><td><b>Total</b></td><td class="n"><b><?= money($td) ?></b></td><td class="n"><b><?= money($tc) ?></b></td></tr>
    </table>
  </details>
</div>
<div class="card">
  <form class="row mb"><div class="f"><label>From</label><input type="date" name="from" value="<?= e($from) ?>"></div>
    <div class="f"><label>To</label><input type="date" name="to" value="<?= e($to) ?>"></div><button class="btn-ghost f">Filter</button></form>
  <div class="tbl-wrap"><table>
    <tr><th>#</th><th>Date</th><th>Entry</th><th class="n">Debit</th><th class="n">Credit</th><th></th></tr>
    <?php foreach ($entries as $e): ?>
      <tr class="<?= $e['voided'] ? 'void' : '' ?>" style="background:#fafafc">
        <td><small>#<?= $e['id'] ?></small></td><td><?= date('d M y', strtotime($e['entry_date'])) ?></td>
        <td colspan="3"><b><?= e($e['memo']) ?></b> <?= $e['source'] === 'ai' ? '<span class="pill ai">by AI agent</span>' : '' ?> <?= $e['reverses_id'] ? '<span class="pill mute">reversal</span>' : '' ?> <small><?= e($e['uname']) ?></small></td>
        <td class="n"><?php if (!$e['voided'] && !$e['reverses_id']): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="void"><input type="hidden" name="id" value="<?= $e['id'] ?>">
          <button class="btn-ghost sm" data-confirm="Reverse entry #<?= $e['id'] ?>?">Void</button></form><?php endif; ?></td>
      </tr>
      <?php foreach ($lines[$e['id']] ?? [] as $l): ?>
        <tr class="<?= $e['voided'] ? 'void' : '' ?>"><td></td><td></td><td style="padding-left:<?= $l['credit'] > 0 ? 34 : 14 ?>px"><?= $l['debit'] > 0 ? 'Dr' : 'Cr' ?> <?= e($l['name']) ?></td>
          <td class="n"><?= $l['debit'] > 0 ? money($l['debit']) : '' ?></td><td class="n"><?= $l['credit'] > 0 ? money($l['credit']) : '' ?></td><td></td></tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </table></div>
</div>
<?php page_footer();
