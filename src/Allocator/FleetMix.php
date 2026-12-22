<?php
declare(strict_types=1);

namespace Atfm\Allocator;

use Atfm\Models\Flight;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Fleet mix for an airport, and what it does to runway capacity.
 *
 * Capacity depends on the mix (FAA AC 150/5060-5 mix index; ICAO wake
 * separation): the same runway gives a different rate with 5 % or 35 % heavies.
 * The mix is a per-airport parameter taken from history, not from the traffic
 * due in the next hour - capacity is not modulated with demand (Joel, 2026-12-18):
 *   _mix in data/runway-configs.json   the airport's fingerprint, set where the
 *          mix matters (heavy share well above a domestic field's: CYYZ, CYVR,
 *          CYUL, CYYC, CYHZ). bin/refresh-mix-param.py writes it from history.
 *   GENERIC  a fixed domestic mix for every other airport
 *   hist   arrivals landed / departures airborne over the last N days (default 30),
 *          only on request (?source=hist) - to refresh or compare a fingerprint
 *   manual wake shares given by the caller
 *
 * Wake is the letter the pilot filed (TYPE/W-EQUIP in the ICAO aircraft field),
 * falling back to a type table. Final-approach speed comes from the approach
 * category table in data/wake-separation.json.
 *
 * Arrivals: pair gap = wake/radar separation (NM) / follower ground speed.
 * Departures: 60 s between successive departures; 120 s behind a heavy for a
 * medium or light; behind a super 120 s for a heavy, 180 s for the rest.
 */
final class FleetMix
{
    /** Fixed mix for airports without a fingerprint (about CYOW/CYWG, 30 d to 2026-12-18). */
    public const GENERIC = ['M|C' => 0.78, 'H|D' => 0.12, 'M|B' => 0.06, 'L|A' => 0.04];

    private const SUPER = ['A388', 'A225'];
    private const HEAVY_EXTRA = ['B788', 'B78X', 'A332', 'A339', 'A338', 'A346', 'A345', 'B764', 'B762',
        'B77F', 'B744', 'B748', 'B74F', 'MD11', 'A306', 'A30B', 'A310', 'IL76', 'C17', 'A400', 'B703', 'DC10', 'KC10'];

    /** @var array<string,array> */
    private array $appCats;
    /** @var array<string,array<string,float>> */
    private array $sepNm;
    /** @var array<string,string> */
    private array $typeToCat = [];

    public function __construct(string $wakeJsonPath)
    {
        $w = json_decode((string) file_get_contents($wakeJsonPath), true);
        $this->appCats = $w['approach_categories'];
        $this->sepNm = $w['separation_nm'];
        foreach ($this->appCats as $cat => $info) {
            foreach ($info['examples'] as $t) {
                $this->typeToCat[$t] = $cat;
            }
        }
    }

    public static function wakeOf(?string $type, ?string $icaoAircraft, ?string $stored = null): string
    {
        if ($stored && in_array($stored, ['L', 'M', 'H', 'J'], true)) {
            return $stored;
        }
        $s = strtoupper(trim((string) $icaoAircraft));
        if (preg_match('#^[A-Z0-9]{2,4}/([LMHJ])\b#', $s, $m)) {     // ICAO: B77W/H-SDE...
            return $m[1];
        }
        if (preg_match('#^([HJ])/[A-Z0-9]{2,4}#', $s, $m)) {         // FAA: H/B77W/L
            return $m[1];
        }
        $t = strtoupper((string) $type);
        if (in_array($t, self::SUPER, true)) return 'J';
        if (in_array($t, self::HEAVY_EXTRA, true)) return 'H';
        return 'M';
    }

    public function appCatOf(?string $type, string $wake): string
    {
        $c = $this->typeToCat[strtoupper((string) $type)] ?? null;
        if ($c) return $c;
        return match ($wake) { 'L' => 'A', 'H', 'J' => 'D', default => 'C' };
    }

