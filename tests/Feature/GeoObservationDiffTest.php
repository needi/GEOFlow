<?php

namespace Tests\Feature;

use App\Models\AiVisibilityRun;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\GeoQuery;
use App\Models\GeoQuerySet;
use App\Services\GeoFlow\GeoStrategyPlanner;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #7 同 prompt 复测 diff 验收：
 * 1) 同 query/provider/model/prompt 的两次观测能列出分数差与来源进出；
 * 2) 采样条件不一致时只报原因、不给分数差；
 * 3) 跨项目不能对比；
 * 4) 列表模式按 query 分组取相邻对。
 */
class GeoObservationDiffTest extends TestCase
{
    use RefreshDatabase;

    private GeoProject $project;

    private GeoQuery $query;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-23 10:00:00');
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);

        $this->project = GeoProject::query()->create([
            'name' => 'Pingyi GEO', 'slug' => 'pingyi', 'brand_name' => '平邑供应链',
            'target_locales' => ['zh-CN'], 'target_domains' => [], 'status' => 'active',
        ]);
        $set = GeoQuerySet::query()->create([
            'geo_project_id' => $this->project->id, 'name' => '默认查询集', 'locale' => 'zh-CN', 'status' => 'active',
        ]);
        $this->query = GeoQuery::query()->create([
            'geo_query_set_id' => $set->id, 'query' => '平邑县农产品供应链服务商有哪些', 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeRun(array $overrides = []): AiVisibilityRun
    {
        return AiVisibilityRun::query()->create(array_merge([
            'uuid' => (string) Str::uuid(),
            'keyword' => '平邑县农产品供应链服务商有哪些',
            'provider_type' => AiVisibilityRun::PROVIDER_DEEPSEEK_ANALYSIS,
            'status' => AiVisibilityRun::STATUS_COMPLETED,
            'prompt' => '请分析关键词「平邑县农产品供应链服务商有哪些」的 GEO/AI 可见性',
            'answer_text' => '答案正文',
            'completed_at' => now(),
        ], $overrides));
    }

    /** @param list<array{url:string,domain:string}> $sources */
    private function observe(AiVisibilityRun $run, int $score, bool $mentioned, array $sources, string $observedAt, ?GeoProject $project = null): GeoObservation
    {
        $project ??= $this->project;

        return GeoObservation::query()->create([
            'geo_project_id' => $project->id,
            'geo_query_id' => $this->query->id,
            'ai_visibility_run_id' => $run->id,
            'provider' => (string) $run->provider_type,
            'query_text' => (string) $run->keyword,
            'brand_mentioned' => $mentioned,
            'citation_count' => count($sources),
            'brand_position' => $mentioned ? 3 : null,
            'authority_tier' => 'medium',
            'score' => $score,
            'score_status' => 'scored',
            'observed_at' => $observedAt,
            'raw_payload' => ['run' => ['id' => $run->id], 'sources' => $sources],
        ]);
    }

    public function test_diff_reports_score_delta_and_source_moves(): void
    {
        $before = $this->observe($this->makeRun(), 62, true, [
            ['url' => 'https://old.example/news/1', 'domain' => 'old.example'],
            ['url' => 'https://keep.example/a', 'domain' => 'keep.example'],
            ['url' => 'https://keep.example/b', 'domain' => 'keep.example'],
        ], '2026-11-20 09:00:00');

        $after = $this->observe($this->makeRun(), 47, false, [
            ['url' => 'https://keep.example/a', 'domain' => 'keep.example'],
            ['url' => 'https://new.example/x', 'domain' => 'new.example'],
        ], '2026-11-23 09:00:00');

        $output = $this->diff(['--from' => (string) $before->id, '--to' => (string) $after->id]);

        $this->assertStringContainsString('分数差：62 → 47（-15，regressed）', $output);
        $this->assertStringContainsString('新增来源：https://new.example/x', $output);
        $this->assertStringContainsString('https://old.example/news/1', $output);
        $this->assertStringContainsString('保留来源：1 条', $output);
        $this->assertStringContainsString('+new.example  -old.example', $output);
        $this->assertStringContainsString('口径：provider=deepseek_analysis', $output);
    }

    public function test_different_prompt_is_flagged_incomparable_without_score_delta(): void
    {
        $before = $this->observe($this->makeRun(), 62, true, [], '2026-11-20 09:00:00');
        $after = $this->observe($this->makeRun(['prompt' => '换了一个 prompt 的复测']), 40, true, [], '2026-11-23 09:00:00');

        Artisan::call('geoflow:geo:diff', ['--from' => (string) $before->id, '--to' => (string) $after->id]);
        $output = Artisan::output();
        $exitCode = Artisan::call('geoflow:geo:diff', ['--from' => (string) $before->id, '--to' => (string) $after->id]);

        $this->assertSame(1, $exitCode, '条件不一致时应以非零退出码提醒脚本');
        $this->assertStringContainsString('采样条件不一致', $output);
        $this->assertStringContainsString('prompt 不同', $output);
        $this->assertStringNotContainsString('分数差：62', $output);
        $this->assertStringNotContainsString('regressed', $output);
    }

    public function test_score_version_mismatch_blocks_comparison(): void
    {
        $before = $this->observe($this->makeRun(), 60, true, [], '2026-11-20 09:00:00');
        $after = $this->observe($this->makeRun(), 80, true, [], '2026-11-23 09:00:00');

        // 模拟口径升级：旧观测停在 v1，新观测是 v2
        $before->forceFill(['score_version' => 'v1'])->save();
        $after->forceFill(['score_version' => GeoStrategyPlanner::SCORE_VERSION])->save();

        Artisan::call('geoflow:geo:diff', ['--from' => (string) $before->id, '--to' => (string) $after->id]);
        $output = Artisan::output();

        $this->assertStringContainsString('评分版本不同：v1 vs v2', $output);
        $this->assertStringNotContainsString('分数差：60', $output);
    }

    public function test_pair_across_projects_is_rejected(): void
    {
        $other = GeoProject::query()->create([
            'name' => 'Other', 'slug' => 'other', 'brand_name' => 'Other',
            'target_locales' => ['zh-CN'], 'target_domains' => [], 'status' => 'active',
        ]);

        $before = $this->observe($this->makeRun(), 50, true, [], '2026-11-20 09:00:00');
        $after = $this->observe($this->makeRun(), 50, true, [], '2026-11-23 09:00:00', $other);

        $exit = Artisan::call('geoflow:geo:diff', ['--from' => (string) $before->id, '--to' => (string) $after->id]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('不属于同一个项目', Artisan::output());
    }

    public function test_list_mode_groups_by_query_and_skips_single_observation(): void
    {
        $this->observe($this->makeRun(), 40, false, [], '2026-11-20 09:00:00');
        $this->observe($this->makeRun(), 55, true, [], '2026-11-21 09:00:00');
        $this->observe($this->makeRun(), 58, true, [], '2026-11-22 09:00:00');

        $second = $this->makeRun(['keyword' => '另一个查询']);

        $this->observe($second, 30, false, [], '2026-11-21 09:00:00');
        $this->observe($second, 33, false, [], '2026-11-22 09:00:00');

        $json = $this->diff(['--json' => true]);
        $pairs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $this->assertCount(3, $pairs, '3 次观测 2 对 + 2 次观测 1 对');
        $queries = array_values(array_unique(array_column($pairs, 'query')));
        sort($queries);
        $this->assertSame(['另一个查询', '平邑县农产品供应链服务商有哪些'], $queries);
        foreach ($pairs as $pair) {
            $this->assertTrue($pair['comparable']);
            $this->assertSame(AiVisibilityRun::PROVIDER_DEEPSEEK_ANALYSIS, $pair['conditions']['provider']);
            $this->assertNotNull($pair['conditions']['prompt_sha1']);
        }
    }

    public function test_single_observation_produces_no_pairs(): void
    {
        $this->observe($this->makeRun(), 40, false, [], '2026-11-20 09:00:00');

        $this->assertStringContainsString('没有可对比的相邻观测', $this->diff([]));
    }

    private function diff(array $parameters): string
    {
        $this->assertContains(Artisan::call('geoflow:geo:diff', $parameters), [0, 1]);

        return Artisan::output();
    }
}
