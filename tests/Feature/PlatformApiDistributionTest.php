<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Article;
use App\Models\ArticleDistribution;
use App\Models\Author;
use App\Models\Category;
use App\Models\DistributionChannel;
use App\Models\Task;
use App\Services\GeoFlow\Distribution\PlatformApi\PlatformApiCredentialStore;
use App\Services\GeoFlow\Distribution\PlatformApi\PlatformApiPublisher;
use App\Services\GeoFlow\Distribution\PlatformApi\Drivers\ZhihuApiDriver;
use App\Jobs\ProcessArticleDistributionJob;
use App\Services\GeoFlow\DistributionOrchestrator;
use App\Services\GeoFlow\DistributionRetryPolicy;
use App\Services\GeoFlow\DistributionPublisherManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PlatformApiDistributionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_manager_resolves_platform_api_publisher(): void
    {
        [, $channel] = $this->fixtures();

        $publisher = app(DistributionPublisherManager::class)->forChannel($channel);

        $this->assertInstanceOf(PlatformApiPublisher::class, $publisher);
        $this->assertSame(DistributionChannel::TYPE_PLATFORM_API, $channel->channelType());
    }

    public function test_cookie_is_encrypted_at_rest(): void
    {
        [, $channel] = $this->fixtures();
        $plain = 'z_c0=SECRET-TOKEN; d_c0=another';

        app(PlatformApiCredentialStore::class)->store($channel, $plain);

        $stored = (string) ($channel->fresh()->channel_config['credential_encrypted'] ?? '');
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('SECRET-TOKEN', $stored);
        $this->assertSame($plain.';', app(PlatformApiCredentialStore::class)->resolve($channel->fresh())['cookie']);
    }

    public function test_health_reports_missing_credential(): void
    {
        [, $channel] = $this->fixtures();

        $result = app(PlatformApiPublisher::class)->health($channel);

        $this->assertFalse($result['ok']);
        $this->assertSame('zhihu', $result['platform']);
        $this->assertStringContainsString('未配置登录态', (string) $result['message']);
    }

    public function test_health_ok_with_valid_cookie(): void
    {
        [, $channel] = $this->fixtures();
        app(PlatformApiCredentialStore::class)->store($channel, 'z_c0=GOOD');
        Http::fake([
            'www.zhihu.com/api/v4/me' => Http::response(['id' => 'user-1', 'name' => '测试号'], 200),
            '*' => Http::response([], 200),
        ]);

        $result = app(PlatformApiPublisher::class)->health($channel->fresh());

        $this->assertTrue($result['ok'], (string) ($result['message'] ?? ''));
        $this->assertSame('测试号', $result['account']);
        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'https://www.zhihu.com/api/v4/me'
            && $r->hasHeader('Cookie', 'z_c0=GOOD;'));
    }

    public function test_health_detects_expired_cookie(): void
    {
        [, $channel] = $this->fixtures();
        app(PlatformApiCredentialStore::class)->store($channel, 'z_c0=EXPIRED');
        Http::fake([
            'www.zhihu.com/api/v4/me' => Http::response(['error' => 'unauthorized'], 401),
            '*' => Http::response([], 200),
        ]);

        $result = app(PlatformApiPublisher::class)->health($channel->fresh());

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('失效', (string) $result['message']);
    }

    public function test_publish_creates_zhihu_draft_end_to_end(): void
    {
        [$article, $channel] = $this->fixtures();
        app(PlatformApiCredentialStore::class)->store($channel, 'z_c0=GOOD');
        Http::fake([
            'zhuanlan.zhihu.com/api/articles/drafts' => Http::response(['id' => 9001], 200),
            'zhuanlan.zhihu.com/api/articles/9001/draft' => Http::response(['id' => 9001], 200),
            '*' => Http::response([], 200),
        ]);

        $orchestrator = app(DistributionOrchestrator::class);
        $ids = $orchestrator->enqueueForArticle($article);
        $this->assertNotEmpty($ids, '分发任务未入队');

        $orchestrator->process(ArticleDistribution::query()->findOrFail($ids[0]));

        $distribution = ArticleDistribution::query()->findOrFail($ids[0]);
        $this->assertSame('synced', (string) $distribution->status, (string) $distribution->last_error_message);
        $this->assertSame('9001', (string) $distribution->remote_id);
        $this->assertStringContainsString('zhuanlan.zhihu.com/p/9001', (string) $distribution->remote_url);
        $this->assertSame('zhihu', (string) data_get($distribution->remote_meta, 'platform'));
        $this->assertSame('draft', (string) data_get($distribution->remote_meta, 'mode'));

        // 正文以 HTML 提交，且带上了平台要求的请求头
        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), '/api/articles/9001/draft')
            && $r->method() === 'PATCH'
            && $r->hasHeader('x-requested-with', 'fetch')
            && str_contains((string) $r['content'], 'PLATFORMAPI-MARKER'));
    }

    public function test_expired_cookie_fails_without_retry(): void
    {
        [$article, $channel] = $this->fixtures();
        app(PlatformApiCredentialStore::class)->store($channel, 'z_c0=EXPIRED');
        Http::fake([
            'zhuanlan.zhihu.com/api/articles/drafts' => Http::response(['error' => 'unauthorized'], 401),
            '*' => Http::response([], 200),
        ]);

        $orchestrator = app(DistributionOrchestrator::class);
        $ids = $orchestrator->enqueueForArticle($article);

        $job = new ProcessArticleDistributionJob((int) $ids[0]);
        $job->handle($orchestrator, app(DistributionRetryPolicy::class));

        $distribution = ArticleDistribution::query()->findOrFail($ids[0]);
        $this->assertSame('failed', (string) $distribution->status);
        $this->assertNull($distribution->next_retry_at, 'Cookie 失效不应安排重试');
        $this->assertStringContainsString('登录态', (string) $distribution->last_error_message);
    }

    public function test_zhihu_html_normalization_wraps_images_and_strips_style(): void
    {
        $driver = new ZhihuApiDriver(app(\Illuminate\Http\Client\Factory::class));
        $ref = new \ReflectionMethod($driver, 'normalizeHtml');
        $ref->setAccessible(true);

        $html = $ref->invoke($driver, '<p style="color:red">hi</p><img src="https://x/1.png"><pre><code class="language-php">echo 1;</code></pre>');

        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringContainsString('<figure><img src="https://x/1.png"></figure>', $html);
        $this->assertStringContainsString('<pre lang="php">', $html);
    }

    public function test_channel_can_be_created_from_admin_form_with_cookie(): void
    {
        [, $channel] = $this->fixtures();
        $admin = Admin::findOrFail($channel->created_by_admin_id);
        $this->actingAs($admin, 'admin');

        $this->get(route('admin.distribution.create'))
            ->assertOk()
            ->assertSee('平台直连')
            ->assertSee('CSDN')
            ->assertSee('百家号');

        $this->post(route('admin.distribution.store'), [
            'name' => '知乎直连-表单',
            'channel_type' => 'platform_api',
            'api_platform' => 'zhihu',
            'platform_api_mode' => 'draft',
            'platform_api_cookie' => 'z_c0=FORM-COOKIE; d_c0=x',
            'status' => 'active',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $created = DistributionChannel::query()->where('name', '知乎直连-表单')->firstOrFail();
        $this->assertTrue($created->isPlatformApi());
        $this->assertSame('zhihu', $created->resolvedPlatformApiConfig()['platform']);
        $this->assertStringNotContainsString('FORM-COOKIE', (string) json_encode($created->channel_config));
        $this->get(route('admin.distribution.edit', ['channelId' => $created->id]))
            ->assertOk()
            ->assertSee('data-platform-api-config', false);
    }

    public function test_non_super_admin_cannot_configure_platform_api_channel(): void
    {
        [, $channel] = $this->fixtures();
        $editor = Admin::query()->create([
            'username' => 'editor-'.uniqid(),
            'password' => 'secret-123',
            'email' => uniqid('editor-').'@example.test',
            'display_name' => 'Editor',
            'role' => 'editor',
            'status' => 'active',
        ]);
        $this->actingAs($editor, 'admin');

        $this->post(route('admin.distribution.store'), [
            'name' => '越权直连',
            'channel_type' => 'platform_api',
            'api_platform' => 'zhihu',
            'status' => 'active',
        ])->assertForbidden();

        $this->assertDatabaseMissing('distribution_channels', ['name' => '越权直连']);
    }

    /** @return array{0:Article,1:DistributionChannel} */
    private function fixtures(): array
    {
        $admin = Admin::query()->create([
            'username' => 'platform-api-admin-'.uniqid(),
            'password' => 'secret-123',
            'email' => uniqid('platform-api-').'@example.test',
            'display_name' => 'Platform API Admin',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
        $task = Task::query()->create([
            'name' => 'Platform api task',
            'status' => 'active',
            'publish_scope' => 'distribution_only',
            'distribution_strategy' => 'broadcast',
        ]);

        $channel = DistributionChannel::query()->create([
            'name' => '知乎直连渠道',
            'domain' => 'www.zhihu.com',
            'endpoint_url' => 'https://www.zhihu.com',
            'channel_type' => DistributionChannel::TYPE_PLATFORM_API,
            'channel_config' => [
                'platform' => 'zhihu',
                'mode' => 'draft',
                'append_source_link' => false,
            ],
            'status' => DistributionChannel::STATUS_ACTIVE,
            'created_by_admin_id' => $admin->getKey(),
        ]);

        $task->distributionChannels()->attach($channel->id, [
            'trigger' => 'after_local_publish',
            'remote_status' => 'follow_local',
            'failure_policy' => 'ignore_distribution_failure',
            'max_attempts' => 3,
            'sort_order' => 1,
        ]);

        $category = Category::query()->firstOrCreate(
            ['slug' => 'platform-api-flow'],
            ['name' => 'Platform API Flow', 'description' => '', 'sort_order' => 0]
        );
        $author = Author::query()->firstOrCreate(
            ['email' => 'platform-api-flow@example.test'],
            ['name' => 'Platform API Author', 'bio' => '', 'avatar' => '', 'website' => '']
        );

        $article = Article::query()->create([
            'title' => '知乎直连测试文章',
            'slug' => 'platform-api-flow-'.uniqid(),
            'content' => "PLATFORMAPI-MARKER 第一段正文\n\n第二段正文，用于验证分发内容会被完整提交。",
            'category_id' => $category->id,
            'author_id' => $author->id,
            'task_id' => $task->id,
            'status' => 'private',
            'review_status' => 'approved',
        ]);

        return [$article, $channel];
    }
}
