<?php

namespace App\Services\GeoFlow;

use App\Models\GeoCollectionCycle;
use App\Models\GeoProject;
use Carbon\CarbonInterface;

/**
 * 采样前的准入判定：所有拒绝都发生在任何模型调用之前，
 * 顺序固定为 停机 → 未排期 → 连续失败 → 未到点 → 预算，保证报错原因最贴近人工意图。
 */
final class GeoCollectionGuard
{
    public const REASON_OK = 'ok';

    /** @return array{allowed:bool,reason:string,message:string} */
    public function decide(GeoProject $project, bool $force = false, ?CarbonInterface $now = null): array
    {
        $now = $now ?? now();

        if ((string) $project->status !== 'active') {
            return $this->refuse('project_inactive', '项目状态不是 active，已跳过。');
        }

        if ($project->collection_paused_at !== null) {
            $reason = trim((string) $project->collection_pause_reason);

            return $this->refuse('paused', '采样已停机：'.($reason !== '' ? $reason : '人工停机').'（用 geo:settings --resume 恢复）');
        }

        if ($project->collection_interval_minutes === null) {
            return $this->refuse('not_scheduled', '未设置采样间隔，不参与定时复测。');
        }

        $maxFailures = max(1, (int) ($project->collection_max_failures ?: 3));
        if ((int) $project->collection_consecutive_failures >= $maxFailures) {
            return $this->refuse('failure_limit', sprintf('连续失败 %d 次，已达上限 %d，需人工排查后 --resume。', (int) $project->collection_consecutive_failures, $maxFailures));
        }

        if (! $force && $project->collection_next_run_at !== null && $project->collection_next_run_at->greaterThan($now)) {
            return $this->refuse('not_due', '未到下次采样时间（'.$project->collection_next_run_at->toDateTimeString().'）。');
        }

        $dailyLimit = max(0, (int) $project->collection_daily_cycle_limit);
        if ($dailyLimit > 0) {
            $usedToday = $this->cyclesSince($project, $now->copy()->startOfDay());
            if ($usedToday >= $dailyLimit) {
                return $this->refuse('daily_budget', sprintf('今日采样已达上限 %d/%d 次，本次不执行、不消耗模型额度。', $usedToday, $dailyLimit));
            }
        }

        $monthlyLimit = max(0, (int) $project->collection_monthly_cycle_limit);
        if ($monthlyLimit > 0) {
            $usedThisMonth = $this->cyclesSince($project, $now->copy()->startOfMonth());
            if ($usedThisMonth >= $monthlyLimit) {
                return $this->refuse('monthly_budget', sprintf('本月采样已达上限 %d/%d 次，本次不执行、不消耗模型额度。', $usedThisMonth, $monthlyLimit));
            }
        }

        return ['allowed' => true, 'reason' => self::REASON_OK, 'message' => ''];
    }

    /** 预算用量口径：已开始的采样周期数（含失败），与命令输出一致。 */
    public function cyclesSince(GeoProject $project, CarbonInterface $since): int
    {
        return GeoCollectionCycle::query()
            ->where('geo_project_id', $project->id)
            ->where('started_at', '>=', $since)
            ->count();
    }

    /** @return array{allowed:bool,reason:string,message:string} */
    private function refuse(string $reason, string $message): array
    {
        return ['allowed' => false, 'reason' => $reason, 'message' => $message];
    }
}
