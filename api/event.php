<?php
require __DIR__ . '/device.php';
$device = device_for_request('Missing or invalid data');

$input = $_POST['event_type'] ?? '';
$type = is_string($input) ? strtoupper($input) : '';
if (!in_array($type, ['ENTRY', 'EXIT'], true)) reject('Missing or invalid data');

$sequence = $type === 'ENTRY' ? 'A-B' : 'B-A';
$stmt = $conn->prepare('INSERT INTO traffic_records (device_id, event_type, sensor_sequence, recorded_at) VALUES (?, ?, ?, NOW())');
$stmt->execute([$device['device_id'], $type, $sequence]);
mark_seen($device['device_id']);

accept('Event saved');
