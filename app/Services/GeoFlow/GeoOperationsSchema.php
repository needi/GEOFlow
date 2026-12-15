<?php

namespace App\Services\GeoFlow;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class GeoOperationsSchema
{
    public const VERSION = 10;

    /** v2：给 GEO 项目、AI 可见度主题、竞品补 owner_admin_id（账号级隔离）。 */
    public const OWNERSHIP_TABLES = ['geo_projects', 'ai_visibility_topics', 'ai_visibility_competitors'];

    /** v3：定时复测新增列（计划、预算、失败停机、趋势门槛）。 */
    public function install(): void
    {
        if (! Schema::hasTable('geo_schema_versions')) {
            Schema::create('geo_schema_versions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('version')->unique();
                $table->timestamp('installed_at');
            });
        }

        $this->createProjectTables();
        $this->ensureOwnershipColumns();
        $this->createCollectionCycleTable();
        $this->ensureCollectionScheduleColumns();
        $this->ensureObservationCycleColumn();
        $this->ensureObservationScoreVersionColumn();
        $this->ensureProjectCompetitorColumn();
        $this->createApiAuditTable();
        $this->createCrawlLogTables();
        $this->createBrandDiagnosisTable();

        DB::table('geo_schema_versions')->updateOrInsert(['version' => 1], ['installed_at' => now()]);
        DB::table('geo_schema_versions')->updateOrInsert(['version' => 2], ['installed_at' => now()]);
        DB::table('geo_schema_versions')->updateOrInsert(['version' => self::VERSION], ['installed_at' => now()]);
    }

    /**
     * v3：定时复测的每个采样周期一行。拒绝执行（未到点/超预算/停机）不落库，
     * 只有真正开始采样的周期才有记录，便于按周期核算模型调用与趋势。
     */
    private function createCollectionCycleTable(): void
    {
        if (Schema::hasTable('geo_collection_cycles')) {
            return;
        }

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

    /** v3：幂等补列，存量项目保持「不定时」语义（interval 为空即不参与调度）。 */
    private function ensureCollectionScheduleColumns(): void
    {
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

    /** v3：观测挂到采样周期上，趋势只算同一周期，不与历史混算。 */
    private function ensureObservationCycleColumn(): void
    {
        if (Schema::hasColumn('geo_observations', 'geo_collection_cycle_id')) {
            return;
        }

        Schema::table('geo_observations', function (Blueprint $table): void {
            $table->unsignedBigInteger('geo_collection_cycle_id')->nullable()->index();
        });
    }

    private function createCrawlLogTables(): void
    {
        if (! Schema::hasTable('crawl_logs')) {
            Schema::create('crawl_logs', function (Blueprint $table): void {
                $table->id();
                $table->string('dedupe_key', 40)->unique();
                $table->timestamp('observed_at')->index();
                $table->string('host', 255)->nullable();
                $table->string('method', 10);
                $table->string('path', 2048);
                $table->unsignedSmallInteger('status')->nullable();
                $table->unsignedBigInteger('bytes')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->text('referer')->nullable();
                $table->string('traffic_type', 16)->index();
                $table->string('bot_name', 64)->nullable()->index();
                $table->string('path_kind', 16)->index();
                $table->string('source_file', 255);
                $table->timestamp('created_at')->nullable();
                $table->index(['observed_at', 'traffic_type']);
            });
        }
        if (! Schema::hasTable('crawl_ingest_cursors')) {
            Schema::create('crawl_ingest_cursors', function (Blueprint $table): void {
                $table->id();
                $table->string('path', 1024)->unique();
                $table->string('inode', 64)->nullable();
                $table->unsignedBigInteger('offset')->default(0);
                $table->timestamp('last_run_at')->nullable();
                $table->string('prefix_hash', 64)->nullable();
                $table->unsignedInteger('generation')->default(0);
            });
        } else {
            if (! Schema::hasColumn('crawl_ingest_cursors', 'prefix_hash')) {
                Schema::table('crawl_ingest_cursors', function (Blueprint $table): void {
                    $table->string('prefix_hash', 64)->nullable();
                });
            }
            if (! Schema::hasColumn('crawl_ingest_cursors', 'generation')) {
                Schema::table('crawl_ingest_cursors', function (Blueprint $table): void {
                    $table->unsignedInteger('generation')->default(0);
                });
            }
        }
    }

    /** 已安装的最高版本；未安装返回 0。 */
    /** v4：评分口径版本，旧观测保留原版本，不重算。 */
    private function ensureObservationScoreVersionColumn(): void
    {
        if (Schema::hasColumn('geo_observations', 'score_version')) {
            return;
        }

        Schema::table('geo_observations', function (Blueprint $table): void {
            $table->string('score_version', 10)->default('v1');
        });
    }

    /**
     * v5：项目级竞品清单（人工维护），用于 share-of-voice 统计；空表示未配置，只统计品牌自身。
     */
    private function ensureProjectCompetitorColumn(): void
    {
        if (Schema::hasColumn('geo_projects', 'competitor_brands')) {
            return;
        }

        Schema::table('geo_projects', function (Blueprint $table): void {
            $table->json('competitor_brands')->nullable();
        });
    }

    /**
     * v10：品牌 GEO 诊断报告（四阶段流水线产物 + 客户分享 token）。
     * 新增独立表，不改既有 GEO 表。
     */
    private function createBrandDiagnosisTable(): void
    {
        if (Schema::hasTable('geo_brand_diagnoses')) {
            return;
        }

        Schema::create('geo_brand_diagnoses', function (Blueprint $table): void {
            $table->id();
            $table->string('public_token', 40)->unique();
            $table->string('brand_name', 120);
            $table->string('product_type', 160);
            $table->string('company_name', 160)->nullable();
            $table->string('website', 255)->nullable();
            $table->string('language', 12)->default('zh-CN');
            $table->json('platforms')->nullable();
            $table->json('competitor_brands')->nullable();
            $table->foreignId('model_id')->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('current_stage', 24)->nullable();
            $table->unsignedTinyInteger('progress')->default(0);
            $table->json('stage_payloads')->nullable();
            $table->json('report')->nullable();
            $table->unsignedSmallInteger('score')->nullable();
            $table->string('level', 8)->nullable();
            $table->text('error')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['created_by', 'created_at']);
        });
    }

    /**
     * v6：远程写审计。每个带 geo:* scope 的 API 请求都落一行（允许/拒绝都记），
     * 拒绝请求的 request_id 与响应体里的 meta.request_id 一致，便于按请求号追责。
     */
    private function createApiAuditTable(): void
    {
        if (Schema::hasTable('geo_api_audits')) {
            return;
        }

        Schema::create('geo_api_audits', function (Blueprint $table): void {
            $table->id();
            $table->string('request_id', 64);
            $table->string('scope', 64);
            $table->string('method', 10);
            $table->string('path', 255);
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('token_id')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('outcome', 10);
            $table->unsignedSmallInteger('http_status');
            $table->string('reason', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['request_id']);
            $table->index(['created_at']);
        });
    }

    public function installedVersion(): int
    {
        if (! Schema::hasTable('geo_schema_versions')) {
            return 0;
        }

        return (int) (DB::table('geo_schema_versions')->max('version') ?? 0);
    }

    /**
     * 幂等加列：只补缺失列，不动已有数据；owner 为空的存量记录仍归超级管理员。
     * 必须保留 hasTable 判断——老安装可能缺少 AI 可见度表。
     */
    private function ensureOwnershipColumns(): void
    {
        foreach (self::OWNERSHIP_TABLES as $tableName) {
            if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'owner_admin_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedBigInteger('owner_admin_id')->nullable()->index();
            });
        }
    }

    private function createProjectTables(): void
    {
        if (! Schema::hasTable('geo_projects')) {
            Schema::create('geo_projects', function (Blueprint $table): void {
                $table->id(); $table->string('name', 160); $table->string('slug', 160)->unique();
                $table->string('brand_name', 160); $table->json('brand_aliases')->nullable();
                $table->json('target_locales')->nullable(); $table->json('target_domains')->nullable();
                $table->string('status', 30)->default('active')->index();
                $table->unsignedBigInteger('owner_admin_id')->nullable()->index(); $table->timestamps();
            });
        }
        if (! Schema::hasTable('geo_query_sets')) {
            Schema::create('geo_query_sets', function (Blueprint $table): void {
                $table->id(); $table->foreignId('geo_project_id')->constrained('geo_projects')->cascadeOnDelete();
                $table->string('name', 160); $table->string('locale', 20)->default('zh-CN');
                $table->string('intent', 40)->default('commercial'); $table->string('status', 30)->default('active')->index(); $table->timestamps();
                $table->unique(['geo_project_id', 'name']);
            });
        }
        if (! Schema::hasTable('geo_queries')) {
            Schema::create('geo_queries', function (Blueprint $table): void {
                $table->id(); $table->foreignId('geo_query_set_id')->constrained('geo_query_sets')->cascadeOnDelete();
                $table->string('query', 500); $table->string('intent', 40)->default('commercial'); $table->json('entities')->nullable();
                $table->boolean('is_active')->default(true); $table->timestamps(); $table->unique(['geo_query_set_id', 'query']);
            });
        }
        if (! Schema::hasTable('geo_source_targets')) {
            Schema::create('geo_source_targets', function (Blueprint $table): void {
                $table->id(); $table->foreignId('geo_project_id')->constrained('geo_projects')->cascadeOnDelete();
                $table->string('domain', 255); $table->string('name', 160)->nullable(); $table->string('authority_tier', 20)->default('unknown');
                $table->string('source_type', 40)->default('editorial'); $table->json('allowed_channels')->nullable();
                $table->text('selection_reason')->nullable(); $table->boolean('is_active')->default(true); $table->timestamps();
                $table->unique(['geo_project_id', 'domain']);
            });
        }
        if (! Schema::hasTable('geo_observations')) {
            Schema::create('geo_observations', function (Blueprint $table): void {
                $table->id(); $table->foreignId('geo_project_id')->constrained('geo_projects')->cascadeOnDelete();
                $table->unsignedBigInteger('geo_query_id')->nullable()->index(); $table->unsignedBigInteger('ai_visibility_run_id')->nullable()->index();
                $table->string('provider', 80)->nullable(); $table->string('query_text', 500); $table->boolean('brand_mentioned')->default(false);
                $table->unsignedInteger('citation_count')->default(0); $table->unsignedInteger('brand_position')->nullable(); $table->string('authority_tier', 20)->default('unknown');
                $table->unsignedSmallInteger('score')->default(0); $table->string('score_status', 30)->default('gap')->index(); $table->json('score_breakdown')->nullable();
                $table->json('raw_payload')->nullable(); $table->timestamp('observed_at')->nullable(); $table->timestamps(); $table->index(['geo_project_id', 'observed_at']);
            });
        }
        if (! Schema::hasTable('geo_actions')) {
            Schema::create('geo_actions', function (Blueprint $table): void {
                $table->id(); $table->foreignId('geo_project_id')->constrained('geo_projects')->cascadeOnDelete();
                $table->unsignedBigInteger('geo_observation_id')->nullable()->index(); $table->unsignedBigInteger('article_id')->nullable()->index(); $table->unsignedBigInteger('distribution_channel_id')->nullable()->index();
                $table->string('type', 60); $table->string('priority', 20)->default('medium'); $table->string('status', 30)->default('planned')->index(); $table->text('reason')->nullable();
                $table->json('payload')->nullable(); $table->timestamp('due_at')->nullable(); $table->timestamp('completed_at')->nullable(); $table->timestamps(); $table->index(['geo_project_id', 'status', 'priority']);
            });
        }
        if (! Schema::hasTable('geo_action_approval_logs')) {
            Schema::create('geo_action_approval_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('geo_action_id')->constrained('geo_actions')->cascadeOnDelete();
                $table->foreignId('admin_id')->constrained('admins')->restrictOnDelete();
                $table->string('from_status', 30);
                $table->string('to_status', 30);
                $table->text('reason')->nullable();
                $table->timestamps();
                $table->index(['geo_action_id', 'created_at']);
            });
        }
        foreach (['approved_by_admin_id', 'rejected_by_admin_id'] as $column) {
            if (! Schema::hasColumn('geo_actions', $column)) {
                Schema::table('geo_actions', function (Blueprint $table) use ($column): void {
                    $table->unsignedBigInteger($column)->nullable()->index();
                });
            }
        }
        foreach (['approved_at', 'rejected_at'] as $column) {
            if (! Schema::hasColumn('geo_actions', $column)) {
                Schema::table('geo_actions', function (Blueprint $table) use ($column): void {
                    $table->timestamp($column)->nullable();
                });
            }
        }
    }
}
