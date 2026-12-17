<?php

declare(strict_types=1);

namespace Atfm\Atis;

use Atfm\Atis\Metar\MetarDecoder;

/**
 * Text ATIS built the way vATIS builds it, driven by a vATIS profile station.
 *
 * A PHP port of the parts of vATIS (github.com/vatis-project/vatis, GPLv3,
 * commit 85bd461 2026-12-03) that turn a METAR plus a preset into the text
 * ATIS: Atis/AtisBuilder.cs (CreateTextAtis, ParseNodesFromMetar),
 * Atis/Nodes/*Node.cs (text side), Atis/Extensions/StaticDefinitionJoiner.cs,
 * StaticDefinitionFilter.cs, WeatherRuleEvaluator.cs / StationExpression.cs
 * (the subset our profiles use), PatternMatcher.cs. Only the Canadian METAR
 * groups are handled: wind, visibility (SM), RVR, present/recent weather,
 * cloud, temperature, dewpoint, altimeter (inHg). No trend, windshear,
 * runway-state, QFE or density altitude.
 *
 * Output is checked against vATIS itself (headless harness) on real METARs;
 * see tests/atis/. What vATIS cannot do and this adds: the NOTAMs free text
 * can be filled by the caller (RSC for the runways in use).
 */
final class VatisAtis
{
    /** @var array<string,mixed> */
    private array $st;
    /** @var array<string,mixed> */
    private array $fmt;

    /** @param array<string,mixed> $station one entry of profile.stations */
    public function __construct(array $station)
    {
        $this->st  = $station;
        $this->fmt = $station['atisFormat'] ?? [];
    }

    public static function fromProfile(string $profilePath, string $icao): self
    {
        $p = json_decode((string) file_get_contents($profilePath), true);
        foreach (($p['stations'] ?? []) as $s) {
            if (strtoupper((string) $s['identifier']) === strtoupper($icao)) {
                return new self($s);
            }
        }
        throw new \InvalidArgumentException("station $icao not in profile");
    }

    /** @return array<string,mixed>|null */
    public function preset(string $name): ?array
    {
        foreach ($this->st['presets'] ?? [] as $p) {
            if (strcasecmp((string) $p['name'], $name) === 0) return $p;
        }
        // Older profiles spelled presets differently ("RWY 23/14", "RWY 23 (CAT II)",
        // "RWY 10 CAT II"): match on runways and CAT category so their installs keep working.
        $key = self::presetKey($name);
        foreach ($this->st['presets'] ?? [] as $p) {
            if (self::presetKey((string) $p['name']) === $key) return $p;
        }
        return null;
    }

    /** Runways (with A/D suffix) and CAT category of a preset name: "RWY 23 / 14" -> "23,14|". */
    private static function presetKey(string $name): string
    {
        $n = strtoupper($name);
        preg_match_all('/\b(\d{2}[AD]?)\b/', $n, $m);
        $cat = preg_match('/\bCAT\s*(III|II|3|2)\b/', $n, $c) ? strtr($c[1], ['III' => '3', 'II' => '2']) : '';
        return implode(',', $m[1]) . '|' . $cat;
    }

    /**
     * @param array{notams?:string,airportConditions?:string,composedAirportConditions?:string,composedNotams?:string,online?:string[]|null,plain?:bool} $opt
     *        notams: free text appended to the preset's NOTAMs (e.g. RSC);
     *        airportConditions: replaces the preset's free text if given;
     *        online: callsigns online, for onlineCondition (null = none known)
     */
    public function text(string $rawMetar, string $presetName, string $letter, array $opt = []): string
    {
        $preset = $this->preset($presetName) ?? throw new \InvalidArgumentException("preset $presetName not found");
        $m = $this->decode($rawMetar);
        $vars = $this->variables($m, $preset, $letter, $opt);

        $t = $this->contractions((string) ($preset['template'] ?? ''), false);
        foreach ($vars as [$find, $text, $aliases]) {
            foreach (array_merge([$find], $aliases) as $name) {
                foreach (["[$name]", '$' . $name] as $ph) {
                    if ($text === '') {
                        $t = preg_replace('/^[^\S\r\n]*' . preg_quote($ph, '/') . '[^\S\r\n]*\r?\n/m', '', $t);
                        $t = str_replace($ph, '', $t);
                    } else {
                        $t = str_replace($ph, $text, $t);
                    }
                }
            }
        }
        $closing = $this->fmt['closingStatement'] ?? [];
        if (! $this->hasClosingVariable($preset) && ($closing['autoIncludeClosingStatement'] ?? false)) {
            $ct = (string) ($closing['template']['text'] ?? '');
            $ct = str_replace(['{letter|word}', '{letter}'], [self::phonetic($letter), $letter], $ct);
            $t .= $ct;
        }
        return self::removeTextParsingCharacters($t);
    }

    /**
     * The voice template with every variable filled, upper-cased: what vATIS
     * passes to its speech formatter (AtisBuilder.BuildVoiceText before
     * FormatForTextToSpeech). Served to vATIS's external generator voice URL,
     * vATIS then applies FormatForTextToSpeech itself, so numbers stay digits
     * and {n}/^rwy/*X/@CONTRACTION markers are left for it.
     */
    public function voice(string $rawMetar, string $presetName, string $letter, array $opt = []): string
    {
        $preset = $this->preset($presetName) ?? throw new \InvalidArgumentException("preset $presetName not found");
        $m = $this->decode($rawMetar);
        $vars = $this->variables($m, $preset, $letter, $opt);

        $t = $this->contractions((string) ($preset['template'] ?? ''), true);
        foreach ($vars as [$find, , $aliases, $voice]) {
            foreach (array_merge([$find], $aliases) as $name) {
                $t = str_replace(["[$name:VOX]", '$' . $name . ':VOX', "[$name]", '$' . $name], $voice, $t);
            }
        }
        $closing = $this->fmt['closingStatement'] ?? [];
        if (! $this->hasClosingVariable($preset) && ($closing['autoIncludeClosingStatement'] ?? false)) {
            $ct = (string) ($closing['template']['voice'] ?? '');
            $t .= str_replace(['{letter|word}', '{letter}'], [self::phonetic($letter), $letter], $ct);
        }
        // Empty weather nodes leave '. . .' runs; vATIS tidies them on its own
        // voice but not on an external reply, so tidy them here.
        $t = preg_replace('/\.(?:\s*\.)+/u', '.', $t);
        return mb_strtoupper($t, 'UTF-8');
    }

