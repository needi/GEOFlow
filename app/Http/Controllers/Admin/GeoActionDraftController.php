<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GeoAction;
use App\Services\GeoFlow\GeoAccessPolicy;
use App\Services\GeoFlow\GeoActionDraftService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class GeoActionDraftController extends Controller
{
    public function store(Request $request, string $project, int $action, GeoAccessPolicy $access, GeoActionDraftService $drafts): RedirectResponse
    {
        $admin = $request->user('admin');
        $ownedProject = $access->projects($admin)->where('slug', $project)->firstOrFail();
        $geoAction = GeoAction::query()->where('geo_project_id', $ownedProject->id)->findOrFail($action);
        $drafts->generate($geoAction, $admin);
        return redirect()->route('admin.geo.projects.show', $project)->with('status', '文章草稿已生成，等待质检与人工审核。');
    }
}
