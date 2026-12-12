<?php
// Session cookie flags must be set before session_start().
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']),
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
header('Cache-Control: no-store');
require __DIR__ . '/config.php';  // sets $conn; later `require config.php` calls return early

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

const ACCOUNT_RECHECK_S = 30;  // how often a logged-in account is re-checked in the database

function require_user($admin = false) {
    global $conn;
    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php');
        exit;
    }

    // Deactivated or demoted accounts lose access without having to log out first.
    if (time() - ($_SESSION['checked_at'] ?? 0) > ACCOUNT_RECHECK_S) {
        $stmt = $conn->prepare("SELECT full_name, role FROM users WHERE user_id = ? AND status = 'active'");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
        if (!$user) {
            $_SESSION = [];
            session_destroy();
            header('Location: login.php');
            exit;
        }
        $_SESSION['full_name'] = $user['full_name'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['checked_at'] = time();
    }

    if ($admin && $_SESSION['role'] !== 'admin') {
        http_response_code(403);
        exit('Admin access required.');
    }
}

function csrf_field() {
    echo '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}

function check_csrf() {
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
        http_response_code(403);
        exit('Please reload the form and try again.');
    }
}

function report_date($value) {
    $date = is_string($value) ? DateTime::createFromFormat('!Y-m-d', $value) : false;
    return $date && $date->format('Y-m-d') === $value ? $value : date('Y-m-d');
}

function report_range() {
    $from = report_date($_GET['from'] ?? null);
    $to = report_date($_GET['to'] ?? null);
    return $from > $to ? [$to, $from] : [$from, $to];
}
