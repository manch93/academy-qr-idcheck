<?php
declare(strict_types=1);

function renderAdminHeader(string $title, bool $dashboard): void
{
    ?>
<!doctype html>
<html lang="hy">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($title) ?> · Հայաստանի գեղարվեստի պետական ակադեմիա</title>
    <link rel="stylesheet" href="<?= h(appUrl('assets/admin.css?v=' . filemtime(__DIR__ . '/../assets/admin.css'))) ?>">
    <?php if ($dashboard): ?>
    <script src="<?= h(appUrl('assets/admin.js?v=' . filemtime(__DIR__ . '/../assets/admin.js'))) ?>" defer></script>
    <?php endif; ?>
</head>
<body>
    <div class="shell">
        <header class="masthead">
            <div class="brand">
                <img src="<?= h(appUrl('assets/academy-logo.png')) ?>" width="42" height="46" alt="">
                <span>Հայաստանի գեղարվեստի պետական ակադեմիա</span>
            </div>
        </header>
    <?php
}

function renderAdminFooter(): void
{
    ?>
    </div>
</body>
</html>
    <?php
}

function renderAdminLogin(string $csrf, ?string $error): void
{
    renderAdminHeader('Մուտք կառավարման էջ', false);
    ?>
        <main class="login panel" aria-labelledby="page-title">
            <h1 id="page-title">Մուտք կառավարման էջ</h1>
            <p class="intro">Մուտք գործեք՝ քարտերի տվյալներն ու ուսանողների լուսանկարները թարմացնելու համար։</p>
            <?php if ($error !== null): ?>
            <p class="notice notice--error" role="alert"><?= h($error) ?></p>
            <?php endif; ?>
            <form method="post" action="<?= h(appUrl('idcheckadm/')) ?>">
                <input type="hidden" name="action" value="login">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <label for="username">Օգտանուն</label>
                <input id="username" name="username" type="text" autocomplete="username" required>
                <label for="password">Գաղտնաբառ</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button class="button" type="submit">Մուտք գործել</button>
            </form>
        </main>
    <?php
    renderAdminFooter();
}

