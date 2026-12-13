<?php
// Compare VatisAtis text output with vATIS reference output (JSON from the C# harness).
// php tests/atis/compare.php <profile.json> <ICAO> <preset> <letter> <ref.json>
spl_autoload_register(function ($c) { $p = __DIR__ . '/../../src/' . str_replace(['Atfm\\', '\\'], ['', '/'], $c) . '.php'; if (is_file($p)) require $p; });
[$_, $profile, $icao, $preset, $letter, $ref] = $argv;
$atis = Atfm\Atis\VatisAtis::fromProfile($profile, $icao);
$ok = 0; $bad = [];
foreach (json_decode(file_get_contents($ref), true) as $r) {
    $got = $atis->text($r['metar'], $preset, $letter);
    if ($got === $r['text']) $ok++; else $bad[] = [$r['metar'], $r['text'], $got];
}
printf("text match %d/%d\n", $ok, $ok + count($bad));
foreach (array_slice($bad, 0, 6) as [$m, $want, $got]) { echo "METAR $m\n  vATIS: $want\n  PHP  : $got\n"; }
