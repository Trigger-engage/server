<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            // Test on part of the audience first: the share (1–99) that gets a
            // version at send time. Everyone else is held for the winner.
            $table->unsignedTinyInteger('ab_test_percent')->nullable()->after('ab_metric');
            // Send the leader to the held people this many hours after the send
            // started. Null means a person picks.
            $table->unsignedSmallInteger('ab_winner_after_hours')->nullable()->after('ab_test_percent');
            // The version that went to the held people, and when.
            $table->string('ab_winner', 1)->nullable()->after('ab_winner_after_hours');
            $table->timestamp('ab_winner_sent_at')->nullable()->after('ab_winner');
            // The automatic send came due with no version ahead, so it was left
            // for a person to pick.
            $table->timestamp('ab_winner_auto_skipped_at')->nullable()->after('ab_winner_sent_at');
        });

        Schema::table('broadcast_recipients', function (Blueprint $table) {
            // Set on the rows the winner went to, so the test's own results
            // stay comparable after the rest of the audience gets the winner.
            $table->boolean('winner_send')->default(false)->after('variant');
        });
    }

    public function down(): void
    {
        Schema::table('broadcast_recipients', function (Blueprint $table) {
            $table->dropColumn('winner_send');
        });

        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropColumn(['ab_test_percent', 'ab_winner_after_hours', 'ab_winner', 'ab_winner_sent_at', 'ab_winner_auto_skipped_at']);
        });
    }
};
