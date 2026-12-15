@extends('admin.layouts.app')

@section('content')
<div class="space-y-5 px-4 sm:px-0">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold text-gray-900">品牌 GEO 诊断报告</h1>
            <p class="mt-1 text-sm text-gray-600">输入品牌与产品，AI 生成四维诊断报告，可直接把分享链接交付客户。</p>
        </div>
        <div class="flex items-center gap-3">
            <form method="get" class="text-sm">
                <select name="status" onchange="this.form.submit()" class="rounded border-gray-300 text-sm">
                    <option value="">全部状态</option>
                    @foreach ($statusOptions as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </form>
            @if ($canCreate)
                <a href="{{ route('admin.brand-diagnoses.create') }}"
                   class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">新建诊断</a>
            @endif
        </div>
    </div>

    @if (session('status'))
        <div class="rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('status') }}</div>
    @endif

    <div class="overflow-hidden rounded-lg border border-gray-200 bg-white">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold uppercase text-gray-600">
                    <tr>
                        <th class="px-4 py-3">品牌 / 产品</th>
                        <th class="px-4 py-3">状态</th>
                        <th class="px-4 py-3 text-right">评分</th>
                        <th class="px-4 py-3">创建时间</th>
                        <th class="px-4 py-3 text-right">操作</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($diagnoses as $diagnosis)
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3">
                                <a class="font-semibold text-blue-700 hover:text-blue-900"
                                   href="{{ route('admin.brand-diagnoses.show', $diagnosis) }}">{{ $diagnosis->brand_name }}</a>
                                <div class="mt-1 text-xs text-gray-500">{{ $diagnosis->product_type }}</div>
                            </td>
                            <td class="px-4 py-3">
                                @php
                                    $badge = [
                                        'pending' => 'bg-gray-100 text-gray-700',
                                        'running' => 'bg-blue-50 text-blue-700',
                                        'completed' => 'bg-green-50 text-green-700',
                                        'failed' => 'bg-red-50 text-red-700',
                                    ][$diagnosis->status] ?? 'bg-gray-100 text-gray-700';
                                @endphp
                                <span class="rounded px-2 py-1 text-xs {{ $badge }}">{{ $statusOptions[$diagnosis->status] ?? $diagnosis->status }}</span>
                                @if ($diagnosis->isRunning())
                                    <div class="mt-1 text-xs text-gray-500">{{ $diagnosis->progress }}% · {{ $diagnosis->stageLabel() }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums">
                                @if ($diagnosis->score !== null)
                                    <span class="font-semibold">{{ $diagnosis->score }}</span>
                                    <span class="ml-1 text-xs text-gray-500">{{ $diagnosis->level }}</span>
                                @else
                                    <span class="text-gray-400">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-gray-600">{{ $diagnosis->created_at?->format('Y-m-d H:i') }}</td>
                            <td class="px-4 py-3 text-right">
                                @if ($diagnosis->isCompleted())
                                    <a class="text-blue-700 hover:text-blue-900" target="_blank" rel="noopener"
                                       href="{{ $diagnosis->publicUrl() }}">分享链接</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-12 text-center text-gray-500">
                                还没有诊断报告。@if ($canCreate) 点击右上角「新建诊断」开始。 @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($diagnoses->hasPages())
            <div class="border-t border-gray-200 px-4 py-3">{{ $diagnoses->links() }}</div>
        @endif
    </div>
</div>
@endsection
