# Dot.Central: response times on SQLite (EA-5, M-01)

Measured on a scratch SQLite database with the pilot seed plus 100 machines in one control room, each with 20 status events (2,000 events).
No `sqlite_stat1` table (the production condition). A local `php artisan serve` (a single PHP process, no opcache tuning), one signed-in
session, six requests per page, the first discarded, `domcontentloaded` time. These are server-render times on a development machine,
not production figures: the host is slower and shares its CPU.

| Page | Median | Max |
| --- | ---: | ---: |
| Overview `/dashboard` | 41 ms | 43 ms |
| Fleet board (100 machines, no open shift) | 57 ms | 58 ms |
| Equipment ledger | 50 ms | 54 ms |
| Alerts | 34 ms | 35 ms |
| Exceptions | 33 ms | 37 ms |

What changed in EA-5: the fleet board and the line-up pool asked for each machine's down state with about four queries per machine (the
latest status event, and the classifications covering the moment). They now ask once for the whole fleet (two queries), and a test pins
that `downAtMany()` answers the same as the per-machine call. At 100 machines that is roughly 400 queries fewer on each 15-second refresh.

Not measured: concurrent users, and the host itself. The fleet board and overview refresh only while visible. The overview still loads
every open exception and alert before showing 8 and 6 (P-03); that is left open because the state sentence counts all of them.
