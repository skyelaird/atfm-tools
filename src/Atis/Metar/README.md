METAR decoder from safran-cassiopee/php-metar-decoder v0.8 (GPL-3.0-or-later, see LICENSE),
copied into atfm-tools under the Atfm\Atis\Metar namespace so it autoloads through the existing
PSR-4 map (deploy.sh does not run composer). Only the namespace lines were changed.
vATIS's own MetarDecoder (afonsoft/metar-decoder, C#) decodes identically on 403 Canadian METARs
once its unit scaling (cloud base in hundreds, altimeter x100), CLR-as-a-layer and 4-layer cap
are accounted for; src/Atis/VatisAtis.php applies those.
