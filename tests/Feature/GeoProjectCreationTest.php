<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\DistributionChannel;
use App\Models\GeoProject;
use App\Models\GeoQuerySet;
use App\Models\GeoSourceTarget;
use App\Models\HostedSiteProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GeoProjectCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('geoflow.hosted_sites.enabled', true);
        config()->set('geoflow.hosted_sites.root_domains', ['sites.test', 'example.test', 'example.org']);
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'username' => 'geo-project-creator',
            'email' => 'geo-project-creator@example.test',
            'display_name' => 'GEO Project Creator',
            'password' => 'test-password',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
    }

    public function test_unconfigured_domain_returns_form_error_without_creating_project(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->from(route('admin.geo.projects.create'))
            ->post(route('admin.geo.projects.store'), [
                'name' => 'Invalid domain project',
                'domain_label' => 'invalid',
                'root_domain' => 'example.com',
                'site_name' => 'Invalid domain site',
                'site_description' => 'Invalid domain description.',
                'locale' => 'zh-CN',
            ])
            ->assertRedirect(route('admin.geo.projects.create'))
            ->assertSessionHasErrors(['root_domain']);

        $this->assertDatabaseMissing('geo_projects', ['slug' => 'invalid-domain-project']);
        $this->assertDatabaseMissing('distribution_channels', ['domain' => 'invalid.example.com']);
    }

    public function test_project_creation_with_legacy_hosted_root_and_hosted_serving_disabled(): void
    {
        config()->set('geoflow.hosted_sites.enabled', false);
        config()->set('geoflow.hosted_sites.root_domains', ['sites.example.test']);

        $this->actingAs($this->admin(), 'admin');
        $form = route('admin.geo.projects.create');
        $store = route('admin.geo.projects.store');
        $fields = [
            'name' => '旧根域回归项目',
            'slug' => 'legacy-root-regression',
            'domain_label' => 'legacy-root-regression',
            'site_name' => '旧根域回归站点',
            'site_description' => '验证旧托管根域配置下的项目创建。',
            'locale' => 'zh-CN',
        ];

        $this->get($form)->assertOk()->assertSee('value="sites.example.test"', false);
        $this->from($form)->post($store, $fields + ['root_domain' => 'example.test'])
            ->assertRedirect($form)->assertSessionHasErrors(['root_domain']);
        $this->assertDatabaseMissing('geo_projects', ['slug' => $fields['slug']]);

        $detail = route('admin.geo.projects.show', ['project' => $fields['slug']]);
        $this->post($store, $fields + ['root_domain' => 'sites.example.test'])->assertRedirect($detail);
        $project = GeoProject::query()->where('slug', $fields['slug'])->firstOrFail();
        $this->assertDatabaseHas('hosted_site_profiles', [
            'geo_project_id' => $project->id,
            'hostname' => 'legacy-root-regression.sites.example.test',
            'serving_status' => HostedSiteProfile::SERVING_MAINTENANCE,
        ]);
        $this->get($detail)->assertOk();
    }

    public function test_project_and_hosted_site_are_created_together_for_configured_domain(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin, 'admin')
            ->post(route('admin.geo.projects.store'), [
                'name' => 'Frontend Acceptance Project',
                'domain_label' => 'frontend-acceptance',
                'root_domain' => 'example.test',
                'site_name' => 'Front Acceptance Site',
                'site_description' => 'Acceptance website description.',
                'locale' => 'zh-CN',
            ]);

        $project = GeoProject::query()->where('slug', 'frontend-acceptance-project')->firstOrFail();
        $channel = DistributionChannel::query()
            ->where('domain', 'frontend-acceptance.example.test')
            ->where('channel_type', DistributionChannel::TYPE_HOSTED_SITE)
            ->firstOrFail();

        $response->assertRedirect(route('admin.geo.projects.show', ['project' => $project->slug]));
        $this->assertDatabaseHas('hosted_site_profiles', [
            'distribution_channel_id' => $channel->id,
            'geo_project_id' => $project->id,
            'hostname' => 'frontend-acceptance.example.test',
            'root_domain' => 'example.test',
            'serving_status' => HostedSiteProfile::SERVING_MAINTENANCE,
        ]);
        $this->assertSame([$channel->domain], $project->target_domains);
        $this->assertSame(DistributionChannel::STATUS_PAUSED, $channel->status);
        $this->assertSame('Front Acceptance Site', $channel->site_settings['site_name']);
        $this->assertSame('Acceptance website description.', $channel->site_settings['site_description']);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.tasks.index', ['project_id' => $project->id]))
            ->assertOk()
            ->assertDontSee('此运营项目尚未绑定站点')
            ->assertDontSee('请先选择运营项目');
    }

    public function test_chinese_project_name_without_slug_gets_generated_identifier(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.geo.projects.store'), [
                'name' => '煜颖科技',
                'domain_label' => 'yuyan-'.strtolower(bin2hex(random_bytes(3))),
                'root_domain' => 'example.test',
                'site_name' => '平邑煜颖科技',
                'site_description' => '网络传媒公司，geo，视频带货，京东，电商',
                'locale' => 'zh-CN',
            ])
            ->assertSessionHasNoErrors();

        $project = GeoProject::query()->where('name', '煜颖科技')->firstOrFail();
        $this->assertMatchesRegularExpression('/^project-[a-z0-9]{8}$/', $project->slug);
        $this->assertSame('煜颖科技', $project->brand_name);
        $this->assertFalse(GeoProject::query()->where('slug', 'project-'.substr($project->slug, -8))->whereKeyNot($project->id)->exists());
    }

    public function test_project_workbench_creates_query_sets_and_source_targets_in_project_scope(): void
    {
        $admin = $this->admin();
        $project = GeoProject::query()->create([
            'name' => 'Workbench Project',
            'slug' => 'workbench-project',
            'brand_name' => 'Workbench Brand',
            'target_locales' => ['zh-CN'],
            'target_domains' => ['workbench.example.test'],
            'status' => 'active',
            'owner_admin_id' => $admin->id,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.geo.projects.query-sets.store', $project->slug), [
                'name' => 'Brand queries',
                'locale' => 'zh-CN',
                'intent' => 'brand',
                'queries' => "品牌怎么样？\n  产品介绍  \n品牌怎么样？",
            ])
            ->assertRedirect(route('admin.geo.projects.show', $project->slug).'#query-sets');

        $set = GeoQuerySet::query()->where('geo_project_id', $project->id)->firstOrFail();
        $this->assertSame(2, $set->queries()->count());

        $this->actingAs($admin, 'admin')
            ->post(route('admin.geo.projects.source-targets.store', $project->slug), [
                'domain' => 'Example.COM',
                'name' => 'Example',
                'authority_tier' => 'high',
                'source_type' => 'official',
                'selection_reason' => 'Official company site',
            ])
            ->assertRedirect(route('admin.geo.projects.show', $project->slug).'#source-targets');

        $this->assertDatabaseHas('geo_source_targets', [
            'geo_project_id' => $project->id,
            'domain' => 'example.com',
            'name' => 'Example',
        ]);

        $otherProject = GeoProject::query()->create([
            'name' => 'Other Workbench Project',
            'slug' => 'other-workbench-project',
            'brand_name' => 'Other Brand',
            'target_locales' => ['zh-CN'],
            'target_domains' => ['other.example.test'],
            'status' => 'active',
            'owner_admin_id' => $admin->id,
        ]);
        $this->actingAs($admin, 'admin')
            ->post(route('admin.geo.projects.source-targets.store', $otherProject->slug), [
                'domain' => 'example.com',
                'authority_tier' => 'high',
                'source_type' => 'official',
            ])
            ->assertRedirect(route('admin.geo.projects.show', $otherProject->slug).'#source-targets');
        $this->assertSame(2, GeoSourceTarget::query()->where('domain', 'example.com')->count());

        $this->actingAs($admin, 'admin')
            ->post(route('admin.geo.projects.source-targets.store', $project->slug), [
                'domain' => 'example.com',
                'authority_tier' => 'high',
                'source_type' => 'official',
            ])
            ->assertSessionHasErrors(['source_domain']);
    }

    public function test_duplicate_project_name_and_domain_are_rejected_as_registered(): void
    {
        $admin = $this->admin();
        $existing = GeoProject::query()->create([
            'name' => 'Already Registered Project',
            'slug' => 'already-registered-project',
            'brand_name' => 'Registered Brand',
            'target_locales' => ['zh-CN'],
            'target_domains' => ['used.example.test'],
            'status' => 'active',
        ]);
        $channel = DistributionChannel::query()->create([
            'name' => 'Used Site',
            'domain' => 'used.example.test',
            'endpoint_url' => 'https://used.example.test',
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE,
            'status' => DistributionChannel::STATUS_PAUSED,
        ]);
        HostedSiteProfile::query()->create([
            'distribution_channel_id' => $channel->id,
            'geo_project_id' => $existing->id,
            'hostname' => 'used.example.test',
            'root_domain' => 'example.test',
            'topic' => 'Registered Brand',
            'locale' => 'zh_CN',
            'timezone' => 'Asia/Shanghai',
            'daily_publish_limit' => 3,
            'publish_weight' => 100,
            'min_publish_interval_minutes' => 360,
            'min_articles_before_index' => 10,
            'serving_status' => HostedSiteProfile::SERVING_MAINTENANCE,
        ]);

        $payload = [
            'name' => 'Already Registered Project',
            'domain_label' => 'new-name',
            'root_domain' => 'example.test',
            'site_name' => 'Another Site',
            'site_description' => 'Another description.',
            'locale' => 'zh-CN',
        ];
        $this->actingAs($admin, 'admin')
            ->from(route('admin.geo.projects.create'))
            ->post(route('admin.geo.projects.store'), $payload)
            ->assertRedirect(route('admin.geo.projects.create'))
            ->assertSessionHasErrors(['name' => '已注册，请换一个项目/品牌名称或项目标识。']);

        $payload['name'] = 'A New Project Name';
        $payload['domain_label'] = 'used';
        $this->actingAs($admin, 'admin')
            ->from(route('admin.geo.projects.create'))
            ->post(route('admin.geo.projects.store'), $payload)
            ->assertRedirect(route('admin.geo.projects.create'))
            ->assertSessionHasErrors(['domain_label' => '已注册，请换一个域名。']);

        $this->assertSame(1, GeoProject::query()->count());
        $this->assertSame(1, DistributionChannel::query()->count());
    }

    public function test_primary_admin_host_wins_over_matching_hosted_root_suffix(): void
    {
        config()->set('geoflow.hosted_sites.primary_hosts', ['geo.example.test']);

        $resolver = app(\App\Services\Site\HostedSiteResolver::class);

        $this->assertTrue($resolver->isPrimaryHost('geo.example.test'));
        $this->assertSame('example.test', $resolver->rootDomainFor('geo.example.test'));
        $this->assertSame('example.test', $resolver->rootDomainFor('gaoshan.example.test'));
        $this->assertSame('example.org', $resolver->rootDomainFor('gaoshan.example.org'));
    }

    public function test_isodo_cn_is_an_available_fixed_domain_suffix(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.geo.projects.store'), [
                'name' => 'Isodo Domain Project',
                'domain_label' => 'gaoshan',
                'root_domain' => 'example.org',
                'site_name' => 'Isodo Domain Site',
                'site_description' => 'Isodo domain test website.',
                'locale' => 'zh-CN',
            ])
            ->assertRedirect(route('admin.geo.projects.show', ['project' => 'isodo-domain-project']));

        $this->assertDatabaseHas('hosted_site_profiles', [
            'hostname' => 'gaoshan.example.org',
            'root_domain' => 'example.org',
        ]);
    }
}
