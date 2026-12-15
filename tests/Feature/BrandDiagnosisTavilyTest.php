<?php

namespace Tests\Feature;

use App\Jobs\GenerateBrandDiagnosisJob;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\BrandDiagnosis;
use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisModelClient;
use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisSearchClient;
use App\Services\GeoFlow\BrandDiagnosis\TavilyBrandDiagnosisSearchClient;
use App\Support\GeoFlow\ApiKeyCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Services\Outbound\SafeOutboundHttpClient;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeBrandDiagnosisModelClient;
use Tests\TestCase;

/** Tavily 搜索采集接入品牌诊断流水线。 */
class BrandDiagnosisTavilyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('geoflow.brand_diagnosis.tavily.api_key', '');
        config()->set('geoflow.brand_diagnosis.tavily.max_queries', 8);
    }

    public function test_research_feeds_real_urls_into_prompts_and_report(): void
    {
        config()->set('geoflow.brand_diagnosis.tavily.api_key', 'tvly-test');
        $search = new FakeBrandDiagnosisSearchClient;
        $this->app->instance(BrandDiagnosisSearchClient::class, $search);
        $modelClient = $this->bindModelClient();

        $diagnosis = $this->createDiagnosis();
        dispatch_sync(new GenerateBrandDiagnosisJob($diagnosis->getKey()));

        $diagnosis->refresh();
        $this->assertSame(BrandDiagnosis::STATUS_COMPLETED, $diagnosis->status);

        // 搜索查询包含品牌、官网域名与竞品
        $this->assertNotEmpty($search->queries);
        $this->assertTrue(collect($search->queries)->contains(fn (string $q): bool => str_contains($q, '测试品牌')));
        $this->assertTrue(collect($search->queries)->contains(fn (string $q): bool => str_contains($q, 'site:example.com')));

        // 阶段 1/2/3 的提示词都带真实搜索来源
        foreach ([0, 1, 2] as $index) {
            $this->assertStringContainsString('https://zhihu.com/answer/1', $modelClient->calls[$index][1]);
        }
        $this->assertStringContainsString('Tavily 实时搜索参考', $modelClient->calls[0][1]);

        // 采集结果落库
        $research = $diagnosis->stage_payloads['research'] ?? [];
        $this->assertTrue($research['enabled']);
        $this->assertGreaterThanOrEqual(3, count($research['sources']));
        $this->assertSame('self', $research['sources'][0]['bucket']);

        // 报告里带来源清单
        $meta = $diagnosis->report['meta']['research'];
        $this->assertTrue($meta['enabled']);
        $this->assertGreaterThanOrEqual(3, $meta['sourceCount']);
        $this->assertSame('https://zhihu.com/answer/1', $meta['sources'][0]['url']);

        $html = (string) $this->get(route('diagnosis.public', ['token' => $diagnosis->public_token]))->assertOk()->getContent();
        $this->assertStringContainsString('调研来源', $html);
        $this->assertStringContainsString('zhihu.com', $html);
    }

    public function test_without_tavily_key_report_still_completes_and_marks_disabled(): void
    {
        $modelClient = $this->bindModelClient();
        $diagnosis = $this->createDiagnosis();

        dispatch_sync(new GenerateBrandDiagnosisJob($diagnosis->getKey()));

        $diagnosis->refresh();
        $this->assertSame(BrandDiagnosis::STATUS_COMPLETED, $diagnosis->status);
        $this->assertCount(4, $modelClient->calls);
        $this->assertStringNotContainsString('Tavily 实时搜索参考', $modelClient->calls[0][1]);
        $this->assertStringContainsString('必须返回空 items、totalCount=0', $modelClient->calls[0][1]);
        $this->assertStringContainsString('模型模拟估算', $modelClient->calls[1][1]);
        $this->assertStringContainsString('negativeDetails 与 issues 返回空数组', $modelClient->calls[2][1]);

        $research = $diagnosis->stage_payloads['research'] ?? [];
        $this->assertFalse($research['enabled']);
        $this->assertSame('not_configured', $research['reason']);
        $this->assertFalse($diagnosis->report['meta']['research']['enabled']);
    }

    public function test_search_failure_degrades_instead_of_failing_the_job(): void
    {
        config()->set('geoflow.brand_diagnosis.tavily.api_key', 'tvly-test');
        $this->app->instance(BrandDiagnosisSearchClient::class, new class implements BrandDiagnosisSearchClient
        {
            public function search(string $query, int $limit): array
            {
                throw new \RuntimeException('HTTP 401 unauthorized');
            }
        });
        $this->bindModelClient();
        $diagnosis = $this->createDiagnosis();

        dispatch_sync(new GenerateBrandDiagnosisJob($diagnosis->getKey()));

        $diagnosis->refresh();
        $this->assertSame(BrandDiagnosis::STATUS_COMPLETED, $diagnosis->status);
        $research = $diagnosis->stage_payloads['research'];
        $this->assertFalse($research['enabled']);
        $this->assertSame('failed', $research['reason']);
        $this->assertNotEmpty($research['errors']);
    }

    public function test_tavily_client_sends_expected_payload_and_normalizes_results(): void
    {
        config()->set('geoflow.brand_diagnosis.tavily.api_key', 'tvly-test');
        Http::fake([
            'api.tavily.com/*' => Http::response([
                'results' => [
                    ['title' => '测试品牌评测', 'url' => 'https://www.zol.com.cn/a/1.html', 'content' => '评测正文', 'score' => 0.91],
                    ['title' => '无效链接', 'url' => 'javascript:void(0)', 'content' => '', 'score' => 0.5],
                ],
            ], 200),
        ]);

        $results = (new TavilyBrandDiagnosisSearchClient(app(SafeOutboundHttpClient::class), app(HttpFactory::class)))->search('测试品牌 扫地机器人 评价', 6);

        $this->assertCount(1, $results);
        $this->assertSame('https://www.zol.com.cn/a/1.html', $results[0]['url']);
        $this->assertSame(0.91, $results[0]['score']);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), 'api.tavily.com/search')
                && $request['api_key'] === 'tvly-test'
                && $request['query'] === '测试品牌 扫地机器人 评价'
                && $request['max_results'] === 6
                && $request['search_depth'] === 'basic';
        });
    }

    public function test_tavily_client_throws_on_http_error(): void
    {
        config()->set('geoflow.brand_diagnosis.tavily.api_key', 'tvly-test');
        Http::fake(['api.tavily.com/*' => Http::response(['detail' => 'Unauthorized'], 401)]);

        $this->expectException(\RuntimeException::class);
        (new TavilyBrandDiagnosisSearchClient(app(SafeOutboundHttpClient::class), app(HttpFactory::class)))->search('测试', 3);
    }

    private function bindModelClient(): FakeBrandDiagnosisModelClient
    {
        $fake = new FakeBrandDiagnosisModelClient;
        $this->app->instance(BrandDiagnosisModelClient::class, $fake);

        return $fake;
    }

    private function createDiagnosis(): BrandDiagnosis
    {
        $admin = Admin::query()->firstOrCreate(
            ['username' => 'tavily_admin'],
            ['password' => 'secret-123', 'email' => 'tavily@example.com', 'display_name' => 'tavily', 'role' => 'super_admin', 'status' => 'active'],
        );

        $model = new AiModel;
        $model->forceFill([
            'owner_admin_id' => $admin->id,
            'access_scope' => AiModel::ACCESS_SCOPE_SYSTEM_ONLY,
            'name' => '测试模型',
            'version' => 'test',
            'api_key' => app(ApiKeyCrypto::class)->encrypt('test-key'),
            'model_id' => 'test-chat-model',
            'model_type' => 'chat',
            'api_url' => 'https://api.deepseek.com',
            'failover_priority' => 100,
            'daily_limit' => 0,
            'used_today' => 0,
            'total_used' => 0,
            'status' => 'active',
        ]);
        $model->save();

        return BrandDiagnosis::query()->create([
            'brand_name' => '测试品牌',
            'product_type' => '扫地机器人',
            'company_name' => '测试公司',
            'website' => 'https://example.com',
            'language' => 'zh-CN',
            'platforms' => [1, 2],
            'competitor_brands' => ['科沃斯'],
            'model_id' => $model->id,
            'status' => BrandDiagnosis::STATUS_PENDING,
        ]);
    }
}

class FakeBrandDiagnosisSearchClient implements BrandDiagnosisSearchClient
{
    /** @var list<string> */
    public array $queries = [];

    public function search(string $query, int $limit): array
    {
        $this->queries[] = $query;

        if (str_contains($query, 'site:')) {
            return [['title' => '测试品牌官网', 'url' => 'https://example.com/product', 'content' => '官网产品页', 'score' => 0.8]];
        }

        return [
            ['title' => '测试品牌使用体验', 'url' => 'https://zhihu.com/answer/1', 'content' => '真实用户评价，提到自动集尘。', 'score' => 0.95],
            ['title' => '测试品牌评测', 'url' => 'https://www.zol.com.cn/a/1.html', 'content' => '横评提到续航与噪音。', 'score' => 0.88],
            ['title' => '科沃斯与测试品牌对比', 'url' => 'https://www.xiaohongshu.com/p/1', 'content' => '对比笔记。', 'score' => 0.7],
        ];
    }
}
