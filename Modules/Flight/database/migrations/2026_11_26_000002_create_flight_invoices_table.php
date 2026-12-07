<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * GST invoices for paid flight bookings. One per booking; numbered in an
     * unbroken sequence per agency and financial year, and never changed once
     * issued (the amounts are kept as issued).
     */
    public function up(): void
    {
        Schema::create('flight_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('flight_booking_id')->unique();
            $table->string('invoice_number', 40);
            $table->string('financial_year', 9);
            $table->unsignedInteger('sequence');
            $table->timestamp('issued_at');
            $table->string('customer_name', 150)->nullable();
            $table->string('customer_gstin', 15)->nullable();
            $table->string('customer_company', 150)->nullable();
            $table->string('place_of_supply', 2)->nullable();
            $table->json('seller');
            $table->json('lines');
            $table->json('totals');
            $table->string('currency', 3)->default('INR');
            $table->timestamps();

            $table->unique(['tenant_id', 'invoice_number']);
            $table->unique(['tenant_id', 'financial_year', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flight_invoices');
    }
};
