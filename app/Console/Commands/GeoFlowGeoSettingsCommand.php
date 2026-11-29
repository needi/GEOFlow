<?php

namespace App\Console\Commands;

use App\Models\GeoProject;
use App\Services\GeoFlow\GeoCollectionGuard;
use App\Services\GeoFlow\GeoCollectionScheduleService;
use Illuminate\Console\Command;

/**
 * GEO 采集计划/预算/趋势的唯一配置入口（含一键停机）。
 * 所有修改即时落库；--run-now 走与定时复测相同的准入与入库路径。
 */
class GeoFlowGeoSettingsCommand extends Command
{
    protected $signature = 'geoflow:geo:settings
        {project? : 项目 slug；省略则列出全部项目状态}
        {--interval= : 采样间隔分钟；0 取消定时复测}
        {--daily-budget= : 每日最多采样周期数；0 不限}
        {--monthly-budget= : 每月最多采样周期数；0 不限}
        {--max-failures= : 连续失败多少次自动停机}
        {--baseline= : 趋势基线分（0-100）；0 表示清空、下个周期重新定标}
        {--threshold= : 低于基线多少分算退化（默认 0）}
        {--pause : 立即停机，不再产生任何模型调用}
        {--resume : 恢复采样，同时清零连续失败计数}
        {--reason= : 停机原因（配合 --pause）}
        {--run-now : 立即执行一次采样（停机与预算仍然生效）}
        {--json : 状态以 JSON 输出}';

    protected $description = 'Configure GEO sampling schedule, budgets, trend baseline and the stop switch';

    public function handle(GeoCollectionGuard $guard, GeoCollectionScheduleService $service): int
    {
        $slug = trim((string) $this->argument('project'));

        if ($slug === '') {
            return $this->listProjects($guard);
        }

        $project = GeoProject::query()->where('slug', $slug)->first();
        if (! $project) {
            $this->error('GEO project not found: '.$slug);

            return self::FAILURE;
        }

        if ($this->option('pause') && $this->option('resume')) {
            $this->error('--pause 与 --resume 不能同时使用。');

            return self::FAILURE;
        }

        $this->applyOptions($project);

        if ($this->option('run-now')) {
            $result = $service->run($project->fresh(), 'manual', true);
            $this->line($result['ran'] ? '[run] '.$result['message'] : '[skip] '.$result['reason'].' '.$result['message']);
        }

        return $this->showProject($project->fresh(), $guard);
    }

    private function applyOptions(GeoProject $project): void
    {
        if ($this->option('interval') !== null) {
            $interval = max(0, (int) $this->option('interval'));
            $project->collection_interval_minutes = $interval === 0 ? null : $interval;
            $project->collection_next_run_at = $interval === 0 ? null : now();
        }

        if ($this->option('daily-budget') !== null) {
            $project->collection_daily_cycle_limit = max(0, (int) $this->option('daily-budget'));
        }

        if ($this->option('monthly-budget') !== null) {
            $project->collection_monthly_cycle_limit = max(0, (int) $this->option('monthly-budget'));
        }

        if ($this->option('max-failures') !== null) {
            $project->collection_max_failures = max(1, (int) $this->option('max-failures'));
        }

        if ($this->option('threshold') !== null) {
            $project->trend_drop_threshold = min(100, max(0, (int) $this->option('threshold')));
        }

        if ($this->option('baseline') !== null) {
            $baseline = min(100, max(0, (int) $this->option('baseline')));
            $project->trend_baseline_score = $baseline === 0 ? null : $baseline;
            // 重新定标时重置告警状态，避免旧告警掩盖新基线。
            $project->trend_below_streak = 0;
            $project->trend_alerted_at = null;
        }

        if ($this->option('pause')) {
            $reason = trim((string) $this->option('reason'));
            $project->collection_paused_at = now();
            $project->collection_pause_reason = $reason !== '' ? mb_substr($reason, 0, 200) : '人工停机';
        }

        if ($this->option('resume')) {
            $project->collection_paused_at = null;
            $project->collection_pause_reason = null;
            $project->collection_consecutive_failures = 0;
            if ($project->collection_interval_minutes !== null) {
                $project->collection_next_run_at = now();
            }
        }

        $project->save();
    }

