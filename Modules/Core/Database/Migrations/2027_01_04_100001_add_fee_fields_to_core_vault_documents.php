<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_vault_documents', function (Blueprint $table) {
            // Fee paid / due when a licence, AMC or government paper is renewed.
            $table->decimal('renewal_fee', 14, 2)->nullable()->after('remind_days');
            $table->date('last_fee_paid_on')->nullable()->after('renewal_fee');
            $table->string('fee_notes', 250)->nullable()->after('last_fee_paid_on');
        });
    }

    public function down(): void
    {
        Schema::table('core_vault_documents', function (Blueprint $table) {
            $table->dropColumn(['renewal_fee', 'last_fee_paid_on', 'fee_notes']);
        });
    }
};
