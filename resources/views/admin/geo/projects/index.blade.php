@extends('admin.layouts.app')

@section('content')
    <div class="space-y-5 px-4 sm:px-0">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold text-gray-900">GEO 项目</h1>
                <p class="mt-1 text-sm text-gray-600">项目、采样观测、行动和信源的只读总览。</p>
            </div>
            <div class="flex items-center gap-3">
                <span class="text-sm text-gray-500">{{ $projects->total() }} 个项目</span>
                <a href="{{ route('admin.geo.projects.create') }}" class="inline-flex items-center gap-2 rounded-md bg-blue-600 px-3 py-2 text-sm font-medium text-white shadow-sm hover:bg-blue-700">
                    <i data-lucide="plus" class="h-4 w-4" aria-hidden="true"></i>
                    添加项目
                </a>
            </div>
        </div>

        <div class="overflow-hidden rounded-lg border border-gray-200 bg-white">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold uppercase text-gray-600">
                        <tr>
                            <th class="px-4 py-3">项目 / 品牌</th>
                            <th class="px-4 py-3">状态</th>
                            <th class="px-4 py-3">归属</th>
                            <th class="px-4 py-3 text-right">查询集</th>
                            <th class="px-4 py-3 text-right">观测</th>
                            <th class="px-4 py-3 text-right">行动</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($projects as $item)
                            <tr class="hover:bg-gray-50">
                                <td class="px-4 py-3">
                                    <a class="font-semibold text-blue-700 hover:text-blue-900" href="{{ route('admin.geo.projects.show', ['project' => $item->slug]) }}">{{ $item->name }}</a>
                                    <div class="mt-1 text-xs text-gray-500">{{ $item->slug }} · {{ $item->brand_name }}</div>
                                </td>
                                <td class="px-4 py-3"><span class="rounded bg-gray-100 px-2 py-1 text-xs text-gray-700">{{ $item->status }}</span></td>
                                <td class="px-4 py-3 text-gray-700">{{ $item->owner?->email ?: $item->owner?->username ?: '未分配' }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ $item->query_sets_count }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ $item->observations_count }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ $item->actions_count }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-12 text-center text-gray-500">当前账号没有可见的 GEO 项目。</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($projects->hasPages())
                <div class="border-t border-gray-200 px-4 py-3">{{ $projects->links() }}</div>
            @endif
        </div>
    </div>
@endsection
