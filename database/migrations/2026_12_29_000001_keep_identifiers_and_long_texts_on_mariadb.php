<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Only on MariaDB; SQLite and PostgreSQL already work this way, so nothing changes there.
 *
 *  - Addresses, codes, keys and references are compared letter for letter. MariaDB's own rule treats jose@ and josé@ as one address, and AB-1 and ab-1 as
 *    one code.
 *  - A long text may be longer than the 64 KB MariaDB gives a `text` column.
 *  - The number of a delivery from Dot.Mines is "sha256:" and 64 characters, more than the 64 its column was given. SQLite never counted them.
 *  - The audit log is append-only in the database itself, with the rules 2026_12_01_000026 gives SQLite. (MariaDB empties a reference to a deleted
 *    person, company or room without asking a trigger, which is what those rules allow.)
 *
 * It can run more than once.
 */
return new class extends Migration
{
    private const LETTER_FOR_LETTER = [
        'users' => ['email', 'infodot_user_uuid'], 'password_reset_tokens' => ['email'], 'team_invitations' => ['email'], 'teams' => ['infodot_team_uuid'],
        'personal_access_tokens' => ['token'], 'dotsso_claims' => ['claim_id', 'user_key', 'email'], 'dotconnect_events' => ['event_id'],
        'cache' => ['key'], 'cache_locks' => ['key'], 'job_batches' => ['id'], 'failed_jobs' => ['uuid'], 'sessions' => ['id'],
        'agents' => ['slug'], 'agent_skills' => ['slug'], 'control_rooms' => ['slug'], 'control_room_settings' => ['key'],
        'alerts' => ['source', 'external_id'], 'downtime_reasons' => ['code'], 'shift_types' => ['code'], 'operators' => ['employee_number'],
        'integration_webhook_deliveries' => ['delivery_id'], 'memory_incidents' => ['incident_uid', 'signature', 'component'],
        'memory_outbox' => ['event_id'], 'operational_exceptions' => ['key'],
    ];

    /** What was recorded never changes. */
    private const FACTS = ['id', 'occurred_at', 'user_role', 'shift_id', 'entity_type', 'entity_id', 'action', 'changes', 'reason', 'automatic', 'created_at'];

    /** These may be emptied (a person, company or room is erased), but never point at something else. */
    private const MAY_BE_EMPTIED = ['ip', 'user_id', 'team_id', 'control_room_id', 'approved_by'];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $columns = DB::select('select table_name as t, column_name as c, column_type as type, is_nullable as empty_allowed, column_default as standard from information_schema.columns where table_schema = database() order by table_name, ordinal_position');

        foreach ($columns as $column) {
            if ($column->type === 'text') {
                $this->modify($column, 'mediumtext');
            } elseif (in_array($column->c, self::LETTER_FOR_LETTER[$column->t] ?? [], true)) {
                $this->modify($column, ($column->c === 'delivery_id' ? 'varchar(80)' : $column->type).' character set utf8mb4 collate utf8mb4_bin');
            }
        }

        $changed = implode(' or ', array_merge(
            array_map(fn (string $c): string => "not (new.`{$c}` <=> old.`{$c}`)", self::FACTS),
            array_map(fn (string $c): string => "(new.`{$c}` is not null and not (new.`{$c}` <=> old.`{$c}`))", self::MAY_BE_EMPTIED),
        ));
        $refuse = "signal sqlstate '45000' set message_text = 'audit_log is append-only'";

        DB::unprepared('drop trigger if exists audit_log_append_only_delete');
        DB::unprepared('drop trigger if exists audit_log_append_only_update');
        DB::unprepared("create trigger audit_log_append_only_delete before delete on audit_log for each row if old.occurred_at >= utc_timestamp() - interval 1095 day then {$refuse}; end if");
        DB::unprepared("create trigger audit_log_append_only_update before update on audit_log for each row if {$changed} then {$refuse}; end if");
    }

    public function down(): void
    {
        // The columns hold what they held before; only the rules go.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared('drop trigger if exists audit_log_append_only_delete');
            DB::unprepared('drop trigger if exists audit_log_append_only_update');
        }
    }

    private function modify(object $column, string $type): void
    {
        $standard = $column->standard === null || $column->standard === 'NULL' ? '' : ' default '.$column->standard;

        DB::statement("alter table `{$column->t}` modify `{$column->c}` {$type} ".($column->empty_allowed === 'YES' ? 'null' : 'not null').$standard);
    }
};
