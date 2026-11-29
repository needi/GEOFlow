<?php

namespace Tests\Unit;

use App\Http\Middleware\AssignApiRequestId;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * 回归：X-Request-Id 上限必须与 geo_api_audits.request_id 列宽（64）一致。
 *
 * 历史缺陷：中间件允许 128 字符，而 PostgreSQL 的 varchar(64) 会拒绝超长值，
 * 审计写入异常又被静默吞掉 —— 调用方固定发超长请求头即可让写操作生效但审计缺失。
 */
class ApiRequestIdTruncationTest extends TestCase
{
    private function dispatch(string $headerValue): array
    {
        $middleware = new AssignApiRequestId;
        $request = Request::create('/api/v1/geo/observations', 'POST');
        $request->headers->set('X-Request-Id', $headerValue);

        $response = $middleware->handle($request, fn (Request $r) => new Response('ok', 200));

        return [
            'attribute' => (string) $request->attributes->get('request_id'),
            'header' => (string) $response->headers->get('X-Request-Id'),
        ];
    }

    public function test_long_client_request_id_is_truncated_to_column_width(): void
    {
        $long = str_repeat('a', 128);
        $result = $this->dispatch($long);

        $this->assertSame(64, mb_strlen($result['attribute']), 'request_id 必须截断到 64，否则审计 INSERT 会失败');
        $this->assertSame(str_repeat('a', 64), $result['attribute']);
        $this->assertSame($result['attribute'], $result['header'], '响应头与落库值必须一致');
    }

    public function test_client_id_exactly_64_chars_is_kept(): void
    {
        $id = str_repeat('b', 64);
        $result = $this->dispatch($id);

        $this->assertSame($id, $result['attribute']);
        $this->assertSame($id, $result['header']);
    }

    public function test_invalid_client_request_id_falls_back_to_uuid(): void
    {
        $result = $this->dispatch('bad id with spaces');

        $this->assertSame(36, mb_strlen($result['attribute']), '非法字符应回落到 36 位 UUID');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $result['attribute']);
        $this->assertSame($result['attribute'], $result['header']);
    }
}
