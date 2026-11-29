<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\AiVisibilityCompetitor;
use App\Models\AiVisibilityTopic;
use App\Models\GeoProject;
use App\Services\GeoFlow\GeoAccessPolicy;
use Illuminate\Console\Command;

/**
 * 把存量无归属记录划归到某个管理员（v2 隔离上线后的回填入口）。
 *
 * 只处理 owner_admin_id 为 null 的记录，不覆盖已有归属；默认只动 GEO 项目，
 * 加 --topics 才动 AI 可见度主题与竞品。生产先跑 --dry-run 记下清单。
 */
class GeoFlowAdoptGeoOwnershipCommand extends Command
{
    protected $signature = 'geoflow:geo:adopt
        {admin : Target admin id, email or username}
        {--topics : Also adopt unowned AI visibility topics and competitors}
        {--dry-run : List affected records without writing}';

    protected $description = 'Backfill owner_admin_id for legacy unowned GEO and AI visibility records';

    public function handle(GeoAccessPolicy $access): int
    {
        $identifier = trim((string) $this->argument('admin'));
        $target = $access->resolveAdmin($identifier);
        if (! $target instanceof Admin) {
            $this->error('目标管理员不存在：'.$identifier);
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $ownerId = (int) $target->getKey();
        $total = 0;

        $projects = GeoProject::query()->whereNull('owner_admin_id')->orderBy('id')->get();
        foreach ($projects as $project) {
            $this->line(sprintf('GEO 项目 #%d %s（%s）', $project->id, $project->slug, $project->brand_name));
            if (! $dryRun) {
                $project->forceFill(['owner_admin_id' => $ownerId])->save();
            }
            $total++;
        }

        if ((bool) $this->option('topics')) {
            foreach (AiVisibilityTopic::query()->whereNull('owner_admin_id')->orderBy('id')->get() as $topic) {
                $this->line(sprintf('AI 可见度主题 #%d %s', $topic->id, $topic->name));
                if (! $dryRun) {
                    $topic->forceFill(['owner_admin_id' => $ownerId])->save();
                }
                $total++;
            }

            foreach (AiVisibilityCompetitor::query()->whereNull('owner_admin_id')->orderBy('id')->get() as $competitor) {
                $this->line(sprintf('AI 可见度竞品 #%d %s', $competitor->id, $competitor->name));
                if (! $dryRun) {
                    $competitor->forceFill(['owner_admin_id' => $ownerId])->save();
                }
                $total++;
            }
        }

        $this->info(sprintf(
            '%s %d 条记录 -> %s%s',
            $dryRun ? '将划归' : '已划归',
            $total,
            $access->label($target),
            $dryRun ? '（dry-run，未写入）' : '',
        ));

        return self::SUCCESS;
    }
}
