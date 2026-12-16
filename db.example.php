<?php
// ===== Database credentials =====
// Shares the POS database safely: all Chudhary Accounts tables start with "ca_".
$DB_HOST = 'localhost';
$DB_NAME = 'your_database';
$DB_USER = 'your_db_user';
$DB_PASS = 'your_db_password';

// Full public URL of this app, no trailing slash (used in WhatsApp invoice links)
$APP_URL = 'https://example.com/accounts';

// Timezone
date_default_timezone_set('Asia/Karachi');

try {
    $pdo = new PDO("mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4", $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+05:00'");
} catch (PDOException $e) {
    http_response_code(500);
    die('Database connection failed. Check db.php credentials.');
}
