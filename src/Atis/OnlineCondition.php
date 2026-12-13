<?php

declare(strict_types=1);

namespace Atfm\Atis;

/**
 * vATIS "onlineCondition" station expressions, e.g. "CZQM_*CTR AND NOT
 * (CYHZ_*APP OR CZQM_L*_APP)" or "LAS_E_GND NOT LAS_W_GND". Port of the
 * vATIS StationExpression grammar without time ranges:
 *   list := or ( [,;] or )* ; or := and ( OR and )* ;
 *   and := not ( [AND] not | NOT not )* ; not := NOT not | ( list ) | callsign
 * A callsign matches any online callsign; * matches any characters.
 */
final class OnlineCondition
{
    /** @param string[] $online */
    public static function evaluate(string $expr, array $online): bool
    {
        preg_match_all('/\s*([(),;]|[A-Za-z0-9_*\-]+)/', $expr, $t);
        $tok = $t[1];
        $i = 0;
        $online = array_map('strtoupper', $online);
        try {
            return self::listExpr($tok, $i, $online);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function listExpr(array $t, int &$i, array $o): bool
    {
        $v = self::orExpr($t, $i, $o);
        while (isset($t[$i]) && ($t[$i] === ',' || $t[$i] === ';')) { $i++; $v = self::orExpr($t, $i, $o) || $v; }
        return $v;
    }

    private static function orExpr(array $t, int &$i, array $o): bool
    {
        $v = self::andExpr($t, $i, $o);
        while (isset($t[$i]) && strtoupper($t[$i]) === 'OR') { $i++; $v = self::andExpr($t, $i, $o) || $v; }
        return $v;
    }

    private static function andExpr(array $t, int &$i, array $o): bool
    {
        $v = self::notExpr($t, $i, $o);
        while (isset($t[$i]) && ! in_array($t[$i], [')', ',', ';'], true) && strtoupper($t[$i]) !== 'OR') {
            if (strtoupper($t[$i]) === 'AND') { $i++; $v = self::notExpr($t, $i, $o) && $v; }
            elseif (strtoupper($t[$i]) === 'NOT') { $i++; $v = ! self::notExpr($t, $i, $o) && $v; }
            else { $v = self::notExpr($t, $i, $o) && $v; }
        }
        return $v;
    }

    private static function notExpr(array $t, int &$i, array $o): bool
    {
        $tok = $t[$i] ?? throw new \RuntimeException('end');
        if (strtoupper($tok) === 'NOT') { $i++; return ! self::notExpr($t, $i, $o); }
        if ($tok === '(') { $i++; $v = self::listExpr($t, $i, $o); $i++; return $v; }
        $i++;
        $re = '/^' . str_replace('\*', '.*', preg_quote(strtoupper($tok), '/')) . '$/';
        foreach ($o as $cs) if (preg_match($re, $cs)) return true;
        return false;
    }
}
