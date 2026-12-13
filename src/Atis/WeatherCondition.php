<?php

declare(strict_types=1);

namespace Atfm\Atis;

/**
 * vATIS airport-condition "weatherCondition" expressions, e.g.
 * "rvr <= 1200ft AND rvr > 600ft", "ceiling < 200ft OR visibility < 0.25sm".
 * Port of the subset of vATIS WeatherExpression/WeatherRuleEvaluator that
 * Canadian profiles use: rvr, visibility, ceiling, cloudbase, windspeed, gust,
 * winddir, temperature, dewpoint; AND / OR / NOT and parentheses.
 * A missing unit means metres for rvr/visibility (as vATIS), feet for
 * ceiling/cloudbase, knots for wind.
 */
final class WeatherCondition
{
    private const TO_M = ['m' => 1.0, 'meters' => 1.0, 'metres' => 1.0, 'ft' => 0.3048, 'feet' => 0.3048,
        'km' => 1000.0, 'sm' => 1609.344, 'mi' => 1609.344, 'miles' => 1609.344];

    /** @param array<string,mixed> $m VatisAtis::decode() */
    public static function evaluate(string $expr, array $m): bool
    {
        preg_match_all('/\s*(\(|\)|<=|>=|==|!=|<|>|=|[A-Za-z_]+|-?\d+(?:\.\d+)?(?:\s*(?:ft|feet|m|meters|metres|km|sm|mi|miles|kt|kts|knots|deg|c)\b)?)/i', $expr, $t);
        $tok = array_map('trim', $t[1]);
        $i = 0;
        try {
            $r = self::orExpr($tok, $i, $m);
        } catch (\Throwable) {
            return false;
        }
        return $r;
    }

    private static function orExpr(array $t, int &$i, array $m): bool
    {
        $v = self::andExpr($t, $i, $m);
        while (isset($t[$i]) && strtoupper($t[$i]) === 'OR') { $i++; $v = self::andExpr($t, $i, $m) || $v; }
        return $v;
    }

    private static function andExpr(array $t, int &$i, array $m): bool
    {
        $v = self::notExpr($t, $i, $m);
        while (isset($t[$i]) && strtoupper($t[$i]) === 'AND') { $i++; $v = self::notExpr($t, $i, $m) && $v; }
        return $v;
    }

    private static function notExpr(array $t, int &$i, array $m): bool
    {
        if (isset($t[$i]) && strtoupper($t[$i]) === 'NOT') { $i++; return ! self::notExpr($t, $i, $m); }
        if (($t[$i] ?? '') === '(') { $i++; $v = self::orExpr($t, $i, $m); $i++; return $v; }
        $field = strtolower($t[$i++] ?? '');
        $op = $t[$i++] ?? '';
        $raw = $t[$i++] ?? '';
        if (! preg_match('/^(-?\d+(?:\.\d+)?)\s*([a-z]*)$/i', $raw, $mm)) throw new \RuntimeException('bad value');
        $num = (float) $mm[1];
        $unit = strtolower($mm[2]);
        $actual = self::value($field, $unit, $m);
        if ($actual === null) return false;
        return match ($op) {
            '<' => $actual < $num, '<=' => $actual <= $num, '>' => $actual > $num, '>=' => $actual >= $num,
            '=', '==' => abs($actual - $num) < 1e-9, '!=' => abs($actual - $num) >= 1e-9,
            default => throw new \RuntimeException('bad op'),
        };
    }

    /** Field value in the rule's unit. */
    private static function value(string $field, string $unit, array $m): ?float
    {
        switch ($field) {
            case 'rvr':
                $vals = [];
                foreach ($m['rvr'] as $raw) {
                    if (preg_match('/\/[MP]?(\d{4})(?:VP?(\d{4}))?(FT)?/', $raw, $r)) {
                        $v = (int) $r[1];
                        $vals[] = ! empty($r[3]) ? $v * 0.3048 : (float) $v;
                    }
                }
                if (! $vals) return INF;
                return self::fromMeters(min($vals), $unit ?: 'm');
            case 'visibility': case 'vis':
                if ($m['cavok']) return INF;
                return $m['visM'] === null ? null : self::fromMeters((float) $m['visM'], $unit ?: 'm');
            case 'ceiling':
                $c = null;
                foreach ($m['clouds'] as $l) {
                    if (in_array($l['amount'], ['BKN', 'OVC', 'VV'], true) && ($l['base'] ?? 0) > 0) {
                        $c = $c === null ? $l['base'] : min($c, $l['base']);
                    }
                }
                return $c === null ? INF : self::fromMeters($c * 100 * 0.3048, $unit ?: 'ft');
            case 'cloudbase':
                $c = null;
                foreach ($m['clouds'] as $l) if (($l['base'] ?? 0) > 0) $c = $c === null ? $l['base'] : min($c, $l['base']);
                return $c === null ? INF : self::fromMeters($c * 100 * 0.3048, $unit ?: 'ft');
            case 'windspeed': case 'wind': return $m['wind']['spd'] ?? null;
            case 'gust': case 'windgust': return $m['wind']['gust'] ?? 0.0;
            case 'winddir': case 'winddirection': return $m['wind']['dir'] ?? null;
            case 'temperature': case 'temp': return $m['temp'];
            case 'dewpoint': case 'dew': return $m['dew'];
        }
        throw new \RuntimeException("field $field not supported");
    }

    private static function fromMeters(float $v, string $unit): float
    {
        return $v / (self::TO_M[$unit] ?? 1.0);
    }
}
