<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function database(array $config): PDO
{
    $dsn = $config['dsn'] ?? '';
    if (!is_string($dsn) || $dsn === '') {
        throw new RuntimeException('Database is not configured.');
    }
    $db = new PDO($dsn, $config['db_user'] ?? null, $config['db_password'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $db->exec('PRAGMA busy_timeout = 5000');
    }
    return $db;
}

function createSchema(PDO $db): void
{
    $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $engine = $mysql ? ' ENGINE=InnoDB' : '';
    $cardEncoding = $mysql ? ' DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' : '';
    $db->exec("CREATE TABLE IF NOT EXISTS academy_qr_cards (
        number VARCHAR(9) NOT NULL PRIMARY KEY, status VARCHAR(8) NOT NULL,
        issue_date CHAR(10) NOT NULL, valid_until CHAR(10) NOT NULL, photo_file VARCHAR(60) NOT NULL,
        first_name VARCHAR(100) NOT NULL DEFAULT '', last_name VARCHAR(100) NOT NULL DEFAULT '',
        student_code VARCHAR(50) NOT NULL DEFAULT ''
    )" . $engine . $cardEncoding);
    $db->exec('CREATE TABLE IF NOT EXISTS academy_qr_import (
        id INTEGER NOT NULL PRIMARY KEY, imported_at VARCHAR(30) NOT NULL, source VARCHAR(32) NOT NULL
    )' . $engine);
    $db->exec('CREATE TABLE IF NOT EXISTS academy_qr_login (
        client_key CHAR(64) NOT NULL, window_id BIGINT NOT NULL, attempts INTEGER NOT NULL,
        PRIMARY KEY (client_key, window_id)
    )' . $engine);
    if ($mysql) {
        $schema = $db->query('SHOW FULL COLUMNS FROM academy_qr_cards')->fetchAll();
        $columns = array_column($schema, 'Field');
        foreach ($schema as $column) {
            if ($column['Collation'] !== null && !str_starts_with($column['Collation'], 'utf8mb4_')) {
                $db->exec('ALTER TABLE academy_qr_cards CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                break;
            }
        }
    } else {
        $columns = array_column($db->query('PRAGMA table_info(academy_qr_cards)')->fetchAll(), 'name');
    }
    foreach (['first_name' => 100, 'last_name' => 100, 'student_code' => 50] as $field => $length) {
        if (!in_array($field, $columns, true)) {
            try {
                $db->exec("ALTER TABLE academy_qr_cards ADD COLUMN $field VARCHAR($length) NOT NULL DEFAULT ''");
            } catch (PDOException $error) {
                // A parallel admin request can finish the same migration first.
                try {
                    $db->query("SELECT $field FROM academy_qr_cards WHERE 1=0");
                } catch (PDOException $missing) {
                    throw $error;
                }
            }
        }
    }
}

function replaceCardSnapshot(PDO $db, array $import): void
{
    if (!$import['cards']) {
        throw new InvalidArgumentException('Արտահանման մեջ քարտեր չկան։');
    }
    $db->beginTransaction();
    try {
        $db->exec('DELETE FROM academy_qr_cards');
        $insert = $db->prepare('INSERT INTO academy_qr_cards
            (number,status,issue_date,valid_until,photo_file,first_name,last_name,student_code)
            VALUES (:number,:status,:issue_date,:valid_until,:photo_file,:first_name,:last_name,:student_code)');
        foreach ($import['cards'] as $card) {
            $insert->execute($card);
        }
        $db->exec('DELETE FROM academy_qr_import WHERE id=1');
        $db->prepare('INSERT INTO academy_qr_import (id,imported_at,source) VALUES (1,?,?)')->execute([
            (new DateTimeImmutable('now', new DateTimeZone('Asia/Yerevan')))->format('Y-m-d H:i'),
            $import['source'],
        ]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function findCard(PDO $db, string $number): ?array
{
    $query = $db->prepare('SELECT number,status,issue_date,valid_until,photo_file FROM academy_qr_cards WHERE number = ?');
    $query->execute([$number]);
    return $query->fetch() ?: null;
}

function findPhoto(string $directory, string $filename): ?string
{
    if (!preg_match(PHOTO_FILE, $filename, $parts)) {
        return null;
    }
    $root = realpath($directory);
    if ($root === false) {
        return null;
    }
    $names = array_unique(array_merge([strtolower($filename)], array_map(
        static function (string $ext) use ($parts): string { return $parts[1] . '.' . $ext; },
        ['jpg', 'jpeg', 'png', 'webp']
    )));
    $best = null;
    $last = 0;
    foreach ($names as $name) {
        $path = $root . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            continue;
        }
        $time = (int) @filemtime($path);
        if ($best === null || $time > $last) {
            $best = $path;
            $last = $time;
        }
    }
    return $best;
}

function servePhoto(?string $photo, string $method, int $missingCode = 404): void
{
    $image = $photo !== null && is_readable($photo) ? @getimagesize($photo) : false;
    $types = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
    $type = $image ? ($types[$image[2]] ?? null) : null;
    if ($type === null) {
        http_response_code($missingCode);
        return;
    }
    header('Content-Type: ' . $type);
    if ($method === 'GET') {
        readfile($photo);
    }
}

function storePhoto(array $file, string $directory): string
{
    $original = $file['name'] ?? '';
    $source = $file['tmp_name'] ?? '';
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($original)
        || !is_string($source) || !is_uploaded_file($source)) {
        throw new InvalidArgumentException('Լուսանկարը չվերբեռնվեց։ Ստուգեք ֆայլի չափը։');
    }
    if (!preg_match(PHOTO_FILE, $original, $matches) || ($file['size'] ?? 0) > 3 * 1024 * 1024) {
        throw new InvalidArgumentException('Ընտրեք մինչև 3 ՄԲ JPG, PNG կամ WebP նկար՝ ԳԹԿ համարով անվանված։');
    }
    $image = @getimagesize($source);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    $actual = $image && $image[0] <= 6000 && $image[1] <= 6000 ? ($types[$image[2]] ?? null) : null;
    $extension = strtolower($matches[2]) === 'jpeg' ? 'jpg' : strtolower($matches[2]);
    if ($actual === null || $actual !== $extension) {
        throw new InvalidArgumentException('Ֆայլի բովանդակությունը չի համապատասխանում նկարի ձևաչափին։');
    }
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Photo directory is unavailable.');
    }
    $name = $matches[1] . '.' . $actual;
    $target = $directory . DIRECTORY_SEPARATOR . $name;
    $stage = $directory . DIRECTORY_SEPARATOR . '.' . bin2hex(random_bytes(12)) . '.tmp';
    if (!move_uploaded_file($source, $stage)) {
        throw new RuntimeException('Unable to store image.');
    }
    try {
        if (!rename($stage, $target)) {
            throw new RuntimeException('Unable to publish image.');
        }
    } finally {
        if (is_file($stage)) {
            unlink($stage);
        }
    }
    return $name;
}

function withPhotoDataLock(callable $update)
{
    // Imports, uploads and removals share a lock so a photo cannot become linked mid-delete.
    $lockPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'academy-qr-' . hash('sha256', __DIR__) . '.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        throw new RuntimeException('Unable to open the photo data lock.');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Unable to lock photo data.');
        }
        return $update();
    } finally {
        fclose($lock);
    }
}