    // ------------------------------------------------------------- variables

    /** @return array<int,array{0:string,1:string,2:string[]}> */
    private function variables(array $m, array $preset, string $letter, array $opt): array
    {
        $wind = $this->windText($m);
        $vis  = $this->visText($m);
        $rvr  = implode(' ', array_map(fn ($r) => $this->rvrText($r), $m['rvr']));
        $wx   = $this->wxText($m['wx'], $this->fmt['presentWeather']['template']['text'] ?? '{weather}');
        $cl   = $this->cloudsText($m['clouds']);
        $temp = $m['temp'] !== null ? $this->signed((string) ($this->fmt['temperature']['template']['text'] ?? '{temp}'), 'temp', $m['temp']) : '';
        $dew  = $m['dew'] !== null ? $this->signed((string) ($this->fmt['dewpoint']['template']['text'] ?? '{dewpoint}'), 'dewpoint', $m['dew']) : '';
        $alt  = $m['altimeter'] !== null ? $this->altimeterText($m['altimeter']) : '';
        $rec  = $m['recent'] ? $this->wxText($m['recent'], $this->fmt['recentWeather']['template']['text'] ?? '{weather}') : '';

        $full = "$wind $vis $rvr $wx $cl $temp" . ($temp !== '' || $dew !== '' ? '/' : '') . "$dew $alt $rec   ";
        $full = trim(preg_replace('/\s+/', ' ', $full));

        $time = str_replace(['{day}', '{time}', '{hour}', '{minute}'],
            [sprintf('%02d', $m['day']), sprintf('%02d%02d', $m['hour'], $m['minute']), sprintf('%02d', $m['hour']), sprintf('%02d', $m['minute'])],
            (string) ($this->fmt['observationTime']['template']['text'] ?? '{time}Z'));
        $time = str_ireplace(['{special}', '{type}'], [$this->isSpecial($m) ? 'SPECIAL' : '', $this->isSpecial($m) ? 'SPECI' : 'METAR'], $time);

        // Airport conditions: preset free text + active definitions. Plain: the
        // preset's own text only - no definitions, ticked or weather/online-activated.
        $plain = ! empty($opt['plain']);
        $acDefsAll = $plain ? [] : ($this->st['airportConditionDefinitions'] ?? []);
        $free = array_key_exists('airportConditions', $opt) ? (string) $opt['airportConditions'] : (string) ($preset['airportConditions'] ?? '');
        $ac = '';
        if ($free !== '' || $this->anyEnabled($acDefsAll)) {
            $defs = $this->activeDefinitions($acDefsAll, $m, $opt['online'] ?? null);
            $sep = $this->st['airportConditionsSeparator'] ?? null;
            $custom = self::hasCustomSeparators($defs, $sep);
            $acFree = $custom ? self::cleanUp($free) : $free;
            $before = (bool) ($this->st['airportConditionsBeforeFreeText'] ?? false);
            $acStatic = self::join($defs, $sep, false, ! $before || trim($acFree) === '');
            $ac = self::combine($acFree, $acStatic, $before, $sep);
            $ac = self::finish($ac, $custom);
        } else {
            $ac = self::finish('', false);
        }
        // A vATIS that sends the conditions it composed itself ($arptcond): the
        // controller's selection wins over our copy of the profile.
        if (array_key_exists('composedAirportConditions', $opt)) {
            $ac = trim((string) $opt['composedAirportConditions']);
        }
        // RSC we add goes in the NOTAMs, straight after the conditions; vATIS
        // leaves the last condition unterminated, so close it first.
        if (trim((string) ($opt['notams'] ?? '')) !== '' && trim($ac) !== '' && ! preg_match('/[.!?]\s*$/', $ac)) {
            $ac = rtrim($ac) . '.';
        }
        $acText = self::removeTextParsingCharacters($this->contractions($ac, false));

        // NOTAMs: preset free text (+ caller's text, e.g. RSC) + active definitions.
        $nFree = trim(trim((string) ($preset['notams'] ?? '')) . ' ' . trim((string) ($opt['notams'] ?? '')));
        $nDefsAll = $plain ? [] : ($this->st['notamDefinitions'] ?? []);
        $notams = '';
        if ($nFree !== '' || $this->anyEnabled($nDefsAll)) {
            $defs = $this->activeDefinitions($nDefsAll, $m, $opt['online'] ?? null);
            $sep = $this->st['notamsSeparator'] ?? null;
            $custom = self::hasCustomSeparators($defs, $sep);
            $nf = $custom ? self::cleanUp($nFree) : $nFree;
            $before = (bool) ($this->st['notamsBeforeFreeText'] ?? false);
            $ns = self::join($defs, $sep, false, ! $before || trim($nf) === '');
            $notams = trim(self::finish(self::combine($nf, $ns, $before, $sep), $custom));
            if ($notams !== '') $notams .= ' ';
        }
        // Likewise the NOTAMs ($notams); RSC we add goes after them.
        if (array_key_exists('composedNotams', $opt)) {
            $own = trim((string) $opt['composedNotams']);
            $extra = trim((string) ($opt['notams'] ?? ''));
            if ($own !== '' && $extra !== '' && ! preg_match('/[.!?]$/', $own)) $own .= '.';
            $notams = trim($own . ' ' . $extra);
            if ($notams !== '') $notams .= ' ';
        }
        $notamsText = '';
        if ($notams !== '' && isset($this->fmt['notams']['template']['text'])) {
            $notamsText = str_ireplace('{notams}', $notams, (string) $this->fmt['notams']['template']['text']);
            $notamsText = self::removeTextParsingCharacters($this->contractions($notamsText, false));
        }

        $auto = ($m['auto'] && isset($this->fmt['autoObservation']['textTemplate'])) ? (string) $this->fmt['autoObservation']['textTemplate'] : '';

        $closingT = (string) ($this->fmt['closingStatement']['template']['text'] ?? '');
        $closingT = str_replace(['{letter|word}', '{letter}'], [self::phonetic($letter), $letter], $closingT);

        $v = $this->voiceNodes($m);
        $acVoice = $this->contractions($ac, true);
        $notamsVoice = '';
        if ($notams !== '' && isset($this->fmt['notams']['template']['voice'])) {
            $notamsVoice = $this->contractions(str_ireplace('{notams}', $notams, (string) $this->fmt['notams']['template']['voice']), true);
        }
        $closingV = (string) ($this->fmt['closingStatement']['template']['voice'] ?? '');
        $closingV = str_replace(['{letter|word}', '{letter}'], [self::phonetic($letter), $letter], $closingV);
        $autoV = ($m['auto'] && ! empty($this->fmt['autoObservation']['voiceTemplate'])) ? $this->fmt['autoObservation']['voiceTemplate'] . '.' : '';

        return [
            ['FACILITY', (string) $this->st['identifier'], [], (string) $this->st['identifier']],
            ['ATIS_LETTER', $letter, ['LETTER', 'ATIS_CODE', 'ID'], self::phonetic($letter)],
            ['TIME', $time, ['OBS_TIME', 'OBSTIME'], $v['time']],
            ['WIND', $wind, ['SURFACE_WIND'], $v['wind']],
            ['RVR', $rvr, [], $v['rvr']],
            ['VIS', $vis, ['PREVAILING_VISIBILITY'], $v['vis']],
            ['PRESENT_WX', $wx, ['PRESENT_WEATHER'], $v['wx']],
            ['CLOUDS', $cl, [], $v['clouds']],
            ['TEMP', $temp, [], $v['temp']],
            ['DEW', $dew, [], $v['dew']],
            ['PRESSURE', $alt, ['QNH'], $v['pressure']],
            ['WX', $full, ['FULL_WX_STRING'], $v['full']],
            ['ARPT_COND', $acText, ['ARRDEP'], $acVoice],
            ['NOTAMS', $notamsText, [], $notamsVoice],
            ['TREND', '', [], '.'],
            ['RECENT_WX', $rec, [], $v['recent']],
            ['WS', '', [], '.'],
            ['RWY_COND', '', ['RUNWAY_CONDITION'], '.'],
            ['RMK_WIND', '', [], '.'],
            ['DENSITY_ALT', '', [], '.'],
            ['AUTO', $auto, [], $autoV],
            ['METAR', trim($m['raw']), [], trim($m['raw'])],
            ['TL', '', [], ''],
            ['CLOSING', $closingT, [], $closingV],
        ];
    }

