<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['hosted_site_profiles', 'tasks', 'articles', 'topics', 'knowledge_bases'] as $tableName) {
            if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'geo_project_id')) {
                continue;
            }
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                Schema::getConnection()->statement('ALTER TABLE "'.$tableName.'" ADD COLUMN "geo_project_id" INTEGER NULL');
                Schema::getConnection()->statement('CREATE INDEX "'.$tableName.'_geo_project_id_index" ON "'.$tableName.'" ("geo_project_id")');
                continue;
            }
            Schema::table($tableName, function (Blueprint $table): void {
                $table->foreignId('geo_project_id')
                    ->nullable()
                    ->after('id')
                    ->constrained('geo_projects')
                    ->nullOnDelete();
                $table->index('geo_project_id');
            });
        }
    }

    public function down(): void
    {
        foreach (['hosted_site_profiles', 'tasks', 'articles', 'topics', 'knowledge_bases'] as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'geo_project_id')) {
                continue;
            }
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                Schema::getConnection()->statement('DROP INDEX IF EXISTS "'.$tableName.'_geo_project_id_index"');
                Schema::getConnection()->statement('ALTER TABLE "'.$tableName.'" DROP COLUMN "geo_project_id"');
                continue;
            }
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropForeign(['geo_project_id']);
                $table->dropIndex($table->getTable().'_geo_project_id_index');
                $table->dropColumn('geo_project_id');
            });
        }
    }
};
