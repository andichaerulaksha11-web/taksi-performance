<?php
declare(strict_types=1);

/**
 * Membaca data dari Google Sheets (12 sheet bulanan, mis. "Januari 2026")
 * dan mengubahnya menjadi baris ringkas per bulan.
 */
final class SheetSource
{
    public const MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli',
        'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    private const CHANNELS = ['grab' => 'Grab', 'gocar' => 'Gocar', 'zona' => 'Zona', 'tiket' => 'TIKET', 'bat' => 'BAT'];

    public array $warnings = [];
    public int $fetchedAt = 0;

    public function __construct(
        private string $sheetId,
        private int $year,
        private int $ttl = 300,
        private ?string $localDir = null
    ) {
    }

    /** @return array<int, list<array>> bulan (1-12) => baris */
    public function load(): array
    {
        $cacheFile = sys_get_temp_dir() . '/dpm_' . md5($this->sheetId . '|' . $this->year . '|' . $this->localDir) . '.json';
        $cached = null;
        if (is_file($cacheFile)) {
            $j = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($j) && isset($j['at'], $j['months'])) {
                $cached = $j;
            }
        }
        if ($cached && (time() - $cached['at']) < $this->ttl) {
            $this->fetchedAt = (int) $cached['at'];
            return $this->normalizeKeys($cached['months']);
        }