    private function hasClosingVariable(array $preset): bool
    {
        $t = (string) ($preset['template'] ?? '');
        return str_contains($t, '[CLOSING]') || str_contains($t, '$CLOSING');
    }

    private function isSpecial(array $m): bool
    {
        $std = $this->fmt['observationTime']['standardUpdateTime'] ?? null;
        return $m['speci'] || ($std !== null && ! in_array($m['minute'], $std, true));
    }

    // ----------------------------------------------------------------- decode

    /**
     * Decode with the PHP decoder and shape it like vATIS's DecodedMetar:
     * cloud base in hundreds of feet, altimeter x100, CLR/SKC kept as a layer,
     * at most 4 cloud layers. Raw groups are taken from the METAR text.
     *
     * @return array<string,mixed>
     */
    public function decode(string $raw): array
    {
        $raw = trim(preg_replace('/^(METAR|SPECI)\s+/', '', trim($raw), 1, $isSpeci));
        $d = new MetarDecoder();
        $d->setStrictParsing(false);
        $x = $d->parse($raw);
        $body = preg_split('/\s+RMK\s+/', ' ' . $raw . ' ')[0];

        $time = (string) $x->getTime();
        $w = $x->getSurfaceWind();
        $wind = null;
        if ($w !== null) {
            $dv = $w->getDirectionVariations();
            preg_match('/\s((?:\d{3}|VRB)\d{2,3}(?:G\d{2,3})?(?:KT|MPS|KMH))\s/', $body . ' ', $wm);
            $wind = [
                'dir'   => $w->getMeanDirection()?->getValue(),
                'vrb'   => (bool) $w->withVariableDirection(),
                'spd'   => $w->getMeanSpeed()?->getValue(),
                'gust'  => $w->getSpeedVariations()?->getValue(),
                'vmin'  => $dv ? (int) $dv[0]->getValue() : null,
                'vmax'  => $dv ? (int) $dv[1]->getValue() : null,
                'unit'  => $w->getMeanSpeed()?->getUnit(),
                'raw'   => $wm[1] ?? '',
            ];
        }
        preg_match('/\s(M?\d+ \d\/\d{1,2}SM|M?\d\/\d{1,2}SM|M?\d+SM|P\d+SM)\s/', $body . ' ', $vm);
        preg_match_all('/\s(R\d{2}[LCR]?\/[MP]?\d{4}(?:VP?\d{4})?(?:FT)?(?:\/?[UDN])?)(?=\s)/', $body . ' ', $rm);

        $clouds = [];
        foreach ($x->getClouds() ?: [] as $c) {
            $base = $c->getBaseHeight();
            $clouds[] = [
                'amount' => (string) $c->getAmount(),
                'base'   => $base !== null ? (int) round($base->getValue() / 100) : null,
                'type'   => (string) ($c->getType() ?? ''),
            ];
        }
        if (! $clouds && preg_match('/\s(CLR|SKC|NSC|NCD)\s/', $body . ' ', $cm)) {
            $clouds[] = ['amount' => $cm[1], 'base' => null, 'type' => ''];
        }
        $clouds = array_slice($clouds, 0, 4);

        $wx = [];
        foreach ($x->getPresentWeather() ?: [] as $p) {
            $wx[] = $p->getIntensityProximity() . $p->getCharacteristics() . implode('', $p->getTypes());
        }
        $recent = [];
        foreach (is_array($x->getRecentWeather()) ? $x->getRecentWeather() : ($x->getRecentWeather() ? [$x->getRecentWeather()] : []) as $p) {
            $recent[] = $p->getIntensityProximity() . $p->getCharacteristics() . implode('', $p->getTypes());
        }
        $p = $x->getPressure();
        $alt = null;
        if ($p !== null) {
            $alt = $p->getUnit() === 'inHg' ? (int) round($p->getValue() * 100) : (int) $p->getValue();
        }

        return [
            'raw'      => $raw,
            'speci'    => (bool) $isSpeci,
            'day'      => (int) $x->getDay(),
            'hour'     => (int) substr($time, 0, 2),
            'minute'   => (int) substr($time, 3, 2),
            'auto'     => $x->getStatus() === 'AUTO',
            'wind'     => $wind,
            'visRaw'   => $vm[1] ?? null,
            'visM'     => $x->getVisibility()?->getVisibility()?->getConvertedValue('m'),
            'cavok'    => (bool) $x->getCavok(),
            'rvr'      => $rm[1] ?? [],
            'wx'       => $wx,
            'recent'   => $recent,
            'clouds'   => $clouds,
            'temp'     => $x->getAirTemperature()?->getValue(),
            'dew'      => $x->getDewPointTemperature()?->getValue(),
            'altimeter'=> $alt,
            'pressureUnit' => $p?->getUnit(),
        ];
    }

