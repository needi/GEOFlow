<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('geo_observations')) {
            return;
        }

        if (! Schema::hasColumn('geo_observations', 'score_version')) {
            Schema::table('geo_observations', function (Blueprint $table): void {
                $table->string('score_version', 10)->default('v1');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('geo_observations') && Schema::hasColumn('geo_observations', 'score_version')) {
            Schema::table('geo_observations', function (Blueprint $table): void {
                $table->dropColumn('score_version');
            });
        }
    }
};
