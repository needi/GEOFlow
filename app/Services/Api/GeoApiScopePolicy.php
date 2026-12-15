<?php

namespace App\Services\Api;

use App\Models\Admin;

/**
 * GEO 远程写权限（#10）：按动作类型分级授权，不按接口分组。
 *
 * - geo:observations:read  读观测（只读统计/列表）
 * - geo:actions:write      改行动状态（人工推进/忽略）
 * - geo:drafts:write       由已批准行动生成草稿（会落 Article，风险最高）
 *
 * 只授予 active 管理员；归属隔离仍由 GeoAccessPolicy 按 owner_admin_id 兜底。
 */
final class GeoApiScopePolicy
{
    public const SCOPE_OBSERVATIONS_READ = 'geo:observations:read';

    public const SCOPE_ACTIONS_WRITE = 'geo:actions:write';

    public const SCOPE_DRAFTS_WRITE = 'geo:drafts:write';

    public const SCOPES = [
        self::SCOPE_OBSERVATIONS_READ,
        self::SCOPE_ACTIONS_WRITE,
        self::SCOPE_DRAFTS_WRITE,
    ];

    public static function allows(Admin $admin, string $scope): bool
    {
        if (! in_array($scope, self::SCOPES, true)) {
            return false;
        }

        if ($scope === self::SCOPE_DRAFTS_WRITE) {
            return $admin->status === 'active' && $admin->isSuperAdmin();
        }

        return $admin->status === 'active'
            && in_array(strtolower(trim((string) $admin->role)), ['admin', 'super_admin', 'superadmin'], true);
    }
}
