<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class GeoFlowContentScopeAuditCommand extends Command
{
    protected $signature = 'geoflow:content-scope:audit {--json : 输出 JSON} {--samples : 输出最多 20 条未归属记录的有限元数据}';

    protected $description = '只读审计内容运营数据的 GEO 项目归属，不执行回填';

    public function handle(): int
    {
        if (! extension_loaded('pdo_pgsql') && DB::connection()->getDriverName() === 'pgsql') {
            $this->error('当前 PHP 未安装 pdo_pgsql，无法连接 PostgreSQL；请在 geoflow-app 容器内运行此只读审计命令。');

            return self::FAILURE;
        }
        if (! Schema::hasTable('geo_projects')) {
            $this->error('geo_projects 表不存在；请先安装 GEO Operations schema，再运行只读归属审计。');

            return self::FAILURE;
        }
        $hostedProjectBindingAvailable = Schema::hasTable('hosted_site_profiles')
            && Schema::hasColumn('hosted_site_profiles', 'geo_project_id');
        $projectsQuery = DB::table('geo_projects as p');
        if ($hostedProjectBindingAvailable) {
            $projectsQuery->leftJoin('hosted_site_profiles as h', 'h.geo_project_id', '=', 'p.id')
                ->select(['p.id', 'p.slug', 'p.name', 'h.id as site_profile_id', 'h.distribution_channel_id', 'h.hostname']);
        } else {
            $projectsQuery->select(['p.id', 'p.slug', 'p.name'])
                ->selectRaw('NULL as site_profile_id, NULL as distribution_channel_id, NULL as hostname');
        }
        $projects = $projectsQuery->orderBy('p.id')->get();
        $sites = [];
        foreach ($projects as $project) {
            if ($project->site_profile_id) {
                $sites['hosted:'.$project->distribution_channel_id][] = $project;
            }
            $hostname = strtolower(trim((string) $project->hostname));
            if ($hostname !== '') {
                $sites[$hostname][] = $project;
            }
        }

        $tables = [
            'articles' => ['site_column' => null],
            'tasks' => ['site_column' => 'target_site_key'],
            'topics' => ['site_column' => 'site_key'],
            'knowledge_bases' => ['site_column' => null],
        ];
        $report = [
            'mode' => 'read_only',
            'backfilled' => 0,
            'hosted_project_binding_available' => $hostedProjectBindingAvailable,
            'hosted_candidate_resolution' => $hostedProjectBindingAvailable ? 'project_binding' : 'unavailable_before_scope_migration',
            'projects' => $projects->unique('id')->values(),
            'tables' => [],
        ];
        foreach ($tables as $table => $config) {
            if (! Schema::hasTable($table)) {
                $report['tables'][$table] = ['available' => false];
                continue;
            }
            $query = DB::table($table);
            $hasScope = Schema::hasColumn($table, 'geo_project_id');
            $counts = $hasScope
                ? $query->selectRaw('COUNT(*) as total, SUM(CASE WHEN geo_project_id IS NULL THEN 1 ELSE 0 END) as unassigned')->first()
                : $query->selectRaw('COUNT(*) as total, COUNT(*) as unassigned')->first();
            $row = ['available' => true, 'scope_column_present' => $hasScope, 'total' => (int) $counts->total, 'assigned' => (int) $counts->total - (int) $counts->unassigned, 'unassigned' => (int) $counts->unassigned, 'site_candidates' => []];
            if ((bool) $this->option('samples') && in_array($table, ['articles', 'knowledge_bases'], true)) {
                $sampleQuery = DB::table($table);
                if ($hasScope) {
                    $sampleQuery->whereNull('geo_project_id');
                }
                if ($table === 'articles') {
                    $row['unassigned_samples'] = $sampleQuery->leftJoin('categories as c', 'c.id', '=', 'articles.category_id')
                        ->select(['articles.id', 'articles.title', 'articles.category_id', 'c.name as category_name', 'articles.task_id', 'articles.created_at'])
                        ->orderBy('articles.id')->limit(20)->get();
                } else {
                    $row['unassigned_samples'] = $sampleQuery->select(['id', 'name', 'used_task_count', 'usage_count', 'created_at'])
                        ->orderBy('id')->limit(20)->get();
                }
            }
            $column = $config['site_column'];
            if ($column && Schema::hasColumn($table, $column)) {
                $groupsQuery = DB::table($table);
                if ($hasScope) {
                    $groupsQuery->whereNull('geo_project_id');
                }
                $groups = $groupsQuery->select($column)->selectRaw('COUNT(*) as rows')
                    ->groupBy($column)->orderBy($column)->get();
                foreach ($groups as $group) {
                    $siteKey = strtolower(trim((string) $group->{$column}));
                    $matched = collect($siteKey === 'primary' ? [] : ($sites[$siteKey] ?? []));
                    $row['site_candidates'][] = [
                        'site_key' => $group->{$column}, 'rows' => (int) $group->rows,
                        'candidate_projects' => $matched->unique('id')->map(fn ($item) => ['id' => $item->id, 'slug' => $item->slug])->values(),
                        'unique_candidate' => $matched->unique('id')->count() === 1,
                    ];
                }
            }
            if ($table === 'articles' && $hasScope && Schema::hasColumn('articles', 'task_id')
                && Schema::hasTable('tasks') && Schema::hasColumn('tasks', 'geo_project_id')) {
                $row['linked_task_projects'] = DB::table('articles as a')->join('tasks as t', 't.id', '=', 'a.task_id')
                    ->whereNull('a.geo_project_id')->selectRaw('t.geo_project_id as project_id, COUNT(*) as rows')
                    ->groupBy('t.geo_project_id')->orderBy('t.geo_project_id')->get();
            }
            if ($table === 'knowledge_bases' && Schema::hasTable('tasks')
                && Schema::hasColumn('tasks', 'geo_project_id')) {
                $links = [];
                if (Schema::hasTable('task_knowledge_bases')) {
                    $links[] = DB::table('task_knowledge_bases as tkb')
                        ->join('tasks as t', 't.id', '=', 'tkb.task_id')
                        ->whereNotNull('t.geo_project_id')
                        ->selectRaw('tkb.knowledge_base_id, t.geo_project_id as project_id, COUNT(*) as task_links')
                        ->groupBy('tkb.knowledge_base_id', 't.geo_project_id');
                }
                if (Schema::hasColumn('tasks', 'knowledge_base_id')) {
                    $links[] = DB::table('tasks')->whereNotNull('geo_project_id')->whereNotNull('knowledge_base_id')
                        ->selectRaw('knowledge_base_id, geo_project_id as project_id, COUNT(*) as task_links')
                        ->groupBy('knowledge_base_id', 'geo_project_id');
                }
                if ($links !== []) {
                    $union = array_shift($links);
                    foreach ($links as $link) {
                        $union->unionAll($link);
                    }
                    $row['task_project_candidates'] = DB::query()->fromSub($union, 'task_links')
                        ->join('knowledge_bases as kb', 'kb.id', '=', 'task_links.knowledge_base_id')
                        ->when(Schema::hasColumn('knowledge_bases', 'geo_project_id'), fn ($query) => $query->whereNull('kb.geo_project_id'))
                        ->selectRaw('task_links.knowledge_base_id, task_links.project_id, SUM(task_links.task_links) as task_links')
                        ->groupBy('task_links.knowledge_base_id', 'task_links.project_id')
                        ->orderBy('task_links.knowledge_base_id')->orderBy('task_links.project_id')->get();
                    $row['task_project_candidates_are_indirect'] = true;
                } else {
                    $row['task_project_candidates'] = [];
                    $row['task_project_candidates_are_indirect'] = true;
                }
            }
            $report['tables'][$table] = $row;
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            foreach ($report['tables'] as $table => $row) {
                $this->line(sprintf('%s: total=%d assigned=%d unassigned=%d', $table, $row['total'] ?? 0, $row['assigned'] ?? 0, $row['unassigned'] ?? 0));
                foreach ($row['site_candidates'] ?? [] as $candidate) {
                    $projectNames = collect($candidate['candidate_projects'])->pluck('slug')->implode(', ');
                    $this->line(sprintf('  site=%s rows=%d candidates=[%s] unique_candidate=%s', $candidate['site_key'] ?? '(null)', $candidate['rows'], $projectNames, $candidate['unique_candidate'] ? 'yes' : 'no'));
                }
            }
            $this->warn('只读报告：未修改任何内容。站点候选仅供人工核实，不代表已确认归属。');
        }

        return self::SUCCESS;
    }
}