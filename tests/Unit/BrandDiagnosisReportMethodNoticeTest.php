<?php

namespace Tests\Unit;

use App\Models\BrandDiagnosis;
use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisPrompts;
use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisReportRenderer;
use Tests\TestCase;

class BrandDiagnosisReportMethodNoticeTest extends TestCase
{
    public function test_without_search_prompts_for_empty_unverified_media_and_sentiment(): void
    {
        $diagnosis = new BrandDiagnosis([
            'brand_name' => '示例品牌',
            'product_type' => '示例产品',
            'platforms' => [1, 2, 3],
        ]);

        [, $stageOneUser] = BrandDiagnosisPrompts::stageOne($diagnosis);
        [, $stageTwoUser] = BrandDiagnosisPrompts::stageTwo($diagnosis, []);
        [, $stageThreeUser] = BrandDiagnosisPrompts::stageThree($diagnosis);

        $this->assertStringContainsString('selfMedia 和 authoritativeMedia 必须返回空 items、totalCount=0', $stageOneUser);
        $this->assertStringContainsString('不得编造标题、URL、媒体报道或具体舆情事件', $stageOneUser);
        $this->assertStringContainsString('模型模拟估算', $stageTwoUser);
        $this->assertStringContainsString('negativeDetails 与 issues 返回空数组', $stageThreeUser);
    }

    public function test_report_warns_that_platform_mentions_are_model_estimates_without_research(): void
    {
        $diagnosis = new BrandDiagnosis([
            'brand_name' => '示例品牌',
            'product_type' => '示例产品',
            'language' => 'zh-CN',
            'status' => BrandDiagnosis::STATUS_COMPLETED,
            'report' => [
                'brand' => '示例品牌',
                'category' => '示例产品',
                'meta' => ['research' => ['enabled' => false]],
                'stages' => [
                    'INFRA_EVAL' => [
                        'selfMedia' => ['totalCount' => 8, 'platformBreakdown' => ['知乎' => 8], 'items' => [['title' => '模型虚构报道', 'url' => 'https://invalid.test/fake']]],
                        'authoritativeMedia' => ['totalCount' => 3, 'platformBreakdown' => ['ZOL' => 3], 'items' => [['title' => '虚构评测', 'url' => 'https://invalid.test/review']]],
                    ],
                    'SENTIMENT' => [
                        'negativeDetails' => [['query' => '虚构负面事件']],
                        'issues' => [['content' => '虚构投诉']],
                        'keyDrivers' => ['negative' => ['虚构来源'], 'positive' => ['其他']],
                    ],
                ],
            ],
        ]);

        $html = (new BrandDiagnosisReportRenderer)->render($diagnosis);

        $this->assertStringContainsString('平台提及情况为模型模拟估算，不代表对各平台进行了实时实测。', $html);
        $this->assertStringContainsString('本次未启用 Tavily 实时搜索', $html);
        $json = (string) preg_match('~<script id="report-data" type="application/json">(.*?)</script>~s', $html, $matches);
        $payload = json_decode($matches[1] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $payload['stages']['INFRA_EVAL']['selfMedia']['items']);
        $this->assertSame(0, $payload['stages']['INFRA_EVAL']['selfMedia']['totalCount']);
        $this->assertSame([], $payload['stages']['INFRA_EVAL']['authoritativeMedia']['items']);
        $this->assertSame([], $payload['stages']['SENTIMENT']['negativeDetails']);
        $this->assertSame([], $payload['stages']['SENTIMENT']['issues']);
        $this->assertSame([], $payload['stages']['SENTIMENT']['keyDrivers']['negative']);
        $this->assertTrue($payload['meta']['research']['unverifiedMediaHidden']);
    }

    public function test_profile_dimension_labels_wrap_without_overlapping_bars(): void
    {
        $template = file_get_contents(resource_path('geo-diagnosis/report.html'));

        $this->assertStringContainsString('.stage-up__dim-item { display: grid;', $template);
        $this->assertStringContainsString('grid-template-columns: minmax(104px, 138px) minmax(0, 1fr) 28px;', $template);
        $this->assertStringContainsString('.stage-up__dim-label { min-width: 0;', $template);
        $this->assertStringContainsString('white-space: normal;', $template);
    }

    public function test_report_has_link_back_to_geoflow_admin_home(): void
    {
        $template = file_get_contents(resource_path('geo-diagnosis/report.html'));

        $this->assertStringContainsString('href="/geo_admin/report-entry"', $template);
        $this->assertStringContainsString('返回 Geoflow 后台首页', $template);
    }

    public function test_report_says_tavily_is_reference_not_live_platform_measurement(): void
    {
        $diagnosis = new BrandDiagnosis([
            'brand_name' => '示例品牌',
            'product_type' => '示例产品',
            'language' => 'zh-CN',
            'status' => BrandDiagnosis::STATUS_COMPLETED,
            'report' => [
                'brand' => '示例品牌',
                'category' => '示例产品',
                'meta' => ['research' => ['enabled' => true]],
                'stages' => [
                    'INFRA_EVAL' => [
                        'selfMedia' => ['totalCount' => 8, 'platformBreakdown' => ['知乎' => 8], 'items' => [['title' => '模型虚构报道', 'url' => 'https://invalid.test/fake']]],
                        'authoritativeMedia' => ['totalCount' => 3, 'platformBreakdown' => ['ZOL' => 3], 'items' => [['title' => '虚构评测', 'url' => 'https://invalid.test/review']]],
                    ],
                    'SENTIMENT' => [
                        'negativeDetails' => [['query' => '虚构负面事件']],
                        'issues' => [['content' => '虚构投诉']],
                        'keyDrivers' => ['negative' => ['虚构来源'], 'positive' => ['其他']],
                    ],
                ],
            ],
        ]);

        $html = (new BrandDiagnosisReportRenderer)->render($diagnosis);

        $this->assertStringContainsString('平台提及情况为模型模拟估算，不代表对各平台进行了实时实测。', $html);
        $this->assertStringContainsString('本次使用 Tavily 搜索采集公开网页作为参考', $html);
        $this->assertStringNotContainsString('本次未启用 Tavily 实时搜索', $html);
    }
}
