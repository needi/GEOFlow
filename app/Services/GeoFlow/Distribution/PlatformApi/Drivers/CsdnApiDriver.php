<?php

namespace App\Services\GeoFlow\Distribution\PlatformApi\Drivers;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * CSDN 直连（草稿）。
 *
 * 接口依据（2026-11 实测）：
 *   GET  https://bizapi.csdn.net/blog-console-api/v3/editor/getBaseInfo   未登录返回 HTTP 401 {"code":401,"message":"请登录后操作！"}
 *   POST https://bizapi.csdn.net/blog-console-api/v3/mdeditor/saveArticle 建草稿，成功返回 data.id
 *
 * bizapi.csdn.net 走阿里云 API 网关签名：signStr = METHOD\nAccept\nContent-MD5\nContent-Type\n\nx-ca-key:..\nx-ca-nonce:..\nPATH
 * 用 web 端公开的 appKey/appSecret 做 HMAC-SHA256 + Base64。这是 CSDN 前端自己的公开 key，
 * 不是用户凭据；真正的身份仍是 Cookie。
 */
class CsdnApiDriver extends AbstractCookieApiDriver
{
    /** CSDN web 前端公开的 API 网关 key（非用户凭据）。 */
    private const API_KEY = '203803574';

    private const API_SECRET = '9znpamsyl2c7cdrr9sas0le9vbc3r6ba';

    public function platform(): string
    {
        return 'csdn';
    }

    protected function referer(): string
    {
        return 'https://editor.csdn.net/';
    }

    public function health(string $cookie, array $config): array
    {
        $path = '/blog-console-api/v3/editor/getBaseInfo';
        $result = $this->request($cookie, 'GET', 'https://bizapi.csdn.net'.$path, null, $this->sign($path, 'GET'));

        $code = (int) data_get($result['json'], 'code', 0);
        if ($result['status'] === 401 || $code === 401) {
            return ['ok' => false, 'account' => null, 'message' => 'Cookie 已失效或未登录（CSDN 返回 401，请重新登录 csdn.net 后复制 Cookie）。'];
        }
        if ($result['status'] >= 400) {
            return ['ok' => false, 'account' => null, 'message' => 'CSDN 接口返回 HTTP '.$result['status'].'：'.$result['body']];
        }
        if ($code !== 200) {
            return ['ok' => false, 'account' => null, 'message' => 'CSDN 返回异常：'.(string) data_get($result['json'], 'message', $result['body'])];
        }

        $account = (string) (data_get($result['json'], 'data.nickname') ?: data_get($result['json'], 'data.name'));

        return ['ok' => true, 'account' => $account !== '' ? $account : null, 'message' => '登录态有效。'];
    }

    public function publish(string $cookie, array $article, array $config): array
    {
        $title = trim((string) ($article['title'] ?? ''));
        if ($title === '') {
            throw new RuntimeException('文章标题为空，无法分发到 CSDN。');
        }

        $markdown = trim((string) ($article['content'] ?? ''));
        $html = trim((string) ($article['content_html'] ?? ''));
        if ($markdown === '' && $html === '') {
            throw new RuntimeException('文章正文为空，无法分发到 CSDN。');
        }
        if ($markdown === '') {
            $markdown = $this->htmlToPlainMarkdown($html);
        }
        if ($html === '') {
            $html = '<p>'.nl2br(e($markdown)).'</p>';
        }

        $path = '/blog-console-api/v3/mdeditor/saveArticle';
        $result = $this->request($cookie, 'POST', 'https://bizapi.csdn.net'.$path, [
            'title' => $title,
            'markdowncontent' => $markdown,
            'content' => $html,
            'readType' => 'public',
            'level' => 0,
            'tags' => (string) ($config['tags'] ?? ''),
            'status' => 2, // 2 = 草稿
            'categories' => (string) ($config['categories'] ?? ''),
            'type' => 'original',
            'original_link' => '',
            'authorized_status' => false,
            'not_auto_saved' => '1',
            'source' => 'pc_mdeditor',
            'cover_images' => [],
            'cover_type' => 1,
            'is_new' => 1,
            'vote_id' => 0,
            'resource_id' => '',
            'pubStatus' => 'draft',
            'creator_activity_id' => '',
        ], $this->sign($path, 'POST'));

        $code = (int) data_get($result['json'], 'code', 0);
        if ($result['status'] === 401 || $result['status'] === 403 || $code === 401) {
            throw new UnauthenticatedPlatformException(
                '创建 CSDN 草稿失败：登录态无效或已过期（HTTP '.$result['status'].'）。请在渠道配置里重新粘贴 csdn Cookie。'
            );
        }
        if ($result['status'] >= 400 || $code !== 200) {
            throw new RuntimeException(
                '创建 CSDN 草稿失败：'.(string) (data_get($result['json'], 'message') ?: data_get($result['json'], 'msg') ?: $result['body'])
            );
        }

        $articleId = (string) data_get($result['json'], 'data.id', '');
        if ($articleId === '') {
            throw new RuntimeException('CSDN 未返回草稿 ID，响应：'.$result['body']);
        }

        return [
            'remote_id' => $articleId,
            'remote_url' => 'https://editor.csdn.net/md?articleId='.$articleId,
            'remote_meta' => [
                'platform' => 'csdn',
                'mode' => 'draft',
                'edit_url' => 'https://editor.csdn.net/md?articleId='.$articleId,
            ],
        ];
    }

    /**
     * 阿里云 API 网关签名：METHOD\nAccept\nContent-MD5\nContent-Type\n\nx-ca-key:..\nx-ca-nonce:..\nPATH
     *
     * @return array<string,string>
     */
    private function sign(string $path, string $method = 'POST'): array
    {
        $nonce = (string) Str::uuid();
        $signStr = strtoupper($method) === 'GET'
            ? "GET\n*/*\n\n\n\nx-ca-key:".self::API_KEY."\nx-ca-nonce:".$nonce."\n".$path
            : "POST\n*/*\n\napplication/json\n\nx-ca-key:".self::API_KEY."\nx-ca-nonce:".$nonce."\n".$path;

        $headers = [
            'accept' => '*/*',
            'x-ca-key' => self::API_KEY,
            'x-ca-nonce' => $nonce,
            'x-ca-signature' => base64_encode(hash_hmac('sha256', $signStr, self::API_SECRET, true)),
            'x-ca-signature-headers' => 'x-ca-key,x-ca-nonce',
            'Origin' => 'https://editor.csdn.net',
            'Referer' => 'https://editor.csdn.net/',
        ];
        if (strtoupper($method) !== 'GET') {
            $headers['content-type'] = 'application/json';
        }

        return $headers;
    }

    /** CSDN 编辑器需要 markdown；没有原文时用 HTML 粗转一份。 */
    private function htmlToPlainMarkdown(string $html): string
    {
        $text = preg_replace('#<\s*(br|/p|/div|/h[1-6])\s*/?>#i', "\n\n", $html) ?? $html;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }
}