    // ------------------------------------------------------------- text nodes

    private function windText(array $m): string
    {
        $w = $m['wind'];
        if ($w === null) return '';
        $sw = $this->fmt['surfaceWind'] ?? [];
        $parts = [];
        if ($w['gust'] !== null) {
            $parts[] = $this->windFill($w, $sw[$w['vrb'] ? 'variableGust' : 'standardGust']['template']['text'] ?? '');
        } elseif ($w['dir'] !== null) {
            $calm = (($w['dir'] == 0 && $w['spd'] == 0) || ($w['spd'] !== null && $w['spd'] <= ($sw['calm']['calmWindSpeed'] ?? 0)));
            $parts[] = $this->windFill($w, $sw[$calm ? 'calm' : 'standard']['template']['text'] ?? '');
        }
        if ($w['gust'] === null && $w['spd'] !== null && $w['vrb']) {
            $parts[] = $this->windFill($w, $sw['variable']['template']['text'] ?? '');
        }
        if ($w['vmin'] !== null) {
            $parts[] = $this->windFill($w, $sw['variableDirection']['template']['text'] ?? '');
        }
        return rtrim(implode(' ', $parts), ' ');
    }

    private function windFill(array $w, ?string $f): string
    {
        if ($f === null) return '';
        $mv = $this->fmt['surfaceWind']['magneticVariation'] ?? [];
        $on = (bool) ($mv['enabled'] ?? false);
        $deg = $mv['magneticDegrees'] ?? null;
        $dir = sprintf('%03d', self::applyMagVar((int) ($w['dir'] ?? 0), $on, $deg));
        $vd = fn (?int $v) => $v === null ? '' : sprintf('%03d', self::applyMagVar($v, $on, $deg));
        $f = preg_replace_callback('/\{wind_dir\}/i', fn () => $this->windRender('wind_dir', $dir), $f);
        foreach (['wind_spd' => $w['spd'], 'wind_gust' => $w['gust']] as $k => $val) {
            $f = preg_replace_callback('/\{' . $k . '(?:\|kt)?(?::(#+))?\}/i', function ($mm) use ($val, $k) {
                if ($val === null) return '';
                $digits = isset($mm[1]) && $mm[1] !== '' ? strlen($mm[1]) : 2;
                return $this->windRender($k, sprintf('%0' . $digits . 'd', (int) $val));
            }, $f);
        }
        $f = preg_replace_callback('/\{wind_vmin\}/i', fn () => $this->windRender('wind_vmin', $vd($w['vmin'])), $f);
        $f = preg_replace_callback('/\{wind_vmax\}/i', fn () => $this->windRender('wind_vmax', $vd($w['vmax'])), $f);
        $f = str_ireplace('{wind_unit}', (string) $w['unit'], $f);
        return str_ireplace('{wind}', (string) $w['raw'], $f);
    }

    private function windRender(string $key, string $digits): string
    {
        if ($digits === '') return '';
        $fm = $this->fmt['surfaceWind']['variableFormats'][$key]['text'] ?? null;
        return self::applyFormat($digits, $digits, $fm, true);
    }

    private function visText(array $m): string
    {
        $f = $this->fmt['visibility']['template']['text'] ?? null;
        if ($f === null) return '';
        if ($m['cavok']) return (string) ($this->fmt['visibility']['cavokText'] ?? 'CAVOK');
        if ($m['visRaw'] === null) return '';
        return str_ireplace('{visibility}', $m['visRaw'], $f);
    }

    private function rvrText(string $raw): string
    {
        if (! preg_match('/^R([0-3]\d)(L|C|R)?\/(M|P)?(\d{4})(V|VP)?(\d{4})?(FT)?(?:\/?(U|D|N))?$/', $raw, $g, PREG_OFFSET_CAPTURE)) {
            return '';
        }
        if (isset($g[8]) && $g[8][1] >= 0) {
            $tt = $this->fmt['runwayVisualRange']['tendencyText'] ?? [];
            return substr($raw, 0, $g[8][1]) . ($tt[$g[8][0]] ?? $g[8][0]);
        }
        return $raw;
    }

    /** @param string[] $list */
    private function wxText(array $list, string $template): string
    {
        $types = $this->fmt['presentWeather']['presentWeatherTypes'] ?? [];
        $out = [];
        foreach ($list as $raw) {
            $out[] = isset($types[trim($raw)]) ? trim((string) $types[trim($raw)]['text']) : '';
        }
        return $out ? str_ireplace('{weather}', implode(' ', $out), $template) : '';
    }

    private function cloudsText(array $clouds): string
    {
        $cf = $this->fmt['clouds'] ?? [];
        $tpl = $cf['template']['text'] ?? null;
        if ($tpl === null || ! $clouds) return '';
        $ceiling = $this->ceilingLayer($clouds);
        $out = [];
        foreach ($clouds as $i => $c) {
            $out[] = $this->cloudText($c, $i === $ceiling);
        }
        return str_ireplace('{clouds}', trim(implode(' ', $out)), $tpl);
    }

