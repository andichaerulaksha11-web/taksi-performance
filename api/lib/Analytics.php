<?php
declare(strict_types=1);

/** Menghitung semua angka yang ditampilkan di dashboard. */
final class Analytics
{
    private const SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    /** @param array<int, list<array>> $byMonth */
    public static function build(array $byMonth, int $year, int $minDays): array
    {
        $with = array_keys(array_filter($byMonth, fn($r) => count($r) > 0));
        if (!$with) {
            throw new RuntimeException('Belum ada data di spreadsheet untuk tahun ' . $year . '.');
        }
        $cur = max($with);
        $curRows = $byMonth[$cur];
        $cutoff = max(array_column($curRows, 'd'));
        $prev = ($cur > 1 && !empty($byMonth[$cur - 1])) ? $cur - 1 : null;
        // periode pembanding: tanggal 1 s.d. tanggal terakhir data bulan ini (bila bulan lalu lebih pendek, semua hari terhitung)
        $prevRows = $prev ? array_values(array_filter($byMonth[$prev], fn($r) => $r['d'] <= $cutoff)) : [];

        $minDays = max(1, min($minDays, $cutoff));
        $sCur = self::summarize($curRows);
        $sPrev = $prev ? self::summarize($prevRows) : null;

        $monthName = SheetSource::MONTHS[$cur - 1];
        $period = ($cutoff === 1 ? '1' : '1–' . $cutoff) . ' ' . $monthName . ' ' . $year;
        $prevPeriod = $prev ? (($cutoff === 1 ? '1' : '1–' . $cutoff) . ' ' . SheetSource::MONTHS[$prev - 1]) : null;

        $drivers = self::drivers($curRows, $prevRows);
        usort($drivers, fn($a, $b) => [$b['retase'], $b['revenue'], $a['nama']] <=> [$a['retase'], $a['revenue'], $b['nama']]);

        $eligible = array_values(array_filter($drivers, fn($d) => $d['days'] >= $minDays));
        $top = array_slice($drivers, 0, 10);
        $bottom = $eligible;
        usort($bottom, fn($a, $b) => [$a['retase'], $a['revenue'], $a['nama']] <=> [$b['retase'], $b['revenue'], $b['nama']]);
        $bottom = array_slice($bottom, 0, 10);

        $points = array_map(fn($d) => [
            'nama' => $d['nama'],
            'x' => round($d['retase'] / $d['days'], 2),
            'y' => (int) round($d['revenue'] / $d['days']),
            'days' => $d['days'],
        ], $eligible);

        return [
            'year' => $year,
            'monthLabel' => $monthName . ' ' . $year,
            'period' => $period,
            'prevPeriod' => $prevPeriod,
            'cutoffDay' => $cutoff,
            'minDays' => $minDays,
            'cards' => [
                'revenue' => ['value' => $sCur['revenue'], 'delta' => self::pct($sCur['revenue'], $sPrev['revenue'] ?? null)],
                'avgRevenue' => ['value' => $sCur['avgRevenue'], 'delta' => self::pct($sCur['avgRevenue'], $sPrev['avgRevenue'] ?? null)],
                'retase' => ['value' => $sCur['retase'], 'delta' => self::pct($sCur['retase'], $sPrev['retase'] ?? null)],
                'avgRetase' => ['value' => round($sCur['avgRetase'], 2), 'delta' => self::pct($sCur['avgRetase'], $sPrev['avgRetase'] ?? null)],
                'drivers' => count($drivers),
            ],
            'trend' => self::trend($byMonth, $cur, $cutoff, $year),
            'top' => $top,
            'bottom' => $bottom,
            'scatter' => [
                'points' => $points,
                'medianX' => self::median(array_column($points, 'x')),
                'medianY' => self::median(array_column($points, 'y')),
            ],
            'drivers' => $drivers,
        ];
    }

