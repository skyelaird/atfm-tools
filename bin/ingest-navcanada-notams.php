<?php

declare(strict_types=1);

// Cron entry-point: pull NAV CANADA NOTAMs (CFPS) for the configured FIRs and
// publish TopSky area activations (AUP file), a clean NOTAM feed for TopSky,
// and per-aerodrome RSC text for vATIS. Runs every 30 min, off :00/:30 per repo convention.
//
//   7,37 * * * *  cd ~/atfm-tools && php bin/ingest-navcanada-notams.php >> logs/navcan-notams.log 2>&1
//
// Env (all optional):
//   NAVCAN_NOTAM_ENABLED=true          set false to no-op
//   NAVCAN_NOTAM_SITES=CZQM,CZQX,CZUL  one CFPS request per FIR per run
//   NAVCAN_NOTAM_SAMPLE_DIR=...        test only: read <SITE>.json from disk
//
// See src/Ingestion/NavCanadaNotamIngestor.php for outputs and safety rules.

require __DIR__ . '/../vendor/autoload.php';

\Atfm\Bootstrap::boot(__DIR__ . '/..');

// Watchdog: a cron run must never pile up behind a hung request.
set_time_limit(120);

$start = microtime(true);
echo "[navcan-notams] start " . gmdate('Y-m-d H:i:s') . "Z\n";

if (! \Atfm\Ingestion\NavCanadaNotamIngestor::isEnabled()) {
    echo "[navcan-notams] disabled (NAVCAN_NOTAM_ENABLED=false) — no-op\n";
    exit(0);
}

try {
    $r = (new \Atfm\Ingestion\NavCanadaNotamIngestor(__DIR__ . '/..'))->run();
} catch (\Throwable $e) {
    fwrite(STDERR, "[navcan-notams] ERROR: " . $e->getMessage() . "\n");
    exit(1);
}

printf(
    "[navcan-notams] done notams=%d areas=%d aup_lines=%d rsc_airports=%d d_fallbacks=%d fetch_errors=%d elapsed_ms=%d\n",
    $r['notams'], $r['areas'], $r['aup_lines'], $r['rsc_airports'], $r['fallbacks'], $r['errors'],
    (int) round((microtime(true) - $start) * 1000)
);
exit($r['errors'] > 0 ? 2 : 0);
