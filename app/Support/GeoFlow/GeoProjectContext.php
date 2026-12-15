<?php

namespace App\Support\GeoFlow;

use App\Exceptions\GeoProjectContextRequired;
use App\Models\Admin;
use App\Models\GeoProject;
use Illuminate\Http\Request;

final class GeoProjectContext
{
    public const SWITCHABLE_ROUTES = [
        'admin.articles.index', 'admin.articles.create',
        'admin.tasks.index', 'admin.tasks.create',
        'admin.knowledge-bases.index', 'admin.knowledge-bases.create',
        'admin.topics.index', 'admin.topics.create',
        'admin.materials.index', 'admin.distribution.index',
    ];

    public static function actor(Request $request): Admin
    {
        $actor = $request->user('admin');
        abort_unless($actor instanceof Admin, 403);
        return $actor;
    }

    public static function current(Request $request): GeoProject
    {
        $project = self::selected($request);
        if ($project === null) {
            throw new GeoProjectContextRequired(missingSelection: true);
        }
        if (! $project->hostedSite()->exists()) {
            throw new GeoProjectContextRequired(missingSelection: false);
        }
        $request->session()->put('geo_project_id', $project->id);
        return $project;
    }

    public static function selected(Request $request): ?GeoProject
    {
        $actor = self::actor($request);
        $id = (int) ($request->query('project_id') ?: $request->session()->get('geo_project_id'));
        if ($id < 1) {
            return null;
        }

        return GeoProject::query()
            ->whereKey($id)
            ->when(! $actor->isSuperAdmin(), fn ($q) => $q->where('owner_admin_id', $actor->id))
            ->firstOrFail();
    }

    private static ?int $resolvedApiProjectId = null;

    /**
     * 控制器里 $request 是 FormRequest 实例，attributes 不一定与容器 request 同一对象，
     * 所以把解析结果记在静态属性上，供 request() 读取。
     */
    public static function resolvedApiProjectId(Request $request): int
    {
        $fromAttribute = (int) ($request->attributes->get('geo_project_id') ?? 0);

        return $fromAttribute > 0 ? $fromAttribute : (int) (self::$resolvedApiProjectId ?? 0);
    }

    public static function apiProjectId(Request $request, Admin $actor): int
    {
        if ($request->query('project_id') === null && $request->header('X-Geo-Project-Id') === null) {
            abort(400, '请先选择运营项目。');
        }
        $rawId = $request->query('project_id') ?: $request->header('X-Geo-Project-Id');
        $id = (int) $rawId;
        abort_if($id < 1, 400, '请先选择运营项目。');
        GeoProject::query()
            ->whereKey($id)
            ->when(! $actor->isSuperAdmin(), fn ($query) => $query->where('owner_admin_id', $actor->id))
            ->whereHas('hostedSite')
            ->firstOrFail();
        self::$resolvedApiProjectId = $id;
        return $id;
    }

    public static function select(Request $request, int $id): GeoProject
    {
        $actor = self::actor($request);
        $project = GeoProject::query()
            ->whereKey($id)
            ->when(! $actor->isSuperAdmin(), fn ($q) => $q->where('owner_admin_id', $actor->id))
            ->firstOrFail();
        $request->session()->put('geo_project_id', $project->id);
        return $project;
    }

    public static function projects(Request $request)
    {
        $actor = self::actor($request);
        return GeoProject::query()
            ->when(! $actor->isSuperAdmin(), fn ($q) => $q->where('owner_admin_id', $actor->id))
            ->where('status', '!=', 'archived')
            ->orderBy('name')
            ->select(['id', 'name', 'slug'])
            ->withExists('hostedSite')
            ->get();
    }
}
