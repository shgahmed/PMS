<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A tenant who asked us not to text them. Login codes still go out (they are not marketing: the tenant asked for them).
        Schema::table('rental_tenants', function (Blueprint $table) {
            $table->boolean('sms_opt_out')->default(false)->after('whatsapp');
            $table->timestamp('sms_opt_out_at')->nullable()->after('sms_opt_out');
        });
    }

    public function down(): void
    {
        Schema::table('rental_tenants', function (Blueprint $table) {
            $table->dropColumn(['sms_opt_out', 'sms_opt_out_at']);
        });
    }
};
