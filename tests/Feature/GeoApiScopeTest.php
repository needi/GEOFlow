<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Article;
use App\Models\GeoAction;
use App\Models\GeoApiAudit;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #10 细粒度写权限验收：
 * 1) 读观测 / 改行动状态 / 生成草稿 三个 scope 各自独立，缺哪个拒哪个；
 * 2) 越权请求返回 403 + required_scope，且 request_id 与审计行一致；
 * 3) 允许与拒绝都落 geo_api_audits（scope/method/path/outcome/admin/token）；
 * 4) 写操作幂等（重复改同一状态、重复生成草稿不产生新记录）；
 * 5) 归属隔离：看不到的项目一律 404。
 */
class GeoApiScopeTest extends TestCase
{
    use RefreshDatabase;

    private Admin $owner;

    private Admin $stranger;

    private GeoProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('geoflow:geo:schema')->assertExitCode(0);

        $this->owner = $this->makeAdmin('geo_owner', 'admin');
        $this->stranger = $this->makeAdmin('geo_stranger', 'admin');

        $this->project = GeoProject::query()->create([
            'name' => 'Pingyi GEO', 'slug' => 'pingyi', 'brand_name' => '平邑供应链',
            'brand_aliases' => [], 'target_locales' => ['zh-CN'], 'target_domains' => [], 'status' => 'active',
            'owner_admin_id' => $this->owner->id,
        ]);
    }

    public function test_observation_read_scope_returns_items_and_audits_request(): void
    {
        $this->observe('deepseek_analysis');

        $response = $this->withBearer($this->owner, ['geo:observations:read'])
            ->getJson('/api/v1/geo/projects/pingyi/observations');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.project', 'pingyi')
            ->assertJsonCount(1, 'data.items');

        $audit = GeoApiAudit::query()->latest('id')->firstOrFail();
        $this->assertSame('geo:observations:read', $audit->scope);
        $this->assertSame('allowed', $audit->outcome);
        $this->assertSame('GET', $audit->method);
        $this->assertSame($this->project->id, $audit->project_id);
        $this->assertSame($this->owner->id, $audit->admin_id);
        $this->assertSame($response->json('meta.request_id'), $audit->request_id);
    }

    public function test_missing_scope_is_rejected_with_request_id_and_denied_audit(): void
    {
        $action = $this->makeAction('planned');
        $requestId = (string) Str::uuid();

        $response = $this->withBearer($this->owner, ['geo:observations:read'], $requestId)
            ->patchJson("/api/v1/geo/actions/{$action->id}/status", ['status' => 'done']);

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'forbidden')
            ->assertJsonPath('error.details.required_scope', 'geo:actions:write')
            ->assertJsonPath('meta.request_id', $requestId);
        $this->assertSame($requestId, $response->headers->get('X-Request-Id'));

        $audit = GeoApiAudit::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame('denied', $audit->outcome);
        $this->assertSame('geo:actions:write', $audit->scope);
        $this->assertSame(403, $audit->http_status);
        $this->assertSame('forbidden', $audit->reason, '审计原因只保存稳定错误码，不保存异常原文');
        $this->assertSame('planned', (string) $action->fresh()->status, '被拒请求不能改状态');
    }

    public function test_action_status_update_is_scoped_and_idempotent(): void
    {
        $action = $this->makeAction('planned');
        $token = ['geo:actions:write'];

        $first = $this->withBearer($this->owner, $token)
            ->patchJson("/api/v1/geo/actions/{$action->id}/status", ['status' => 'done', 'note' => '已手工推进']);
        $first->assertOk()->assertJsonPath('data.changed', true)->assertJsonPath('data.action.status', 'done');

        $action->refresh();
        $this->assertNotNull($action->completed_at);
        $this->assertSame('已手工推进', $action->payload['status_note']);

        $second = $this->withBearer($this->owner, $token)
            ->patchJson("/api/v1/geo/actions/{$action->id}/status", ['status' => 'done']);
        $second->assertOk()->assertJsonPath('data.changed', false);

        $bad = $this->withBearer($this->owner, $token)
            ->patchJson("/api/v1/geo/actions/{$action->id}/status", ['status' => 'whatever']);
        $bad->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        $this->assertSame(3, GeoApiAudit::query()->where('scope', 'geo:actions:write')->count());
    }

    public function test_draft_requires_approved_action_and_is_idempotent(): void
    {
        $action = $this->makeAction('approved');
        $token = ['geo:drafts:write'];

        $first = $this->withBearer($this->owner, $token)->postJson("/api/v1/geo/actions/{$action->id}/draft");
        $first->assertStatus(201)->assertJsonPath('data.created', true);
        $articleId = (int) $first->json('data.article_id');

        $this->assertSame('draft', (string) Article::query()->findOrFail($articleId)->status);

        $second = $this->withBearer($this->owner, $token)->postJson("/api/v1/geo/actions/{$action->id}/draft");
        $second->assertOk()->assertJsonPath('data.created', false)->assertJsonPath('data.article_id', $articleId);

        $pending = $this->makeAction('planned');
        $rejected = $this->withBearer($this->owner, $token)->postJson("/api/v1/geo/actions/{$pending->id}/draft");
        $rejected->assertStatus(409)->assertJsonPath('error.code', 'invalid_state');
    }

    public function test_cross_owner_access_returns_404_and_is_audited(): void
    {
        $action = $this->makeAction('planned');

        $this->withBearer($this->stranger, ['geo:observations:read'])
            ->getJson('/api/v1/geo/projects/pingyi/observations')
            ->assertStatus(404);

        $this->withBearer($this->stranger, ['geo:observations:read'])
            ->getJson('/api/v1/geo/projects/nope/observations')
            ->assertStatus(404);

        $this->withBearer($this->stranger, ['geo:actions:write'])
            ->patchJson("/api/v1/geo/actions/{$action->id}/status", ['status' => 'done'])
            ->assertStatus(404);

        $this->assertSame('planned', (string) $action->fresh()->status);
        $this->assertSame(0, GeoApiAudit::query()->where('outcome', 'denied')->count(), '404 不算权限拒绝');
        $this->assertSame(3, GeoApiAudit::query()->where('outcome', 'allowed')->count());
    }

    public function test_geo_scopes_are_limited_to_admin_roles(): void
    {
        $this->assertTrue(\App\Services\Api\GeoApiScopePolicy::allows($this->owner, 'geo:observations:read'));
        $this->assertTrue(\App\Services\Api\GeoApiScopePolicy::allows($this->owner, 'geo:actions:write'));
        $this->assertFalse(\App\Services\Api\GeoApiScopePolicy::allows($this->owner, 'geo:drafts:write'));

        $superAdmin = $this->makeAdmin('geo_super_admin', 'super_admin');
        $this->assertTrue(\App\Services\Api\GeoApiScopePolicy::allows($superAdmin, 'geo:drafts:write'));

        $editor = $this->makeAdmin('geo_editor', 'editor');
        $this->assertFalse(\App\Services\Api\GeoApiScopePolicy::allows($editor, 'geo:actions:write'));

        $disabled = $this->makeAdmin('geo_disabled', 'admin', 'disabled');
        $this->assertFalse(\App\Services\Api\GeoApiScopePolicy::allows($disabled, 'geo:drafts:write'));

        $this->assertContains('geo:observations:read', \App\Services\Api\ManagementScopePolicy::SCOPES);
    }

    private function makeAdmin(string $username, string $role, string $status = 'active'): Admin
    {
        return Admin::query()->create([
            'username' => $username, 'password' => 'secret-123', 'email' => $username.'@example.com',
            'display_name' => $username, 'role' => $role, 'status' => $status,
        ]);
    }

    /** @param list<string> $scopes */
    private function withBearer(Admin $admin, array $scopes, ?string $requestId = null)
    {
        $plain = $admin->createToken('geo-api-test', $scopes)->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$plain];
        if ($requestId !== null) {
            $headers['X-Request-Id'] = $requestId;
        }

        return $this->withHeaders($headers);
    }

    private function observe(string $provider): GeoObservation
    {
        return GeoObservation::query()->create([
            'geo_project_id' => $this->project->id,
            'provider' => $provider,
            'query_text' => '平邑县农产品供应链服务商有哪些',
            'brand_mentioned' => true,
            'citation_count' => 1,
            'authority_tier' => 'high',
            'score' => 60,
            'score_status' => 'scored',
            'score_version' => 'v2',
            'raw_payload' => ['answer' => '平邑供应链是本地服务商之一。', 'sources' => []],
            'observed_at' => now(),
        ]);
    }

    private function makeAction(string $status): GeoAction
    {
        $observation = $this->observe('deepseek_analysis');

        return GeoAction::query()->create([
            'geo_project_id' => $this->project->id,
            'geo_observation_id' => $observation->id,
            'type' => 'content_gap',
            'priority' => 2,
            'status' => $status,
            'reason' => '回答里没有品牌权威内容',
            'payload' => ['query_text' => $observation->query_text],
        ]);
    }
}
