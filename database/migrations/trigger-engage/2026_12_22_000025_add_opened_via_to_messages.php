<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where a push was opened: `app` (a tap on a phone) or `browser` (a
        // click on a browser notification). One push can reach both, and the
        // first one opened is the one that counts.
        Schema::table('messages', function (Blueprint $table) {
            $table->string('opened_via', 16)->nullable()->after('opened_at');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('opened_via');
        });
    }
};
