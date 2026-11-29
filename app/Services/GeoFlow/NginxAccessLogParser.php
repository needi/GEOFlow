<?php

namespace App\Services\GeoFlow;

use App\Support\Analytics\TrafficClassifier;
use Illuminate\Support\Carbon;

final class NginxAccessLogParser
{
    /** Parse the dedicated nginx crawl format; request URI is already query-free. */
    public function parse(string $line): ?array
    {
        $pattern = '/^(\S+) \S+ \S+ \[([^]]+)\] "(\S+) (\S+) (\S+)" (\d{3}) (\d+|-) "([^"]*)" "([^"]*)" "([^"]*)"(?: "([^"]*)")?\s*$/';
        if (! preg_match($pattern, trim($line), $m)) {
            return null;
        }
        try {
            $at = Carbon::createFromFormat('d/M/Y:H:i:s O', $m[2]);
        } catch (\Throwable) {
            return null;
        }

        $path = parse_url($m[4], PHP_URL_PATH) ?: '/';
        $ua = stripcslashes($m[9]);
        $referer = $m[8] === '-' ? null : stripcslashes($m[8]);
        if ($referer !== null) {
            $referer = preg_replace('/[?#].*$/', '', $referer);
        }
        $bot = null;
        foreach (TrafficClassifier::aiBotPatterns() as $pattern) {
            if (str_contains(mb_strtolower($ua), $pattern)) {
                $bot = $pattern;
                break;
            }
        }
        $kind = match (true) {
            $path === '/robots.txt' => 'robots',
            str_contains(mb_strtolower($path), 'sitemap') => 'sitemap',
            preg_match('/\.(?:css|js|png|jpe?g|gif|svg|webp|woff2?)$/i', $path) === 1 => 'asset',
            str_starts_with($path, '/api/') => 'api',
            default => 'page',
        };

        return [
            'observed_at' => $at,
            'host' => $m[10] !== '-' ? mb_substr($m[10], 0, 255) : null,
            'method' => strtoupper($m[3]),
            'path' => mb_substr($path, 0, 2048),
            'status' => (int) $m[6],
            'bytes' => $m[7] === '-' ? null : (int) $m[7],
            'ip_address' => $m[1],
            'user_agent' => mb_substr($ua, 0, 4000),
            'referer' => $referer !== null ? mb_substr($referer, 0, 4000) : null,
            'traffic_type' => TrafficClassifier::classify($ua),
            'bot_name' => $bot,
            'path_kind' => $kind,
        ];
    }
}
