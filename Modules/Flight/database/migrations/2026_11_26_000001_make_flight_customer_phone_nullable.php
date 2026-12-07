<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A mobile number typed at sign-up is only a claim until it is proven by
     * OTP. When its real owner proves it, an account that claimed it without
     * proof gives it up and keeps working by email and password, so phone
     * becomes optional (it stays unique).
     */
    public function up(): void
    {
        Schema::table('flight_customers', function (Blueprint $table) {
            $table->string('phone', 24)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Left nullable: accounts that gave up a number have none to restore.
    }
};
