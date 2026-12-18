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

$debug = false;
$error = null;
$data = null;
$warnings = [];
$updatedAt = null;
try {
    $source = new SheetSource($sheetId, $year, $ttl, $localDir);
    $debug = isset($_GET['debug']);
    $byMonth = $source->load($debug);
    $warnings = $source->warnings;
    $updatedAt = $source->fetchedAt;
    $data = Analytics::build($byMonth, $year, $minDays);
} catch (Throwable $e) {
    $error = $e->getMessage();
}

if ($error || $debug) {
    if ($error) {
        http_response_code(503);
    }
    header('Cache-Control: no-store');
} elseif ($warnings) {
    header('Cache-Control: public, s-maxage=30'); // ada sheet gagal dibaca: coba lagi segera
} else {
    header('Cache-Control: public, s-maxage=' . $ttl . ', stale-while-revalidate=' . ($ttl * 2));
}
if ($debug) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Diagnosa</title><body style="font:14px system-ui;padding:20px"><h1>Diagnosa pembacaan spreadsheet</h1>';
    echo $error ? '<p style="color:#B91C1C"><b>' . htmlspecialchars($error) . '</b></p>' : '';
    echo '<table border="1" cellpadding="6" style="border-collapse:collapse"><tr><th>Sheet</th><th>Status</th><th>HTTP</th><th>Baris data</th><th>Valid</th><th>Tanggal tak terbaca</th><th>Bulan/tahun tak cocok</th><th>Nama kosong</th><th>Retase &amp; pendapatan 0</th><th>Contoh tanggal</th><th>Keterangan</th></tr>';
    foreach (isset($source) ? $source->stats : [] as $st) {
        $h = fn($k) => htmlspecialchars((string) ($st[$k] ?? ''));
        echo '<tr><td>' . $h('sheet') . '</td><td>' . $h('status') . '</td><td>' . $h('http') . '</td><td>' . $h('baris_data') . '</td><td>' . $h('valid')
            . '</td><td>' . $h('tanggal_tidak_terbaca') . '</td><td>' . $h('bulan_tahun_tidak_cocok') . '</td><td>' . $h('nama_kosong') . '</td><td>' . $h('retase_dan_pendapatan_nol')
            . '</td><td>' . $h('contoh_tanggal') . '</td><td>' . $h('keterangan') . $h('dipakai') . '</td></tr>';
    }
    echo '</table><p>Sheet yang statusnya "gagal" tidak berhasil diambil dari Google. "Valid" = baris yang dipakai dashboard.</p></body>';
    exit;
}
header('Content-Type: text/html; charset=utf-8');
require __DIR__ . '/lib/view.php';
