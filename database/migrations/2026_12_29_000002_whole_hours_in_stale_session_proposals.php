<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The hours a session was silent are whole hours. SQLite let the scan store a long decimal in this whole-number column, and the page showed it as it
 * was; MariaDB would round it, up as well as down. The scan stores whole hours now, and this corrects what was stored before. It can run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('stale_session_proposals')->get(['id', 'hours_silent']) as $proposal) {
            $whole = (int) floor((float) $proposal->hours_silent);

            if ((float) $proposal->hours_silent !== (float) $whole) {
                DB::table('stale_session_proposals')->where('id', $proposal->id)->update(['hours_silent' => $whole]);
            }
        }
    }

    public function down(): void
    {
        // Nothing to undo: the decimals said nothing.
    }
};
