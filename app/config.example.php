<?php
declare(strict_types=1);

return [
    'dsn' => 'mysql:host=MYSQL_HOST;dbname=MYSQL_DATABASE;charset=utf8mb4',
    'db_user' => 'MYSQL_USERNAME',
    'db_password' => 'MYSQL_PASSWORD',
    'admin_user' => 'admin',
    'admin_password_hash' => '',
    // Set true for public scans after the Academy approves photo display.
    'public_photos' => false,
    // Set false on hosting plans that allow only browser-rendered pages.
    'enable_json_api' => true,
    'photo_directory' => dirname(__DIR__) . '/storage/photos',
];
