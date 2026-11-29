<?php

namespace App\Services\GeoFlow\Distribution\PlatformApi\Drivers;

use RuntimeException;

/**
 * 百家号直连（草稿）。
 *
 * 接口依据（2026-11 实测）：
 *   GET  https://baijiahao.baidu.com/builder/app/appinfo?_=ts        未登录返回 {"errno":10001401,"errmsg":"账号已退出，请重新登录"}
 *   GET  https://baijiahao.baidu.com/builder/rc/edit                 页面里带 window.__BJH__INIT__AUTH__ = 'xxx'，即发布用 token
 *   POST https://baijiahao.baidu.com/pcui/article/save?callback=bjhdraft   form-urlencoded + 头 token，JSONP 返回 ret.article_id
 *
 * 百家号对外发布要选题材/分类/原创声明，所以只落草稿（mode 固定 draft）。
 */
class BaijiahaoApiDriver extends AbstractCookieApiDriver
{
    public function platform(): string
    {
        return 'baijiahao';
    }

    protected function referer(): string
    {
        return 'https://baijiahao.baidu.com/builder/rc/edit';
    }

    public function health(string $cookie, array $config): array
    {
        $result = $this->request(
            $cookie,
            'GET',
            'https://baijiahao.baidu.com/builder/app/appinfo?_='.now()->getTimestampMs()
        );

        if ($result['status'] >= 400) {
            return ['ok' => false, 'account' => null, 'message' => '百家号接口返回 HTTP '.$result['status'].'：'.$result['body']];
        }

        $errno = (int) data_get($result['json'], 'errno', 0);
        $errmsg = (string) data_get($result['json'], 'errmsg', '');
        $user = data_get($result['json'], 'data.user');

        // 10001401 = 账号已退出；其他非 0 也按失效处理，避免拿过期态去建草稿。
        if ($errno !== 0 || ! is_array($user)) {
            return [
                'ok' => false,
                'account' => null,
                'message' => 'Cookie 已失效或未登录（'.$errmsg.'）。请重新登录 baijiahao.baidu.com 后复制 Cookie。',
            ];
        }

        $name = (string) ($user['name'] ?? '');

        return ['ok' => true, 'account' => $name !== '' ? $name : null, 'message' => '登录态有效。'];
    }

    public function publish(string $cookie, array $article, array $config): array
    {
        $title = trim((string) ($article['title'] ?? ''));
        if ($title === '') {
            throw new RuntimeException('文章标题为空，无法分发到百家号。');
        }

        $content = (string) ($article['content_html'] ?? '');
        if (trim($content) === '') {
            $markdown = trim((string) ($article['content'] ?? ''));
            if ($markdown === '') {
                throw new RuntimeException('文章正文为空，无法分发到百家号。');
            }
            $content = '<p>'.nl2br(e($markdown)).'</p>';
        }

        $token = $this->fetchToken($cookie);

        $result = $this->requestForm(
            $cookie,
            'https://baijiahao.baidu.com/pcui/article/save?callback=bjhdraft',
            [
                'title' => $title,
                'content' => $content,
                'feed_cat' => '1',
                'len' => (string) mb_strlen(strip_tags($content)),
                'activity_list' => json_encode([['id' => 408, 'is_checked' => 0]]),
                'source_reprinted_allow' => '0',
                'original_status' => '0',
                'original_handler_status' => '1',
                'isBeautify' => 'false',
                'subtitle' => '',
                'bjhtopic_id' => '',
                'bjhtopic_info' => '',
                'type' => 'news',
            ],
            ['token' => $token]
        );

        $payload = $this->decodeJsonp($result['text']);
        if ($payload === null) {
            if ($result['status'] >= 300) {
                throw new UnauthenticatedPlatformException(
                    '创建百家号草稿失败：登录态无效或已过期（HTTP '.$result['status'].'）。请在渠道配置里重新粘贴 baijiahao Cookie。'
                );
            }
            throw new RuntimeException('百家号返回无法解析的内容：'.$result['body']);
        }

        $errno = (int) ($payload['errno'] ?? 0);
        $errmsg = (string) ($payload['errmsg'] ?? '');
        if ($errno === 10001401 || stripos($errmsg, '登录') !== false) {
            throw new UnauthenticatedPlatformException(
                '创建百家号草稿失败：登录态无效或已过期（'.$errmsg.'）。请在渠道配置里重新粘贴 baijiahao Cookie。'
            );
        }

        $articleId = (string) ($payload['ret']['article_id'] ?? '');
        if ($errno !== 0 || $articleId === '') {
            throw new RuntimeException('创建百家号草稿失败：'.($errmsg !== '' ? $errmsg : $result['body']));
        }

        $editUrl = 'https://baijiahao.baidu.com/builder/rc/edit?type=news&article_id='.$articleId;

        return [
            'remote_id' => $articleId,
            'remote_url' => $editUrl,
            'remote_meta' => [
                'platform' => 'baijiahao',
                'mode' => 'draft',
                'edit_url' => $editUrl,
            ],
        ];
    }

    /** 从编辑器页面抓发布 token；抓不到说明登录态无效。 */
    private function fetchToken(string $cookie): string
    {
        $page = $this->fetchText($cookie, 'https://baijiahao.baidu.com/builder/rc/edit');

        if ($page['status'] >= 300 && $page['status'] !== 200) {
            throw new UnauthenticatedPlatformException(
                '百家号登录态无效（HTTP '.$page['status'].'，编辑器页无法打开）。请重新粘贴 baijiahao Cookie。'
            );
        }

        if (preg_match("/window\.__BJH__INIT__AUTH__\s*=\s*'([^']+)'/", $page['text'], $m) !== 1
            && preg_match('/window\.__BJH__INIT__AUTH__\s*=\s*"([^"]+)"/', $page['text'], $m) !== 1) {
            throw new UnauthenticatedPlatformException(
                '百家号登录态无效（编辑器页里没有发布 token）。请重新登录 baijiahao.baidu.com 后复制 Cookie。'
            );
        }

        return $m[1];
    }

    /** @return array<string,mixed>|null */
    private function decodeJsonp(string $text): ?array
    {
        $json = trim($text);
        if (preg_match('/^[A-Za-z_$][\w$]*\((.*)\)\s*;?$/s', $json, $m) === 1) {
            $json = $m[1];
        }
        if ($json === '' || $json[0] !== '{') {
            return null;
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }
}
