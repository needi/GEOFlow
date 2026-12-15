<?php

namespace Tests\Feature;

use App\Models\GeoApiAudit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class GeoApiAuditRetentionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);
    }

    public function test_prune_command_dry_run_preserves_recent_audits_and_reports_candidate_count(): void
    {
        $cutoff = Carbon::now()->startOfSecond();
        GeoApiAudit::query()->forceCreate($this->auditAt($cutoff->copy()->subSecond()));
        GeoApiAudit::query()->forceCreate($this->auditAt($cutoff));
        GeoApiAudit::query()->forceCreate($this->auditAt($cutoff->copy()->addSecond()));

        $this->assertSame(0, Artisan::call('geoflow:prune-geo-api-audits', ['--dry-run' => true, '--before' => $cutoff->toDateTimeString()]));
        $this->assertSame(3, GeoApiAudit::query()->count());
        $this->assertStringContainsString('Would prune GEO API audit rows: 1', Artisan::output());
    }

    public function test_prune_command_deletes_only_audits_older_than_six_days_and_honors_limit(): void
    {
        $cutoff = Carbon::now()->startOfSecond();
        GeoApiAudit::query()->forceCreate($this->auditAt($cutoff));
        GeoApiAudit::query()->forceCreate($this->auditAt($cutoff->copy()->subSecond()));
        GeoApiAudit::query()->forceCreate($this->auditAt($cutoff->copy()->addSecond()));
        GeoApiAudit::query()->forceCreate($this->auditAt($cutoff->copy()->addDay()));

        $this->assertSame(0, Artisan::call('geoflow:prune-geo-api-audits', ['--limit' => 1, '--before' => $cutoff->toDateTimeString()]));
        $this->assertSame(3, GeoApiAudit::query()->count());
        $this->assertDatabaseMissing('geo_api_audits', ['created_at' => $cutoff->copy()->subSecond()->toDateTimeString()]);
        $this->assertStringContainsString('Pruned GEO API audit rows: 1', Artisan::output());
    }

    private function auditAt(Carbon $createdAt): array
    {
        return [
            'request_id' => 'audit-'.str_replace([' ', ':', '-'], '', $createdAt->toDateTimeString()),
            'scope' => 'geo:observations:read',
            'method' => 'GET',
            'path' => '/api/v1/geo/projects/test/observations',
            'outcome' => 'allowed',
            'http_status' => 200,
            'created_at' => $createdAt->toDateTimeString(),
        ];
    }
}
