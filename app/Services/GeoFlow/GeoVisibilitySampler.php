<?php

namespace App\Services\GeoFlow;

use App\Models\AiVisibilityRun;

/**
 * 采样入口抽象：定时复测只依赖这个窄接口，便于测试注入假采样器
 * （AiVisibilityCollectionService 是 final 类，无法 mock），也便于后续换供应商。
 */
interface GeoVisibilitySampler
{
    /** @return array<string,AiVisibilityRun> */
    public function sample(string $query): array;
}
