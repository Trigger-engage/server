<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            // When engage:tick sends it. Kept after a send that didn't
            // happen, so the draft can say which time was missed.
            $table->timestamp('scheduled_at')->nullable()->after('status');
            // Why a scheduled send didn't happen, in a sentence. Cleared when
            // the broadcast is scheduled again or sent.
            $table->string('schedule_error', 500)->nullable()->after('scheduled_at');
        });
    }

    public function down(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropColumn(['scheduled_at', 'schedule_error']);
        });
    }
};