function renderAdminPager(array $pagination, array $query, string $parameter, string $panel, string $label): void
{
    $total = $pagination['total'] ?? 0;
    if ($total < 1) {
        return;
    }
    $page = $pagination['page'];
    $pages = $pagination['pages'];
    $visible = array_unique(array_merge([1], range(max(1, $page - 2), min($pages, $page + 2)), [$pages]));
    $pageUrl = static function (int $target) use ($query, $parameter, $panel): string {
        $query[$parameter] = $target;
        return appUrl('idcheckadm/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)) . '#' . $panel;
    };
    ?>
                <nav class="table-pager" aria-label="<?= h($label) ?>">
                    <span class="pager-summary"><?= h($pagination['first']) ?>–<?= h($pagination['last']) ?> / <?= h($total) ?></span>
                    <?php if ($page > 1): ?>
                    <a href="<?= h($pageUrl($page - 1)) ?>" rel="prev">Նախորդ</a>
                    <?php endif; ?>
                    <?php $lastPage = 0; foreach ($visible as $visiblePage): ?>
                    <?php if ($visiblePage > $lastPage + 1): ?>
                    <span aria-hidden="true">…</span>
                    <?php endif; ?>
                    <?php if ($visiblePage === $page): ?>
                    <span aria-current="page" aria-label="Էջ <?= h($page) ?>"><?= h($page) ?></span>
                    <?php else: ?>
                    <a aria-label="Էջ <?= h($visiblePage) ?>" href="<?= h($pageUrl($visiblePage)) ?>"><?= h($visiblePage) ?></a>
                    <?php endif; ?>
                    <?php $lastPage = $visiblePage; endforeach; ?>
                    <?php if ($page < $pages): ?>
                    <a href="<?= h($pageUrl($page + 1)) ?>" rel="next">Հաջորդ</a>
                    <?php endif; ?>
                </nav>
    <?php
}

function renderAdminFlash(?array $flash): void
{
    if (!isset($flash['message'])) {
        return;
    }
    $isError = ($flash['type'] ?? '') === 'error';
    ?>
            <p class="notice <?= $isError ? 'notice--error' : 'notice--success' ?>" role="<?= $isError ? 'alert' : 'status' ?>">
                <?= h($flash['message']) ?>
            </p>
    <?php
}

function renderAdminDashboard(string $csrf, array $stats, ?array $flash): void
{
    renderAdminHeader('Քարտերի կառավարում', true);
    $missingPhotoCards = $stats['missing_photo_cards'] ?? [];
    $cardRows = $stats['card_rows'] ?? [];
    $orphanPhotos = $stats['orphan_photo_rows'] ?? [];
    $filters = $stats['filters'] ?? [];
    $cardPagination = $stats['card_pagination'] ?? [];
    $missingPagination = $stats['missing_pagination'] ?? [];
    $orphanPagination = $stats['orphan_pagination'] ?? [];
    $orphanFlash = ($flash['panel'] ?? '') === 'orphan-photos';
    $query = [
        'q' => $filters['q'] ?? '',
        'status' => $filters['status'] ?? '',
        'size' => $filters['size'] ?? 10,
        'page' => $cardPagination['page'] ?? 1,
        'missing_page' => $missingPagination['page'] ?? 1,
        'orphan_page' => $orphanPagination['page'] ?? 1,
    ];
    ?>
        <main class="dashboard" aria-labelledby="page-title">
            <div class="dashboard-head">
                <div>
                    <h1 id="page-title">Քարտերի կառավարում</h1>
                    <p class="intro">Թարմացրեք ուսանողական տոմսերի տվյալներն ու ստուգման էջի լուսանկարները։</p>
                </div>
                <form method="post" action="<?= h(appUrl('idcheckadm/')) ?>">
                    <input type="hidden" name="action" value="logout">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <button class="button button--secondary" type="submit">Դուրս գալ</button>
                </form>
            </div>

            <?php renderAdminFlash($orphanFlash ? null : $flash); ?>

            <dl class="overview" aria-label="Բազայի ամփոփ տվյալներ">
                <div>
                    <dt>Քարտեր</dt>
                    <dd><?= h($stats['cards'] ?? 0) ?></dd>
                    <dd class="source">Վավեր՝ <?= h($stats['valid'] ?? 0) ?> · Անվավեր՝ <?= h($stats['invalid'] ?? 0) ?></dd>
                </div>
                <div>
                    <dt>Պահված լուսանկարներ</dt>
                    <dd><?= h($stats['photos'] ?? 0) ?></dd>
                    <dd class="source">Համապատասխան քարտ չունեցող՝ <?= h($stats['unmatched_photos'] ?? 0) ?></dd>
                </div>
                <div>
                    <dt>Լուսանկարով քարտեր</dt>
                    <dd><?= h($stats['with_photo'] ?? 0) ?></dd>
                    <dd class="source">Առանց լուսանկարի՝ <?= h($stats['without_photo'] ?? 0) ?></dd>
                </div>
                <div class="overview__import">
                    <dt>Վերջին ներմուծումը</dt>
                    <dd><?= h(($stats['imported_at'] ?? '') ?: 'Դեռ չի կատարվել') ?></dd>
                    <?php if (!empty($stats['source'])): ?>
                    <dd class="source"><?= h($stats['source']) ?></dd>
                    <?php endif; ?>
                </div>
            </dl>

            <section id="card-list" class="panel card-list" aria-labelledby="card-list-title">
                <div class="card-list-toolbar">
                    <h2 id="card-list-title">Ուսանողական քարտեր</h2>
                    <form class="card-search" method="get" action="<?= h(appUrl('idcheckadm/')) ?>">
                        <input type="hidden" name="size" value="<?= h($query['size']) ?>">
                        <label>Որոնում
                            <input name="q" type="search" maxlength="200" value="<?= h($query['q']) ?>" placeholder="Անուն, ազգանուն, քարտի համար կամ ԳԹԿ կոդ">
                        </label>
                        <label>Կարգավիճակ
                            <select name="status">
                                <option value=""<?= $query['status'] === '' ? ' selected' : '' ?>>Բոլորը</option>
                                <option value="verified"<?= $query['status'] === 'verified' ? ' selected' : '' ?>>Վավեր</option>
                                <option value="invalid"<?= $query['status'] === 'invalid' ? ' selected' : '' ?>>Անվավեր</option>
                            </select>
                        </label>
                        <button class="button" type="submit">Կիրառել</button>
                    </form>
                </div>
                <?php if ($cardRows): ?>
                <div class="card-table-scroll" role="region" aria-labelledby="card-list-title" tabindex="0">
                    <table class="card-table">
                        <thead>
                            <tr>
                                <th scope="col">Անուն ազգանուն</th>
                                <th scope="col">Քարտի համար</th>
                                <th scope="col">ԳԹԿ կոդ</th>
                                <th scope="col">Կարգավիճակ</th>
                                <th scope="col">Լուսանկար</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($cardRows as $card):
                            $name = trim(($card['first_name'] ?? '') . ' ' . ($card['last_name'] ?? ''));
                            $number = (string) ($card['number'] ?? '');
                            $studentCode = (string) ($card['student_code'] ?? '');
                            $isVerified = ($card['status'] ?? '') === 'verified';
                            $photoUrl = $card['photo_url'] ?? null;
                        ?>
                            <tr>
                                <th scope="row"><?= h($name !== '' ? $name : '—') ?></th>
                                <td>
                                    <?php if ($number !== ''): ?>
                                    <a class="text-link" href="<?= h(appUrl('idcheck/' . rawurlencode($number))) ?>"><bdi><?= h($number) ?></bdi></a>
                                    <?php else: ?>
                                    —
                                    <?php endif; ?>
                                </td>
                                <td><bdi><?= h($studentCode !== '' ? $studentCode : '—') ?></bdi></td>
                                <td><span class="card-status <?= $isVerified ? 'card-status--valid' : 'card-status--invalid' ?>"><?= $isVerified ? 'Վավեր' : 'Անվավեր' ?></span></td>
                                <td>
                                    <?php if (!empty($photoUrl)): ?>
                                    <a class="text-link card-photo-link" href="<?= h($photoUrl) ?>" target="_blank" rel="noopener"
                                       data-photo-preview data-photo-name="<?= h($name) ?>"
                                       aria-label="<?= h('Բացել նկարը' . ($name !== '' ? '՝ ' . $name : '')) ?>">Բացել նկարը</a>
                                    <?php else: ?>
                                    <span class="card-photo-missing">Չկա</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <p class="intro">Քարտեր չեն գտնվել։</p>
                <?php endif; ?>
                <div class="card-list-controls">
                    <?php renderAdminPager($cardPagination, $query, 'page', 'card-list', 'Ուսանողական քարտերի էջեր'); ?>
                    <form class="page-size" method="get" action="<?= h(appUrl('idcheckadm/')) ?>" data-auto-page-size>
                        <input type="hidden" name="q" value="<?= h($query['q']) ?>">
                        <input type="hidden" name="status" value="<?= h($query['status']) ?>">
                        <label>Տողեր մեկ էջում
                            <select name="size">
                                <?php foreach ([10, 30, 50, 100] as $size): ?>
                                <option value="<?= $size ?>"<?= $query['size'] === $size ? ' selected' : '' ?>><?= $size ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button class="button button--secondary page-size-apply" type="submit">Կիրառել</button>
                    </form>
                </div>
            </section>

            <div class="dashboard-panels">
                <section class="panel" aria-labelledby="import-title">
                    <h2 id="import-title">Ներմուծել քարտերի տվյալները</h2>
                    <p class="intro" id="workbook-help">Սկզբում ներմուծեք քարտերի XLSX կամ CSV ֆայլը։ Այնուհետև վերբեռնեք լուսանկարները։</p>
                    <form method="post" action="<?= h(appUrl('idcheckadm/')) ?>" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="import">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                        <label for="workbook">Տվյալների ֆայլ</label>
                        <input id="workbook" name="workbook" type="file" accept=".xlsx,.csv" aria-describedby="workbook-help" required>
                        <button class="button" type="submit">Ներմուծել տվյալները</button>
                    </form>
                </section>

                <section class="panel" aria-labelledby="photos-title">
                    <h2 id="photos-title">Վերբեռնել լուսանկարները</h2>
                    <div class="intro" id="photo-help">
                        <p>Ֆայլի անունը պետք է լինի ուսանողի ԳԹԿ համարը, օրինակ՝ <bdi>00123456.jpg</bdi>։ Ընդունվում են JPG, PNG և WebP ֆայլեր։</p>
                        <p class="storage">Ներքին պահոցը՝ <code><bdi><?= h($stats['photo_storage_label'] ?? 'storage/photos/') ?></bdi></code>։</p>
                    </div>
                    <form id="photo-form" method="post" action="<?= h(appUrl('idcheckadm/')) ?>" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="photo">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                        <label for="photo">Լուսանկար</label>
                        <input id="photo" name="photo" type="file" accept=".jpg,.jpeg,.png,.webp" aria-describedby="photo-help" required>
                        <div id="folder-picker" hidden>
                            <label for="photo-folder">Կամ ընտրեք լուսանկարների պանակը</label>
                            <input id="photo-folder" type="file" webkitdirectory aria-describedby="photo-help">
                        </div>
                        <button class="button" type="submit">Վերբեռնել լուսանկարները</button>
                        <div id="photo-progress" class="photo-progress" hidden>
                            <progress id="photo-meter" value="0" aria-label="Վերբեռնման ընթացք"></progress>
                            <p id="photo-status" role="status"></p>
                            <ul id="photo-errors" class="photo-errors" hidden></ul>
                            <a id="photo-refresh" class="text-link" href="<?= h(appUrl('idcheckadm/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986))) ?>" hidden>Թարմացնել հաշվիչները</a>
                        </div>
                    </form>
                </section>
            </div>

            <section id="missing-cards" class="panel missing" aria-labelledby="missing-title">
                <h2 id="missing-title">Առանց լուսանկարի քարտեր</h2>
                <?php if ($missingPhotoCards): ?>
                <div class="card-table-scroll" role="region" aria-labelledby="missing-title" tabindex="0">
                    <table>
                        <thead>
                            <tr><th scope="col">Քարտի համարը</th><th scope="col">Սպասվող լուսանկարի անունը</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($missingPhotoCards as $card): ?>
                            <tr>
                                <td><bdi><?= h($card['number'] ?? '') ?></bdi></td>
                                <td><bdi><?= h(($card['expected'] ?? '') ?: 'ԳԹԿ համարը բացակայում է') ?></bdi></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="card-list-controls">
                    <?php renderAdminPager($missingPagination, $query, 'missing_page', 'missing-cards', 'Առանց լուսանկարի քարտերի էջեր'); ?>
                </div>
                <?php else: ?>
                <p class="intro">Առանց լուսանկարի քարտեր չեն գտնվել։</p>
                <?php endif; ?>
            </section>
            <section id="orphan-photos" class="panel orphan-photos" aria-labelledby="orphan-photos-title">
                <h2 id="orphan-photos-title">Առանց համապատասխան քարտի լուսանկարներ</h2>
                <?php renderAdminFlash($orphanFlash ? $flash : null); ?>
                <p class="intro">Քարտը հեռացնելուց հետո դրա լուսանկարը կարող է մնալ պահոցում։ Այստեղ կարող եք դիտել կամ ջնջել այդ ֆայլերը։</p>
                <?php if ($orphanPhotos): ?>
                <?php $photoTimeZone = new DateTimeZone('Asia/Yerevan'); ?>
                <form id="orphan-photo-bulk" class="orphan-photo-bulk" method="post" action="<?= h(appUrl('idcheckadm/')) ?>" hidden>
                    <input type="hidden" name="action" value="remove_orphan_photos">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="orphan_count" value="<?= h($orphanPagination['total']) ?>">
                    <input type="hidden" name="confirm_photo_removal" value="">
                    <?php foreach ($query as $key => $value): ?>
                    <input type="hidden" name="<?= h($key) ?>" value="<?= h($value) ?>">
                    <?php endforeach; ?>
                    <label class="orphan-photo-select-all">
                        <input class="orphan-photo-select" type="checkbox" data-select-photo-page>
                        Նշել էջի բոլոր նկարները
                    </label>
                    <span class="orphan-photo-count" role="status" data-selected-photo-count>Նշված՝ 0</span>
                    <button class="button button--danger" type="submit" name="scope" value="selected" disabled>Ջնջել նշվածները</button>
                    <button class="button button--danger orphan-photo-remove-all" type="submit" name="scope" value="all" disabled>
                        Ջնջել բոլոր չկցվածները (<?= h($orphanPagination['total']) ?>)
                    </button>
                </form>
                <div class="card-table-scroll" role="region" aria-labelledby="orphan-photos-title" tabindex="0">
                    <table class="card-table orphan-photo-table">
                        <thead>
                            <tr>
                                <th class="orphan-photo-selection" scope="col" data-photo-selection-column hidden>Նշել</th>
                                <th scope="col">Ֆայլի անուն</th>
                                <th scope="col">Չափ (KB)</th>
                                <th scope="col">Թարմացվել է</th>
                                <th scope="col">Գործողություններ</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($orphanPhotos as $photo):
                            $filename = $photo['filename'];
                            $bytes = $photo['size_bytes'] ?? null;
                            $timestamp = $photo['modified_at'] ?? null;
                            $modified = $timestamp === null ? null : (new DateTimeImmutable('@' . $timestamp))->setTimezone($photoTimeZone);
                        ?>
                            <tr>
                                <td class="orphan-photo-selection" data-photo-selection-column hidden>
                                    <input class="orphan-photo-select" type="checkbox" name="filenames[]" form="orphan-photo-bulk"
                                           value="<?= h($filename) ?>" aria-label="<?= h('Նշել լուսանկարը՝ ' . $filename) ?>">
                                </td>
                                <th scope="row"><bdi><?= h($filename) ?></bdi></th>
                                <td class="photo-file-size">
                                    <bdi><?= $bytes === null ? '—' : h(number_format($bytes / 1024, 2, '.', ' ')) ?></bdi>
                                </td>
                                <td class="photo-file-date">
                                    <?php if ($modified !== null): ?>
                                    <time datetime="<?= h($modified->format(DATE_ATOM)) ?>"><?= h($modified->format('d.m.Y H:i')) ?></time>
                                    <?php else: ?>
                                    —
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="orphan-photo-actions">
                                        <a class="text-link card-photo-link" href="<?= h($photo['preview_url']) ?>" target="_blank" rel="noopener"
                                           data-photo-preview data-photo-name="<?= h($filename) ?>"
                                           aria-label="<?= h('Բացել նկարը՝ ' . $filename) ?>">Բացել նկարը</a>
                                        <form class="orphan-photo-removal" method="post" action="<?= h(appUrl('idcheckadm/')) ?>" data-confirm-photo-removal>
                                            <input type="hidden" name="action" value="remove_orphan_photo">
                                            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                            <input type="hidden" name="photo_name" value="<?= h($filename) ?>">
                                            <?php foreach ($query as $key => $value): ?>
                                            <input type="hidden" name="<?= h($key) ?>" value="<?= h($value) ?>">
                                            <?php endforeach; ?>
                                            <button class="button button--danger" type="submit" name="confirm_photo_removal" value="1"
                                                    aria-label="<?= h('Ջնջել լուսանկարը՝ ' . $filename) ?>">Ջնջել</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="card-list-controls">
                    <?php renderAdminPager($orphanPagination, $query, 'orphan_page', 'orphan-photos', 'Առանց համապատասխան քարտի լուսանկարների էջեր'); ?>
                </div>
                <?php else: ?>
                <p class="intro">Առանց համապատասխան քարտի լուսանկարներ չկան։</p>
                <?php endif; ?>
            </section>
        </main>
        <footer class="dashboard-credit">
            <a href="https://davexis.com" target="_blank" rel="noopener noreferrer">
                <span>Developed by</span>
                <img src="<?= h(appUrl('assets/davexis-wordmark.png')) ?>" width="120" height="30" alt="davexis">
            </a>
        </footer>
        <dialog id="card-photo-dialog" class="card-photo-dialog" aria-labelledby="card-photo-title">
            <div class="card-photo-heading">
                <h2 id="card-photo-title">Ուսանողի լուսանկար</h2>
                <form method="dialog">
                    <button class="button button--secondary" type="submit" autofocus>Փակել</button>
                </form>
            </div>
            <img id="card-photo-preview" alt="Ուսանողի լուսանկար" hidden>
            <p id="card-photo-message" role="status" hidden></p>
        </dialog>
    <?php
    renderAdminFooter();
}
