<?php

namespace App\Console\Commands;

use App\Models\GeoProject;
use Illuminate\Console\Command;

/**
 * 维护项目竞品清单（#8 share-of-voice 的输入）。
 */
class GeoFlowGeoCompetitorsCommand extends Command
{
    protected $signature = 'geoflow:geo:competitors
        {project : 项目 slug}
        {--set= : 逗号分隔的竞品名称，覆盖写入}
        {--add= : 逗号分隔，追加}
        {--clear : 清空竞品清单}
        {--json : 输出 JSON}';

    protected $description = 'List or update the competitor brand list of a GEO project';

    public function handle(): int
    {
        $slug = trim((string) $this->argument('project'));
        $project = GeoProject::query()->where('slug', $slug)->first();
        if (! $project instanceof GeoProject) {
            $this->error(sprintf('项目不存在：%s', $slug));

            return self::FAILURE;
        }

        $current = array_values(array_map(static fn (mixed $v): string => trim((string) $v), (array) ($project->competitor_brands ?? [])));
        $changed = false;

        if ((bool) $this->option('clear')) {
            $current = [];
            $changed = true;
        }

        $set = $this->split((string) $this->option('set'));
        if ($set !== []) {
            $current = $set;
            $changed = true;
        }

        $add = $this->split((string) $this->option('add'));
        if ($add !== []) {
            $current = array_values(array_unique(array_merge($current, $add)));
            $changed = true;
        }

        if ($changed) {
            $project->forceFill(['competitor_brands' => $current])->save();
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode(['project' => (string) $project->slug, 'competitors' => $current], JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->line(sprintf('%s 竞品清单（%d）：%s', $project->slug, count($current), $current === [] ? '空' : implode('、', $current)));
        if ($changed) {
            $this->info('已保存。新观测才会统计竞品，历史观测不回填。');
        }

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function split(string $raw): array
    {
        return array_values(array_filter(array_map(
            static fn (string $v): string => trim($v),
            preg_split('/[,，、]/u', $raw) ?: [],
        ), static fn (string $v): bool => $v !== ''));
    }
}
