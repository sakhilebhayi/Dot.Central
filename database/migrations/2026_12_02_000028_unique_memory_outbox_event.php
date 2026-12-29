<?php

use App\Support\ForeignIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** EA-5 (F-05): one outbox row per (team, event), enforced by the database. Rows without an event id are not affected. */
    public function up(): void
    {
        // Keep the oldest of any duplicates that slipped through the old check-then-insert.
        $keep = DB::table('memory_outbox')->whereNotNull('event_id')->groupBy('team_id', 'event_id')->selectRaw('min(id) as id')->pluck('id');
        DB::table('memory_outbox')->whereNotNull('event_id')->whereNotIn('id', $keep)->delete();

        Schema::table('memory_outbox', function (Blueprint $table) {
            $table->unique(['team_id', 'event_id'], 'memory_outbox_team_event_unique');
        });
    }

    public function down(): void
    {
        ForeignIndex::keep('memory_outbox', 'team_id');

        Schema::table('memory_outbox', function (Blueprint $table) {
            $table->dropUnique('memory_outbox_team_event_unique');
        });
    }
};
