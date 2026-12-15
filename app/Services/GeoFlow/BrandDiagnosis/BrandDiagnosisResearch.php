<?php

namespace App\Services\GeoFlow\BrandDiagnosis;

use App\Models\BrandDiagnosis;
use Throwable;

/**
 * 品牌诊断的外部调研：用 Tavily 实时搜索采集真实网页，作为四阶段模型的事实依据。
 *
 * 采集结果会：
 *   1. 以「搜索参考」形式拼进阶段 1/2/3 的提示词（模型只允许引用其中的事实与 URL）；
 *   2. 写入 stage_payloads.research 便于追溯；
 *   3. 取前 N 条放进报告 meta.research，在报告页脚展示「调研来源」。
 *
 * 未配置 key 或搜索失败时不阻塞报告生成，只降级为纯模型推理，并在报告里标注。
 */
final class BrandDiagnosisResearch
{
    private const SELF_MEDIA_HOSTS = [
        'zhihu.com', 'xiaohongshu.com', 'bilibili.com', 'douyin.com', 'baijiahao.baidu.com',
        'toutiao.com', 'weibo.com', 'mp.weixin.qq.com', '163.com', 'sohu.com', 'jianshu.com',
    ];

    private const AUTH_MEDIA_HOSTS = [
        'zol.com.cn', 'pconline.com.cn', 'it168.com', 'sina.com.cn', 'tech.sina.com.cn',
        'qq.com', 'mydrivers.com', 'yesky.com', 'donews.com', 'iresearch.com.cn',
        'cnbeta.com', 'ithome.com', 'rtings.com',
    ];

    public function __construct(private readonly BrandDiagnosisSearchClient $client) {}

    /** @return array{enabled:bool,reason?:string,queries:list<string>,sources:list<array<string,mixed>>,counts:array<string,int>,formatted:string,fetched_at:?string,errors:list<string>} */
    public function collect(BrandDiagnosis $diagnosis): array
    {
        $key = trim((string) config('geoflow.brand_diagnosis.tavily.api_key'));
        if ($key === '') {
            return $this->empty('not_configured');
        }

        $limit = max(1, min(10, (int) config('geoflow.brand_diagnosis.tavily.max_results', 6)));
        $maxQueries = max(1, min(12, (int) config('geoflow.brand_diagnosis.tavily.max_queries', 8)));
        $budget = max(10, (int) config('geoflow.brand_diagnosis.tavily.budget_seconds', 45));

        $queries = array_slice($this->queries($diagnosis), 0, $maxQueries);
        $sources = [];
        $errors = [];
        $deadline = microtime(true) + $budget;

        foreach ($queries as $query) {
            if (microtime(true) >= $deadline) {
                $errors[] = '搜索预算用尽，后续查询已跳过';
                break;
            }

            try {
                $results = $this->client->search($query, $limit);
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();

                continue;
            }

            foreach ($results as $result) {
                $url = (string) ($result['url'] ?? '');
                if ($url === '' || isset($sources[$url])) {
                    continue;
                }

                $sources[$url] = [
                    'title' => mb_substr((string) ($result['title'] ?? ''), 0, 120),
                    'url' => $url,
                    'content' => mb_substr(trim((string) ($result['content'] ?? '')), 0, 320),
                    'score' => round((float) ($result['score'] ?? 0), 3),
                    'bucket' => $this->bucket($url, $query, $diagnosis),
                    'query' => $query,
                ];
            }
        }

        $sources = array_values($sources);
        usort($sources, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        if ($sources === [] && $errors !== []) {
            return $this->empty('failed', $errors, $queries);
        }

        $counts = ['official' => 0, 'self' => 0, 'authoritative' => 0, 'competitor' => 0, 'other' => 0];
        foreach ($sources as $source) {
            $counts[$source['bucket']] = ($counts[$source['bucket']] ?? 0) + 1;
        }

        return [
            'enabled' => true,
            'queries' => $queries,
            'sources' => $sources,
            'counts' => $counts,
            'formatted' => $this->format($sources, $counts),
            'fetched_at' => now()->toIso8601String(),
            'errors' => $errors,
        ];
    }

    /** @return list<string> */
    private function queries(BrandDiagnosis $diagnosis): array
    {
        $brand = trim((string) $diagnosis->brand_name);
        $product = trim((string) $diagnosis->product_type);
        $queries = [
            "{$brand} {$product} 怎么样 真实评价",
            "{$brand} {$product} 官网",
            "{$brand} 知乎 小红书 B站 测评",
            "{$brand} 评测 中关村在线 太平洋电脑",
            "{$brand} 投诉 售后 质量问题",
        ];

        if (is_string($diagnosis->website) && $diagnosis->website !== '') {
            $host = parse_url($diagnosis->website, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $queries[] = "site:{$host} {$brand} {$product}";
            }
        }

        foreach (array_slice((array) $diagnosis->competitor_brands, 0, 3) as $competitor) {
            $name = trim((string) $competitor);
            if ($name !== '') {
                $queries[] = "{$name} {$product} 评价 价格";
            }
        }

        $queries[] = "{$product} 品牌排行榜 2026";

        return array_values(array_unique($queries));
    }

    private function bucket(string $url, string $query, BrandDiagnosis $diagnosis): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if (is_string($diagnosis->website) && $diagnosis->website !== '') {
            $own = strtolower((string) parse_url($diagnosis->website, PHP_URL_HOST));
            if ($own !== '' && ($host === $own || str_ends_with($host, '.'.$own))) {
                return 'official';
            }
        }

        foreach (array_slice((array) $diagnosis->competitor_brands, 0, 3) as $competitor) {
            $name = trim((string) $competitor);
            if ($name !== '' && mb_stripos($query, $name) !== false) {
                return 'competitor';
            }
        }

        foreach (self::AUTH_MEDIA_HOSTS as $candidate) {
            if ($host === $candidate || str_ends_with($host, '.'.$candidate)) {
                return 'authoritative';
            }
        }

        foreach (self::SELF_MEDIA_HOSTS as $candidate) {
            if ($host === $candidate || str_ends_with($host, '.'.$candidate)) {
                return 'self';
            }
        }

        return 'other';
    }

