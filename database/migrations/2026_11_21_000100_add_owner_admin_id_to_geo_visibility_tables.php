<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO 账号级隔离（A 方案）：给归属表补 owner_admin_id。
 *
 * 为什么同时有 GeoOperationsSchema v2：GEO 四表由 `geoflow:geo:schema` 在核心迁移之外创建，
 * 而 AI 可见度两表在核心迁移里。新装/测试库靠本迁移拿到列，存量安装靠 schema v2 幂等补齐，
 * 两处都对同一列做 hasColumn 判断，重复执行安全。
 */
return new class extends Migration
{
    private const TABLES = ['geo_projects', 'ai_visibility_topics', 'ai_visibility_competitors'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'owner_admin_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedBigInteger('owner_admin_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        // 项目归属由独立 GEO schema 管理，核心迁移回滚不能删除它。
        foreach (['ai_visibility_topics', 'ai_visibility_competitors'] as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'owner_admin_id')) {
                continue;
            }

            $index = $tableName.'_owner_admin_id_index';
            if (Schema::hasIndex($tableName, $index)) {
                Schema::table($tableName, function (Blueprint $table) use ($index): void {
                    $table->dropIndex($index);
                });
            }
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('owner_admin_id');
            });
        }
    }
};
