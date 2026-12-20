<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An A/B test on a broadcast: 2–4 versions of its message, each sent to
        // a weighted share of the audience. Version A is the broadcast's own
        // content, so its row carries only a weight; B–D carry what differs,
        // and a blank field falls back to A's.
        Schema::create('broadcast_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('broadcast_id')->constrained()->cascadeOnDelete();
            $table->string('key', 1);
            $table->unsignedSmallInteger('weight')->default(50);
            $table->string('subject')->nullable();
            $table->string('preheader')->nullable();
            $table->text('body')->nullable();
            $table->timestamps();
            $table->unique(['broadcast_id', 'key']);
        });

        Schema::table('broadcasts', function (Blueprint $table) {
            // What picks the leading version: opened | clicked.
            $table->string('ab_metric')->nullable()->after('status');
        });

        Schema::table('broadcast_recipients', function (Blueprint $table) {
            $table->string('variant', 1)->nullable()->after('person_id');
            $table->index(['broadcast_id', 'variant']);
        });
    }

    public function down(): void
    {
        Schema::table('broadcast_recipients', function (Blueprint $table) {
            $table->dropIndex(['broadcast_id', 'variant']);
            $table->dropColumn('variant');
        });

        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropColumn('ab_metric');
        });

        Schema::dropIfExists('broadcast_variants');
    }
};
