<?php

/*
 * Fills a throwaway SQLite database with very many made-up rows, mostly in the audit log. usage: many-rows.php <file>
 * Never for a real database.
 */

$db = new PDO('sqlite:'.$argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$room = $db->query('select id, team_id from control_rooms order by id limit 1')->fetch(PDO::FETCH_ASSOC);
$connection = (int) $db->query('select id from mines_connections order by id limit 1')->fetchColumn();
$rows = 'with recursive n(i) as (select 1 union all select i + 1 from n where i < %d) insert into %s';
$at = "datetime('2026-10-16', '+' || (i * 9) || ' seconds')";
$text = str_repeat('No operator is signed in on this machine é. ', 2);

$db->beginTransaction();
$db->exec(sprintf($rows, 700000, "audit_log (occurred_at, team_id, control_room_id, entity_type, entity_id, action, changes, automatic, created_at)
    select {$at}, {$room['team_id']}, {$room['id']}, 'App\\Models\\OperationalException', 1 + i % 50, case when i % 60 = 0 then 'import' else 'updated' end,
    '{\"message\":{\"old\":\"{$text}' || i || '\",\"new\":\"{$text}' || (i + 1) || '\"}}', 1, {$at} from n"));
$db->exec(sprintf($rows, 67000, "integration_webhook_deliveries (mines_connection_id, delivery_id, event, occurred_at, payload, status, created_at, updated_at)
    select {$connection}, 'sha256:' || printf('%064d', i), 'machine.updated', {$at}, '{\"note\":\"' || i || '\"}', 'processed', {$at}, {$at} from n"));
$db->commit();

echo 'audit log ', $db->query('select count(*) from audit_log')->fetchColumn(), ', deliveries ', $db->query('select count(*) from integration_webhook_deliveries')->fetchColumn(), "\n";