    /** @param list<array<string,mixed>> $sources
     *  @param array<string,int> $counts
     */
    private function format(array $sources, array $counts): string
    {
        $lines = [sprintf(
            '【Tavily 实时搜索参考 · %d 条 · 官网 %d / 自媒体 %d / 权威媒体 %d / 竞品 %d · 采集于 %s】',
            count($sources),
            $counts['official'] ?? 0,
            $counts['self'] ?? 0,
            $counts['authoritative'] ?? 0,
            $counts['competitor'] ?? 0,
            now()->format('Y-m-d H:i'),
        )];
        $lines[] = '引用规则：真实来源只能引用下列标题和 URL；搜索参考未覆盖的信息不得编造成真实媒体报道、数字或舆情事件。未列出的媒体来源若要提及，必须明确标记为虚拟分析，并将 url 设为 null。';

        $budget = 6000;
        foreach (array_slice($sources, 0, 40) as $index => $source) {
            $block = sprintf(
                "#%d [%s] %s\nURL: %s\n摘要: %s",
                $index + 1,
                $this->bucketLabel((string) $source['bucket']),
                $source['title'] !== '' ? $source['title'] : '(无标题)',
                $source['url'],
                $source['content'] !== '' ? $source['content'] : '(无摘要)',
            );
            if (mb_strlen($block) > $budget) {
                $lines[] = '（其余搜索结果已省略）';
                break;
            }
            $budget -= mb_strlen($block);
            $lines[] = $block;
        }

        return implode("\n", $lines);
    }

    private function bucketLabel(string $bucket): string
    {
        return match ($bucket) {
            'official' => '官网',
            'self' => '自媒体',
            'authoritative' => '权威媒体',
            'competitor' => '竞品',
            default => '其他',
        };
    }

    /** @param list<string> $errors
     *  @param list<string> $queries
     *  @return array{enabled:bool,reason:string,queries:list<string>,sources:list<array<string,mixed>>,counts:array<string,int>,formatted:string,fetched_at:?string,errors:list<string>}
     */
    private function empty(string $reason, array $errors = [], array $queries = []): array
    {
        return [
            'enabled' => false,
            'reason' => $reason,
            'queries' => $queries,
            'sources' => [],
            'counts' => [],
            'formatted' => '',
            'fetched_at' => null,
            'errors' => $errors,
        ];
    }
}
