<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_tenants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // tenant portal login
            $table->string('name', 150);
            $table->string('father_name', 150)->nullable();
            $table->string('spouse_name', 150)->nullable();
            $table->string('nid', 30)->nullable()->index();
            $table->string('passport_no', 30)->nullable();
            $table->string('phone', 30)->index();
            $table->string('alt_phone', 30)->nullable();
            $table->string('whatsapp', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('permanent_address')->nullable();
            $table->string('present_address')->nullable();
            $table->string('occupation', 100)->nullable();
            $table->string('workplace', 150)->nullable();
            $table->string('type', 20)->default('family');            // family | bachelor | corporate | business
            $table->string('trade_license', 50)->nullable();
            $table->string('tin', 30)->nullable();
            $table->string('bin', 30)->nullable();
            $table->string('vehicle_info', 150)->nullable();
            $table->string('emergency_contact', 200)->nullable();
            $table->string('reference_person', 200)->nullable();
            // pending | submitted | verified   (thana tenant information form)
            $table->string('police_verification_status', 15)->default('pending');
            $table->string('photo')->nullable();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->boolean('blacklisted')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_tenants');
    }
};
