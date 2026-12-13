<?php
declare(strict_types=1);

require_once __DIR__ . '/app/store.php';

safeHeaders();

$messages = [
    'verified' => 'Տվյալ ուսանողական տոմսը վավեր է',
    'invalid' => 'Տվյալ ուսանողական տոմսը անվավեր է',
    'not_found' => 'Ուսանողական տոմսը չի գտնվել',
    'unavailable' => 'Այս պահին հնարավոր չէ ստուգել',
];
$codes = ['verified' => 200, 'invalid' => 200, 'not_found' => 404, 'unavailable' => 503];
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
$number = $_GET['card'] ?? '';
$format = $_GET['format'] ?? '';
if ($number === '') {
    http_response_code(404);
    exit;
}
$status = 'not_found';
$photo = null;
$config = [];
try {
    $config = settings();
    if (is_string($number) && preg_match(CARD_NUMBER, $number)) {
        $db = database($config);
        $card = findCard($db, $number);
        $status = verificationStatus($card, today());
        if ($card && !empty($config['public_photos'])) {
            $photo = findPhoto(photoDirectory($config), $card['photo_file']);
        }
    }
} catch (Throwable $exception) {
    $status = 'unavailable';
}
$photoUrl = $photo === null ? null : appUrl('idcheck/' . $number . '/photo');

if ($format === 'json') {
    if (isset($config['enable_json_api']) && !$config['enable_json_api']) {
        http_response_code(404);
        exit;
    }
    jsonOutput(['status' => $status, 'message' => $messages[$status], 'photoUrl' => $photoUrl], $codes[$status]);
    exit;
}

if ($format === 'photo') {
    servePhoto($photo, $method, $status === 'unavailable' ? 503 : 404);
    exit;
}
http_response_code($codes[$status]);
header('Content-Type: text/html; charset=utf-8');
if ($method === 'HEAD') {
    exit;
}
?>
<!doctype html>
<html lang="hy">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ուսանողական տոմսի ստուգում</title>
    <link rel="stylesheet" href="<?= h(appUrl('assets/verification.css')) ?>">
</head>
<body>
<main>
    <h1 class="academy-brand">
        <img src="<?= h(appUrl('assets/academy-wordmark.png')) ?>" alt="Հայաստանի գեղարվեստի պետական ակադեմիա">
    </h1>
    <?php if ($photoUrl !== null): ?>
        <img class="portrait" src="<?= h($photoUrl) ?>" width="192" height="240" alt="Ուսանողի լուսանկար">
    <?php endif; ?>
    <p class="status <?= h($status) ?>" role="status"><?= h($messages[$status]) ?></p>
    <?php if (!empty($config['public_photos']) && !$photoUrl && ($status === 'verified' || $status === 'invalid')): ?>
        <p class="note">Լուսանկարը հասանելի չէ</p>
    <?php endif; ?>
</main>
</body>
</html>
