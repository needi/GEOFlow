<?php

namespace App\Services\GeoFlow;

use App\Models\AiVisibilityRun;
use App\Models\GeoCollectionCycle;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\GeoQuery;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 定时复测主流程：准入 → 建周期 → 逐查询采样入库 → 更计划/失败计数/趋势。
 *
 * 约定：
 * - 拒绝执行不建周期、不调用模型（验收口径：AiVisibilityRun 行数不变）；
 * - 每次运行产生新的 cycle，观测挂 cycle_id，趋势只取本周期观测，历史不参与；
 * - 连续 3 个周期均分低于基线（含阈值）才置 trend_alerted_at。
 */
final class GeoCollectionScheduleService
{
    public const TREND_ALERT_STREAK = 3;

    public function __construct(
        private readonly GeoCollectionGuard $guard,
        private readonly GeoVisibilitySampler $sampler,
        private readonly GeoVisibilitySyncService $sync,
    ) {}

    /** 进程中断（重启/被杀）留下的 running 周期，超过 30 分钟自动标记失败，避免卡住预算与趋势。 */
    public function reapStaleCycles(int $minutes = 30): int
    {
        return GeoCollectionCycle::query()
            ->where('status', GeoCollectionCycle::STATUS_RUNNING)
            ->where('started_at', '<', now()->subMinutes($minutes))
            ->update([
                'status' => GeoCollectionCycle::STATUS_FAILED,
                'failure_reason' => '进程中断，周期未收尾（自动标记）',
                'finished_at' => now(),
            ]);
    }

    /** @return array{ran:bool,reason:string,message:string,cycle:?GeoCollectionCycle} */
    public function run(GeoProject $project, string $trigger = 'schedule', bool $force = false): array
    {
        $decision = $this->guard->decide($project, $force);
        if (! $decision['allowed']) {
            return ['ran' => false, 'reason' => $decision['reason'], 'message' => $decision['message'], 'cycle' => null];
        }

        $queries = $this->activeQueries($project);
        if ($queries->isEmpty()) {
            return ['ran' => false, 'reason' => 'no_queries', 'message' => '项目没有启用的查询，已跳过。', 'cycle' => null];
        }

        $cycle = GeoCollectionCycle::query()->create([
            'geo_project_id' => $project->id,
            'trigger' => $trigger,
            'status' => GeoCollectionCycle::STATUS_RUNNING,
            'queries_total' => $queries->count(),
            'started_at' => now(),
        ]);

        $failed = 0;
        $observations = 0;
        $modelCalls = 0;
        $errors = [];

        foreach ($queries as $query) {
            try {
                foreach ($this->sampler->sample((string) $query->query) as $run) {
                    if (! $run instanceof AiVisibilityRun) {
                        continue;
                    }

                    $modelCalls++;
                    $this->sync->persistRun($project->fresh(), $query, $run, $cycle->id);
                    $observations++;
                }
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
                $errors[] = mb_substr($exception->getMessage(), 0, 200);
            }
        }

        $average = $observations > 0
            ? (int) round((float) GeoObservation::query()->where('geo_collection_cycle_id', $cycle->id)->avg('score'))
            : null;

        // 只有「一个观测都没采到」才算连续失败；部分失败仍算活着，但周期标记为带错误。
        $failures = $observations === 0 ? (int) $project->collection_consecutive_failures + 1 : 0;
        $status = $observations === 0
            ? GeoCollectionCycle::STATUS_FAILED
            : ($failed > 0 ? GeoCollectionCycle::STATUS_COMPLETED_WITH_ERRORS : GeoCollectionCycle::STATUS_COMPLETED);

        $project->collection_last_run_at = now();
        $project->collection_consecutive_failures = $failures;
        $trend = $average === null ? null : $this->applyTrend($project, $average);

        $maxFailures = max(1, (int) ($project->collection_max_failures ?: 3));
        if ($failures >= $maxFailures && $project->collection_paused_at === null) {
            $project->collection_paused_at = now();
            $project->collection_pause_reason = sprintf('连续失败 %d 次自动停机', $failures);
            Log::warning('GEO 采样连续失败，已自动停机', ['project' => $project->slug, 'failures' => $failures]);
        }

        if ($project->collection_interval_minutes !== null) {
            $project->collection_next_run_at = now()->addMinutes(max(1, (int) $project->collection_interval_minutes));
        }
        $project->save();

        $cycle->fill([
            'status' => $status,
            'queries_failed' => $failed,
            'observations_count' => $observations,
            'model_calls' => $modelCalls,
            'average_score' => $average,
            'trend' => $trend,
            'failure_reason' => $errors === [] ? null : mb_substr(implode(' | ', array_unique($errors)), 0, 1000),
            'finished_at' => now(),
        ])->save();

        return [
            'ran' => true,
            'reason' => 'ok',
            'message' => sprintf(
                '%d 查询（失败 %d），观测 %d，模型调用 %d，均分 %s，趋势 %s',
                $queries->count(),
                $failed,
                $observations,
                $modelCalls,
                $average === null ? '-' : (string) $average,
                $trend ?? '-',
            ),
            'cycle' => $cycle,
        ];
    }

    /** @return Collection<int,GeoQuery> */
    private function activeQueries(GeoProject $project): Collection
    {
        return GeoQuery::query()
            ->whereHas('querySet', fn ($q) => $q->where('geo_project_id', $project->id)->where('status', 'active'))
            ->where('is_active', true)
            ->orderBy('id')
            ->get();
    }

    /** 基线固定不自动漂移，便于解释；需要重新定标用 geo:settings --baseline。 */
    private function applyTrend(GeoProject $project, int $average): string
    {
        $baseline = $project->trend_baseline_score;
        if ($baseline === null) {
            $project->trend_baseline_score = $average;
            $project->trend_below_streak = 0;

            return GeoCollectionCycle::TREND_BASELINE;
        }

        $floor = (int) $baseline - (int) $project->trend_drop_threshold;
        if ($average < $floor) {
            $streak = (int) $project->trend_below_streak + 1;
            $project->trend_below_streak = $streak;
            if ($streak >= self::TREND_ALERT_STREAK) {
                if ($project->trend_alerted_at === null) {
                    Log::warning('GEO 可见度趋势告警：连续低于基线', [
                        'project' => $project->slug,
                        'baseline' => $baseline,
                        'average' => $average,
                        'streak' => $streak,
                    ]);
                }
                $project->trend_alerted_at = now();

                return GeoCollectionCycle::TREND_ALERT;
            }

            return GeoCollectionCycle::TREND_BELOW;
        }

        $project->trend_below_streak = 0;

        return GeoCollectionCycle::TREND_OK;
    }
}
