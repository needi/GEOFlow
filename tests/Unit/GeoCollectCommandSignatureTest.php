<?php

namespace Tests\Unit;

use App\Console\Commands\GeoFlowCollectGeoVisibilityCommand;
use PHPUnit\Framework\TestCase;

/**
 * 回归：queries 是可选参数（空则采集全部已登记查询）。
 *
 * 历史缺陷：签名写成 {queries*}，而 handle() 明确按「空=全部」处理，
 * 结果 `artisan geoflow:geo:collect <slug> --dry-run` 直接报
 * "Not enough arguments (missing: queries)"。
 */
class GeoCollectCommandSignatureTest extends TestCase
{
    public function test_queries_argument_is_optional(): void
    {
        $command = new GeoFlowCollectGeoVisibilityCommand;
        $definition = $command->getDefinition();

        $this->assertTrue($definition->hasArgument('queries'));
        $this->assertFalse(
            $definition->getArgument('queries')->isRequired(),
            'queries 必须可选，否则不带查询的采集命令跑不起来'
        );
        $this->assertTrue($definition->getArgument('queries')->isArray(), 'queries 应可传多个');
        $this->assertTrue($definition->hasOption('dry-run'));
    }
}
