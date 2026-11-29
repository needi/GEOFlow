<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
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

    public function down(): void
    {
        Schema::dropIfExists('geo_api_audits');
    }
};
