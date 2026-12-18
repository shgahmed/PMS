<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Shared lookup lists for dropdowns (property category, document category, income source, …). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_master_items', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40);                 // property_category | document_category | income_source | …
            $table->string('code', 60);
            $table->string('name', 120);
            $table->string('name_bn', 120)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system')->default(false); // seeded defaults: code locked, may still rename / switch off
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(['type', 'code']);
            $table->index(['type', 'is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_master_items');
    }
};
