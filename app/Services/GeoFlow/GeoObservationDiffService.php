<?php

namespace App\Services\GeoFlow;

use App\Models\AiVisibilityRun;
use App\Models\GeoObservation;
use App\Models\GeoProject;

/**
 * 相邻两次观测的差异对比（同 prompt 复测闭环）。
 *
 * 只有「同 query + 同 provider + 同 model + 同 prompt」才认为可比：
 * 采样条件不同就只报差异原因，不给分数差，避免拿不同口径的数字骗自己。
 */
final class GeoObservationDiffService
{
    public const VERDICT_IMPROVED = 'improved';
    public const VERDICT_REGRESSED = 'regressed';
    public const VERDICT_UNCHANGED = 'unchanged';
    public const VERDICT_INCOMPARABLE = 'incomparable';

    /**
     * 按 query + provider 分组，取每组相邻观测对，按时间倒序返回。
     *
     * @return list<array<string,mixed>>
     */
    public function pairs(?GeoProject $project = null, string $queryText = '', int $limit = 20): array
    {
        $query = GeoObservation::query()->orderBy('observed_at')->orderBy('id');
        if ($project instanceof GeoProject) {
            $query->where('geo_project_id', $project->id);
        }
        if (trim($queryText) !== '') {
            $query->where('query_text', 'like', '%'.trim($queryText).'%');
        }

        $rows = $query->limit(5000)->get();
        if ($rows->count() < 2) {
            return [];
        }

        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row->provider.'|'.(string) $row->query_text][] = $row;
        }

        $pairs = [];
        foreach ($groups as $list) {
            for ($i = 1; $i < count($list); $i++) {
                $pairs[] = $this->diff($list[$i - 1], $list[$i]);
            }
        }

        usort($pairs, static fn (array $a, array $b): int => strcmp((string) $b['after']['at'], (string) $a['after']['at']));

        return array_slice($pairs, 0, max(1, $limit));
    }

    /** @return array<string,mixed> */
    public function diff(GeoObservation $before, GeoObservation $after): array
    {
        $beforeRun = $this->runOf($before);
        $afterRun = $this->runOf($after);

        $blockers = [];
        if ((string) $before->query_text !== (string) $after->query_text) {
            $blockers[] = sprintf('query 不同：%s vs %s', (string) $before->query_text, (string) $after->query_text);
        }
        if ((string) $before->provider !== (string) $after->provider) {
            $blockers[] = sprintf('provider 不同：%s vs %s', (string) $before->provider, (string) $after->provider);
        }
        if ($beforeRun !== null && $afterRun !== null && (int) $beforeRun->ai_model_id !== (int) $afterRun->ai_model_id) {
            $blockers[] = sprintf('model 不同：#%d vs #%d', (int) $beforeRun->ai_model_id, (int) $afterRun->ai_model_id);
        }
        $beforePrompt = trim((string) ($beforeRun?->prompt ?? ''));
        $afterPrompt = trim((string) ($afterRun?->prompt ?? ''));
        if ($beforePrompt !== '' && $afterPrompt !== '' && $beforePrompt !== $afterPrompt) {
            $blockers[] = 'prompt 不同，不是同 prompt 复测';
        }

        $beforeVersion = trim((string) ($before->score_version ?? ''));
        $afterVersion = trim((string) ($after->score_version ?? ''));
        if ($beforeVersion !== '' && $afterVersion !== '' && $beforeVersion !== $afterVersion) {
            $blockers[] = sprintf('评分版本不同：%s vs %s（口径变了，分数不可直接比）', $beforeVersion, $afterVersion);
        }

        $comparable = $blockers === [];

        $beforeSources = $this->sourceMap($before);
        $afterSources = $this->sourceMap($after);
        $added = array_values(array_diff(array_keys($afterSources), array_keys($beforeSources)));
        $removed = array_values(array_diff(array_keys($beforeSources), array_keys($afterSources)));
        sort($added);
        sort($removed);

        $beforeDomains = array_values(array_unique(array_values($beforeSources)));
        $afterDomains = array_values(array_unique(array_values($afterSources)));
        $domainsAdded = array_values(array_diff($afterDomains, $beforeDomains));
        $domainsRemoved = array_values(array_diff($beforeDomains, $afterDomains));
        sort($domainsAdded);
        sort($domainsRemoved);

        $scoreDelta = (int) $after->score - (int) $before->score;

        return [
            'comparable' => $comparable,
            'blockers' => $blockers,
            'verdict' => $comparable
                ? ($scoreDelta > 0 ? self::VERDICT_IMPROVED : ($scoreDelta < 0 ? self::VERDICT_REGRESSED : self::VERDICT_UNCHANGED))
                : self::VERDICT_INCOMPARABLE,
            'query' => (string) $after->query_text,
            'project_id' => (int) $after->geo_project_id,
            'before' => $this->side($before),
            'after' => $this->side($after),
            'score_delta' => $comparable ? $scoreDelta : null,
            'mention_changed' => (bool) $before->brand_mentioned !== (bool) $after->brand_mentioned,
            'citation_delta' => (int) $after->citation_count - (int) $before->citation_count,
            'sources' => [
                'added' => $added,
                'removed' => $removed,
                'retained' => count(array_intersect(array_keys($afterSources), array_keys($beforeSources))),
            ],
            'domains' => ['added' => $domainsAdded, 'removed' => $domainsRemoved],
            'conditions' => [
                'query' => (string) $after->query_text,
                'provider' => (string) $after->provider,
                'model_id' => $afterRun?->ai_model_id !== null ? (int) $afterRun->ai_model_id : null,
                'prompt_sha1' => $afterPrompt === '' ? null : sha1($afterPrompt),
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function side(GeoObservation $observation): array
    {
        return [
            'id' => (int) $observation->id,
            'at' => $observation->observed_at?->toDateTimeString() ?? '',
            'cycle_id' => $observation->geo_collection_cycle_id !== null ? (int) $observation->geo_collection_cycle_id : null,
            'score' => (int) $observation->score,
            'brand_mentioned' => (bool) $observation->brand_mentioned,
            'citation_count' => (int) $observation->citation_count,
            'brand_position' => $observation->brand_position !== null ? (int) $observation->brand_position : null,
            'authority_tier' => (string) $observation->authority_tier,
            'score_version' => (string) ($observation->score_version ?? ''),
        ];
    }

    private function runOf(GeoObservation $observation): ?AiVisibilityRun
    {
        $run = $observation->visibilityRun;

        return $run instanceof AiVisibilityRun ? $run : null;
    }

    /** @return array<string,string> url => domain */
    private function sourceMap(GeoObservation $observation): array
    {
        $sources = (array) (($observation->raw_payload ?? [])['sources'] ?? []);
        $map = [];
        foreach ($sources as $source) {
            if (! is_array($source)) {
                continue;
            }
            $url = strtolower(trim((string) ($source['url'] ?? '')));
            if ($url === '') {
                continue;
            }
            $domain = strtolower(trim((string) ($source['domain'] ?? '')));
            if ($domain === '') {
                $host = parse_url($url, PHP_URL_HOST);
                $domain = is_string($host) ? strtolower($host) : '';
            }
            $map[$url] = $domain;
        }

        return $map;
    }
}
