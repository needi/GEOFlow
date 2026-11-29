<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AiVisibilityCompetitor;
use App\Models\AiVisibilityTopic;
use App\Models\GeoAction;
use App\Models\GeoObservation;
use App\Models\GeoProject;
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

    public function test_schema_v2_adds_owner_column_idempotently(): void
    {
        foreach (['geo_projects', 'ai_visibility_topics', 'ai_visibility_competitors'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'owner_admin_id'), $table.' 缺少 owner_admin_id');
        }

        // 重复安装不应报错，也不应重复加列
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);
        $this->artisan('geoflow:geo:schema', ['--status' => true])
            ->expectsOutputToContain('installed version: 9')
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
