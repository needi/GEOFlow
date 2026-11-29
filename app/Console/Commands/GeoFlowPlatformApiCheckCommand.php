<?php

namespace App\Console\Commands;

use App\Models\DistributionChannel;
use App\Services\GeoFlow\Distribution\PlatformApi\PlatformApiCatalog;
use App\Services\GeoFlow\Distribution\PlatformApi\PlatformApiPublisher;
use Illuminate\Console\Command;

/**
 * 检测所有「平台直连」渠道的登录态。
 *
 * 用法：
 *   php artisan geoflow:platform-api:check
 *   php artisan geoflow:platform-api:check --channel=12
 *
 * 退出码：全部有效=0；有失效/未配置=1。可直接挂到巡检脚本里。
 */
class GeoFlowPlatformApiCheckCommand extends Command
{
    protected $signature = 'geoflow:platform-api:check {--channel= : 只检测指定渠道 ID}';

    protected $description = '检测平台直连渠道（知乎/掘金）的 Cookie 登录态是否有效';

    public function handle(PlatformApiPublisher $publisher): int
    {
        $query = DistributionChannel::query()
            ->where('channel_type', DistributionChannel::TYPE_PLATFORM_API)
            ->orderBy('id');

        if ($this->option('channel')) {
            $query->whereKey((int) $this->option('channel'));
        }

        $channels = $query->get();
        if ($channels->isEmpty()) {
            $this->warn('没有找到 platform_api 渠道。请先在后台「分发渠道」里新建一个「平台直连」通道。');

            return self::SUCCESS;
        }

        $rows = [];
        $failed = 0;
        foreach ($channels as $channel) {
            $config = $channel->resolvedPlatformApiConfig();
            $result = $publisher->health($channel);
            $ok = (bool) ($result['ok'] ?? false);
            if (! $ok) {
                $failed++;
            }
            $rows[] = [
                (int) $channel->id,
                (string) $channel->name,
                PlatformApiCatalog::label((string) $config['platform']),
                (string) $config['mode'],
                $ok ? '<fg=green>有效</>' : '<fg=red>无效</>',
                (string) ($result['account'] ?? ''),
                mb_substr((string) ($result['message'] ?? ''), 0, 60),
            ];
        }

        $this->table(['ID', '渠道', '平台', '模式', '状态', '账号', '说明'], $rows);

        if ($failed > 0) {
            $this->newLine();
            $this->error($failed.' 个渠道登录态无效。修复方法：');
            $this->line('  1) 浏览器登录对应平台 → F12 → Network → 任意请求 → Request Headers → 复制整行 Cookie');
            $this->line('  2) 后台「分发渠道 → 编辑 → 登录 Cookie」粘贴并保存');
            $this->line('  3) 重新执行：php artisan geoflow:platform-api:check');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
