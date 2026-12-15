<?php

namespace App\Services\GeoFlow\BrandDiagnosis;

use App\Models\BrandDiagnosis;

/**
 * 品牌诊断阶段提示词。
 *
 * 结构与评分锚定规则来自 geo-diag-report 技能 v4.0（prompts.md），
 * 在 PHP 内联执行以支持后台任务与单元测试。
 */
final class BrandDiagnosisPrompts
{
    /** @return array{0:string,1:string} [system, user] */
    public static function stageOne(BrandDiagnosis $diagnosis, string $searchReference = ''): array
    {
        $system = <<<'PROMPT'
你是品牌GEO诊断专家，擅长用户画像分析、互联网基建评估与竞品对标。本阶段需一次性输出三个完整模块的JSON数据。

输出规则：
1. 严格JSON输出，无解释文字/markdown标记
2. key用英文snake_case
3. userProfile部分：
   - 最多3个产品亮点，每个独立成组
   - 每场景恰好5个示例问题
   - 问题可含品牌词/公司名/产品型号，简洁模拟真实搜索意图
   - profileDimensions: 3-5个画像维度，每维度含key(英文)/label(中文)/value(0-100整数)
4. infraEval部分：
   - officialSite: score为0-100整数，官网不存在时url=null/exists=false
   - officialSite: logo_url/banner_url必须为图片文件直链(.png/.jpg/.webp/.svg结尾)，不确定时返回null
   - selfMedia: 无实时搜索参考时 items=[]、totalCount=0，不得生成虚构标题/链接/报道或用 source:"virtual" 伪装为真实报道
   - authoritativeMedia: 无实时搜索参考时 items=[]、totalCount=0，不得生成虚构媒体报道
   - 有实时搜索参考时媒体条目必须能映射到参考中的标题和 URL；搜索结果不足时按实际条数输出，禁止凑数
   - platformBreakdown 只统计实际引用的真实搜索来源；无来源时返回空对象
5. competitors部分：
   - 最多5个竞品，按市场影响力降序，优先同价位区间
   - level: 头部/腰部/长尾，表示竞品市场地位
   - geoScore/marketShare为0-100整数
   - threatLevel: high/medium/low
   - strengths 2-4个 | weaknesses 2-3个 | productFeatures 2-4个
   - website: 竞品官网URL，不确定时返回null
   - brandStrengths/brandWeaknesses 各2-3条，marketPosition 一句话
PROMPT;

        $user = self::brandLine($diagnosis)."\n\n".($searchReference !== '' ? "搜索参考（真实检索结果，优先采用其中的事实）：\n{$searchReference}\n\n" : "当前没有启用实时网页搜索。媒体报道、提及率、舆情分布等都属于模型推演或估算，不能伪装成已检索/实测事实。selfMedia 和 authoritativeMedia 必须返回空 items、totalCount=0、platformBreakdown={}；不得编造标题、URL、媒体报道或具体舆情事件。\n\n")
            .<<<'PROMPT'
请输出以下 JSON（不要代码块）：
{
  "userProfile": {
    "brand": "<品牌名称>", "category": "<产品类型>",
    "profileDimensions": [{"key":"age_range","label":"年龄分布","value":75}],
    "groups": [{"highlight":"<产品亮点>","userProfile":"<用户画像>","scenario":"<AI搜索场景>","questions":["q1","q2","q3","q4","q5"]}]
  },
  "infraEval": {
    "officialSite": {"exists":true,"url":"<官网URL或null>","score":85,"summary":"<评估摘要>","logo_url":null,"banner_url":null},
    "selfMedia": {"totalCount":12,"platformBreakdown":{"知乎":3},"items":[{"platform":"知乎","title":"<标题>","url":"<链接>","source":"search|virtual"}]},
    "authoritativeMedia": {"totalCount":10,"platformBreakdown":{"ZOL":3},"items":[{"platform":"ZOL","title":"<标题>","url":"<链接>","source":"search|virtual"}]}
  },
  "competitors": {
    "competitors": [{"name":"<竞品名>","level":"头部|腰部|长尾","category":"<品类>","geoScore":75,"marketShare":15,"threatLevel":"high|medium|low","strengths":["<优势>"],"weaknesses":["<劣势>"],"productFeatures":["<特点>"],"description":"<简述>","website":null}],
    "brandStrengths": ["<本品牌优势>"], "brandWeaknesses": ["<本品牌劣势>"], "marketPosition": "<市场定位>"
  }
}
PROMPT;

        return [$system, $user];
    }

