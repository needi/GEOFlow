<?php

namespace Tests\Feature;

use App\Models\AiVisibilityRun;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\GeoQuery;
use App\Models\GeoQuerySet;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #9 成本/额度按项目统计验收：
 * 1) 按项目+查询列出调用次数、成功/失败、token 与估算费用；
 * 2) token 缺失时按字符数估算并计数；
 * 3) --project 只统计该项目，不串到别人；
 * 4) --json 给出窗口、明细、合计与口径说明。
 */
class GeoUsageCostReportTest extends TestCase
{
    use RefreshDatabase;

    private GeoProject $pingyi;

    private GeoProject $other;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-23 10:00:00');
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);

        $this->pingyi = $this->makeProject('Pingyi GEO', 'pingyi', '平邑供应链');
        $this->other = $this->makeProject('Other GEO', 'other', '另一品牌');

        $this->makeQuery($this->pingyi, '平邑县农产品供应链服务商有哪些');
        $this->makeQuery($this->other, '另一个项目的查询');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_report_counts_calls_tokens_and_cost_per_project(): void
    {
        // 有 usage 的成功调用，并落一条观测（按观测归属项目）
        $withUsage = $this->makeRun('平邑县农产品供应链服务商有哪些', AiVisibilityRun::STATUS_COMPLETED, [
            'prompt_tokens' => 1000, 'completion_tokens' => 500,
        ], '提示词内容', '回答内容');
        $this->makeObservation($withUsage, $this->pingyi);

        // 无 usage 的失败调用：token 走估算，输出记 0
        $failed = $this->makeRun('平邑县农产品供应链服务商有哪些', AiVisibilityRun::STATUS_FAILED, null, str_repeat('中', 1500), '');

        // 另一个项目的调用不应计入 --project=pingyi
        $this->makeRun('另一个项目的查询', AiVisibilityRun::STATUS_COMPLETED, [
            'prompt_tokens' => 800, 'completion_tokens' => 200,
        ], '提示词', '回答');

        $report = json_decode($this->usage(['--project' => 'pingyi', '--json' => true]), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(2, $report['totals']['calls']);
        $this->assertSame(1, $report['totals']['completed']);
        $this->assertSame(1, $report['totals']['failed']);
        $this->assertSame(1, $report['totals']['estimated_runs']);
        $this->assertSame(1000 + 1000, $report['totals']['prompt_tokens']);
        $this->assertSame(500, $report['totals']['completion_tokens']);

        $price = (array) config('geo_pricing.providers.deepseek_analysis');
        $expected = 1000 / 1000 * $price['input_per_1k'] + 500 / 1000 * $price['output_per_1k']
            + 1000 / 1000 * $price['input_per_1k'];
        $this->assertEqualsWithDelta($expected, $report['totals']['cost'], 0.000001);

        $this->assertSame('pingyi', $this->slugOf($report['rows'][0]['project_id']));
        $this->assertCount(4, $report['notes'], '窗口/归属/token/费用 四条口径');
        $this->assertUnused($failed);
    }

    public function test_table_output_mentions_totals_and_scope(): void
    {
        $this->makeRun('平邑县农产品供应链服务商有哪些', AiVisibilityRun::STATUS_COMPLETED, [
            'prompt_tokens' => 1000, 'completion_tokens' => 500,
        ], '提示词内容', '回答内容');

        $output = $this->usage([]);

        $this->assertStringContainsString('合计：调用 1（成功 1 / 失败 0）', $output);
        $this->assertStringContainsString('口径：费用：按 config/geo_pricing.php 单价估算', $output);
        $this->assertStringContainsString('平邑县农产品供应链服务商有哪些', $output);
    }

    public function test_window_excludes_old_runs(): void
    {
        $old = $this->makeRun('平邑县农产品供应链服务商有哪些', AiVisibilityRun::STATUS_COMPLETED, [
            'prompt_tokens' => 999, 'completion_tokens' => 999,
        ], '提示词', '回答');
        $old->forceFill(['created_at' => now()->subDays(40)])->save();

        $report = json_decode($this->usage(['--days' => '7', '--json' => true]), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $report['totals']['calls']);
    }

    public function test_unknown_project_slug_fails(): void
    {
        $this->assertSame(1, Artisan::call('geoflow:geo:usage', ['--project' => 'nope']));
        $this->assertStringContainsString('项目不存在：nope', Artisan::output());
    }

    private function usage(array $options): string
    {
        Artisan::call('geoflow:geo:usage', $options);

        return Artisan::output();
    }

    private function makeProject(string $name, string $slug, string $brand): GeoProject
    {
        return GeoProject::query()->create([
            'name' => $name, 'slug' => $slug, 'brand_name' => $brand,
            'target_locales' => ['zh-CN'], 'target_domains' => [], 'status' => 'active',
        ]);
    }

    private function makeQuery(GeoProject $project, string $text): GeoQuery
    {
        $set = GeoQuerySet::query()->create([
            'geo_project_id' => $project->id, 'name' => '默认', 'locale' => 'zh-CN', 'status' => 'active',
        ]);

        return GeoQuery::query()->create([
            'geo_query_set_id' => $set->id, 'query' => $text, 'is_active' => true,
        ]);
    }

    private function makeRun(string $keyword, string $status, ?array $usage, string $prompt, string $answer): AiVisibilityRun
    {
        return AiVisibilityRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'keyword' => $keyword,
            'provider_type' => 'deepseek_analysis',
            'status' => $status,
            'prompt' => $prompt,
            'answer_text' => $answer,
            'usage_json' => $usage,
            'completed_at' => now(),
        ]);
    }

    private function makeObservation(AiVisibilityRun $run, GeoProject $project): GeoObservation
    {
        return GeoObservation::query()->create([
            'geo_project_id' => $project->id,
            'geo_query_id' => null,
            'ai_visibility_run_id' => $run->id,
            'provider' => 'deepseek_analysis',
            'query_text' => (string) $run->keyword,
            'brand_mentioned' => true,
            'citation_count' => 0,
            'authority_tier' => 'unknown',
            'score' => 40,
            'score_status' => 'scored',
            'observed_at' => now(),
        ]);
    }

    private function slugOf(?int $projectId): string
    {
        return (string) GeoProject::query()->whereKey($projectId)->value('slug');
    }

    private function assertUnused(AiVisibilityRun $run): void
    {
        $this->assertSame(AiVisibilityRun::STATUS_FAILED, (string) $run->status);
    }
}
