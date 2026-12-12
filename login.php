<?php
require __DIR__ . '/common.php';  // session (with cookie flags) and $conn

$error = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = $conn->prepare(
        "SELECT user_id, full_name, password_hash, role FROM users
         WHERE username = ? AND status = 'active'"
    );
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user_id']    = $user['user_id'];
        $_SESSION['full_name']  = $user['full_name'];
        $_SESSION['role']       = $user['role'];
        $_SESSION['checked_at'] = time();
        header('Location: dashboard.php');
        exit;
    }
    $error = true;
}

$page = file_get_contents(__DIR__ . '/index.html');
echo str_replace('<!--feedback-->', $error ? '<p role="alert">Wrong username or password.</p>' : '', $page);
