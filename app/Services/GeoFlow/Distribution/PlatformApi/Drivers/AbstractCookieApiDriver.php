<?php

namespace App\Services\GeoFlow\Distribution\PlatformApi\Drivers;

use Illuminate\Http\Client\Factory;
use RuntimeException;

/**
 * Cookie 直连 driver 的公共 HTTP 层。
 *
 * 平台私有接口的共性：带 Cookie、带 x-requested-with、要正确的 Referer/UA；
 * 未登录统一返回 401/403 —— 这里把「登录态失效」和「接口/参数错误」区分开，
 * 前者提示用户去换 Cookie（不重试），后者才是代码问题。
 */
abstract class AbstractCookieApiDriver implements PlatformApiDriverInterface
{
    protected const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    public function __construct(protected readonly Factory $http) {}

    abstract protected function referer(): string;

    /**
     * @param  array<string,mixed>|null  $json
     * @param  array<string,string>  $headers
     * @return array{status:int,json:mixed,body:string}
     */
    protected function request(string $cookie, string $method, string $url, ?array $json = null, array $headers = []): array
    {
        $pending = $this->withCookie($cookie, $headers)->withOptions($this->options());

        $method = strtoupper($method);
        $response = match ($method) {
            'GET' => $pending->get($url),
            'POST' => $pending->post($url, $json ?? []),
            'PUT' => $pending->put($url, $json ?? []),
            'PATCH' => $pending->patch($url, $json ?? []),
            'DELETE' => $pending->delete($url, $json ?? []),
            default => throw new RuntimeException('不支持的 HTTP 方法：'.$method),
        };

        return [
            'status' => $response->status(),
            'json' => $response->json(),
            'body' => mb_substr((string) $response->body(), 0, 300),
        ];
    }

    /**
     * application/x-www-form-urlencoded 提交（百家号这类老接口不吃 JSON）。
     *
     * @param  array<string,string>  $form
     * @param  array<string,string>  $headers
     * @return array{status:int,json:mixed,body:string,text:string}
     */
    protected function requestForm(string $cookie, string $url, array $form, array $headers = []): array
    {
        $response = $this->withCookie($cookie, $headers)
            ->withOptions($this->options())
            ->asForm()
            ->post($url, $form);

        return [
            'status' => $response->status(),
            'json' => $response->json(),
            'body' => mb_substr((string) $response->body(), 0, 300),
            'text' => (string) $response->body(),
        ];
    }

    /**
     * 取完整响应文本（HTML 里抓 token 等场景，不能截断）。
     *
     * @param  array<string,string>  $headers
     * @return array{status:int,text:string}
     */
    protected function fetchText(string $cookie, string $url, array $headers = []): array
    {
        $response = $this->withCookie($cookie, $headers)
            ->withOptions($this->options())
            ->get($url);

        return ['status' => $response->status(), 'text' => (string) $response->body()];
    }

    /** @param  array<string,string>  $headers */
    private function withCookie(string $cookie, array $headers): \Illuminate\Http\Client\PendingRequest
    {
        return $this->http->withHeaders(array_merge([
            'Cookie' => $cookie,
            'x-requested-with' => 'fetch',
            'User-Agent' => self::USER_AGENT,
            'Accept' => 'application/json, text/plain, */*',
            'Referer' => $this->referer(),
            'Origin' => rtrim($this->referer(), '/'),
        ], $headers));
    }

    /** @return array<string,mixed> */
    private function options(): array
    {
        return [
            'timeout' => 25,
            'connect_timeout' => 10,
            'allow_redirects' => false,
        ];
    }

    /**
     * @param  array{status:int,json:mixed,body:string}  $result
     */
    protected function assertOk(array $result, string $operation): void
    {
        if ($result['status'] >= 200 && $result['status'] < 300) {
            return;
        }

        if (in_array($result['status'], [401, 403], true)) {
            throw new UnauthenticatedPlatformException(
                $operation.'失败：登录态无效或已过期（HTTP '.$result['status'].'）。请在渠道配置里重新粘贴 '.$this->platform().' Cookie。'
            );
        }

        throw new RuntimeException(
            $operation.'失败：HTTP '.$result['status'].' '.$result['body']
        );
    }

    /** 把 payload 里的 HTML 压成单行安全的片段，用于 brief/摘要。 */
    protected function plainText(string $html, int $limit = 120): string
    {
        $text = preg_replace('#<\s*/?\s*(br|p|div|h[1-6]|li|ul|ol|tr)\s*/?>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_substr($text, 0, $limit);
    }
}
