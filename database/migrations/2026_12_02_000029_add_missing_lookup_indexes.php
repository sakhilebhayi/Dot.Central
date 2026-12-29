<?php

use App\Support\ForeignIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * EA-8 (P-1, P-9): the lookups the shift pages make for every machine. production_records had no index on equipment_id, so each
     * machine scanned the table (839 ms on the dashboard at 90,000 rows); alert_events by alert and allocations by face likewise.
     * Each was measured with an empty statistics table, the production condition, before it was kept.
     */
    public function up(): void
    {
        if (! Schema::hasIndex('production_records', 'production_records_equipment_date_index')) {
            Schema::table('production_records', function (Blueprint $table) {
                $table->index(['equipment_id', 'record_date'], 'production_records_equipment_date_index');
            });
        }

        if (! Schema::hasIndex('alert_events', 'alert_events_alert_id_index')) {
            Schema::table('alert_events', function (Blueprint $table) {
                $table->index('alert_id', 'alert_events_alert_id_index');
            });
        }

        if (! Schema::hasIndex('lineup_allocations', 'lineup_allocations_face_index')) {
            Schema::table('lineup_allocations', function (Blueprint $table) {
                $table->index('lineup_face_id', 'lineup_allocations_face_index');
            });
        }
    }

    public function down(): void
    {
        ForeignIndex::keep('production_records', 'equipment_id');
        ForeignIndex::keep('alert_events', 'alert_id');
        ForeignIndex::keep('lineup_allocations', 'lineup_face_id');

        Schema::table('production_records', fn (Blueprint $t) => $t->dropIndex('production_records_equipment_date_index'));
        Schema::table('alert_events', fn (Blueprint $t) => $t->dropIndex('alert_events_alert_id_index'));
        Schema::table('lineup_allocations', fn (Blueprint $t) => $t->dropIndex('lineup_allocations_face_index'));
    }
};
