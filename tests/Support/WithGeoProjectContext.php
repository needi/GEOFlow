<?php

namespace Tests\Support;

use App\Models\Admin;
use App\Models\DistributionChannel;
use App\Models\GeoProject;
use App\Models\Article;
use App\Models\HostedSiteProfile;
use App\Models\KnowledgeBase;
use App\Models\Topic;
use App\Models\Task;

/**
 * 旧用例没有“运营项目”概念；后台加了项目门卫后，凡是走 articles/tasks/topics/
 * knowledge-bases 等页面的测试都需要一个带托管站点的项目并在会话里选中。
 *
 * 用法：在测试类里 use WithGeoProjectContext; 之后 $this->actingAs($admin)
 * 会自动建好项目、绑定托管站点并写入 session('geo_project_id')；
 * 需要给夹具数据挂项目时用 $this->geoProjectId()。
 */
trait WithGeoProjectContext
{
    private static int $geoProjectFixtureSequence = 0;

    protected ?GeoProject $geoProjectFixture = null;

    protected ?Task $geoTaskFixture = null;

    public function actingAs($user, $guard = null)
    {
        if ($user instanceof Admin) {
            $project = $this->geoProjectFixture();
            if ((int) $project->owner_admin_id !== (int) $user->id) {
                $project->forceFill(['owner_admin_id' => $user->id])->save();
            }
            $this->withSession(['geo_project_id' => $project->id]);
        }

        return parent::actingAs($user, $guard);
    }

    protected function geoProjectFixture(): GeoProject
    {
        if ($this->geoProjectFixture instanceof GeoProject) {
            return $this->geoProjectFixture;
        }

        self::$geoProjectFixtureSequence++;
        $suffix = self::$geoProjectFixtureSequence.'-'.substr(sha1(static::class.microtime(true)), 0, 6);
        $hostname = 'project-'.$suffix.'.example.test';

        $project = GeoProject::query()->create([
            'name' => '项目门卫测试项目'.$suffix,
            'slug' => 'project-gate-'.$suffix,
            'brand_name' => '项目门卫测试项目',
            'status' => 'active',
        ]);

        $channel = DistributionChannel::query()->create([
            'name' => '项目门卫测试站点'.$suffix,
            'domain' => $hostname,
            'endpoint_url' => 'https://'.$hostname,
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE,
            'status' => DistributionChannel::STATUS_PAUSED,
        ]);

        $ownerId = Admin::query()->orderBy('id')->value('id');
        if ($ownerId) {
            $project->forceFill(['owner_admin_id' => (int) $ownerId])->save();
        }

        HostedSiteProfile::query()->create([
            'distribution_channel_id' => $channel->id,
            'geo_project_id' => $project->id,
            'hostname' => $hostname,
            'root_domain' => 'example.test',
        ]);

        return $this->geoProjectFixture = $project;
    }

    /**
     * 夹具直接 Task/Article/KnowledgeBase::create() 时自动挂到测试项目，
     * 免去逐个用例补 geo_project_id。
     */
    protected function setUpWithGeoProjectContext(): void
    {
        $attach = function ($model): void {
            if (empty($model->geo_project_id)) {
                $model->geo_project_id = $this->geoProjectId();
            }
        };

        Task::creating($attach);
        Article::creating($attach);
        KnowledgeBase::creating($attach);
        Topic::creating($attach);
    }

    protected function geoTask(array $attributes = []): Task
    {
        if ($this->geoTaskFixture instanceof Task) {
            return $this->geoTaskFixture;
        }

        self::$geoProjectFixtureSequence++;

        return $this->geoTaskFixture = Task::query()->create(array_merge([
            'geo_project_id' => $this->geoProjectId(),
            'name' => '项目门卫测试任务'.self::$geoProjectFixtureSequence,
            'status' => 'active',
            'schedule_enabled' => 0,
            'content_type' => 'article',
            'target_site_key' => 'primary',
        ], $attributes));
    }

    protected function geoTaskId(): int
    {
        return (int) $this->geoTask()->id;
    }

    /**
     * 把测试项目的归属改成指定管理员（API Token 场景需要 token 所属人就是项目归属人）。
     */
    protected function geoProjectFor(Admin $admin): GeoProject
    {
        $project = $this->geoProjectFixture();
        if ((int) $project->owner_admin_id !== (int) $admin->id) {
            $project->forceFill(['owner_admin_id' => $admin->id])->save();
        }

        return $project;
    }

    protected function geoProjectId(): int
    {
        return (int) $this->geoProjectFixture()->id;
    }
}
