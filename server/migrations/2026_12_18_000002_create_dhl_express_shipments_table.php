<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What this extension has to remember itself about the shipments it booked with DHL Express, because the MyDHL API
 * has no key that keeps one booking from becoming two and cannot be asked "did you take this?": which waybill a
 * product's reference became, with DHL's answer (the labels are in it, and DHL gives them once). No API key is kept.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('dhl_express_shipments')) {
            return;
        }
        Schema::create('dhl_express_shipments', function (Blueprint $table) {
            $table->increments('id');
            $table->string('company_uuid', 191)->index();
            $table->string('product', 32)->default('pallet');
            $table->string('reference', 191);
            // booking: DHL is being asked; booked: it answered with a waybill; unknown: it never answered
            $table->string('state', 16)->default('booking');
            $table->string('waybill', 64)->nullable()->index();
            $table->boolean('is_sandbox')->default(false);
            $table->longText('answer')->nullable();
            $table->timestamps();
            $table->unique(['company_uuid', 'product', 'reference'], 'dhl_express_shipments_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dhl_express_shipments');
    }
};
