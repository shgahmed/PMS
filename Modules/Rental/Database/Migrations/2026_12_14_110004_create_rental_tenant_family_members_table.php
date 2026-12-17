<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_tenant_family_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('rental_tenants')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('relation', 40)->nullable();
            $table->unsignedTinyInteger('age')->nullable();
            $table->string('nid', 30)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_tenant_family_members');
    }
};
