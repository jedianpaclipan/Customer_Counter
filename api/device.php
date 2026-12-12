<?php
require __DIR__ . '/../config.php';
header('Content-Type: application/json');

function reply(string $message, int $code = 200, array $extra = []): void
{
    http_response_code($code);
    echo json_encode(['status' => $code >= 400 ? 'error' : 'ok', 'message' => $message] + $extra);
    exit;
}

// Commit the open transaction, then reply.
function accept(string $message, int $code = 200, array $extra = []): void
{
    global $conn;
    $conn->commit();
    reply($message, $code, $extra);
}

// Roll back the open transaction, then reply with an error.
function reject(string $message, int $code = 400): void
{
    global $conn;
    $conn->rollBack();
    reply($message, $code);
}

// Opens a transaction and locks the device row so writes for one doorway are serialized,
// including changes to its alarm setting. The caller must finish with accept() or reject().
function device_for_request(string $invalidMessage = 'Missing api_key'): array
{
    global $conn;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply('POST only', 405);

    $key = $_POST['api_key'] ?? '';
    if (!is_string($key) || $key === '') reply($invalidMessage, 400);

    $conn->beginTransaction();
    $stmt = $conn->prepare("SELECT device_id, alarm_armed, reported_mode,
        COALESCE(mode_seen > NOW() - INTERVAL '5 seconds', false) AS seen_recently
        FROM devices WHERE api_key = ? FOR UPDATE");
    $stmt->execute([$key]);
    $device = $stmt->fetch();
    if (!$device) reject('Unknown device', 401);
    return $device;
}

function mark_seen(int $id): void
{
    global $conn;
    $stmt = $conn->prepare("UPDATE devices SET last_sync = NOW(), status = 'online' WHERE device_id = ?");
    $stmt->execute([$id]);
}