    /**
     * Shares by (wake|appcat) bucket for arrivals or departures.
     * @return array{buckets: array<string,float>, source: string, n: int, days: ?int}
     */
    public function mix(string $icao, string $kind, int $days = 30, ?array $manual = null): array
    {
        if ($manual) {
            $tot = array_sum($manual);
            $b = [];
            foreach ($manual as $wake => $pct) {
                $wake = strtoupper((string) $wake);
                if (!in_array($wake, ['L', 'M', 'H', 'J'], true) || $pct <= 0) continue;
                $b[$wake . '|' . $this->appCatOf(null, $wake)] = $pct / $tot;
            }
            if ($b) return ['buckets' => $b, 'source' => 'manual', 'n' => 0, 'days' => null];
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $arr = $kind === 'arr';
        $since = $now->modify("-{$days} days")->format('Y-m-d H:i:s');
        $rows = Flight::where($arr ? 'ades' : 'adep', $icao)
            ->where($arr ? 'aldt' : 'atot', '>=', $since)
            ->get(['aircraft_type', 'aircraft_faa', 'wake_category'])->all();
        $source = 'hist';
        $counts = [];
        foreach ($rows as $f) {
            $w = self::wakeOf($f->aircraft_type, $f->aircraft_faa, $f->wake_category);
            $k = $w . '|' . $this->appCatOf($f->aircraft_type, $w);
            $counts[$k] = ($counts[$k] ?? 0) + 1;
        }
        $n = array_sum($counts);
        if ($n === 0) {
            return ['buckets' => self::GENERIC, 'source' => 'generic', 'n' => 0, 'days' => null];
        }
        $b = [];
        foreach ($counts as $k => $c) $b[$k] = $c / $n;
        return ['buckets' => $b, 'source' => $source, 'n' => $n, 'days' => $days];
    }

    /** Wake shares and an approximate FAA mix index (% medium + 3 × % heavy/super). */
    public static function summary(array $buckets): array
    {
        $w = ['L' => 0.0, 'M' => 0.0, 'H' => 0.0, 'J' => 0.0];
        foreach ($buckets as $k => $p) $w[explode('|', $k)[0]] += $p;
        return [
            'wake_pct'  => array_map(fn($v) => round($v * 100, 1), $w),
            'mix_index' => (int) round(100 * $w['M'] + 300 * ($w['H'] + $w['J'])),
        ];
    }

    /** Arrival leader→follower pairs: probability and time gap (s) at the given headwind. */
    public function arrivalPairs(array $buckets, int $headwindKt, ?float $minNm = null): array
    {
        // $minNm: the unit's minimum on final where wake doesn't set a larger
        // figure (CZVR YVR TCU 5.1: 2.5 NM on a dedicated arrival runway).
        // Replaces the 3 NM radar entries only; wake distances stand.
        $pairs = [];
        foreach ($buckets as $lk => $lp) {
            [$lw] = explode('|', $lk);
            foreach ($buckets as $fk => $fp) {
                [$fw, $fc] = explode('|', $fk);
                $gs = max(($this->appCats[$fc]['vat_kt'] ?? 135) - $headwindKt, 70);
                $nm = $this->sepNm[$lw][$fw] ?? 3;
                if ($minNm !== null && $nm == 3) $nm = $minNm;
                $pairs[] = ['p' => round($lp * $fp, 5), 'gap_s' => round($nm / $gs * 3600, 1)];
            }
        }
        return $pairs;
    }

    public function departurePairs(array $buckets): array
    {
        $w = ['L' => 0.0, 'M' => 0.0, 'H' => 0.0, 'J' => 0.0];
        foreach ($buckets as $k => $p) $w[explode('|', $k)[0]] += $p;
        $pairs = [];
        foreach ($w as $lw => $lp) {
            foreach ($w as $fw => $fp) {
                if ($lp <= 0 || $fp <= 0) continue;
                $gap = 60;
                if ($lw === 'H' && in_array($fw, ['M', 'L'], true)) $gap = 120;
                if ($lw === 'J') $gap = $fw === 'H' ? 120 : ($fw === 'J' ? 60 : 180);
                $pairs[] = ['p' => round($lp * $fp, 5), 'gap_s' => $gap];
            }
        }
        return $pairs;
    }

    public static function rate(array $pairs, float $minGap = 0.0): float
    {
        $e = 0.0;
        $tp = 0.0;
        foreach ($pairs as $pr) { $e += $pr['p'] * max($pr['gap_s'], $minGap); $tp += $pr['p']; }
        return $e > 0 ? 3600 * $tp / $e : 0.0;
    }
}
