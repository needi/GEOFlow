<?php

namespace App\Services\GeoFlow\Distribution\PlatformApi;

/**
 * 平台直连目录：只收录「登录 Cookie 即可调用」的平台。
 *
 * - 与 platform_web（Chrome 扩展工单，人工执行）互补：这里是无人值守直连。
 * - content_format 决定分发给 driver 的是 HTML 还是 Markdown 原文。
 * - default_mode=draft 表示默认只建草稿，不直接对外发布。
 */
final class PlatformApiCatalog
{
    public const PLATFORMS = [
        'zhihu' => [
            'label' => '知乎',
            'home' => 'https://www.zhihu.com',
            'capabilities' => ['draft', 'publish'],
            'default_mode' => 'draft',
            'content_format' => 'html',
        ],
        'juejin' => [
            'label' => '掘金',
            'home' => 'https://juejin.cn',
            'capabilities' => ['draft'],
            'default_mode' => 'draft',
            'content_format' => 'markdown',
        ],
        'csdn' => [
            'label' => 'CSDN',
            'home' => 'https://blog.csdn.net',
            'capabilities' => ['draft'],
            'default_mode' => 'draft',
            'content_format' => 'markdown',
        ],
        'baijiahao' => [
            'label' => '百家号',
            'home' => 'https://baijiahao.baidu.com',
            'capabilities' => ['draft'],
            'default_mode' => 'draft',
            'content_format' => 'html',
        ],
    ];

    /** 导出给后台下拉框用。 */
    public static function options(): array
    {
        $options = [];
        foreach (self::PLATFORMS as $id => $meta) {
            $options[] = [
                'id' => $id,
                'label' => $meta['label'],
                'capabilities' => $meta['capabilities'],
                'default_mode' => $meta['default_mode'],
            ];
        }

        return $options;
    }

    public static function isSupported(string $platform): bool
    {
        return isset(self::PLATFORMS[$platform]);
    }

    public static function label(string $platform): string
    {
        return (string) (self::PLATFORMS[$platform]['label'] ?? $platform);
    }

    public static function meta(string $platform): array
    {
        return self::PLATFORMS[$platform] ?? [];
    }

    /** 该平台是否支持直接对外发布（否则只能落草稿）。 */
    public static function supportsPublish(string $platform): bool
    {
        return in_array('publish', self::PLATFORMS[$platform]['capabilities'] ?? [], true);
    }
}
