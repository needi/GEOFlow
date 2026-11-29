<?php

namespace App\Console\Commands;

use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Services\GeoFlow\GeoObservationDiffService;
use Illuminate\Console\Command;

/**
 * 同 prompt 复测 diff：把同一查询的相邻两次观测放在一起比，
 * 列出分数差、提及变化、引用增减、来源域名进出。
 * 采样条件（query/provider/model/prompt）不一致时只报原因，不给分数差。
 */
class GeoFlowGeoDiffCommand extends Command
{
    protected $signature = 'geoflow:geo:diff
        {--project= : 只对比指定项目 slug}
        {--query= : 只看包含该文本的查询}
        {--from= : 基准观测 ID（配合 --to 精确对比两次）}
        {--to= : 对比观测 ID}
        {--pairs=20 : 相邻观测对最多输出多少条}
        {--json : 输出 JSON（便于接后台或脚本）}';

    protected $description = 'Diff adjacent GEO observations for the same query, provider, model and prompt';

    public function handle(GeoObservationDiffService $service): int
    {
        $fromId = (int) $this->option('from');
        $toId = (int) $this->option('to');

        if (($fromId > 0) !== ($toId > 0)) {
            $this->error('--from 与 --to 必须同时给出。');

            return self::FAILURE;
        }

        if ($fromId > 0) {
            return $this->comparePair($service, $fromId, $toId);
        }

        return $this->listPairs($service);
    }

    private function comparePair(GeoObservationDiffService $service, int $fromId, int $toId): int
    {
        $before = GeoObservation::query()->find($fromId);
        $after = GeoObservation::query()->find($toId);

        if (! $before instanceof GeoObservation || ! $after instanceof GeoObservation) {
            $this->error(sprintf('观测不存在：from=%d to=%d', $fromId, $toId));

            return self::FAILURE;
        }
        if ((int) $before->geo_project_id !== (int) $after->geo_project_id) {
            $this->error('两次观测不属于同一个项目，不能对比。');

            return self::FAILURE;
        }

        $diff = $service->diff($before, $after);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($diff, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return $diff['comparable'] ? self::SUCCESS : self::FAILURE;
        }

        $this->renderDetail($diff);

        return $diff['comparable'] ? self::SUCCESS : self::FAILURE;
    }

    private function listPairs(GeoObservationDiffService $service): int
    {
        $slug = trim((string) $this->option('project'));
        $project = null;
        if ($slug !== '') {
            $project = GeoProject::query()->where('slug', $slug)->first();
            if (! $project instanceof GeoProject) {
                $this->error(sprintf('项目不存在：%s', $slug));

                return self::FAILURE;
            }
        }

        $pairs = $service->pairs($project, (string) $this->option('query'), (int) $this->option('pairs'));

        if ($pairs === []) {
            $this->info('没有可对比的相邻观测（同一 query 至少需要两次观测）。');

            return self::SUCCESS;
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($pairs, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $rows = [];
        $incomparable = 0;
        foreach ($pairs as $diff) {
            if (! $diff['comparable']) {
                $incomparable++;
            }
            $rows[] = [
                mb_substr((string) $diff['query'], 0, 24),
                sprintf('#%d→#%d', (int) $diff['before']['id'], (int) $diff['after']['id']),
                $diff['comparable']
                    ? sprintf('%d→%d (%+d)', (int) $diff['before']['score'], (int) $diff['after']['score'], (int) $diff['score_delta'])
                    : '不可比',
                $this->mentionText($diff),
                sprintf('%d→%d (%+d)', (int) $diff['before']['citation_count'], (int) $diff['after']['citation_count'], (int) $diff['citation_delta']),
                $diff['comparable'] ? ($this->joinOrDash($diff['domains']['added'])) : '-',
                $diff['comparable'] ? ($this->joinOrDash($diff['domains']['removed'])) : '-',
            ];
        }

        $this->table(['查询', '观测', '分数', '提及', '引用', '新增来源域名', '丢失来源域名'], $rows);
        $this->line(sprintf('共 %d 对；其中 %d 对采样条件不一致、未给分数差。', count($pairs), $incomparable));
        $this->line('口径：同一 query + provider + model + prompt 才对比；来源以 raw_payload.sources 的 URL/域名为准。');

        return self::SUCCESS;
    }

    /** @param array<string,mixed> $diff */
    private function renderDetail(array $diff): void
    {
        $before = $diff['before'];
        $after = $diff['after'];
        $conditions = $diff['conditions'];

        $this->line(sprintf('查询：%s', $diff['query']));
        $this->line(sprintf(
            '口径：provider=%s，model=%s，prompt=%s',
            $conditions['provider'] !== '' ? $conditions['provider'] : '-',
            $conditions['model_id'] !== null ? '#'.$conditions['model_id'] : '-',
            $conditions['prompt_sha1'] !== null ? 'sha1:'.substr((string) $conditions['prompt_sha1'], 0, 12) : '-',
        ));

        if (! $diff['comparable']) {
            $this->warn('两次观测采样条件不一致，不能算分数差：');
            foreach ($diff['blockers'] as $blocker) {
                $this->line(' - '.$blocker);
            }
        }

        $this->table(['观测', '时间', '分数', '提及', '引用', '品牌位置', '信源等级'], [
            ['基准 #'.$before['id'], $before['at'], $before['score'], $before['brand_mentioned'] ? '是' : '否', $before['citation_count'], $before['brand_position'] ?? '-', $before['authority_tier']],
            ['对比 #'.$after['id'], $after['at'], $after['score'], $after['brand_mentioned'] ? '是' : '否', $after['citation_count'], $after['brand_position'] ?? '-', $after['authority_tier']],
        ]);

        if ($diff['comparable']) {
            $this->line(sprintf(
                '分数差：%d → %d（%+d，%s）',
                $before['score'],
                $after['score'],
                (int) $diff['score_delta'],
                $diff['verdict'],
            ));
        }

        $this->line('新增来源：'.$this->joinOrDash($diff['sources']['added']));
        $this->line('丢失来源：'.$this->joinOrDash($diff['sources']['removed']));
        $this->line('保留来源：'.(int) $diff['sources']['retained'].' 条');
        $this->line('域名进出：+'.$this->joinOrDash($diff['domains']['added']).'  -'.$this->joinOrDash($diff['domains']['removed']));
    }

    /** @param array<string,mixed> $diff */
    private function mentionText(array $diff): string
    {
        if (! $diff['comparable']) {
            return '-';
        }
        if (! $diff['mention_changed']) {
            return $diff['after']['brand_mentioned'] ? '是' : '否';
        }

        return ($diff['before']['brand_mentioned'] ? '是' : '否').'→'.($diff['after']['brand_mentioned'] ? '是' : '否');
    }

    /** @param list<string> $items */
    private function joinOrDash(array $items): string
    {
        return $items === [] ? '-' : implode(',', array_slice($items, 0, 6)).(count($items) > 6 ? sprintf(' 等 %d 个', count($items)) : '');
    }
}
