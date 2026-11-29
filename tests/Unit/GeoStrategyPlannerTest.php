<?php

namespace Tests\Unit;

use App\Services\GeoFlow\GeoStrategyPlanner;
use PHPUnit\Framework\TestCase;

final class GeoStrategyPlannerTest extends TestCase
{
    public function test_strong_observation_gets_full_score_and_no_gap_actions(): void
    {
        $result = (new GeoStrategyPlanner)->evaluate([
            'brand_mentioned' => true,
            'citation_count' => 2,
            'brand_position' => 2,
            'authority_tier' => 'high',
        ]);

        self::assertSame(90, $result['score']);
        self::assertSame('strong', $result['status']);
        self::assertSame([], $result['actions']);
    }

    public function test_missing_brand_and_citations_create_auditable_actions(): void
    {
        $result = (new GeoStrategyPlanner)->evaluate([
            'brand_mentioned' => false,
            'citation_count' => 0,
            'brand_position' => 0,
            'authority_tier' => 'unknown',
        ]);

        self::assertSame(0, $result['score']);
        self::assertSame('gap', $result['status']);
        self::assertSame(
            ['create_answer_page', 'publish_evidence_article', 'refresh_source_content', 'rerun_visibility_probe'],
            array_column($result['actions'], 'type'),
        );
    }

    public function test_medium_position_and_authority_are_scored_without_overclaiming(): void
    {
        $result = (new GeoStrategyPlanner)->score([
            'brand_mentioned' => true,
            'citation_count' => 1,
            'brand_position' => 7,
            'authority_tier' => 'medium',
        ]);

        self::assertSame(63, $result['score']);
        self::assertSame(10, $result['breakdown']['citation_position']);
        self::assertSame(8, $result['breakdown']['source_authority']);
    }
}