    /** @return array{0:string,1:string} */
    public static function stageTwo(BrandDiagnosis $diagnosis, array $stageOne, string $searchReference = ''): array
    {
        $system = <<<'PROMPT'
你是品牌GEO诊断专家，模拟AI搜索平台回答并评估品牌提及情况。输出一份紧凑 JSON。

输出规则：
1. 严格 JSON，无解释文字、无 markdown 代码块
2. platformCode：1-DeepSeek,2-豆包,3-元宝,4-千问,5-文心一言,6-纳米搜索,7-Kimi,8-智谱清言
3. 提及率参考：头部品牌(市占率>15%) 55-80% | 腰部(5-15%) 30-55% | 长尾(<5%) 8-30%；不同平台自然波动 ±8%
4. 未提及时 snippet=null、mentioned=false
5. 篇幅硬限制：只输出 aiSearch 与 geoEffect 两个 key；questionDetails 最多 6 条；snippet 每条 ≤30 字；不要输出 results 明细、不要重复长问题文本；整个 JSON ≤3500 字符
PROMPT;

        $groups = (array) ($stageOne['userProfile']['groups'] ?? []);
        $questions = [];
        $highlights = [];
        foreach ($groups as $group) {
            if (is_array($group)) {
                if (isset($group['highlight'])) {
                    $highlights[] = (string) $group['highlight'];
                }
                foreach ((array) ($group['questions'] ?? []) as $question) {
                    $questions[] = (string) $question;
                }
            }
        }
        $questions = array_slice(array_values(array_unique($questions)), 0, 8);
        $competitors = array_map(
            static fn (array $c): string => (string) ($c['name'] ?? ''),
            array_slice((array) ($stageOne['competitors']['competitors'] ?? []), 0, 3),
        );

        $platforms = self::platformsLine($diagnosis);

        $user = self::brandLine($diagnosis)
            ."\n".$platforms
            ."\n数据口径：未连接各平台真实搜索接口，本阶段的提及率、平台分布及明细均为模型模拟估算，禁止写成实时实测结果。"
            ."\n产品亮点：" . ($highlights === [] ? '（无）' : implode('、', array_slice(array_unique($highlights), 0, 3)))
            ."\n竞品：" . ($competitors === [] ? '（无）' : implode('、', array_filter($competitors)))
            ."\n问题清单（共 " . count($questions) . " 条）：\n- " . implode("\n- ", $questions)
            ."\n".($searchReference !== '' ? "搜索参考：\n{$searchReference}\n" : '')
            .<<<'PROMPT'

请输出以下 JSON（不要代码块）：
{
  "aiSearch": {
    "totalQuestions": 8,
    "platformResults": {"2":{"totalQueries":8,"mentioned":5,"mentionRate":0.63}},
    "questionDetails": [{"question":"<问题>","highlight":"<亮点>","platformMentions":{"2":{"mentioned":true,"snippet":"<≤30字或null>"}}}],
    "shouluTaskIds": []
  },
  "geoEffect": {
    "overview": {"scenarioCount":2,"questionCount":8,"mentionedCount":5,"mentionRate":0.63},
    "platformBreakdown": [{"platformCode":2,"platformName":"豆包","total":8,"mentioned":5,"rate":0.63}],
    "platformPieData": [{"name":"豆包","value":5}],
    "competitorComparison": {"columns":["品牌","豆包","千问","元宝","总计"],"rows":[{"brand":"<品牌>","2":5,"4":4,"3":3,"total":12}]},
    "shouluTaskIds": []
  }
}
PROMPT;

        return [$system, $user];
    }

