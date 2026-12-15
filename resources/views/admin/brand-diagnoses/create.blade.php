@extends('admin.layouts.app')

@section('content')
<div class="mx-auto max-w-3xl space-y-5 px-4 sm:px-0">
    <div>
        <a href="{{ route('admin.brand-diagnoses.index') }}" class="text-sm text-blue-700 hover:text-blue-900">← 返回列表</a>
        <h1 class="mt-2 text-2xl font-semibold text-gray-900">新建品牌诊断</h1>
        <p class="mt-1 text-sm text-gray-600">先用 Tavily 实时搜索采集真实网页，再分 4 个阶段调用所选模型，完成后生成 9 章节的可交付报告。</p>
    </div>

    @if (trim((string) config('geoflow.brand_diagnosis.tavily.api_key')) === '')
        <div class="rounded border border-yellow-200 bg-yellow-50 px-4 py-3 text-sm text-yellow-800">
            未配置 Tavily 搜索：本次报告只能依靠模型自身知识，媒体链接与数据可能不准确。在 <code>.env</code> 增加
            <code>GEOFLOW_TAVILY_API_KEY=tvly-xxx</code> 并重启队列后，会自动采集真实网页再生成。
        </div>
    @else
        <div class="rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
            已启用 Tavily 实时搜索：生成前会抓取品牌 / 官网 / 媒体 / 竞品的真实网页，报告页脚会列出调研来源。
        </div>
    @endif

    @if ($errors->any())
        <div class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            <ul class="list-inside list-disc space-y-1">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($models->isEmpty())
        <div class="rounded border border-yellow-200 bg-yellow-50 px-4 py-3 text-sm text-yellow-800">
            当前没有启用的 AI 模型，请先到「AI 模型」页面配置并启用一个模型。
        </div>
    @endif

    <form method="post" action="{{ route('admin.brand-diagnoses.store') }}" class="space-y-6 rounded-lg border border-gray-200 bg-white p-6">
        @csrf

        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
                <span class="text-sm font-medium text-gray-700">品牌名称 *</span>
                <input type="text" name="brand_name" value="{{ old('brand_name') }}" required maxlength="120"
                       class="mt-1 w-full rounded border-gray-300 text-sm" placeholder="例：云鲸">
            </label>
            <label class="block">
                <span class="text-sm font-medium text-gray-700">产品 / 品类 *</span>
                <input type="text" name="product_type" value="{{ old('product_type') }}" required maxlength="160"
                       class="mt-1 w-full rounded border-gray-300 text-sm" placeholder="例：扫地机器人">
            </label>
            <label class="block">
                <span class="text-sm font-medium text-gray-700">公司主体（可选）</span>
                <input type="text" name="company_name" value="{{ old('company_name') }}" maxlength="160"
                       class="mt-1 w-full rounded border-gray-300 text-sm" placeholder="例：云鲸智能科技">
            </label>
            <label class="block">
                <span class="text-sm font-medium text-gray-700">官网（可选）</span>
                <input type="url" name="website" value="{{ old('website') }}" maxlength="255"
                       class="mt-1 w-full rounded border-gray-300 text-sm" placeholder="https://example.com">
            </label>
            <label class="block">
                <span class="text-sm font-medium text-gray-700">报告语言</span>
                <select name="language" class="mt-1 w-full rounded border-gray-300 text-sm">
                    <option value="zh-CN" @selected(old('language', 'zh-CN') === 'zh-CN')>简体中文</option>
                    <option value="en" @selected(old('language') === 'en')>English</option>
                </select>
            </label>
            <label class="block">
                <span class="text-sm font-medium text-gray-700">生成模型</span>
                <select name="model_id" class="mt-1 w-full rounded border-gray-300 text-sm">
                    @foreach ($models as $model)
                        <option value="{{ $model->id }}" @selected((int) old('model_id', $defaultModelId) === (int) $model->id)>
                            {{ $model->name }}（{{ $model->model_id }}）
                        </option>
                    @endforeach
                </select>
                <span class="mt-1 block text-xs text-gray-500">建议选择长文本能力较强的模型，单阶段输出接近 8k tokens。</span>
            </label>
        </div>

        <div>
            <span class="text-sm font-medium text-gray-700">分析的 AI 平台</span>
            <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                @foreach ($platforms as $code => $name)
                    <label class="flex items-center gap-2 rounded border border-gray-200 px-3 py-2 text-sm text-gray-700">
                        <input type="checkbox" name="platforms[]" value="{{ $code }}"
                               @checked(in_array($code, old('platforms', $defaultPlatforms), false))>
                        {{ $name }}
                    </label>
                @endforeach
            </div>
            <span class="mt-1 block text-xs text-gray-500">报告中的可见性分析将覆盖勾选的平台，至少选 1 个。</span>
        </div>

        <label class="block">
            <span class="text-sm font-medium text-gray-700">指定竞品（可选）</span>
            <textarea name="competitor_brands" rows="2" maxlength="600"
                      class="mt-1 w-full rounded border-gray-300 text-sm"
                      placeholder="逗号分隔，例：科沃斯, 石头科技, 追觅">{{ old('competitor_brands') }}</textarea>
            <span class="mt-1 block text-xs text-gray-500">留空则由模型自动识别最多 5 个同价位竞品。</span>
        </label>

        <div class="flex items-center justify-end gap-3 border-t border-gray-100 pt-4">
            <a href="{{ route('admin.brand-diagnoses.index') }}" class="text-sm text-gray-600 hover:text-gray-900">取消</a>
            <button type="submit" @disabled($models->isEmpty())
                    class="rounded bg-blue-600 px-5 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-50">
                开始生成
            </button>
        </div>
    </form>
</div>
@endsection
