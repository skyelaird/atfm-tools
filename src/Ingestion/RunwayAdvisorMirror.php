<?php

declare(strict_types=1);

namespace Atfm\Ingestion;

/**
 * Serves the CZQM Runway Advisor at /runway-advisor/ (v0.7.126).
 *
 * The code stays in the vACC's repository (skyelaird/CZQM-vACC, folder
 * RunwayAdvisor/, branch main) so the vACC owns it and anyone can host it
 * elsewhere. This mirrors those files on demand: fetched from GitHub, kept
 * on disk for CACHE_TTL, served stale if GitHub can't be reached. A change
 * merged in the vACC repo shows here within CACHE_TTL - no deploy needed.
 * The GitHub Pages copy redirects here.
 */
final class RunwayAdvisorMirror
{
    public const SOURCE = 'https://raw.githubusercontent.com/skyelaird/CZQM-vACC/main/RunwayAdvisor/';
    public const CACHE_TTL = 600;

    /** Files the page uses, with their content types. Nothing else is fetched. */
    public const FILES = [
        'index.html'           => 'text/html; charset=utf-8',
        'script.js'            => 'application/javascript; charset=utf-8',
        'styles.css'           => 'text/css; charset=utf-8',
        'README.pdf'           => 'application/pdf',
        'apple-touch-icon.png' => 'image/png',
        'favicon-16x16.png'    => 'image/png',
        'favicon-32x32.png'    => 'image/png',
        'favicon-192x192.png'  => 'image/png',
        'favicon-512x512.png'  => 'image/png',
    ];

    private string $cacheDir;

    public function __construct(?string $cacheDir = null)
    {
        $this->cacheDir = $cacheDir ?? (__DIR__ . '/../../data/cache/runway-advisor');
    }

    /** @return array{body:string,type:string,stale:bool}|null */
    public function get(string $name): ?array
    {
        if (!isset(self::FILES[$name])) {
            return null;
        }
        $file = $this->cacheDir . '/' . $name;
        $have = is_file($file);
        if ($have && time() - (int) filemtime($file) < self::CACHE_TTL) {
            return ['body' => (string) file_get_contents($file), 'type' => self::FILES[$name], 'stale' => false];
        }
        $ctx = stream_context_create(['http' => [
            'timeout'       => 8,
            'ignore_errors' => true,
            'header'        => "User-Agent: atfm-tools (+https://github.com/skyelaird/atfm-tools)\r\n",
        ]]);
        $body = @file_get_contents(self::SOURCE . $name, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($status === 200 && is_string($body) && $body !== '') {
            if (!is_dir($this->cacheDir)) {
                @mkdir($this->cacheDir, 0775, true);
            }
            $tmp = $file . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, $body) !== false) {
                @rename($tmp, $file);
            }
            return ['body' => $body, 'type' => self::FILES[$name], 'stale' => false];
        }
        if ($have) {
            @touch($file, time() - self::CACHE_TTL + 60);   // retry GitHub in a minute, not every request
            return ['body' => (string) file_get_contents($file), 'type' => self::FILES[$name], 'stale' => true];
        }
        return null;
    }
}
