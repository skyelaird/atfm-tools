<?php

declare(strict_types=1);

namespace Atfm\Ingestion;

/**
 * One METAR source and one decoder for every runway page (v0.7.126).
 *
 * The AAR page and the CZQM Runway Advisor used to read different reports
 * (AVWX vs VATSIM), so the same airport could get two different answers.
 * Both now read this: the VATSIM METAR - the report vATIS broadcasts - then
 * NOAA aviationweather.gov, then AVWX when AVWX_TOKEN is set in the server .env. The key
 * never reaches a browser.
 *
 * decode() returns the subset of AVWX's JSON shape the pages read, so a page
 * written against AVWX works unchanged. It is the PHP twin of the Runway
 * Advisor's parseMetar(); keep the two in step.
 */
final class MetarFeed
{
    public const CACHE_TTL = 60;          // seconds between upstream fetches per airport
    public const STALE_MAX = 1800;        // serve a cached report this old if upstream fails

    private string $cacheDir;

    public function __construct(?string $cacheDir = null)
    {
        $this->cacheDir = $cacheDir ?? (__DIR__ . '/../../data/cache');
    }

    /** @return array<string,mixed>|null decoded METAR + source/fetched_at/stale, or null */
    public function get(string $icao): ?array
    {
        $icao = strtoupper($icao);
        if (!preg_match('/^[A-Z]{4}$/', $icao)) {
            return null;
        }
        $file = $this->cacheDir . "/metar-{$icao}.json";
        $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $age = is_array($cached) ? time() - (int) filemtime($file) : null;

        if (is_array($cached) && $age < self::CACHE_TTL) {
            return self::shape($cached, $age, false);
        }

        $raw = null;
        $source = null;
        $vatsim = self::http('https://metar.vatsim.net/' . $icao);
        if ($vatsim !== null) {
            $line = trim(strtok($vatsim, "\n") ?: '');
            if (str_starts_with($line, $icao . ' ')) {
                $raw = $line;
                $source = 'VATSIM';
            }
        }
        // Second source: NOAA aviationweather.gov (no key). Same real-world report
        // VATSIM relays; used when metar.vatsim.net fails (v0.7.151 - CYOW went
        // blank on the AAR page while VATSIM's endpoint wasn't answering us).
        if ($raw === null) {
            $noaa = self::http('https://aviationweather.gov/api/data/metar?ids=' . $icao . '&format=raw');
            $line = trim((string) preg_replace('/^(METAR|SPECI)\s+/', '', trim(strtok((string) $noaa, "\n") ?: '')));
            if (str_starts_with($line, $icao . ' ')) {
                $raw = $line;
                $source = 'NOAA';
            }
        }
        $token = $_ENV['AVWX_TOKEN'] ?? getenv('AVWX_TOKEN') ?: '';
        if ($raw === null && $token !== '') {
            $j = json_decode((string) self::http('https://avwx.rest/api/metar/' . $icao . '?token=' . rawurlencode($token)), true);
            if (is_array($j) && !empty($j['raw'])) {
                $raw = trim((string) $j['raw']);
                $source = 'AVWX';
            }
        }

        if ($raw !== null) {
            $rec = ['raw' => $raw, 'source' => $source];
            if (!is_dir($this->cacheDir)) {
                @mkdir($this->cacheDir, 0775, true);
            }
            $tmp = $file . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, json_encode($rec)) !== false) {
                @rename($tmp, $file);
            }
            return self::shape($rec, 0, false);
        }
        if (is_array($cached) && $age < self::STALE_MAX) {
            return self::shape($cached, $age, true);
        }
        return null;
    }

    /** @param array{raw:string,source:string} $rec */
    private static function shape(array $rec, int $age, bool $stale): ?array
    {
        $d = self::decode($rec['raw']);
        if ($d === null) {
            return null;
        }
        $d['source'] = $rec['source'];
        $d['age_s'] = $age;
        $d['stale'] = $stale;
        return $d;
    }

    private static function http(string $url): ?string
    {
        $ctx = stream_context_create(['http' => [
            'timeout'       => 6,
            'ignore_errors' => true,
            'header'        => "User-Agent: atfm-tools (+https://github.com/skyelaird/atfm-tools)\r\n",
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        return ($status === 200 && is_string($body) && $body !== '') ? $body : null;
    }

    public static function visSm(string $tok): ?float
    {
        if ($tok === 'CAVOK') {
            return 10.0;
        }
        if (preg_match('#^([PM])?(\d+)?\s?(?:(\d)/(\d+))?SM$#', $tok, $m) && (($m[2] ?? '') !== '' || ($m[3] ?? '') !== '')) {
            $v = (($m[2] ?? '') !== '' ? (int) $m[2] : 0);
            if (($m[3] ?? '') !== '') {
                $v += (int) $m[3] / (int) $m[4];
            }
            return (float) $v;
        }
        if (preg_match('/^(\d{4})$/', $tok, $m)) {
            return (int) $m[1] >= 9999 ? 10.0 : (int) $m[1] / 1609.34;
        }
        return null;
    }

    /** AVWX-shaped subset; null when there is no wind group (not a usable METAR). */
    public static function decode(string $raw): ?array
    {
        $body = explode(' RMK', $raw)[0];
        $t = preg_split('/\s+/', trim($body)) ?: [];
        $out = ['raw' => $raw, 'wind_direction' => null, 'wind_speed' => null, 'wind_gust' => null,
                'visibility' => null, 'clouds' => [], 'wx_codes' => [], 'altimeter' => null, 'flight_rules' => null];
        $skip = ['AUTO', 'COR', 'CAVOK', 'NSC', 'SKC', 'CLR', 'NCD', 'NOSIG'];
        $n = count($t);
        for ($i = 2; $i < $n; $i++) {
            $tok = $t[$i];
            if (preg_match('/^(\d{3}|VRB)(\d{2,3})(?:G(\d{2,3}))?(KT|MPS)$/', $tok, $m)) {
                $k = $m[4] === 'MPS' ? 1.944 : 1;
                $out['wind_direction'] = ['value' => $m[1] === 'VRB' ? null : (int) $m[1], 'repr' => $m[1]];
                $out['wind_speed'] = ['value' => (int) round((int) $m[2] * $k)];
                if (($m[3] ?? '') !== '') {
                    $out['wind_gust'] = ['value' => (int) round((int) $m[3] * $k)];
                }
                continue;
            }
            if (preg_match('/^\d{3}V\d{3}$/', $tok)) {
                continue;
            }
            if (preg_match('/^\d$/', $tok) && isset($t[$i + 1]) && preg_match('#^\d/\d+SM$#', $t[$i + 1])) {
                $repr = $tok . ' ' . $t[$i + 1];
                $out['visibility'] = ['value' => self::visSm($repr), 'repr' => $repr];
                $i++;
                continue;
            }
            if (preg_match('#^([PM])?\d*/?\d*SM$#', $tok) || $tok === 'CAVOK' || preg_match('/^\d{4}$/', $tok)) {
                $v = self::visSm($tok);
                if ($v !== null && $out['visibility'] === null) {
                    $out['visibility'] = ['value' => $v, 'repr' => $tok];
                    continue;
                }
            }
            if (preg_match('/^(FEW|SCT|BKN|OVC|VV)(\d{3})/', $tok, $m)) {
                $out['clouds'][] = ['type' => $m[1], 'altitude' => (int) $m[2], 'repr' => $tok];
                continue;
            }
            if (preg_match('/^([AQ])(\d{4})$/', $tok)) {
                $out['altimeter'] = ['repr' => $tok];
                continue;
            }
            if (preg_match('/^[-+]?(VC)?[A-Z]{2,8}$/', $tok) && !in_array($tok, $skip, true)) {
                $out['wx_codes'][] = ['repr' => $tok, 'value' => $tok];
            }
        }
        $ceil = INF;
        foreach ($out['clouds'] as $c) {
            if (in_array($c['type'], ['BKN', 'OVC', 'VV'], true)) {
                $ceil = min($ceil, $c['altitude']);
            }
        }
        $vis = $out['visibility']['value'] ?? 10;
        $out['flight_rules'] = ($ceil < 5 || $vis < 1) ? 'LIFR'
            : (($ceil < 10 || $vis < 3) ? 'IFR'
            : (($ceil <= 30 || $vis <= 5) ? 'MVFR' : 'VFR'));
        return $out['wind_speed'] ? $out : null;
    }
}
