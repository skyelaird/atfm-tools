<?php

declare(strict_types=1);

namespace Atfm\Atis;

/** vATIS NumberFormatExtensions: ToWordString, ToSerialFormat, ToGroupForm. */
final class Speech
{
    private const UNITS = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'niner', 'one zero', 'one one',
        'one two', 'one three', 'one four', 'one five', 'one six', 'one seven', 'one eight', 'one niner'];
    private const TENS = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'niner'];

    /** ToWordString (aviation digits, "niner"). */
    public static function word(int $n): string
    {
        if ($n === 0) return 'zero';
        if ($n < 0) return 'minus ' . self::word(-$n);
        $w = '';
        if (intdiv($n, 1000000) > 0) { $w .= self::word(intdiv($n, 1000000)) . ' million '; $n %= 1000000; }
        if (intdiv($n, 1000) > 0) { $w .= self::word(intdiv($n, 1000)) . ' thousand '; $n %= 1000; }
        if (intdiv($n, 100) > 0) { $w .= self::word(intdiv($n, 100)) . ' hundred '; $n %= 100; }
        if ($n > 0) {
            $w .= $n < 20 ? self::UNITS[$n] : self::TENS[intdiv($n, 10)] . ' ' . self::UNITS[$n % 10];
        }
        return rtrim($w, ' ');
    }

    /** ToSerialFormat(int). */
    public static function serial(int $n, bool $leadingZero = false): string
    {
        $t = [];
        if ($n < 10 && $leadingZero) $t[] = 'zero';
        foreach (str_split((string) abs($n)) as $d) $t[] = self::word((int) $d);
        return ($n < 0 ? 'minus ' : '') . implode(' ', $t);
    }

    /** ToSerialFormat(string): digit by digit, "point"/"decimal" for a dot. */
    public static function serialString(?string $s, bool $decimal = false): ?string
    {
        if ($s === null || $s === '' || ! preg_match('/^[+-]?[0-9]+(\.[0-9]+)?$/', $s)) return $s;
        $neg = $s[0] === '-'; $pos = $s[0] === '+';
        $num = ($neg || $pos) ? substr($s, 1) : $s;
        $g = [];
        foreach (explode('.', $num) as $part) {
            $g[] = trim(implode(' ', array_map(fn ($d) => self::word((int) $d), str_split($part))));
        }
        $r = implode($decimal ? ' decimal ' : ' point ', $g);
        return $neg ? 'minus ' . $r : ($pos ? 'plus ' . $r : $r);
    }

    /** ToGroupForm (plain English: "one thousand two hundred and fifty"). */
    public static function group(int $n): string
    {
        if ($n === 0) return 'zero';
        if ($n < 0) return 'minus ' . self::group(-$n);
        $u = ['zero','one','two','three','four','five','six','seven','eight','nine','ten','eleven','twelve','thirteen','fourteen','fifteen','sixteen','seventeen','eighteen','nineteen'];
        $t = ['zero','ten','twenty','thirty','forty','fifty','sixty','seventy','eighty','ninety'];
        $w = '';
        if (intdiv($n, 1000000) > 0) { $w .= self::group(intdiv($n, 1000000)) . ' million '; $n %= 1000000; }
        if (intdiv($n, 1000) > 0) { $w .= self::group(intdiv($n, 1000)) . ' thousand '; $n %= 1000; }
        if (intdiv($n, 100) > 0) { $w .= self::group(intdiv($n, 100)) . ' hundred '; $n %= 100; }
        if ($n > 0) {
            if ($w !== '') $w .= 'and ';
            $w .= $n < 20 ? $u[$n] : $t[intdiv($n, 10)] . ($n % 10 > 0 ? '-' . $u[$n % 10] : '');
        }
        return $w;
    }
}
