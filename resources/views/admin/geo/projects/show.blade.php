@extends('admin.layouts.app')

@section('content')
    @php
        $sourcesFrom = static function ($payload): array {
            if (is_string($payload)) {
                $payload = json_decode($payload, true);
            }
            if (! is_array($payload)) {
                return [];
            }
            $sources = $payload['sources'] ?? data_get($payload, 'result.sources', []);
            if (! is_array($sources)) {
                return [];
            }
            return collect($sources)->filter(static function ($source): bool {
                $url = is_array($source) ? ($source['url'] ?? $source['link'] ?? null) : (is_string($source) ? $source : null);
                return is_string($url) && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
            })->values()->all();
        };
        $sourceUrl = static fn ($source): ?string => is_array($source) ? ($source['url'] ?? $source['link'] ?? null) : (is_string($source) ? $source : null);
    @endphp
    <div class="space-y-6 px-4 sm:px-0">
        <header class="space-y-2">
            <a href="{{ route('admin.geo.projects.index') }}" class="inline-flex items-center gap-1 text-sm font-medium text-blue-700 hover:text-blue-900">
                <i data-lucide="arrow-left" class="h-4 w-4" aria-hidden="true"></i> GEO 项目
            </a>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h1 class="break-words text-2xl font-semibold text-gray-900">{{ $project->name }}</h1>
                    <p class="mt-1 break-words text-sm text-gray-600">{{ $project->slug }} · 品牌 {{ $project->brand_name }} · {{ $project->status }}</p>
                    <p class="mt-1 text-sm text-gray-500">归属：{{ $project->owner?->email ?: $project->owner?->username ?: '未分配' }}</p>
                </div>
                <div class="flex flex-wrap gap-2 text-xs text-gray-600">
                    @foreach (($project->target_locales ?? []) as $locale)<span class="rounded bg-gray-100 px-2 py-1">{{ $locale }}</span>@endforeach
                    @foreach (($project->target_domains ?? []) as $domain)<span class="rounded bg-gray-100 px-2 py-1">{{ $domain }}</span>@endforeach
                </div>
            </div>
        </header>

        <section class="space-y-3" aria-label="项目运营工作台">
            <div class="flex flex-wrap items-end justify-between gap-2">
                <div><h2 class="text-lg font-semibold text-gray-900">项目运营</h2><p class="text-sm text-gray-500">项目内数据与流程入口</p></div>
                <div class="text-sm text-gray-600">
                    @if ($project->hostedSite)
                        @php $site = $project->hostedSite; $channel = $site->channel; @endphp
                        <span class="font-medium">站点</span> {{ $channel?->resolvedSiteSettings()['site_name'] ?? $channel?->name ?? $site->hostname }}
                        · <a class="text-blue-700 underline" href="https://{{ $site->hostname }}" target="_blank" rel="noopener noreferrer">{{ $site->hostname }}</a>
                        · {{ $channel?->status ?? $site->serving_status }}
                    @else
                        <span class="text-amber-700">尚未绑定站点</span>
                    @endif
                </div>
            </div>
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ([
                    ['任务', $project->tasks_count, route('admin.tasks.index', ['project_id' => $project->id]), '查看任务'],
                    ['文章', $project->articles_count, route('admin.articles.index', ['project_id' => $project->id]), '查看内容'],
                    ['知识库', $project->knowledge_bases_count, route('admin.knowledge-bases.index', ['project_id' => $project->id]), '管理知识'],
                    ['GEO 观测', $observations->total(), '#observations', '查看观测'],
                ] as [$label, $count, $url, $action])
                    <a href="{{ $url }}" class="rounded border border-gray-200 bg-white p-4 hover:border-blue-400">
                        <div class="text-sm text-gray-500">{{ $label }}</div><div class="mt-1 text-2xl font-semibold tabular-nums text-gray-900">{{ $count }}</div><div class="mt-2 text-sm text-blue-700">{{ $action }} →</div>
                    </a>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-x-5 gap-y-2 border-y border-gray-200 py-3 text-sm">
                <a class="text-blue-700 underline" href="{{ route('admin.geo.projects.show', $project->slug) }}#query-sets">查询集与信源</a>
                <a class="text-blue-700 underline" href="{{ route('admin.materials.index', ['project_id' => $project->id]) }}">素材总览</a>
                <a class="text-blue-700 underline" href="{{ route('admin.distribution.index', ['project_id' => $project->id]) }}">分发管理</a>
                @if ($project->hostedSite)
                    <a class="text-blue-700 underline" href="{{ route('admin.distribution.hosted-sites.show', $project->hostedSite->distribution_channel_id) }}">站点配置</a>
                @endif
            </div>
            <p class="text-xs text-gray-500">知识库与分发渠道按项目查看；关键词、标题、图片与作者为共享素材。</p>
        </section>

        <section id="query-sets" class="grid gap-5 lg:grid-cols-2" aria-label="查询集与信源">
            <div class="overflow-hidden rounded-lg border border-gray-200 bg-white">
                <div class="border-b border-gray-200 px-4 py-3"><h2 class="font-semibold text-gray-900">查询集</h2></div>
                <form method="post" action="{{ route('admin.geo.projects.query-sets.store', $project->slug) }}" class="space-y-3 border-b border-gray-200 p-4">
                    @csrf
                    <label class="block text-sm font-medium text-gray-700">查询集名称<input name="name" value="{{ old('name') }}" required maxlength="160" class="mt-1 block w-full rounded border-gray-300" placeholder="例如：品牌核心词"></label>
                    @error('query_set_name')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block text-sm font-medium text-gray-700">语言<select name="locale" class="mt-1 block w-full rounded border-gray-300"><option value="zh-CN">中文（简体）</option><option value="en">英语</option></select></label>
                        <label class="block text-sm font-medium text-gray-700">意图<select name="intent" class="mt-1 block w-full rounded border-gray-300"><option value="brand">品牌</option><option value="product">产品</option><option value="industry">行业</option><option value="comparison">竞品对比</option></select></label>
                    </div>
                    <label class="block text-sm font-medium text-gray-700">查询词（每行一条，最多 100 条）<textarea name="queries" required rows="3" maxlength="10000" class="mt-1 block w-full rounded border-gray-300" placeholder="高山木业怎么样？&#10;高山木业产品"></textarea></label>
                    @error('queries')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    <button class="rounded bg-blue-700 px-3 py-2 text-sm font-medium text-white">添加查询集</button>
                </form>
                <div class="divide-y divide-gray-100">
                    @forelse ($querySets as $set)
                        <div class="px-4 py-3">
                            <div class="font-medium text-gray-800">{{ $set->name }}</div>
                            <div class="mt-1 text-xs text-gray-500">{{ $set->locale }} · {{ $set->intent }} · {{ $set->status }} · {{ $set->queries_count }} 条查询</div>
                            @if ($set->relationLoaded('queries'))
                                <ul class="mt-2 space-y-1 text-sm text-gray-600">@foreach ($set->queries as $query)<li>{{ $query->query }} <span class="text-xs">({{ $query->is_active ? '启用' : '停用' }})</span></li>@endforeach</ul>
                            @endif
                        </div>
                    @empty
                        <p class="px-4 py-6 text-sm text-gray-500">暂无查询集</p>
                    @endforelse
                </div>
            </div>
            <div class="overflow-hidden rounded-lg border border-gray-200 bg-white">
                <div class="border-b border-gray-200 px-4 py-3"><h2 class="font-semibold text-gray-900">目标信源</h2></div>
                <form method="post" action="{{ route('admin.geo.projects.source-targets.store', $project->slug) }}" class="space-y-3 border-b border-gray-200 p-4">
                    @csrf
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block text-sm font-medium text-gray-700">信源域名<input name="domain" value="{{ old('domain') }}" required maxlength="253" class="mt-1 block w-full rounded border-gray-300" placeholder="example.com"></label>
                        <label class="block text-sm font-medium text-gray-700">显示名称<input name="name" value="{{ old('name') }}" maxlength="160" class="mt-1 block w-full rounded border-gray-300" placeholder="可留空，默认使用域名"></label>
                    </div>
                    @error('source_domain')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block text-sm font-medium text-gray-700">权威等级<select name="authority_tier" class="mt-1 block w-full rounded border-gray-300"><option value="high">高</option><option value="medium">中</option><option value="low">低</option><option value="unknown">未知</option></select></label>
                        <label class="block text-sm font-medium text-gray-700">信源类型<select name="source_type" class="mt-1 block w-full rounded border-gray-300"><option value="official">官方</option><option value="editorial">编辑内容</option><option value="news">新闻媒体</option><option value="forum">论坛</option><option value="social">社交平台</option><option value="reference">参考资料</option><option value="industry">行业站点</option><option value="ai_citation">AI 引用</option></select></label>
                    </div>
                    <label class="block text-sm font-medium text-gray-700">纳入原因<textarea name="selection_reason" rows="2" maxlength="500" class="mt-1 block w-full rounded border-gray-300"></textarea></label>
                    <button class="rounded bg-blue-700 px-3 py-2 text-sm font-medium text-white">添加目标信源</button>
                </form>
                <div class="divide-y divide-gray-100">
                    @forelse ($sourceTargets as $target)
                        <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                            <div><div class="font-medium text-gray-800">{{ $target->name ?: $target->domain }}</div><div class="text-xs text-gray-500">{{ $target->domain }} · {{ $target->source_type }} · {{ $target->authority_tier }}</div></div>
                            <span class="rounded px-2 py-1 text-xs {{ $target->is_active ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-600' }}">{{ $target->is_active ? '启用' : '停用' }}</span>
                        </div>
                    @empty
                        <p class="px-4 py-6 text-sm text-gray-500">暂无目标信源</p>
                    @endforelse
                </div>
            </div>
        </section>

        <section id="observations" class="space-y-3">
            <div class="flex flex-wrap items-end justify-between gap-2">
                <div><h2 class="text-lg font-semibold text-gray-900">观测记录</h2><p class="text-sm text-gray-500">按采样时间倒序 · {{ $observations->total() }} 条</p></div>
            </div>
            @forelse ($observations as $observation)
                @php
                    $sources = $sourcesFrom($observation->raw_payload);
                    $answer = $observation->answerText();
                @endphp
                <article class="overflow-hidden rounded-lg border border-gray-200 bg-white">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3">
                        <div class="min-w-0"><h3 class="break-words font-medium text-gray-900">{{ $observation->query_text }}</h3><p class="mt-1 text-xs text-gray-500">{{ $observation->provider ?: '未知引擎' }} · {{ $observation->observed_at?->format('Y-m-d H:i:s') ?: '时间未记录' }} · Run #{{ $observation->ai_visibility_run_id ?: '—' }}</p></div>
                        <div class="flex items-center gap-3"><span class="text-xs text-gray-500">{{ $observation->score_status }} · 口径 {{ $observation->score_version ?: 'v1' }}</span><strong class="text-2xl tabular-nums text-gray-900">{{ $observation->score }}<span class="text-xs font-normal text-gray-500">/100</span></strong></div>
                    </div>
                    <div class="grid gap-4 px-4 py-4 md:grid-cols-2">
                        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                            <dt class="text-gray-500">品牌提及</dt><dd class="text-gray-800">{{ $observation->brand_mentioned ? '是' : '否' }}</dd>
                            <dt class="text-gray-500">引用数</dt><dd class="text-gray-800">{{ $observation->citation_count }}</dd>
                            <dt class="text-gray-500">品牌位置</dt><dd class="text-gray-800">{{ $observation->brand_position ?? '—' }}</dd>
                            <dt class="text-gray-500">权威级别</dt><dd class="text-gray-800">{{ $observation->authority_tier }}</dd>
                        </dl>
                        <div><h4 class="text-xs font-semibold uppercase text-gray-500">评分拆解</h4><pre class="mt-1 max-h-48 overflow-auto rounded bg-gray-50 p-3 text-xs text-gray-700">{{ json_encode($observation->score_breakdown, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '暂无拆解数据' }}</pre></div>
                    </div>
                    @if ($answer !== null)
                        <details class="border-t border-gray-100 px-4 py-3"><summary class="cursor-pointer text-sm font-medium text-gray-700">查看原回答</summary><p class="mt-3 whitespace-pre-wrap break-words text-sm leading-6 text-gray-700">{{ $answer }}</p></details>
                    @endif
                    @if ($sources !== [])
                        <div class="border-t border-gray-100 px-4 py-3"><h4 class="text-xs font-semibold uppercase text-gray-500">来源</h4><ul class="mt-2 space-y-1">@foreach ($sources as $source) @php $url = $sourceUrl($source); @endphp @if (is_string($url))<li><a class="break-all text-sm text-blue-700 underline hover:text-blue-900" href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ is_array($source) ? ($source['title'] ?? $url) : $url }}</a>@if (is_array($source) && isset($source['authority_level']))<span class="ml-2 text-xs text-gray-500">{{ $source['authority_level'] }}@isset($source['authority_basis'])/{{ $source['authority_basis'] }}@endisset</span>@endif</li>@endif @endforeach</ul></div>
                    @endif
                </article>
            @empty
                <div class="rounded-lg border border-dashed border-gray-300 bg-white px-4 py-10 text-center text-sm text-gray-500">该项目还没有观测记录。</div>
            @endforelse
            @if ($observations->hasPages())<div>{{ $observations->links() }}</div>@endif
        </section>

        <section class="overflow-hidden rounded-lg border border-gray-200 bg-white">
            <div class="border-b border-gray-200 px-4 py-3"><h2 class="font-semibold text-gray-900">行动（最近 50 条）</h2></div>
            <div class="overflow-x-auto"><table class="min-w-full divide-y divide-gray-200 text-sm"><thead class="bg-gray-50 text-left text-xs font-semibold text-gray-600"><tr><th class="px-4 py-3">类型 / 原因</th><th class="px-4 py-3">优先级</th><th class="px-4 py-3">状态</th><th class="px-4 py-3">期限</th></tr></thead><tbody class="divide-y divide-gray-100">
                @forelse ($actions as $action)
                    <tr>
                        <td class="max-w-xl px-4 py-3">
                            <div class="font-medium text-gray-800">{{ $action->type }}</div>
                            @if ($queryText = data_get($action->payload, 'query_text'))
                                <div class="mt-1 break-words text-sm text-gray-700">{{ $queryText }}</div>
                            @endif
                            <div class="mt-1 whitespace-pre-wrap text-xs text-gray-500">{{ $action->reason ?: '—' }}</div>
                        </td>
                        <td class="px-4 py-3">{{ $action->priority }}</td>
                        <td class="px-4 py-3">
                            <div>{{ $action->status }}</div>
                            <div class="mt-2 flex flex-wrap items-start gap-2">
                                @if ($action->article_id)
                                    <a class="text-sm text-blue-700 underline" href="{{ route('admin.articles.edit', [$action->article_id, 'project_id' => $project->id]) }}">打开草稿</a>
                                @elseif ($action->status === 'approved')
                                    <form method="post" action="{{ route('admin.geo.projects.actions.draft', [$project->slug, $action->id]) }}">
                                        @csrf
                                        <button class="rounded bg-indigo-700 px-2 py-1 text-xs text-white">生成草稿</button>
                                    </form>
                                @endif
                                @if (in_array($action->status, ['planned', 'approved', 'in_progress'], true))
                                    <form method="post" action="{{ route('admin.geo.projects.actions.status', [$project->slug, $action->id]) }}">
                                        @csrf
                                        @if ($action->status === 'planned')
                                            <button name="status" value="approved" class="rounded bg-green-700 px-2 py-1 text-xs text-white">批准</button>
                                        @elseif ($action->status === 'approved')
                                            <button name="status" value="in_progress" class="rounded bg-blue-700 px-2 py-1 text-xs text-white">开始</button>
                                        @else
                                            <button name="status" value="done" class="rounded bg-gray-700 px-2 py-1 text-xs text-white">完成</button>
                                        @endif
                                    </form>
                                @endif
                                @if ($action->status === 'planned')
                                    <details>
                                        <summary class="cursor-pointer text-sm text-red-700">驳回</summary>
                                        <form method="post" action="{{ route('admin.geo.projects.actions.status', [$project->slug, $action->id]) }}" class="mt-2 space-y-2">
                                            @csrf
                                            <label class="block text-sm text-gray-700">
                                                驳回原因
                                                <textarea name="reason" required maxlength="5000" rows="2" class="mt-1 block w-full rounded border-gray-300"></textarea>
                                            </label>
                                            <button name="status" value="rejected" class="rounded bg-red-700 px-2 py-1 text-xs text-white">确认驳回</button>
                                        </form>
                                    </details>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3">{{ $action->due_at?->format('Y-m-d H:i') ?: '—' }}</td>
                    </tr>
                @empty<tr><td colspan="4" class="px-4 py-6 text-center text-gray-500">暂无行动</td></tr>@endforelse
            </tbody></table></div>
        </section>
    </div>
@endsection