        try {
            $months = $this->fetchAll();
        } catch (Throwable $e) {
            if ($cached) { // pakai data lama bila Google sedang tidak bisa dijangkau
                $this->warnings[] = 'Spreadsheet tidak dapat dibaca saat ini, menampilkan data tersimpan terakhir.';
                $this->fetchedAt = (int) $cached['at'];
                return $this->normalizeKeys($cached['months']);
            }
            throw $e;
        }
        $this->fetchedAt = time();
        @file_put_contents($cacheFile, json_encode(['at' => $this->fetchedAt, 'months' => $months]), LOCK_EX);
        return $months;
    }

    private function normalizeKeys(array $m): array
    {
        $out = [];
        foreach ($m as $k => $v) {
            $out[(int) $k] = $v;
        }
        return $out;
    }

    private function sheetName(int $month): string
    {
        return self::MONTHS[$month - 1] . ' ' . $this->year;
    }

    private function fetchAll(): array
    {
        $csv = $this->localDir ? $this->readLocal() : $this->downloadAll();
        $months = [];
        $okCount = 0;
        foreach ($csv as $m => $text) {
            if ($text === null) {
                $months[$m] = [];
                continue;
            }
            $months[$m] = $this->parseSheet($text, $m);
            $okCount++;
        }
        if ($okCount === 0) {
            throw new RuntimeException(
                'Spreadsheet tidak dapat dibaca. Pastikan SHEET_ID benar dan sheet dibagikan dengan akses '
                . '"Siapa saja yang memiliki link" sebagai Pelihat.'
            );
        }
        return $months;
    }

    private function readLocal(): array
    {
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $f = rtrim((string) $this->localDir, '/') . '/' . $this->sheetName($m) . '.csv';
            $out[$m] = is_file($f) ? (string) file_get_contents($f) : null;
        }
        return $out;
    }

    private function downloadAll(): array
    {
        if ($this->sheetId === '') {
            throw new RuntimeException('SHEET_ID belum diisi. Atur environment variable SHEET_ID di Vercel.');
        }
        $mh = curl_multi_init();
        $handles = [];
        for ($m = 1; $m <= 12; $m++) {
            $url = 'https://docs.google.com/spreadsheets/d/' . rawurlencode($this->sheetId)
                . '/gviz/tq?tqx=out:csv&headers=1&sheet=' . rawurlencode($this->sheetName($m));
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_ENCODING => '',
                CURLOPT_USERAGENT => 'DriverPerformanceMonitor/1.0',
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$m] = $ch;
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $m => $ch) {
            $body = (string) curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $trim = ltrim($body, "\xEF\xBB\xBF \t\r\n");
            if ($code !== 200 || $trim === '' || $trim[0] === '<') {
                $this->warnings[] = 'Sheet "' . $this->sheetName($m) . '" tidak dapat dibaca.';
                $out[$m] = null;
            } else {
                $out[$m] = $body;
            }
        }
        curl_multi_close($mh);
        return $out;
    }

    /** @return list<array{d:int,u:string,n:string,r:int,p:int,c:string}> */
    private function parseSheet(string $csv, int $month): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $csv);
        rewind($fh);

        $header = fgetcsv($fh, 0, ',', '"', '');
        if (!$header) {
            fclose($fh);
            return [];
        }
        $idx = $this->mapColumns($header, $this->sheetName($month));

        $rows = [];
        while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($r === [null] || count($r) < 2) {
                continue;
            }
            $date = self::parseDate((string) ($r[$idx['tanggal']] ?? ''));
            if (!$date || $date[0] !== $this->year || $date[1] !== $month) {
                continue;
            }
            $nama = self::cleanName((string) ($r[$idx['nama']] ?? ''));
            if ($nama === '') {
                continue;
            }
            $retase = self::parseNumber((string) ($r[$idx['retase']] ?? ''));
            $rev = self::parseNumber((string) ($r[$idx['pendapatan']] ?? ''));
            if ($retase <= 0 && $rev <= 0) {
                continue;
            }
            $rows[] = [
                'd' => $date[2],
                'u' => self::cleanUnit((string) ($r[$idx['unit']] ?? '')),
                'n' => $nama,
                'r' => max(0, $retase),
                'p' => max(0, $rev),
                'c' => self::cleanChannel((string) ($r[$idx['channel']] ?? '')),
            ];
        }
        fclose($fh);
        return $rows;
    }

    private function mapColumns(array $header, string $sheet): array
    {
        $idx = [];
        foreach ($header as $i => $h) {
            $n = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower((string) $h)));
            if ($n === 'tanggal') $idx['tanggal'] ??= $i;
            elseif ($n === 'unit') $idx['unit'] ??= $i;
            elseif ($n === 'nama') $idx['nama'] ??= $i;
            elseif ($n === 'retase') $idx['retase'] ??= $i;
            elseif ($n === 'channel' || $n === 'channel ') $idx['channel'] ??= $i;
            elseif (str_contains($n, 'pendapatan') && str_contains($n, 'aplikasi')) $idx['pendapatan'] ??= $i;
        }
        $missing = array_diff(['tanggal', 'unit', 'nama', 'retase', 'pendapatan', 'channel'], array_keys($idx));
        if ($missing) {
            throw new RuntimeException('Kolom tidak ditemukan di sheet "' . $sheet . '": ' . implode(', ', $missing)
                . '. Pastikan baris pertama berisi judul kolom.');
        }
        return $idx;
    }

    /** Mengembalikan [tahun, bulan, hari] atau null. Mendukung dd/mm/yyyy dan yyyy-mm-dd. */
    public static function parseDate(string $s): ?array
    {
        $s = trim($s);
        if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})#', $s, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})#', $s, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }
        return checkdate($mo, $d, $y) ? [$y, $mo, $d] : null;
    }

    /** Angka dari sel yang sudah diformat (mis. "357.800" atau "1,234.5"). */
    public static function parseNumber(string $s): int
    {
        $s = trim((string) preg_replace('/^\s*Rp\.?\s*/i', '', trim($s)));
        if (preg_match('/[A-Za-z]/', $s)) { // teks (mis. salah ketik "OR 018") bukan angka
            return 0;
        }
        $s = (string) preg_replace('/[^\d.,\-]/', '', $s);
        if ($s === '' || $s === '-') {
            return 0;
        }
        $hasDot = str_contains($s, '.');
        $hasComma = str_contains($s, ',');
        if ($hasDot && $hasComma) {
            $dec = strrpos($s, '.') > strrpos($s, ',') ? '.' : ',';
            $thou = $dec === '.' ? ',' : '.';
            $s = str_replace($thou, '', $s);
            $s = str_replace($dec, '.', $s);
        } elseif ($hasDot) {
            if (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s)) {
                $s = str_replace('.', '', $s);
            }
        } elseif ($hasComma) {
            $s = preg_match('/^-?\d{1,3}(,\d{3})+$/', $s) ? str_replace(',', '', $s) : str_replace(',', '.', $s);
        }
        return (int) round((float) $s);
    }

    public static function cleanName(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtoupper($s)));
    }

    /** Menyeragamkan kode unit, mis. "OR 14", "0R 016" => "OR 014". */
    public static function cleanUnit(string $s): string
    {
        $s = trim((string) preg_replace('/\s+/u', ' ', mb_strtoupper($s)));
        if (preg_match('/^[O0]R\s*0*(\d+)$/', $s, $m)) {
            return sprintf('OR %03d', (int) $m[1]);
        }
        return $s === '' ? '-' : $s;
    }

    public static function cleanChannel(string $s): string
    {
        $s = trim($s);
        if ($s === '') {
            return 'Lainnya';
        }
        return self::CHANNELS[mb_strtolower($s)] ?? $s;
    }
}
