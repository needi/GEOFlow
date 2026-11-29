<?php

namespace App\Services\GeoFlow;

use App\Models\GeoObservation;
use App\Models\GeoProject;
use Illuminate\Support\Carbon;

/**
 * 品牌 vs 竞品在多引擎下的 share-of-voice（#8）。
 *
 * 口径：
 * - 一条观测 = 一次模型回答样本；占比 = 提及样本数 / 样本数，不按 token 或权重加权。
 * - 竞品提及来自观测落库时对回答正文与来源标题的命中计数（raw_payload.competitors）。
 * - 旧观测（v5 之前）没有竞品数据，计入样本分母但标注覆盖率，不当作「未提及」。
 */
final class GeoShareOfVoiceService
{
    /**
     * @return array{window:array{from:string,to:string,days:int},providers:list<array<string,mixed>>,totals:array<string,mixed>,notes:list<string>}
     */
    public function report(GeoProject $project, int $days = 30, string $queryText = ''): array
    {
        $days = max(1, $days);
        $to = Carbon::now();
        $from = (clone $to)->subDays($days);
        $window = ['from' => $from->toDateTimeString(), 'to' => $to->toDateTimeString(), 'days' => $days];

        $competitors = array_values(array_filter(array_unique(array_map(
            static fn (mixed $name): string => trim((string) $name),
            (array) ($project->competitor_brands ?? []),
        ))));

        $observations = GeoObservation::query()
            ->where('geo_project_id', $project->id)
            ->where('observed_at', '>=', $from)
            ->where('observed_at', '<=', $to)
            ->when(trim($queryText) !== '', fn ($q) => $q->where('query_text', 'like', '%'.trim($queryText).'%'))
            ->orderBy('id')
            ->get(['id', 'provider', 'query_text', 'brand_mentioned', 'raw_payload', 'observed_at']);

        if ($observations->isEmpty()) {
            return [
                'window' => $window,
                'providers' => [],
                'totals' => $this->emptyBucket($competitors),
                'notes' => [sprintf('时间窗 %s ~ %s 内没有观测样本。', $window['from'], $window['to'])],
            ];
        }

        $buckets = [];
        $totals = $this->emptyBucket($competitors);
        $withCompetitorData = 0;

        foreach ($observations as $observation) {
            $provider = trim((string) $observation->provider) !== '' ? (string) $observation->provider : 'unknown';
            $buckets[$provider] ??= $this->emptyBucket($competitors);

            $payload = (array) ($observation->raw_payload ?? []);
            $mentions = is_array($payload['competitors'] ?? null) ? (array) $payload['competitors'] : null;
            $hasCompetitorData = $mentions !== null;
            $withCompetitorData += $hasCompetitorData ? 1 : 0;

            $brandMentioned = $observation->brand_mentioned === true;
            $totals = $this->accumulate($totals, $brandMentioned, $mentions, $competitors);
            $buckets[$provider] = $this->accumulate($buckets[$provider], $brandMentioned, $mentions, $competitors);
        }

        $providers = [];
        foreach ($buckets as $provider => $bucket) {
            $providers[] = $this->finalize($provider, $bucket);
        }
        usort($providers, static fn (array $a, array $b): int => $b['samples'] <=> $a['samples']);

        $totals = $this->finalize(null, $totals);
        $samples = (int) $totals['samples'];

        $notes = [
            sprintf('时间窗：%s ~ %s（%d 天），样本 %d 条。', $window['from'], $window['to'], $days, $samples),
            '口径：一条观测 = 一次模型回答；占比 = 提及样本 / 样本，不按 token 或权重加权。',
            sprintf('竞品数据覆盖率：%d/%d（v5 之前的旧观测无竞品字段，只计入样本分母）。', $withCompetitorData, $samples),
        ];
        if ($competitors === []) {
            $notes[] = '该项目未配置竞品清单，只统计品牌自身；用 geoflow:geo:competitors 配置后新观测才会统计竞品。';
        }

        return ['window' => $window, 'providers' => $providers, 'totals' => $totals, 'notes' => $notes];
    }

    /** @return array{samples:int,brand:int,competitors:array<string,int>,coverage:int} */
    private function emptyBucket(array $competitors): array
    {
        $map = [];
        foreach ($competitors as $name) {
            $map[$name] = 0;
        }

        return ['samples' => 0, 'brand' => 0, 'competitors' => $map, 'coverage' => 0];
    }

    private function accumulate(array $bucket, bool $brandMentioned, ?array $mentions, array $competitors): array
    {
        $bucket['samples']++;
        $bucket['brand'] += $brandMentioned ? 1 : 0;
        if ($mentions !== null) {
            $bucket['coverage']++;
            foreach ($competitors as $name) {
                $bucket['competitors'][$name] = ($bucket['competitors'][$name] ?? 0) + (int) ($mentions[$name] ?? 0);
            }
        }

        return $bucket;
    }

    /** @return array<string,mixed> */
    private function finalize(?string $provider, array $bucket): array
    {
        $samples = max(1, (int) $bucket['samples']);
        $competitors = [];
        foreach ((array) $bucket['competitors'] as $name => $count) {
            $competitors[] = [
                'name' => (string) $name,
                'mentions' => (int) $count,
                'share' => round((int) $count / $samples * 100, 1),
            ];
        }

        return [
            'provider' => $provider,
            'samples' => (int) $bucket['samples'],
            'brand' => [
                'mentions' => (int) $bucket['brand'],
                'share' => round((int) $bucket['brand'] / $samples * 100, 1),
            ],
            'competitors' => $competitors,
            'coverage' => (int) $bucket['coverage'],
        ];
    }
}
