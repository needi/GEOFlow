<?php

namespace App\Services\GeoFlow\BrandDiagnosis;

use App\Models\AiModel;

/**
 * 品牌诊断的模型调用抽象。
 *
 * 生产实现走 Laravel AI SDK；测试可用伪造实现，避免网络依赖。
 */
interface BrandDiagnosisModelClient
{
    /** @return string 模型原始文本输出（应为 JSON） */
    public function complete(AiModel $model, string $system, string $input, int $timeout): string;
}
