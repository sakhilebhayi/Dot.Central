<?php

/* The audit log's page, asked the way AuditLogController asks it, on whichever database is set. Fails when one answer takes longer than five seconds. */

use App\Models\AuditEntry;
use App\Models\ControlRoom;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$room = ControlRoom::withoutGlobalScopes()->orderBy('id')->firstOrFail();
$user = User::findOrFail($room->team->user_id);
$page = fn () => AuditEntry::query()->visibleTo($user)->with(['user', 'controlRoom'])->orderByDesc('occurred_at')->orderByDesc('id');
$slow = 0;
foreach ([
    'first page' => fn () => $page()->paginate(50),
    'one control room' => fn () => $page()->where('control_room_id', $room->id)->paginate(50),
    'one action' => fn () => $page()->where('action', 'import')->paginate(50),
    'one day' => fn () => $page()->whereBetween('occurred_at', ['2026-11-10 00:00:00', '2026-11-10 23:59:59'])->paginate(50),
] as $what => $ask) {
    $start = microtime(true);
    $answer = $ask();
    $took = microtime(true) - $start;
    printf("%-18s %6.2f s, %d of %d\n", $what, $took, $answer->count(), $answer->total());
    $slow += ($took > 5 || $answer->total() === 0) ? 1 : 0;
}
exit($slow === 0 ? 0 : 1);
