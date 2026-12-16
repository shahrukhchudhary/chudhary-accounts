<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
$who = $_GET['who'] ?? '';
$via = $_GET['via'] ?? '';
$sql = "SELECT * FROM ca_audit_log WHERE 1"; $a = [];
if ($who !== '') { $sql .= " AND actor LIKE ?"; $a[] = "%$who%"; }
if ($via !== '') { $sql .= " AND via = ?"; $a[] = $via; }
$sql .= " ORDER BY id DESC LIMIT 500";
$s = db()->prepare($sql); $s->execute($a);
$rows = $s->fetchAll();
$actors = db()->query("SELECT DISTINCT actor FROM ca_audit_log ORDER BY actor")->fetchAll(PDO::FETCH_COLUMN);
$colors = ['#16a34a', '#9333ea', '#d71f2b', '#2563eb', '#ea580c', '#0891b2'];
page_header('Audit log');
?>
<div class="card">
  <div class="between mb">
    <form class="row"><div class="f"><select name="who" onchange="this.form.submit()"><option value="">Everyone</option><?php foreach ($actors as $ac): ?><option <?= $who === $ac ? 'selected' : '' ?>><?= e($ac) ?></option><?php endforeach; ?></select></div>
      <div class="f"><select name="via" onchange="this.form.submit()"><option value="">Web + AI + system</option><option value="ai" <?= $via==='ai'?'selected':'' ?>>AI agent only</option><option value="web" <?= $via==='web'?'selected':'' ?>>Web only</option><option value="cron" <?= $via==='cron'?'selected':'' ?>>System</option></select></div></form>
    <span class="pill ok">✓ Full log kept — nothing is ever hard-deleted</span>
  </div>
  <div class="tbl-wrap"><table>
    <tr><th>Kis ne (who)</th><th>Kya (what)</th><th>Kab (when)</th></tr>
    <?php foreach ($rows as $r): $col = $colors[crc32($r['actor']) % count($colors)]; ?>
      <tr class="<?= $r['action'] === 'void' ? 'hl' : '' ?>">
        <td style="white-space:nowrap"><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?= $col ?>;margin-right:6px"></span><b><?= e($r['actor']) ?></b></td>
        <td><?= $r['action'] === 'void' ? '<span class="pill bad">deleted/void</span> ' : '<small>' . e($r['action']) . '</small> ' ?><?= e($r['details']) ?></td>
        <td style="white-space:nowrap"><small><?= date('d M, h:i A', strtotime($r['created_at'])) ?></small></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
</div>
<?php page_footer();