    private function ceilingLayer(array $clouds): ?int
    {
        $types = $this->fmt['clouds']['cloudCeilingLayerTypes'] ?? [];
        if (! $types) $types = ['BKN', 'OVC'];
        $best = null;
        foreach ($clouds as $i => $c) {
            if (in_array($c['amount'], $types, true) && ($c['base'] ?? 0) > 0) {
                if ($best === null || $c['base'] < $clouds[$best]['base']) $best = $i;
            }
        }
        return $best;
    }

    private function cloudText(array $c, bool $isCeiling): string
    {
        $cf = $this->fmt['clouds'];
        if ($c['amount'] === '' && $c['base'] === null && $c['type'] === 'CB') {
            return (string) ($cf['automaticCbDetection']['text'] ?? '//////CB');
        }
        if (! isset($cf['types'][$c['amount']])) return '';
        $t = (string) $cf['types'][$c['amount']]['text'];
        $und = $c['base'] === null && in_array($c['amount'], ['FEW', 'SCT', 'BKN', 'OVC'], true);
        if ($und && isset($cf['types']['UND'])) {
            $t = str_ireplace('{amount}', $c['amount'], (string) $cf['types']['UND']['text']);
        }
        if ($c['base'] === null) {
            $u = $c['amount'] === 'VV' ? ($cf['undeterminedVerticalVisibility'] ?? []) : ($cf['undeterminedLayerAltitude'] ?? []);
            $t = str_ireplace('{altitude}', (string) ($u['text'] ?? ''), $t);
        } else {
            $h = (int) $c['base'];
            if (! empty($cf['convertToMetric'])) $h *= 30;
            elseif (! empty($cf['isAltitudeInHundreds'])) $h *= 100;
            $t = preg_replace_callback('/\{altitude(?::(\d+))?\}/i', function ($mm) use ($h, $cf) {
                $digits = isset($mm[1]) && $mm[1] !== '' ? (int) $mm[1] : 3;
                $p = sprintf('%0' . $digits . 'd', $h);
                return self::applyFormat($p, $p, $cf['altitudeFormat']['text'] ?? null, true);
            }, $t);
        }
        $t = str_ireplace('{feet}', ($c['base'] !== null && empty($cf['convertToMetric'])) ? 'feet' : '', $t);
        $conv = $c['type'] !== '' ? (string) (($cf['convectiveTypesText'] ?? [])[$c['type']] ?? $c['type']) : '';
        $t = str_ireplace('{convective}', $conv, $t);
        $t = strtoupper(trim($t));
        return (! empty($cf['identifyCeilingLayerTextAtis']) && $isCeiling)
            ? trim((string) ($cf['textAtisCeilingPrefix'] ?? 'CIG')) . ' ' . $t
            : $t;
    }

    /** SignedValueFormatter.Format */
    private function signed(string $format, string $var, float|int $value): string
    {
        $section = $var === 'temp' ? 'temperature' : 'dewpoint';
        $suffix = (string) ($this->fmt[$section]['format']['text']['suffix'] ?? '');
        $format = preg_replace('/\{prefix_symbol\}/i', $value < 0 ? '-' : '+', $format);
        if (! preg_match('/\{' . $var . "(?::(?<digits>#*)(?<neg>M|-|'[^']*')?)?\}/", $format, $mm)) {
            return $format;
        }
        $n = strlen($mm['digits'] ?? '') ?: 2;
        $neg = $mm['neg'] ?? '';
        $prefix = match ($neg) { 'M' => '', '' => 'M', '-' => '-', default => trim($neg, "'") };
        $num = sprintf('%0' . $n . 'd', (int) round(abs($value)));
        return str_replace($mm[0], ($value < 0 ? $prefix : '') . $num . $suffix, $format);
    }

    private function altimeterText(int $alt): string
    {
        $f = (string) ($this->fmt['altimeter']['template']['text'] ?? '');
        $vf = $this->fmt['altimeter']['variableFormats'] ?? [];
        $inHg = sprintf('%05.2f', $alt / 100);
        $digits = sprintf('%04d', $alt);
        $f = preg_replace_callback('/\{altimeter\}/i', fn () => self::applyFormat((string) $alt, $digits, $vf['altimeter']['text'] ?? null, true), $f);
        $f = preg_replace_callback('/\{altimeter\|inhg\}/i', fn () => self::applyFormat($inHg, $inHg, $vf['inhg']['text'] ?? null, true), $f);
        $hpa = (int) floor(($alt / 100.0) * 33.86);
        return preg_replace_callback('/\{altimeter\|hpa\}/i', fn () => self::applyFormat((string) $hpa, sprintf('%04d', $hpa), $vf['hpa']['text'] ?? null, true), $f);
    }

    // ------------------------------------------------------------ voice nodes

