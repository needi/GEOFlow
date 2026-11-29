<?php

namespace App\Services\GeoFlow;

use App\Models\AiVisibilityRun;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\GeoQuery;
use App\Models\GeoQuerySet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * 按项目 + 查询统计模型调用次数与估算费用（#9）。
 *
 * 口径：
 * - 归属按 keyword 匹配项目查询集里的 query；同一 keyword 被多个项目使用时各自计入（notes 会说明）。
 * - token 优先取供应商返回的 usage_json；缺失时按字符数 / chars_per_token 估算，并标记 estimated。
 * - 费用按 config/geo_pricing.php 单价估算，仅用于成本感知，结账以供应商账单为准。
 * - 失败调用同样计次数与输入 token（模型已经跑过才失败），输出 token 记 0。
 */
final class GeoUsageReportService
{
    /**
     * @return array{window:array{from:string,to:string,days:int},rows:list<array<string,mixed>>,totals:array<string,mixed>,notes:list<string>}
     */
    public function report(?GeoProject $project = null, int $days = 30, string $queryText = ''): array
    {
        $days = max(1, $days);
        $to = Carbon::now();
        $from = (clone $to)->subDays($days);
        $pricing = (array) config('geo_pricing', []);
        $charsPerToken = max(0.1, (float) ($pricing['chars_per_token'] ?? 1.5));

        $window = ['from' => $from->toDateTimeString(), 'to' => $to->toDateTimeString(), 'days' => $days];

        /** @var Collection<string,list<array{project_id:int|null,query:string}>> $contextsByKeyword */
        $contextsByKeyword = $this->contextsInScope($project, $queryText);
        if ($contextsByKeyword->isEmpty()) {
            return [
                'window' => $window,
                'rows' => [],
                'totals' => $this->emptyTotals(),
                'notes' => ['该范围内没有启用的查询，无调用可统计。'],
            ];
        }

        $projectNames = GeoProject::query()
            ->whereIn('id', $contextsByKeyword->flatten(1)->pluck('project_id')->filter()->unique()->values()->all())
            ->pluck('name', 'id')
            ->all();

        $runs = AiVisibilityRun::query()
            ->where('created_at', '>=', $from)
            ->where('created_at', '<=', $to)
            ->whereIn('keyword', $contextsByKeyword->keys()->all())
            ->orderBy('id')
            ->limit(20000)
            ->get(['id', 'keyword', 'provider_type', 'ai_model_id', 'status', 'usage_json', 'prompt', 'answer_text', 'latency_ms', 'created_at']);

        $observations = GeoObservation::query()
            ->whereIn('ai_visibility_run_id', $runs->pluck('id')->unique()->values()->all())
            ->get(['ai_visibility_run_id', 'geo_project_id'])
            ->keyBy('ai_visibility_run_id');

        $rows = [];
        $totals = $this->emptyTotals();
        $estimatedRuns = 0;

        foreach ($runs as $run) {
            /** @var GeoObservation|null $observation */
            $observation = $observations->get($run->id);

            // 有观测就以观测上的项目为准（最准），否则按 keyword 在查询集里的归属逐个项目计
            $contexts = $observation !== null
                ? [['project_id' => (int) $observation->geo_project_id]]
                : ($contextsByKeyword->get((string) $run->keyword) ?? []);
            if ($contexts === []) {
                continue;
            }

            [$promptTokens, $completionTokens, $isEstimated] = $this->tokens($run, $charsPerToken);
            if ($isEstimated) {
                $estimatedRuns++;
            }

            $price = $this->priceFor((string) $run->provider_type, $pricing);
            $cost = $promptTokens / 1000 * $price['input_per_1k'] + $completionTokens / 1000 * $price['output_per_1k'];
            $ok = (string) $run->status === AiVisibilityRun::STATUS_COMPLETED;

            foreach ($contexts as $context) {
                $projectId = $context['project_id'] ?? null;
                $key = sprintf('%s|%s|%s|%s', $projectId ?? 'none', (string) $run->keyword, (string) $run->provider_type, $run->ai_model_id ?? '0');

                $rows[$key] ??= [
                    'project_id' => $projectId !== null ? (int) $projectId : null,
                    'project' => $projectId !== null ? (string) ($projectNames[$projectId] ?? '未归属') : '未归属',
                    'query' => (string) $run->keyword,
                    'provider' => (string) $run->provider_type,
                    'model_id' => $run->ai_model_id !== null ? (int) $run->ai_model_id : null,
                    'calls' => 0,
                    'completed' => 0,
                    'failed' => 0,
                    'prompt_tokens' => 0,
                    'completion_tokens' => 0,
                    'estimated_runs' => 0,
                    'cost' => 0.0,
                ];

                $row = &$rows[$key];
                $row['calls']++;
                $ok ? $row['completed']++ : $row['failed']++;
                $row['prompt_tokens'] += $promptTokens;
                $row['completion_tokens'] += $completionTokens;
                $row['estimated_runs'] += $isEstimated ? 1 : 0;
                $row['cost'] += $cost;
                unset($row);

                $totals['calls']++;
                $ok ? $totals['completed']++ : $totals['failed']++;
                $totals['prompt_tokens'] += $promptTokens;
                $totals['completion_tokens'] += $completionTokens;
                if ($isEstimated) {
                    $totals['estimated_runs']++;
                }
                $totals['cost'] += $cost;
            }
        }

        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => [$b['calls'], $b['cost']] <=> [$a['calls'], $a['cost']]);
        foreach ($rows as &$row) {
            $row['cost'] = round((float) $row['cost'], 6);
        }
        unset($row);
        $totals['cost'] = round((float) $totals['cost'], 6);

