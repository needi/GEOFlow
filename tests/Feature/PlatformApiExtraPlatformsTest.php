<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\DistributionChannel;
use App\Services\GeoFlow\Distribution\PlatformApi\Drivers\BaijiahaoApiDriver;
use App\Services\GeoFlow\Distribution\PlatformApi\Drivers\CsdnApiDriver;
use App\Services\GeoFlow\Distribution\PlatformApi\Drivers\UnauthenticatedPlatformException;
use App\Services\GeoFlow\Distribution\PlatformApi\PlatformApiCatalog;
use App\Services\GeoFlow\Distribution\PlatformApi\PlatformApiCredentialStore;
use App\Services\GeoFlow\Distribution\PlatformApi\PlatformApiPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * CSDN / 百家号 两个直连 driver 的行为测试（不落库，直接打 driver）。
 */
class PlatformApiExtraPlatformsTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_exposes_four_platforms(): void
    {
        $ids = array_column(PlatformApiCatalog::options(), 'id');

        $this->assertSame(['zhihu', 'juejin', 'csdn', 'baijiahao'], $ids);
        $this->assertSame('markdown', PlatformApiCatalog::meta('csdn')['content_format']);
        $this->assertSame('html', PlatformApiCatalog::meta('baijiahao')['content_format']);
        $this->assertFalse(PlatformApiCatalog::supportsPublish('csdn'));
        $this->assertFalse(PlatformApiCatalog::supportsPublish('baijiahao'));
    }

    public function test_csdn_health_ok(): void
    {
        Http::fake([
            'bizapi.csdn.net/blog-console-api/v3/editor/getBaseInfo' => Http::response([
                'code' => 200,
                'data' => ['nickname' => 'CSDN测试号'],
            ], 200),
        ]);

        $result = $this->csdn()->health('UserName=x', []);

        $this->assertTrue($result['ok'], (string) $result['message']);
        $this->assertSame('CSDN测试号', $result['account']);
        Http::assertSent(fn (ClientRequest $r): bool => $r->method() === 'GET'
            && $r->hasHeader('x-ca-signature')
            && $r->hasHeader('x-ca-signature-headers', 'x-ca-key,x-ca-nonce')
            && $r->hasHeader('Cookie', 'UserName=x'));
    }

    public function test_csdn_publish_creates_draft_with_signature_and_markdown(): void
    {
        Http::fake([
            'bizapi.csdn.net/blog-console-api/v3/mdeditor/saveArticle' => Http::response([
                'code' => 200,
                'data' => ['id' => '1600123456789'],
            ], 200),
        ]);

        $result = $this->csdn()->publish('UserName=x', [
            'title' => 'CSDN 标题',
            'content' => "# 标题\n\n正文段落",
            'content_html' => '<h1>标题</h1><p>正文段落</p>',
        ], []);

        $this->assertSame('1600123456789', $result['remote_id']);
        $this->assertStringContainsString('editor.csdn.net/md?articleId=1600123456789', $result['remote_url']);
        $this->assertSame('draft', $result['remote_meta']['mode']);

        Http::assertSent(function (ClientRequest $r): bool {
            return $r->method() === 'POST'
                && str_contains($r->url(), 'saveArticle')
                && $r->hasHeader('x-ca-signature')
                && $r['pubStatus'] === 'draft'
                && $r['markdowncontent'] === "# 标题\n\n正文段落"
                && $r['status'] === 2;
        });
    }

    public function test_csdn_401_raises_unauthenticated(): void
    {
        Http::fake([
            'bizapi.csdn.net/*' => Http::response(['code' => 401, 'message' => '请登录后操作！'], 401),
        ]);

        $this->expectException(UnauthenticatedPlatformException::class);
        $this->csdn()->publish('UserName=x', ['title' => 'T', 'content' => 'body'], []);
    }

    public function test_baijiahao_health_ok(): void
    {
        Http::fake([
            'baijiahao.baidu.com/builder/app/appinfo*' => Http::response([
                'errno' => 0,
                'errmsg' => 'success',
                'data' => ['user' => ['userid' => 'u1', 'name' => '百家号测试']],
            ], 200),
        ]);

        $result = $this->baijiahao()->health('BDUSS=x', []);

        $this->assertTrue($result['ok'], (string) $result['message']);
        $this->assertSame('百家号测试', $result['account']);
    }

    public function test_baijiahao_health_detects_logged_out(): void
    {
        Http::fake([
            'baijiahao.baidu.com/builder/app/appinfo*' => Http::response([
                'errno' => 10001401,
                'errmsg' => '账号已退出，请重新登录',
                'data' => null,
            ], 200),
        ]);

        $result = $this->baijiahao()->health('BDUSS=x', []);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('账号已退出', (string) $result['message']);
    }

    public function test_baijiahao_publish_uses_token_and_parses_jsonp(): void
    {
        Http::fake([
            'baijiahao.baidu.com/builder/rc/edit' => Http::response(
                "<html><script>window.__BJH__INIT__AUTH__ = 'TOKEN-ABC';</script></html>",
                200
            ),
            'baijiahao.baidu.com/pcui/article/save*' => Http::response(
                'bjhdraft({"errno":0,"errmsg":"success","ret":{"article_id":"987654"}})',
                200
            ),
        ]);

        $result = $this->baijiahao()->publish('BDUSS=x', [
            'title' => '百家号标题',
            'content' => '正文',
            'content_html' => '<p>正文</p>',
        ], []);

        $this->assertSame('987654', $result['remote_id']);
        $this->assertStringContainsString('article_id=987654', $result['remote_url']);

        Http::assertSent(function (ClientRequest $r): bool {
            return str_contains($r->url(), '/pcui/article/save')
                && $r->method() === 'POST'
                && $r->hasHeader('token', 'TOKEN-ABC')
                && str_contains((string) $r->header('Content-Type')[0], 'application/x-www-form-urlencoded')
                && str_contains((string) $r->body(), 'title=%E7%99%BE%E5%AE%B6%E5%8F%B7%E6%A0%87%E9%A2%98');
        });
    }

    public function test_baijiahao_missing_token_is_unauthenticated(): void
    {
        Http::fake([
            'baijiahao.baidu.com/builder/rc/edit' => Http::response('<html>登录页</html>', 200),
        ]);

        $this->expectException(UnauthenticatedPlatformException::class);
        $this->baijiahao()->publish('BDUSS=x', ['title' => 'T', 'content_html' => '<p>b</p>'], []);
    }

    public function test_csdn_channel_end_to_end_through_publisher(): void
    {
        $admin = Admin::query()->create([
            'username' => 'csdn-admin-'.uniqid(),
            'password' => 'secret-123',
            'email' => uniqid('csdn-').'@example.test',
            'display_name' => 'CSDN Admin',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
        $channel = DistributionChannel::query()->create([
            'name' => 'CSDN 直连渠道',
            'domain' => 'blog.csdn.net',
            'endpoint_url' => 'https://blog.csdn.net',
            'channel_type' => DistributionChannel::TYPE_PLATFORM_API,
            'channel_config' => ['platform' => 'csdn', 'mode' => 'draft', 'append_source_link' => false],
            'status' => DistributionChannel::STATUS_ACTIVE,
            'created_by_admin_id' => $admin->getKey(),
        ]);
        app(PlatformApiCredentialStore::class)->store($channel, 'UserName=real-user; UserToken=t');

        Http::fake([
            'bizapi.csdn.net/blog-console-api/v3/editor/getBaseInfo' => Http::response([
                'code' => 200,
                'data' => ['nickname' => '真实CSDN号'],
            ], 200),
        ]);

        $result = app(PlatformApiPublisher::class)->health($channel->fresh());

        $this->assertTrue($result['ok'], (string) $result['message']);
        $this->assertSame('csdn', $result['platform']);
        $this->assertSame('真实CSDN号', $result['account']);
        // 凭据来自渠道（加密），不是 env
        $this->assertSame('channel', $result['credential_source']);
        Http::assertSent(fn (ClientRequest $r): bool => $r->hasHeader('Cookie', 'UserName=real-user; UserToken=t;'));
    }

    private function csdn(): CsdnApiDriver
    {
        // 必须用容器里的 Factory，Http::fake 才生效
        return new CsdnApiDriver(app(Factory::class));
    }

    private function baijiahao(): BaijiahaoApiDriver
    {
        return new BaijiahaoApiDriver(app(Factory::class));
    }
}
