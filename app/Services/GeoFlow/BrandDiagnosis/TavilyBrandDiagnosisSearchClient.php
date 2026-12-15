<?php

namespace App\Services\GeoFlow\BrandDiagnosis;

use App\Services\Outbound\SafeOutboundHttpClient;
use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;

/**
 * Tavily Search API 客户端（https://api.tavily.com/search）。
 *
 * key 从 config('geoflow.brand_diagnosis.tavily.api_key') 读取，
 * 对应 env GEOFLOW_TAVILY_API_KEY；缺失时直接抛异常，由调研层降级。
 */
final class TavilyBrandDiagnosisSearchClient implements BrandDiagnosisSearchClient
{
    public function __construct(
        private readonly SafeOutboundHttpClient $http,
        private readonly HttpFactory $httpFactory,
    ) {}

    public function search(string $query, int $limit): array
    {
        $key = trim((string) config('geoflow.brand_diagnosis.tavily.api_key'));
        if ($key === '') {
            throw new RuntimeException('Tavily API key 未配置（GEOFLOW_TAVILY_API_KEY）');
        }

        $endpoint = (string) config('geoflow.brand_diagnosis.tavily.endpoint', 'https://api.tavily.com/search');
        $timeout = max(5, (int) config('geoflow.brand_diagnosis.tavily.timeout', 25));

        $request = $this->httpFactory->timeout($timeout)->acceptJson()->asJson();
        $response = $this->http->post($request, $endpoint, [
            'api_key' => $key,
            'query' => $query,
            'search_depth' => (string) config('geoflow.brand_diagnosis.tavily.search_depth', 'basic'),
            'topic' => 'general',
            'include_answer' => false,
            'include_raw_content' => false,
            'max_results' => max(1, min(10, $limit)),
        ], 256 * 1024);

        if ($response->failed()) {
            throw new RuntimeException(sprintf(
                'Tavily 搜索失败：HTTP %d %s',
                $response->status(),
                mb_substr((string) $response->body(), 0, 200),
            ));
        }

        $results = $response->json('results');
        if (! is_array($results)) {
            return [];
        }

        $normalized = [];
        foreach ($results as $item) {
            if (! is_array($item)) {
                continue;
            }
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '' || ! preg_match('#^https?://#i', $url)) {
                continue;
            }
            $normalized[] = [
                'title' => trim((string) ($item['title'] ?? $url)),
                'url' => $url,
                'content' => trim((string) ($item['content'] ?? '')),
                'score' => (float) ($item['score'] ?? 0),
            ];
        }

        return $normalized;
    }
}
