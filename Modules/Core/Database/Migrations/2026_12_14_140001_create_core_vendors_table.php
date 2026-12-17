<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_vendors', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('type', 25)->default('supplier');   // supplier | contractor | service | amc | consultant | broker | lawyer | other
            $table->string('contact_person', 120)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('address')->nullable();
            $table->string('tin', 30)->nullable();
            $table->string('bin', 30)->nullable();
            $table->string('trade_license', 50)->nullable();
            $table->string('nid', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('type');
            $table->index('name');
        });

        Schema::create('core_expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('name_bn', 120)->nullable();
            $table->string('type', 15)->default('operating');    // operating | capital
            $table->string('module', 20)->default('rental');     // rental | construction | head_office | all
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['name', 'module']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_expense_categories');
        Schema::dropIfExists('core_vendors');
    }
};
