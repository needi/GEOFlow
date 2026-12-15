<?php

namespace App\Services\GeoFlow;

use App\Models\AiVisibilityRun;
use App\Models\GeoAction;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\GeoQuery;
use App\Models\GeoQuerySet;
use Illuminate\Support\Facades\DB;

final class GeoVisibilitySyncService
{
    public function __construct(
        private readonly GeoVisibilityObservationMapper $mapper,
        private readonly GeoStrategyPlanner $planner,
        private readonly GeoAuthorityTierResolver $tiers,
    ) {}

    /** @param array<string,mixed> $run @return array{observation:array<string,mixed>,evaluation:array<string,mixed>} */
    public function evaluateRun(GeoProject $project, GeoQuery $query, array $run, array $sources): array
    {
        $normalizedSources = $this->normalizeSources($project, $sources);
        $observation = $this->mapObservation($project, $run, $normalizedSources);
        $observation['geo_query_id'] = $query->id;
        return ['observation' => $observation, 'evaluation' => $this->planner->evaluate($observation)];
    }

    /** @param array<string,mixed> $run @param list<array<string,mixed>> $sources @return array{observation:array<string,mixed>,evaluation:array<string,mixed>} */
    public function evaluateObservation(GeoProject $project, array $run, array $sources): array
    {
        $normalizedSources = $this->normalizeSources($project, $sources);
        $observation = $this->mapObservation($project, $run, $normalizedSources);
        return ['observation' => $observation, 'evaluation' => $this->planner->evaluate($observation)];
    }

    /** @param list<array<string,mixed>> $sources @return list<array<string,mixed>> */
    private function normalizeSources(GeoProject $project, array $sources): array
    {
        $keys = array_map($this->sourceKey(...), $sources);
        $resolutions = $this->tiers->resolveMany($keys, $project);

        $normalized = [];
        foreach ($sources as $index => $source) {
            $resolution = $resolutions[$keys[$index]] ?? null;
            $upstream = $this->authority((string) ($source['authority_level'] ?? 'unknown'));

            if ($resolution !== null && $resolution['tier'] !== GeoAuthorityTierResolver::TIER_UNKNOWN) {
                $source['authority_level'] = $resolution['tier'];
                $source['authority_basis'] = $resolution['basis'];
                $source['authority_evidence'] = $resolution['evidence'];
            } elseif ($upstream !== 'unknown') {
                // 供应商给了等级但没有规则命中：保留供应商标注，依据标成 provider
                $source['authority_level'] = $upstream;
                $source['authority_basis'] = 'provider';
                $source['authority_evidence'] = '上游供应商标注：'.$upstream;
            } else {
                $source['authority_level'] = GeoAuthorityTierResolver::TIER_UNKNOWN;
                $source['authority_basis'] = GeoAuthorityTierResolver::BASIS_UNKNOWN;
                $source['authority_evidence'] = '无匹配规则，保持未知';
            }
            $normalized[] = $source;
        }

        return $normalized;
    }

    /** @param array<string,mixed> $run @param list<array<string,mixed>> $sources @return array<string,mixed> */
    private function mapObservation(GeoProject $project, array $run, array $sources): array
    {
        $observation = $this->mapper->map($run, $sources, $project->brand_name, (array) $project->brand_aliases, (array) ($project->competitor_brands ?? []));
        $observation['ai_visibility_run_id'] = $run['id'] ?? null;
        $observation['raw_payload'] = ['run' => $run, 'sources' => $sources, 'competitors' => $observation['competitor_mentions'] ?? []];
        return $observation;
    }

    /** @param array<string,mixed> $run @param list<array<string,mixed>> $sources */
    public function persist(GeoProject $project, GeoQuery $query, array $run, array $sources, ?int $collectionCycleId = null): GeoObservation
    {
        return DB::transaction(function () use ($project, $query, $run, $sources, $collectionCycleId): GeoObservation {
            $result = $this->evaluateRun($project, $query, $run, $sources);
            $knownDomains = $project->sourceTargets()->pluck('domain')
                ->mapWithKeys(fn (string $domain): array => [$this->tiers->normalizeHost($domain) => true])
                ->all();
            foreach ($sources as $source) {
                $domain = $this->tiers->normalizeHost($this->sourceKey($source));
                if ($domain === '' || isset($knownDomains[$domain])) {
                    continue;
                }
                $project->sourceTargets()->firstOrCreate(['domain' => $domain], [
                    'name' => $source['site_name'] ?? $source['title'] ?? $domain,
                    'authority_tier' => $this->authority((string) ($source['authority_level'] ?? 'unknown')),
                    'source_type' => $source['source_type'] ?? 'ai_citation',
                    'selection_reason' => '由 AI 可见度观测自动发现；需人工审核后纳入稳定信源清单。',
                    'is_active' => false,
                ]);
                $knownDomains[$domain] = true;
            }
            $o = $result['observation']; $e = $result['evaluation'];
            $observation = GeoObservation::query()->create([
                'geo_project_id' => $project->id, 'geo_query_id' => $query->id, 'ai_visibility_run_id' => $run['id'] ?? null,
                'geo_collection_cycle_id' => $collectionCycleId,
                'provider' => $o['provider'], 'query_text' => $o['query_text'], 'brand_mentioned' => $o['brand_mentioned'],
                'citation_count' => $o['citation_count'], 'brand_position' => $o['brand_position'], 'authority_tier' => $o['authority_tier'],
                'score' => $e['score'], 'score_status' => $e['status'], 'score_breakdown' => $e['breakdown'],
                'score_version' => $e['version'] ?? GeoStrategyPlanner::SCORE_VERSION,
                'raw_payload' => $o['raw_payload'], 'observed_at' => now(),
            ]);
            foreach ($e['actions'] as $action) {
                GeoAction::query()->create(['geo_project_id' => $project->id, 'geo_observation_id' => $observation->id, 'type' => $action['type'], 'priority' => $action['priority'], 'status' => 'planned', 'reason' => $action['reason'], 'payload' => ['query_text' => $o['query_text']]]);
            }
            return $observation;
        });
    }

    /** 从已落库的 run 取来源，统一走 persist（CLI 与定时复测共用一条入库路径）。 */
    public function persistRun(GeoProject $project, GeoQuery $query, AiVisibilityRun $run, ?int $collectionCycleId = null): GeoObservation
    {
        $sources = $run->sources()->orderBy('rank')->get()->map(static fn ($source): array => [
            'source_type' => $source->source_type, 'title' => $source->title, 'url' => $source->url,
            'domain' => $source->domain, 'site_name' => $source->site_name, 'snippet' => $source->snippet,
            'rank' => $source->rank, 'authority_level' => $source->authority_level,
        ])->all();

        return $this->persist($project, $query, $run->toArray(), $sources, $collectionCycleId);
    }

    private function sourceKey(array $source): string
    {
        $domain = trim((string) ($source['domain'] ?? ''));

        return $domain !== '' ? $domain : (string) ($source['url'] ?? '');
    }

    private function authority(string $value): string
    {
        $value = strtolower(trim($value));
        return in_array($value, ['high', 'medium', 'low'], true) ? $value : 'unknown';
    }
}
