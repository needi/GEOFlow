<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('geo_projects')) {
            return;
        }

        if (! Schema::hasColumn('geo_projects', 'competitor_brands')) {
            Schema::table('geo_projects', function (Blueprint $table): void {
                $table->json('competitor_brands')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('geo_projects') && Schema::hasColumn('geo_projects', 'competitor_brands')) {
            Schema::table('geo_projects', function (Blueprint $table): void {
                $table->dropColumn('competitor_brands');
            });
        }
    }
};
