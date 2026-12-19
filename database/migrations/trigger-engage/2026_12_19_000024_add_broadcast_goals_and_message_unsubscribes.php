<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A broadcast's goal: an event that counts as success when a recipient
        // does it within the window after the send started (e.g. booked a
        // session within 7 days). An A/B test can pick its leader by it.
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->foreignId('goal_event_id')->nullable()->after('ab_metric')->constrained('events')->nullOnDelete();
            $table->unsignedSmallInteger('goal_window_days')->nullable()->after('goal_event_id');
        });

        // Which message an unsubscribe came from, so a test can count the
        // people each version drove away.
        Schema::table('messages', function (Blueprint $table) {
            $table->timestamp('unsubscribed_at')->nullable()->after('bounced_at');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('unsubscribed_at');
        });

        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('goal_event_id');
            $table->dropColumn('goal_window_days');
        });
    }
};
