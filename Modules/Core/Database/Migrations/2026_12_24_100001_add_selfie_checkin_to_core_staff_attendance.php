<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A person can check themselves in from their phone: selfie + where they were.
        Schema::table('core_staff_attendance', function (Blueprint $table) {
            $table->string('source', 10)->default('manual')->after('status');   // manual | self
            $table->string('in_photo')->nullable()->after('check_out');           // private disk
            $table->string('out_photo')->nullable()->after('in_photo');
            $table->decimal('in_lat', 10, 7)->nullable()->after('out_photo');
            $table->decimal('in_lng', 10, 7)->nullable()->after('in_lat');
            $table->decimal('out_lat', 10, 7)->nullable()->after('in_lng');
            $table->decimal('out_lng', 10, 7)->nullable()->after('out_lat');
        });
    }

    public function down(): void
    {
        Schema::table('core_staff_attendance', function (Blueprint $table) {
            $table->dropColumn(['source', 'in_photo', 'out_photo', 'in_lat', 'in_lng', 'out_lat', 'out_lng']);
        });
    }
};
