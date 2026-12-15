<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\GeoProject;
use App\Models\Task;
use App\Services\AiWorkspace\AiCapabilityExecutor;
use App\Services\AiWorkspace\AiIntentResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AI 工作台「运营日报」前端契约回归。
 *
 * 覆盖两段：自然语言意图解析（前端输入 → 能力键）与日报产物契约（卡片标题、
 * 周期、摘要字段），确保后台 AI 工作台提交“日报”后拿到的结构稳定。
 */
class AdminAiWorkspaceDailyReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_request_short_circuits_to_workflow_without_the_model(): void
    {
        Admin::query()->create(['username' => 'intent-admin', 'password' => 'secret', 'role' => 'admin', 'status' => 'active']);
        $resolution = app(AiIntentResolver::class)->resolve('生成今天的运营日报');

        $this->assertSame('workflow', $resolution->mode);
        $this->assertSame('analytics.daily_report', $resolution->intent);
        $this->assertSame('rules', $resolution->source);
    }

    public function test_daily_report_prompts_resolve_to_the_report_capability(): void
    {
        $resolver = app(AiIntentResolver::class);

        foreach (['生成今天的运营日报', '今天数据怎么样', '给我一份 daily report'] as $prompt) {
            $resolution = $resolver->resolveRulesOnly($prompt);
            $keys = array_column($resolution->candidates, 'key');

            $this->assertContains(
                'analytics.daily_report',
                $keys,
                sprintf('提示词 [%s] 未解析到运营日报能力，实际候选：%s', $prompt, implode(',', $keys)),
            );
        }
    }

    public function test_daily_report_execution_returns_the_card_contract(): void
    {
        $admin = $this->makeAdmin('daily-report-super', 'super_admin');
        $project = GeoProject::query()->create([
            'name' => '日报项目', 'slug' => 'daily-report-project',
            'brand_name' => '日报项目', 'status' => 'active', 'owner_admin_id' => $admin->id,
        ]);

        $category = Category::query()->create(['name' => '日报分类', 'slug' => 'daily-report-category']);
        $author = Author::query()->create(['name' => '日报作者', 'slug' => 'daily-report-author']);

        foreach (['日报文章一', '日报文章二'] as $index => $title) {
            Article::query()->create([
                'title' => $title, 'slug' => 'daily-report-article-'.$index, 'content' => '日报正文',
                'status' => 'draft', 'category_id' => $category->id, 'author_id' => $author->id, 'geo_project_id' => $project->id,
            ]);
        }
        Task::query()->create([
            'name' => '日报任务', 'status' => 'active', 'schedule_enabled' => 1, 'geo_project_id' => $project->id,
        ]);

        $result = app(AiCapabilityExecutor::class)->execute('analytics.daily_report', [], $admin);

        $this->assertSame('operational_report', $result->artifactType);
        $this->assertSame('GEOFlow 运营日报', $result->artifactName);
        $this->assertSame('admin.analytics', $result->sourceRoute);
        $this->assertSame(now()->toDateString(), $result->payload['period']['from']);
        $this->assertSame(now()->toDateString(), $result->payload['period']['to']);
        $this->assertArrayHasKey('articles_created', $result->payload);
        $this->assertArrayHasKey('new_leads', $result->payload);
        $this->assertStringContainsString('新增文章', $result->summary);
    }

    private function makeAdmin(string $username, string $role): Admin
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
}
