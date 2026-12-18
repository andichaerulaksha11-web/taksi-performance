<?php
declare(strict_types=1);

// Saat dijalankan lokal dengan "php -S", sajikan file statis (assets/) apa adanya.
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $file = dirname(__DIR__) . $path;
    if ($path !== '/' && is_file($file) && !str_starts_with($path, '/api/')) {
        return false;
    }
}

date_default_timezone_set('Asia/Makassar');
require __DIR__ . '/lib/Sheets.php';
require __DIR__ . '/lib/Analytics.php';

$sheetId = trim((string) getenv('SHEET_ID'));
$year = (int) (getenv('SHEET_YEAR') ?: date('Y'));
$ttl = max(0, (int) (getenv('CACHE_TTL') ?: 300));
$minDays = max(1, (int) (getenv('MIN_WORK_DAYS') ?: 5));
$localDir = getenv('LOCAL_CSV_DIR') ?: null;

$error = null;
$data = null;
$warnings = [];
$updatedAt = null;
try {
    $source = new SheetSource($sheetId, $year, $ttl, $localDir);
    $byMonth = $source->load();
    $warnings = $source->warnings;
    $updatedAt = $source->fetchedAt;
    $data = Analytics::build($byMonth, $year, $minDays);
} catch (Throwable $e) {
    $error = $e->getMessage();
}

if ($error) {
    http_response_code(503);
    header('Cache-Control: no-store');
} else {
    header('Cache-Control: public, s-maxage=' . $ttl . ', stale-while-revalidate=' . ($ttl * 2));
}
header('Content-Type: text/html; charset=utf-8');
require __DIR__ . '/lib/view.php';
