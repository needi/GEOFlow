<?php

namespace Tests\Unit;

use App\Services\GeoFlow\BrandDiagnosis\BrandDiagnosisJson;
use PHPUnit\Framework\TestCase;

class BrandDiagnosisJsonTest extends TestCase
{
    public function test_parses_plain_and_fenced_json(): void
    {
        $this->assertSame(['a' => 1], BrandDiagnosisJson::parse('{"a":1}'));
        $this->assertSame(['a' => 1], BrandDiagnosisJson::parse("```json\n{\"a\":1}\n```"));
    }

    public function test_salvages_truncated_output_by_closing_brackets(): void
    {
        $truncated = '{"shouluResults":[{"platformCode":2,"platformName":"豆包","results":[{"question":"测试问题","mentioned":true,"snippet":"被截断的摘要';
        $decoded = BrandDiagnosisJson::parse($truncated);

        $this->assertArrayHasKey('shouluResults', $decoded);
        $this->assertSame(2, $decoded['shouluResults'][0]['platformCode']);
    }

    public function test_salvage_keeps_complete_prefix_and_drops_partial_tail(): void
    {
        $truncated = '{"a":{"b":[1,2,3]}, "c":{"d":"未写完';
        $salvaged = BrandDiagnosisJson::salvageTruncated($truncated);

        $this->assertNotNull($salvaged);
        $decoded = json_decode($salvaged, true);
        $this->assertSame(['b' => [1, 2, 3]], $decoded['a']);
        $this->assertArrayNotHasKey('c', $decoded);
    }

    public function test_repairs_trailing_commas_and_smart_quotes(): void
    {
        $text = "{\"a\":“值”, \"b\":[1,2,],}";
        $decoded = BrandDiagnosisJson::parse($text);

        $this->assertSame('值', $decoded['a']);
        $this->assertSame([1, 2], $decoded['b']);
    }
}
