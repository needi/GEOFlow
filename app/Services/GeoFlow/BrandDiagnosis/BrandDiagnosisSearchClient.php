<?php

namespace App\Services\GeoFlow\BrandDiagnosis;

/** 品牌诊断的外部搜索能力（实现：Tavily）。 */
interface BrandDiagnosisSearchClient
{
    /**
     * @return list<array{title:string,url:string,content:string,score:float}>
     *
     * @throws \RuntimeException 未配置、网络失败或额度不足时抛出，由调用方降级处理
     */
    public function search(string $query, int $limit): array;
}