function findOrphanPhoto(PDO $db, string $directory, string $filename): ?string
{
    if (!preg_match(PHOTO_FILE, $filename, $parts)) {
        return null;
    }
    $path = $directory . DIRECTORY_SEPARATOR . $filename;
    clearstatcache(true, $path);
    if (!is_file($path) || is_link($path)) {
        return null;
    }

    $references = $db->prepare('SELECT photo_file FROM academy_qr_cards WHERE photo_file LIKE ?');
    $references->execute([$parts[1] . '.%']);
    while ($reference = $references->fetchColumn()) {
        if (preg_match(PHOTO_FILE, $reference, $match) && $match[1] === $parts[1]) {
            return null;
        }
    }
    return $path;
}

function removeOrphanPhoto(PDO $db, string $directory, string $filename): void
{
    $path = findOrphanPhoto($db, $directory, $filename);
    if ($path === null) {
        throw new InvalidArgumentException('Լուսանկարը չի գտնվել կամ կցված է քարտի։');
    }
    if (!@unlink($path)) {
        throw new InvalidArgumentException('Չհաջողվեց ջնջել լուսանկարը պահոցից։');
    }
}

function photoDirectoryItems(string $directory): iterable
{
    foreach (is_dir($directory) ? new DirectoryIterator($directory) : [] as $item) {
        if (preg_match(PHOTO_FILE, $item->getFilename(), $parts) && $item->isFile() && !$item->isLink()) {
            yield $parts[1] => $item;
        }
    }
}

