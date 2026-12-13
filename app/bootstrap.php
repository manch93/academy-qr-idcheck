<?php
declare(strict_types=1);

const CARD_NUMBER = '/\A[0-9]{9}\z/D';
const PHOTO_FILE = '/\A([0-9]{1,50})\.(jpe?g|png|webp)\z/iD';

ini_set('display_errors', '0');

function settings(): array
{
    static $config;
    if ($config === null) {
        $file = getenv('ACADEMY_CONFIG') ?: __DIR__ . '/config.local.php';
        $config = is_file($file) ? require $file : [];
        if (!is_array($config)) {
            throw new RuntimeException('Invalid configuration.');
        }
    }
    return $config;
}

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function appUrl(string $path = ''): string
{
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/index.php');
    $directory = dirname($script);
    if (in_array(basename($directory), ['idcheckadm', 'idchekadm'], true)) {
        $directory = dirname($directory);
    }
    $base = rtrim(str_replace('\\', '/', $directory), '/');
    return $base . '/' . ltrim($path, '/');
}

function safeHeaders(): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
}

function today(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Yerevan')))->format('Y-m-d');
}

function verificationStatus(?array $card, string $day): string
{
    if ($card === null) {
        return 'not_found';
    }
    return $card['status'] === 'ACTIVE' && $card['issue_date'] <= $day && $day <= $card['valid_until']
        ? 'verified' : 'invalid';
}

function photoDirectory(array $config): string
{
    return $config['photo_directory'] ?? dirname(__DIR__) . '/storage/photos';
}

function jsonOutput(array $data, int $status): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
