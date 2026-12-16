<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$COUNTRIES = [
    'Pakistan' => ['🇵🇰', 'PKR'], 'UAE' => ['🇦🇪', 'AED'], 'Saudi Arabia' => ['🇸🇦', 'SAR'], 'United Kingdom' => ['🇬🇧', 'GBP'],
    'Europe (Eurozone)' => ['🇪🇺', 'EUR'], 'United States' => ['🇺🇸', 'USD'], 'Canada' => ['🇨🇦', 'CAD'], 'Turkey' => ['🇹🇷', 'TRY'],
    'Qatar' => ['🇶🇦', 'QAR'], 'Oman' => ['🇴🇲', 'OMR'], 'Denmark' => ['🇩🇰', 'DKK'], 'Sweden' => ['🇸🇪', 'SEK'], 'China' => ['🇨🇳', 'CNY'], 'Other' => ['🌐', ''],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $a = post('action');
        if ($a === 'add') {
            add_bank_account(post('name'), post('bank_name'), post('country'), post('currency'), post('account_no'), (float)post('opening'));
            flash('Account added ✓');
        } elseif ($a === 'transfer') {
            $r = transfer_funds(post('from'), post('to'), post('amount'), post('date') ?: null, 'web', post('note'));
            flash("Moved " . money($r['amount']) . " {$r['from']} → {$r['to']} ✓");
        } elseif ($a === 'capital') {
            $acc = find_bank_account(post('account'));
            $isIn = post('dir') === 'in';
            post_journal(post('date') ?: today(), ($isIn ? 'Owner capital added' : 'Owner drawings') . (post('note') ? ' - ' . post('note') : ''), $isIn
                ? [['account_id' => $acc, 'debit' => (float)post('amount')], ['account_id' => sys_account('capital'), 'credit' => (float)post('amount')]]
                : [['account_id' => sys_account('drawings'), 'debit' => (float)post('amount')], ['account_id' => $acc, 'credit' => (float)post('amount')]], 'owner', null);
            audit('owner', ($isIn ? 'Capital in ' : 'Drawings ') . money(post('amount')));
            flash('Recorded ✓');
        }
    } catch (AccountingError $e) { flash($e->getMessage(), 'err'); }
    redirect('banking.php' . (isset($_GET['id']) ? '?id=' . (int)$_GET['id'] : ''));
}

$banks = bank_accounts();
$id = (int)($_GET['id'] ?? 0);