function removeOrphanPhotos(PDO $db, string $directory, ?array $filenames, ?int $expectedCount): array
{
    $selectedCodes = [];
    if ($filenames !== null) {
        if (!$filenames) {
            throw new InvalidArgumentException('Նշեք ջնջման ենթակա առնվազն մեկ լուսանկար։');
        }
        if (count($filenames) > 100) {
            throw new InvalidArgumentException('Միաժամանակ կարող եք ընտրել մինչև 100 լուսանկար։');
        }
        foreach ($filenames as $filename) {
            if (!is_string($filename) || !preg_match(PHOTO_FILE, $filename, $parts)) {
                throw new InvalidArgumentException('Ջնջման համար ընտրված լուսանկարների ցանկը սխալ է։');
            }
            $selectedCodes[$filename] = $parts[1];
        }
    }

    // Both preview and verification match photos by their numeric stem across supported extensions.
    $referenced = [];
    $references = $db->query('SELECT photo_file FROM academy_qr_cards');
    while (($reference = $references->fetchColumn()) !== false) {
        if (preg_match(PHOTO_FILE, $reference, $parts)) {
            $referenced[$parts[1]] = true;
        }
    }
    $references->closeCursor();

    $paths = [];
    $result = ['removed' => 0, 'skipped' => 0, 'failed' => 0];
    if ($filenames === null) {
        foreach (photoDirectoryItems($directory) as $code => $item) {
            if (!isset($referenced[$code])) {
                $paths[] = $item->getPathname();
            }
        }
        if (count($paths) !== $expectedCount) {
            throw new InvalidArgumentException('Լուսանկարների քանակը փոխվել է։ Թարմացրեք էջը և կրկին փորձեք։');
        }
    } else {
        foreach ($selectedCodes as $filename => $code) {
            $path = $directory . DIRECTORY_SEPARATOR . $filename;
            clearstatcache(true, $path);
            if (isset($referenced[$code]) || !is_file($path) || is_link($path)) {
                $result['skipped']++;
                continue;
            }
            $paths[] = $path;
        }
    }

    foreach ($paths as $path) {
        $result[@unlink($path) ? 'removed' : 'failed']++;
    }
    return $result;
}

function dashboardFilters(array $request): array
{
    $search = is_string($request['q'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $request['q']) ?? '') : '';
    preg_match('/\A.{0,200}/u', $search, $prefix);
    $status = $request['status'] ?? '';
    $size = filter_var($request['size'] ?? null, FILTER_VALIDATE_INT);

    return [
        'q' => $prefix[0],
        'status' => in_array($status, ['verified', 'invalid'], true) ? $status : '',
        'size' => in_array($size, [10, 30, 50, 100], true) ? $size : 10,
    ];
}

function dashboardPageNumber($value): int
{
    return max(1, (int) filter_var($value, FILTER_VALIDATE_INT));
}

function dashboardCardRows(PDO $db): iterable
{
    // The file inventory and both filtered lists are counted against one database snapshot.
    $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $buffered = $db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    }
    try {
        $cards = $db->query('SELECT number,status,issue_date,valid_until,photo_file,first_name,last_name,student_code
            FROM academy_qr_cards ORDER BY number');
        while ($card = $cards->fetch()) {
            yield $card;
        }
    } finally {
        if (isset($cards)) {
            $cards->closeCursor();
        }
        if ($mysql) {
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
        }
    }
}

function matchesDashboardSearch(array $patterns, array $card): bool
{
    $searchable = $card['first_name'] . ' ' . $card['last_name'] . ' ' . $card['number'] . ' ' . $card['student_code'];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $searchable) !== 1) {
            return false;
        }
    }
    return true;
}

function appendDashboardPage(array &$page, array $row, int $size): void
{
    $index = $page['total']++;
    $number = intdiv($index, $size) + 1;
    if ($number <= $page['page']) {
        // Keep the last existing page if a bookmark requests a page beyond the end.
        if ($index % $size === 0) {
            $page['rows'] = [];
        }
        $page['rows'][] = $row;
    }
}

