<?php

namespace App\Console\Commands;

use App\Services\GeoFlow\ArticleAiQualityHealthService;
use Illuminate\Console\Command;

class ArticleAiQualityHealthCommand extends Command
{
    protected $signature = 'geoflow:ai-quality-health {--json} {--probe} {--wait=10} {--tolerate-unready : 检查执行成功即返回 0，便于每分钟调度；不就绪的状态由 snapshot/transition 记录}';

    protected $description = 'Check article AI quality queue readiness and optionally run a front-queue probe';

    public function handle(ArticleAiQualityHealthService $health): int
    {
        $probe = $this->option('probe')
            ? $health->probe((int) $this->option('wait'))
            : null;
        $snapshot = $health->snapshot(recordTransition: true);
        if ($probe !== null) {
            $snapshot['probe'] = $probe;
            if (! $snapshot['probe']['passed']) {
                $snapshot['status'] = 'unavailable';
                $snapshot['issues'][] = (string) $snapshot['probe']['error'];
            }
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line(sprintf('AI quality service: %s', $snapshot['status']));
            foreach ($snapshot['issues'] as $issue) {
                $this->warn((string) $issue);
            }
        }

        // 调度器把非 0 退出码记成 ERROR。每分钟轮询一个"观测型"检查时，
        // "服务未就绪"是正常观测结果而不是任务失败，否则每天上千条 ERROR 淹掉真错误。
        // 人工/监控仍可用默认语义（不就绪=非 0），加 --tolerate-unready 才放宽。
        if ($this->option('tolerate-unready')) {
            return self::SUCCESS;
        }

        return $snapshot['status'] === 'healthy' ? self::SUCCESS : self::FAILURE;
    }
}
