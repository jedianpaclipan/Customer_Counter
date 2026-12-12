<?php
require __DIR__ . '/common.php';
require_user();
if (!isset($alarmReport)) { http_response_code(404); exit; }
require __DIR__ . '/config.php';

$title = $alarmReport ? 'After-hours alarm records' : 'Traffic records';
$path = $alarmReport ? 'alarm-records.php' : 'records.php';
$types = $alarmReport
    ? ['TRIGGERED' => 'Motion alarm', 'ARMED' => 'Arm requested', 'DISARMED' => 'Disarm requested']
    : ['ENTRY' => 'Entry', 'EXIT' => 'Exit'];
$type = $_GET['type'] ?? '';
if (!is_string($type) || !isset($types[$type])) $type = '';
[$from, $to] = report_range();
$today = date('Y-m-d');
$weekStart = date('Y-m-d', strtotime('monday this week'));
$monthStart = date('Y-m-01');
if ($alarmReport && !isset($_GET['from'], $_GET['to'])) $from = date('Y-m-d', strtotime('-6 days'));

function link_to($path, $params) {
    return htmlspecialchars($path . '?' . http_build_query($params), ENT_QUOTES);
}
$table = $alarmReport ? 'alarm_events' : 'traffic_records';
$stamp = $alarmReport ? 'created_at' : 'recorded_at';
$id = $alarmReport ? 'alarm_id' : 'record_id';
$where = "r.$stamp >= ? AND r.$stamp < CAST(? AS date) + INTERVAL '1 day'";
if ($type !== '') $where .= ' AND r.event_type = ?';
function run_report($conn, $sql, $from, $to, $type) {
    $stmt = $conn->prepare($sql);
    $stmt->execute($type === '' ? [$from, $to] : [$from, $to, $type]);
    return $stmt;
}
$total = (int)run_report($conn, "SELECT COUNT(*) FROM $table r WHERE $where", $from, $to, $type)->fetchColumn();
$size = 25;
$pages = max(1, (int)ceil($total / $size));
$page = max(1, min($pages, (int)filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT)));
$offset = ($page - 1) * $size;
$detail = $alarmReport ? 'u.full_name' : 'r.sensor_sequence';
$join = $alarmReport ? 'LEFT JOIN users u ON u.user_id = r.user_id' : '';
$sql = "SELECT r.$stamp AS stamp, r.event_type, d.device_name, $detail AS detail
        FROM $table r JOIN devices d ON d.device_id = r.device_id $join
        WHERE $where ORDER BY r.$stamp DESC, r.$id DESC LIMIT $size OFFSET $offset";
$rows = run_report($conn, $sql, $from, $to, $type);
$params = compact('from', 'to', 'type');
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $title ?> · Customer Counter</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="reporting.css"></head>
<body><?php include __DIR__ . '/nav.php'; ?>
<main class="wrap" id="main"><h1><?= $title ?></h1>
<div class="box"><nav class="report-links" aria-label="Quick date ranges">
<?php foreach (['Today'=>$today, 'This week'=>$weekStart, 'This month'=>$monthStart] as $label=>$start): ?>
<a href="<?= link_to($path, ['from'=>$start,'to'=>$today,'type'=>$type]) ?>"><?= $label ?></a><?php endforeach; ?>
</nav><form method="get" class="report-controls">
<label>From<input type="date" name="from" required value="<?= $from ?>"></label>
<label>Through<input type="date" name="to" required value="<?= $to ?>"></label>
<label><?= $alarmReport ? 'Alarm activity' : 'Movement' ?><select name="type"><option value="">All</option>
<?php foreach ($types as $key=>$label): ?><option value="<?= $key ?>" <?= $key === $type ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
</select></label><button type="submit">Apply filters</button><a href="<?= $path ?>">Reset</a></form></div>
<section class="box"><div class="report-links"><strong><?= number_format($total) ?> matching records</strong>
<?php if (!$alarmReport && $_SESSION['role'] === 'admin'): ?><a href="<?= link_to('export.php', $params) ?>">Download filtered CSV</a><?php endif; ?></div>
<?php if (!$total): ?><p>No <?= $alarmReport ? 'alarm activity' : 'crossings' ?> in this range. Try an earlier start date.</p>
<?php else: ?><div class="scroll" tabindex="0" role="region" aria-label="<?= $title ?>"><table>
<thead><tr><th>Time (Manila)</th><th><?= $alarmReport ? 'Activity' : 'Movement' ?></th><th>Device</th><th><?= $alarmReport ? 'Requested by' : 'Sensor sequence' ?></th></tr></thead><tbody>
<?php foreach ($rows as $row): ?><tr><td><?= htmlspecialchars($row['stamp']) ?></td><td><?= htmlspecialchars($types[$row['event_type']] ?? $row['event_type']) ?></td>
<td><?= htmlspecialchars($row['device_name']) ?></td><td><?= htmlspecialchars($row['detail'] ?? ($row['event_type'] === 'TRIGGERED' ? 'Automatic' : '—')) ?></td></tr><?php endforeach; ?>
</tbody></table></div><nav class="report-links" aria-label="Record pages">
<?php if ($page > 1): ?><a href="<?= link_to($path,$params+['page'=>$page-1]) ?>">← Previous</a><?php endif; ?>
<span>Page <?= number_format($page) ?> of <?= number_format($pages) ?></span>
<?php if ($page < $pages): ?><a href="<?= link_to($path,$params+['page'=>$page+1]) ?>">Next →</a><?php endif; ?></nav><?php endif; ?></section></main></body></html>
