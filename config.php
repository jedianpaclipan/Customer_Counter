<?php
if (isset($conn) && $conn instanceof PDO) return;  // already connected (common.php loads this first)

date_default_timezone_set('Asia/Manila');
$settingsFile = 'C:/xampp/private/customer-counter-cloud/database.json';
try {
    if (!is_readable($settingsFile)) throw new RuntimeException('Missing settings');
    $settings = json_decode(file_get_contents($settingsFile), true, 512, JSON_THROW_ON_ERROR);
    $dsn = 'pgsql:host=' . $settings['host'] . ';port=5432;dbname=postgres;sslmode=require;connect_timeout=10';
    $conn = new PDO($dsn, $settings['user'], $settings['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
    $conn->exec("SET TIME ZONE 'Asia/Manila'");
} catch (Throwable $error) {
    http_response_code(503);
    exit('Customer Counter could not connect to Supabase. Check the private database settings.');
}
