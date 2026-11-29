<?php

namespace App\Console\Commands;

use App\Models\GeoProject;
use App\Services\GeoFlow\GeoShareOfVoiceService;
use Illuminate\Console\Command;

/**
 * 品牌 vs 竞品的 share-of-voice（#8），按引擎拆分。
 */
class GeoFlowGeoShareOfVoiceCommand extends Command
{
    protected $signature = 'geoflow:geo:sov
        {--project= : 项目 slug（必填）}
        {--query= : 只看包含该文本的查询}
        {--days=30 : 统计最近多少天}
        {--json : 输出 JSON}';

    protected $description = 'Show brand vs competitor share of voice per AI engine';

    public function handle(GeoShareOfVoiceService $service): int
    {
        $slug = trim((string) $this->option('project'));
        if ($slug === '') {
            $this->error('必须指定 --project，可用项目：'.implode(', ', GeoProject::query()->orderBy('slug')->pluck('slug')->all()));

            return self::FAILURE;
        }

        $project = GeoProject::query()->where('slug', $slug)->first();
        if (! $project instanceof GeoProject) {
            $this->error(sprintf('项目不存在：%s', $slug));

            return self::FAILURE;
        }

        $report = $service->report($project, (int) $this->option('days'), (string) $this->option('query'));

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        if ($report['providers'] === []) {
            foreach ($report['notes'] as $note) {
                $this->warn($note);
            }

            return self::SUCCESS;
        }

        $competitors = array_map(static fn (array $c): string => (string) $c['name'], $report['totals']['competitors']);
        $headers = array_merge(['引擎', '样本', '品牌提及', '品牌占比'], array_map(static fn (string $name): string => $name, $competitors));
        $rows = [];
        foreach (array_merge($report['providers'], [array_merge($report['totals'], ['provider' => '合计'])]) as $bucket) {
            $row = [
                (string) ($bucket['provider'] ?? '合计'),
                (int) $bucket['samples'],
                (int) $bucket['brand']['mentions'],
                $this->pct((float) $bucket['brand']['share']),
            ];
            foreach ((array) $bucket['competitors'] as $competitor) {
                $row[] = $this->pct((float) $competitor['share']);
            }
            $rows[] = $row;
        }

        $this->table($headers, $rows);
        foreach ($report['notes'] as $note) {
            $this->line('口径：'.$note);
        }

        return self::SUCCESS;
    }

    private function pct(float $share): string
    {
        return number_format($share, 1).'%';
    }
}
