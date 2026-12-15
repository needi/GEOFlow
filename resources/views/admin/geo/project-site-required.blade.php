@extends('admin.layouts.app')

@section('content')
<div class="mx-auto max-w-3xl px-4 py-12 sm:px-0">
    <div class="rounded-xl border border-amber-200 bg-amber-50 p-6 shadow-sm">
        <h1 class="text-xl font-semibold text-amber-950">{{ ($projectContextIssue ?? 'site') === 'selection' ? '请先选择运营项目' : '此运营项目尚未绑定站点' }}</h1>
        <p class="mt-3 text-sm leading-6 text-amber-900">
            @if(($projectContextIssue ?? 'site') === 'selection')
                选择一个已绑定站点的项目，即可进入{{ $pageTitle }}。
            @else
                当前运营项目还没有关联托管站点。绑定完成前不会显示其他项目的数据，也暂不能创建或编辑内容。
            @endif
        </p>
        @if(($projectContextIssue ?? 'site') === 'site')
            <p class="mt-2 text-sm leading-6 text-amber-900">请联系管理员确认并配置该项目的托管站点。</p>
        @endif
        @foreach($readyProjects as $readyProject)
            <a class="mt-3 mr-2 inline-flex rounded-md border border-blue-200 bg-white px-3 py-2 text-sm text-blue-700" href="{{ route(request()->route()->getName(), array_replace(request()->query(), ['project_id' => $readyProject->id])) }}">进入 {{ $readyProject->name }}</a>
        @endforeach
        <div class="mt-5 flex flex-wrap gap-3">
            <a href="{{ route('admin.geo.projects.index') }}" class="inline-flex items-center rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">查看 GEO 项目</a>
            <a href="{{ route('admin.geo.projects.create') }}" class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">创建并绑定新项目</a>
        </div>
    </div>
</div>
@endsection
