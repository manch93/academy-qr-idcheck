<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if (preg_match('~(?:\A|/)(?:app|storage|demo|tools|\.[^/]*)(?:/|\z)~i', $path)) {
    http_response_code(404);
    exit;
}
$root = dirname(__DIR__);
if (preg_match('~\A/assets/[A-Za-z0-9.-]+\z~D', $path) && is_file($root . $path)) {
    return false;
}
if (getenv('ACADEMY_PUBLIC_ONLY') === '1' && !preg_match('~\A/idcheck/[0-9]{9}(?:/photo)?/?\z~D', $path)) {
    http_response_code(404);
    exit;
}
if ($path === '/idchekadm') {
    header('Location: /idchekadm/', true, 302);
    return true;
}
if (in_array($path, ['/idcheckadm', '/idcheckadm/', '/idchekadm/', '/idchekadm/index.php'], true)) {
    $_SERVER['SCRIPT_NAME'] = '/idcheckadm/index.php';
    require $root . '/idchekadm/index.php';
    return true;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
if (preg_match('~\A/idcheck/([0-9]{9})(/photo)?/?\z~D', $path, $match)) {
    $_GET['card'] = $match[1];
    $_GET['format'] = empty($match[2]) ? '' : 'photo';
} elseif (preg_match('~\A/api/cards/([0-9]{9})/?\z~D', $path, $match)) {
    $_GET['card'] = $match[1];
    $_GET['format'] = 'json';
} elseif (!in_array($path, ['/', '/index.php'], true)) {
    http_response_code(404);
    exit;
}
require $root . '/index.php';
return true;