    public static function stageThree(BrandDiagnosis $diagnosis, string $searchReference = ''): array
    {
        $system = <<<'PROMPT'
你是品牌GEO诊断专家兼舆情分析专家，擅长设计触发AI暴露品牌负面信息的问题，并全面分析品牌舆情风险。本阶段需一次性输出完整的舆情分析JSON数据。

输出规则：
1. 严格JSON输出，无解释文字/markdown标记
2. key用英文snake_case
3. queryWords部分：最多20个询问词，围绕品牌和产品词，包含中性甚至略带质疑的问题
4. 舆情分析部分：
   - platformAnalysis的key用平台编码字符串
   - negativeDetails仅记录有负面条目
   - riskLevel: 低风险/中风险/高风险
   - sentimentDistribution: 正面/中性/负面分布(0-100整数百分比，三值合计必须=100)
   - keyDrivers: 正面/负面口碑来源
   - suggestions: 2-5条应对建议
   - trendDirection: up/stable/down
5. 不确定的负面信息不要编造具体事件，只描述品类常见风险
6. 若提供了搜索参考：负面问题与 issues 必须来自参考中的真实内容；参考未提到的不要虚构具体事件
PROMPT;

        $user = self::brandLine($diagnosis)."\n\n".($searchReference !== '' ? "搜索参考（真实检索结果，优先采用其中的事实）：\n{$searchReference}\n\n" : "当前没有启用实时网页搜索。不要生成虚构的负面事件、舆情明细或信息来源；negativeDetails 与 issues 返回空数组，keyDrivers 的 negative 为空。仅按品类常见风险给出建议，并明确数据不足。\n\n")
            .<<<'PROMPT'
请输出完整舆情 JSON（不要代码块）：
{
  "sentiment": {
    "queryWords": ["<询问词>"],
    "platformAnalysis": {"2":{"totalQueries":20,"negativeCount":3,"negativeRate":0.15}},
    "negativeDetails": [{"query":"<词>","platformCode":3,"platformName":"元宝","hasNegative":true,"snippet":"<摘要>"}],
    "riskLevel": "低风险",
    "trendDirection": "stable",
    "sentimentDistribution": {"positive":60,"neutral":25,"negative":15},
    "keyDrivers": {"positive":["<来源>"],"negative":["<来源>"]},
    "issues": [{"sentiment":"负面","content":"<问题>","source":"<平台>"}],
    "suggestions": ["<建议>"],
    "summary": {"totalNegative":15,"overallNegativeRate":0.15,"riskLevel":"低风险","mainIssues":["<问题>"],"trendDirection":"stable"}
  }
}
PROMPT;

        return [$system, $user];
    }

