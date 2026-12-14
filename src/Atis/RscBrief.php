<?php

declare(strict_types=1);

namespace Atfm\Atis;

/**
 * Cuts one RSC runway line down to what a simulator pilot can act on:
 * runway, runway condition codes, the contaminant (once when all three
 * thirds agree) and the validity window. Remarks (chemical residue,
 * windrows, snowbanks, width, "all RWYCC downgraded", ...) are dropped:
 * they change nothing a pilot can set, and a downgrade is already in the
 * codes. Keeps the RSC voice within a closed vocabulary.
 *
 *   RSC 23 5/5/5 100 PCT WET, 100 PCT WET, 100 PCT WET. CHEMICAL RESIDUE
 *   PRESENT. VALID DEC 14 1344 - DEC 14 2144.
 *   -> RSC 23 5/5/5 100 PCT WET. VALID DEC 14 1344 - DEC 14 2144.
 */
final class RscBrief
{
    public static function line(string $line): string
    {
        $line = trim((string) preg_replace('/\s+/', ' ', $line));
        if (! preg_match('/^RSC (\S+) (.*)$/', $line, $m)) return $line;
        [$rwy, $rest] = [$m[1], $m[2]];

        $valid = preg_match('/\bVALID [A-Z]{3} \d{1,2} \d{4} - [A-Z]{3} \d{1,2} \d{4}/', $rest, $v) ? $v[0] : '';

        $codes = '';
        if (preg_match('/^([0-6])\/([0-6])\/([0-6]) /', $rest, $c)) {
            $codes = "$c[1]/$c[2]/$c[3]";
            $rest = substr($rest, strlen($c[0]));
        }

        // The first sentence is the runway's condition, thirds separated by commas.
        $cond = trim(preg_split('/\.(?:\s|$)/', $rest, 2)[0]);
        if (str_starts_with($cond, 'VALID ')) $cond = '';
        $thirds = array_map('trim', explode(',', $cond));
        if ($codes !== '' && count($thirds) === 3 && count(array_unique($thirds)) === 1) $cond = $thirds[0];

        $out = "RSC $rwy" . ($codes !== '' ? " $codes" : '') . ($cond !== '' ? " $cond" : '') . '.';
        return $valid !== '' ? "$out $valid." : $out;
    }
}
