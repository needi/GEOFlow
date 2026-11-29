<?php

namespace App\Services\GeoFlow\Distribution\PlatformApi\Drivers;

use RuntimeException;

/**
 * 平台直连 driver 契约。
 *
 * 每个 driver 只负责「用一份 Cookie 打该平台私有接口」，不碰数据库、不碰队列：
 * 幂等、重试、状态机全部由 DistributionOrchestrator 负责。
 */
interface PlatformApiDriverInterface
{
    public function platform(): string;

    /**
     * 校验登录态是否有效。
     *
     * @param  array<string,mixed>  $config
     * @return array{ok:bool,account:?string,message:string}
     */
    public function health(string $cookie, array $config): array;

    /**
     * 写入平台。成功返回远端标识；失败必须抛异常（交由编排器重试/记错）。
     *
     * @param  array<string,mixed>  $article  payload['article']
     * @param  array<string,mixed>  $config   resolvedPlatformApiConfig()
     * @return array{remote_id:string,remote_url:string,remote_meta:array<string,mixed>}
     *
     * @throws RuntimeException
     */
    public function publish(string $cookie, array $article, array $config): array;
}
