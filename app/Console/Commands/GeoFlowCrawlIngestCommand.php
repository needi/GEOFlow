<?php

namespace App\Console\Commands;

use App\Services\GeoFlow\CrawlLogIngestor;
use Illuminate\Console\Command;

class GeoFlowCrawlIngestCommand extends Command
{
    protected $signature = 'geoflow:geo:crawl-ingest {--path=* : 日志文件或 glob，可重复} {--limit=50000 : 单次最多读取行数} {--all : 从头重读} {--dry-run : 只解析不写入} {--json : JSON 输出}';
    protected $description = '增量导入 nginx 访问日志并识别 AI 爬虫';

    public function handle(CrawlLogIngestor $ingestor): int
    {
        $allowedDirectory = realpath((string) config('geoflow.crawl_ingest.allowed_log_directory', base_path('docker-data/nginx-logs')));
        if ($allowedDirectory === false) {
            $this->error('Allowed nginx log directory is unavailable.');
            return self::FAILURE;
        }

        $patterns = $this->option('path') ?: [base_path('docker-data/nginx-logs/*.log')];
        $paths = [];
        foreach ($patterns as $pattern) {
            $matches = glob($pattern, GLOB_NOSORT);
            if ($matches === false) {
                $this->error('Unable to resolve log path pattern.');
                return self::FAILURE;
            }
            foreach ($matches as $match) {
                $realPath = realpath($match);
                if ($realPath === false || ! is_file($realPath) || ! str_starts_with($realPath, $allowedDirectory.DIRECTORY_SEPARATOR)) {
                    $this->error('Log path is outside the allowed nginx log directory or is not a file.');
                    return self::FAILURE;
                }
                $paths[] = $realPath;
            }
        }
        $paths = array_values(array_unique($paths));
        $stats = $ingestor->ingest($paths, max(1, (int) $this->option('limit')), (bool) $this->option('dry-run'), (bool) $this->option('all'));
        $result = ['window' => 'new bytes since per-file cursor', 'dry_run' => (bool) $this->option('dry-run'), ...$stats];
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['files', 'lines', 'inserted', 'malformed', 'bytes', 'rotated'], [[$stats['files'], $stats['lines'], $stats['inserted'], $stats['malformed'], $stats['bytes'], $stats['rotated']]]);
            $this->line('口径：按文件游标读取新增行；流量类型复用 TrafficClassifier::classify；路径不含 query string。');
        }
        return self::SUCCESS;
    }
}
