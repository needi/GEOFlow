<?php

namespace App\Services\GeoFlow\Distribution\PlatformApi;

use App\Models\DistributionChannel;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * 平台登录态（Cookie）存取。
 *
 * 安全约定：
 * - Cookie 永远以 Laravel Crypt 加密后存 channel_config.credential_encrypted，绝不明文落库；
 * - 解密后的明文只在发布瞬间存在于内存，不写日志、不进 remote_meta；
 * - 渠道没配时回落到 config('geoflow.platform_api.credentials.<platform>')（.env 方式）。
 */
final class PlatformApiCredentialStore
{
    public const CONFIG_KEY = 'credential_encrypted';

    /** @return array{cookie:?string,source:string} */
    public function resolve(DistributionChannel $channel): array
    {
        $config = is_array($channel->channel_config) ? $channel->channel_config : [];
        $payload = $config[self::CONFIG_KEY] ?? null;

        if (is_string($payload) && $payload !== '') {
            try {
                $cookie = (string) Crypt::decryptString($payload);
                if (trim($cookie) !== '') {
                    return ['cookie' => trim($cookie), 'source' => 'channel'];
                }
            } catch (Throwable) {
                // 密钥轮换或数据损坏：按「未配置」处理，由 health 明确报错。
            }
        }

        $platform = (string) ($config['platform'] ?? '');
        $fromEnv = config('geoflow.platform_api.credentials.'.$platform);
        if (is_string($fromEnv) && trim($fromEnv) !== '') {
            return ['cookie' => trim($fromEnv), 'source' => 'env'];
        }

        return ['cookie' => null, 'source' => 'none'];
    }

    public function store(DistributionChannel $channel, string $cookie): void
    {
        $cookie = trim($cookie);
        if ($cookie === '') {
            throw new \InvalidArgumentException('Cookie 不能为空。');
        }
        // 只保留 key=value; 形式，剥掉浏览器里可能带上的换行与「Cookie:」前缀。
        $cookie = preg_replace('/^\s*cookie\s*:\s*/i', '', $cookie) ?? $cookie;
        $cookie = preg_replace('/\s*[\r\n]+\s*/', '; ', $cookie) ?? $cookie;
        $cookie = rtrim(trim($cookie), ';').';';

        $config = is_array($channel->channel_config) ? $channel->channel_config : [];
        $config[self::CONFIG_KEY] = Crypt::encryptString($cookie);
        $channel->forceFill(['channel_config' => $config])->save();
    }

    public function forget(DistributionChannel $channel): void
    {
        $config = is_array($channel->channel_config) ? $channel->channel_config : [];
        unset($config[self::CONFIG_KEY]);
        $channel->forceFill(['channel_config' => $config])->save();
    }
}
