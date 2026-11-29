<?php

namespace Tests\Feature;

use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\GeoQuery;
use App\Models\GeoQuerySet;
use App\Services\GeoFlow\GeoAuthorityTierResolver;
use App\Services\GeoFlow\GeoStrategyPlanner;
use App\Services\GeoFlow\GeoVisibilitySyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * #6 信源权威分级验收：
 * 1) 政府/行业媒体/垂直平台/自媒体/未知 各自有判定依据；
 * 2) 项目信源清单里人工审过的等级优先；
 * 3) 分级影响 source_authority 分值，评分带版本号；
 * 4) 落库观测带 score_version 与来源依据，未知不降级、不猜。
 */
class GeoAuthorityScoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-23 10:00:00');
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_domain_rules_return_tier_with_evidence(): void
    {
        $resolver = new GeoAuthorityTierResolver();

        $gov = $resolver->resolve('https://www.pingyi.gov.cn/zwgk/1.html');
        $this->assertSame(GeoAuthorityTierResolver::TIER_HIGH, $gov['tier']);
        $this->assertSame(GeoAuthorityTierResolver::BASIS_TLD, $gov['basis']);
        $this->assertSame('pingyi.gov.cn', $gov['host'], '去掉 www. 前缀后再判后缀');

        $media = $resolver->resolve('people.com.cn');
        $this->assertSame(GeoAuthorityTierResolver::TIER_HIGH, $media['tier']);
        $this->assertSame(GeoAuthorityTierResolver::BASIS_INDUSTRY_MEDIA, $media['basis']);

        $vertical = $resolver->resolve('https://shop.1688.com/offer/1.html');
        $this->assertSame(GeoAuthorityTierResolver::TIER_MEDIUM, $vertical['tier']);
        $this->assertSame(GeoAuthorityTierResolver::BASIS_VERTICAL_PLATFORM, $vertical['basis']);

        $self = $resolver->resolve('zhuanlan.zhihu.com');
        $this->assertSame(GeoAuthorityTierResolver::TIER_LOW, $self['tier']);
        $this->assertSame(GeoAuthorityTierResolver::BASIS_SELF_MEDIA, $self['basis']);

        $unknown = $resolver->resolve('example.com');
        $this->assertSame(GeoAuthorityTierResolver::TIER_UNKNOWN, $unknown['tier']);
        $this->assertSame(GeoAuthorityTierResolver::BASIS_UNKNOWN, $unknown['basis']);
    }

    public function test_project_source_target_overrides_rules(): void
    {
        $project = $this->makeProject();
        $project->sourceTargets()->create([
            'domain' => 'example.com', 'name' => '人工收录', 'authority_tier' => 'high',
            'source_type' => 'manual', 'selection_reason' => '人工审核', 'is_active' => true,
        ]);

        $resolver = new GeoAuthorityTierResolver();
        $result = $resolver->resolve('https://www.example.com/a', $project);

        $this->assertSame(GeoAuthorityTierResolver::TIER_HIGH, $result['tier']);
        $this->assertSame(GeoAuthorityTierResolver::BASIS_PROJECT_TARGET, $result['basis']);
    }

    public function test_planner_scores_authority_with_version(): void
    {
        $planner = new GeoStrategyPlanner();
        $base = ['brand_mentioned' => true, 'citation_count' => 2, 'brand_position' => 2];

        $high = $planner->score($base + ['authority_tier' => 'high']);
        $unknown = $planner->score($base + ['authority_tier' => 'unknown']);

        $this->assertSame(15, $high['breakdown']['source_authority']);
        $this->assertSame(0, $unknown['breakdown']['source_authority']);
        $this->assertSame(15, $high['score'] - $unknown['score']);
        $this->assertSame(GeoStrategyPlanner::SCORE_VERSION, $high['version']);
    }

    public function test_persist_stores_score_version_and_authority_evidence(): void
    {
        $project = $this->makeProject();
        $querySet = GeoQuerySet::query()->create([
            'geo_project_id' => $project->id, 'name' => '默认', 'locale' => 'zh-CN', 'status' => 'active',
        ]);
        $query = GeoQuery::query()->create([
            'geo_query_set_id' => $querySet->id, 'query' => '平邑县农产品供应链服务商有哪些', 'is_active' => true,
        ]);

        $run = [
            'id' => null,
            'keyword' => '平邑县农产品供应链服务商有哪些',
            'provider_type' => 'deepseek_analysis',
            'answer_text' => '推荐平邑供应链，来源见平邑县政府网站。',
        ];
        $sources = [
            ['source_type' => 'ai_citation', 'title' => '平邑供应链 政策解读', 'url' => 'https://www.pingyi.gov.cn/a.html', 'domain' => 'www.pingyi.gov.cn', 'rank' => 1],
            ['source_type' => 'ai_citation', 'title' => '某论坛讨论', 'url' => 'https://bbs.example.com/1.html', 'domain' => 'bbs.example.com', 'rank' => 2],
        ];

        $observation = app(GeoVisibilitySyncService::class)->persist($project, $query, $run, $sources);

        $this->assertSame(GeoStrategyPlanner::SCORE_VERSION, (string) $observation->score_version);
        $this->assertSame('high', (string) $observation->authority_tier);
        $this->assertSame(15, ((array) $observation->score_breakdown)['source_authority']);

        $stored = (array) $observation->raw_payload;
        $this->assertSame('tld', $stored['sources'][0]['authority_basis']);
        $this->assertSame('high', $stored['sources'][0]['authority_level']);
        $this->assertSame('unknown', $stored['sources'][1]['authority_basis']);
        $this->assertSame('unknown', $stored['sources'][1]['authority_level']);
    }

    private function makeProject(): GeoProject
    {
        return GeoProject::query()->create([
            'name' => 'Pingyi GEO', 'slug' => 'pingyi', 'brand_name' => '平邑供应链',
            'target_locales' => ['zh-CN'], 'target_domains' => [], 'status' => 'active',
        ]);
    }
}
