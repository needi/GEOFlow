<?php

namespace App\Services\GeoFlow;

use Illuminate\Support\Facades\DB;

final class CrawlLogIngestor
{
    public function __construct(private readonly NginxAccessLogParser $parser) {}

    /** @return array{files:int,lines:int,inserted:int,malformed:int,bytes:int,rotated:int} */
    public function ingest(array $paths, int $limit = 50000, bool $dryRun = false, bool $all = false): array
    {
        $stats = ['files' => 0, 'lines' => 0, 'inserted' => 0, 'malformed' => 0, 'bytes' => 0, 'rotated' => 0];
        $remaining = max(1, $limit);
        foreach ($paths as $path) {
            if (! is_file($path) || ! is_readable($path) || $remaining <= 0) {
                continue;
            }
            $stats['files']++;
            $real = realpath($path) ?: $path;
            $inode = (string) (fileinode($path) ?: 0);
            $size = filesize($path) ?: 0;
            $cursor = DB::table('crawl_ingest_cursors')->where('path', $real)->first();
            $generation = (int) ($cursor->generation ?? 0);
            $offset = $all ? 0 : (int) ($cursor->offset ?? 0);
            $prefixHash = $offset > 0 ? $this->prefixHash($path, $offset) : null;
            if ($cursor && ($cursor->inode !== $inode || $size < $offset || ($cursor->prefix_hash && $prefixHash !== $cursor->prefix_hash))) {
                $offset = 0;
                $generation++;
                $prefixHash = null;
                $stats['rotated']++;
            }
            $handle = fopen($path, 'rb');
            if (! $handle) {
                continue;
            }
            fseek($handle, $offset);
            $rows = [];
            while ($remaining > 0 && ($line = fgets($handle)) !== false) {
                $lineOffset = ftell($handle) - strlen($line);
                if (! str_ends_with($line, "\n") && feof($handle)) {
                    fseek($handle, -strlen($line), SEEK_CUR);
                    break;
                }
                $stats['bytes'] += strlen($line);
                $remaining--;
                $stats['lines']++;
                $data = $this->parser->parse($line);
                if ($data === null) {
                    $stats['malformed']++;
                    continue;
                }
                $data['dedupe_key'] = sha1($real."\0".$inode."\0".$generation."\0".$lineOffset);
                $data['source_file'] = mb_substr(basename($real), 0, 255);
                $data['created_at'] = now();
                $rows[] = $data;
                if (count($rows) >= 500) {
                    $stats['inserted'] += $dryRun ? count($rows) : DB::table('crawl_logs')->insertOrIgnore($rows);
                    $rows = [];
                }
            }
            if ($rows !== []) {
                $stats['inserted'] += $dryRun ? count($rows) : DB::table('crawl_logs')->insertOrIgnore($rows);
            }
            $newOffset = ftell($handle);
            fclose($handle);
            if (! $dryRun) {
                DB::table('crawl_ingest_cursors')->updateOrInsert(
                    ['path' => $real],
                    ['inode' => $inode, 'offset' => $newOffset, 'prefix_hash' => $this->prefixHash($path, $newOffset), 'generation' => $generation, 'last_run_at' => now()],
                );
            }
        }
        return $stats;
    }

    private function prefixHash(string $path, int $offset): ?string
    {
        if ($offset <= 0 || ! is_readable($path)) {
            return null;
        }
        $handle = fopen($path, 'rb');
        if (! $handle) {
            return null;
        }
        $start = max(0, $offset - 256);
        fseek($handle, $start);
        $chunk = fread($handle, $offset - $start);
        fclose($handle);
        return $chunk === false ? null : hash('sha256', $chunk);
    }
}
