<?php
function nav_items() {
    $n = [
        ['index.php', 'Home', 'M3 11l9-8 9 8M5 10v10h14V10'],
        ['agent.php', 'AI Agent', 'M12 3v3M7 8h10a3 3 0 013 3v5a3 3 0 01-3 3H7a3 3 0 01-3-3v-5a3 3 0 013-3zM9 13h.01M15 13h.01'],
        ['sales.php', 'Sales', 'M6 2h9l5 5v15H6zM14 2v6h6M9 13h6M9 17h6'],
        ['customers.php', 'Customers', 'M16 19v-1a4 4 0 00-4-4H7a4 4 0 00-4 4v1M9.5 10a3 3 0 100-6 3 3 0 000 6M21 19v-1a4 4 0 00-3-3.9M16 4.1a3 3 0 010 5.8'],
        ['suppliers.php', 'Suppliers', 'M3 7h11v10H3zM14 10h4l3 3v4h-7M7 20a2 2 0 100-4 2 2 0 000 4M17 20a2 2 0 100-4 2 2 0 000 4'],
        ['stock.php', 'Stock', 'M21 8l-9-5-9 5 9 5 9-5zM3 8v8l9 5 9-5V8M12 13v8'],
        ['expenses.php', 'Expenses', 'M4 4h16v16H4zM8 9h8M8 13h5M15 16h1'],
        ['banking.php', 'Banking', 'M3 10l9-6 9 6M5 10v8M9 10v8M15 10v8M19 10v8M3 20h18'],
        ['journal.php', 'Journal', 'M4 5h16M4 10h16M4 15h10M4 20h7'],
        ['reconcile.php', 'Reconcile', 'M4 7h12l-3-3M20 17H8l3 3'],
        ['audit.php', 'Audit log', 'M12 8v4l3 2M12 21a9 9 0 100-18 9 9 0 000 18'],
    ];
    if ((current_user()['role'] ?? '') === 'admin') {
        $n[] = ['users.php', 'Team', 'M12 12a4 4 0 100-8 4 4 0 000 8M4 21a8 8 0 0116 0'];
        $n[] = ['settings.php', 'Settings', 'M12 15a3 3 0 100-6 3 3 0 000 6M19.4 15a1.7 1.7 0 00.3 1.8l.1.1a2 2 0 11-2.8 2.8l-.1-.1a1.7 1.7 0 00-1.8-.3 1.7 1.7 0 00-1 1.5V21a2 2 0 11-4 0v-.1a1.7 1.7 0 00-1.1-1.5 1.7 1.7 0 00-1.8.3l-.1.1a2 2 0 11-2.8-2.8l.1-.1a1.7 1.7 0 00.3-1.8 1.7 1.7 0 00-1.5-1H3a2 2 0 110-4h.1a1.7 1.7 0 001.5-1.1 1.7 1.7 0 00-.3-1.8l-.1-.1a2 2 0 112.8-2.8l.1.1a1.7 1.7 0 001.8.3H9a1.7 1.7 0 001-1.5V3a2 2 0 114 0v.1a1.7 1.7 0 001 1.5 1.7 1.7 0 001.8-.3l.1-.1a2 2 0 112.8 2.8l-.1.1a1.7 1.7 0 00-.3 1.8V9a1.7 1.7 0 001.5 1H21a2 2 0 110 4h-.1a1.7 1.7 0 00-1.5 1z'];
    }
    return $n;
}

function icon($d, $cls = 'ic') {
    return '<svg class="' . $cls . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="' . $d . '"/></svg>';
}

function bot_svg($size = 40) {
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 64 64" aria-hidden="true">
      <line x1="32" y1="4" x2="32" y2="12" stroke="#2b2b33" stroke-width="2.5"/><circle cx="32" cy="5" r="3.5" fill="#e0242f"/>
      <rect x="10" y="12" width="44" height="34" rx="12" fill="#fff" stroke="#2b2b33" stroke-width="2.5"/>
      <rect x="16" y="19" width="32" height="18" rx="8" fill="#2b2b33"/>
      <rect x="21" y="25" width="7" height="5" rx="2.5" fill="#34d399"/><rect x="36" y="25" width="7" height="5" rx="2.5" fill="#34d399"/>
      <rect x="20" y="48" width="24" height="12" rx="5" fill="#fff" stroke="#2b2b33" stroke-width="2.5"/>
      <text x="32" y="57.5" text-anchor="middle" font-family="Arial" font-weight="700" font-size="9" fill="#e0242f">Rs</text>
    </svg>';
}

function page_header($title) {
    $u = current_user();
    $cur = basename($_SERVER['SCRIPT_NAME']);
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($title) ?> · Chudhary Accounts</title>
<meta name="theme-color" content="#fbf3e4">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/style.css?v=1">
</head>
<body>
<div class="bg-blobs"></div>
<aside class="side" id="side">
  <a class="brand" href="index.php"><?= bot_svg(34) ?><span><b>Chudhary</b><small>ACCOUNTS</small></span></a>
  <nav>
    <?php foreach (nav_items() as [$href, $label, $path]): ?>
      <a href="<?= $href ?>" class="<?= $cur === $href ? 'on' : '' ?>"><?= icon($path) ?><span><?= $label ?></span></a>
    <?php endforeach; ?>
  </nav>
  <div class="side-user">
    <div><b><?= e($u['name']) ?></b><small><?= e(ucfirst($u['role'])) ?></small></div>
    <a href="logout.php" class="btn-ghost sm">Logout</a>
  </div>
</aside>
<div class="scrim" onclick="document.body.classList.remove('nav-open')"></div>
<main class="main">
  <header class="top">
    <button class="burger" onclick="document.body.classList.add('nav-open')" aria-label="Menu"><?= icon('M4 7h16M4 12h16M4 17h16') ?></button>
    <h1><?= e($title) ?></h1>
    <a href="agent.php" class="ask-btn"><?= bot_svg(22) ?><span>Ask AI</span></a>
  </header>
  <?php foreach (flash() as [$t, $m]): ?><div class="flash <?= $t ?>"><?= e($m) ?></div><?php endforeach; ?>
<?php
}

function page_footer() {
    $cur = basename($_SERVER['SCRIPT_NAME']);
    ?>
  <footer class="foot">Software developed by <a href="https://wa.me/923236709920" target="_blank" rel="noopener">Shahrukh Chudhary</a></footer>
</main>
<nav class="bottom-nav">
  <?php foreach ([['index.php','Home','M3 11l9-8 9 8M5 10v10h14V10'],['sales.php','Sales','M6 2h9l5 5v15H6zM14 2v6h6'],['agent.php','','bot'],['stock.php','Stock','M21 8l-9-5-9 5 9 5 9-5zM3 8v8l9 5 9-5V8'],['banking.php','Banks','M3 10l9-6 9 6M5 10v8M19 10v8M3 20h18']] as [$h,$l,$p]): ?>
    <?php if ($p === 'bot'): ?>
      <a href="agent.php" class="bn-bot <?= $cur===$h?'on':'' ?>"><?= bot_svg(34) ?></a>
    <?php else: ?>
      <a href="<?= $h ?>" class="<?= $cur===$h?'on':'' ?>"><?= icon($p) ?><span><?= $l ?></span></a>
    <?php endif; ?>
  <?php endforeach; ?>
</nav>
<script src="assets/app.js?v=1"></script>
</body>
</html>
<?php
}
