<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Services\MasterDataService;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_staff', function (Blueprint $table) {
            $table->string('department', 40)->nullable()->after('name');
        });

        app(MasterDataService::class)->seedDefaults();
    }

    public function down(): void
    {
        Schema::table('core_staff', function (Blueprint $table) {
            $table->dropColumn('department');
        });
    }
};
