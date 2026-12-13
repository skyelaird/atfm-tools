<?php

declare(strict_types=1);

namespace Atfm\Ingestion;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;

/**
 * NAV CANADA NOTAM feed (CFPS) -> static files for TopSky and vATIS.
 *
 * One request per FIR (site=CZQM etc.) per run, every 30 min. CFPS returns every
 * NOTAM located in the FIR, aerodromes included, so the same pull serves:
 *
 *   public/topsky/aup.txt          TopSky AUP text file. Area activation
 *                                  periods worked out from B) C) D), so TopSky
 *                                  never has to parse the NOTAM itself.
 *                                  Use with ACTIVE:AUP:<area id>.
 *   public/topsky/notamj/<FIR>.txt Same NOTAMs in CFPS's {\"raw\" : \"..\" shape, real line breaks.
 *   public/topsky/notam/<FIR>.txt  The raw NOTAMs with real line breaks, each
 *                                  wrapped in <NOTAM>...</NOTAM>, for TopSky's
 *                                  custom NOTAM source (HTTP_NOTAM_Source=0).
 *   public/rsc/<ICAO>.txt|.json    Latest Runway Surface Condition per
 *                                  aerodrome, English part only.
 *   public/topsky/status.json      What was built, from which fetch, and any
 *                                  D) schedules that fell back to B)-C).
 *
 * Why this exists: CFPS wraps each NOTAM in JSON-in-JSON, so TopSky's own
 * NOTAM reader receives "\n" escapes instead of line breaks. It still matches
 * the area name in E) but produces no activation times.
 *
 * Safety properties, deliberate:
 *   - A failed fetch never empties anything. The last good response per FIR is
 *     cached in tmp/navcan-notams/ and the outputs are rebuilt from the cache.
 *   - Files are written atomically (temp file + rename), so TopSky never reads
 *     a half-written file.
 *   - A D) schedule we cannot parse falls back to the whole B)-C) window and is
 *     listed in status.json. Showing an area active for longer is the safe
 *     direction; showing it inactive while it is active is not.
 *   - Read-only towards NAV CANADA: one GET per FIR per run, no retries.
 */
final class NavCanadaNotamIngestor
{
    private const DEFAULT_URL   = 'https://plan.navcanada.ca/weather/api/alpha/?alpha=notam&site=';
    private const DEFAULT_SITES = 'CZQM,CZQX,CZUL';

    /** Area activation states we turn into periods (Q-code letters 4-5). */
    private const ACTIVATE_STATES   = ['CA', 'LW'];
    /** Deactivation states, reported only (AUP cannot switch an area off). */
    private const DEACTIVATE_STATES = ['CD'];

    /** Output horizon: periods are published up to this many days ahead. */
    private const HORIZON_DAYS = 7;
    /** TopSky refetches the AUP file this often (seconds). */
    private const AUP_REFRESH  = 900;

    private const MONTHS   = ['JAN'=>1,'FEB'=>2,'MAR'=>3,'APR'=>4,'MAY'=>5,'JUN'=>6,
                              'JUL'=>7,'AUG'=>8,'SEP'=>9,'OCT'=>10,'NOV'=>11,'DEC'=>12];
    private const WEEKDAYS = ['MON'=>1,'TUE'=>2,'WED'=>3,'THU'=>4,'FRI'=>5,'SAT'=>6,'SUN'=>7];

    private ?Client $http = null;
    private string $url;
    /** @var string[] */
    private array $sites;
    private string $rootDir;
    private ?string $sampleDir;
    /** @var callable(string):void */
    private $log;
    private DateTimeImmutable $now;

