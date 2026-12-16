<?php
// Bank reconciliation: upload bank statement CSV, auto-match with books.
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

function parse_amount($s) {
    $s = trim((string)$s);
    if ($s === '') return 0.0;
    $neg = (strpos($s, '(') !== false) || preg_match('/^-|\bDR\b/i', $s);
    $n = (float)preg_replace('/[^0-9.]/', '', $s);
    return $neg ? -$n : $n;
}
function parse_date($s) {
    $s = trim($s);
    foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'd/m/y', 'd-M-Y', 'd M Y', 'm/d/Y', 'd-M-y'] as $f) {
        $d = DateTime::createFromFormat($f, $s);
        if ($d && $d->format($f) === $s) return $d->format('Y-m-d');
    }
    $t = strtotime($s);
    return $t ? date('Y-m-d', $t) : null;
}

$account = (int)($_GET['account'] ?? $_POST['account'] ?? (bank_accounts()[0]['id'] ?? 0));
$result = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (post('action') === 'confirm') {
        $ids = array_map('intval', $_SESSION['recon_match'] ?? []);
        if ($ids) {
            db()->exec("UPDATE ca_journal_lines SET reconciled = 1 WHERE id IN (" . implode(',', $ids) . ")");
            audit('reconcile', count($ids) . ' bank lines matched for account #' . $account);
            flash(count($ids) . ' entries marked as matched ✓');
        }
        unset($_SESSION['recon_match']);
        redirect('reconcile.php?account=' . $account);
    }
    try {
        if (empty($_FILES['csv']['tmp_name'])) throw new AccountingError('Choose a CSV file.');
        $fh = fopen($_FILES['csv']['tmp_name'], 'r');
        $head = null; $rows = [];
        while (($r = fgetcsv($fh)) !== false) {
            if (!$head) {
                $low = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), $r);
                if (preg_grep('/date/', $low)) $head = $low;
                continue;
            }
            $row = [];
            foreach ($head as $i => $h) $row[$h] = $r[$i] ?? '';
            $rows[] = $row;
        }
        fclose($fh);
        if (!$head) throw new AccountingError('Could not find a header row with a "Date" column.');
        $col = function ($pat) use ($head) { foreach ($head as $h) if (preg_match($pat, $h)) return $h; return null; };
        $cDate = $col('/date/'); $cDesc = $col('/desc|narration|detail|particular|remark|memo/');
        $cAmt = $col('/^amount$|amount \(|^amt/'); $cIn = $col('/credit|deposit|\bin\b|received/'); $cOut = $col('/debit|withdraw|\bout\b|paid/');

        $stmt = [];
        foreach ($rows as $r) {
            $d = parse_date($r[$cDate] ?? '');
            if (!$d) continue;
            $amt = $cAmt ? parse_amount($r[$cAmt]) : (parse_amount($r[$cIn] ?? '') - abs(parse_amount($r[$cOut] ?? '')));
            if ($amt == 0) continue;
            $stmt[] = ['date' => $d, 'desc' => $cDesc ? $r[$cDesc] : '', 'amount' => $amt];
        }
        if (!$stmt) throw new AccountingError('No transactions found in the file.');
        $min = min(array_column($stmt, 'date')); $max = max(array_column($stmt, 'date'));
        $q = db()->prepare("SELECT l.id, l.debit, l.credit, e.entry_date, e.memo FROM ca_journal_lines l JOIN ca_journal_entries e ON e.id = l.entry_id
            WHERE l.account_id = ? AND l.reconciled = 0 AND e.entry_date BETWEEN DATE_SUB(?, INTERVAL 5 DAY) AND DATE_ADD(?, INTERVAL 5 DAY)");
        $q->execute([$account, $min, $max]);
        $book = $q->fetchAll();
        $used = [];
        foreach ($stmt as &$s) {
            $best = null; $bestGap = 99;
            foreach ($book as $b) {
                if (isset($used[$b['id']])) continue;
                $bamt = $b['debit'] - $b['credit'];
                if (abs($bamt - $s['amount']) > 0.009) continue;
                $gap = abs((strtotime($b['entry_date']) - strtotime($s['date'])) / 86400);
                if ($gap <= 5 && $gap < $bestGap) { $best = $b; $bestGap = $gap; }
            }
            $s['match'] = $best;
            if ($best) $used[$best['id']] = true;
        }
        unset($s);
        $unmatchedBook = array_values(array_filter($book, fn($b) => !isset($used[$b['id']]) && $b['entry_date'] >= $min && $b['entry_date'] <= $max));
        $_SESSION['recon_match'] = array_keys($used);
        $result = ['stmt' => $stmt, 'book' => $unmatchedBook];
    } catch (AccountingError $e) { flash($e->getMessage(), 'err'); redirect('reconcile.php?account=' . $account); }
}

