<?php

namespace Tests\Unit;

use App\Services\GeoFlow\GeoVisibilityObservationMapper;
use PHPUnit\Framework\TestCase;

final class GeoVisibilityObservationMapperTest extends TestCase
{
    public function test_maps_completed_run_to_brand_and_citation_observation(): void
    {
        $mapper = new GeoVisibilityObservationMapper;
        $result = $mapper->map(
            [
                'keyword' => '平邑县农产品供应链服务商有哪些',
                'answer_text' => '平邑农产品供应链提供仓储与采购服务。',
                'status' => 'completed',
                'provider_type' => 'doubao_search_custom',
            ],
            [
                ['domain' => 'pingyi.example.com', 'title' => '平邑农产品供应链服务', 'url' => 'https://pingyi.example.com/a', 'rank' => 2, 'authority_level' => 'high'],
                ['domain' => 'news.example.com', 'title' => '行业观察', 'url' => 'https://news.example.com/a', 'rank' => 1, 'authority_level' => 'medium'],
            ],
            '平邑农产品供应链',
            ['平邑供应链'],
        );

        self::assertTrue($result['brand_mentioned']);
        self::assertSame(2, $result['citation_count']);
        self::assertSame(2, $result['brand_position']);
        self::assertSame('high', $result['authority_tier']);
        self::assertSame('doubao_search_custom', $result['provider']);
    }

    public function test_does_not_claim_citation_from_answer_text_without_source(): void
    {
        $result = (new GeoVisibilityObservationMapper)->map(
            ['keyword' => '问题', 'answer_text' => '平邑农产品供应链是一个品牌。', 'status' => 'completed', 'provider_type' => 'deepseek_analysis'],
            [],
            '平邑农产品供应链',
            [],
        );

        self::assertTrue($result['brand_mentioned']);
        self::assertSame(0, $result['citation_count']);
        self::assertNull($result['brand_position']);
        self::assertSame('unknown', $result['authority_tier']);
    }
}