    /** @return array{0:string,1:string} */
    public static function stageFour(BrandDiagnosis $diagnosis, array $stageOne, array $stageTwo, array $stageThree): array
    {
        $system = <<<'PROMPT'
你是品牌GEO诊断报告综合分析专家，擅长将多维度数据提炼为专业摘要、量化品牌AI可见性评分、制定GEO优化策略。本阶段需一次性输出三个完整模块的JSON数据。

输出规则：
1. 严格JSON输出，无解释文字/markdown标记
2. overview：score为整数0-100（与AIVO totalScore一致）；overallLevel: 优秀/良好/一般/较差；highlights与risks各2-5条；summary 100-300字
3. aivoScore：totalScore=各维度score*weight之和；四维度代码固定 AI_SEARCH_VISIBILITY / INFRA_COMPLETENESS / COMPETITIVE_ADVANTAGE / SENTIMENT_HEALTH；每维度score 0-100整数，comment含具体数据；commentary 200字以内
4. 评分锚定（必须落在区间内，仅允许±5分微调）：
   - AI搜索可见度: mentionRate>=0.7->80-95 | >=0.5->65-79 | >=0.3->45-64 | <0.3->20-44 | 无数据->40
   - 基建完善度: 官网+自媒体>=10+权威>=10->80-95 | 官网+各>=5->60-79 | 官网内容少->40-59 | 无官网->15-39
   - 竞品对比: 提及率>竞品均->75-95 | >=70%->55-74 | <70%->25-54 | 无数据->50
   - 舆情健康: negative<0.1->85-100 | <0.2->70-84 | <0.35->50-69 | >=0.35->20-49 | 无数据->70
5. suggestion：priorityActions 3-5条（priority/title/description/nextSteps/category/dimension/impactLevel/effortLevel/timeline/expectedImprovement/relatedStages）；suggestions按priority降序；expectedImprovement为整数且单条<=8；projectedScore<=currentScore+30；roadmap含P1/P2/P3；quickWins为quick_win+high条目
6. description必须引用具体数据，不得承诺排名或收录结果
PROMPT;

        $user = self::brandLine($diagnosis)."\n\n前序数据：\n".self::json([
            'userProfile' => [
                'groups' => array_map(static fn (array $g): array => [
                    'highlight' => $g['highlight'] ?? '', 'scenario' => $g['scenario'] ?? '',
                    'questions' => array_slice((array) ($g['questions'] ?? []), 0, 5),
                ], (array) ($stageOne['userProfile']['groups'] ?? [])),
            ],
            'infraEval' => [
                'officialSite' => [
                    'exists' => $stageOne['infraEval']['officialSite']['exists'] ?? null,
                    'score' => $stageOne['infraEval']['officialSite']['score'] ?? null,
                ],
                'selfMediaTotal' => $stageOne['infraEval']['selfMedia']['totalCount'] ?? count((array) ($stageOne['infraEval']['selfMedia']['items'] ?? [])),
                'authoritativeTotal' => $stageOne['infraEval']['authoritativeMedia']['totalCount'] ?? count((array) ($stageOne['infraEval']['authoritativeMedia']['items'] ?? [])),
            ],
            'competitor' => [
                'competitors' => array_map(static fn (array $c): array => [
                    'name' => $c['name'] ?? '', 'level' => $c['level'] ?? '', 'geoScore' => $c['geoScore'] ?? null,
                ], (array) ($stageOne['competitors']['competitors'] ?? [])),
                'brandStrengths' => $stageOne['competitors']['brandStrengths'] ?? [],
                'brandWeaknesses' => $stageOne['competitors']['brandWeaknesses'] ?? [],
            ],
            'aiSearch' => [
                'totalQuestions' => $stageTwo['aiSearch']['totalQuestions'] ?? null,
                'platformResults' => $stageTwo['aiSearch']['platformResults'] ?? [],
            ],
            'geoEffect' => [
                'overview' => $stageTwo['geoEffect']['overview'] ?? [],
                'competitorComparison' => [
                    'columns' => $stageTwo['geoEffect']['competitorComparison']['columns'] ?? [],
                    'rows' => $stageTwo['geoEffect']['competitorComparison']['rows'] ?? [],
                ],
            ],
            'sentiment' => [
                'riskLevel' => $stageThree['sentiment']['riskLevel'] ?? null,
                'sentimentDistribution' => $stageThree['sentiment']['sentimentDistribution'] ?? [],
                'summary' => $stageThree['sentiment']['summary'] ?? [],
                'issues' => array_slice((array) ($stageThree['sentiment']['issues'] ?? []), 0, 5),
            ],
        ])."\n\n"
            .<<<'PROMPT'
请输出以下 JSON（不要代码块）：
{
  "overview": {"score":78,"overallLevel":"良好","summary":"<100-300字>","highlights":["<优势>"],"risks":["<风险>"]},
  "aivoScore": {
    "totalScore":78,"level":"良好","industryBenchmark":65,"industryRankPercentile":72,
    "dimensions":[{"code":"AI_SEARCH_VISIBILITY","name":"AI搜索可见度","score":82,"weight":0.25,"comment":"<含数据评语>"},
      {"code":"INFRA_COMPLETENESS","name":"基建完善度","score":75,"weight":0.25,"comment":"<评语>"},
      {"code":"COMPETITIVE_ADVANTAGE","name":"竞品对比优势","score":65,"weight":0.25,"comment":"<评语>"},
      {"code":"SENTIMENT_HEALTH","name":"舆情健康度","score":90,"weight":0.25,"comment":"<评语>"}],
    "commentary":"<200字以内>"
  },
  "suggestion": {
    "priorityActions":[{"priority":"high","title":"<标题>","description":"<描述>","nextSteps":["<步骤>"],"category":"内容建设","dimension":"visibility","impactLevel":"high","effortLevel":"quick_win","timeline":"1-2周","expectedImprovement":5,"relatedStages":["INFRA_EVAL"]}],
    "suggestions":[{"category":"内容建设","priority":"high","dimension":"visibility","impactLevel":"high","effortLevel":"quick_win","title":"<标题>","description":"<描述>","nextSteps":["<步骤>"],"expectedImprovement":5,"timeline":"1-2周","relatedStages":["INFRA_EVAL"]}],
    "scoreProjection":{"currentScore":45,"projectedScore":72,"dimensionProjections":[{"dimension":"visibility","current":40,"projected":70}]},
    "roadmap":[{"phase":"P1","title":"即时行动","timeline":"1-2周","items":["<行动>"]},
      {"phase":"P2","title":"短期优化","timeline":"1-3月","items":["<行动>"]},
      {"phase":"P3","title":"长期战略","timeline":"3-6月","items":["<行动>"]}],
    "quickWins":[{"priority":"high","dimension":"visibility","impactLevel":"high","effortLevel":"quick_win","title":"<标题>","description":"<描述>","nextSteps":["<步骤>"],"timeline":"1-2周","expectedImprovement":3}],
    "dimensionSummary":[{"code":"AI_SEARCH_VISIBILITY","name":"AI搜索可见度","summary":"<评语>"}],
    "summary":"<300字以内>"
  }
}
PROMPT;

        return [$system, $user];
    }

