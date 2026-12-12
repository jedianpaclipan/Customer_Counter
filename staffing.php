<?php
require __DIR__ . '/common.php';
require_user();
require __DIR__ . '/config.php';
function sh($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function queryStaff($sql, $params) {
    global $conn;
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
$uid = (int)$_SESSION['user_id'];
$role = queryStaff("SELECT role FROM users WHERE user_id=? AND status='active'", [$uid])->fetchColumn();
if (!$role) { http_response_code(403); exit('Active account required.'); }
$admin = $role === 'admin';
$next = (new DateTimeImmutable())->modify('+1 hour');
$date = report_date($_GET['date'] ?? $next->format('Y-m-d'));
$hour = filter_var($_GET['hour'] ?? $next->format('G'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>23]]);
if ($hour === false) { http_response_code(400); exit('Choose an hour from 0 to 23.'); }
$slot = sprintf('%s %02d:00:00', $date, $hour);
$start = new DateTimeImmutable($slot);
$end = $start->modify('+1 hour');
$editable = $end > new DateTimeImmutable();
$url = 'staffing.php?' . http_build_query(['date'=>$date,'hour'=>$hour]);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_user(true);
    if (!$admin) { http_response_code(403); exit('Owner account required.'); }
    check_csrf();
    $action = $_POST['action'] ?? '';
    if (!$editable) $error = 'Choose a current or future hour.';
    elseif ($action === 'plan') {
        $threshold = filter_input(INPUT_POST,'threshold',FILTER_VALIDATE_INT);
        $target = filter_input(INPUT_POST,'target',FILTER_VALIDATE_INT);
        if ($threshold < 1 || $threshold > 10000 || $target < 1 || $target > 1000) $error = 'Enter a valid threshold and staffing target.';
        else queryStaff('INSERT INTO staffing_plans VALUES (?,?,?,?) ON CONFLICT (starts_at) DO UPDATE SET entry_threshold=excluded.entry_threshold,busy_target=excluded.busy_target,manual_rush=excluded.manual_rush',
            [$slot,$threshold,$target,isset($_POST['rush'])?'true':'false']);
    } elseif ($action === 'assign') {
        $staff = filter_input(INPUT_POST,'staff',FILTER_VALIDATE_INT);
        $duty = trim($_POST['duty'] ?? '');
        if (!$staff || !in_array($duty,['Cashier','Floor assistance','Doorway assistance'],true)) $error = 'Select a staff member and duty.';
        else {
            $added = queryStaff("INSERT INTO staff_assignments (starts_at,user_id,assigned_by,duty)
                SELECT ?,user_id,?,? FROM users WHERE user_id=? AND role='staff' AND status='active'
                ON CONFLICT DO NOTHING RETURNING user_id",[$slot,$uid,$duty,$staff])->fetchColumn();
            if (!$added) $error = 'That person is unavailable or already assigned for this hour.';
        }
    } elseif ($action === 'remove') {
        queryStaff('DELETE FROM staff_assignments WHERE starts_at=? AND user_id=?',[$slot,(int)($_POST['staff'] ?? 0)]);
    } else $error = 'Unknown action.';
    if (!$error) { header('Location: '.$url,true,303); exit; }
}
$select = 'SELECT u.full_name,a.user_id,a.duty,a.starts_at FROM staff_assignments a JOIN users u ON u.user_id=a.user_id ';
if ($admin) {
    $assigned = queryStaff($select.'WHERE starts_at=? ORDER BY u.full_name',[$slot])->fetchAll();
    $available = queryStaff("SELECT user_id,full_name FROM users u WHERE status='active' AND role='staff'
        AND NOT EXISTS (SELECT 1 FROM staff_assignments a WHERE a.user_id=u.user_id AND starts_at=?) ORDER BY full_name",[$slot])->fetchAll();
    $plan = queryStaff('SELECT entry_threshold,busy_target,manual_rush::integer AS rush FROM staffing_plans WHERE starts_at=?',[$slot])->fetch();
    $plan = $plan ?: ['entry_threshold'=>20,'busy_target'=>3,'rush'=>0];
    // Only completed, observed days count; an unobserved day could mean the device was offline.
    $cutoff = min($date,date('Y-m-d'));
    $history = queryStaff("SELECT COUNT(*) AS days, ROUND(AVG(n),1) AS avg_entries FROM (
        SELECT recorded_at::date, COUNT(*) FILTER (WHERE event_type='ENTRY' AND EXTRACT(HOUR FROM recorded_at)=?) AS n
        FROM traffic_records WHERE recorded_at >= CAST(? AS date) - 56 AND recorded_at < CAST(? AS date)
        AND EXTRACT(ISODOW FROM recorded_at)=EXTRACT(ISODOW FROM CAST(? AS date))
        GROUP BY recorded_at::date) d",[$hour,$cutoff,$cutoff,$date])->fetch();
    $busy = $plan['rush'] || ($history['days'] >= 3 && $history['avg_entries'] >= $plan['entry_threshold']);
    $gap = max(0,$plan['busy_target'] - count($assigned));
} else {
    $assigned = queryStaff($select.'WHERE a.user_id=? AND starts_at >= CAST(? AS date) AND starts_at < CAST(? AS date)+1 ORDER BY starts_at',[$uid,$date,$date])->fetchAll();
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Staff deployment · Customer Counter</title><link rel="stylesheet" href="style.css">
<body><?php include __DIR__.'/nav.php'; ?><main id="main" class="wrap">
<h1><?= $admin?'Staff deployment':'My assignments' ?></h1>
<form method="get"><label>Date (Manila) <input type="date" name="date" required value="<?= sh($date) ?>"></label>
<?php if ($admin): ?><label>Starting hour <select name="hour"><?php for ($h=0;$h<24;$h++): ?><option value="<?= $h ?>" <?= $hour===$h?'selected':'' ?>><?= sprintf('%02d:00',$h) ?></option><?php endfor ?></select></label><?php endif ?>
<button class="btn">View</button></form>
<?php if ($error): ?><p role="alert"><?= sh($error) ?></p><?php endif ?>
<?php if ($admin): ?><section class="box"><h2><?= $start->format('M j, H:i').' – '.$end->format('H:i') ?></h2>
<p><?= (int)$history['days'] ?> comparable days with recorded traffic in the last eight weeks.
<?php if ($history['days']): ?>Average entries this hour: <?= sh($history['avg_entries']) ?>.<?php endif ?></p>
<?php if ($history['days']<3): ?><p>Limited history. Mark an expected rush manually if needed.</p><?php endif ?>
<p><strong><?= $busy ? ($gap ? "Busy period expected. Assign $gap more." : 'Busy period covered.') : 'No rush flagged for this hour.' ?></strong>
<?= count($assigned) ?> assigned.</p>
<?php if ($editable): ?><form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="plan">
<label>Busy at this many entries per hour <input type="number" min="1" max="10000" name="threshold" value="<?= (int)$plan['entry_threshold'] ?>" required></label>
<label>Staff needed when busy <input type="number" min="1" max="1000" name="target" value="<?= (int)$plan['busy_target'] ?>" required></label>
<label><input type="checkbox" name="rush" <?= $plan['rush']?'checked':'' ?>> Expect a rush this hour</label>
<button class="btn">Save hour plan</button></form><?php endif ?></section>
<?php if ($editable && $available): ?><section class="box"><h2>Assign staff</h2><form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="assign">
<label>Staff member <select name="staff"><?php foreach ($available as $person): ?><option value="<?= (int)$person['user_id'] ?>"><?= sh($person['full_name']) ?></option><?php endforeach ?></select></label>
<label>Duty <select name="duty"><option>Cashier</option><option>Floor assistance</option><option>Doorway assistance</option></select></label>
<button class="btn">Assign for this hour</button></form></section>
<?php elseif ($editable): ?><p>All active staff are assigned, or no staff accounts exist. Check Accounts to add staff.</p><?php endif; endif ?>
<section class="box"><h2><?= $admin?'Assigned this hour':'Your schedule for '.sh($date) ?></h2>
<?php if (!$assigned): ?><p>No assignments yet.</p><?php endif ?>
<?php foreach ($assigned as $row): ?><p><strong><?= sh($row['full_name']) ?></strong> · <?= sh($row['duty']) ?> · <?= sh(substr($row['starts_at'],11,5)) ?> for one hour</p>
<?php if ($admin && $editable): ?><form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="remove"><input type="hidden" name="staff" value="<?= (int)$row['user_id'] ?>"><button class="btn">Remove <?= sh($row['full_name']) ?></button></form><?php endif; endforeach ?>
</section></main></body></html>