    /** Voice of each weather node, each with NodeParser's trailing "." */
    private function voiceNodes(array $m): array
    {
        $f = $this->fmt;
        $dot = fn (?string $x) => ($x ?? '') . '.';

        // ObservationTime
        $tv = $f['observationTime']['template']['voice'] ?? null;
        $time = null;
        if ($tv !== null) {
            $time = str_ireplace('{day}', Speech::serialString(sprintf('%02d', $m['day'])), $tv);
            $time = str_ireplace('{time}', Speech::serialString(sprintf('%02d', $m['hour'])) . ' ' . Speech::serialString(sprintf('%02d', $m['minute'])), $time);
            $time = str_ireplace('{hour}', Speech::serialString(sprintf('%02d', $m['hour'])), $time);
            $time = str_ireplace('{minute}', Speech::serialString(sprintf('%02d', $m['minute'])), $time);
            $time = str_ireplace('{special}', $this->isSpecial($m) ? 'SPECIAL' : '', $time);
        }

        $wind = $this->windVoice($m);
        $vis = $this->visVoice($m);
        $rvr = $this->rvrVoice($m['rvr']);

        $types = $f['presentWeather']['presentWeatherTypes'] ?? [];
        $wxs = [];
        foreach ($m['wx'] as $raw) {
            $wxs[] = isset($types[trim($raw)]) ? trim((string) $types[trim($raw)]['spoken']) : '';
        }
        $wxT = $f['presentWeather']['template']['voice'] ?? null;
        $wx = $wxT !== null && $wxs ? str_ireplace('{weather}', implode(', ', $wxs), $wxT) : '';

        $rec = '';
        $recT = $f['recentWeather']['template']['voice'] ?? null;
        if ($recT !== null && $m['recent']) {
            $r = (string) ($types[$m['recent'][0]]['spoken'] ?? '');
            $rec = $r !== '' ? str_ireplace('{weather}', trim(trim($r, ','), ' '), $recT) : '';
        }

        $clouds = $this->cloudsVoice($m['clouds']);
        $temp = $m['temp'] === null ? 'Temperature missing' : $this->tempVoice('temperature', 'temp', $m['temp']);
        $dew  = $m['dew'] === null ? 'Dewpoint missing' : $this->tempVoice('dewpoint', 'dewpoint', $m['dew']);
        $press = null;
        if ($m['altimeter'] !== null && isset($f['altimeter']['template']['voice'])) {
            $press = preg_replace('/\{altimeter\}/i', Speech::serial($m['altimeter']), (string) $f['altimeter']['template']['voice']);
            $press = preg_replace_callback('/\{altimeter\|inhg\}/i', fn () => Speech::serialString(sprintf('%05.2f', $m['altimeter'] / 100), (bool) ($f['altimeter']['pronounceDecimal'] ?? false)), $press);
        }

        $out = [
            'time' => $dot($time), 'wind' => $dot($wind), 'vis' => $dot($vis), 'rvr' => $dot($rvr),
            'wx' => $dot($wx), 'clouds' => $dot($clouds), 'temp' => $dot($temp), 'dew' => $dot($dew),
            'pressure' => $dot($press), 'recent' => $dot($rec),
        ];
        $full = "{$out['wind']} {$out['vis']} {$out['rvr']} {$out['wx']} {$out['clouds']} {$out['temp']} {$out['dew']} {$out['pressure']} {$out['recent']} . . .";
        $out['full'] = preg_replace('/\s+/u', ' ', $full);
        return $out;
    }

    private function windVoice(array $m): ?string
    {
        $w = $m['wind'];
        if ($w === null) return null;
        $sw = $this->fmt['surfaceWind'] ?? [];
        $parts = [];
        if ($w['gust'] !== null) {
            $parts[] = $this->windVoiceFill($w, $sw[$w['vrb'] ? 'variableGust' : 'standardGust']['template']['voice'] ?? null);
        } elseif ($w['dir'] !== null) {
            $calm = (($w['dir'] == 0 && $w['spd'] == 0) || ($w['spd'] !== null && $w['spd'] <= ($sw['calm']['calmWindSpeed'] ?? 0)));
            $parts[] = $this->windVoiceFill($w, $sw[$calm ? 'calm' : 'standard']['template']['voice'] ?? null);
        }
        if ($w['gust'] === null && $w['spd'] !== null && $w['vrb']) {
            $parts[] = $this->windVoiceFill($w, $sw['variable']['template']['voice'] ?? null);
        }
        if ($w['vmin'] !== null) {
            $parts[] = $this->windVoiceFill($w, $sw['variableDirection']['template']['voice'] ?? null);
        }
        return rtrim(rtrim(implode(', ', $parts), ','), ' ');
    }

    private function windVoiceFill(array $w, ?string $f): string
    {
        if ($f === null) return '';
        $sw = $this->fmt['surfaceWind'];
        $mv = $sw['magneticVariation'] ?? [];
        $on = (bool) ($mv['enabled'] ?? false);
        $deg = $mv['magneticDegrees'] ?? null;
        $lz = (bool) ($sw['speakLeadingZero'] ?? false);
        $group = (bool) ($sw['speakWindSpeedGroupFormat'] ?? false);
        $spd = fn ($v) => $v === null ? '' : ($group ? Speech::group((int) $v) : Speech::serial((int) $v, $lz));
        $dirDigits = sprintf('%03d', self::applyMagVar((int) ($w['dir'] ?? 0), $on, $deg));
        $vd = fn ($v) => $v === null ? '' : Speech::serialString(sprintf('%03d', self::applyMagVar((int) $v, $on, $deg)));
        $f = preg_replace_callback('/\{wind_dir\}/i', fn () => Speech::serialString($dirDigits), $f);
        $f = preg_replace_callback('/\{wind_spd(?:\|kt)?(?::#+)?\}/i', fn () => $spd($w['spd']), $f);
        $f = preg_replace_callback('/\{wind_gust(?:\|kt)?(?::#+)?\}/i', fn () => $spd($w['gust']), $f);
        $f = preg_replace_callback('/\{wind_vmin\}/i', fn () => $vd($w['vmin']), $f);
        $f = preg_replace_callback('/\{wind_vmax\}/i', fn () => $vd($w['vmax']), $f);
        $unit = $w['spd'] === null ? '' : ($w['spd'] > 1 ? 'knots' : 'knot');
        return str_ireplace('{wind_unit}', $unit, $f);
    }

    private function visVoice(array $m): ?string
    {
        $vf = $this->fmt['visibility'] ?? [];
        $f = $vf['template']['voice'] ?? null;
        if ($f === null) return '';
        if ($m['cavok']) return (string) ($vf['cavokVoice'] ?? 'CAVOK');
        $raw = $m['visRaw'];
        if ($raw === null) return null;
        if (str_contains($raw, '/')) {
            $val = (string) ($vf['fractionVoice'][$raw] ?? '');
        } else {
            $val = preg_match('/(\d+)SM/', $raw, $mm) ? (string) (int) $mm[1] : '';
        }
        return str_ireplace('{visibility}', $val, $f);
    }

