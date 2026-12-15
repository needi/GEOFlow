<?php

namespace Tests\Feature;

use App\Jobs\GenerateBrandDiagnosisJob;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\BrandDiagnosis;
use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisModelClient;
use App\Support\GeoFlow\ApiKeyCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeBrandDiagnosisModelClient;
use Tests\TestCase;

class BrandDiagnosisReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_pipeline_turns_four_model_calls_into_customer_ready_report(): void
    {
        $this->bindFakeModel();
        $diagnosis = $this->createDiagnosis();

        dispatch_sync(new GenerateBrandDiagnosisJob($diagnosis->getKey()));

        $diagnosis->refresh();
        $this->assertSame(BrandDiagnosis::STATUS_COMPLETED, $diagnosis->status);
        $this->assertSame(78, $diagnosis->score);
        $this->assertSame('良好', $diagnosis->level);
        $this->assertCount(9, $diagnosis->report['stages']);

        foreach (['OVERVIEW', 'AIVO_SCORE', 'USER_PROFILE', 'AI_SEARCH', 'INFRA_EVAL', 'COMPETITOR', 'GEO_EFFECT', 'SENTIMENT', 'SUGGESTION'] as $stage) {
            $this->assertArrayHasKey($stage, $diagnosis->report['stages']);
        }
    }

    public function test_suggestion_projection_dimensions_render_from_dimension_projections(): void
    {
        $template = file_get_contents(resource_path('geo-diagnosis/report.html'));
        $this->assertIsString($template);
        $this->assertStringContainsString('scoreDimensionProjections = Array.isArray(proj.dimensionProjections)', $template);
        $this->assertStringContainsString('Number(ds.current ?? ds.currentScore ?? 0)', $template);
    }

    public function test_public_report_is_readable_without_login_and_hidden_before_completion(): void
    {
        $this->bindFakeModel();
        $diagnosis = $this->createDiagnosis();

        $this->get(route('diagnosis.public', ['token' => $diagnosis->public_token]))->assertNotFound();

        dispatch_sync(new GenerateBrandDiagnosisJob($diagnosis->getKey()));

        $response = $this->get(route('diagnosis.public', ['token' => $diagnosis->public_token]));
        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('测试品牌', $html);
        $this->assertStringContainsString('noindex', $html);
        $this->assertStringContainsString('平台提及情况为模型模拟估算', $html);
        $this->assertStringContainsString('本次未启用 Tavily 实时搜索', $html);
        $this->assertStringContainsString('id="report-data"', $html);

        // 报告数据必须是可解析 JSON，且包含 9 个章节
        preg_match('#<script id="report-data" type="application/json">(.*?)</script>#s', $html, $matches);
        $this->assertNotEmpty($matches[1] ?? null);
        $data = json_decode(html_entity_decode($matches[1]), true);
        $this->assertIsArray($data);
        $this->assertSame('测试品牌', $data['brand']);
        $this->assertSame(78, $data['stages']['AIVO_SCORE']['totalScore']);
        $this->assertFalse($data['promotion']['enabled']);
    }

    public function test_admin_creates_diagnosis_and_sees_progress_page(): void
    {
        $this->bindFakeModel();
        $admin = $this->createAdmin('super_admin');
        $model = $this->createModel($admin);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.brand-diagnoses.store'), [
            'brand_name' => '测试品牌',
            'product_type' => '扫地机器人',
            'company_name' => '测试公司',
            'website' => 'https://example.com',
            'language' => 'zh-CN',
            'model_id' => $model->id,
            'platforms' => [1, 2, 3],
            'competitor_brands' => '科沃斯, 石头科技',
        ]);

        $diagnosis = BrandDiagnosis::query()->firstOrFail();
        $response->assertRedirect(route('admin.brand-diagnoses.show', $diagnosis));
        $this->assertSame(BrandDiagnosis::STATUS_COMPLETED, $diagnosis->status);
        $this->assertSame(['科沃斯', '石头科技'], $diagnosis->competitor_brands);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.brand-diagnoses.show', $diagnosis))
            ->assertOk()
            ->assertSee('测试品牌')
            ->assertSee('客户交付链接');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.brand-diagnoses.index'))
            ->assertOk()
            ->assertSee('品牌 GEO 诊断报告');
    }

    public function test_non_super_admin_cannot_create_or_read_others_reports(): void
    {
        $this->bindFakeModel();
        $owner = $this->createAdmin('super_admin', 'owner_admin');
        $viewer = $this->createAdmin('editor', 'viewer_admin');
        $diagnosis = $this->createDiagnosis();

        $this->actingAs($viewer, 'admin')
            ->get(route('admin.brand-diagnoses.create'))
            ->assertForbidden();

        $this->actingAs($viewer, 'admin')
            ->get(route('admin.brand-diagnoses.show', $diagnosis))
            ->assertForbidden();

        $this->assertNotNull($owner->getKey());
    }

    public function test_prompt_carries_brand_context_and_prior_stage_data(): void
    {
        $fake = $this->bindFakeModel();
        $diagnosis = $this->createDiagnosis();

        dispatch_sync(new GenerateBrandDiagnosisJob($diagnosis->getKey()));

        $this->assertCount(4, $fake->calls);
        $this->assertStringContainsString('测试品牌', $fake->calls[0][1]);
        // 阶段4 应带上前三个阶段的真实产物
        $this->assertStringContainsString('科沃斯', $fake->calls[3][1]);
        $this->assertStringContainsString('aiSearch', $fake->calls[3][1]);
    }

    private function bindFakeModel(): FakeBrandDiagnosisModelClient
    {
        $fake = new FakeBrandDiagnosisModelClient;
        $this->app->instance(BrandDiagnosisModelClient::class, $fake);

        return $fake;
    }

    private function createDiagnosis(array $overrides = []): BrandDiagnosis
    {
        if (! array_key_exists('model_id', $overrides)) {
            $owner = Admin::query()->first() ?? $this->createAdmin('super_admin', 'factory_admin');
            $overrides['model_id'] = $this->createModel($owner)->id;
        }

        return BrandDiagnosis::query()->create(array_merge([
            'brand_name' => '测试品牌',
            'product_type' => '扫地机器人',
            'company_name' => '测试公司',
            'website' => 'https://example.com',
            'language' => 'zh-CN',
            'platforms' => [1, 2],
            'competitor_brands' => ['科沃斯'],
            'status' => BrandDiagnosis::STATUS_PENDING,
        ], $overrides));
    }

    private function createAdmin(string $role = 'super_admin', string $username = 'diagnosis_admin'): Admin
    {
        return Admin::query()->create([
            'username' => $username,
            'password' => 'secret-123',
            'email' => $username.'@example.com',
            'display_name' => $username,
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function createModel(Admin $owner): AiModel
    {
        $model = new AiModel;
        $model->forceFill([
            'owner_admin_id' => $owner->id,
            'access_scope' => AiModel::ACCESS_SCOPE_SYSTEM_ONLY,
            'name' => '测试模型',
            'version' => 'test',
            'api_key' => app(ApiKeyCrypto::class)->encrypt('test-key'),
            'model_id' => 'test-chat-model',
            'model_type' => 'chat',
            'api_url' => 'https://api.deepseek.com',
            'failover_priority' => 100,
            'daily_limit' => 0,
            'used_today' => 0,
            'total_used' => 0,
            'status' => 'active',
        ]);
        $model->save();

        return $model;
    }
}