    private static function summarize(array $rows): array
    {
        $rev = 0;
        $ret = 0;
        $dd = [];
        foreach ($rows as $r) {
            $rev += $r['p'];
            $ret += $r['r'];
            $dd[$r['n'] . '|' . $r['d']] = 1;
        }
        $n = max(1, count($dd));
        return ['revenue' => $rev, 'retase' => $ret, 'driverDays' => count($dd),
            'avgRevenue' => (int) round($rev / $n), 'avgRetase' => $ret / $n];
    }

    private static function pct(float|int $now, float|int|null $before): ?float
    {
        if ($before === null || $before <= 0) {
            return null;
        }
        return round(($now - $before) / $before * 100, 1);
    }

    private static function drivers(array $curRows, array $prevRows): array
    {
        $agg = [];
        foreach ($curRows as $r) {
            $k = $r['n'];
            $agg[$k] ??= ['nama' => $k, 'retase' => 0, 'revenue' => 0, 'dayset' => [], 'units' => []];
            $agg[$k]['retase'] += $r['r'];
            $agg[$k]['revenue'] += $r['p'];
            $agg[$k]['dayset'][$r['d']] = 1;
            if ($r['u'] !== '-') {
                $agg[$k]['units'][$r['u']] = ($agg[$k]['units'][$r['u']] ?? 0) + 1;
            }
        }
        $prev = [];
        foreach ($prevRows as $r) {
            $prev[$r['n']] = ($prev[$r['n']] ?? 0) + $r['r'];
        }
        $out = [];
        foreach ($agg as $k => $a) {
            arsort($a['units']);
            $unit = $a['units'] ? (string) array_key_first($a['units']) : '-';
            $p = $prev[$k] ?? 0;
            $out[] = [
                'nama' => $a['nama'],
                'unit' => $unit,
                'retase' => $a['retase'],
                'revenue' => $a['revenue'],
                'days' => count($a['dayset']),
                'prevRetase' => $p,
                'delta' => $a['retase'] - $p,
            ];
        }
        return $out;
    }

    private static function trend(array $byMonth, int $cur, int $cutoff, int $year): array
    {
        $labels = [];
        $total = [];
        $perChannel = [];
        $chanTotals = [];
        $monthIdx = [];
        foreach ($byMonth as $m => $rows) {
            foreach ($rows as $r) {
                $chanTotals[$r['c']] = ($chanTotals[$r['c']] ?? 0) + $r['r'];
            }
        }
        arsort($chanTotals);
        $channels = array_keys($chanTotals);
        foreach ($byMonth as $m => $rows) {
            if (!$rows) {
                continue;
            }
            $monthIdx[] = $m;
        }
        sort($monthIdx);
        foreach ($channels as $c) {
            $perChannel[$c] = [];
        }
        foreach ($monthIdx as $m) {
            $labels[] = self::SHORT[$m - 1];
            $sum = 0;
            $byC = array_fill_keys($channels, 0);
            foreach ($byMonth[$m] as $r) {
                $sum += $r['r'];
                $byC[$r['c']] += $r['r'];
            }
            $total[] = $sum;
            foreach ($channels as $c) {
                $perChannel[$c][] = $byC[$c];
            }
        }
        $partial = $cutoff < (int) date('t', mktime(0, 0, 0, $cur, 1, $year));
        return [
            'labels' => $labels,
            'total' => $total,
            'channels' => $perChannel,
            'partialIndex' => $partial ? count($labels) - 1 : null,
            'partialNote' => $partial ? SheetSource::MONTHS[$cur - 1] . ' baru terisi sampai tanggal ' . $cutoff : null,
        ];
    }

    private static function median(array $v): float
    {
        if (!$v) {
            return 0.0;
        }
        sort($v);
        $n = count($v);
        $mid = intdiv($n, 2);
        return (float) ($n % 2 ? $v[$mid] : ($v[$mid - 1] + $v[$mid]) / 2);
    }
}
