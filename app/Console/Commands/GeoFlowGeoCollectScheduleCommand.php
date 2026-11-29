<?php

namespace App\Console\Commands;

use App\Models\GeoProject;
use App\Services\GeoFlow\GeoCollectionGuard;
use App\Services\GeoFlow\GeoCollectionScheduleService;
use Illuminate\Console\Command;

/**
 * 定时复测入口（由 schedule:work 每分钟触发）：
 * 只处理设置了采样间隔且状态 active 的项目；准入判定不通过时不建周期、不调用模型。
 */
class GeoFlowGeoCollectScheduleCommand extends Command
{
    protected $signature = 'geoflow:geo:schedule
        {--project= : 只处理指定项目 slug}
        {--force : 忽略 next_run_at 立即采样（停机与预算限制仍然生效）}
        {--dry-run : 只打印准入判定，不建周期、不调用模型}';

    protected $description = 'Run due GEO visibility sampling cycles with budget, rate and stop guards';

    public function handle(GeoCollectionGuard $guard, GeoCollectionScheduleService $service): int
    {
        $slug = trim((string) $this->option('project'));
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        $query = GeoProject::query()->where('status', 'active')->orderBy('id');
        if ($slug !== '') {
            $query->where('slug', $slug);
        } else {
            // 全局扫描只跑已排期项目，避免每轮刷一堆「未排期」日志。
            $query->whereNotNull('collection_interval_minutes');
        }

        $projects = $query->get();
        if ($projects->isEmpty()) {
            $this->info('没有到期需要复测的 GEO 项目。');

            return self::SUCCESS;
        }

        if (! $dryRun) {
            $stale = $service->reapStaleCycles();
            if ($stale > 0) {
                $this->warn(sprintf('已把 %d 个中断残留的 running 周期标记为 failed。', $stale));
            }
        }

        $ran = 0;
        $skipped = 0;

        foreach ($projects as $project) {
            if ($dryRun) {
                $decision = $guard->decide($project, $force);
                $this->line(sprintf('[%s] %s：%s', $decision['allowed'] ? 'would-run' : 'skip', $project->slug, $decision['allowed'] ? '准入通过' : $decision['reason'].' '.$decision['message']));
                continue;
            }

            $result = $service->run($project, 'schedule', $force);
            if ($result['ran']) {
                $ran++;
                $this->info(sprintf('[run] %s：%s', $project->slug, $result['message']));
            } else {
                $skipped++;
                $this->line(sprintf('[skip] %s：%s %s', $project->slug, $result['reason'], $result['message']));
            }
        }

        if (! $dryRun) {
            $this->info(sprintf('本轮完成：执行 %d 个，跳过 %d 个。', $ran, $skipped));
        }

        return self::SUCCESS;
    }
}
