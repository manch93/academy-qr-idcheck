<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../app/store.php';
require_once __DIR__ . '/../app/import.php';

$directory = $argv[1] ?? '';
if ($directory === '' || file_exists($directory) || !mkdir($directory, 0700, true)) {
    throw new RuntimeException('Use a new local demo directory.');
}
$photos = $directory . '/photos';
if (!mkdir($photos, 0700)) {
    throw new RuntimeException('Could not create the local demo photo directory.');
}
$password = bin2hex(random_bytes(8));
$config = [
    'dsn' => 'sqlite:' . $directory . '/cards.sqlite',
    'admin_user' => 'demo',
    'admin_password_hash' => password_hash($password, PASSWORD_DEFAULT),
    'public_photos' => true,
    'photo_directory' => $photos,
];
$db = database($config);
createSchema($db);
$snapshot = readCardImport(__DIR__ . '/../demo/verification-sample.csv', 'verification-sample.csv');
replaceCardSnapshot($db, $snapshot);
foreach ($snapshot['cards'] as $card) {
    $name = $card['photo_file'];
    if (!preg_match(PHOTO_FILE, $name) || !copy(__DIR__ . '/../demo/photos/' . $name, $photos . '/' . $name)) {
        throw new RuntimeException('Could not seed a demo portrait.');
    }
}
$configFile = $directory . '/config.php';
if (file_put_contents($configFile, '<?php return ' . var_export($config, true) . ';') === false) {
    throw new RuntimeException('Could not store the local demo settings.');
}
echo json_encode(['config' => $configFile, 'username' => 'demo', 'password' => $password], JSON_THROW_ON_ERROR);
