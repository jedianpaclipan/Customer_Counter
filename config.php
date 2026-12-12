
<?php
if (isset($conn) && $conn instanceof PDO) return;

date_default_timezone_set('Asia/Manila');

try {
    // ONLINE: Render environment variables
    if (getenv('DB_HOST') !== false) {
        $host = getenv('DB_HOST');
        $port = getenv('DB_PORT') ?: '5432';
        $dbname = getenv('DB_NAME') ?: 'postgres';
        $user = getenv('DB_USER');
        $password = getenv('DB_PASSWORD');

        if (!$user || !$password) {
            throw new RuntimeException('Missing database environment variables');
        }

    } else {
        // LOCAL: Existing XAMPP settings
        $settingsFile = 'C:/xampp/private/customer-counter-cloud/database.json';

        if (!is_readable($settingsFile)) {
            throw new RuntimeException('Missing local database settings');
        }

        $settings = json_decode(
            file_get_contents($settingsFile),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $host = $settings['host'];
        $port = $settings['port'] ?? '5432';
        $dbname = $settings['dbname'] ?? 'postgres';
        $user = $settings['user'];
        $password = $settings['password'];
    }

    $dsn = "pgsql:host=$host;port=$port;dbname=$dbname;sslmode=require;connect_timeout=10";

    $conn = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);

    $conn->exec("SET TIME ZONE 'Asia/Manila'");

} catch (Throwable $error) {
    error_log('Customer Counter database connection failed: ' . $error->getMessage());

    http_response_code(503);
    exit('Customer Counter is temporarily unavailable. Please check the database connection settings.');
}
