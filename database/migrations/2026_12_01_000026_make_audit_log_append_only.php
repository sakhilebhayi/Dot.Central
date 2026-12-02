<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EA-3 (S-08): the audit log is append-only in the database itself, not only on Eloquent model instances (a query-level
 * delete or a raw update used to bypass that). SQLite triggers (production runs SQLite):
 * - no row younger than three years can be deleted (older rows may be pruned under a retention policy);
 * - no recorded fact can be changed. Allowed updates: a foreign key set to NULL when the user, team or room it points at
 *   is deleted (nullOnDelete), and the IP address set to NULL (anonymisation on erasure).
 * Other drivers are left as they are (tests and production use SQLite).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER IF NOT EXISTS audit_log_append_only_delete
            BEFORE DELETE ON audit_log
            WHEN OLD.occurred_at >= datetime('now', '-1095 days')
            BEGIN
                SELECT RAISE(ABORT, 'audit_log is append-only');
            END;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER IF NOT EXISTS audit_log_append_only_update
            BEFORE UPDATE ON audit_log
            WHEN NEW.id IS NOT OLD.id
              OR NEW.occurred_at IS NOT OLD.occurred_at
              OR NEW.user_role IS NOT OLD.user_role
              OR NEW.shift_id IS NOT OLD.shift_id
              OR NEW.entity_type IS NOT OLD.entity_type
              OR NEW.entity_id IS NOT OLD.entity_id
              OR NEW.action IS NOT OLD.action
              OR NEW.changes IS NOT OLD.changes
              OR NEW.reason IS NOT OLD.reason
              OR NEW.automatic IS NOT OLD.automatic
              OR NEW.created_at IS NOT OLD.created_at
              OR (NEW.ip IS NOT OLD.ip AND NEW.ip IS NOT NULL)
              OR (NEW.user_id IS NOT OLD.user_id AND NEW.user_id IS NOT NULL)
              OR (NEW.team_id IS NOT OLD.team_id AND NEW.team_id IS NOT NULL)
              OR (NEW.control_room_id IS NOT OLD.control_room_id AND NEW.control_room_id IS NOT NULL)
              OR (NEW.approved_by IS NOT OLD.approved_by AND NEW.approved_by IS NOT NULL)
            BEGIN
                SELECT RAISE(ABORT, 'audit_log is append-only');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS audit_log_append_only_delete');
        DB::unprepared('DROP TRIGGER IF EXISTS audit_log_append_only_update');
    }
};
