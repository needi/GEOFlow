<?php

namespace App\Jobs;

use App\Models\BrandDiagnosis;
use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisPipeline;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** 品牌诊断生成任务：4 个阶段顺序调用模型，进度实时落库。 */
final class GenerateBrandDiagnosisJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 850;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $diagnosisId)
    {
        $this->onQueue('geoflow');
    }

    public function uniqueId(): string
    {
        return 'brand-diagnosis-'.$this->diagnosisId;
    }

    public function handle(BrandDiagnosisPipeline $pipeline): void
    {
        $diagnosis = BrandDiagnosis::query()->find($this->diagnosisId);
        if (! $diagnosis instanceof BrandDiagnosis || $diagnosis->isCompleted()) {
            return;
        }

        try {
            $pipeline->run($diagnosis);
        } catch (Throwable $exception) {
            $diagnosis->markFailed($exception->getMessage());
            Log::warning('brand_diagnosis_failed', [
                'diagnosis_id' => $this->diagnosisId,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        BrandDiagnosis::query()->whereKey($this->diagnosisId)->whereIn('status', [
            BrandDiagnosis::STATUS_PENDING,
            BrandDiagnosis::STATUS_RUNNING,
        ])->first()?->markFailed($exception?->getMessage() ?? '任务异常结束');
    }
}