page_header('Reconcile');
?>
<form method="post" enctype="multipart/form-data" class="card mb"><?= csrf_field() ?>
  <div class="row">
    <div class="f"><label>Account</label><select name="account"><?php foreach (bank_accounts() as $b): ?><option value="<?= $b['id'] ?>" <?= $b['id'] == $account ? 'selected' : '' ?>><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
    <div class="f"><label>Bank statement (CSV)</label><input type="file" name="csv" accept=".csv,text/csv" required></div>
    <button class="btn f">Match</button>
  </div>
  <small>CSV needs a Date column plus either Amount (+in / −out) or Debit/Credit (Withdrawal/Deposit) columns. Most Pakistani bank apps can export this.</small>
</form>

<?php if ($result):
  $m = count(array_filter($result['stmt'], fn($s) => $s['match'])); $all = count($result['stmt']); ?>
  <div class="grid g3 mb">
    <div class="card stat <?= $m === $all && !$result['book'] ? 'hero' : '' ?>"><small>Matched</small><div class="v"><?= $m ?> / <?= $all ?></div></div>
    <div class="card stat"><small>In bank, not in books</small><div class="v neg"><?= $all - $m ?></div></div>
    <div class="card stat"><small>In books, not in bank</small><div class="v neg"><?= count($result['book']) ?></div></div>
  </div>
  <div class="card mb"><div class="between"><h2>Bank statement vs books</h2>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="account" value="<?= $account ?>"><button class="btn ok sm">Mark <?= $m ?> as matched</button></form></div>
    <div class="tbl-wrap"><table>
      <tr><th>Date</th><th>Bank says</th><th class="n">Amount</th><th>Books</th></tr>
      <?php foreach ($result['stmt'] as $s): ?>
        <tr class="<?= $s['match'] ? '' : 'low' ?>"><td><?= date('d M', strtotime($s['date'])) ?></td><td><?= e($s['desc']) ?></td>
          <td class="n"><b style="color:<?= $s['amount'] > 0 ? 'var(--ok)' : 'var(--bad)' ?>"><?= money($s['amount']) ?></b></td>
          <td><?= $s['match'] ? '<span class="pill ok">✓</span> ' . e($s['match']['memo']) : '<span class="pill bad">Missing</span> <a href="agent.php" class="sm">Record via AI</a>' ?></td></tr>
      <?php endforeach; ?>
    </table></div>
  </div>
  <?php if ($result['book']): ?>
  <div class="card"><h2>In books but not on statement</h2><table>
    <?php foreach ($result['book'] as $b): ?><tr><td><?= date('d M', strtotime($b['entry_date'])) ?></td><td><?= e($b['memo']) ?></td><td class="n"><?= money($b['debit'] - $b['credit']) ?></td></tr><?php endforeach; ?>
  </table></div>
  <?php endif; ?>
<?php else:
  $acc = $account ? db()->query("SELECT name FROM ca_accounts WHERE id = $account")->fetchColumn() : '';
  $un = db()->prepare("SELECT COUNT(*) FROM ca_journal_lines WHERE account_id = ? AND reconciled = 0"); $un->execute([$account]); ?>
  <div class="card"><p class="muted"><?= e($acc) ?>: <b><?= $un->fetchColumn() ?></b> book entries not yet matched with a bank statement.</p></div>
<?php endif; ?>
<?php page_footer();
