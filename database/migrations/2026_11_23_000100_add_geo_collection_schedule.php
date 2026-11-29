<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GEO 定时复测（v3）：项目计划/预算/停机列 + 采样周期表 + 观测挂周期。
 *
 * 与 2026_11_21_000100 同样的分工：新装/测试库靠本迁移拿结构，
 * 存量安装靠 `geoflow:geo:schema` 幂等补齐；两处都用 hasColumn/hasTable 判断，重复执行安全。
 */
return new class extends Migration
{
    private const PROJECT_COLUMNS = [
        'collection_interval_minutes',
        'collection_next_run_at',
        'collection_last_run_at',
        'collection_consecutive_failures',
        'collection_max_failures',
        'collection_daily_cycle_limit',
        'collection_monthly_cycle_limit',
        'collection_paused_at',
        'collection_pause_reason',
        'trend_baseline_score',
        'trend_drop_threshold',
        'trend_below_streak',
        'trend_alerted_at',
    ];

    public function up(): void
    {
        if (Schema::hasTable('geo_projects')) {
            $definitions = [
                'collection_interval_minutes' => static fn (Blueprint $table) => $table->unsignedInteger('collection_interval_minutes')->nullable(),
                'collection_next_run_at' => static fn (Blueprint $table) => $table->timestamp('collection_next_run_at')->nullable()->index(),
                'collection_last_run_at' => static fn (Blueprint $table) => $table->timestamp('collection_last_run_at')->nullable(),
                'collection_consecutive_failures' => static fn (Blueprint $table) => $table->unsignedSmallInteger('collection_consecutive_failures')->default(0),
                'collection_max_failures' => static fn (Blueprint $table) => $table->unsignedSmallInteger('collection_max_failures')->default(3),
                'collection_daily_cycle_limit' => static fn (Blueprint $table) => $table->unsignedInteger('collection_daily_cycle_limit')->default(0),
                'collection_monthly_cycle_limit' => static fn (Blueprint $table) => $table->unsignedInteger('collection_monthly_cycle_limit')->default(0),
                'collection_paused_at' => static fn (Blueprint $table) => $table->timestamp('collection_paused_at')->nullable(),
                'collection_pause_reason' => static fn (Blueprint $table) => $table->string('collection_pause_reason', 200)->nullable(),
                'trend_baseline_score' => static fn (Blueprint $table) => $table->unsignedSmallInteger('trend_baseline_score')->nullable(),
                'trend_drop_threshold' => static fn (Blueprint $table) => $table->unsignedSmallInteger('trend_drop_threshold')->default(0),
                'trend_below_streak' => static fn (Blueprint $table) => $table->unsignedSmallInteger('trend_below_streak')->default(0),
                'trend_alerted_at' => static fn (Blueprint $table) => $table->timestamp('trend_alerted_at')->nullable(),
            ];

            foreach ($definitions as $column => $definition) {
                if (Schema::hasColumn('geo_projects', $column)) {
                    continue;
                }

                Schema::table('geo_projects', function (Blueprint $table) use ($definition): void {
                    $definition($table);
                });
            }
        }

        if (! Schema::hasTable('geo_collection_cycles')) {
            Schema::create('geo_collection_cycles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('geo_project_id')->constrained('geo_projects')->cascadeOnDelete();
                $table->string('trigger', 20)->default('schedule');
                $table->string('status', 30)->default('running')->index();
                $table->unsignedInteger('queries_total')->default(0);
                $table->unsignedInteger('queries_failed')->default(0);
                $table->unsignedInteger('observations_count')->default(0);
                $table->unsignedInteger('model_calls')->default(0);
                $table->unsignedSmallInteger('average_score')->nullable();
                $table->string('trend', 20)->nullable();
                $table->text('failure_reason')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
                $table->index(['geo_project_id', 'started_at']);
            });
        }

        if (Schema::hasTable('geo_observations') && ! Schema::hasColumn('geo_observations', 'geo_collection_cycle_id')) {
            Schema::table('geo_observations', function (Blueprint $table): void {
                $table->unsignedBigInteger('geo_collection_cycle_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        // GEO 结构由独立 schema 管理，核心迁移回滚不删除采集计划数据。
    }
};
