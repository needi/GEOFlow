<?php

namespace App\Services\GeoFlow;

use App\Models\Admin;
use App\Models\AiVisibilityCompetitor;
use App\Models\AiVisibilityTopic;
use App\Models\GeoProject;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * GEO / AI 可见度的账号级访问策略（A 方案：账号隔离，非多租户）。
 *
 * 规则：null 管理员代表系统上下文（CLI、定时任务），拥有全部权限；超级管理员看全部；
 * 普通管理员只能看/改 owner_admin_id 等于自己的记录。存量 owner 为空的记录只对超级管理员可见，
 * 直到用 `geoflow:geo:adopt` 明确划归。
 */
final class GeoAccessPolicy
{
    public function canManage(?Admin $admin, Model $record): bool
    {
        if ($admin === null || $admin->isSuperAdmin()) {
            return true;
        }

        return method_exists($record, 'isOwnedBy') && $record->isOwnedBy($admin);
    }

    public function assertCanManage(?Admin $admin, Model $record, string $subject = '记录'): void
    {
        if ($this->canManage($admin, $record)) {
            return;
        }

        throw new AuthorizationException(sprintf(
            '管理员 %s 无权操作该%s（归属管理员 ID：%s）。',
            $this->label($admin),
            $subject,
            (string) ($record->getAttribute('owner_admin_id') ?? '未分配'),
        ));
    }

    /** 按 ID / 邮箱 / 用户名解析管理员；未提供或找不到返回 null。 */
    public function resolveAdmin(?string $identifier): ?Admin
    {
        $identifier = trim((string) $identifier);
        if ($identifier === '') {
            return null;
        }

        if (ctype_digit($identifier)) {
            return Admin::query()->whereKey((int) $identifier)->first();
        }

        $query = Admin::query()->where(function (Builder $query) use ($identifier): void {
            $query->where('email', $identifier)->orWhere('username', $identifier);
        });

        return $query->first();
    }

    public function label(?Admin $admin): string
    {
        if ($admin === null) {
            return 'system';
        }

        $handle = trim((string) ($admin->email ?: $admin->username));

        return sprintf('%s(#%d)', $handle !== '' ? $handle : 'admin', (int) $admin->getKey());
    }

    /** @return Builder<GeoProject> */
    public function projects(?Admin $admin): Builder
    {
        return GeoProject::query()->visibleTo($admin);
    }

    /** @return Builder<AiVisibilityTopic> */
    public function topics(?Admin $admin): Builder
    {
        return AiVisibilityTopic::query()->visibleTo($admin);
    }

    /** @return Builder<AiVisibilityCompetitor> */
    public function competitors(?Admin $admin): Builder
    {
        return AiVisibilityCompetitor::query()->visibleTo($admin);
    }
}