        $notes = [
            sprintf('时间窗：%s ~ %s（%d 天）。', $window['from'], $window['to'], $days),
            '归属：有观测按观测所属项目；无观测（如调用失败）按 keyword 匹配查询集，同一 keyword 多项目时各自计入。',
            sprintf('token：优先取 usage_json，缺失按字符数 / %s 估算（本次 %d 次调用为估算）。', $charsPerToken, $estimatedRuns),
            '费用：按 config/geo_pricing.php 单价估算，仅用于成本感知，实际结账以供应商账单为准。',
        ];

        return ['window' => $window, 'rows' => $rows, 'totals' => $totals, 'notes' => $notes];
    }

    /** @return Collection<string,list<array{project_id:int|null,query:string}>> */
    private function contextsInScope(?GeoProject $project, string $queryText): Collection
    {
        $setIds = null;
        if ($project instanceof GeoProject) {
            $setIds = GeoQuerySet::query()->where('geo_project_id', $project->id)->pluck('id')->all();
            if ($setIds === []) {
                return collect();
            }
        }

        $rows = GeoQuery::query()
            ->when($setIds !== null, fn ($q) => $q->whereIn('geo_query_set_id', $setIds))
            ->when(trim($queryText) !== '', fn ($q) => $q->where('query', 'like', '%'.trim($queryText).'%'))
            ->with('querySet')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $projectId = $row->querySet?->geo_project_id;
            $map[(string) $row->query][] = [
                'project_id' => $projectId !== null ? (int) $projectId : null,
                'query' => (string) $row->query,
            ];
        }

        return collect($map);
    }

    /**
     * @return array{0:int,1:int,2:bool} [prompt_tokens, completion_tokens, estimated]
     */
    private function tokens(AiVisibilityRun $run, float $charsPerToken): array
    {
        $usage = (array) ($run->usage_json ?? []);
        $prompt = (int) ($usage['prompt_tokens'] ?? $usage['promptTokens'] ?? $usage['input_tokens'] ?? 0);
        $completion = (int) ($usage['completion_tokens'] ?? $usage['completionTokens'] ?? $usage['output_tokens'] ?? 0);
        $estimated = false;

        if ($prompt <= 0) {
            $prompt = (int) ceil(mb_strlen((string) $run->prompt) / $charsPerToken);
            $estimated = true;
        }
        if ($completion <= 0 && (string) $run->status === AiVisibilityRun::STATUS_COMPLETED) {
            $completion = (int) ceil(mb_strlen((string) $run->answer_text) / $charsPerToken);
            $estimated = $estimated || $completion > 0;
        }

        return [$prompt, $completion, $estimated];
    }

    /** @return array{input_per_1k:float,output_per_1k:float} */
    private function priceFor(string $provider, array $pricing): array
    {
        $providers = (array) ($pricing['providers'] ?? []);
        $price = (array) ($providers[$provider] ?? ($pricing['default'] ?? []));

        return [
            'input_per_1k' => (float) ($price['input_per_1k'] ?? 0.0),
            'output_per_1k' => (float) ($price['output_per_1k'] ?? 0.0),
        ];
    }

    /** @return array<string,int|float> */
    private function emptyTotals(): array
    {
        return [
            'calls' => 0, 'completed' => 0, 'failed' => 0,
            'prompt_tokens' => 0, 'completion_tokens' => 0, 'estimated_runs' => 0, 'cost' => 0.0,
        ];
    }
}
