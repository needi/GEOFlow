<?php

namespace Tests\Feature;

use App\Services\GeoFlow\CrawlLogIngestor;
use App\Services\GeoFlow\NginxAccessLogParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GeoFlowCrawlIngestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);
    }

    public function test_command_rejects_paths_outside_nginx_log_directory(): void
    {
        $directory = sys_get_temp_dir().'/geo-crawl-allowed-'.bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        config(['geoflow.crawl_ingest.allowed_log_directory' => $directory]);
        $this->app->instance(CrawlLogIngestor::class, new CrawlLogIngestor(app(NginxAccessLogParser::class)));

        try {
            $this->artisan('geoflow:geo:crawl-ingest', ['--path' => ['/etc/passwd']])
                ->expectsOutputToContain('outside the allowed nginx log directory')
                ->assertExitCode(1);
        } finally {
            rmdir($directory);
        }
    }

    public function test_command_rejects_symlinks_that_escape_nginx_log_directory(): void
    {
        $directory = sys_get_temp_dir().'/geo-crawl-allowed-'.bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        $outside = sys_get_temp_dir().'/geo-crawl-outside-'.bin2hex(random_bytes(6)).'.log';
        file_put_contents($outside, "not an nginx log\n");
        $link = $directory.'/escape.log';
        symlink($outside, $link);

        config(['geoflow.crawl_ingest.allowed_log_directory' => $directory]);
        $this->app->instance(CrawlLogIngestor::class, new CrawlLogIngestor(app(NginxAccessLogParser::class)));

        try {
            $this->artisan('geoflow:geo:crawl-ingest', ['--path' => [$link]])
                ->expectsOutputToContain('outside the allowed nginx log directory')
                ->assertExitCode(1);
        } finally {
            unlink($link);
            unlink($outside);
            rmdir($directory);
        }
    }

    public function test_parser_classifies_ai_bot_and_drops_query_string(): void
    {
        $row = app(NginxAccessLogParser::class)->parse('203.0.113.2 - - [25/Nov/2026:10:20:30 +0000] "GET /articles/example?token=secret HTTP/1.1" 200 123 "https://ref.example/path?session=secret#frag" "GPTBot/1.0" "geo.example"');
        $this->assertNotNull($row);
        $this->assertSame('/articles/example', $row['path']);
        $this->assertSame('ai_bot', $row['traffic_type']);
        $this->assertSame('gptbot', $row['bot_name']);
        $this->assertSame('geo.example', $row['host']);
        $this->assertSame('https://ref.example/path', $row['referer']);
        $this->assertSame(200, $row['status']);
        $this->assertSame(123, $row['bytes']);
        $this->assertStringNotContainsString('secret', json_encode($row));
    }

    public function test_parser_rejects_malformed_lines_and_handles_empty_referer_and_bytes(): void
    {
        $parser = app(NginxAccessLogParser::class);
        $this->assertNull($parser->parse('not an nginx log'));
        $row = $parser->parse('203.0.113.4 - - [25/Nov/2026:10:20:30 +0000] "GET /sitemap.xml HTTP/1.1" 304 - "-" "Mozilla/5.0" "geo.example"');
        $this->assertNotNull($row);
        $this->assertSame('sitemap', $row['path_kind']);
        $this->assertNull($row['bytes']);
        $this->assertNull($row['referer']);
    }

    public function test_ingest_dry_run_does_not_write_cursor_or_rows(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'geo-crawl-dry-');
        file_put_contents($path, '203.0.113.3 - - [25/Nov/2026:10:20:30 +0000] "GET /page HTTP/1.1" 200 10 "-" "Mozilla/5.0" "geo.example"'."\n");
        try {
            $stats = app(CrawlLogIngestor::class)->ingest([$path], dryRun: true);
            $this->assertSame(1, $stats['lines']);
            $this->assertSame(1, $stats['inserted']);
            $this->assertSame(0, DB::table('crawl_logs')->count());
            $this->assertSame(0, DB::table('crawl_ingest_cursors')->count());
        } finally {
            unlink($path);
        }
    }

    public function test_incomplete_trailing_line_does_not_advance_cursor(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'geo-crawl-partial-');
        file_put_contents($path, '203.0.113.2 - - [25/Nov/2026:10:20:30 +0000] "GET /partial');
        try {
            $ingestor = app(CrawlLogIngestor::class);
            $first = $ingestor->ingest([$path]);
            $this->assertSame(0, $first['lines']);
            $this->assertSame(0, (int) DB::table('crawl_ingest_cursors')->value('offset'));
            file_put_contents($path, ' HTTP/1.1" 200 10 "-" "GPTBot/1.0" "geo.example"'."\n", FILE_APPEND);
            $again = $ingestor->ingest([$path]);
            $this->assertSame(1, $again['inserted']);
            $this->assertSame('/partial', DB::table('crawl_logs')->value('path'));
        } finally {
            unlink($path);
        }
    }

    public function test_ingest_detects_truncation_and_reimports_new_content(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'geo-crawl-rotate-');
        $line = static fn (string $uri): string => '203.0.113.5 - - [25/Nov/2026:10:20:30 +0000] "GET '.$uri.' HTTP/1.1" 200 10 "-" "GPTBot/1.0" "geo.example"'."\n";
        file_put_contents($path, $line('/before-truncate'));
        try {
            $ingestor = app(CrawlLogIngestor::class);
            $this->assertSame(1, $ingestor->ingest([$path])['inserted']);
            file_put_contents($path, $line('/x'));
            $result = $ingestor->ingest([$path]);
            $this->assertSame(1, $result['rotated']);
            $this->assertSame(1, $result['inserted']);
            $this->assertSame(2, DB::table('crawl_logs')->count());
        } finally {
            unlink($path);
        }
    }

    public function test_identical_requests_on_separate_lines_are_not_collapsed(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'geo-crawl-dupe-');
        $line = '203.0.113.6 - - [25/Nov/2026:10:20:30 +0000] "GET /same HTTP/1.1" 200 10 "-" "GPTBot/1.0" "geo.example"'."\n";
        file_put_contents($path, $line.$line);
        try {
            $ingestor = app(CrawlLogIngestor::class);
            $this->assertSame(2, $ingestor->ingest([$path])['inserted']);
            $this->assertSame(0, $ingestor->ingest([$path])['lines']);
            $this->assertSame(2, DB::table('crawl_logs')->count());
        } finally {
            unlink($path);
        }
    }

    public function test_ingest_advances_cursor_and_deduplicates_replay(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'geo-crawl-');
        file_put_contents($path, "203.0.113.2 - - [25/Nov/2026:10:20:30 +0000] \"GET /robots.txt HTTP/1.1\" 200 30 \"-\" \"GPTBot/1.0\" \"geo.example\"\n");
        try {
            $ingestor = app(CrawlLogIngestor::class);
            $first = $ingestor->ingest([$path]);
            $again = $ingestor->ingest([$path]);
            $this->assertSame(1, $first['inserted']);
            $this->assertSame(0, $again['lines']);
            $this->assertSame(1, DB::table('crawl_logs')->count());
            $this->assertSame('robots', DB::table('crawl_logs')->value('path_kind'));
        } finally {
            unlink($path);
        }
    }
}
