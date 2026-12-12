<?php
require __DIR__ . '/device.php';
$device = device_for_request();

// Accept when the web armed the alarm, or when the device itself reports being armed.
// A local ARM typed in the Serial Monitor does not change devices.alarm_armed.
$armed = $device['alarm_armed'] || in_array($device['reported_mode'], ['ARMED', 'ALARM'], true);
if (!$armed) accept('Ignored: alarm is not armed');

// Skip if a trigger was already logged in the last 30 seconds
$stmt = $conn->prepare("SELECT COUNT(*) FROM alarm_events
    WHERE device_id = ? AND event_type = 'TRIGGERED' AND created_at >= NOW() - INTERVAL '30 seconds'");
$stmt->execute([$device['device_id']]);
if ((int)$stmt->fetchColumn() > 0) accept('Ignored: recently logged');

$stmt = $conn->prepare("INSERT INTO alarm_events (device_id, event_type) VALUES (?, 'TRIGGERED')");
$stmt->execute([$device['device_id']]);
mark_seen($device['device_id']);

accept('Alarm trigger logged');
