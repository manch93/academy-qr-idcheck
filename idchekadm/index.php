<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/store.php';
require_once __DIR__ . '/../app/import.php';
require_once __DIR__ . '/../app/admin-view.php';

safeHeaders();

function adminRedirect(array $query = [], string $fragment = ''): void
{
    $url = appUrl('idcheckadm/');
    if ($query) {
        $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    header('Location: ' . $url . $fragment, true, 303);
    exit;
}

function attemptLimitKey(array $config): string
{
    return hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', $config['admin_password_hash']);
}

function attemptWindow(): int
{
    return intdiv(time(), 600);
}

function canLogIn(PDO $db, string $key): bool
{
    $query = $db->prepare('SELECT attempts FROM academy_qr_login WHERE client_key=? AND window_id=?');
    $query->execute([$key, attemptWindow()]);
    return (int) $query->fetchColumn() < 8;
}

function failedLogin(PDO $db, string $key): void
{
    $window = attemptWindow();
    $db->prepare('DELETE FROM academy_qr_login WHERE window_id < ?')->execute([$window - 1]);
    $suffix = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? 'ON DUPLICATE KEY UPDATE attempts=attempts+1'
        : 'ON CONFLICT(client_key,window_id) DO UPDATE SET attempts=attempts+1';
    $db->prepare('INSERT INTO academy_qr_login (client_key,window_id,attempts) VALUES (?,?,1) ' . $suffix)
        ->execute([$key, $window]);
}

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$isJson = strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;
$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$error = null;

try {
    $config = settings();
    if (empty($config['admin_password_hash']) || empty($config['admin_user'])) {
        throw new RuntimeException('Admin is not configured.');
    }
    $db = database($config);
    createSchema($db);

    session_name('academy_qr_session');
    session_start([
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'cookie_httponly' => 1,
        'cookie_secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'cookie_samesite' => 'Lax',
        'cookie_path' => appUrl(),
    ]);
    if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] >= 1800) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    $csrf = $_SESSION['csrf'];
    $signedIn = ($_SESSION['authorized'] ?? false) === true;

    if (!$isPost && array_key_exists('photo', $_GET)) {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $number = $_GET['photo'];
        if (!$signedIn || !is_string($number) || !preg_match(CARD_NUMBER, $number)
            || !in_array($method, ['GET', 'HEAD'], true)) {
            http_response_code(404);
            exit;
        }
        $_SESSION['last_seen'] = time();
        session_write_close();
        $card = findCard($db, $number);
        servePhoto($card ? findPhoto(photoDirectory($config), $card['photo_file']) : null, $method);
        exit;
    }

    if (!$isPost && array_key_exists('orphan_photo', $_GET)) {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $filename = $_GET['orphan_photo'];
        if (!$signedIn || !is_string($filename) || !in_array($method, ['GET', 'HEAD'], true)) {
            http_response_code(404);
            exit;
        }
        $_SESSION['last_seen'] = time();
        session_write_close();
        servePhoto(findOrphanPhoto($db, photoDirectory($config), $filename), $method);
        exit;
    }

    if ($isPost) {
        if ($isJson && !$signedIn) {
            jsonOutput(['ok' => false, 'message' => 'Կրկին մուտք գործեք։'], 401);
            exit;
        }
        $provided = $_POST['csrf'] ?? null;
        if (!is_string($provided) || !hash_equals($csrf, $provided)) {
            if ($isJson) {
                jsonOutput(['ok' => false, 'message' => 'Թարմացրեք էջը և նորից փորձեք։'], 403);
                exit;
            }
            throw new InvalidArgumentException('Թարմացրեք էջը և նորից փորձեք։');
        }
        if ($action === 'login' && !$signedIn) {
            $username = $_POST['username'] ?? '';
            $password = $_POST['password'] ?? '';
            $key = attemptLimitKey($config);
            if (!canLogIn($db, $key)) {
                http_response_code(429);
                $error = 'Շատ անհաջող փորձեր։ Կրկին փորձեք մի քանի րոպե անց։';
            } elseif (is_string($username) && is_string($password) && strlen($password) <= 1024
                && password_verify($password, $config['admin_password_hash'])
                && hash_equals($config['admin_user'], $username)) {
                session_regenerate_id(true);
                $_SESSION = ['authorized' => true, 'last_seen' => time(), 'csrf' => bin2hex(random_bytes(32))];
                adminRedirect();
            } else {
                failedLogin($db, $key);
                http_response_code(401);
                $error = 'Մուտքանունը կամ գաղտնաբառը սխալ է։';
            }
        } elseif ($signedIn) {
            $_SESSION['last_seen'] = time();
            if ($action === 'logout') {
                $_SESSION = [];
                session_regenerate_id(true);
                adminRedirect();
            }
            if ($action === 'import') {
                $file = $_FILES['workbook'] ?? [];
                $source = $file['tmp_name'] ?? '';
                if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($source)
                    || !is_uploaded_file($source) || !is_string($file['name'] ?? null)) {
                    throw new InvalidArgumentException('Ընտրեք Access-ի Excel կամ CSV արտահանումը։');
                }
                $import = readCardImport($source, $file['name']);
                withPhotoDataLock(static fn() => replaceCardSnapshot($db, $import));
                $_SESSION['flash'] = ['type' => 'success', 'message' => 'Ներմուծվեց ' . count($import['cards']) . ' քարտ։'];
                adminRedirect();
            }
            if ($action === 'photo') {
                $filename = withPhotoDataLock(static fn() => storePhoto($_FILES['photo'] ?? [], photoDirectory($config)));
                $message = 'Լուսանկարը պահպանվեց։ ' . $filename;
                if ($isJson) {
                    jsonOutput(['ok' => true, 'message' => $message], 200);
                    exit;
                }
                $_SESSION['flash'] = ['type' => 'success', 'message' => $message];
                adminRedirect();
            }
            if (in_array($action, ['remove_orphan_photo', 'remove_orphan_photos'], true)) {
                $query = dashboardFilters($_POST) + [
                    'page' => dashboardPageNumber($_POST['page'] ?? null),
                    'missing_page' => dashboardPageNumber($_POST['missing_page'] ?? null),
                    'orphan_page' => dashboardPageNumber($_POST['orphan_page'] ?? null),
                ];
                try {
                    if (($_POST['confirm_photo_removal'] ?? null) !== '1') {
                        throw new InvalidArgumentException('Հաստատեք լուսանկարի ջնջումը։');
                    }
                    $type = 'success';
                    $directory = photoDirectory($config);
                    if ($action === 'remove_orphan_photo') {
                        $filename = $_POST['photo_name'] ?? null;
                        if (!is_string($filename)) {
                            throw new InvalidArgumentException('Հաստատեք լուսանկարի ջնջումը։');
                        }
                        withPhotoDataLock(static fn() => removeOrphanPhoto($db, $directory, $filename));
                        $message = 'Ջնջվեց ' . $filename . ' լուսանկարը։';
                    } else {
                        $scope = $_POST['scope'] ?? null;
                        $filenames = null;
                        $expectedCount = null;
                        if ($scope === 'selected' && is_array($_POST['filenames'] ?? [])) {
                            $filenames = $_POST['filenames'] ?? [];
                        } elseif ($scope === 'all') {
                            $expectedCount = filter_var($_POST['orphan_count'] ?? null, FILTER_VALIDATE_INT,
                                ['options' => ['min_range' => 1]]);
                            if ($expectedCount === false) {
                                throw new InvalidArgumentException('Թարմացրեք էջը և նորից փորձեք։');
                            }
                        } else {
                            throw new InvalidArgumentException('Ջնջման համար ընտրված լուսանկարների ցանկը սխալ է։');
                        }
                        $result = withPhotoDataLock(static fn() => removeOrphanPhotos($db, $directory, $filenames, $expectedCount));
                        $message = 'Ջնջվել է ' . $result['removed'] . ' լուսանկար։';
                        if ($result['skipped'] > 0) {
                            $message .= ' Բաց է թողնվել ' . $result['skipped'] . ' լուսանկար, որը չի գտնվել կամ կցված է քարտի։';
                        }
                        if ($result['failed'] > 0) {
                            $message .= ' Չհաջողվեց ջնջել ' . $result['failed'] . ' լուսանկար։';
                        }
                        if ($result['skipped'] > 0 || $result['failed'] > 0) {
                            $type = 'error';
                        }
                    }
                    $_SESSION['flash'] = ['type' => $type, 'message' => $message, 'panel' => 'orphan-photos'];
                } catch (InvalidArgumentException $exception) {
                    $_SESSION['flash'] = ['type' => 'error', 'message' => $exception->getMessage(), 'panel' => 'orphan-photos'];
                }
                adminRedirect($query, '#orphan-photos');
            }
            throw new InvalidArgumentException('Անհայտ գործողություն։');
        }
    }
    if ($signedIn) {
        $_SESSION['last_seen'] = time();
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        renderAdminDashboard($csrf, dashboardStats($db, $config, $_GET), $flash);
    } else {
        renderAdminLogin($csrf, $error);
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
    if ($isJson) {
        jsonOutput(['ok' => false, 'message' => $error], 400);
    } elseif (!empty($signedIn)) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => $error];
        adminRedirect();
    } else {
        http_response_code(400);
        renderAdminLogin($csrf ?? '', $error);
    }
} catch (Throwable $exception) {
    error_log('Academy QR admin storage or configuration error: ' . get_class($exception));
    $message = 'Կառավարման բաժինը ժամանակավորապես անհասանելի է։';
    if ($isJson) {
        jsonOutput(['ok' => false, 'message' => $message], 503);
    } else {
        http_response_code(503);
        renderAdminLogin($csrf ?? '', $message);
    }
}
