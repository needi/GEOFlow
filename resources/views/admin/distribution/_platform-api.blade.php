@php($apiConfig = isset($channel) ? $channel->resolvedPlatformApiConfig() : [])
@php($apiCredentialSource = isset($channel) ? ($channel->resolvedPlatformApiConfig()['credential_source'] ?? 'none') : 'none')
<fieldset class="space-y-4 rounded-lg border border-gray-200 p-5" data-platform-api-config>
    <legend class="text-sm font-semibold text-gray-900">平台直连（无人值守）</legend>
    <p class="text-sm text-gray-600">
        服务端用你粘贴的登录态直接调用平台私有接口，秒级写入。目前支持知乎（可落草稿或直接发布）、掘金、CSDN、百家号（后三者只落草稿）。
        与「平台网页」通道互补：这里不需要人工点编辑器，但 Cookie 过期后要重新粘贴。
    </p>

    <div>
        <label for="api_platform" class="block text-sm font-medium text-gray-700">平台</label>
        <select name="api_platform" id="api_platform" class="mt-1 w-full rounded-md border-gray-300 text-sm">
            @foreach (\App\Services\GeoFlow\Distribution\PlatformApi\PlatformApiCatalog::options() as $item)
                <option value="{{ $item['id'] }}" @selected(old('api_platform', $apiConfig['platform'] ?? 'zhihu') === $item['id'])>
                    {{ $item['label'] }}（{{ in_array('publish', $item['capabilities'], true) ? '草稿 / 发布' : '仅草稿' }}）
                </option>
            @endforeach
        </select>
    </div>

    <div>
        <label for="platform_api_mode" class="block text-sm font-medium text-gray-700">写入方式</label>
        <select name="platform_api_mode" id="platform_api_mode" class="mt-1 w-full rounded-md border-gray-300 text-sm">
            <option value="draft" @selected(old('platform_api_mode', $apiConfig['mode'] ?? 'draft') === 'draft')>只建草稿（推荐，人工复核后再发布）</option>
            <option value="publish" @selected(old('platform_api_mode', $apiConfig['mode'] ?? '') === 'publish')>直接对外发布（仅知乎）</option>
        </select>
    </div>

    <div>
        <label for="platform_api_cookie" class="block text-sm font-medium text-gray-700">登录 Cookie</label>
        <textarea name="platform_api_cookie" id="platform_api_cookie" rows="3" spellcheck="false"
                  class="mt-1 w-full rounded-md border-gray-300 font-mono text-xs"
                  placeholder="z_c0=xxxx; d_c0=yyyy;  （浏览器 F12 → Network → 任意请求 → Request Headers → Cookie 整行复制）"></textarea>
        <p class="mt-1 text-xs text-gray-500">
            当前状态：
            @if ($apiCredentialSource === 'channel')
                <span class="text-green-700">已保存（加密存储，不回显）</span>，留空表示不修改；填写则覆盖。
            @elseif ($apiCredentialSource === 'env')
                <span class="text-green-700">已在环境变量中配置</span>
            @else
                <span class="text-amber-700">未配置</span>，保存后请到「渠道详情 → 检测登录态」验证。
            @endif
        </p>
    </div>

    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
        <div>
            <label for="platform_api_category_id" class="block text-sm font-medium text-gray-700">分类 ID（掘金 / CSDN 可选，留空在编辑器里选）</label>
            <input type="text" name="platform_api_category_id" id="platform_api_category_id"
                   value="{{ old('platform_api_category_id', $apiConfig['category_id'] ?? '') }}"
                   class="mt-1 w-full rounded-md border-gray-300 text-sm" placeholder="留空使用默认：后端">
        </div>
        <div>
            <label for="platform_api_tag_ids" class="block text-sm font-medium text-gray-700">标签 ID（掘金 / CSDN，逗号分隔，可选）</label>
            <input type="text" name="platform_api_tag_ids_text" id="platform_api_tag_ids"
                   value="{{ old('platform_api_tag_ids_text', implode(',', $apiConfig['tag_ids'] ?? [])) }}"
                   class="mt-1 w-full rounded-md border-gray-300 text-sm" placeholder="例如 6809640407484334093">
        </div>
    </div>

    <input type="hidden" name="append_source_link" value="0">
    <label class="flex items-center gap-2 text-sm">
        <input type="checkbox" name="append_source_link" value="1" @checked(old('append_source_link', $apiConfig['append_source_link'] ?? false))>
        附加来源链接
    </label>
</fieldset>
