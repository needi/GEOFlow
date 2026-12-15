<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AiVisibilityCompetitor;
use App\Models\AiVisibilityTopic;
use App\Models\GeoAction;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\HostedSiteProfile;
use App\Models\GeoQuerySet;
use App\Models\GeoQuery;
use App\Models\GeoSourceTarget;
use App\Models\GeoActionApprovalLog;
use App\Models\Article;
use App\Services\GeoFlow\GeoActionDraftService;
use App\Services\GeoFlow\GeoAccessPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A 方案（账号级隔离）验收：
 * 1) schema v2 幂等补 owner_admin_id；
 * 2) 查询侧按 owner 过滤，存量 null 只对超级管理员可见；
 * 3) CLI 越权在采样前失败，不消耗模型额度；
 * 4) 归属转移/回填有显式入口。
 */
class GeoFlowGeoIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);
    }

    private function makeAdmin(string $handle, string $role = 'admin'): Admin
    {
        return Admin::query()->create([
            'username' => $handle,
            'email' => $handle.'@example.com',
            'display_name' => $handle,
            'password' => 'password',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function makeProject(string $slug, ?int $ownerId): GeoProject
    {
        return GeoProject::query()->create([
            'name' => $slug,
            'slug' => $slug,
            'brand_name' => $slug.' brand',
            'target_locales' => ['zh-CN'],
            'target_domains' => [],
            'status' => 'active',
            'owner_admin_id' => $ownerId,
        ]);
    }

    private function bindHostedSite(GeoProject $project, string $hostname): void
    {
        $channel = \App\Models\DistributionChannel::query()->create([
            'name' => $hostname,
            'domain' => $hostname,
            'endpoint_url' => 'https://'.$hostname,
            'channel_type' => \App\Models\DistributionChannel::TYPE_HOSTED_SITE,
            'front_mode' => 'rewrite',
            'site_settings' => [],
            'channel_config' => [],
            'status' => 'paused',
        ]);
        HostedSiteProfile::query()->create([
            'distribution_channel_id' => $channel->id,
            'geo_project_id' => $project->id,
            'hostname' => $hostname,
            'root_domain' => $hostname,
        ]);
    }

    public function test_content_operational_routes_require_a_valid_project_and_hide_cross_project_ids(): void
    {
        $admin = $this->makeAdmin('content-isolation-root', 'super_admin');
        $projectA = $this->makeProject('content-a', $admin->id);
        $projectB = $this->makeProject('content-b', $admin->id);
        $this->bindHostedSite($projectA, 'content-a.test');
        $this->bindHostedSite($projectB, 'content-b.test');

        $category = \App\Models\Category::query()->create(['name' => 'isolated-category', 'slug' => 'isolated-category']);
        $author = \App\Models\Author::query()->create(['name' => 'isolated-author']);
        $articleA = Article::query()->create(['title' => 'A 项目私有文章', 'slug' => 'article-a', 'content' => 'A 内容', 'category_id' => $category->id, 'author_id' => $author->id, 'geo_project_id' => $projectA->id]);
        $articleB = Article::query()->create(['title' => 'B 项目文章', 'slug' => 'article-b', 'content' => 'B 内容', 'category_id' => $category->id, 'author_id' => $author->id, 'geo_project_id' => $projectB->id]);
        $knowledgeA = \App\Models\KnowledgeBase::query()->create(['name' => 'A 项目知识库', 'geo_project_id' => $projectA->id]);

        $session = [Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version, 'geo_project_id' => $projectB->id];
        $this->withSession($session)->actingAs($admin, 'admin')
            ->get(route('admin.articles.index'))
            ->assertOk()
            ->assertDontSee('A 项目私有文章')
            ->assertSee('B 项目文章');
        $this->withSession($session)->actingAs($admin, 'admin')
            ->get(route('admin.articles.edit', $articleA->id))
            ->assertNotFound();
        $this->withSession($session)->actingAs($admin, 'admin')
            ->get(route('admin.knowledge-bases.detail', $knowledgeA->id))
            ->assertNotFound();
        $this->withSession($session)->actingAs($admin, 'admin')
            ->get(route('admin.articles.edit', $articleB->id))
            ->assertOk();
    }

    public function test_admin_can_select_an_owned_geo_project(): void
    {
        $admin = $this->makeAdmin('project-select-admin', 'super_admin');
        $project = $this->makeProject('project-select-owned', null);

        $this->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version])
            ->actingAs($admin, 'admin')
            ->post(route('admin.geo.projects.select'), ['project_id' => $project->id])
            ->assertRedirect();

        $this->assertSame($project->id, session('geo_project_id'));
    }

    public function test_switch_project_from_an_explicit_content_url_goes_to_the_new_project(): void
    {
        config()->set('geoflow.admin_ui_v3_enabled', true);
        $admin = $this->makeAdmin('switch-content-admin');
        $old = $this->makeProject('switch-old', $admin->id);
        $new = $this->makeProject('switch-new', $admin->id);
        $foreign = $this->makeProject('switch-foreign', null);
        $this->bindHostedSite($old, 'switch-old.test');
        $this->bindHostedSite($new, 'switch-new.test');

        $this->actingAs($admin, 'admin')->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version]);
        $oldUrl = route('admin.articles.index', ['project_id' => $old->id]);
        $newUrl = route('admin.articles.index', ['project_id' => $new->id]);
        $this->get(route('admin.articles.index'))->assertOk()->assertSee($newUrl, false)->assertDontSee($foreign->name);
        $this->get($oldUrl)->assertOk()->assertSee('name="return_route" value="admin.articles.index"', false);
        $this->from($oldUrl)->post(route('admin.geo.projects.select'), [
            'project_id' => $new->id,
            'return_route' => 'admin.articles.index',
        ])->assertRedirect($newUrl)->assertSessionHas('geo_project_id', $new->id);
        $this->get($newUrl)->assertOk()->assertSee('switch-new');
        $this->from($oldUrl)->post(route('admin.geo.projects.select'), [
            'project_id' => $foreign->id,
            'return_route' => 'admin.articles.index',
        ])->assertNotFound()->assertSessionHas('geo_project_id', $new->id);
    }

    public function test_materials_knowledge_stats_and_links_follow_the_authorized_project(): void
    {
        $admin = $this->makeAdmin('materials-scope-admin');
        $a = $this->makeProject('materials-scope-a', $admin->id);
        $b = $this->makeProject('materials-scope-b', null);
        $this->bindHostedSite($a, 'materials-scope-a.test');
        $this->bindHostedSite($b, 'materials-scope-b.test');
        foreach ([$a->id, $b->id, null] as $i => $projectId) {
            \App\Models\KnowledgeBase::query()->create(['name' => 'Materials KB '.$i, 'geo_project_id' => $projectId]);
        }

        $this->actingAs($admin, 'admin')->withSession([Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version]);
        $this->get(route('admin.materials.index'))->assertOk()->assertViewHas('stats', fn ($stats) => $stats['knowledge_bases'] === 0);
        $params = ['project_id' => $a->id];
        $this->get(route('admin.materials.index', $params))->assertOk()
            ->assertViewHas('stats', fn ($stats) => $stats['knowledge_bases'] === 1)
            ->assertSee(route('admin.knowledge-bases.index', $params), false)
            ->assertSee(route('admin.knowledge-bases.create', $params), false)
            ->assertSee('共享素材');
        $this->get(route('admin.knowledge-bases.index', $params))->assertOk()->assertSee('Materials KB 0')->assertDontSee('Materials KB 1');
        $this->get(route('admin.materials.index', ['project_id' => $b->id]))->assertNotFound();
    }

    public function test_project_content_entry_pages_explain_missing_selection_and_missing_site(): void
    {
        $admin = $this->makeAdmin('content-entry-admin', 'super_admin');
        $project = $this->makeProject('content-entry-project', null);
        $this->actingAs($admin, 'admin')->withSession([
            Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version,
        ]);

        $routes = [
            'admin.tasks.index', 'admin.tasks.create',
            'admin.articles.index', 'admin.articles.create',
            'admin.knowledge-bases.index', 'admin.knowledge-bases.create',
            'admin.topics.index', 'admin.topics.create',
        ];
        foreach ($routes as $route) {
            $this->get(route($route))->assertOk()->assertSee('请先选择运营项目');
        }
        $this->withSession(['geo_project_id' => $project->id]);
        foreach ($routes as $route) {
            $this->get(route($route))->assertOk()->assertSee('此运营项目尚未绑定站点');
        }
    }

    public function test_unbound_project_shows_guidance_in_article_and_knowledge_base_pages(): void
    {
        $admin = $this->makeAdmin('unbound-content-admin', 'super_admin');
        $project = $this->makeProject('unbound-content-project', null);

        $this->withSession([
            Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version,
            'geo_project_id' => $project->id,
        ])->actingAs($admin, 'admin')
            ->get(route('admin.articles.index'))
            ->assertOk()
            ->assertSee('此运营项目尚未绑定站点')
            ->assertSee('查看 GEO 项目');

        $this->withSession([
            Admin::AUTH_VERSION_SESSION_KEY => (int) $admin->auth_version,
            'geo_project_id' => $project->id,
        ])->actingAs($admin, 'admin')
            ->get(route('admin.knowledge-bases.index'))
            ->assertOk()
            ->assertSee('此运营项目尚未绑定站点');
    }

    public function test_background_content_ids_cannot_cross_selected_project(): void
    {
        $adminA = $this->makeAdmin('content-owner-a');
        $adminB = $this->makeAdmin('content-owner-b');
        $projectA = $this->makeProject('background-content-a', $adminA->id);
        $projectB = $this->makeProject('background-content-b', $adminB->id);
        $this->bindHostedSite($projectA, 'background-a.test');
        $this->bindHostedSite($projectB, 'background-b.test');

        $category = \App\Models\Category::query()->create(['name' => 'background-category', 'slug' => 'background-category']);
        $author = \App\Models\Author::query()->create(['name' => 'background-author']);
        $article = Article::query()->create([
            'title' => 'A private background article', 'slug' => 'background-article-a', 'content' => 'Original content',
            'category_id' => $category->id, 'author_id' => $author->id, 'geo_project_id' => $projectA->id,
        ]);
        $task = \App\Models\Task::query()->create([
            'name' => 'A private background task', 'status' => 'paused', 'target_site_key' => 'hosted:1',
            'geo_project_id' => $projectA->id,
        ]);
        $topic = \App\Models\Topic::factory()->create([
            'site_key' => 'primary', 'geo_project_id' => $projectA->id,
        ]);
        $knowledge = \App\Models\KnowledgeBase::query()->create([
            'name' => 'A private background knowledge', 'content' => 'Original knowledge', 'geo_project_id' => $projectA->id,
        ]);

        $session = [Admin::AUTH_VERSION_SESSION_KEY => (int) $adminB->auth_version, 'geo_project_id' => $projectB->id];
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->get(route('admin.articles.edit', $article->id))->assertNotFound();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->put(route('admin.articles.update', $article->id), ['title' => 'Tampered'])->assertNotFound();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->post(route('admin.articles.batch.delete'), ['article_ids' => [$article->id]])->assertNotFound();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->get(route('admin.tasks.edit', $task->id))->assertNotFound();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->post(route('admin.tasks.toggle-status', $task->id))->assertNotFound();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->post(route('admin.tasks.delete', $task->id))->assertNotFound();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->get(route('admin.topics.edit', $topic->id))->assertNotFound();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->post(route('admin.topics.action', ['topic' => $topic->id, 'action' => 'trash']))->assertNotFound();
        $model = new \App\Models\AiModel(['name' => 'background-test-model', 'model_id' => 'test-chat', 'model_type' => 'chat', 'api_url' => 'https://api.example.test/v1', 'api_key' => 'test-secret', 'status' => 'active', 'daily_limit' => 0]);
        $model->save();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->post(route('admin.topics.bulk'), [
                'topic_ids' => [$topic->id], 'action' => 'generate', 'versions' => [$topic->id => ['draft' => 1]],
                'request_id' => (string) \Illuminate\Support\Str::uuid(), 'model_id' => $model->id,
            ])->assertNotFound();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->get(route('admin.knowledge-bases.detail', $knowledge->id))->assertNotFound();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->get(route('admin.knowledge-bases.facts.index', $knowledge->id))->assertNotFound();
        $this->withSession($session)->actingAs($adminB, 'admin')
            ->put(route('admin.knowledge-bases.detail.update', $knowledge->id), [
                'name' => 'Tampered', 'content' => 'Tampered', 'file_type' => 'markdown',
            ])->assertNotFound();

        $this->assertSame('A private background article', $article->fresh()->title);
        $this->assertSame('A private background task', $task->fresh()->name);
        $this->assertNull($topic->fresh()->deleted_at);
        $this->assertSame('A private background knowledge', $knowledge->fresh()->name);
        $this->assertSame('Original knowledge', $knowledge->fresh()->content);
    }

    public function test_schema_v2_adds_owner_column_idempotently(): void
    {
        foreach (['geo_projects', 'ai_visibility_topics', 'ai_visibility_competitors'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'owner_admin_id'), $table.' 缺少 owner_admin_id');
        }

        // 重复安装不应报错，也不应重复加列
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);
        $this->artisan('geoflow:geo:schema', ['--status' => true])
            ->expectsOutputToContain('installed version: 10')
            ->assertExitCode(0);
    }

    public function test_create_project_sets_and_rejects_owner(): void
    {
        $owner = $this->makeAdmin('owner-a');

        $this->artisan('geoflow:geo:project', [
            'name' => 'Pingyi Agri',
            'brand' => 'Pingyi',
            '--slug' => 'pingyi',
            '--owner' => (string) $owner->id,
        ])->assertExitCode(0);

        $this->assertSame($owner->id, GeoProject::query()->where('slug', 'pingyi')->value('owner_admin_id'));

        $this->artisan('geoflow:geo:project', [
            'name' => 'Ghost',
            'brand' => 'Ghost',
            '--slug' => 'ghost',
            '--owner' => 'nobody@example.com',
        ])->assertExitCode(1);

        $this->assertNull(GeoProject::query()->where('slug', 'ghost')->first());
    }

    public function test_visible_scope_filters_by_owner_and_hides_unowned_from_ordinary_admin(): void
    {
        $adminA = $this->makeAdmin('admin-a');
        $adminB = $this->makeAdmin('admin-b');
        $super = $this->makeAdmin('root', 'super_admin');

        $projectA = $this->makeProject('proj-a', $adminA->id);
        $projectB = $this->makeProject('proj-b', $adminB->id);
        $legacy = $this->makeProject('proj-legacy', null);

        $this->assertSame(['proj-a'], GeoProject::query()->visibleTo($adminA)->pluck('slug')->all());
        $this->assertSame(['proj-b'], GeoProject::query()->visibleTo($adminB)->pluck('slug')->all());
        $this->assertCount(3, GeoProject::query()->visibleTo($super)->get());
        $this->assertCount(3, GeoProject::query()->visibleTo(null)->get(), 'null 是系统上下文，必须看全部');

        $this->assertTrue($projectA->isOwnedBy($adminA));
        $this->assertFalse($legacy->isOwnedBy($adminA));
    }

    public function test_policy_denies_cross_owner_management(): void
    {
        $adminA = $this->makeAdmin('admin-a');
        $adminB = $this->makeAdmin('admin-b');
        $super = $this->makeAdmin('root', 'super_admin');
        $project = $this->makeProject('proj-a', $adminA->id);

        $policy = app(GeoAccessPolicy::class);
        $this->assertTrue($policy->canManage($adminA, $project));
        $this->assertFalse($policy->canManage($adminB, $project));
        $this->assertTrue($policy->canManage($super, $project));
        $this->assertTrue($policy->canManage(null, $project));

        $this->expectException(AuthorizationException::class);
        $policy->assertCanManage($adminB, $project, 'GEO 项目');
    }

    public function test_collect_refuses_foreign_project_before_sampling(): void
    {
        $adminA = $this->makeAdmin('admin-a');
        $adminB = $this->makeAdmin('admin-b');
        $this->makeProject('proj-a', $adminA->id);

        $this->artisan('geoflow:geo:collect', [
            'project' => 'proj-a',
            'queries' => ['平邑县农产品供应商有哪些'],
            '--as' => (string) $adminB->id,
        ])->assertExitCode(1);

        $this->assertSame(0, \App\Models\AiVisibilityRun::query()->count(), '越权必须在采样前失败');
        $this->assertSame(0, \App\Models\GeoObservation::query()->count());
    }

    public function test_query_registration_is_project_scoped_and_inactive_queries_are_excluded(): void
    {
        $owner = $this->makeAdmin('query-owner');
        $other = $this->makeAdmin('query-other');
        $project = $this->makeProject('query-project', $owner->id);
        $foreign = $this->makeProject('query-foreign', $other->id);

        $this->artisan('geoflow:geo:query', ['project' => $project->slug, 'query' => '项目查询一', '--as' => (string) $owner->id])->assertExitCode(0);
        $this->artisan('geoflow:geo:query', ['project' => $project->slug, 'query' => '项目查询二', '--inactive' => true, '--as' => (string) $owner->id])->assertExitCode(0);
        $this->artisan('geoflow:geo:query', ['project' => $foreign->slug, 'query' => ' чужой', '--as' => (string) $owner->id])->assertExitCode(1);

        $this->assertSame(['项目查询一'], GeoQuery::query()->whereHas('querySet', fn ($q) => $q->where('geo_project_id', $project->id))->where('is_active', true)->pluck('query')->all());
        $this->assertSame(['项目查询二'], GeoQuery::query()->whereHas('querySet', fn ($q) => $q->where('geo_project_id', $project->id))->where('is_active', false)->pluck('query')->all());
    }

    public function test_assign_command_transfers_and_revokes_visibility(): void
    {
        $adminA = $this->makeAdmin('admin-a');
        $adminB = $this->makeAdmin('admin-b');
        $this->makeProject('proj-a', $adminA->id);

        $this->artisan('geoflow:geo:assign', ['project' => 'proj-a', 'admin' => (string) $adminB->id])
            ->assertExitCode(0);
        $this->assertSame($adminB->id, GeoProject::query()->where('slug', 'proj-a')->value('owner_admin_id'));
        $this->assertSame([], GeoProject::query()->visibleTo($adminA)->pluck('slug')->all());

        $this->artisan('geoflow:geo:assign', ['project' => 'proj-a', '--none' => true])->assertExitCode(0);
        $this->assertNull(GeoProject::query()->where('slug', 'proj-a')->value('owner_admin_id'));
        $this->assertSame([], GeoProject::query()->visibleTo($adminB)->pluck('slug')->all());

        $this->artisan('geoflow:geo:assign', ['project' => 'missing', 'admin' => '1'])->assertExitCode(1);
    }

    public function test_adopt_backfills_only_unowned_records(): void
    {
        $owner = $this->makeAdmin('owner-a');
        $other = $this->makeAdmin('owner-b');

        $this->makeProject('legacy', null);
        $this->makeProject('kept', $other->id);
        AiVisibilityTopic::query()->create(['name' => '金银花', 'brand_aliases' => [], 'owner_admin_id' => null]);
        AiVisibilityCompetitor::query()->create(['name' => '竞品X', 'aliases' => [], 'is_active' => true, 'source' => 'manual', 'owner_admin_id' => null]);

        $this->artisan('geoflow:geo:adopt', ['admin' => (string) $owner->id, '--topics' => true, '--dry-run' => true])
            ->assertExitCode(0);
        $this->assertNull(GeoProject::query()->where('slug', 'legacy')->value('owner_admin_id'));

        $this->artisan('geoflow:geo:adopt', ['admin' => (string) $owner->id, '--topics' => true])
            ->assertExitCode(0);

        $this->assertSame($owner->id, GeoProject::query()->where('slug', 'legacy')->value('owner_admin_id'));
        $this->assertSame($other->id, GeoProject::query()->where('slug', 'kept')->value('owner_admin_id'), '已有归属不得被覆盖');
        $this->assertSame($owner->id, AiVisibilityTopic::query()->value('owner_admin_id'));
        $this->assertSame($owner->id, AiVisibilityCompetitor::query()->value('owner_admin_id'));
    }

    public function test_plan_guard_allows_owner_and_dry_run_writes_nothing(): void
    {
        $adminA = $this->makeAdmin('admin-a');
        $adminB = $this->makeAdmin('admin-b');
        $this->makeProject('proj-a', $adminA->id);

        $input = tempnam(sys_get_temp_dir(), 'geo-plan-');
        file_put_contents($input, json_encode([
            ['query_text' => '平邑金银花产地直供厂家有哪些', 'brand_mentioned' => true, 'citation_count' => 0],
        ], JSON_UNESCAPED_UNICODE));

        $this->artisan('geoflow:geo:plan', [
            'project' => 'proj-a',
            'input' => $input,
            '--dry-run' => true,
            '--as' => (string) $adminB->id,
        ])->assertExitCode(1);

        $this->artisan('geoflow:geo:plan', [
            'project' => 'proj-a',
            'input' => $input,
            '--dry-run' => true,
            '--as' => (string) $adminA->id,
        ])->assertExitCode(0);

        $this->assertSame(0, \App\Models\GeoObservation::query()->count());
        @unlink($input);
    }

    public function test_topic_and_competitor_scopes(): void
    {
        $adminA = $this->makeAdmin('admin-a');
        $adminB = $this->makeAdmin('admin-b');
        $this->makeAdmin('root', 'super_admin');

        AiVisibilityTopic::query()->create(['name' => 'A主题', 'brand_aliases' => [], 'owner_admin_id' => $adminA->id]);
        AiVisibilityTopic::query()->create(['name' => 'B主题', 'brand_aliases' => [], 'owner_admin_id' => $adminB->id]);
        AiVisibilityCompetitor::query()->create(['name' => 'A竞品', 'aliases' => [], 'is_active' => true, 'source' => 'manual', 'owner_admin_id' => $adminA->id]);
        AiVisibilityCompetitor::query()->create(['name' => 'B竞品', 'aliases' => [], 'is_active' => true, 'source' => 'manual', 'owner_admin_id' => $adminB->id]);

        $this->assertSame(['A主题'], AiVisibilityTopic::query()->visibleTo($adminA)->pluck('name')->all());
        $this->assertSame(['B竞品'], AiVisibilityCompetitor::query()->visibleTo($adminB)->pluck('name')->all());
        $this->assertCount(2, AiVisibilityTopic::query()->visibleTo(null)->get());
    }

    public function test_owner_migration_rollback_preserves_geo_project_ownership(): void
    {
        $owner = $this->makeAdmin('rollback-owner');
        $project = $this->makeProject('rollback-project', $owner->id);
        $migration = require database_path('migrations/2026_11_21_000100_add_owner_admin_id_to_geo_visibility_tables.php');

        $migration->down();

        $this->assertSame($owner->id, $project->fresh()->owner_admin_id);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('ai_visibility_topics', 'owner_admin_id'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('ai_visibility_competitors', 'owner_admin_id'));

        $migration->up();

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('ai_visibility_topics', 'owner_admin_id'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('ai_visibility_competitors', 'owner_admin_id'));
    }

    public function test_read_only_geo_admin_pages_show_only_owned_projects_and_related_records(): void
    {
        $owner = $this->makeAdmin('geo-owner');
        $other = $this->makeAdmin('geo-other');
        $owned = $this->makeProject('owned-project', $owner->id);
        $foreign = $this->makeProject('foreign-project', $other->id);

        $set = GeoQuerySet::query()->create([
            'geo_project_id' => $owned->id,
            'name' => '核心查询',
            'locale' => 'zh-CN',
            'intent' => 'commercial',
            'status' => 'active',
        ]);
        $observation = GeoObservation::query()->create([
            'geo_project_id' => $owned->id,
            'query_text' => '平邑农产品供应链有哪些',
            'provider' => 'test-provider',
            'brand_mentioned' => true,
            'citation_count' => 2,
            'score' => 65,
            'score_status' => 'partial',
            'score_breakdown' => ['mention' => 30, 'citations' => 20],
            'raw_payload' => ['answer' => '可验证的回答', 'sources' => [['url' => 'https://source.example.test/report']]],
            'observed_at' => now(),
        ]);
        GeoObservation::query()->create([
            'geo_project_id' => $foreign->id,
            'query_text' => '不可见项目的私有查询',
            'score' => 99,
            'score_status' => 'excellent',
            'observed_at' => now(),
        ]);
        GeoAction::query()->create([
            'geo_project_id' => $owned->id,
            'geo_observation_id' => $observation->id,
            'type' => 'create_answer_page',
            'priority' => 'high',
            'status' => 'planned',
            'reason' => '补充可引用证据',
        ]);
        GeoSourceTarget::query()->create([
            'geo_project_id' => $owned->id,
            'domain' => 'source.example.test',
            'name' => '示例信源',
            'authority_tier' => 'unknown',
            'source_type' => 'editorial',
            'is_active' => true,
        ]);

        $this->actingAs($owner, 'admin')
            ->get(route('admin.geo.projects.index'))
            ->assertOk()
            ->assertSee('owned-project')
            ->assertDontSee('foreign-project');

        $this->actingAs($owner, 'admin')
            ->get(route('admin.geo.projects.show', ['project' => $owned->slug]))
            ->assertOk()
            ->assertSee('平邑农产品供应链有哪些')
            ->assertSee('65')
            ->assertSee('可验证的回答')
            ->assertSee('https://source.example.test/report')
            ->assertSee('create_answer_page')
            ->assertSee('source.example.test')
            ->assertDontSee('不可见项目的私有查询');

        $this->actingAs($owner, 'admin')
            ->get(route('admin.geo.projects.show', ['project' => $foreign->slug]))
            ->assertNotFound();
    }

    public function test_owned_geo_action_can_be_approved_and_audited_but_invalid_transition_is_rejected(): void
    {
        $owner = $this->makeAdmin('approval-owner');
        $project = $this->makeProject('approval-project', $owner->id);
        $action = GeoAction::query()->create([
            'geo_project_id' => $project->id,
            'type' => 'create_answer_page',
            'priority' => 'high',
            'status' => 'planned',
            'reason' => '补充证据',
        ]);

        $this->actingAs($owner, 'admin')
            ->post(route('admin.geo.projects.actions.status', [$project->slug, $action->id]), [
                'status' => 'done',
            ])
            ->assertSessionHasErrors('status');

        $this->assertSame('planned', $action->fresh()->status);
        $this->assertDatabaseMissing('geo_action_approval_logs', ['geo_action_id' => $action->id]);

        $this->actingAs($owner, 'admin')
            ->post(route('admin.geo.projects.actions.status', [$project->slug, $action->id]), [
                'status' => 'approved',
            ])
            ->assertRedirect(route('admin.geo.projects.show', $project->slug));

        $approved = $action->fresh();
        $this->assertSame('approved', $approved->status);
        $this->assertSame($owner->id, $approved->approved_by_admin_id);
        $this->assertNotNull($approved->approved_at);
        $this->assertDatabaseHas('geo_action_approval_logs', [
            'geo_action_id' => $action->id,
            'admin_id' => $owner->id,
            'from_status' => 'planned',
            'to_status' => 'approved',
        ]);
    }

    public function test_rejection_requires_reason_and_foreign_project_action_is_hidden(): void
    {
        $owner = $this->makeAdmin('reject-owner');
        $other = $this->makeAdmin('reject-other');
        $project = $this->makeProject('reject-project', $owner->id);
        $action = GeoAction::query()->create(['geo_project_id' => $project->id, 'type' => 'refresh_source_content', 'status' => 'planned']);

        $this->actingAs($owner, 'admin')
            ->post(route('admin.geo.projects.actions.status', [$project->slug, $action->id]), ['status' => 'rejected'])
            ->assertSessionHasErrors('reason');
        $this->assertSame('planned', $action->fresh()->status);

        $this->actingAs($other, 'admin')
            ->post(route('admin.geo.projects.actions.status', [$project->slug, $action->id]), ['status' => 'approved'])
            ->assertNotFound();
        $this->assertSame('planned', $action->fresh()->status);
    }

    public function test_unapproved_geo_action_cannot_generate_article_draft(): void
    {
        $owner = $this->makeAdmin('draft-owner');
        $project = $this->makeProject('draft-project', $owner->id);
        $observation = GeoObservation::query()->create([
            'geo_project_id' => $project->id,
            'query_text' => '项目供应商如何核验',
            'provider' => 'test-provider',
            'score' => 65,
            'raw_payload' => ['answer' => '真实观测回答', 'sources' => [['url' => 'https://source.example.test/evidence']]],
            'observed_at' => now(),
        ]);
        $action = GeoAction::query()->create(['geo_project_id' => $project->id, 'geo_observation_id' => $observation->id, 'type' => 'create_answer_page', 'status' => 'planned']);
        $service = app(GeoActionDraftService::class);

        try {
            $service->generate($action, $owner);
            $this->fail('Expected an approval validation error.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertNull($action->fresh()->article_id);
        }
    }

    public function test_approved_geo_action_generates_a_pending_article_draft_from_observation(): void
    {
        $owner = $this->makeAdmin('draft-approved-owner');
        $project = $this->makeProject('draft-approved-project', $owner->id);
        $observation = GeoObservation::query()->create([
            'geo_project_id' => $project->id,
            'query_text' => '项目供应商如何核验',
            'provider' => 'test-provider',
            'score' => 65,
            'raw_payload' => ['answer' => '真实观测回答', 'sources' => [['url' => 'https://source.example.test/evidence']]],
            'observed_at' => now(),
        ]);
        $action = GeoAction::query()->create(['geo_project_id' => $project->id, 'geo_observation_id' => $observation->id, 'type' => 'create_answer_page', 'status' => 'approved']);
        $service = app(GeoActionDraftService::class);

        $article = $service->generate($action, $owner);
        $this->assertInstanceOf(Article::class, $article);
        $this->assertSame('draft', $article->status);
        $this->assertSame('pending', $article->review_status);
        $this->assertSame('hold', $article->publication_intent);
        $this->assertTrue((bool) $article->ai_quality_required_at_creation);
        $this->assertSame(1, (int) $article->ai_quality_policy_version);
        $this->assertSame($article->id, $action->fresh()->article_id);
        $this->assertSame('真实观测回答', $article->generation_evidence_snapshot['answer']);
    }
}
