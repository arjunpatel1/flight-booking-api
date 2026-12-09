<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The e-ticket sections a B2B agent switched off (logo, fare, agency
     * details…). Kept on the agent so the ticket emailed to their traveller
     * matches the one they download, on any device.
     */
    public function up(): void
    {
        Schema::table('flight_agents', function (Blueprint $table) {
            $table->json('ticket_hidden_sections')->nullable()->after('commission_rate');
        });
    }

    public function down(): void
    {
        Schema::table('flight_agents', function (Blueprint $table) {
            $table->dropColumn('ticket_hidden_sections');
        });
    }
};
