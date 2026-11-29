<?php

namespace App\Console\Commands;

use App\Models\GeoProject;
use App\Services\GeoFlow\GeoUsageReportService;
use Illuminate\Console\Command;

/**
 * 按项目 + 查询统计模型调用与估算费用（#9）。
 * 价格口径在 config/geo_pricing.php，改价不用改代码。
 */
class GeoFlowGeoUsageCommand extends Command
{
    protected $signature = 'geoflow:geo:usage
        {--project= : 只统计指定项目 slug}
        {--query= : 只看包含该文本的查询}
        {--days=30 : 统计最近多少天}
        {--json : 输出 JSON}';

    protected $description = 'Report GEO model call volume and estimated cost per project/query';

    public function handle(GeoUsageReportService $service): int
    {
        $project = null;
        $slug = trim((string) $this->option('project'));
        if ($slug !== '') {
            $project = GeoProject::query()->where('slug', $slug)->first();
            if (! $project instanceof GeoProject) {
                $this->error(sprintf('项目不存在：%s', $slug));

                return self::FAILURE;
            }
        }

        $report = $service->report($project, (int) $this->option('days'), (string) $this->option('query'));

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        if ($report['rows'] === []) {
            $this->info('统计窗口内没有调用记录。');
            $this->line($report['notes'][0] ?? '');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($report['rows'] as $row) {
            $rows[] = [
                mb_substr((string) $row['project'], 0, 12),
                mb_substr((string) $row['query'], 0, 22),
                (string) $row['provider'],
                (int) $row['calls'],
                (int) $row['completed'],
                (int) $row['failed'],
                (int) $row['prompt_tokens'],
                (int) $row['completion_tokens'],
                number_format((float) $row['cost'], 4),
            ];
        }

        $this->table(['项目', '查询', '引擎', '调用', '成功', '失败', '输入token', '输出token', '估算费用(元)'], $rows);

        $totals = $report['totals'];
        $this->line(sprintf(
            '合计：调用 %d（成功 %d / 失败 %d），输入 %d token，输出 %d token，估算 %.4f 元（其中 %d 次为估算 token）。',
            (int) $totals['calls'], (int) $totals['completed'], (int) $totals['failed'],
            (int) $totals['prompt_tokens'], (int) $totals['completion_tokens'], (float) $totals['cost'], (int) $totals['estimated_runs'],
        ));
        foreach ($report['notes'] as $note) {
            $this->line('口径：'.$note);
        }

        return self::SUCCESS;
    }
}
