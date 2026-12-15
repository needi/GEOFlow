@extends('admin.layouts.app')

@section('content')
<div class="space-y-5 px-4 sm:px-0">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <a href="{{ route('admin.brand-diagnoses.index') }}" class="text-sm text-blue-700 hover:text-blue-900">← 返回列表</a>
            <h1 class="mt-2 text-2xl font-semibold text-gray-900">{{ $diagnosis->brand_name }} · GEO 诊断</h1>
            <p class="mt-1 text-sm text-gray-600">
                {{ $diagnosis->product_type }}@if ($diagnosis->company_name) · {{ $diagnosis->company_name }} @endif
                · 模型 {{ $diagnosis->model?->name ?? '自动选择' }}
                @php($research = $diagnosis->stage_payloads['research'] ?? null)
                @if (is_array($research) && ($research['enabled'] ?? false))
                    · 实时搜索 {{ count((array) ($research['sources'] ?? [])) }} 条（Tavily）
                @elseif (is_array($research))
                    · 实时搜索未启用
                @endif
            </p>
        </div>
        @if ($diagnosis->isCompleted())
            <div class="text-right">
                <div class="text-3xl font-bold text-gray-900">{{ $diagnosis->score }}<span class="text-base font-normal text-gray-500">/100</span></div>
                <div class="text-sm text-gray-600">综合评级：{{ $diagnosis->level }}</div>
            </div>
        @endif
    </div>

    @if (session('status'))
        <div class="rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</div>
    @endif

    @if ($diagnosis->isRunning())
        <div class="rounded-lg border border-blue-200 bg-blue-50 p-5" data-diagnosis-progress>
            <div class="flex items-center justify-between text-sm text-blue-900">
                <span class="font-medium">{{ $diagnosis->stageLabel() }}</span>
                <span class="tabular-nums">{{ $diagnosis->progress }}%</span>
            </div>
            <div class="mt-3 h-2 overflow-hidden rounded bg-blue-100">
                <div class="h-full rounded bg-blue-600 transition-all" style="width: {{ max(3, $diagnosis->progress) }}%"></div>
            </div>
            <p class="mt-3 text-xs text-blue-800">先用 Tavily 实时搜索采集真实网页，再 4 阶段串行调用模型，通常 5–12 分钟完成。本页会自动刷新，可离开稍后回来查看。</p>
        </div>
    @elseif ($diagnosis->status === 'failed')
        <div class="rounded-lg border border-red-200 bg-red-50 p-5">
            <div class="text-sm font-medium text-red-900">生成失败</div>
            <p class="mt-2 whitespace-pre-line text-sm text-red-800">{{ $diagnosis->error ?: '未知错误' }}</p>
            @if ($canManage)
                <form method="post" action="{{ route('admin.brand-diagnoses.rerun', $diagnosis) }}" class="mt-3">
                    @csrf
                    <button class="rounded bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700">重新生成</button>
                </form>
            @endif
        </div>
    @endif

    @if ($diagnosis->isCompleted())
        <div class="rounded-lg border border-gray-200 bg-white p-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <div class="text-sm font-medium text-gray-900">客户交付链接</div>
                    <p class="mt-1 text-xs text-gray-500">任何人拿到链接即可查看报告（无需登录），不要在公开渠道外泄。</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <input id="diagnosis-share-url" type="text" readonly value="{{ $diagnosis->publicUrl() }}"
                           class="w-full min-w-0 rounded border-gray-300 bg-gray-50 text-xs sm:w-96">
                    <button type="button" data-copy-share
                            class="rounded border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">复制链接</button>
                    <a href="{{ $diagnosis->publicUrl() }}" target="_blank" rel="noopener"
                       class="rounded bg-blue-600 px-3 py-2 text-sm font-medium text-white hover:bg-blue-700">新窗口打开</a>
                    <a href="{{ route('admin.brand-diagnoses.report', $diagnosis) }}" target="_blank" rel="noopener"
                       class="rounded border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">打印 / 存 PDF</a>
                </div>
            </div>
            @if ($canManage)
                <form method="post" action="{{ route('admin.brand-diagnoses.rerun', $diagnosis) }}" class="mt-3" data-admin-confirm-form data-admin-confirm-tone="warning" data-admin-confirm-title="重新生成报告" data-admin-confirm-message="重新生成会覆盖当前报告。" data-admin-confirm-label="重新生成报告">
                    @csrf
                    <button class="text-sm text-gray-500 hover:text-red-600">重新生成报告</button>
                </form>
            @endif
        </div>

        <div class="overflow-hidden rounded-lg border border-gray-200 bg-white">
            <iframe src="{{ route('admin.brand-diagnoses.report', $diagnosis) }}" title="{{ $diagnosis->brand_name }} GEO 诊断报告"
                    class="h-[900px] w-full border-0" loading="lazy"></iframe>
        </div>
    @endif
</div>

@if ($diagnosis->isRunning())
<script>
(function () {
    var url = @json(route('admin.brand-diagnoses.status', $diagnosis));
    var timer = null;

    function poll() {
        fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                if (!data) { return; }
                if (data.status === 'completed' || data.status === 'failed') {
                    clearInterval(timer);
                    window.location.reload();
                }
            })
            .catch(function () {});
    }

    timer = setInterval(poll, 8000);
})();
</script>
@endif

@if ($diagnosis->isCompleted())
<script>
(function () {
    var button = document.querySelector('[data-copy-share]');
    var input = document.getElementById('diagnosis-share-url');
    if (!button || !input) { return; }
    button.addEventListener('click', function () {
        input.select();
        var done = function () {
            var original = button.textContent;
            button.textContent = '已复制';
            setTimeout(function () { button.textContent = original; }, 1500);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
        } else {
            document.execCommand('copy');
            done();
        }
    });
})();
</script>
@endif
@endsection
