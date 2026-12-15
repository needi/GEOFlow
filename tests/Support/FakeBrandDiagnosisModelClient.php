<?php

namespace Tests\Support;

use App\Models\AiModel;
use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisModelClient;

/** 返回四段固定阶段 JSON 的伪造模型客户端。 */
class FakeBrandDiagnosisModelClient implements BrandDiagnosisModelClient
{
    /** @var list<array{0:string,1:string}> */
    public array $calls = [];

    public function complete(AiModel $model, string $system, string $input, int $timeout): string
    {
        $this->calls[] = [$system, $input];
        $stage = count($this->calls);

        $payload = match ($stage) {
            1 => [
                'userProfile' => [
                    'brand' => '测试品牌',
                    'category' => '扫地机器人',
                    'profileDimensions' => [['key' => 'age_range', 'label' => '年龄分布', 'value' => 72]],
                    'groups' => [[
                        'highlight' => '自动集尘',
                        'userProfile' => '一二线城市年轻家庭',
                        'scenario' => '选购扫地机器人',
                        'questions' => ['扫地机器人推荐', '测试品牌怎么样', '自动集尘值得买吗', '千元扫地机对比', '扫地机器人避坑'],
                    ]],
                ],
                'infraEval' => [
                    'officialSite' => ['exists' => true, 'url' => 'https://example.com', 'score' => 82, 'summary' => '官网结构清晰'],
                    'selfMedia' => ['totalCount' => 12, 'platformBreakdown' => ['知乎' => 4], 'items' => [
                        ['platform' => '知乎', 'title' => '体验', 'url' => 'https://zhihu.com/x', 'source' => 'search'],
                    ]],
                    'authoritativeMedia' => ['totalCount' => 11, 'platformBreakdown' => ['ZOL' => 4], 'items' => [
                        ['platform' => 'ZOL', 'title' => '评测', 'url' => 'https://zol.com.cn/x', 'source' => 'search'],
                    ]],
                ],
                'competitors' => [
                    'competitors' => [
                        ['name' => '科沃斯', 'level' => '头部', 'geoScore' => 76, 'marketShare' => 22, 'threatLevel' => 'high', 'strengths' => ['渠道广'], 'weaknesses' => ['价格高'], 'productFeatures' => ['基站自清洁'], 'description' => '行业头部'],
                        ['name' => '石头科技', 'level' => '腰部', 'geoScore' => 71, 'marketShare' => 12, 'threatLevel' => 'medium', 'strengths' => ['算法强'], 'weaknesses' => ['均价高'], 'productFeatures' => ['激光导航'], 'description' => '技术型品牌'],
                    ],
                    'brandStrengths' => ['性价比'],
                    'brandWeaknesses' => ['品牌声量'],
                    'marketPosition' => '腰部挑战者',
                ],
            ],
            2 => [
                'shouluResults' => [[
                    'platformCode' => 2, 'platformName' => '豆包', 'totalQueries' => 15, 'mentioned' => 9, 'mentionRate' => 0.6,
                    'results' => [['question' => '扫地机器人推荐', 'mentioned' => true, 'snippet' => '提到测试品牌']],
                ]],
                'aiSearch' => [
                    'totalQuestions' => 15,
                    'platformResults' => ['2' => ['totalQueries' => 15, 'mentioned' => 9, 'mentionRate' => 0.6]],
                    'questionDetails' => [['question' => '扫地机器人推荐', 'highlight' => '自动集尘', 'platformMentions' => ['2' => ['mentioned' => true, 'snippet' => '提到测试品牌']]]],
                    'shouluTaskIds' => [],
                ],
                'geoEffect' => [
                    'overview' => ['scenarioCount' => 1, 'questionCount' => 15, 'mentionedCount' => 9, 'mentionRate' => 0.6],
                    'platformBreakdown' => [['platformCode' => 2, 'platformName' => '豆包', 'total' => 15, 'mentioned' => 9, 'rate' => 0.6]],
                    'platformPieData' => [['name' => '豆包', 'value' => 9]],
                    'competitorComparison' => [
                        'columns' => ['品牌', '豆包', '总计'],
                        'rows' => [['brand' => '测试品牌', '2' => 9, 'total' => 9], ['brand' => '科沃斯', '2' => 12, 'total' => 12]],
                    ],
                    'shouluTaskIds' => [],
                ],
            ],
            3 => [
                'sentiment' => [
                    'queryWords' => ['测试品牌质量', '测试品牌售后'],
                    'platformAnalysis' => ['2' => ['totalQueries' => 20, 'negativeCount' => 2, 'negativeRate' => 0.1]],
                    'negativeDetails' => [],
                    'riskLevel' => '低风险',
                    'trendDirection' => 'stable',
                    'sentimentDistribution' => ['positive' => 62, 'neutral' => 27, 'negative' => 11],
                    'keyDrivers' => ['positive' => ['评测口碑'], 'negative' => ['售后响应']],
                    'issues' => [['sentiment' => '负面', 'content' => '售后响应慢', 'source' => '知乎']],
                    'suggestions' => ['完善售后知识库'],
                    'summary' => ['totalNegative' => 2, 'overallNegativeRate' => 0.1, 'riskLevel' => '低风险', 'mainIssues' => ['售后响应'], 'trendDirection' => 'stable'],
                ],
            ],
            4 => [
                'overview' => ['score' => 78, 'overallLevel' => '良好', 'summary' => '整体表现良好，基建扎实但对比优势不足。', 'highlights' => ['内容覆盖广'], 'risks' => ['竞品对比弱']],
                'aivoScore' => [
                    'totalScore' => 78,
                    'level' => '良好',
                    'industryBenchmark' => 70,
                    'industryRankPercentile' => 68,
                    'dimensions' => [
                        ['code' => 'AI_SEARCH_VISIBILITY', 'name' => 'AI搜索可见度', 'score' => 80, 'weight' => 0.25, 'comment' => '提及率 60%'],
                        ['code' => 'INFRA_COMPLETENESS', 'name' => '基建完善度', 'score' => 82, 'weight' => 0.25, 'comment' => '官网与媒体齐备'],
                        ['code' => 'COMPETITIVE_ADVANTAGE', 'name' => '竞品对比优势', 'score' => 62, 'weight' => 0.25, 'comment' => '落后头部'],
                        ['code' => 'SENTIMENT_HEALTH', 'name' => '舆情健康度', 'score' => 88, 'weight' => 0.25, 'comment' => '负面 11%'],
                    ],
                    'commentary' => '搜索可见性尚可，竞品对比环节最需补强。',
                ],
                'suggestion' => [
                    'priorityActions' => [['priority' => 'high', 'title' => '补齐对比评测', 'description' => '发布与科沃斯的横向评测。', 'nextSteps' => ['产出评测稿'], 'category' => '内容建设', 'dimension' => 'visibility', 'impactLevel' => 'high', 'effortLevel' => 'quick_win', 'timeline' => '1-2周', 'expectedImprovement' => 5, 'relatedStages' => ['INFRA_EVAL']]],
                    'suggestions' => [],
                    'scoreProjection' => ['currentScore' => 78, 'projectedScore' => 85, 'dimensionProjections' => []],
                    'roadmap' => [['phase' => 'P1', 'title' => '即时行动', 'timeline' => '1-2周', 'items' => ['产出对比评测']]],
                    'quickWins' => [],
                    'dimensionSummary' => [['code' => 'AI_SEARCH_VISIBILITY', 'name' => 'AI搜索可见度', 'summary' => '有提升空间']],
                    'summary' => '先补对比内容，再扩平台分发。',
                ],
            ],
        };

        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
