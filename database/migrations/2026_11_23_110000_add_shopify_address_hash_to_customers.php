<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A fingerprint of the customer's default address AS SHOPIFY HELD IT at the last sync.
 *
 * customers/update fires for any change to the customer (tags, order counts, notes), so its
 * address cannot be applied blindly — it would revert a fresh edit made here with a stale
 * one from there. The address is taken from Shopify only when it differs from this
 * fingerprint, i.e. when somebody actually changed it in Shopify.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('shopify_address_hash', 64)->nullable()->after('address_pushed_at');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('shopify_address_hash');
        });
    }
};
