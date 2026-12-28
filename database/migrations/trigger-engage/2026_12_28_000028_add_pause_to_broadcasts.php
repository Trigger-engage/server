<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            // Set while the broadcast is paused.
            $table->timestamp('paused_at')->nullable()->after('started_at');
            // When it was last unpaused. engage:tick measures a stall from
            // here, so a long pause does not read as a send that got stuck.
            $table->timestamp('unpaused_at')->nullable()->after('paused_at');
            // Every finished pause added up. The wait for an A/B winner is
            // longer by this much.
            $table->unsignedInteger('paused_seconds')->default(0)->after('unpaused_at');
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropColumn(['paused_at', 'unpaused_at', 'paused_seconds']);
        });
    }
};
