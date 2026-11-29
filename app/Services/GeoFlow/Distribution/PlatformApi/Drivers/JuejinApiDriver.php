<?php

namespace App\Services\GeoFlow\Distribution\PlatformApi\Drivers;

use RuntimeException;

/**
 * 掘金直连（草稿）。
 *
 * 接口依据（实测 aid=2608）：
 *   POST https://api.juejin.cn/content_api/v1/article_draft/delete  无 Cookie 返回 err_no=403 must login
 *   POST https://api.juejin.cn/content_api/v1/article_draft/create  { title, mark_content, category_id, tag_ids, edit_type }
 *
 * 掘金对外发布需要在编辑器里选分类/标签/封面，因此这里只落草稿（mode 固定 draft）。
 */
class JuejinApiDriver extends AbstractCookieApiDriver
{
    /** 默认分类：后端（掘金前端分类 id）。 */
    private const DEFAULT_CATEGORY_ID = '6809637773935378440';

    public function platform(): string
    {
        return 'juejin';
    }

    protected function referer(): string
    {
        return 'https://juejin.cn/';
    }

    public function health(string $cookie, array $config): array
    {
        // 删一个不存在的草稿：只读探针，无副作用，能把「未登录」和「登录正常」区分开。
        $result = $this->request($cookie, 'POST', 'https://api.juejin.cn/content_api/v1/article_draft/delete?aid=2608', [
            'draft_id' => '0',
        ]);

        $errNo = data_get($result['json'], 'err_no');
        $errMsg = (string) data_get($result['json'], 'err_msg', '');

        if ($errNo === 403 || stripos($errMsg, 'login') !== false) {
            return ['ok' => false, 'account' => null, 'message' => 'Cookie 已失效或未登录（'.$errMsg.'）。'];
        }
        if ($result['status'] >= 400) {
            return ['ok' => false, 'account' => null, 'message' => '掘金接口返回 HTTP '.$result['status'].'：'.$result['body']];
        }

        return ['ok' => true, 'account' => null, 'message' => '登录态有效。'];
    }

    public function publish(string $cookie, array $article, array $config): array
    {
        $title = trim((string) ($article['title'] ?? ''));
        if ($title === '') {
            throw new RuntimeException('文章标题为空，无法分发到掘金。');
        }

        $markdown = (string) ($article['content'] ?? '');
        if (trim($markdown) === '') {
            throw new RuntimeException('文章正文为空，无法分发到掘金。');
        }

        $categoryId = (string) ($config['category_id'] ?? self::DEFAULT_CATEGORY_ID);
        $tagIds = array_values(array_map('strval', (array) ($config['tag_ids'] ?? [])));

        $result = $this->request($cookie, 'POST', 'https://api.juejin.cn/content_api/v1/article_draft/create?aid=2608', [
            'category_id' => $categoryId,
            'tag_ids' => $tagIds,
            'title' => $title,
            'brief_content' => $this->plainText((string) ($article['content_html'] ?? $markdown), 100),
            'cover_image' => (string) ($article['hero_image_url'] ?? ''),
            'edit_type' => 10, // 10 = Markdown
            'html_content' => '',
            'mark_content' => $markdown,
            'theme_ids' => [],
        ]);

        $errNo = data_get($result['json'], 'err_no');
        if ($errNo === 403 || stripos((string) data_get($result['json'], 'err_msg'), 'login') !== false) {
            throw new UnauthenticatedPlatformException('创建掘金草稿失败：登录态无效或已过期。请在渠道配置里重新粘贴掘金 Cookie。');
        }
        if ($result['status'] >= 400 || (int) $errNo !== 0) {
            throw new RuntimeException(
                '创建掘金草稿失败：err_no='.(string) $errNo.' '.(string) data_get($result['json'], 'err_msg').' '.$result['body']
            );
        }

        $draftId = (string) (data_get($result['json'], 'data.id') ?? '');
        if ($draftId === '') {
            throw new RuntimeException('创建掘金草稿失败：响应缺少 data.id。原始响应：'.$result['body']);
        }

        return [
            'remote_id' => $draftId,
            'remote_url' => 'https://juejin.cn/spost/'.$draftId,
            'remote_meta' => ['platform' => 'juejin', 'mode' => 'draft', 'draft_id' => $draftId],
        ];
    }
}
