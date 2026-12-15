@extends('admin.layouts.app')

@section('content')
    <div class="mx-auto max-w-3xl space-y-5 px-4 sm:px-0">
        <div>
            <a href="{{ route('admin.geo.projects.index') }}" class="inline-flex items-center gap-1 text-sm font-medium text-blue-700 hover:text-blue-900">
                <i data-lucide="arrow-left" class="h-4 w-4" aria-hidden="true"></i> GEO 项目
            </a>
            <h1 class="mt-4 text-2xl font-semibold text-gray-900">添加 GEO 项目</h1>
            <p class="mt-1 text-sm text-gray-600">创建后可继续配置查询集、信源和采样任务。</p>
        </div>
        @if ($errors->any())
            @php($globalErrors = $errors->except(['name', 'slug', 'domain_label']))
            @if($globalErrors->any())<div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $globalErrors->first() }}</div>@endif
        @endif
        <form method="post" action="{{ route('admin.geo.projects.store') }}" class="space-y-5 rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
            @csrf
            <div class="grid gap-5 sm:grid-cols-2">
                <div class="sm:col-span-2"><label for="name" class="block text-sm font-medium text-gray-700">项目/品牌名称</label><input id="name" name="name" value="{{ old('name') }}" @if($errors->has('name')) aria-invalid="true" aria-describedby="name-error" @endif required class="mt-1 block w-full rounded-md border-gray-300 shadow-sm @error('name') border-red-500 @enderror" placeholder="例如：高山木业">@error('name')<p id="name-error" class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror</div>
                <div class="sm:col-span-2"><label for="site_name" class="block text-sm font-medium text-gray-700">网站名称</label><input id="site_name" name="site_name" value="{{ old('site_name', old('name')) }}" required maxlength="160" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" placeholder="例如：高山木业"></div>
                <div class="sm:col-span-2"><label for="site_description" class="block text-sm font-medium text-gray-700">网站描述</label><textarea id="site_description" name="site_description" rows="3" required maxlength="500" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" placeholder="简要介绍网站和品牌业务">{{ old('site_description') }}</textarea></div>
                <div><label for="locale" class="block text-sm font-medium text-gray-700">目标语言</label><select id="locale" name="locale" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm"><option value="zh-CN" @selected(old('locale', 'zh-CN') === 'zh-CN')>中文（简体）</option><option value="en" @selected(old('locale') === 'en')>English</option></select></div>
                <div><label for="slug" class="block text-sm font-medium text-gray-700">项目标识</label><input id="slug" name="slug" value="{{ old('slug') }}" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" placeholder="留空则根据项目名称生成"></div>
                <div><label for="domain_label" class="block text-sm font-medium text-gray-700">站点域名</label><div class="mt-1 flex rounded-md shadow-sm"><input id="domain_label" name="domain_label" value="{{ old('domain_label') }}" @if($errors->has('domain_label')) aria-invalid="true" aria-describedby="domain-label-error" @endif required pattern="[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?" maxlength="63" class="block min-w-0 flex-1 rounded-l-md border-gray-300 @error('domain_label') border-red-500 @enderror" placeholder="例如：gaoshan"><label for="root_domain" class="sr-only">域名后缀</label><select id="root_domain" name="root_domain" required class="max-w-[14rem] rounded-r-md border-gray-300 bg-gray-50">@foreach ($hostedRootDomains as $rootDomain)<option value="{{ $rootDomain }}" @selected(old('root_domain', $hostedRootDomains[0] ?? '') === $rootDomain)>{{ $rootDomain }}</option>@endforeach</select></div>@error('domain_label')<p id="domain-label-error" class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror<p class="mt-1 text-xs text-gray-500">只需填写前缀，域名后缀从右侧根域名中选择（{{ implode('、', $hostedRootDomains) }}）。</p></div>
            </div>
            <div class="flex justify-end gap-3 border-t border-gray-100 pt-5"><a href="{{ route('admin.geo.projects.index') }}" class="rounded-md border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">取消</a><button type="submit" class="inline-flex items-center gap-2 rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700"><i data-lucide="plus" class="h-4 w-4" aria-hidden="true"></i> 创建项目</button></div>
        </form>
    </div>
@endsection