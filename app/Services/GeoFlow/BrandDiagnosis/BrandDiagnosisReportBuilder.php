<?php

namespace App\Services\GeoFlow\BrandDiagnosis;

use App\Models\BrandDiagnosis;

/**
 * 将四个阶段的模型输出合并为渲染器所需的单份报告结构（v4.0）。
 */
final class BrandDiagnosisReportBuilder
{
    public const REQUIRED_STAGES = [
        'OVERVIEW', 'AIVO_SCORE', 'USER_PROFILE', 'AI_SEARCH',
        'INFRA_EVAL', 'COMPETITOR', 'GEO_EFFECT', 'SENTIMENT', 'SUGGESTION',
    ];

    /** @param array<string,mixed> $stageOne
     *  @param array<string,mixed> $stageTwo
     *  @param array<string,mixed> $stageThree
     *  @param array<string,mixed> $stageFour
     *  @param array<string,mixed> $research
     *  @return array<string,mixed>
     */
    public function build(BrandDiagnosis $diagnosis, array $stageOne, array $stageTwo, array $stageThree, array $stageFour, array $research = []): array
    {
        $stages = [];

        $stages['USER_PROFILE'] = $this->array($stageOne['userProfile'] ?? []);
        $stages['INFRA_EVAL'] = $this->array($stageOne['infraEval'] ?? []);
        $stages['COMPETITOR'] = $this->array($stageOne['competitors'] ?? []);

        $aiSearch = $this->array($stageTwo['aiSearch'] ?? []);
        if (! isset($aiSearch['shouluResults']) && isset($stageTwo['shouluResults'])) {
            $aiSearch['shouluResults'] = $stageTwo['shouluResults'];
        }
        $stages['AI_SEARCH'] = $aiSearch;
        $stages['GEO_EFFECT'] = $this->array($stageTwo['geoEffect'] ?? []);

        $stages['SENTIMENT'] = $this->normalizeSentiment($this->array($stageThree['sentiment'] ?? []));

        $stages['OVERVIEW'] = $this->array($stageFour['overview'] ?? []);
        $stages['AIVO_SCORE'] = $this->normalizeAivo($this->array($stageFour['aivoScore'] ?? []), $stages['OVERVIEW']);
        $stages['SUGGESTION'] = $this->array($stageFour['suggestion'] ?? []);

        return [
            'version' => '4.0',
            'brand' => $diagnosis->brand_name,
            'category' => $diagnosis->product_type,
            'meta' => [
                'version' => '4.0',
                'brand' => $diagnosis->brand_name,
                'product' => $diagnosis->product_type,
                'company' => $diagnosis->company_name,
                'website' => $diagnosis->website,
                'language' => $diagnosis->language,
                'generated_at' => now()->toIso8601String(),
                'research' => $this->researchMeta($research),
            ],
            'stages' => $stages,
        ];
    }

    /** @param array<string,mixed> $research
     *  @return array{enabled:bool,sourceCount:int,fetchedAt:?string,sources:list<array{title:string,url:string,bucket:string}>}
     */
    private function researchMeta(array $research): array
    {
        $sources = is_array($research['sources'] ?? null) ? $research['sources'] : [];

        return [
            'enabled' => (bool) ($research['enabled'] ?? false),
            'sourceCount' => count($sources),
            'fetchedAt' => $research['fetched_at'] ?? null,
            'sources' => array_values(array_map(
                static fn (array $source): array => [
                    'title' => (string) ($source['title'] ?? ''),
                    'url' => (string) ($source['url'] ?? ''),
                    'bucket' => (string) ($source['bucket'] ?? 'other'),
                ],
                array_slice($sources, 0, 12),
            )),
        ];
    }

    public function scoreOf(array $report): int
    {
        $score = $report['stages']['AIVO_SCORE']['totalScore']
            ?? $report['stages']['OVERVIEW']['score']
            ?? 0;

        return max(0, min(100, (int) round((float) $score)));
    }

    public function levelOf(int $score): string
    {
        return match (true) {
            $score >= 90 => '优秀',
            $score >= 75 => '良好',
            $score >= 60 => '一般',
            default => '较差',
        };
    }

    /** @param array<string,mixed> $aivo
     *  @param array<string,mixed> $overview
     *  @return array<string,mixed>
     */
    private function normalizeAivo(array $aivo, array $overview): array
    {
        if ($aivo === []) {
            return [
                'totalScore' => (int) ($overview['score'] ?? 0),
                'level' => (string) ($overview['overallLevel'] ?? $this->levelOf((int) ($overview['score'] ?? 0))),
                'dimensions' => [],
            ];
        }

        $total = (int) round((float) ($aivo['totalScore'] ?? $overview['score'] ?? 0));
        $aivo['totalScore'] = max(0, min(100, $total));
        $aivo['level'] = (string) ($aivo['level'] ?? $this->levelOf($aivo['totalScore']));
        $aivo['dimensions'] = array_values(array_map(function ($dimension): array {
            $dimension = $this->array($dimension);
            $dimension['score'] = max(0, min(100, (int) round((float) ($dimension['score'] ?? 0))));
            $dimension['weight'] = (float) ($dimension['weight'] ?? 0.25);

            return $dimension;
        }, $this->array($aivo['dimensions'] ?? [])));

        return $aivo;
    }

    /** @param array<string,mixed> $sentiment
     *  @return array<string,mixed>
     */
    private function normalizeSentiment(array $sentiment): array
    {
        $distribution = $this->array($sentiment['sentimentDistribution'] ?? []);
        if ($distribution === []) {
            return $sentiment;
        }

        $positive = (int) round((float) ($distribution['positive'] ?? 0));
        $neutral = (int) round((float) ($distribution['neutral'] ?? 0));
        $negative = (int) round((float) ($distribution['negative'] ?? 0));
        $sum = $positive + $neutral + $negative;

        // 模型偶尔给出 0-1 小数，换算成百分比。
        if ($sum > 0 && $sum <= 3) {
            $positive *= 100;
            $neutral *= 100;
            $negative *= 100;
            $sum = $positive + $neutral + $negative;
        }

        if ($sum === 100) {
            $sentiment['sentimentDistribution'] = compact('positive', 'neutral', 'negative');
        }

        return $sentiment;
    }

    /** @return array<string,mixed> */
    private function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
