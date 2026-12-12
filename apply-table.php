<?php
if (PHP_SAPI !== 'cli') exit;
$dir = 'C:/xampp/htdocs/customer-counter-cloud/';
$path = $dir . 'dashboard.php';
$text = file_get_contents($path);
if ($text === false) exit(1);
$include = "<?php include __DIR__ . '/busiest-table.php'; ?>";
if (strpos($text, $include) === false) {
    $text = preg_replace('~<dl class="period-list">.*?</dl>~s', $include, $text, -1, $matches);
    if ($matches !== 1 || substr_count($text, '</head>') !== 1) exit("Dashboard layout differs. Update stopped.\n");
    $text = str_replace('</head>', '<link rel="stylesheet" href="busiest-table.css?v=1"></head>', $text);
    $backup = tempnam(sys_get_temp_dir(), 'dashboard-');
    if (!$backup || !copy($path, $backup)) exit("Backup failed.\n");
    echo "Original dashboard backup: $backup\n";
}
foreach (['busiest-table.css','busiest-table.php'] as $name) {
    if (!copy(__DIR__ . '/' . $name, $dir . $name)) exit(1);
}
if (file_put_contents($path, $text, LOCK_EX) === false) exit(1);
echo "Busiest periods table installed. Refresh the dashboard.\n";
