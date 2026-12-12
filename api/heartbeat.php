<?php
require __DIR__ . '/device.php';

const MODES = ['OPEN', 'ARMING', 'ARMED', 'ALARM'];

// mode: one of MODES; seconds: exit countdown 0-30; token: empty or 16 hex characters.
function valid_telemetry($mode, $seconds, $token): bool
{
    return in_array($mode, MODES, true)
        && $seconds !== false && $seconds >= 0 && $seconds <= 30
        && is_string($token) && preg_match('/\A(?:[0-9a-f]{16})?\z/', $token) === 1;
}

$device = device_for_request();
$id = $device['device_id'];
$mode = $_POST['mode'] ?? null;  // older firmware sends no telemetry

if ($mode !== null) {
    $seconds = filter_var($_POST['remaining'] ?? null, FILTER_VALIDATE_INT);
    $token = $_POST['motion'] ?? '';
    if (!valid_telemetry($mode, $seconds, $token)) reject('Invalid telemetry');

    // A change made at the doorway itself (Serial Monitor) is copied to the dashboard setting.
    // Skipped after a gap in heartbeats (reboot or outage), so a power cycle keeps the armed state.
    $wasArmed = in_array($device['reported_mode'], ['ARMING', 'ARMED', 'ALARM'], true);
    $nowArmed = $mode !== 'OPEN';
    if ($device['seen_recently'] && $wasArmed !== $nowArmed && (bool)$device['alarm_armed'] !== $nowArmed) {
        $stmt = $conn->prepare('UPDATE devices SET alarm_armed = ? WHERE device_id = ?');
        $stmt->execute([(int)$nowArmed, $id]);
        $stmt = $conn->prepare('INSERT INTO alarm_events (device_id, event_type) VALUES (?, ?)');
        $stmt->execute([$id, $nowArmed ? 'ARMED' : 'DISARMED']);
        $device['alarm_armed'] = $nowArmed;
    }

    $stmt = $conn->prepare("UPDATE devices SET reported_mode=?, mode_seen=NOW(),
        exit_until=CASE WHEN ?='ARMING' THEN LOCALTIMESTAMP + CAST(? AS integer) * INTERVAL '1 second' END,
        motion_seen=CASE WHEN ?<>'' AND motion_token IS DISTINCT FROM ? THEN LOCALTIMESTAMP ELSE motion_seen END,
        motion_token=CASE WHEN ?='' THEN motion_token ELSE CAST(? AS varchar) END WHERE device_id=?");
    $stmt->execute([$mode, $mode, $seconds, $token, $token, $token, $token, $id]);
}
mark_seen($id);

$stmt = $conn->prepare('SELECT inside_count, reset_id FROM public.doorway_occupancy WHERE device_id=?');
$stmt->execute([$id]);
$occupancy = $stmt->fetch() ?: [];

accept('Heartbeat received', 200, [
    'inside_count' => (int)($occupancy['inside_count'] ?? 0),
    'reset_id'     => (int)($occupancy['reset_id'] ?? 0),
    'alarm'        => $device['alarm_armed'] ? 'armed' : 'disarmed',
]);