    public function __construct(string $rootDir, ?callable $log = null, ?DateTimeImmutable $now = null)
    {
        $this->rootDir   = rtrim($rootDir, '/\\');
        $this->url       = $_ENV['NAVCAN_NOTAM_URL'] ?? self::DEFAULT_URL;
        $sites           = $_ENV['NAVCAN_NOTAM_SITES'] ?? self::DEFAULT_SITES;
        $this->sites     = array_values(array_filter(array_map(
            fn ($s) => strtoupper(trim($s)), explode(',', (string) $sites))));
        // Test hook: read <SITE>.json from a folder instead of calling CFPS.
        $this->sampleDir = $_ENV['NAVCAN_NOTAM_SAMPLE_DIR'] ?? null;
        $this->log       = $log ?? function (string $m): void { echo $m, "\n"; };
        $this->now       = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function isEnabled(): bool
    {
        $v = $_ENV['NAVCAN_NOTAM_ENABLED'] ?? 'true';
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    /** @return array<string,mixed> run statistics */
    public function run(): array
    {
        $stats = ['enabled' => self::isEnabled(), 'sites' => [], 'notams' => 0,
                  'aup_lines' => 0, 'areas' => 0, 'rsc_airports' => 0,
                  'fallbacks' => 0, 'errors' => 0];
        if (! $stats['enabled']) {
            return $stats;
        }

        $cacheDir = $this->rootDir . '/tmp/navcan-notams';
        $this->ensureDir($cacheDir);

        // 1. Fetch each FIR, keep the last good response on failure.
        $bySite = [];
        $n = count($this->sites);
        foreach ($this->sites as $i => $site) {
            $t0 = microtime(true);
            $body = $this->fetch($site, $err);
            $cache = "$cacheDir/$site.json";
            $source = 'live';
            if ($body !== null && $this->decodeItems($body) !== null) {
                $this->atomicWrite($cache, $body);
            } else {
                $stats['errors']++;
                $source = is_file($cache) ? 'cache' : 'none';
                $body = $source === 'cache' ? (string) file_get_contents($cache) : null;
            }
            $items = $body !== null ? ($this->decodeItems($body) ?? []) : [];
            $age = is_file($cache) ? (int) ($this->now->getTimestamp() - filemtime($cache)) : null;
            $stats['sites'][$site] = ['source' => $source, 'items' => count($items),
                                      'cache_age_s' => $age, 'error' => $err];
            $this->log(sprintf('site %d/%d %s: %s, %d NOTAMs, %d ms%s', $i + 1, $n, $site,
                $source, count($items), (int) round((microtime(true) - $t0) * 1000),
                $err ? " ($err)" : ''));
            $bySite[$site] = $items;
        }

        // 2. Parse every NOTAM once.
        $notams = [];
        foreach ($bySite as $site => $items) {
            foreach ($items as $it) {
                $raw = $this->rawText($it);
                if ($raw === null) continue;
                $p = $this->parseNotam($raw);
                if ($p === null) continue;
                $p['site'] = $site;
                $notams[$p['id']] = $p;
            }
        }
        // NOTAMC cancels the NOTAM it names; NOTAMR replaces it.
        foreach ($notams as $p) {
            if ($p['ref'] !== null) unset($notams[$p['ref']]);
        }
        $notams = array_filter($notams, fn ($p) => $p['kind'] !== 'C');
        $stats['notams'] = count($notams);

        // 3. Outputs.
        $areaOut = $this->buildAup($notams);
        $stats['aup_lines'] = count($areaOut['lines']);
        $stats['areas']     = count($areaOut['areas']);
        $stats['fallbacks'] = count($areaOut['fallbacks']);

        $pub = $this->rootDir . '/public';
        $this->ensureDir("$pub/topsky/notam");
        $this->ensureDir("$pub/topsky/notamj");
        $this->ensureDir("$pub/rsc");

        $aup = 'REFRESH_INTERVAL:' . self::AUP_REFRESH . "\n" . implode("\n", $areaOut['lines']) . "\n";
        $this->atomicWrite("$pub/topsky/aup.txt", $aup);

        foreach ($bySite as $site => $items) {
            $txt = '';
            foreach ($notams as $p) {
                if ($p['site'] === $site) $txt .= "<NOTAM>\n" . $p['raw'] . "\n</NOTAM>\n";
            }
            $this->atomicWrite("$pub/topsky/notam/$site.txt", $txt);

            // Same NOTAMs in the shape TopSky already parsed from CFPS
            // ({\"raw\" : \"...\", \"english\"), but with real line breaks.
            // Lets the CFPS prefix/suffix settings be reused unchanged, so the
            // only difference from CFPS is the line breaks.
            $j = '';
            foreach ($notams as $p) {
                if ($p['site'] === $site) $j .= '{\\"raw\\" : \\"' . $p['raw'] . '\\", \\"english\\"' . "\n";
            }
            $this->atomicWrite("$pub/topsky/notamj/$site.txt", $j);
        }

        $rsc = $this->buildRsc($notams);
        $stats['rsc_airports'] = count($rsc);
        $index = [];
        foreach ($rsc as $icao => $r) {
            $this->atomicWrite("$pub/rsc/$icao.txt", $r['text'] . "\n");
            $this->atomicWrite("$pub/rsc/$icao.json", json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $index[$icao] = ['notam' => $r['notam'], 'issued' => $r['issued'], 'valid_to' => $r['valid_to']];
        }
        ksort($index);
        $this->atomicWrite("$pub/rsc/index.json", json_encode(
            ['generated' => $this->now->format('Y-m-d\TH:i\Z'), 'airports' => $index],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $status = [
            'generated'     => $this->now->format('Y-m-d\TH:i:s\Z'),
            'source'        => 'NAV CANADA CFPS',
            'sites'         => $stats['sites'],
            'areas'         => $areaOut['areas'],
            'deactivations' => $areaOut['deactivations'],
            'fallbacks'     => $areaOut['fallbacks'],
        ];
        $this->atomicWrite("$pub/topsky/status.json",
            json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        return $stats;
    }

    // ------------------------------------------------------------------ fetch

    private function fetch(string $site, ?string &$err): ?string
    {
        $err = null;
        if ($this->sampleDir !== null) {
            $f = rtrim($this->sampleDir, '/\\') . "/$site.json";
            if (! is_file($f)) { $err = 'no sample file'; return null; }
            return (string) file_get_contents($f);
        }
        try {
            $this->http ??= new Client([
                'timeout'         => 30.0,
                'connect_timeout' => 10.0,
                'headers'         => [
                    'User-Agent' => 'atfm-tools (+https://github.com/skyelaird/atfm-tools)',
                    'Accept'     => 'application/json',
                ],
            ]);
            $res = $this->http->get($this->url . rawurlencode($site));
            return (string) $res->getBody();
        } catch (\Throwable $e) {
            $err = substr($e->getMessage(), 0, 200);
            return null;
        }
    }

    /** @return array<int,array<string,mixed>>|null */
    private function decodeItems(string $body): ?array
    {
        $d = json_decode($body, true);
        if (! is_array($d) || ! isset($d['data']) || ! is_array($d['data'])) return null;
        return $d['data'];
    }

    /** CFPS "text" is itself JSON with the ICAO NOTAM under "raw". */
    private function rawText(array $item): ?string
    {
        if (($item['type'] ?? '') !== 'notam') return null;
        $t = json_decode((string) ($item['text'] ?? ''), true);
        $raw = is_array($t) ? ($t['raw'] ?? null) : null;
        if (! is_string($raw) || $raw === '') return null;
        return self::englishOnly(str_replace(["\r\n", "\r"], "\n", $raw));
    }

    /**
     * Drop the French part of a bilingual NOTAM: "\n\nFR:\n..." inside E),
     * up to the next F)/G) item or the closing bracket (Joel, 2026-12-13).
     */
    public static function englishOnly(string $raw): string
    {
        $raw = preg_replace('/\n\s*FR:\s*\n.*?(?=\n[FG]\)\s|\)\s*$)/s', '', $raw) ?? $raw;
        // RSC NOTAMs: drop the "ADDN NON-GRF/TALPA INFO:" heading (Joel, 2026-12-13).
        // The CRFI/RMK lines under it stay.
        // Remove only the heading line so the paragraph break before CRFI/RMK stays,
        // then tidy blank runs and any blank line left before the closing bracket.
        $raw = preg_replace('/ADDN NON-GRF\/TALPA INFO:[ \t]*\n?/', '', $raw) ?? $raw;
        $raw = preg_replace('/\n{3,}/', "\n\n", $raw) ?? $raw;
        return preg_replace('/\s+\)\s*$/', ')', $raw) ?? $raw;
    }

    // ------------------------------------------------------------------ parse

    /** @return array<string,mixed>|null */
    public function parseNotam(string $raw): ?array
    {
        if (! preg_match('/^\(?\s*([A-Z]\d{4}\/\d{2})\s+NOTAM([NRC])(?:\s+([A-Z]\d{4}\/\d{2}))?/', $raw, $h)) {
            return null;
        }
        $body = preg_replace('/\)\s*$/', '', $raw);
        // Split into items A) .. G). Q) is matched separately.
        $items = [];
        if (preg_match_all('/(?:^|\s)([A-G])\)\s/', $body, $m, PREG_OFFSET_CAPTURE)) {
            $cnt = count($m[1]);
            for ($i = 0; $i < $cnt; $i++) {
                $start = $m[0][$i][1] + strlen($m[0][$i][0]);
                $end   = $i + 1 < $cnt ? $m[0][$i + 1][1] : strlen($body);
                $items[$m[1][$i][0]] ??= trim(substr($body, $start, $end - $start));
            }
        }
        $q = null;
        if (preg_match('/Q\)\s*([A-Z]{4})\/(Q[A-Z]{4})\/[^\/]*\/[^\/]*\/[^\/]*\/(\d{3})\/(\d{3})/', $body, $qm)) {
            $q = ['fir' => $qm[1], 'code' => $qm[2], 'lower_fl' => (int) $qm[3], 'upper_fl' => (int) $qm[4]];
        }
        $e = $items['E'] ?? '';
        // Bilingual NOTAMs: keep the English part.
        $eEn = trim(preg_split('/\n\s*FR:\s*\n/', $e)[0]);
        return [
            'id'    => $h[1],
            'kind'  => $h[2],
            'ref'   => ($h[3] ?? '') !== '' ? $h[3] : null,
            'q'     => $q,
            'A'     => $items['A'] ?? null,
            'B'     => $items['B'] ?? null,
            'C'     => $items['C'] ?? null,
            'D'     => isset($items['D']) ? preg_replace('/\s+/', ' ', $items['D']) : null,
            'E'     => $eEn,
            'F'     => $items['F'] ?? null,
            'G'     => $items['G'] ?? null,
            'raw'   => $raw,
        ];
    }

    private function parseDt(?string $s): ?DateTimeImmutable
    {
        if ($s === null || ! preg_match('/^(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})/', $s, $m)) return null;
        $dt = DateTimeImmutable::createFromFormat('!y-m-d H:i', "$m[1]-$m[2]-$m[3] $m[4]:$m[5]", new DateTimeZone('UTC'));
        return $dt ?: null;
    }

    /** Vertical limit in feet; null if unreadable. */
    private function parseLimit(?string $s, bool $upper): ?int
    {
        if ($s === null) return null;
        $s = strtoupper(trim($s));
        if (preg_match('/^(SFC|GND)\b/', $s)) return 0;
        if (preg_match('/^UNL\b/', $s)) return 999999;
        if (preg_match('/^FL\s*(\d{1,3})\b/', $s, $m)) return (int) $m[1] * 100;
        if (preg_match('/^(\d{1,6})\s*FT\b/', $s, $m)) return (int) $m[1];
        return null;
    }

    // ------------------------------------------------------------ area output

    /**
     * @param array<string,array<string,mixed>> $notams
     * @return array{lines:string[],areas:array,deactivations:array,fallbacks:array}
     */
    private function buildAup(array $notams): array
    {
        $lines = []; $areas = []; $deact = []; $fallbacks = [];
        $horizon = $this->now->modify('+' . self::HORIZON_DAYS . ' days');

        foreach ($notams as $p) {
            $code = $p['q']['code'] ?? '';
            // Q R/W . . . : navigation warnings / airspace restrictions only.
            if (! preg_match('/^Q[RW][A-Z]([A-Z]{2})$/', $code, $cm)) continue;
            $state = $cm[1];
            $ids = $this->areaIds($p['E']);
            if (! $ids) continue;

            if (in_array($state, self::DEACTIVATE_STATES, true)) {
                foreach ($ids as $id) $deact[] = ['area' => $id, 'notam' => $p['id'], 'B' => $p['B'], 'C' => $p['C']];
                continue;
            }
            if (! in_array($state, self::ACTIVATE_STATES, true)) continue;

            $b = $this->parseDt($p['B']);
            if ($b === null) continue;
            $cIsPerm = $p['C'] === null || str_starts_with((string) $p['C'], 'PERM');
            $c = $cIsPerm ? $horizon : ($this->parseDt($p['C']) ?? $horizon);

            $lower = $this->parseLimit($p['F'], false) ?? (($p['q']['lower_fl'] ?? 0) * 100);
            $upper = $this->parseLimit($p['G'], true)  ?? (($p['q']['upper_fl'] ?? 999) * 100);
            if ($upper >= 99900) $upper = 999999;

            $periods = null;
            if ($p['D'] !== null && $p['D'] !== '') {
                $periods = $this->expandSchedule($p['D'], $b, $c);
                if ($periods === null) {
                    $fallbacks[] = ['notam' => $p['id'], 'D' => $p['D']];
                }
            }
            $periods ??= [[$b, $c]];

            $user = $p['id'];
            foreach ($periods as [$s, $e]) {
                if ($e <= $this->now || $s >= $horizon) continue;   // past or too far ahead
                foreach ($ids as $id) {
                    $lines[] = sprintf('%s:%s:%s:0:%s:%s:%d:%d:%s', $id,
                        $s->format('ymd'), $e->format('ymd'), $s->format('Hi'), $e->format('Hi'),
                        $lower, $upper, $user);
                }
            }
            foreach ($ids as $id) {
                $areas[$id][] = ['notam' => $p['id'], 'B' => $p['B'], 'C' => $p['C'], 'D' => $p['D'],
                                 'lower_ft' => $lower, 'upper_ft' => $upper];
            }
        }
        sort($lines);
        ksort($areas);
        return ['lines' => array_values(array_unique($lines)), 'areas' => $areas,
                'deactivations' => $deact, 'fallbacks' => $fallbacks];
    }

    /**
     * CYR606, CYD744, CYA731(M) ... from the English E) text.
     * "CYR727 (AREA 2)" becomes CYR727/2, the TopSky name for a stacked tier;
     * AREA 1 is the base name. TopSky lists CYA731(M),CYA731 in its
     * ACTIVE:AUP line, so a NOTAM written with or without (M) both match.
     */
    public function areaIds(string $e): array
    {
        if (! preg_match_all('/\b(CY[RDA]\d{3})(\(M\))?(?:\s*\(?\s*AREA\s+(\d)\s*\)?)?/', $e, $m, PREG_SET_ORDER)) {
            return [];
        }
        $ids = [];
        foreach ($m as $x) {
            $id = $x[1] . ($x[2] ?? '');
            $tier = (int) ($x[3] ?? 0);
            $ids[] = $tier > 1 ? "$id/$tier" : $id;
        }
        return array_values(array_unique($ids));
    }

    /**
     * Expand an item D) schedule into concrete periods inside [B, C].
     * Handles the forms seen in Canadian NOTAMs:
     *   DAILY 1400-2100 [1500-1700 ...]
     *   MON-FRI 1400-2100, SAT 1400-1800
     *   DEC 12 1700-2000, DEC 13-15 1400-1700, NOV 20-JAN 05 1400-2100
     *   NOV 20-DEC 05 MON-FRI 1400-2100
     *   1400-2100            (times only = every day)
     * Returns null if any group is unreadable (caller falls back to B-C).
     *
     * @return array<int,array{0:DateTimeImmutable,1:DateTimeImmutable}>|null
     */
    public function expandSchedule(string $d, DateTimeImmutable $b, DateTimeImmutable $c): ?array
    {
        $d = strtoupper(trim(preg_replace('/\s+/', ' ', $d)));
        $wd = '(?:MON|TUE|WED|THU|FRI|SAT|SUN)';
        $mon = '(?:JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)';
        $groupRe = "/^(?:(?<daily>DAILY)\s+)?"
                 . "(?:(?<m1>$mon)\s+(?<d1>\d{1,2})(?:\s*-\s*(?:(?<m2>$mon)\s+)?(?<d2>\d{1,2}))?\s+)?"
                 . "(?:(?<wd>$wd(?:\s*-\s*$wd)?(?:\s*,?\s*$wd(?:\s*-\s*$wd)?)*)\s+)?"
                 . "(?<times>\d{4}\s*-\s*\d{4}(?:\s+\d{4}\s*-\s*\d{4})*)$/";

        // Split on commas, but a comma inside a weekday list ("MON, WED 1400-...")
        // belongs to that group: re-join pieces that do not end in a time range.
        $groups = []; $buf = '';
        foreach (explode(',', $d) as $piece) {
            $buf = $buf === '' ? trim($piece) : $buf . ', ' . trim($piece);
            if (preg_match('/\d{4}\s*-\s*\d{4}$/', $buf)) { $groups[] = $buf; $buf = ''; }
        }
        if ($buf !== '') return null;

        $periods = [];
        $firstDay = $b->setTime(0, 0);
        $lastDay  = $c->setTime(0, 0);
        foreach ($groups as $g) {
            if (! preg_match($groupRe, $g, $m)) return null;
            $times = [];
            preg_match_all('/(\d{2})(\d{2})\s*-\s*(\d{2})(\d{2})/', $m['times'], $tm, PREG_SET_ORDER);
            foreach ($tm as $t) {
                if ((int) $t[1] > 24 || (int) $t[3] > 24 || (int) $t[2] > 59 || (int) $t[4] > 59) return null;
                $times[] = [(int) $t[1], (int) $t[2], (int) $t[3], (int) $t[4]];
            }

            // Date range of this group (default: B..C).
            $from = $firstDay; $to = $lastDay;
            if (($m['m1'] ?? '') !== '') {
                $from = $this->dayIn($m['m1'], (int) $m['d1'], $b);
                if ($from === null) return null;
                if (($m['d2'] ?? '') !== '') {
                    $to = $this->dayIn(($m['m2'] ?? '') !== '' ? $m['m2'] : $m['m1'], (int) $m['d2'], $from);
                    if ($to === null) return null;
                } else {
                    $to = $from;
                }
            }
            $days = ($m['wd'] ?? '') !== '' ? $this->weekdaySet($m['wd']) : null;

            for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
                if ($days !== null && ! isset($days[(int) $day->format('N')])) continue;
                foreach ($times as [$h1, $i1, $h2, $i2]) {
                    $s = $day->setTime($h1 % 24, $i1)->modify($h1 === 24 ? '+1 day' : '+0 day');
                    $e = $day->setTime($h2 % 24, $i2)->modify($h2 === 24 ? '+1 day' : '+0 day');
                    if ($e <= $s) $e = $e->modify('+1 day');           // over midnight
                    if ($s < $b) $s = $b;                                // clip to B-C
                    if ($e > $c) $e = $c;
                    if ($e > $s) $periods[] = [$s, $e];
                }
            }
        }
        usort($periods, fn ($x, $y) => $x[0] <=> $y[0]);
        return $periods;
    }

    /** The given month/day on or after $ref (handles NOV..JAN year wrap). */
    private function dayIn(string $mon, int $day, DateTimeImmutable $ref): ?DateTimeImmutable
    {
        $mo = self::MONTHS[$mon] ?? null;
        if ($mo === null || $day < 1 || $day > 31) return null;
        $y = (int) $ref->format('Y');
        $dt = $ref->setDate($y, $mo, $day)->setTime(0, 0);
        if ($dt < $ref->setTime(0, 0)->modify('-31 days')) $dt = $dt->setDate($y + 1, $mo, $day);
        return $dt;
    }

    /** "MON-FRI, SUN" -> [1=>true,...,5=>true,7=>true] */
    private function weekdaySet(string $s): array
    {
        $set = [];
        foreach (preg_split('/\s*,\s*|\s+(?=[A-Z]{3})/', trim($s)) as $part) {
            if ($part === '') continue;
            $r = array_map('trim', explode('-', $part));
            $a = self::WEEKDAYS[$r[0]] ?? null;
            $z = self::WEEKDAYS[$r[1] ?? $r[0]] ?? null;
            if ($a === null || $z === null) continue;
            for ($i = $a, $n = 0; $n < 7; $i = $i % 7 + 1, $n++) {
                $set[$i] = true;
                if ($i === $z) break;
            }
        }
        return $set;
    }

    // ------------------------------------------------------------- RSC output

    /**
     * Latest RSC NOTAM per aerodrome (A), English part only.
     * @param array<string,array<string,mixed>> $notams
     * @return array<string,array<string,mixed>>
     */
    private function buildRsc(array $notams): array
    {
        $best = [];
        foreach ($notams as $p) {
            if (! preg_match('/^RSC\s/', $p['E'])) continue;
            $icao = strtoupper((string) $p['A']);
            if (! preg_match('/^[A-Z]{4}$/', $icao)) continue;
            $c = $this->parseDt($p['C']);
            if ($c !== null && $c <= $this->now) continue;
            if (! isset($best[$icao]) || strcmp((string) $p['B'], (string) $best[$icao]['B']) > 0) {
                $best[$icao] = $p;
            }
        }

        $out = [];
        foreach ($best as $icao => $p) {
            // Paragraphs are separated by blank lines; join wrapped lines.
            $paras = array_values(array_filter(array_map(
                fn ($x) => trim(preg_replace('/\s+/', ' ', $x)),
                preg_split('/\n\s*\n/', $p['E']))));
            $runways = []; $crfi = []; $rmk = [];
            foreach ($paras as $para) {
                if (str_starts_with($para, 'RSC ')) {
                    // Only a per-runway CRFI line ("CRFI 10 ...") or a remark is split
                    // off; an inline "CRFI N/R." inside the runway text stays put.
                    $parts = preg_split('/(?=CRFI \d{2}[LCR]?(?:\/\d{2}[LCR]?)? )|(?=RMK: )/', $para);
                    $runways[] = trim(array_shift($parts));
                    foreach ($parts as $x) {
                        $x = trim($x);
                        if (str_starts_with($x, 'CRFI ')) $crfi[] = $x; elseif ($x !== '') $rmk[] = $x;
                    }
                } elseif (str_starts_with($para, 'ADDN NON-GRF/TALPA INFO:')) {
                    $rest = trim(substr($para, strlen('ADDN NON-GRF/TALPA INFO:')));
                    foreach (preg_split('/(?=CRFI )|(?=RMK: )/', $rest) as $x) {
                        $x = trim($x);
                        if ($x === '') continue;
                        if (str_starts_with($x, 'CRFI ')) $crfi[] = $x; else $rmk[] = $x;
                    }
                } else {
                    foreach (preg_split('/(?=CRFI )|(?=RMK: )/', $para) as $x) {
                        $x = trim($x);
                        if ($x === '') continue;
                        if (str_starts_with($x, 'CRFI ')) $crfi[] = $x;
                        elseif (str_starts_with($x, 'RMK: ')) $rmk[] = $x;
                    }
                }
            }
            // CRFI NR/NR/NR carries no information.
            $crfi = array_values(array_filter($crfi, fn ($x) => ! preg_match('/^CRFI \S+ NR\/NR\/NR\.?$/', $x)));
            $rmk  = array_map(fn ($x) => preg_replace('/\s+\./', '.', $x), $rmk);

            // vATIS drops free text after a colon or a double space, so neither may
            // reach the output: "RMK: TWY ..." becomes "RMK TWY ...".
            $clean = fn (string $x): string => trim(preg_replace('/\s+/', ' ', str_replace(':', ' ', $x)));
            $runways = array_map($clean, $runways);
            $crfi    = array_map($clean, $crfi);
            $rmk     = array_map($clean, $rmk);
            $lines = array_merge($runways, $crfi, $rmk);
            $out[$icao] = [
                'airport'  => $icao,
                'notam'    => $p['id'],
                'issued'   => $p['B'],
                'valid_to' => $p['C'],
                'runways'  => $runways,
                'crfi'     => $crfi,
                'remarks'  => $rmk,
                'text'     => implode("\n", $lines),
                // vATIS ignores line breaks in fetched text and uses <br>.
                'vatis'    => implode('<br>', $lines),
            ];
        }
        ksort($out);
        return $out;
    }

    // ---------------------------------------------------------------- helpers

    private function atomicWrite(string $path, string $content): void
    {
        $this->ensureDir(dirname($path));
        $tmp = $path . '.tmp' . getmypid();
        if (file_put_contents($tmp, $content) === false) {
            throw new \RuntimeException("cannot write $tmp");
        }
        if (! rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("cannot replace $path");
        }
    }

    private function ensureDir(string $dir): void
    {
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException("cannot create $dir");
        }
    }

    private function log(string $m): void
    {
        ($this->log)('[navcan-notams] ' . gmdate('H:i:s') . 'Z ' . $m);
    }
}
