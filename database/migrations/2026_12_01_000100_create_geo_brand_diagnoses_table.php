<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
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

    public function down(): void
    {
        Schema::dropIfExists('geo_brand_diagnoses');
    }
};
