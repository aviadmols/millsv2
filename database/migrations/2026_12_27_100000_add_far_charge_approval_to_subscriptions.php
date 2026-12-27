<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An admin's "yes, this far date is intended".
 *
 * The approval names the DATE it was given for, not just the subscription: move the date
 * again and the old approval no longer matches, so the alert comes back by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->date('far_charge_approved_date')->nullable();
            $table->unsignedBigInteger('far_charge_approved_by')->nullable();
            $table->timestamp('far_charge_approved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['far_charge_approved_date', 'far_charge_approved_by', 'far_charge_approved_at']);
        });
    }
};
