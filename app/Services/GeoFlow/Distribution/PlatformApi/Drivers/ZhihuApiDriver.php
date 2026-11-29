<?php

namespace App\Services\GeoFlow\Distribution\PlatformApi\Drivers;

use RuntimeException;

/**
 * 知乎直连。
 *
 * 接口依据（Wechatsync/WechatSync v2 的 zhihu adapter 实测路径）：
 *   GET    https://www.zhihu.com/api/v4/me                       登录态校验
 *   POST   https://zhuanlan.zhihu.com/api/articles/drafts        建草稿 → { id }
 *   PATCH  https://zhuanlan.zhihu.com/api/articles/{id}/draft    写正文
 *   PUT    https://zhuanlan.zhihu.com/api/articles/{id}/publish  对外发布（可选）
 *
 * 正文按知乎 Draft.js 习惯做 HTML 归一化：图片包 <figure>、代码块改 <pre lang>、剥 style。
 */
class ZhihuApiDriver extends AbstractCookieApiDriver
{
    public function platform(): string
    {
        return 'zhihu';
    }

    protected function referer(): string
    {
        return 'https://www.zhihu.com/';
    }

    public function health(string $cookie, array $config): array
    {
        $result = $this->request($cookie, 'GET', 'https://www.zhihu.com/api/v4/me');

        if (in_array($result['status'], [401, 403], true)) {
            return ['ok' => false, 'account' => null, 'message' => 'Cookie 已失效或未登录（HTTP '.$result['status'].'）。'];
        }
        if ($result['status'] >= 400) {
            return ['ok' => false, 'account' => null, 'message' => '知乎接口返回 HTTP '.$result['status'].'：'.$result['body']];
        }

        $id = data_get($result['json'], 'id');
        if (! $id) {
            return ['ok' => false, 'account' => null, 'message' => '接口 200 但未取到账号 id，Cookie 可能不完整。'];
        }

        return ['ok' => true, 'account' => (string) data_get($result['json'], 'name', ''), 'message' => '登录态有效。'];
    }

    public function publish(string $cookie, array $article, array $config): array
    {
        $title = trim((string) ($article['title'] ?? ''));
        if ($title === '') {
            throw new RuntimeException('文章标题为空，无法分发到知乎。');
        }

        $html = $this->normalizeHtml((string) ($article['content_html'] ?? ''));
        if (trim(strip_tags($html)) === '') {
            throw new RuntimeException('文章正文为空，无法分发到知乎。');
        }

        $created = $this->request($cookie, 'POST', 'https://zhuanlan.zhihu.com/api/articles/drafts', [
            'title' => $title,
            'content' => '',
            'delta_time' => 0,
        ]);
        $this->assertOk($created, '创建知乎草稿');

        $draftId = (string) (data_get($created['json'], 'id') ?? '');
        if ($draftId === '') {
            throw new RuntimeException('创建知乎草稿失败：响应缺少 id。原始响应：'.$created['body']);
        }

        $updated = $this->request($cookie, 'PATCH', 'https://zhuanlan.zhihu.com/api/articles/'.$draftId.'/draft', [
            'title' => $title,
            'content' => $html,
        ]);
        $this->assertOk($updated, '写入知乎草稿正文');

        $mode = (string) ($config['mode'] ?? 'draft');
        if ($mode === 'publish') {
            $published = $this->request($cookie, 'PUT', 'https://zhuanlan.zhihu.com/api/articles/'.$draftId.'/publish', [
                'column' => null,
                'commentPermission' => 'anyone',
            ]);
            $this->assertOk($published, '发布知乎文章');

            return [
                'remote_id' => $draftId,
                'remote_url' => 'https://zhuanlan.zhihu.com/p/'.$draftId,
                'remote_meta' => ['platform' => 'zhihu', 'mode' => 'published', 'draft_id' => $draftId],
            ];
        }

        return [
            'remote_id' => $draftId,
            'remote_url' => 'https://zhuanlan.zhihu.com/p/'.$draftId.'/edit',
            'remote_meta' => ['platform' => 'zhihu', 'mode' => 'draft', 'draft_id' => $draftId],
        ];
    }

    /** 更新已有草稿（编排器在文章内容变更后调用）。 */
    public function updateDraft(string $cookie, string $draftId, string $title, string $html): array
    {
        $updated = $this->request($cookie, 'PATCH', 'https://zhuanlan.zhihu.com/api/articles/'.$draftId.'/draft', [
            'title' => $title,
            'content' => $this->normalizeHtml($html),
        ]);
        $this->assertOk($updated, '更新知乎草稿正文');

        return [
            'remote_id' => $draftId,
            'remote_url' => 'https://zhuanlan.zhihu.com/p/'.$draftId.'/edit',
            'remote_meta' => ['platform' => 'zhihu', 'mode' => 'draft_updated', 'draft_id' => $draftId],
        ];
    }

    /** 知乎 Draft.js 编辑器对 HTML 的硬要求。 */
    private function normalizeHtml(string $html): string
    {
        // 代码块：class="language-x" → <pre lang="x">
        $html = preg_replace('/<pre><code class="language-(\w+)">/i', '<pre lang="$1"><code>', $html) ?? $html;

        // 图片必须被 <figure> 包住（已包过的不重复包）
        $html = preg_replace('/(?<!<figure>)(<img\b[^>]*>)(?!<\/figure>)/i', '<figure>$1</figure>', $html) ?? $html;

        // 剥掉内联样式，保留 data-draft-* 属性
        $html = preg_replace('/\s*style="[^"]*"/i', '', $html) ?? $html;
        $html = preg_replace('/\s*data-(?!draft)[a-z-]+="[^"]*"/i', '', $html) ?? $html;

        // 表格补上知乎识别的 draft 属性
        $html = preg_replace(
            '/<table(?![^>]*data-draft-type)/i',
            '<table data-draft-node="block" data-draft-type="table" data-size="normal" data-row-style="normal"',
            $html
        ) ?? $html;

        return $html;
    }
}
