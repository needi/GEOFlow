<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\DistributionChannel;
use App\Models\GeoAction;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\GeoQuerySet;
use App\Models\GeoSourceTarget;
use App\Models\HostedSiteProfile;
use App\Services\GeoFlow\GeoAccessPolicy;
use App\Services\HostedSites\HostedSiteLifecycleService;
use App\Services\Site\HostedSiteResolver;
use App\Support\GeoFlow\GeoProjectContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

class GeoReadController extends Controller
{
    public function __construct(
        private readonly GeoAccessPolicy $access,
        private readonly HostedSiteLifecycleService $hostedSites,
    ) {}

    public function index(Request $request): View
    {
        $admin = $request->user('admin');
        $projects = $this->access->projects($admin)
            ->withCount(['observations', 'actions', 'querySets'])
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('admin.geo.projects.index', [
            'pageTitle' => 'GEO 项目',
            'activeMenu' => 'geo',
            'projects' => $projects,
        ]);
    }

    public function select(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer', 'min:1'],
            'return_route' => ['nullable', 'string', \Illuminate\Validation\Rule::in(GeoProjectContext::SWITCHABLE_ROUTES)],
        ]);
        $project = GeoProjectContext::select($request, (int) $data['project_id']);
        $response = empty($data['return_route'])
            ? redirect()->route('admin.geo.projects.show', ['project' => $project->slug])
            : redirect()->route($data['return_route'], ['project_id' => $project->id]);

        return $response->with('message', '已切换运营项目。');
    }

    public function create(Request $request): View
    {
        return view('admin.geo.projects.create', [
            'activeMenu' => 'geo',
            'hostedRootDomains' => config('geoflow.hosted_sites.root_domains', []),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $admin = $request->user('admin');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:160', 'alpha_dash'],
            'domain_label' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/'],
            'root_domain' => ['required', 'string', 'max:253', 'in:'.implode(',', config('geoflow.hosted_sites.root_domains', []))],
            'site_name' => ['required', 'string', 'max:160'],
            'site_description' => ['required', 'string', 'max:500'],
            'locale' => ['required', 'string', 'max:20'],
        ]);

        $slug = trim((string) ($data['slug'] ?? ''));
        if ($slug === '') {
            $slug = Str::slug($data['name']);
        }
        if ($slug === '') {
            do {
                $slug = 'project-'.Str::lower(Str::random(8));
            } while (GeoProject::query()->where('slug', $slug)->exists());
        }
        if (GeoProject::query()->where('slug', $slug)->exists()
            || GeoProject::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($data['name']))])->exists()) {
            return back()->withErrors(['name' => '已注册，请换一个项目/品牌名称或项目标识。'])->withInput();
        }

        $hostname = strtolower(trim($data['domain_label']).'.'.trim($data['root_domain'], '.'));
        if (DistributionChannel::query()->whereRaw('LOWER(domain) = ?', [$hostname])->exists()
            || HostedSiteProfile::query()->whereRaw('LOWER(hostname) = ?', [$hostname])->exists()) {
            return back()->withErrors(['domain_label' => '已注册，请换一个域名。'])->withInput();
        }

        $data['brand_name'] = $data['name'];
        $rootDomain = app(HostedSiteResolver::class)->rootDomainFor($hostname);
        if ($rootDomain === null) {
            return back()
                ->withErrors(['domain' => '站点域名必须是已配置托管根域名下的单层子域名。'])
                ->withInput();
        }

        $project = DB::transaction(function () use ($data, $slug, $hostname, $admin): GeoProject {
            $project = GeoProject::query()->create([
                'name' => $data['name'],
                'slug' => $slug,
                'brand_name' => $data['brand_name'],
                'target_locales' => [$data['locale']],
                'target_domains' => [$hostname],
                'status' => 'active',
                'owner_admin_id' => $admin?->isSuperAdmin() ? null : $admin?->getKey(),
            ]);
            $this->hostedSites->create([
                'name' => $data['site_name'],
                'site_name' => $data['site_name'],
                'site_description' => $data['site_description'],
                'hostname' => $hostname,
                'geo_project_id' => $project->id,
                'topic' => $data['brand_name'],
                'locale' => $data['locale'] === 'zh-CN' ? 'zh_CN' : $data['locale'],
                'timezone' => 'Asia/Shanghai',
                'daily_publish_limit' => 3,
                'publish_weight' => 100,
                'min_publish_interval_minutes' => 360,
                'min_articles_before_index' => 10,
            ], $admin?->getKey());

            return $project;
        });

        return redirect()->route('admin.geo.projects.show', ['project' => $project->slug])
            ->with('status', 'GEO 项目已创建。');
    }

    public function storeQuerySet(Request $request, string $project): RedirectResponse
    {
        $admin = $request->user('admin');
        $project = $this->access->projects($admin)->where('slug', $project)->firstOrFail();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'locale' => ['required', 'string', 'max:20'],
            'intent' => ['required', 'string', 'max:40'],
            'queries' => ['required', 'string', 'max:10000'],
        ]);
        $queries = collect(preg_split('/\\R/u', $data['queries']) ?: [])
            ->map(static fn (string $query): string => trim($query))
            ->filter()
            ->unique(fn (string $query): string => mb_strtolower($query))
            ->values();
        if ($queries->isEmpty() || $queries->count() > 100) {
            return back()->withErrors(['queries' => '请填写 1 至 100 条查询词。'])->withInput();
        }
        $duplicate = GeoQuerySet::query()
            ->where('geo_project_id', $project->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($data['name']))])
            ->exists();
        if ($duplicate) {
            return back()->withErrors(['query_set_name' => '该项目中已存在同名查询集。'])->withInput();
        }

        DB::transaction(function () use ($project, $data, $queries): void {
            $set = GeoQuerySet::query()->create([
                'geo_project_id' => $project->id,
                'name' => trim($data['name']),
                'locale' => $data['locale'],
                'intent' => $data['intent'],
                'status' => 'active',
            ]);
            foreach ($queries as $query) {
                $set->queries()->create(['query' => $query, 'intent' => $data['intent'], 'is_active' => true]);
            }
        });

        return redirect()->to(route('admin.geo.projects.show', ['project' => $project->slug]).'#query-sets')->with('status', '查询集已添加。');
    }

    public function storeSourceTarget(Request $request, string $project): RedirectResponse
    {
        $admin = $request->user('admin');
        $project = $this->access->projects($admin)->where('slug', $project)->firstOrFail();
        $data = $request->validate([
            'domain' => ['required', 'string', 'max:253', 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,63}$/i'],
            'name' => ['nullable', 'string', 'max:160'],
            'authority_tier' => ['required', 'in:high,medium,low,unknown'],
            'source_type' => ['required', 'in:official,editorial,news,forum,social,reference,industry,ai_citation'],
            'selection_reason' => ['nullable', 'string', 'max:500'],
        ]);
        $domain = strtolower(trim($data['domain']));
        if (GeoSourceTarget::query()->where('geo_project_id', $project->id)->whereRaw('LOWER(domain) = ?', [$domain])->exists()) {
            return back()->withErrors(['source_domain' => '该项目中已添加此信源域名。'])->withInput();
        }
        GeoSourceTarget::query()->create([
            'geo_project_id' => $project->id,
            'domain' => $domain,
            'name' => trim((string) ($data['name'] ?? '')) ?: $domain,
            'authority_tier' => $data['authority_tier'],
            'source_type' => $data['source_type'],
            'allowed_channels' => ['web'],
            'selection_reason' => trim((string) ($data['selection_reason'] ?? '')),
            'is_active' => true,
        ]);

        return redirect()->to(route('admin.geo.projects.show', ['project' => $project->slug]).'#source-targets')->with('status', '目标信源已添加。');
    }

    public function show(Request $request, string $project): View
    {
        $admin = $request->user('admin');
        $project = $this->access->projects($admin)
            ->where('slug', $project)
            ->with(['owner:id,username,email', 'hostedSite.channel:id,name,domain,status,site_settings'])
            ->withCount([
                'tasks',
                'articles',
                'knowledgeBases',
            ])
            ->firstOrFail();
        $request->session()->put('geo_project_id', $project->id);

        $observations = GeoObservation::query()
            ->where('geo_project_id', $project->id)
            ->latest('observed_at')
            ->paginate(20, ['*'], 'observations_page')
            ->withQueryString();
        $actions = GeoAction::query()
            ->where('geo_project_id', $project->id)
            ->latest()
            ->limit(50)
            ->get();
        $querySets = GeoQuerySet::query()
            ->where('geo_project_id', $project->id)
            ->with('queries:id,geo_query_set_id,query,is_active')
            ->withCount('queries')
            ->orderBy('name')
            ->get();
        $sourceTargets = GeoSourceTarget::query()
            ->where('geo_project_id', $project->id)
            ->orderByDesc('is_active')
            ->orderBy('domain')
            ->get();

        return view('admin.geo.projects.show', [
            'pageTitle' => $project->name.' · GEO',
            'activeMenu' => 'geo',
            'project' => $project,
            'observations' => $observations,
            'actions' => $actions,
            'querySets' => $querySets,
            'sourceTargets' => $sourceTargets,
        ]);
    }
}
