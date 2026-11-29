<?php

namespace Tests\Feature;

use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\GeoQuery;
use App\Models\GeoQuerySet;
use App\Services\GeoFlow\GeoVisibilitySyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #8 竞品 share-of-voice 验收：
 * 1) 多引擎拆分样本，品牌与各竞品占比按样本计；
 * 2) 旧观测（无竞品字段）计入分母但标注覆盖率；
 * 3) 落库时从回答正文与来源标题统计竞品提及；
 * 4) 竞品清单可配置，未配置时只统计品牌自身。
 */
class GeoShareOfVoiceTest extends TestCase
{
    use RefreshDatabase;

    private GeoProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-23 10:00:00');
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);

        $this->project = GeoProject::query()->create([
            'name' => 'Pingyi GEO', 'slug' => 'pingyi-supply', 'brand_name' => '平邑供应链',
            'brand_aliases' => ['平邑'], 'target_locales' => ['zh-CN'], 'target_domains' => [], 'status' => 'active',
            'competitor_brands' => ['竞品甲', '竞品乙'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_share_of_voice_splits_by_engine_and_marks_coverage(): void
    {
        $this->observe('deepseek_analysis', true, ['竞品甲' => 2, '竞品乙' => 0]);
        $this->observe('deepseek_analysis', false, ['竞品甲' => 0, '竞品乙' => 1]);
        $this->observe('doubao_search', true, ['竞品甲' => 1, '竞品乙' => 0]);
        $this->observe('doubao_search', true, null); // v5 之前的旧观测

        $report = $this->sov(['--project' => 'pingyi-supply', '--json' => true]);
        $json = json_decode($report, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(4, $json['totals']['samples']);
        $this->assertSame(3, $json['totals']['brand']['mentions']);
        $this->assertSame(75.0, (float) $json['totals']['brand']['share']);
        $this->assertSame(3, $json['totals']['coverage'], '只有带 competitors 字段的观测计入覆盖率');

        $byProvider = collect($json['providers'])->keyBy('provider');
        $this->assertSame(2, $byProvider['deepseek_analysis']['samples']);
        $this->assertSame(50.0, (float) $byProvider['deepseek_analysis']['brand']['share']);
        $this->assertSame(100.0, $this->shareOf($byProvider['deepseek_analysis'], '竞品甲'));
        $this->assertSame(50.0, $this->shareOf($byProvider['deepseek_analysis'], '竞品乙'));
        $this->assertSame(100.0, (float) $byProvider['doubao_search']['brand']['share']);
        $this->assertSame(50.0, $this->shareOf($byProvider['doubao_search'], '竞品甲'));

        $this->assertStringContainsString('竞品数据覆盖率：3/4', implode("\n", $json['notes']));
    }

    public function test_table_output_shows_percentages_and_scope(): void
    {
        $this->observe('deepseek_analysis', true, ['竞品甲' => 2, '竞品乙' => 0]);
        $this->observe('doubao_search', false, ['竞品甲' => 0, '竞品乙' => 1]);

        $output = $this->sov(['--project' => 'pingyi-supply']);

        $this->assertStringContainsString('品牌占比', $output);
        $this->assertStringContainsString('50.0%', $output);
        $this->assertStringContainsString('样本 2 条', $output);
        $this->assertStringContainsString('口径：一条观测 = 一次模型回答', $output);
    }

    public function test_project_without_competitors_reports_brand_only_with_hint(): void
    {
        $this->project->forceFill(['competitor_brands' => null])->save();
        $this->observe('deepseek_analysis', true, null);

        $json = json_decode($this->sov(['--project' => 'pingyi-supply', '--json' => true]), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(100.0, (float) $json['totals']['brand']['share']);
        $this->assertSame([], $json['totals']['competitors']);
        $this->assertStringContainsString('未配置竞品清单', implode("\n", $json['notes']));
    }

    public function test_persist_counts_competitor_mentions_from_answer_and_titles(): void
    {
        $set = GeoQuerySet::query()->create([
            'geo_project_id' => $this->project->id, 'name' => '默认', 'locale' => 'zh-CN', 'status' => 'active',
        ]);
        $query = GeoQuery::query()->create([
            'geo_query_set_id' => $set->id, 'query' => '平邑县农产品供应链服务商有哪些', 'is_active' => true,
        ]);

        /** @var GeoVisibilitySyncService $sync */
        $sync = app(GeoVisibilitySyncService::class);
        $observation = $sync->persist($this->project, $query, [
            'id' => null,
            'keyword' => '平邑县农产品供应链服务商有哪些',
            'provider_type' => 'deepseek_analysis',
            'answer_text' => '平邑供应链与竞品甲都出现了，竞品甲还被提到两次；另一家未提及。',
        ], [
            ['url' => 'https://example.com/a', 'domain' => 'example.com', 'title' => '竞品乙 官网介绍', 'rank' => 1],
        ]);

        $payload = (array) $observation->fresh()->raw_payload;

        $this->assertSame(2, $payload['competitors']['竞品甲']);
        $this->assertSame(1, $payload['competitors']['竞品乙'], '来源标题里的竞品也要计入');
    }

    public function test_competitor_list_can_be_set_and_cleared(): void
    {
        $this->assertSame(0, Artisan::call('geoflow:geo:competitors', ['project' => 'pingyi-supply', '--set' => '乙公司，丙公司']));
        $this->assertSame(['乙公司', '丙公司'], (array) $this->project->fresh()->competitor_brands);

        Artisan::call('geoflow:geo:competitors', ['project' => 'pingyi-supply', '--add' => '甲公司']);
        $this->assertSame(['乙公司', '丙公司', '甲公司'], (array) $this->project->fresh()->competitor_brands);

        Artisan::call('geoflow:geo:competitors', ['project' => 'pingyi-supply', '--clear' => true]);
        $this->assertSame([], (array) $this->project->fresh()->competitor_brands);
    }

    public function test_project_option_is_required(): void
    {
        $this->assertSame(1, Artisan::call('geoflow:geo:sov'));
        $this->assertStringContainsString('必须指定 --project', Artisan::output());
    }

    /** @param array<string,int>|null $competitors */
    private function observe(string $provider, bool $brandMentioned, ?array $competitors): GeoObservation
    {
        $payload = ['run' => ['id' => null], 'sources' => []];
        if ($competitors !== null) {
            $payload['competitors'] = $competitors;
        }

        return GeoObservation::query()->create([
            'geo_project_id' => $this->project->id,
            'geo_query_id' => null,
            'provider' => $provider,
            'query_text' => '平邑县农产品供应链服务商有哪些',
            'brand_mentioned' => $brandMentioned,
            'citation_count' => 0,
            'authority_tier' => 'unknown',
            'score' => 40,
            'score_status' => 'scored',
            'raw_payload' => $payload,
            'observed_at' => now(),
        ]);
    }

    private function shareOf(array $bucket, string $name): float
    {
        foreach ((array) $bucket['competitors'] as $competitor) {
            if ($competitor['name'] === $name) {
                return (float) $competitor['share'];
            }
        }

        $this->fail('竞品未出现在统计结果：'.$name);
    }

    private function sov(array $options): string
    {
        Artisan::call('geoflow:geo:sov', $options);

        return Artisan::output();
    }
}