    private function listProjects(GeoCollectionGuard $guard): int
    {
        $projects = GeoProject::query()->orderBy('id')->get();
        if ($projects->isEmpty()) {
            $this->info('还没有 GEO 项目。');

            return self::SUCCESS;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($projects->map(fn (GeoProject $p): array => $this->state($p, $guard))->all(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->table(
            ['项目', '间隔(分)', '下次采样', '停机', '连续失败', '今日', '本月', '基线', '低于基线', '告警'],
            $projects->map(function (GeoProject $p) use ($guard): array {
                $dailyUsed = $guard->cyclesSince($p, now()->startOfDay());
                $monthlyUsed = $guard->cyclesSince($p, now()->startOfMonth());

                return [
                    $p->slug,
                    $p->collection_interval_minutes ?? '-',
                    $p->collection_next_run_at?->format('m-d H:i') ?? '-',
                    $p->collection_paused_at !== null ? '是' : '否',
                    $p->collection_consecutive_failures,
                    $dailyUsed.'/'.($p->collection_daily_cycle_limit ?: '∞'),
                    $monthlyUsed.'/'.($p->collection_monthly_cycle_limit ?: '∞'),
                    $p->trend_baseline_score ?? '-',
                    $p->trend_below_streak,
                    $p->trend_alerted_at?->format('m-d H:i') ?? '-',
                ];
            })->all(),
        );

        return self::SUCCESS;
    }

    private function showProject(GeoProject $project, GeoCollectionGuard $guard): int
    {
        $state = $this->state($project, $guard);

        if ($this->option('json')) {
            $this->line((string) json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->line(sprintf('项目 %s（%s）', $state['project'], $state['status']));
        $this->line(sprintf('采样间隔：%s 分钟；下次采样：%s；上次采样：%s', $state['interval_minutes'] ?? '未设置', $state['next_run_at'] ?? '-', $state['last_run_at'] ?? '-'));
        $this->line(sprintf('停机：%s', $state['paused'] ? '是（'.$state['pause_reason'].'）' : '否'));
        $this->line(sprintf('连续失败：%d / 上限 %d', $state['consecutive_failures'], $state['max_failures']));
        $this->line(sprintf('预算：今日 %d/%s；本月 %d/%s', $state['daily']['used'], $state['daily']['limit'] ?: '∞', $state['monthly']['used'], $state['monthly']['limit'] ?: '∞'));
        $this->line(sprintf('趋势：基线 %s；低于基线连续 %d 次；告警时间 %s', $state['trend']['baseline'] ?? '-', $state['trend']['below_streak'], $state['trend']['alerted_at'] ?? '-'));

        return self::SUCCESS;
    }

    /** @return array<string,mixed> */
    private function state(GeoProject $project, GeoCollectionGuard $guard): array
    {
        return [
            'project' => $project->slug,
            'status' => $project->status,
            'interval_minutes' => $project->collection_interval_minutes,
            'next_run_at' => $project->collection_next_run_at?->toDateTimeString(),
            'last_run_at' => $project->collection_last_run_at?->toDateTimeString(),
            'paused' => $project->collection_paused_at !== null,
            'pause_reason' => $project->collection_pause_reason,
            'consecutive_failures' => (int) $project->collection_consecutive_failures,
            'max_failures' => (int) ($project->collection_max_failures ?: 3),
            'daily' => ['used' => $guard->cyclesSince($project, now()->startOfDay()), 'limit' => (int) $project->collection_daily_cycle_limit],
            'monthly' => ['used' => $guard->cyclesSince($project, now()->startOfMonth()), 'limit' => (int) $project->collection_monthly_cycle_limit],
            'trend' => [
                'baseline' => $project->trend_baseline_score,
                'threshold' => (int) $project->trend_drop_threshold,
                'below_streak' => (int) $project->trend_below_streak,
                'alerted_at' => $project->trend_alerted_at?->toDateTimeString(),
            ],
        ];
    }
}
