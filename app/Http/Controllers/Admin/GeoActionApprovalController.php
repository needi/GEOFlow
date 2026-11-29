<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GeoAction;
use App\Services\GeoFlow\GeoAccessPolicy;
use App\Services\GeoFlow\GeoActionApprovalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class GeoActionApprovalController extends Controller
{
    public function update(Request $request, string $project, int $action, GeoAccessPolicy $access, GeoActionApprovalService $approval): RedirectResponse
    {
        $admin = $request->user('admin');
        $ownedProject = $access->projects($admin)->where('slug', $project)->firstOrFail();
        $geoAction = GeoAction::query()->where('geo_project_id', $ownedProject->id)->findOrFail($action);
        $data = $request->validate(['status' => ['required', 'in:approved,rejected,in_progress,done'], 'reason' => ['nullable', 'string', 'max:5000']]);
        $approval->transition($geoAction, $admin, $data['status'], $data['reason'] ?? null);
        return redirect()->route('admin.geo.projects.show', $project)->with('status', 'GEO 行动状态已更新。');
    }
}
