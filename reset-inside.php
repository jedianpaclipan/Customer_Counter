<?php
require __DIR__ . '/common.php';
require_user(true);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
check_csrf();
require __DIR__ . '/config.php';
$stmt = $conn->prepare("SELECT public.reset_doorway_inside(device_id) FROM public.devices
    WHERE device_id = (SELECT min(device_id) FROM public.devices)
    AND EXISTS (SELECT 1 FROM public.users WHERE user_id=? AND role='admin' AND status='active')");
$stmt->execute([$_SESSION['user_id']]);
if (!$stmt->fetch()) { http_response_code(403); exit('An active owner account and doorway are required.'); }
header('Location: dashboard.php',true,303);
exit;