function dashboardPageDetails(array $page, int $size): array
{
    $total = $page['total'];
    $pages = max(1, (int) ceil($total / $size));
    $current = min($page['page'], $pages);
    $start = ($current - 1) * $size;
    return [
        'page' => $current, 'pages' => $pages, 'total' => $total,
        'first' => $total ? $start + 1 : 0, 'last' => min($start + $size, $total),
    ];
}

function dashboardStats(PDO $db, array $config, array $request = []): array
{
    $directory = photoDirectory($config);
    $report = $db->query('SELECT imported_at,source FROM academy_qr_import WHERE id=1')->fetch() ?: [];
    $photos = [];
    $photoCount = 0;
    $readablePhotos = [];
    foreach (photoDirectoryItems($directory) as $code => $item) {
        $filename = $item->getFilename();
        $photos[$code][] = $filename;
        $photoCount++;
        // findPhoto uses lower-case candidate extensions, including its extension fallbacks.
        if ($item->isReadable() && ($filename === strtolower($filename) || PHP_OS_FAMILY === 'Windows')) {
            $readablePhotos[$code] = true;
        }
    }
    $filters = dashboardFilters($request);
    $size = $filters['size'];
    $patterns = $filters['q'] === '' ? [] : array_map(
        static fn(string $term): string => '/' . preg_quote($term, '/') . '/iu',
        explode(' ', $filters['q'])
    );
    $cards = ['page' => dashboardPageNumber($request['page'] ?? null), 'total' => 0, 'rows' => []];
    $missing = ['page' => dashboardPageNumber($request['missing_page'] ?? null), 'total' => 0, 'rows' => []];
    $orphans = ['page' => dashboardPageNumber($request['orphan_page'] ?? null), 'total' => 0, 'rows' => []];
    $stats = [
        'cards' => 0, 'photos' => $photoCount, 'valid' => 0, 'invalid' => 0,
        'with_photo' => 0, 'without_photo' => 0, 'filters' => $filters,
        'photo_storage_label' => $directory, 'imported_at' => $report['imported_at'] ?? null,
        'source' => $report['source'] ?? null,
    ];
    $day = today();
    foreach (dashboardCardRows($db) as $card) {
        $stats['cards']++;
        $status = verificationStatus($card, $day);
        $stats[$status === 'verified' ? 'valid' : 'invalid']++;
        $hasReference = preg_match(PHOTO_FILE, $card['photo_file'], $parts);
        if ($hasReference) {
            unset($photos[$parts[1]]);
        }
        $hasPhoto = $hasReference && isset($readablePhotos[$parts[1]]);
        if ($hasPhoto) {
            $stats['with_photo']++;
        } else {
            $stats['without_photo']++;
        }
        if (($filters['status'] !== '' && $filters['status'] !== $status)
            || ($patterns && !matchesDashboardSearch($patterns, $card))) {
            continue;
        }
        appendDashboardPage($cards, [
            'number' => $card['number'], 'first_name' => $card['first_name'], 'last_name' => $card['last_name'],
            'student_code' => $card['student_code'], 'status' => $status,
            'photo_url' => $hasPhoto ? appUrl('idcheckadm/?photo=' . $card['number']) : null,
        ], $size);
        if (!$hasPhoto) {
            appendDashboardPage($missing, ['number' => $card['number'], 'expected' => $card['photo_file']], $size);
        }
    }
    ksort($photos, SORT_STRING);
    foreach ($photos as $filenames) {
        sort($filenames, SORT_STRING);
        foreach ($filenames as $filename) {
            appendDashboardPage($orphans, ['filename' => $filename], $size);
        }
    }
    $stats['unmatched_photos'] = $orphans['total'];
    $stats['card_rows'] = $cards['rows'];
    $stats['missing_photo_cards'] = $missing['rows'];
    $stats['orphan_photo_rows'] = array_map(static function (array $row) use ($directory): array {
        $filename = $row['filename'];
        $metadata = @stat($directory . DIRECTORY_SEPARATOR . $filename);
        return $row + [
            'size_bytes' => $metadata['size'] ?? null,
            'modified_at' => $metadata['mtime'] ?? null,
            'preview_url' => appUrl('idcheckadm/?orphan_photo=' . rawurlencode($filename)),
        ];
    }, $orphans['rows']);
    $stats['card_pagination'] = dashboardPageDetails($cards, $size);
    $stats['missing_pagination'] = dashboardPageDetails($missing, $size);
    $stats['orphan_pagination'] = dashboardPageDetails($orphans, $size);
    return $stats;
}
