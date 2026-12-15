<?php

declare(strict_types=1);

namespace Atfm\Atis;

/**
 * ATIS for vATIS's external generator, built from a vATIS profile kept in
 * data/vatis/*.json, plus what vATIS cannot add by itself:
 *   - RSC for the runways in use, from public/rsc/<ICAO>.json (NAV CANADA
 *     NOTAM ingest), added to the NOTAMs section;
 *   - online conditions evaluated against the live VATSIM feed (the same
 *     60 s cache the Kernel's auth lookup uses);
 *   - weather conditions (LVP, no ops due RVR) as written in the profile.
 * See docs/ATIS-GENERATOR.md.
 */
final class AtisService
{
    private string $root;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? dirname(__DIR__, 2);
    }

    /** @return array{0:VatisAtis,1:string}|null generator and profile file name */
    public function station(string $icao): ?array
    {
        foreach (glob($this->root . '/data/vatis/*.json') ?: [] as $f) {
            $p = json_decode((string) file_get_contents($f), true);
            foreach (($p['stations'] ?? []) as $s) {
                if (strtoupper((string) ($s['identifier'] ?? '')) === $icao && ($s['atisType'] ?? 'Combined') !== 'Departure') {
                    return [new VatisAtis($s), basename($f)];
                }
            }
        }
        return null;
    }

    /**
     * Runways the RSC is wanted for: the vATIS arrival/departure fields if set,
     * else the runway numbers in the preset name ("RWY 05 / 32" -> 05, 32).
     *
     * @return string[]
     */
    public static function runways(string $preset, string $arr = '', string $dep = ''): array
    {
        $src = trim($arr . ' ' . $dep) !== '' ? "$arr $dep" : $preset;
        preg_match_all('/(?<![\d])(0[1-9]|[12]\d|3[0-6])([LCR])?(?![\d])/', strtoupper($src), $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) $out[$x[1] . ($x[2] ?? '')] = true;
        return array_map('strval', array_keys($out)); // '23' as a key becomes int 23
    }

    /** @param string[] $runways @return string[] RSC runway lines still valid */
    public function rsc(string $icao, array $runways, ?\DateTimeImmutable $now = null): array
    {
        $f = $this->root . "/public/rsc/$icao.json";
        if (! is_file($f)) return [];
        $r = json_decode((string) file_get_contents($f), true);
        if (! is_array($r)) return [];
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $to = (string) ($r['valid_to'] ?? '');
        if (preg_match('/^\d{10}$/', $to)) {
            $end = \DateTimeImmutable::createFromFormat('ymdHi', $to, new \DateTimeZone('UTC'));
            if ($end && $end <= $now) return [];
        }
        $out = [];
        foreach ($runways as $rwy) {
            foreach ($r['runways'] ?? [] as $line) {
                if (preg_match('/^RSC ' . preg_quote($rwy, '/') . '\s/', $line)) $out[] = RscBrief::line($line);
            }
        }
        return array_values(array_unique($out));
    }

    /** @return string[] callsigns of controllers online, from the shared feed cache */
    public function online(): array
    {
        $cache = sys_get_temp_dir() . '/atfm_vatsim_feed.json';
        $raw = null;
        if (is_file($cache) && time() - filemtime($cache) < 60) $raw = @file_get_contents($cache);
        if (! $raw) {
            $ctx = stream_context_create(['http' => ['timeout' => 5]]);
            $raw = @file_get_contents('https://data.vatsim.net/v3/vatsim-data.json', false, $ctx);
            if ($raw) @file_put_contents($cache, $raw);
            elseif (is_file($cache)) $raw = @file_get_contents($cache); // stale beats nothing
        }
        $d = $raw ? json_decode($raw, true) : null;
        $out = [];
        foreach (($d['controllers'] ?? []) as $c) {
            if ((int) ($c['facility'] ?? 0) > 0) $out[] = strtoupper((string) $c['callsign']);
        }
        return $out;
    }

    /**
     * @param array<string,string> $q query: preset, metar, letter, arr, dep, rsc (0|1), online (override, comma list),
     *        plain (1 = no airport condition / NOTAM definitions: preset text, weather and RSC only)
     * @return array{text:string,voice:string,rsc:string[],runways:string[],online:string[],profile:string}
     */
    public function build(string $icao, array $q): array
    {
        $icao = strtoupper($icao);
        $st = $this->station($icao) ?? throw new \InvalidArgumentException("no vATIS profile has $icao");
        [$gen, $profile] = $st;
        $preset = (string) ($q['preset'] ?? '');
        if ($gen->preset($preset) === null) throw new \InvalidArgumentException("preset '$preset' not found for $icao");
        $metar = trim((string) ($q['metar'] ?? ''));
        if ($metar === '') throw new \InvalidArgumentException('metar missing');
        $letter = strtoupper(substr(trim((string) ($q['letter'] ?? 'A')), 0, 1)) ?: 'A';

        $runways = self::runways($preset, (string) ($q['arr'] ?? ''), (string) ($q['dep'] ?? ''));
        $rsc = (($q['rsc'] ?? '1') !== '0') ? $this->rsc($icao, $runways) : [];
        $online = array_key_exists('online', $q)
            ? array_values(array_filter(array_map('trim', explode(',', strtoupper((string) $q['online'])))))
            : $this->online();

        $opt = ['notams' => implode(' ', $rsc), 'online' => $online, 'plain' => ($q['plain'] ?? '0') === '1'];
        // vATIS fills $arptcond / $notams with the controller's airport conditions
        // and NOTAMs where it supports them; an older vATIS leaves the literal.
        foreach (['arptcond' => 'composedAirportConditions', 'notams' => 'composedNotams'] as $param => $key) {
            if (array_key_exists($param, $q) && ! str_starts_with((string) $q[$param], '$')) {
                $opt[$key] = (string) $q[$param];
            }
        }
        return [
            'text'    => $gen->text($metar, $preset, $letter, $opt),
            'voice'   => $gen->voice($metar, $preset, $letter, $opt),
            'rsc'     => $rsc,
            'runways' => $runways,
            'online'  => $online,
            'profile' => $profile,
        ];
    }

    /**
     * vATIS rewrites an external reply: "[x]" becomes " x " and whitespace,
     * line breaks included, collapses to one space unless sent as <br>.
     * Brackets are sent as parentheses so "[XPGUARD.NET FOR INFO]." does not
     * come out as "XPGUARD.NET FOR INFO ." on the controller's display.
     */
    public static function forVatisText(string $text): string
    {
        return str_replace(["\r\n", "\n", '[', ']'], ['<br>', '<br>', '(', ')'], $text);
    }
}
