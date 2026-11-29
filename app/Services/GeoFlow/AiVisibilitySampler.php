<?php

namespace App\Services\GeoFlow;

use App\Data\Ai\SystemAiIdentity;
use App\Models\AiVisibilityRun;
use App\Services\GeoFlow\AiVisibility\AiVisibilityCollectionService;

/** 生产实现：用系统 AI 身份调用现有可见度采集链路。 */
final class AiVisibilitySampler implements GeoVisibilitySampler
{
    public function __construct(private readonly AiVisibilityCollectionService $collection) {}

    /** @return array<string,AiVisibilityRun> */
    public function sample(string $query): array
    {
        return $this->collection->collect(SystemAiIdentity::forVisibilityCollection(), $query);
    }
}
