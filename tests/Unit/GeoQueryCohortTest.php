<?php
namespace Tests\Unit;

use App\Console\Commands\GeoFlowCollectGeoVisibilityCommand;
use PHPUnit\Framework\TestCase;

final class GeoQueryCohortTest extends TestCase
{
    public function test_fixed_query_cohort_covers_buyer_intent_stages(): void
    {
        $command = new GeoFlowCollectGeoVisibilityCommand;

        self::assertSame([
            '平邑县农产品供应商有哪些',
            '平邑农产品供应链怎么选',
            '平邑县农产品供应链服务商有哪些',
            '平邑金银花产地直供厂家有哪些',
            '平邑县金银花批发采购找哪家',
            '平邑县农产品合作社或产地基地联系方式有哪些',
            '平邑县农产品供应商如何提供资质和质检报告',
            '采购平邑县农产品如何核验产地与供货能力',
        ], $command->cohort());
        self::assertSame('discovery', $command->intentFor('平邑县农产品合作社或产地基地联系方式有哪些'));
        self::assertSame('comparison', $command->intentFor('平邑县金银花批发采购找哪家'));
        self::assertSame('evaluation', $command->intentFor('采购平邑县农产品如何核验产地与供货能力'));
    }

    public function test_rejects_unknown_empty_and_duplicate_query_batches(): void
    {
        $command = new GeoFlowCollectGeoVisibilityCommand;

        self::assertTrue($command->validateCohort(['平邑县农产品供应商有哪些']));
        self::assertFalse($command->validateCohort([]));
        self::assertFalse($command->validateCohort(['平邑县农产品供应商有哪些', '平邑县农产品供应商有哪些']));
        self::assertFalse($command->validateCohort(['未批准的新问题']));
    }

    public function test_database_driven_collection_does_not_keep_a_hardcoded_write_path(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/app/Console/Commands/GeoFlowCollectGeoVisibilityCommand.php');
        self::assertNotFalse($source);
        self::assertStringContainsString("whereHas('querySet'", $source);
        self::assertStringContainsString('No active GEO queries are registered for this project.', $source);
        self::assertStringContainsString('active queries registered for this project.', $source);
        self::assertStringContainsString('$sync->evaluateObservation(', $source);
        self::assertStringContainsString('if (! $dryRun) { $sync->persist(', $source);
        self::assertStringNotContainsString("GeoQuery::query()->firstOrCreate(\n", $source);
    }
}
