<?php

namespace App\Services\GeoFlow\BrandDiagnosis;

use App\Models\AiModel;
use App\Models\BrandDiagnosis;
use RuntimeException;
use Throwable;

/**
 * 品牌诊断四阶段流水线：每个阶段一次模型调用，阶段产物落库便于断点诊断。
 */
final class BrandDiagnosisPipeline
{
    public function __construct(
        private readonly BrandDiagnosisModelClient $client,
        private readonly BrandDiagnosisReportBuilder $builder,
        private readonly BrandDiagnosisResearch $research,
    ) {}

    public function run(BrandDiagnosis $diagnosis): void
    {
        $model = $this->resolveModel($diagnosis);
        $fallback = $this->fallbackModel($model);
        $timeout = max(30, (int) config('geoflow.brand_diagnosis.stage_timeout_seconds', 180));

        $diagnosis->markRunning('RESEARCH', 3);
        $research = $this->research->collect($diagnosis);
        $diagnosis->storeResearch($research, $research['enabled'] ? 10 : 6);
        $reference = (string) ($research['formatted'] ?? '');

        $diagnosis->markRunning('STAGE1', 15);

        $stageOne = $this->call(
            $diagnosis, $model, $timeout, 1,
            BrandDiagnosisPrompts::stageOne($diagnosis, $reference),
            $fallback,
        );
        BrandDiagnosisPrompts::assertStageOne($stageOne);
        $diagnosis->storeStage(1, $stageOne, 35);

        $stageTwo = $this->call(
            $diagnosis, $model, $timeout, 2,
            BrandDiagnosisPrompts::stageTwo($diagnosis, $stageOne, $reference),
            $fallback,
        );
        BrandDiagnosisPrompts::assertStageTwo($stageTwo);
        $diagnosis->storeStage(2, $stageTwo, 55);

        $stageThree = $this->call(
            $diagnosis, $model, $timeout, 3,
            BrandDiagnosisPrompts::stageThree($diagnosis, $reference),
            $fallback,
        );
        BrandDiagnosisPrompts::assertStageThree($stageThree);
        $diagnosis->storeStage(3, $stageThree, 75);

        $stageFour = $this->call(
            $diagnosis, $model, $timeout, 4,
            BrandDiagnosisPrompts::stageFour($diagnosis, $stageOne, $stageTwo, $stageThree),
            $fallback,
        );
        BrandDiagnosisPrompts::assertStageFour($stageFour);
        $diagnosis->storeStage(4, $stageFour, 92);

        $report = $this->builder->build($diagnosis, $stageOne, $stageTwo, $stageThree, $stageFour, $research);
        $score = $this->builder->scoreOf($report);
        $diagnosis->markCompleted($report, $score, $this->builder->levelOf($score));
    }

    /** @param array{0:string,1:string} $prompt
     *  @return array<string,mixed>
     */
    private function call(BrandDiagnosis $diagnosis, AiModel $model, int $timeout, int $stage, array $prompt, ?AiModel $fallback = null): array
    {
        [$system, $user] = $prompt;
        $lastError = null;

        foreach ([0, 1] as $attempt) {
            $hint = $stage === 2
                ? "\n\n上一次输出被截断或不是合法 JSON：请只输出一个合法 JSON 对象；results 每平台最多 1 条、questionDetails 最多 6 条、snippet ≤40 字。"
                : "\n\n上一次输出无法解析：请只输出一个合法 JSON 对象，不要任何解释、注释或代码块标记。";
            $input = $attempt === 0 ? $user : $user.$hint;

            try {
                $text = $this->client->complete($model, $system, $input, $timeout);

                return BrandDiagnosisJson::parse($text);
            } catch (Throwable $exception) {
                $lastError = $exception;
            }
        }

        // 主模型两次都失败时，换同账号下另一可用模型再试一次
        if ($fallback instanceof AiModel && (int) $fallback->getKey() !== (int) $model->getKey()) {
            try {
                $text = $this->client->complete($fallback, $system, $user, $timeout);

                return BrandDiagnosisJson::parse($text);
            } catch (Throwable $exception) {
                $lastError = $exception;
            }
        }

        throw new RuntimeException(
            sprintf('第 %d 阶段生成失败（%s）：%s', $stage, $model->name ?? $model->model_id, $lastError?->getMessage() ?? '未知错误'),
            0,
            $lastError,
        );
    }

    /** 备用模型：第一个与主模型不同的启用模型。 */
    private function fallbackModel(AiModel $primary): ?AiModel
    {
        return AiModel::query()
            ->active()
            ->whereKeyNot($primary->getKey())
            ->orderBy('id')
            ->first();
    }

    private function resolveModel(BrandDiagnosis $diagnosis): AiModel
    {
        $model = $diagnosis->model_id !== null ? AiModel::query()->find($diagnosis->model_id) : null;

        if (! $model instanceof AiModel) {
            $model = AiModel::query()->active()->orderByRaw('CASE WHEN owner_admin_id IS NULL THEN 0 ELSE 1 END')->orderBy('id')->first();
        }

        if (! $model instanceof AiModel) {
            throw new RuntimeException('没有可用的 AI 模型：请先在「AI 模型」中配置并启用一个模型。');
        }

        return $model;
    }
}
