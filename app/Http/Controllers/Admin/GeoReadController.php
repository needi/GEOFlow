<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GeoAction;
use App\Models\GeoObservation;
use App\Models\GeoProject;
use App\Models\GeoQuerySet;
use App\Models\GeoSourceTarget;
use App\Services\GeoFlow\GeoAccessPolicy;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GeoReadController extends Controller
{
    public function __construct(private readonly GeoAccessPolicy $access) {}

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

    public function show(Request $request, string $project): View
    {
        $admin = $request->user('admin');
        $project = $this->access->projects($admin)
            ->where('slug', $project)
            ->with('owner:id,username,email')
            ->firstOrFail();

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