    /** @param string[] $list */
    private function rvrVoice(array $list): string
    {
        $fmt = $this->fmt['runwayVisualRange'] ?? [];
        $phr = fn (string $k) => (string) ($fmt['voicePhrases'][$k] ?? $k);
        $fill = fn (string $p, ?string $v = null, ?string $mn = null, ?string $mx = null) => str_ireplace(['{value}', '{min}', '{max}'], [$v ?? '', $mn ?? '', $mx ?? ''], $p);
        $tts = [];
        foreach ($list as $raw) {
            if (! preg_match('/^R([0-3]\d)(L|C|R)?\/(M|P)?(\d{4})(V|VP)?(\d{4})?(FT)?(?:\/?(U|D|N))?$/', $raw, $g)) continue;
            $g = array_pad($g, 9, '');
            $res = [];
            if ($g[5] === 'V') {
                $res[] = $fill($phr($g[3] === 'M' ? 'Variable, less than' : 'Variable'), null, Speech::group((int) $g[4]), Speech::group((int) $g[6]));
            } elseif ($g[5] === 'VP') {
                $res[] = $fill($phr($g[3] === 'M' ? 'Variable, less than to greater than' : 'Variable to greater than'), null, Speech::group((int) $g[4]), Speech::group((int) $g[6]));
            } else {
                $v = Speech::group((int) $g[4]);
                $res[] = match ($g[3]) { 'M' => $fill($phr('Less than'), $v), 'P' => $fill($phr('More than'), $v), default => $v };
            }
            $tend = match ($g[8]) { 'N' => $fmt['neutralTendency'] ?? '', 'U' => $fmt['goingUpTendency'] ?? '', 'D' => $fmt['goingDownTendency'] ?? '', default => '' };
            if ($tend !== '') $res[] = $tend;
            $des = match ($g[2]) { 'L' => 'left', 'R' => 'right', 'C' => 'center', default => '' };
            $runway = 'Runway ' . Speech::serialString($g[1]) . ' ' . $des;
            $sentence = implode(' ', array_filter([$runway, $fmt['spokenText'] ?? null, implode(' ', $res)], fn ($x) => trim((string) $x) !== ''));
            $tts[] = $sentence . '.';
        }
        return rtrim(implode(' ', $tts), '.');
    }

    private function cloudsVoice(array $clouds): ?string
    {
        $cf = $this->fmt['clouds'] ?? [];
        $tpl = $cf['template']['voice'] ?? null;
        if ($tpl === null) return null;
        if (! $clouds) return '';
        $ceiling = $this->ceilingLayer($clouds);
        $out = [];
        foreach ($clouds as $i => $c) {
            $out[] = $this->cloudVoice($c, $i === $ceiling);
        }
        return str_ireplace('{clouds}', trim(trim(implode(', ', $out), ','), ' '), $tpl);
    }

    private function cloudVoice(array $c, bool $isCeiling): string
    {
        $cf = $this->fmt['clouds'];
        if ($c['amount'] === '' && $c['base'] === null && $c['type'] === 'CB') {
            return (string) ($cf['automaticCbDetection']['voice'] ?? 'RADAR DETECTED C-B CLOUDS.');
        }
        if (! isset($cf['types'][$c['amount']])) return '';
        $t = (string) $cf['types'][$c['amount']]['voice'];
        if ($c['base'] === null && in_array($c['amount'], ['FEW', 'SCT', 'BKN', 'OVC'], true) && isset($cf['types']['UND'])) {
            $spoken = ['FEW' => 'few', 'SCT' => 'scattered', 'BKN' => 'broken', 'OVC' => 'overcast'][$c['amount']];
            $t = str_ireplace('{amount}', $spoken, (string) $cf['types']['UND']['voice']);
        }
        if ($c['base'] === null) {
            $u = $c['amount'] === 'VV' ? ($cf['undeterminedVerticalVisibility'] ?? []) : ($cf['undeterminedLayerAltitude'] ?? []);
            $t = str_ireplace('{altitude}', ' ' . ($u['voice'] ?? '') . ' ', $t);
        } else {
            $metric = ! empty($cf['convertToMetric']);
            $h = (int) $c['base'] * ($metric ? 30 : 100);
            $words = ($metric && $h < 1000) ? Speech::group($h) : Speech::word($h);
            $t = str_ireplace('{altitude}', ' ' . $words . ' ' . ($metric ? ' meters ' : ''), $t);
        }
        $t = str_ireplace('{feet}', ($c['base'] !== null && empty($cf['convertToMetric'])) ? 'feet' : '', $t);
        $t = str_ireplace('{convective}', $c['type'] !== '' ? (string) (($cf['convectiveTypes'] ?? [])[$c['type']] ?? '') : '', $t);
        $t = mb_strtoupper(trim($t), 'UTF-8');
        return (! empty($cf['identifyCeilingLayer']) && $isCeiling) ? 'ceiling ' . $t : $t;
    }

    private function tempVoice(string $section, string $var, float|int $value): string
    {
        $s = $this->fmt[$section] ?? [];
        $f = $s['template']['voice'] ?? null;
        if ($f === null) return '';
        $abs = (int) round(abs($value));
        $digits = ! empty($s['speakLeadingZero']) ? sprintf('%02d', $abs) : (string) $abs;
        $style = $s['format']['voice']['style'] ?? 'Default';
        $num = match ($style) { 'Digits' => $digits, 'Group' => Speech::group($abs), default => Speech::serialString($digits) };
        $prefix = $value < 0 ? 'minus ' : (! empty($s['usePlusPrefix']) ? 'plus ' : '');
        return preg_replace('/\{' . $var . '\}/i', $prefix . $num . ($s['format']['voice']['suffix'] ?? ''), $f);
    }

    // ------------------------------------------------------------- conditions

    private function anyEnabled(array $defs): bool
    {
        foreach ($defs as $d) if (! empty($d['enabled'])) return true;
        return false;
    }

    /** StaticDefinitionFilter.GetActive (no forced/hidden/ordinal overrides). */
    private function activeDefinitions(array $defs, array $m, ?array $online): array
    {
        $out = [];
        foreach ($defs as $d) {
            if (empty($d['enabled'])) continue;
            $wc = trim((string) ($d['weatherCondition'] ?? ''));
            if ($wc !== '' && ! WeatherCondition::evaluate($wc, $m)) continue;
            $oc = trim((string) ($d['onlineCondition'] ?? ''));
            if ($oc !== '' && ! OnlineCondition::evaluate($oc, $online ?? [])) continue;
            $out[] = $d;
        }
        usort($out, fn ($a, $b) => ($a['ordinal'] ?? 0) <=> ($b['ordinal'] ?? 0));
        return $out;
    }

    // --------------------------------------------------- StaticDefinitionJoiner

    private static function normalizeSep(?string $s): string
    {
        return ($s === null || $s === '') ? '. ' : str_replace('\\n', "\n", $s);
    }

