<?php
require __DIR__ . '/common.php';
require_user(true);
require __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
check_csrf();
$state = $_POST['state'] ?? '';
if (!in_array($state, ['arm', 'disarm'], true)) { http_response_code(400); exit('Invalid state'); }
$conn->beginTransaction();
$device = $conn->query('SELECT device_id, alarm_armed FROM devices ORDER BY device_id LIMIT 1 FOR UPDATE')->fetch();
if (!$device) { $conn->rollback(); http_response_code(409); exit('Register a device first.'); }
$arm = (int)($state === 'arm');
if ((int)$device['alarm_armed'] !== $arm) {
    $type = $arm ? 'ARMED' : 'DISARMED';
    $stmt = $conn->prepare('UPDATE devices SET alarm_armed = ? WHERE device_id = ?');
    $stmt->execute([$arm, $device['device_id']]);
    $stmt = $conn->prepare('INSERT INTO alarm_events (device_id, event_type, user_id) VALUES (?, ?, ?)');
    $stmt->execute([$device['device_id'], $type, $_SESSION['user_id']]);
}
$conn->commit();
header('Location: dashboard.php', true, 303);
exit;
