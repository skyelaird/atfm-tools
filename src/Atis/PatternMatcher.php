<?php

declare(strict_types=1);

namespace Atfm\Atis;

/**
 * vATIS profile "patterns": regex + text/voice replacement templates.
 * Port of vATIS Atis/PatternMatcher.cs Apply/Expand: $1 / ${name} groups,
 * $$ for a dollar, and the functions $digits() $runway() $group() $spell()
 * $phonetic().
 */
final class PatternMatcher
{
    /** @param array<int,array<string,mixed>> $patterns */
    public static function apply(string $text, array $patterns, bool $voice, bool $runwayLeadingZero = true): string
    {
        foreach ($patterns as $p) {
            $re = (string) ($p['pattern'] ?? '');
            if ($re === '') continue;
            $tpl = (string) (($voice ? ($p['voice'] ?? null) : ($p['text'] ?? null)) ?? '');
            $r = @preg_replace_callback('~' . str_replace('~', '\~', $re) . '~u', fn ($m) => self::expand($tpl, $m, $runwayLeadingZero), $text);
            if ($r !== null) $text = $r;
        }
        return $text;
    }

    private static function expand(string $tpl, array $m, bool $lz): string
    {
        $re = '/\$(?:(?<esc>\$)|(?<fn>[A-Za-z]+)\(\s*\$(?:(?<fnnum>\d+)|\{(?<fnname>\w+)\})\s*\)|(?<num>\d+)|\{(?<name>\w+)\})/';
        return preg_replace_callback($re, function ($t) use ($m, $lz) {
            if (($t['esc'] ?? '') !== '') return '$';
            $group = function (string $num, string $name) use ($m): string {
                if ($num !== '') return (string) ($m[(int) $num] ?? '');
                foreach ($m as $k => $v) if (is_string($k) && strcasecmp($k, $name) === 0) return (string) $v;
                return '';
            };
            if (($t['fn'] ?? '') !== '') {
                $fn = strtolower($t['fn']);
                if (! in_array($fn, ['group', 'digits', 'spell', 'phonetic', 'runway'], true)) return $t[0];
                $v = $group($t['fnnum'] ?? '', $t['fnname'] ?? '');
                return match ($fn) {
                    'group' => is_numeric(str_replace(',', '', $v)) ? Speech::group((int) str_replace(',', '', $v)) : $v,
                    'digits' => self::spell($v, 'digits'),
                    'spell' => self::spell($v, 'chars'),
                    'phonetic' => self::spell($v, 'phonetic'),
                    'runway' => self::runway($v, $lz),
                };
            }
            return $group($t['num'] ?? '', $t['name'] ?? '');
        }, $tpl);
    }

    private static function spell(string $v, string $kind): string
    {
        $parts = [];
        foreach (preg_split('//u', $v, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            if (trim($ch) === '') continue;
            if (ctype_digit($ch)) {
                $w = Speech::word((int) $ch);
                $parts[] = match ($kind) {
                    'digits' => $w,
                    'phonetic' => implode(' ', array_map(fn ($c) => VatisAtis::phonetic($c), str_split(str_replace(' ', '', strtoupper($w))))),
                    default => $ch,
                };
            } elseif (ctype_alpha($ch) && $kind !== 'digits') {
                $u = strtoupper($ch);
                $p = $kind === 'phonetic' ? VatisAtis::phonetic($u) : '';
                $parts[] = $p !== '' ? $p : $u;
            } else {
                $parts[] = $ch;
            }
        }
        return implode(' ', $parts);
    }

    private static function runway(string $v, bool $lz): string
    {
        return preg_replace_callback('/\b(0[1-9]|[12]\d|3[0-6]|[1-9])([LRC])?\b/i', function ($r) use ($lz) {
            $n = (int) $r[1];
            $spoken = Speech::serial($n, $lz || str_starts_with($r[1], '0'));
            return $spoken . match (strtoupper($r[2] ?? '')) { 'L' => ' left', 'R' => ' right', 'C' => ' center', default => '' };
        }, $v);
    }
}
