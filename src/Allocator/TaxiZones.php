<?php

declare(strict_types=1);

namespace Atfm\Allocator;

/**
 * Taxi time lookup from apron-zone × runway configuration.
 *
 * Data is a copy of the CDM plugin's file (CZQM-vACC/CDM/taxizones.txt),
 * rebuilt 2026-11-28 from OpenStreetMap apron and runway geometry. Each zone
 * is a 4-vertex polygon (usually a rotated rectangle) around an apron. Zones
 * are listed smallest first and, like the plugin, the FIRST zone containing
 * the aircraft wins, so our taxi time matches what the plugin computes.
 * The taxi time (in minutes) varies by which zone the aircraft is parked in
 * and which runway is active.
 *
 * Usage:
 *   $taxi = TaxiZones::lookup('CYYZ', 44.6890, -79.6280, '24L');
 *   // Returns 12 (Terminal 1 → Runway 24L) or null if no zone matches.
 *
 * When no zone matches (aircraft position not inside any defined apron
 * polygon), falls back to null and the caller should use the airport's
 * default_exot_min as before.
 */
final class TaxiZones
{
    /**
     * @var array<string, list<array{
     *   runway: string,
     *   bl_lat: float, bl_lon: float,
     *   tl_lat: float, tl_lon: float,
     *   tr_lat: float, tr_lon: float,
     *   br_lat: float, br_lon: float,
     *   taxi_min: int
     * }>> Keyed by airport ICAO.
     */
    private static ?array $zones = null;

    /**
     * Look up the taxi time for an aircraft parked at (lat, lon) at the
     * given airport, heading to the specified runway.
     *
     * @return int|null Taxi time in minutes, or null if no zone matches.
     */
    public static function lookup(string $icao, float $lat, float $lon, ?string $runway = null): ?int
    {
        self::ensureLoaded();

        $icao = strtoupper($icao);
        if (! isset(self::$zones[$icao])) {
            return null;
        }

        // Per runway, the first zone containing the position wins (plugin
        // semantics; the file lists zones smallest first so an apron beats
        // its surroundings).
        $firstByRunway = [];
        foreach (self::$zones[$icao] as $z) {
            $rwy = strtoupper($z['runway']);
            if (isset($firstByRunway[$rwy])) {
                continue;
            }
            if (self::pointInPolygon($lat, $lon, $z)) {
                $firstByRunway[$rwy] = $z['taxi_min'];
            }
        }
        if ($firstByRunway === []) {
            return null;
        }
        if ($runway !== null && isset($firstByRunway[strtoupper($runway)])) {
            return $firstByRunway[strtoupper($runway)];
        }

        // No runway given (or none matched for it): median across runways.
        $times = array_values($firstByRunway);
        sort($times);
        return $times[intdiv(count($times), 2)];
    }

    /**
     * Get the list of all taxi times for an airport+runway combination,
     * regardless of position. Useful for validation / display.
     *
     * @return list<int> All defined taxi times for this airport+runway.
     */
    public static function allForRunway(string $icao, string $runway): array
    {
        self::ensureLoaded();
        $icao = strtoupper($icao);
        $runway = strtoupper($runway);
        $times = [];
        foreach (self::$zones[$icao] ?? [] as $z) {
            if (strtoupper($z['runway']) === $runway) {
                $times[] = $z['taxi_min'];
            }
        }
        return $times;
    }

    /**
     * Ray-casting point-in-polygon over the zone's four vertices, in file
     * order (BL, TL, TR, BR). Works for rotated rectangles, which an
     * axis-aligned bounding box would over-include.
     */
    private static function pointInPolygon(float $lat, float $lon, array $z): bool
    {
        $v = [
            [$z['bl_lat'], $z['bl_lon']],
            [$z['tl_lat'], $z['tl_lon']],
            [$z['tr_lat'], $z['tr_lon']],
            [$z['br_lat'], $z['br_lon']],
        ];
        $inside = false;
        for ($i = 0, $j = 3; $i < 4; $j = $i++) {
            [$yi, $xi] = $v[$i];
            [$yj, $xj] = $v[$j];
            if ((($yi > $lat) !== ($yj > $lat))
                && ($lon < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi)) {
                $inside = ! $inside;
            }
        }
        return $inside;
    }

    private static function ensureLoaded(): void
    {
        if (self::$zones !== null) {
            return;
        }
        self::$zones = [];
        $path = __DIR__ . '/../../data/taxizones.txt';
        if (! file_exists($path)) {
            return;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === ';' || $line[0] === '#') {
                continue;
            }
            $parts = explode(':', $line);
            if (count($parts) !== 11) {
                continue;
            }
            $icao = strtoupper($parts[0]);
            self::$zones[$icao][] = [
                'runway'  => $parts[1],
                'bl_lat'  => (float) $parts[2],
                'bl_lon'  => (float) $parts[3],
                'tl_lat'  => (float) $parts[4],
                'tl_lon'  => (float) $parts[5],
                'tr_lat'  => (float) $parts[6],
                'tr_lon'  => (float) $parts[7],
                'br_lat'  => (float) $parts[8],
                'br_lon'  => (float) $parts[9],
                'taxi_min' => (int) $parts[10],
            ];
        }
    }
}
