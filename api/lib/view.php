<?php
/** @var array|null $data */
/** @var string|null $error */
/** @var array $warnings */
/** @var int|null $updatedAt */
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$json = $data ? json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : 'null';
?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Driver Performance Monitor · Bosowa Taksi</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<header class="site-header">
  <div class="wrap header-inner">
    <img class="logo" src="/assets/logo.svg" alt="Logo Bosowa Taksi" width="104 px" height="104 px">
    <div>
      <div class="brand">BOSOWA TAKSI</div>
      <div class="brand-sub">DRIVER PERFORMANCE MONITOR</div>
    </div>
  </div>
</header>

<main class="wrap">
<?php if ($error): ?>
  <section class="card notice" role="alert">
    <h1>Data belum bisa ditampilkan</h1>
    <p><?= $e($error) ?></p>
  </section>
<?php else: ?>
  <div class="page-head">
    <div>
      <h1>Driver Performance Monitor</h1>
      <p class="muted">Periode berjalan: <strong id="period"></strong></p>
    </div>
    <p class="muted small" id="updated"><?= $updatedAt ? 'Data diperbarui ' . $e(date('d/m/Y H:i', $updatedAt)) . ' WITA' : '' ?></p>
  </div>
  <?php foreach ($warnings as $w): ?><p class="warn"><?= $e($w) ?></p><?php endforeach; ?>

  <section class="cards" aria-label="Ringkasan bulan berjalan">
    <article class="card kpi"><h2>Total revenue bulan berjalan</h2><p class="num" id="k-revenue"></p><p class="delta" id="d-revenue"></p></article>
    <article class="card kpi"><h2>Rata-rata revenue driver per hari</h2><p class="num" id="k-avgRevenue"></p><p class="delta" id="d-avgRevenue"></p></article>
    <article class="card kpi"><h2>Total retase bulan berjalan</h2><p class="num" id="k-retase"></p><p class="delta" id="d-retase"></p></article>
    <article class="card kpi"><h2>Rata-rata retase driver per hari</h2><p class="num" id="k-avgRetase"></p><p class="delta" id="d-avgRetase"></p></article>
  </section>

  <section class="card">
    <h2>Trend retase bulanan</h2>
    <p class="muted small">Tampilan awal: total semua channel. Klik channel untuk melihatnya saja, klik lagi untuk kembali.</p>
    <div class="legend" id="legend" role="group" aria-label="Pilih channel"></div>
    <div class="chart" style="height:320px"><canvas id="c-trend" role="img" aria-label="Grafik garis trend retase bulanan"></canvas></div>
    <p class="muted small" id="trend-note"></p>
  </section>

  <div class="two">
    <section class="card">
      <h2>Top 10 driver retase tertinggi</h2>
      <p class="muted small">Bulan berjalan, total retase.</p>
      <div class="chart" style="height:360px"><canvas id="c-top" role="img" aria-label="Grafik batang 10 driver retase tertinggi"></canvas></div>
    </section>
    <section class="card">
      <h2>Bottom 10 driver retase terendah</h2>
      <p class="muted small" id="bottom-note"></p>
      <div class="chart" style="height:360px"><canvas id="c-bottom" role="img" aria-label="Grafik batang 10 driver retase terendah"></canvas></div>
    </section>
  </div>

  <section class="card">
    <h2>Peta produktivitas driver</h2>
    <p class="muted small" id="scatter-note"></p>
    <div class="chart" style="height:420px"><canvas id="c-scatter" role="img" aria-label="Grafik sebar retase per hari terhadap pendapatan per hari"></canvas></div>
  </section>

  <section class="card">
    <div class="table-head">
      <div>
        <h2>Detail performa driver</h2>
        <p class="muted small" id="table-note"></p>
      </div>
      <label class="search"><span class="sr">Cari driver atau unit</span><input id="q" type="search" placeholder="Cari nama atau unit"></label>
    </div>
    <div class="table-wrap">
      <table id="tbl">
        <thead><tr>
          <th><button data-k="nama">Nama driver</button></th>
          <th><button data-k="unit">Unit</button></th>
          <th class="r"><button data-k="retase">Total retase</button></th>
          <th class="r"><button data-k="revenue">Pendapatan</button></th>
          <th class="r"><button data-k="delta">Dibanding bulan lalu</button></th>
        </tr></thead>
        <tbody></tbody>
      </table>
    </div>
  </section>
  <script type="application/json" id="dpm-data"><?= $json ?></script>
<?php endif; ?>
</main>

<footer class="site-footer"><div class="wrap">© 2026 Bosowa Transportation. All rights reserved</div></footer>

<?php if (!$error): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script src="/assets/app.js"></script>
<?php endif; ?>
</body>
</html>
