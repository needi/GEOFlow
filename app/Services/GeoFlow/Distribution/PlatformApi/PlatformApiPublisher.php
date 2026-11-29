<?php

namespace App\Services\GeoFlow\Distribution\PlatformApi;

use App\Models\ArticleDistribution;
use App\Models\DistributionChannel;
use App\Services\GeoFlow\Distribution\PlatformApi\Drivers\JuejinApiDriver;
use App\Services\GeoFlow\Distribution\PlatformApi\Drivers\PlatformApiDriverInterface;
use App\Services\GeoFlow\Distribution\PlatformApi\Drivers\BaijiahaoApiDriver;
use App\Services\GeoFlow\Distribution\PlatformApi\Drivers\CsdnApiDriver;
use App\Services\GeoFlow\Distribution\PlatformApi\Drivers\ZhihuApiDriver;
use App\Services\GeoFlow\DistributionPublisherInterface;
use Illuminate\Http\Client\Factory;
use RuntimeException;

/**
 * platform_api 通道：服务端持用户登录态，无人值守直连平台私有接口。
 *
 * 与 platform_web（Chrome 扩展派工单、人工执行）互补：
 *   platform_web → 有人值守，安全性高，速度慢
 *   platform_api → 无人值守，秒级完成，依赖 Cookie 有效期
 *
 * 幂等/重试/状态机由 DistributionOrchestrator 统一负责，本类不重复实现。
 */
class PlatformApiPublisher implements DistributionPublisherInterface
{
    public function __construct(
        private readonly Factory $http,
        private readonly PlatformApiCredentialStore $credentials,
    ) {}

    public function health(DistributionChannel $channel): array
    {
        $config = $channel->resolvedPlatformApiConfig();
        $platform = (string) $config['platform'];
        $label = PlatformApiCatalog::label($platform);
        $resolved = $this->credentials->resolve($channel);

        if ($resolved['cookie'] === null) {
            return [
                'ok' => false,
                'platform' => $platform,
                'label' => $label,
                'account' => null,
                'credential_source' => 'none',
                'message' => '未配置登录态。请在渠道配置里粘贴 '.$label.' 的 Cookie（或设置 GEOFLOW_'.strtoupper($platform).'_COOKIE 环境变量）。',
            ];
        }

        try {
            $result = $this->driver($platform)->health($resolved['cookie'], $config);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'platform' => $platform,
                'label' => $label,
                'account' => null,
                'credential_source' => $resolved['source'],
                'message' => '检测失败：'.$e->getMessage(),
            ];
        }

        return array_merge($result, [
            'platform' => $platform,
            'label' => $label,
            'credential_source' => $resolved['source'],
        ]);
    }

    public function publish(ArticleDistribution $distribution, array $payload): array
    {
        $channel = $this->channelOf($distribution);
        $config = $channel->resolvedPlatformApiConfig();
        $platform = (string) $config['platform'];
        $cookie = $this->requireCookie($channel, $platform);

        $result = $this->driver($platform)->publish($cookie, (array) ($payload['article'] ?? []), $config);

        return [
            'remote_id' => $result['remote_id'],
            'remote_url' => $result['remote_url'],
            'remote_meta' => array_merge((array) ($result['remote_meta'] ?? []), [
                'credential_source' => $this->credentials->resolve($channel)['source'],
                'payload_hash' => (string) (data_get($distribution->remote_meta, 'distribution_payload.article.content_hash') ?? ''),
            ]),
        ];
    }

    public function update(ArticleDistribution $distribution, array $payload): array
    {
        $channel = $this->channelOf($distribution);
        $config = $channel->resolvedPlatformApiConfig();
        $platform = (string) $config['platform'];

        if ($platform !== 'zhihu') {
            return [
                'supported' => false,
                'remote_meta' => ['reason' => 'platform_api_update_not_supported', 'platform' => $platform],
            ];
        }

        $draftId = (string) ($distribution->remote_id ?? '');
        if ($draftId === '') {
            throw new RuntimeException('更新失败：该分发没有远端 id，无法定位草稿。');
        }

        $cookie = $this->requireCookie($channel, $platform);
        $article = (array) ($payload['article'] ?? []);
        $title = trim((string) ($article['title'] ?? ''));
        $html = (string) ($article['content_html'] ?? '');
        if ($title === '' || trim(strip_tags($html)) === '') {
            throw new RuntimeException('更新失败：文章标题或正文为空。');
        }

        $driver = $this->driver($platform);
        if (! $driver instanceof ZhihuApiDriver) {
            throw new RuntimeException('更新失败：driver 不支持更新。');
        }

        return $driver->updateDraft($cookie, $draftId, $title, $html);
    }

    public function delete(ArticleDistribution $distribution): array
    {
        // 刻意不提供：平台删除不可逆，交给人工在平台侧处理。
        return [
            'supported' => false,
            'remote_meta' => ['reason' => 'platform_api_no_delete_by_design'],
        ];
    }

    public function syncSiteSettings(DistributionChannel $channel, ?string $idempotencyKey = null, ?array $settings = null): array
    {
        return [
            'supported' => false,
            'remote_meta' => ['reason' => 'platform_api_no_site_settings'],
        ];
    }

    private function channelOf(ArticleDistribution $distribution): DistributionChannel
    {
        $channel = $distribution->channel;
        if (! $channel instanceof DistributionChannel) {
            throw new RuntimeException('分发渠道不存在或已删除，无法投递。');
        }

        return $channel;
    }

    private function requireCookie(DistributionChannel $channel, string $platform): string
    {
        $resolved = $this->credentials->resolve($channel);
        if ($resolved['cookie'] === null) {
            throw new RuntimeException(
                '未配置登录态：请先在渠道配置里粘贴 '.PlatformApiCatalog::label($platform).' 的 Cookie。'
            );
        }

        return $resolved['cookie'];
    }

    private function driver(string $platform): PlatformApiDriverInterface
    {
        if (! PlatformApiCatalog::isSupported($platform)) {
            throw new RuntimeException('不支持的直连平台：'.$platform);
        }

        return match ($platform) {
            'zhihu' => new ZhihuApiDriver($this->http),
            'juejin' => new JuejinApiDriver($this->http),
            'csdn' => new CsdnApiDriver($this->http),
            'baijiahao' => new BaijiahaoApiDriver($this->http),
            default => throw new RuntimeException('平台 driver 未实现：'.$platform),
        };
    }
}