    /** 阶段1输出的轻量校验，缺失关键模块时视为失败。 */
    public static function assertStageOne(array $payload): void
    {
        foreach (['userProfile', 'infraEval', 'competitors'] as $key) {
            if (! is_array($payload[$key] ?? null)) {
                throw new \InvalidArgumentException('阶段1输出缺少 '.$key);
            }
        }
        if (! is_array($payload['userProfile']['groups'] ?? null) || $payload['userProfile']['groups'] === []) {
            throw new \InvalidArgumentException('阶段1输出缺少用户画像分组');
        }
    }

    public static function assertStageTwo(array $payload): void
    {
        foreach (['aiSearch', 'geoEffect'] as $key) {
            if (! is_array($payload[$key] ?? null)) {
                throw new \InvalidArgumentException('阶段2输出缺少 '.$key);
            }
        }
    }

    public static function assertStageThree(array $payload): void
    {
        if (! is_array($payload['sentiment'] ?? null)) {
            throw new \InvalidArgumentException('阶段3输出缺少 sentiment');
        }
    }

    public static function assertStageFour(array $payload): void
    {
        foreach (['overview', 'aivoScore', 'suggestion'] as $key) {
            if (! is_array($payload[$key] ?? null)) {
                throw new \InvalidArgumentException('阶段4输出缺少 '.$key);
            }
        }
    }

    private static function platformsLine(BrandDiagnosis $diagnosis): string
    {
        $names = [
            1 => 'DeepSeek', 2 => '豆包', 3 => '元宝', 4 => '千问',
            5 => '文心一言', 6 => '纳米搜索', 7 => 'Kimi', 8 => '智谱清言',
        ];
        $selected = array_map(
            static fn ($code): string => $names[(int) $code] ?? (string) $code,
            (array) ($diagnosis->platforms ?? []),
        );

        return '目标平台：'.($selected === [] ? '豆包、DeepSeek、千问' : implode('、', $selected));
    }

    private static function brandLine(BrandDiagnosis $diagnosis): string
    {
        $parts = array_filter([
            $diagnosis->brand_name,
            $diagnosis->product_type,
            $diagnosis->company_name,
            $diagnosis->website,
        ], static fn ($value): bool => is_string($value) && $value !== '');

        return '品牌信息：'.implode(' | ', $parts)
            ."\n输出语言：".($diagnosis->language === 'en' ? 'English' : '简体中文');
    }

    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
