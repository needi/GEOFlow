<?php

namespace App\Services\GeoFlow;

use App\Models\Admin;
use App\Models\GeoAction;
use App\Models\GeoActionApprovalLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class GeoActionApprovalService
{
    private const TRANSITIONS = [
        'planned' => ['approved', 'rejected'],
        'approved' => ['in_progress'],
        'in_progress' => ['done'],
    ];

    public function transition(GeoAction $action, Admin $admin, string $toStatus, ?string $reason = null): GeoAction
    {
        $fromStatus = (string) $action->status;
        if (! in_array($toStatus, self::TRANSITIONS[$fromStatus] ?? [], true)) {
            throw ValidationException::withMessages(['status' => "不允许从 {$fromStatus} 变更为 {$toStatus}。"]);
        }
        if ($toStatus === 'rejected' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => '驳回必须填写原因。']);
        }

        return DB::transaction(function () use ($action, $admin, $toStatus, $reason, $fromStatus): GeoAction {
            $now = now();
            $data = ['status' => $toStatus];
            if ($toStatus === 'approved') { $data += ['approved_by_admin_id' => $admin->id, 'approved_at' => $now]; }
            if ($toStatus === 'rejected') { $data += ['rejected_by_admin_id' => $admin->id, 'rejected_at' => $now]; }
            if ($toStatus === 'done') { $data['completed_at'] = $now; }
            $action->forceFill($data)->save();
            GeoActionApprovalLog::query()->create([
                'geo_action_id' => $action->id, 'admin_id' => $admin->id,
                'from_status' => $fromStatus, 'to_status' => $toStatus, 'reason' => $reason,
            ]);
            return $action->fresh();
        });
    }
}
