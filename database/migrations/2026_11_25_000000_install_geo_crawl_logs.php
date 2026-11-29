<?php

use Illuminate\Database\Migrations\Migration;
use App\Services\GeoFlow\GeoOperationsSchema;

return new class extends Migration
{
    public function up(): void
    {
        app(GeoOperationsSchema::class)->install();
    }

    public function down(): void
    {
        // Operational GEO tables are intentionally retained on rollback.
    }
};
