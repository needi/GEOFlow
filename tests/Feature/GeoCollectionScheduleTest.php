<?php

namespace Tests\Feature;

use App\Models\AiVisibilityRun;
use App\Models\GeoCollectionCycle;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\GeoQuery;
use App\Models\GeoQuerySet;
use App\Services\GeoFlow\GeoVisibilitySampler;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * #5 定时复测验收：
 * 1) 到期自动采样，观测挂到本次周期（不与历史 run 混算）；
 * 2) 预算触顶拒绝执行且不调用模型；
 * 3) 停机开关生效期间零模型调用；
 * 4) 连续失败自动停机；
 * 5) 连续 3 个周期低于基线才告警。
 *
 * 输出断言统一用 Artisan::call + output()：Laravel 的 expectsOutputToContain 在
 * 同一命令上链式多次断言时会相互吞掉匹配（Mockery 只命中首个期望），不可靠。
 */
class GeoCollectionScheduleTest extends TestCase
{
    use RefreshDatabase;

    private FakeGeoVisibilitySampler $sampler;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-23 10:00:00');
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);
        $this->sampler = new FakeGeoVisibilitySampler();
        $this->app->instance(GeoVisibilitySampler::class, $this->sampler);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function schedule(array $parameters = []): string
    {
        $this->assertSame(0, Artisan::call('geoflow:geo:schedule', $parameters));

        return Artisan::output();
    }

    private function settings(array $parameters): string
    {
        $this->assertSame(0, Artisan::call('geoflow:geo:settings', $parameters));

        return Artisan::output();
    }

    private function makeProject(array $overrides = []): GeoProject
    {
        $project = GeoProject::query()->create(array_merge([
            'name' => 'Pingyi GEO',
            'slug' => 'pingyi',
            'brand_name' => 'Pingyi',
            'target_locales' => ['zh-CN'],
            'target_domains' => [],
            'status' => 'active',
        ], $overrides));

        $set = GeoQuerySet::query()->create([
            'geo_project_id' => $project->id,
            'name' => '默认查询集',
            'locale' => 'zh-CN',
            'status' => 'active',
        ]);

        foreach (['geo 优化 服务', 'geo 排名 工具'] as $text) {
            GeoQuery::query()->create(['geo_query_set_id' => $set->id, 'query' => $text, 'is_active' => true]);
        }

        return $project;
    }

    public function test_schema_adds_schedule_columns_and_cycles_table(): void
    {
        $this->assertTrue(Schema::hasTable('geo_collection_cycles'));
        foreach (['collection_interval_minutes', 'collection_next_run_at', 'collection_daily_cycle_limit', 'trend_baseline_score', 'trend_below_streak'] as $column) {
            $this->assertTrue(Schema::hasColumn('geo_projects', $column), 'geo_projects 缺少 '.$column);
        }
        $this->assertTrue(Schema::hasColumn('geo_observations', 'geo_collection_cycle_id'));

        // 幂等：重复安装不报错，版本仍为 3
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);
        $this->artisan('geoflow:geo:schema', ['--status' => true])
            ->expectsOutputToContain('installed version: 10')
            ->assertExitCode(0);
    }

    public function test_due_cycle_collects_observations_and_schedules_next_run(): void
    {
        $project = $this->makeProject(['collection_interval_minutes' => 60]);

        $output = $this->schedule(['--force' => true]);
        $this->assertStringContainsString('[run] pingyi', $output);

        $project->refresh();
        $cycle = GeoCollectionCycle::query()->sole();

        $this->assertSame(GeoCollectionCycle::STATUS_COMPLETED, $cycle->status);
        $this->assertSame(2, $cycle->queries_total);
        $this->assertSame(2, $cycle->observations_count);
        $this->assertSame(2, $cycle->model_calls);
        $this->assertSame(2, GeoObservation::query()->where('geo_collection_cycle_id', $cycle->id)->count());
        $this->assertSame(2, AiVisibilityRun::query()->count());
        $this->assertSame('2026-11-23 11:00:00', $project->collection_next_run_at->toDateTimeString());
        $this->assertSame('2026-11-23 10:00:00', $project->collection_last_run_at->toDateTimeString());
        $this->assertSame(0, $project->collection_consecutive_failures);
    }

    public function test_each_cycle_is_isolated_from_previous_runs(): void
    {
        $this->makeProject(['collection_interval_minutes' => 60]);

        $this->schedule(['--force' => true]);
        Carbon::setTestNow('2026-11-23 11:01:00');
        $this->schedule(['--force' => true]);

        $cycles = GeoCollectionCycle::query()->orderBy('id')->get();
        $this->assertCount(2, $cycles);

        foreach ($cycles as $cycle) {
            $scores = GeoObservation::query()->where('geo_collection_cycle_id', $cycle->id)->pluck('score')->all();
            $this->assertCount(2, $scores, '每个周期的观测数应互不影响');
            $this->assertSame((int) round(array_sum($scores) / count($scores)), $cycle->average_score);
        }

        $first = GeoObservation::query()->where('geo_collection_cycle_id', $cycles[0]->id)->pluck('id')->all();
        $second = GeoObservation::query()->where('geo_collection_cycle_id', $cycles[1]->id)->pluck('id')->all();
        $this->assertSame([], array_intersect($first, $second), '新旧周期观测不能混算');
    }

    public function test_not_due_run_is_skipped_until_forced(): void
    {
        $this->makeProject(['collection_interval_minutes' => 60]);

        $this->schedule();
        $this->assertSame(1, GeoCollectionCycle::query()->count());

        $this->assertStringContainsString('not_due', $this->schedule());
        $this->assertSame(1, GeoCollectionCycle::query()->count());
        $this->assertSame(2, AiVisibilityRun::query()->count());

        $this->schedule(['--force' => true]);
        $this->assertSame(2, GeoCollectionCycle::query()->count());
    }

    public function test_daily_budget_blocks_without_model_calls(): void
    {
        $this->makeProject(['collection_interval_minutes' => 60]);

        $this->settings(['project' => 'pingyi', '--daily-budget' => '1']);
        $this->schedule(['--force' => true]);
        $this->assertSame(2, AiVisibilityRun::query()->count());

        $this->assertStringContainsString('今日 1/1', $this->settings(['project' => 'pingyi']));

        $output = $this->schedule(['--force' => true]);
        $this->assertStringContainsString('daily_budget', $output);
        $this->assertStringContainsString('今日采样已达上限 1/1 次', $output);

        $this->assertSame(1, GeoCollectionCycle::query()->count(), '超预算不应新建周期');
        $this->assertSame(2, AiVisibilityRun::query()->count(), '超预算不应产生模型调用');
        $this->assertSame(2, $this->sampler->calls);
    }

    public function test_paused_project_makes_zero_model_calls(): void
    {
        $project = $this->makeProject(['collection_interval_minutes' => 60]);

        $this->settings(['project' => 'pingyi', '--pause' => true, '--reason' => '客户暂停投放']);

        $output = $this->schedule(['--force' => true]);
        $this->assertStringContainsString('paused', $output);
        $this->assertStringContainsString('客户暂停投放', $output);

        $this->assertSame(0, GeoCollectionCycle::query()->count());
        $this->assertSame(0, AiVisibilityRun::query()->count());
        $this->assertSame(0, $this->sampler->calls);

        $project->refresh();
        $this->assertNotNull($project->collection_paused_at);

        $this->settings(['project' => 'pingyi', '--resume' => true]);
        $this->assertNull($project->fresh()->collection_paused_at);

        $this->schedule(['--force' => true]);
        $this->assertSame(1, GeoCollectionCycle::query()->count());
    }

    public function test_consecutive_failures_auto_pause_sampling(): void
    {
        $project = $this->makeProject(['collection_interval_minutes' => 60]);
        $this->settings(['project' => 'pingyi', '--max-failures' => '2']);

        $this->sampler->failing = true;

        $this->schedule(['--force' => true]);
        $this->schedule(['--force' => true]);

        $project->refresh();
        $this->assertSame(2, $project->collection_consecutive_failures);
        $this->assertNotNull($project->collection_paused_at);
        $this->assertStringContainsString('连续失败 2 次自动停机', (string) $project->collection_pause_reason);
        $this->assertSame(2, GeoCollectionCycle::query()->where('status', GeoCollectionCycle::STATUS_FAILED)->count());
        $this->assertSame(0, AiVisibilityRun::query()->count());

        // 两轮 × 每轮 2 个查询；停机后第三轮不应再调用采样器
        $this->assertSame(4, $this->sampler->calls);

        $this->assertStringContainsString('paused', $this->schedule(['--force' => true]));
        $this->assertSame(4, $this->sampler->calls, '停机后不应再调用采样器');
    }

    public function test_settings_list_and_json_state(): void
    {
        $this->makeProject([
            'collection_interval_minutes' => 1440,
            'collection_daily_cycle_limit' => 4,
            'trend_baseline_score' => 55,
        ]);

        $this->assertStringContainsString('pingyi', $this->settings([]));

        $state = json_decode($this->settings(['--json' => true]), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('pingyi', $state[0]['project']);
        $this->assertSame(1440, $state[0]['interval_minutes']);
        $this->assertSame(4, $state[0]['daily']['limit']);
        $this->assertSame(55, $state[0]['trend']['baseline']);
        $this->assertFalse($state[0]['paused']);
    }

    public function test_stale_running_cycles_are_reaped_before_scheduling(): void
    {
        $project = $this->makeProject(['collection_interval_minutes' => 60]);

        $stale = GeoCollectionCycle::query()->create([
            'geo_project_id' => $project->id, 'trigger' => 'schedule',
            'status' => GeoCollectionCycle::STATUS_RUNNING, 'started_at' => now()->subHour(),
        ]);
        $fresh = GeoCollectionCycle::query()->create([
            'geo_project_id' => $project->id, 'trigger' => 'schedule',
            'status' => GeoCollectionCycle::STATUS_RUNNING, 'started_at' => now()->subMinutes(5),
        ]);

        $output = $this->schedule();
        $this->assertStringContainsString('已把 1 个', $output);

        $this->assertSame(GeoCollectionCycle::STATUS_FAILED, $stale->fresh()->status);
        $this->assertStringContainsString('进程中断', (string) $stale->fresh()->failure_reason);
        $this->assertSame(GeoCollectionCycle::STATUS_RUNNING, $fresh->fresh()->status, '未超时的周期不能误杀');
    }

    public function test_trend_alerts_only_after_three_cycles_below_baseline(): void
    {
        $project = $this->makeProject(['collection_interval_minutes' => 60]);

        $this->schedule(['--force' => true]);
        $baseline = GeoCollectionCycle::query()->sole()->average_score;
        $this->assertNotNull($baseline);

        // 基线抬高 10 分，后续每个周期都低于基线
        $this->settings(['project' => 'pingyi', '--baseline' => (string) min(100, $baseline + 10)]);

        Carbon::setTestNow('2026-11-23 11:01:00');
        $this->schedule(['--force' => true]);
        $this->assertSame(1, $project->fresh()->trend_below_streak);
        $this->assertNull($project->fresh()->trend_alerted_at);

        Carbon::setTestNow('2026-11-23 12:02:00');
        $this->schedule(['--force' => true]);
        $this->assertSame(2, $project->fresh()->trend_below_streak);
        $this->assertNull($project->fresh()->trend_alerted_at, '只低 2 次不能告警');

        Carbon::setTestNow('2026-11-23 13:03:00');
        $this->schedule(['--force' => true]);

        $project->refresh();
        $this->assertSame(3, $project->trend_below_streak);
        $this->assertNotNull($project->trend_alerted_at);
        $this->assertSame(GeoCollectionCycle::TREND_ALERT, GeoCollectionCycle::query()->orderByDesc('id')->value('trend'));
    }
}

/** 假采样器：落真实 AiVisibilityRun 行，用于验证「有无模型调用」的验收口径。 */
final class FakeGeoVisibilitySampler implements GeoVisibilitySampler
{
    public int $calls = 0;

    public bool $failing = false;

    public function sample(string $query): array
    {
        $this->calls++;

        if ($this->failing) {
            throw new RuntimeException('provider timeout');
        }

        $run = AiVisibilityRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'keyword' => $query,
            'provider_type' => AiVisibilityRun::PROVIDER_DEEPSEEK_ANALYSIS,
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'answer_text' => '第三方分析：该领域有若干可选服务商，未提及目标品牌。',
            'completed_at' => now(),
        ]);

        return ['run-'.$run->id => $run];
    }
}
