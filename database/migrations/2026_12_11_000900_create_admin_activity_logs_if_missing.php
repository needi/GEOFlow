<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 补齐后台操作审计表。
 *
 * PostgreSQL 环境由遗留库结构迁移 {@see 2026_04_18_120000_geoflow_legacy_schema} 建表；
 * 其他驱动（测试用 SQLite、可选 MySQL）此前没有对应结构，导致审计写入被静默忽略。
 * 这里按“缺表才建”的方式补齐，已存在的生产库不受影响。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_activity_logs')) {
            return;
        }

        Schema::create('admin_activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('admin_username', 50);
            $table->string('admin_role', 20)->default('admin');
            $table->string('action', 120);
            $table->string('request_method', 10)->default('POST');
            $table->string('page', 255)->default('');
            $table->string('target_type', 50)->default('');
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('ip_address', 64)->default('');
            $table->text('details')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['admin_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        // 生产库由遗留结构迁移维护，这里不删表，避免误删审计数据。
    }
};
