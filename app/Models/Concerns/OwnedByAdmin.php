<?php

namespace App\Models\Concerns;

use App\Models\Admin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 记录级归属（GEO 项目 / AI 可见度主题 / 竞品）。
 *
 * 口径：`owner_admin_id` 为 null 表示历史存量或系统创建，只对超级管理员可见；
 * 普通管理员只能看到 owner_admin_id 等于自己的记录。查询侧统一走 {@see scopeVisibleTo()}，
 * 避免各控制器各写一套 where 条件。
 */
trait OwnedByAdmin
{
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'owner_admin_id');
    }

    public function isOwnedBy(Admin|int|null $admin): bool
    {
        $id = $admin instanceof Admin ? (int) $admin->getKey() : (int) $admin;

        return $id > 0 && (int) $this->getAttribute('owner_admin_id') === $id;
    }

    /** @param Builder<static> $query */
    public function scopeOwnedBy(Builder $query, Admin|int $owner): Builder
    {
        $id = $owner instanceof Admin ? (int) $owner->getKey() : (int) $owner;

        return $query->where($query->qualifyColumn('owner_admin_id'), $id);
    }

    /**
     * 可见范围：null（系统/CLI 上下文）与超级管理员看全部，其他管理员只看自己名下。
     *
     * @param Builder<static> $query
     */
    public function scopeVisibleTo(Builder $query, ?Admin $admin): Builder
    {
        if ($admin === null || $admin->isSuperAdmin()) {
            return $query;
        }

        return $query->where($query->qualifyColumn('owner_admin_id'), (int) $admin->getKey());
    }
}
