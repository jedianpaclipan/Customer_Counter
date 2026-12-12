<?php
$navLinks = [
    'dashboard.php' => 'Overview',
    'records.php' => 'Traffic records',
    'alarm-records.php' => 'Alarm records',
];
if (is_file(__DIR__ . '/staffing.php')) $navLinks['staffing.php'] = 'Staff deployment';
if (($_SESSION['role'] ?? '') === 'admin') $navLinks['users.php'] = 'Accounts';
$navCurrent = basename($_SERVER['SCRIPT_NAME']);
?>
<link rel="stylesheet" href="counter-layout.css?v=1">
<a class="skip cc-skip" href="#main">Skip to content</a>
<header class="cc-shell">
  <a class="cc-brand" href="dashboard.php"><span class="cc-mark" aria-hidden="true"><i></i><i></i><i></i></span>Customer Counter</a>
  <button class="cc-toggle" type="button" aria-expanded="false" aria-controls="cc-navigation" hidden>Menu</button>
  <nav id="cc-navigation" aria-label="Main navigation">
    <?php foreach ($navLinks as $navUrl => $navText): ?>
      <a href="<?= $navUrl ?>" <?= $navCurrent === $navUrl ? 'aria-current="page"' : '' ?>><?= $navText ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="cc-profile"><strong><?= htmlspecialchars($_SESSION['full_name'] ?? '', ENT_QUOTES) ?></strong><a href="logout.php">Sign out</a></div>
</header>
<div class="cc-bar"><span>Customer Counter</span><span aria-hidden="true">/</span><strong><?= htmlspecialchars($navLinks[$navCurrent] ?? 'Overview') ?></strong></div>
<script>
(() => {
  const shell = document.querySelector('.cc-shell');
  const toggle = shell.querySelector('.cc-toggle');
  toggle.hidden = false;
  shell.classList.add('interactive');
  toggle.addEventListener('click', () => {
    toggle.setAttribute('aria-expanded', String(toggle.getAttribute('aria-expanded') !== 'true'));
  });
})();
</script>
