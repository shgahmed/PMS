<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A customer payment waits for staff approval: who sent it, the bill it should pay first, and the staff decision. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_payments', function (Blueprint $table) {
            $table->foreignId('submitted_by')->nullable()->after('collected_by')->constrained('users')->nullOnDelete();
            $table->foreignId('preferred_bill_id')->nullable()->after('submitted_by')->constrained('rental_bills')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->after('preferred_bill_id')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->string('review_note')->nullable()->after('reviewed_at');
        });
    }

    public function down(): void
    {
        Schema::table('rental_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submitted_by');
            $table->dropConstrainedForeignId('preferred_bill_id');
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['reviewed_at', 'review_note']);
        });
    }
};
