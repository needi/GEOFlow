<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\GeoProject;
use App\Services\GeoFlow\GeoAccessPolicy;
use Illuminate\Console\Command;

/**
 * 转移 GEO 项目的归属管理员。
 *
 * 这是唯一允许改 owner_admin_id 的入口：不做隐式接管，转移前打印原归属，
 * 生产上先用 --dry-run 看影响面。
 */
class GeoFlowAssignProjectOwnerCommand extends Command
{
    protected $signature = 'geoflow:geo:assign
        {project : GEO project slug}
        {admin? : Target admin id, email or username}
        {--none : Clear ownership so only super admins can see the project}
        {--dry-run : Print the change without writing it}';

    protected $description = 'Assign or clear the owner admin of a GEO project';

    public function handle(GeoAccessPolicy $access): int
    {
        $slug = trim((string) $this->argument('project'));
        $project = GeoProject::query()->where('slug', $slug)->first();
        if (! $project) {
            $this->error('GEO project not found: '.$slug);
            return self::FAILURE;
        }

        $identifier = trim((string) $this->argument('admin'));
        $clear = (bool) $this->option('none');
        if ($clear && $identifier !== '') {
            $this->error('要么给目标管理员，要么用 --none 清空，不能同时指定。');
            return self::FAILURE;
        }
        if (! $clear && $identifier === '') {
            $this->error('缺少目标管理员：传 ID/邮箱/用户名，或加 --none 清空归属。');
            return self::FAILURE;
        }

        $target = null;
        if (! $clear) {
            $target = $access->resolveAdmin($identifier);
            if (! $target instanceof Admin) {
                $this->error('目标管理员不存在：'.$identifier);
                return self::FAILURE;
            }
        }

        $before = $this->describeOwner($project, $access);
        $after = $target instanceof Admin ? $access->label($target) : '未分配（仅超级管理员可见）';
        $this->line(sprintf('%s: %s -> %s', $project->slug, $before, $after));

        if ((bool) $this->option('dry-run')) {
            $this->info('dry-run：未写入。');
            return self::SUCCESS;
        }

        $project->forceFill(['owner_admin_id' => $target?->getKey()])->save();
        $this->info(sprintf('已更新项目 #%d 归属。', $project->id));

        return self::SUCCESS;
    }

    private function describeOwner(GeoProject $project, GeoAccessPolicy $access): string
    {
        $owner = $project->owner;

        return $owner instanceof Admin ? $access->label($owner) : '未分配';
    }
}