    private static function isDefaultSep(?string $s): bool
    {
        return self::normalizeSep($s) === '. ';
    }

    private static function sepFor(array $d, ?string $station): ?string
    {
        return (isset($d['separatorAfter']) && $d['separatorAfter'] !== '') ? $d['separatorAfter'] : $station;
    }

    private static function isSpacer(array $d): bool
    {
        return ! empty($d['isSpacer']);
    }

    private static function hasCustomSeparators(array $defs, ?string $station): bool
    {
        if (! self::isDefaultSep($station)) return true;
        for ($i = 0; $i < count($defs) - 1; $i++) {
            if (! self::isSpacer($defs[$i]) && ! self::isDefaultSep(self::sepFor($defs[$i], $station))) return true;
        }
        return false;
    }

    private static function join(array $defs, ?string $station, bool $trimTrailingPeriod, bool $terminate): string
    {
        $custom = self::hasCustomSeparators($defs, $station);
        $items = [];
        $blank = 0; $nl = 0;
        foreach ($defs as $d) {
            if (self::isSpacer($d)) {
                if ($items) { if (! empty($d['isNewLine'])) $nl++; else $blank++; }
                continue;
            }
            $text = (string) $d['text'];
            if ($trimTrailingPeriod) $text = rtrim($text, '.');
            $breaks = ($blank + $nl > 0) ? $nl + $blank + ($blank > 0 ? 1 : 0) : 0;
            $items[] = [$d, $custom ? trim(self::cleanUp($text)) : $text, $breaks];
            $blank = 0; $nl = 0;
        }
        $sb = '';
        $n = count($items);
        foreach ($items as $i => [$d, $text]) {
            $sep = self::normalizeSep(self::sepFor($d, $station));
            $last = $i === $n - 1;
            if ($custom && ! $last && str_starts_with(ltrim($sep), '.')) $text = rtrim($text, '.');
            $sb .= $text;
            if (! $last) {
                if ($items[$i + 1][2] > 0) { $sb .= rtrim($sep) . str_repeat("\n", $items[$i + 1][2]); }
                else { $sb .= $sep; }
            } elseif ($terminate && (str_ends_with($sep, "\n") || str_ends_with($sep, "\r"))) {
                $end = rtrim($sep);
                if ($end !== '' && ! str_ends_with($text, $end)) $sb .= $end;
            }
        }
        return $sb;
    }

    private static function combine(string $free, string $statics, bool $staticFirst, ?string $station): string
    {
        if (trim($free) === '') return $statics;
        if (trim($statics) === '') return $free;
        [$first, $second] = $staticFirst ? [$statics, $free] : [$free, $statics];
        if (str_ends_with($first, "\n") || str_ends_with($first, "\r")) return $first . ' ' . $second;
        $sep = self::normalizeSep($station);
        if (str_starts_with(ltrim($sep), '.')) $first = rtrim(rtrim($first), '.,;:');
        return $first . $sep . $second;
    }

    private static function finish(string $combined, bool $custom): string
    {
        return rtrim($custom ? $combined : self::cleanUp($combined), "\r\n");
    }

    private static function cleanUp(string $t): string
    {
        $t = preg_replace('/[!?.]*([!?.])/', '$1', $t);
        return preg_replace('/\s+([.,!":])/', '$1', $t);
    }

    // ------------------------------------------------- contractions, patterns

    /** AtisBuilder.ReplaceContractionVariable */
    private function contractions(string $text, bool $voice): string
    {
        $text = PatternMatcher::apply($text, $this->st['patterns'] ?? [], $voice);
        $map = [];
        foreach ($this->st['contractions'] ?? [] as $c) {
            if (($c['variableName'] ?? '') !== '') $map[$c['variableName']] ??= $c;
        }
        return preg_replace_callback('/@?(\+?[\w]+(?:_[\w]+)*)/u', function ($mm) use ($map, $voice) {
            $c = $map[$mm[1]] ?? null;
            if ($c === null) return $mm[0];
            return (string) (($voice ? ($c['voice'] ?? null) : ($c['text'] ?? null)) ?? $mm[0]);
        }, $text);
    }

    private static function removeTextParsingCharacters(string $t): string
    {
        $t = preg_replace('/\+([A-Z0-9]{3,4})/', '$1', $t);
        $t = preg_replace('/[^\S\r\n]+/u', ' ', $t);
        $t = preg_replace('/\{(-?[\,0-9]+)\}/', '$1', $t);
        $t = str_replace('*', '', $t);
        return preg_replace('/(?<![\w\d])\^((?:0?[1-9]|[1-2][0-9]|3[0-6])(?:[LRC]?))(?![\w\d])/', '$1', $t);
    }

    // ---------------------------------------------------------------- helpers

    public static function applyMagVar(int $deg, bool $enabled, ?int $mv): int
    {
        if (! $enabled || $mv === null || $deg === 0) return $deg;
        $deg += $mv;
        if ($deg <= 0) $deg += 360; elseif ($deg > 360) $deg -= 360;
        return $deg;
    }

    /** VariableFormatter.Apply for the text side (style Default/Digits/NoDecimal). */
    private static function applyFormat(string $rendered, string $digits, ?array $format, bool $upper): string
    {
        if ($format === null) return $rendered;
        $body = match ($format['style'] ?? 'Default') {
            'Digits' => $digits,
            'NoDecimal' => str_replace('.', '', $digits),
            default => $rendered,
        };
        return $body . ($format['suffix'] ?? '');
    }

    public static function phonetic(string $c): string
    {
        static $a = ['A'=>'Alpha','B'=>'Bravo','C'=>'Charlie','D'=>'Delta','E'=>'Echo','F'=>'Foxtrot','G'=>'Golf','H'=>'Hotel',
            'I'=>'India','J'=>'Juliett','K'=>'Kilo','L'=>'Lima','M'=>'Mike','N'=>'November','O'=>'Oscar','P'=>'Papa','Q'=>'Quebec',
            'R'=>'Romeo','S'=>'Sierra','T'=>'Tango','U'=>'Uniform','V'=>'Victor','W'=>'Whiskey','X'=>'X-ray','Y'=>'Yankee','Z'=>'Zulu'];
        return $a[strtoupper($c)] ?? '';
    }
}
