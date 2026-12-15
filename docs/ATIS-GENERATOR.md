# ATIS generator for vATIS (external generator)

`src/Atis/` builds the ATIS exactly as vATIS would from a vATIS profile, then
adds what vATIS cannot do on its own. vATIS calls it through a preset's
**External generator** URLs; vATIS still does the METAR fetch, the voice
formatting and the TTS.

## What it adds over vATIS

- **RSC** for the runways in use, from `public/rsc/<ICAO>.json` (the NAV CANADA
  NOTAM ingest, ARCHITECTURE §6.8). Runway lines only, put in the NOTAMs
  section, voiced through the profile's `RSC` pattern. Expired RSC is dropped.
  Runways come from the vATIS preset's Arrival/Departure fields if filled,
  else from the numbers in the preset name (`RWY 05 / 32` → 05, 32).
- **Online conditions** (`DATALINK PDC/DCL AVAIL FRM CZQM`) against the live
  VATSIM feed (shared 60 s cache).
- **Weather conditions** (LVP, no ops due RVR) exactly as written in the
  profile. Units matter: a bare number in `rvr <= 1200` is metres.

## Endpoints

```
GET /api/v1/atis/{ICAO}/text?preset=<name>&metar=$metar&letter=$atiscode[&arr=$arrrwy&dep=$deprwy]
GET /api/v1/atis/{ICAO}/voice?<same>
GET /api/v1/atis/{ICAO}?<same>            JSON: text, voice, rsc, runways, online, profile
```

Optional: `rsc=0` (no RSC), `online=CZQM_CTR,CYHZ_TWR` (override the feed,
for previews and tests), `plain=1` (no airport condition or NOTAM definitions:
the preset's own text, the weather and the RSC only - nothing the controller
did not see in the vATIS window; used by the "auto" vATIS profile). The profile is read from `data/vatis/*.json`
(first station match). Update that file when the profile changes.

The server copy differs from the distributed profile on purpose: the
XPGUARD lines (CYHZ, CYYT) and the ATFM test line (CYHZ) are disabled,
since most controllers don't run those tools.

## vATIS setup

In a preset (e.g. "RWY 23 AUTO"), enable External generator:

- Text URL: `https://atfm.momentaryshutter.com/api/v1/atis/CYHZ/text?preset=RWY%2023&metar=$metar&letter=$atiscode&arr=$arrrwy&dep=$deprwy`
- Voice URL: same with `/voice`

`preset=` names the profile preset whose template and free text are used.

## Limits (vATIS behaviour)

- In external mode vATIS does not send the controller's live free text
  (airport conditions / NOTAMs typed in the client). Only the profile preset's
  free text and the definitions apply.
- vATIS turns `[x]` into ` x ` in a reply, so the text endpoint sends brackets
  as parentheses.
- No polling: the server works only when vATIS builds an ATIS (connect, new
  METAR, letter or preset change), two requests per build.

## Verification

Ported from vATIS 85bd461 (GPLv3): AtisBuilder, nodes (text and voice),
StaticDefinitionJoiner/Filter, PatternMatcher, weather/online conditions.
METAR decoding: php-metar-decoder (GPL-3.0+) in `src/Atis/Metar/`.

Checked with vATIS's own AtisBuilder run headless (`tests/atis/Harness.Program.cs.txt`,
references vATIS.Desktop): every preset of the Moncton FIR 2027 profile
(40 presets, 7 stations) on 403 real METARs, vATIS internal output against
vATIS consuming our endpoints. Text identical; voice identical apart from
duplicate full stops, which we collapse. Patterns (RSC, CYR areas)
checked the same way. `php tests/atis/compare.php` compares text against a saved
reference without .NET.
