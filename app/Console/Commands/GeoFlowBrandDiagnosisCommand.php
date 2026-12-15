<?php

namespace App\Console\Commands;

use App\Models\BrandDiagnosis;
use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisPipeline;
use Illuminate\Console\Command;

/** 同步执行一条品牌诊断（队列异常时的人工兜底入口）。 */
class GeoFlowBrandDiagnosisCommand extends Command
{
    protected $signature = 'geoflow:brand-diagnosis
        {diagnosis : 诊断记录 ID}
        {--force : 已完成/生成中的记录也强制重跑}';

    protected $description = '同步执行品牌 GEO 诊断四阶段流水线（运维兜底，正常走队列）';

    public function handle(BrandDiagnosisPipeline $pipeline): int
    {
        $diagnosis = BrandDiagnosis::query()->find((int) $this->argument('diagnosis'));
        if (! $diagnosis instanceof BrandDiagnosis) {
            $this->error('找不到诊断记录：'.$this->argument('diagnosis'));

            return self::FAILURE;
        }

        if (! $this->option('force') && $diagnosis->isRunning()) {
            $this->warn('该记录正在生成中；确认要重跑请加 --force');

            return self::FAILURE;
        }

        if ($this->option('force')) {
            $diagnosis->resetForRerun();
        }

        $this->info(sprintf('开始诊断 #%d：%s / %s', $diagnosis->getKey(), $diagnosis->brand_name, $diagnosis->product_type));

        try {
            $pipeline->run($diagnosis);
        } catch (\Throwable $exception) {
            $diagnosis->refresh();
            $this->error('生成失败：'.$diagnosis->error);
            $this->line('排查：docker logs --tail 80 geoflow-queue');

            return self::FAILURE;
        }

        $diagnosis->refresh();
        $this->info(sprintf('完成：评分 %d（%s）', (int) $diagnosis->score, (string) $diagnosis->level));
        $this->line('分享链接：'.$diagnosis->publicUrl());

        return self::SUCCESS;
    }
}