if ($id) {
    $acc = db()->query("SELECT * FROM ca_accounts WHERE id = $id AND is_bank = 1")->fetch();
    if (!$acc) redirect('banking.php');
    $s = db()->prepare("SELECT e.id, e.entry_date, e.memo, e.voided, e.source, l.debit, l.credit, l.reconciled FROM ca_journal_lines l JOIN ca_journal_entries e ON e.id = l.entry_id
        WHERE l.account_id = ? ORDER BY e.entry_date, e.id");
    $s->execute([$id]);
    $rows = $s->fetchAll();
    page_header($acc['name']);
    ?>
    <div class="grid g3 mb">
      <div class="card stat hero"><small><?= e($acc['bank_name'] ?: 'Account') ?> · <?= e($acc['currency']) ?></small><div class="v"><?= money(account_balance($id)) ?></div></div>
      <div class="card stat"><small>Country</small><div class="v" style="font-size:17px"><?= e($acc['country'] ?: '—') ?></div></div>
      <div class="card stat"><small>Account no.</small><div class="v" style="font-size:17px"><?= e($acc['account_no'] ?: '—') ?></div><a href="reconcile.php?account=<?= $id ?>" class="sm">Reconcile →</a></div>
    </div>
    <div class="card"><div class="tbl-wrap"><table>
      <tr><th>Date</th><th>Detail</th><th class="n">In</th><th class="n">Out</th><th class="n">Balance</th></tr>
      <?php $b = 0; foreach ($rows as $r): $b += $r['debit'] - $r['credit']; ?>
        <tr><td><?= date('d M y', strtotime($r['entry_date'])) ?></td>
          <td><?= e($r['memo']) ?> <?= $r['reconciled'] ? '<span class="pill ok">✓ matched</span>' : '' ?> <?= $r['source']==='ai' ? '<span class="pill ai">AI</span>' : '' ?></td>
          <td class="n" style="color:var(--ok)"><?= $r['debit'] > 0 ? money($r['debit']) : '' ?></td>
          <td class="n" style="color:var(--bad)"><?= $r['credit'] > 0 ? money($r['credit']) : '' ?></td>
          <td class="n"><b><?= money($b) ?></b></td></tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="5" class="muted">No transactions yet.</td></tr><?php endif; ?>
    </table></div></div>
    <?php page_footer(); exit;
}

page_header('Banking');
?>
<div class="grid g3 mb">
  <?php foreach ($banks as $b): ?>
    <a href="?id=<?= $b['id'] ?>" class="card stat" style="color:inherit">
      <small><?= e(($COUNTRIES[$b['country']][0] ?? '🏦') . ' ' . ($b['bank_name'] ?: $b['country'] ?: '')) ?> · <?= e($b['currency']) ?></small>
      <div style="font-weight:700;margin-top:4px"><?= e($b['name']) ?></div>
      <div class="v"><?= money(account_balance($b['id'])) ?></div>
    </a>
  <?php endforeach; ?>
</div>

<div class="grid g3">
  <details class="card"><summary>Add bank account</summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add">
      <div class="f"><label>Country</label><select name="country" id="ctry" onchange="document.getElementById('cur').value=this.selectedOptions[0].dataset.cur">
        <?php foreach ($COUNTRIES as $n => [$flag, $cur]): ?><option value="<?= e($n) ?>" data-cur="<?= $cur ?>"><?= $flag ?> <?= e($n) ?></option><?php endforeach; ?></select></div>
      <div class="f"><label>Bank</label><input name="bank_name" placeholder="Meezan, UBL, Emirates NBD…" required></div>
      <div class="f"><label>Short name</label><input name="name" placeholder="e.g. Meezan Bank" required></div>
      <div class="row"><div class="f"><label>Currency</label><input name="currency" id="cur" value="PKR"></div>
        <div class="f"><label>Opening balance</label><input type="number" step="any" name="opening" value="0"></div></div>
      <div class="f"><label>Account no. / IBAN</label><input name="account_no"></div>
      <button class="btn">Add account</button>
      <p><small>Amounts are kept in PKR in the books; currency is for reference.</small></p>
    </form>
  </details>
  <details class="card"><summary>Transfer between accounts</summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="transfer">
      <div class="f"><label>From</label><select name="from"><?php foreach ($banks as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
      <div class="f"><label>To</label><select name="to"><?php foreach (array_reverse($banks) as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
      <div class="row"><div class="f"><label>Amount</label><input type="number" step="any" name="amount" required></div><div class="f"><label>Date</label><input type="date" name="date" value="<?= today() ?>"></div></div>
      <div class="f"><label>Note</label><input name="note" placeholder="ATM, deposit…"></div>
      <button class="btn">Transfer</button>
    </form>
  </details>
  <details class="card"><summary>Owner capital / drawings</summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="capital">
      <div class="f"><label>Type</label><select name="dir"><option value="in">Capital added (owner puts money in)</option><option value="out">Drawings (owner takes money out)</option></select></div>
      <div class="f"><label>Account</label><select name="account"><?php foreach ($banks as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
      <div class="row"><div class="f"><label>Amount</label><input type="number" step="any" name="amount" required></div><div class="f"><label>Date</label><input type="date" name="date" value="<?= today() ?>"></div></div>
      <div class="f"><label>Note</label><input name="note"></div>
      <button class="btn">Record</button>
    </form>
  </details>
</div>
<?php page_footer();
