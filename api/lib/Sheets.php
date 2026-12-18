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
    /** @var array<int, array> ringkasan pembacaan per bulan (untuk halaman diagnosa) */
    public array $stats = [];
    public int $fetchedAt = 0;

    public function __construct(
        private string $sheetId,
        private int $year,
        private int $ttl = 300,
        private ?string $localDir = null
    ) {
    }

    /** @return array<int, list<array>> bulan (1-12) => baris */
    public function load(bool $fresh = false): array
    {
        $cacheFile = sys_get_temp_dir() . '/dpm_' . md5($this->sheetId . '|' . $this->year . '|' . $this->localDir) . '.json';
        $cached = null;
        if (is_file($cacheFile)) {
            $j = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($j) && isset($j['at'], $j['months'])) {
                $cached = $j;
            }
        }
        // hasil yang tidak lengkap hanya dipakai 30 detik, supaya cepat dicoba ulang
        $life = !empty($cached['complete']) ? $this->ttl : min(30, $this->ttl);
        if (!$fresh && $cached && (time() - $cached['at']) < $life) {
            $this->fetchedAt = (int) $cached['at'];
            $this->warnings = $cached['warnings'] ?? [];
            $this->stats = $this->normalizeKeys($cached['stats'] ?? []);
            return $this->normalizeKeys($cached['months']);
        }

        try {
            $months = $this->fetchAll($cached ? $this->normalizeKeys($cached['months']) : []);
        } catch (Throwable $e) {
            if ($cached) { // pakai data lama bila Google sedang tidak bisa dijangkau
                $this->warnings[] = 'Spreadsheet tidak dapat dibaca saat ini, menampilkan data tersimpan terakhir.';
                $this->fetchedAt = (int) $cached['at'];
                return $this->normalizeKeys($cached['months']);
            }
            throw $e;
        }
        $this->fetchedAt = time();
        $complete = true;
        foreach ($this->stats as $st) {
            if (($st['status'] ?? '') === 'gagal') {
                $complete = false;
            }
        }
        @file_put_contents($cacheFile, json_encode([
            'at' => $this->fetchedAt, 'complete' => $complete, 'months' => $months,
            'stats' => $this->stats, 'warnings' => $this->warnings,
        ]), LOCK_EX);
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

    private function fetchAll(array $old): array
    {
        $csv = $this->localDir ? $this->readLocal() : $this->downloadAll();
        $months = [];
        $okCount = 0;
        foreach ($csv as $m => $res) {
            $name = $this->sheetName($m);
            if ($res['body'] === null) {
                // gagal dibaca: pakai data tersimpan bulan itu bila ada, jangan dianggap kosong
                $months[$m] = $old[$m] ?? [];
                $this->stats[$m] = ['sheet' => $name, 'status' => 'gagal', 'http' => $res['http'], 'keterangan' => $res['note'],
                    'dipakai' => count($months[$m]) . ' baris dari data tersimpan'];
                $this->warnings[] = 'Sheet "' . $name . '" gagal dibaca (' . $res['note'] . ')'
                    . (!empty($old[$m]) ? '; memakai data tersimpan.' : '; datanya belum tampil.');
                continue;
            }
            [$rows, $st] = $this->parseSheet($res['body'], $m);
            $months[$m] = $rows;
            $this->stats[$m] = ['sheet' => $name, 'status' => 'ok', 'http' => $res['http']] + $st;
            $okCount++;
            if (!$rows) {
                $this->warnings[] = 'Sheet "' . $name . '" terbaca tetapi tidak ada baris yang valid (buka ?debug=1 untuk rinciannya).';
            }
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
            $out[$m] = is_file($f)
                ? ['body' => (string) file_get_contents($f), 'http' => 200, 'note' => '']
                : ['body' => null, 'http' => 0, 'note' => 'file CSV tidak ada'];
        }
        return $out;
    }

    private function curlOptions(string $url): array
    {
        return [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'DriverPerformanceMonitor/1.0',
        ];
    }

    private function url(int $m): string
    {
        return 'https://docs.google.com/spreadsheets/d/' . rawurlencode($this->sheetId)
            . '/gviz/tq?tqx=out:csv&headers=1&sheet=' . rawurlencode($this->sheetName($m));
    }

    /** @return array{body:?string,http:int,note:string} */
    private function judge(string $body, int $code, string $err): array
    {
        $trim = ltrim($body, "\xEF\xBB\xBF \t\r\n");
        if ($code !== 200 || $trim === '' || $trim[0] === '<') {
            $note = $err !== '' ? $err : ($code !== 200 ? 'HTTP ' . $code : ($trim === '' ? 'respons kosong' : 'Google meminta login / sheet tidak dibagikan'));
            return ['body' => null, 'http' => $code, 'note' => $note];
        }
        return ['body' => $body, 'http' => $code, 'note' => ''];
    }

    private function downloadAll(): array
    {
        if ($this->sheetId === '') {
            throw new RuntimeException('SHEET_ID belum diisi. Atur environment variable SHEET_ID di Vercel.');
        }
        $mh = curl_multi_init();
        $handles = [];
        for ($m = 1; $m <= 12; $m++) {
            $ch = curl_init();
            curl_setopt_array($ch, $this->curlOptions($this->url($m)));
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
            $out[$m] = $this->judge((string) curl_multi_getcontent($ch), (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_error($ch));
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        // sheet yang gagal diambil ulang satu per satu (permintaan paralel kadang ditolak Google)
        foreach ($out as $m => $res) {
            for ($try = 0; $res['body'] === null && $try < 2; $try++) {
                usleep(400000 * ($try + 1));
                $ch = curl_init();
                curl_setopt_array($ch, $this->curlOptions($this->url($m)));
                $body = (string) curl_exec($ch);
                $res = $this->judge($body, (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_error($ch));
                curl_close($ch);
            }
            $out[$m] = $res;
        }
        return $out;
    }

    /** @return array{0: list<array>, 1: array} baris valid dan ringkasan pembacaan */
    private function parseSheet(string $csv, int $month): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $csv);
        rewind($fh);
        $st = ['baris_data' => 0, 'valid' => 0, 'tanggal_tidak_terbaca' => 0, 'bulan_tahun_tidak_cocok' => 0,
            'nama_kosong' => 0, 'retase_dan_pendapatan_nol' => 0, 'contoh_tanggal' => '', 'judul_kolom' => ''];

        $header = fgetcsv($fh, 0, ',', '"', '');
        if (!$header) {
            fclose($fh);
            return [[], $st];
        }
        $st['judul_kolom'] = implode(' | ', array_map(fn($h) => trim((string) $h), array_slice($header, 0, 16)));
        $idx = $this->mapColumns($header, $this->sheetName($month));

        $rows = [];
        while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($r === [null] || count($r) < 2) {
                continue;
            }
            $rawDate = trim((string) ($r[$idx['tanggal']] ?? ''));
            if ($rawDate === '' && trim((string) ($r[$idx['nama']] ?? '')) === '') {
                continue; // baris kosong
            }
            $st['baris_data']++;
            if ($st['contoh_tanggal'] === '' && $rawDate !== '') {
                $st['contoh_tanggal'] = $rawDate;
            }
            $date = self::parseDate($rawDate);
            if (!$date) {
                $st['tanggal_tidak_terbaca']++;
                continue;
            }
            if ($date[0] !== $this->year || $date[1] !== $month) {
                $st['bulan_tahun_tidak_cocok']++;
                continue;
            }
            $nama = self::cleanName((string) ($r[$idx['nama']] ?? ''));
            if ($nama === '') {
                $st['nama_kosong']++;
                continue;
            }
            $retase = self::parseNumber((string) ($r[$idx['retase']] ?? ''));
            $rev = self::parseNumber((string) ($r[$idx['pendapatan']] ?? ''));
            if ($retase <= 0 && $rev <= 0) {
                $st['retase_dan_pendapatan_nol']++;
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
        $st['valid'] = count($rows);
        return [$rows, $st];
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
