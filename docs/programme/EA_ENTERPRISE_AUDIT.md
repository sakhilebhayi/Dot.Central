# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Central)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26).
- Run on Dot.Central on 2026-12-01.
- Structure copied from InfoDot R-72 and the Dot.Files and Dot.Design EA runs. Every finding here was measured afresh.

**What was audited:** `main` at `e03b106`. `gh repo view` confirms `main` is the default branch. That commit is also what production runs: deploy run 46030501008 on 2026-11-27 logged `Deployed: e03b106`.
- Live site: `https://central.infodot.co.za`.
- **Merges to `main` deploy automatically** (`deploy.yml` runs on green CI for `main`). Nothing in this plan is merged without the owner's word and a verified backup first.

**Extra weight.** Dot.Central is the ecosystem's control room, so the audit looked hardest at:
- owner- and operator-only access, privilege escalation and the protection of admin actions;
- the links to Dot.Mines, Dot.Memory, Guardian and InfoDot SSO: tokens, secrets, signed requests, least privilege;
- the audit trail of control actions;
- blast radius: what a failure or compromise here does to the other platforms.

**Method:**
- Three read-only code audits in parallel:
  - security, tenancy, integrations and privacy;
  - functional correctness, performance and code quality;
  - email and notifications, operations and CI, and a code-level UX and accessibility pass.
- The tooling: the full PHPUnit suite, PHPStan, Pint, `composer audit`, `composer validate`, `npm audit` and the frontend build.
- Live checks from an ordinary client: headers, cookies, status codes, the SSO sign-in path, exposure probes and mail DNS.
- Every High finding was re-checked against the code, a live response or a workflow log.

Nothing in production was changed and no real data was touched. The repository is public, so exploit detail for the security findings is kept out of it, in the owner's private audit folder (`~/Dot/central-audit-private/`).

**Not done in EA-0:** no rendered pass (screenshots, axe sweep) and no load measurement. UX and accessibility are scored from the code and marked "partially verified"; EA-5 does the rendered pass.

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 206 PHP files in `app/`, 113 test files. Livewire 3 components for the overview, fleet board, line-up, header search, notification bell and agents. A local SSO package (`packages/dot-sso-client`) and the shared `dot-ui` | file counts |
| PHP tests | **898 tests: 891 pass, 7 skipped**, 4,983 assertions, 139 s on SQLite (the production engine). Two tests need the built manifest and pass once `npm run build` has run, which CI does | `php artisan test` |
| Static analysis | PHPStan level 5 on `app/`: **0 errors**, with a baseline of 45 entries (52 errors). Gated in CI | `phpstan analyse` |
| Style | `pint --test` passes. Gated in CI | `pint --test` |
| Dependencies | `composer audit`: **no advisories**. `composer validate`: valid. `npm audit --omit=dev`: 0. Neither audit blocks CI (`ci.yml:80,96`). No Dependabot | audits |
| Build | `npm run build` succeeds | build |
| Live headers | **None.** No CSP, HSTS, X-Frame-Options, nosniff, Referrer-Policy or Permissions-Policy on `/login` or `/privacy-policy`. InfoDot sends all of them; the R-22 fleet header rollout did not reach Central | `curl -I` |
| Live cookies | Session cookie `secure; httponly; samesite=lax` | `curl -I` |
| Live sign-in | `/login`, `/forgot-password` and `/reset-password/x` 302 to `/sso/login`; `/register` to `/sso/login?screen=register`. **SSO is on in production** | `curl` |
| Live exposure | `.env`, `.git/config`, `/central/.env` and the SQLite file return 403. A bogus path gets a branded 404. `/.well-known/security.txt` returns 404 | `curl` |
| Scheduler | `/up/scheduler` reports ok (both heartbeats fresh). It cannot see that every other scheduled job is paused (O-01) | `curl` |
| Production database | **SQLite** (`bootstrap.yml:93`), `DEFERRED` transactions. `.env.example` says pgsql against a database named `infodot` | config |
| Production mail | `bootstrap.yml:102` writes `MAIL_MAILER=log` and no sender, so the sender falls back to `hello@example.com`. Nothing in the repo ever switches the host to SMTP, and the deploy has no mail preflight. **Unconfirmed on the host** (owner: `php artisan about --only=drivers`) | config |
| Mail DNS (infodot.co.za) | SPF `~all`. DMARC `p=none` with no `rua`. DKIM `default._domainkey` present | `dig` |
| CI and branch protection | Branch protection on `main` requires the quality gate (tests, Pint, PHPStan), `enforce_admins: true`, no force-push or deletion; `strict: false` | `gh api` |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **5.5** | **No Critical. Three High.** Tenant isolation is thorough (team, room and user global scopes, a policy on every mutating controller, child-of-room checks, `#[Locked]` Livewire state). Integration secrets are encrypted at rest, hidden and redacted in the audit log. The Mines webhook is HMAC with a time window and `hash_equals`; the Guardian endpoint fails closed. The SSO client is strict (RS256, PKCE, nonce, single-use state, `jti` replay guard).<br>Points lost on:<br>• removing someone at InfoDot does not remove their Central access (S-01);<br>• the production log printed into public Actions logs (S-02);<br>• no security headers at all on the control room (S-03);<br>• saved tokens follow a changed URL, and admin-typed URLs are fetched server-side (S-04);<br>• no step-up on destructive control actions (S-05);<br>• InfoDot "viewer" mapped to a role that can resolve conflicts and export (S-06);<br>• agents with no policy (S-07);<br>• gaps in the audit trail (S-08);<br>• POPIA gaps (D-01, D-02). |
| Functional correctness and regression stability | 15% | **6.5** | 891 tests green, PHPStan and Pint clean. Face numbering, lock ordering and the sync cursor are sound.<br>Points lost on:<br>• time-based rules, stale-session alerts and Mines sync not running (O-01, the functional side);<br>• Memory outbox rows that can be stranded (F-01);<br>• Mines job timeouts longer than the queue's `retry_after` (F-02);<br>• non-atomic multi-step line-up actions (F-03);<br>• webhook failures swallowed (F-04). |
| UX/UI quality and usability | 15% | **6.5** (partially verified, code only) | The control-room direction is consistent in the code: night theme by default, a skip link, landmarks, empty and error states, branded error pages, line-up driven by buttons and selects.<br>Points lost on:<br>• the bell never refreshes on its own (E-03);<br>• the fleet board polls in background tabs (P-02);<br>• every signed-in page has the same title (U-01);<br>• no rendered pass yet. |
| Accessibility | 10% | **6.5** (partially verified, code only) | Global `:focus-visible`, reduced motion honoured, labelled nav, `aria-expanded` and `aria-controls` on the bell, `alt` on every image, `role="status"` notices on the line-up.<br>Points lost on:<br>• identical page titles (U-01);<br>• fleet-board filters signalled by colour only (U-02);<br>• no `aria-live` summary on the live boards (U-03);<br>• no axe sweep in CI and none recorded (A-01). |
| Email and notification reliability | 10% | **3.0** | The notification code is clean, and a failed claim-code mail is caught and logged.<br>But:<br>• production mail is very probably `log` with an `example.com` sender (E-01);<br>• alerts reach people only through the in-app bell; Mines and system alerts, critical ones included, and escalations notify nobody (E-02);<br>• the only scheduled job that notifies is paused (O-01);<br>• the bell does not refresh (E-03);<br>• DMARC `p=none` (E-05). |
| Performance and scalability | 10% | **5.5** | Good indexes on the hot lookups, bounded search and bell, every scheduled job `withoutOverlapping()->onOneServer()`.<br>But:<br>• the fleet board runs about four queries per machine every 15 s (P-01), in background tabs too (P-02);<br>• the overview loads every open exception and alert per poll (P-03);<br>• no retention on any growing table (P-04);<br>• SQLite in `DEFERRED` mode with no busy wait (P-05);<br>• no measured response time (M-01). |
| Code quality and architecture | 10% | **7.5** | Clean service layer, broad tests, static analysis and style gated, dependencies clean.<br>Points lost on:<br>• `LineupService` at 1,700 lines (Q-01);<br>• a PHPStan baseline of 52 errors (Q-02);<br>• dead root files (Q-03);<br>• a design doc and a cron comment that contradict the code, and an `.env.example` that differs from production (Q-04). |
| Infrastructure and operational reliability | 10% | **5.0** | Strong: required CI gate under branch protection, a deploy concurrency group, pinned SSH host keys, a locked and verified crontab write, a scheduler watchdog with retries, typed confirmations on manual workflows.<br>Points lost on:<br>• the essential-cron list is empty, so alerts, rules, Mines sync, the Memory backstop and the app's own backup are all paused, and the watchdog cannot see it (O-01);<br>• no backup before migrations on an auto-deploying app (O-02);<br>• deploy runs the tip of `main`, not the tested SHA (O-03);<br>• `/up` touches nothing (O-04);<br>• no Dependabot, audits non-blocking, no `permissions:` blocks (O-05);<br>• no `security.txt` or disclosure policy (O-06). |
| **Weighted total** | 100% | **5.8 / 10** | |

**Gate:** no Critical finding is open, so the score stands. The brief still requires every High to be resolved before the target can be claimed.

**Accepted owner decisions** (recorded, not scored as defects):
- **Cron:** every platform runs only essential jobs (email and notification) until the ecosystem is built. Here the `essential` list is **empty, which is wrong for this platform**: `central:scan-stale-sessions` sends notifications, and `rules:evaluate` raises the time-based alerts. EA-2 proposes adding them; the owner decides whether Mines sync, the Memory backstop and the app's backup are also exceptions (O-01).
- **Backups:** the InfoDot `backups.yml` host script has a nightly 02:40 line for all apps (confirmed for the fleet during the Dot.Design run, 2026-12-01; to be confirmed for Central's key with `mode=inventory` in EA-2). It writes to the same host; an off-host copy is the owner's item. Every EA deploy is preceded by `backups.yml` mode=run, then mode=verify.
- **Shared host:** every Dot app runs under one cPanel account with one crontab (S-09). Separate system users are an owner/infrastructure decision.
- **Branch protection** is the owner's call.

## 3. Findings register

Severity follows the brief. "Owner" marks an item that needs the owner's access, credentials, DNS or a decision.

### Security and data protection
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| S-01 | **High** | Removing a person from the company at InfoDot does not remove their Central team role or control-room access. On the live OIDC path, `afterSignIn` is empty, so memberships are never synced; back-channel logout ends sessions only; the entitlement middleware checks the company, not the person | `app/Sso/CentralProvisioner.php:57-61`; `EnsureCompanyEntitled.php:55-95`; private file |
| S-02 | **High** | The repository is public, and `server-logs.yml` prints the last 120 lines of the production Laravel log into the Actions log, readable by anyone. The log holds exception context, SQL bindings with emails and names, and, while mail is `log`, whole emails with claim codes and signed invitation URLs | `server-logs.yml:33-39`; private file |
| S-03 | **High** | The control room sends no security headers: no CSP, HSTS, X-Frame-Options or nosniff. Authenticated control actions can be framed (clickjacking). No header middleware exists in the repo, and the R-22 fleet rollout did not cover Central | `curl -I`; `bootstrap/app.php`; `public/.htaccess` |
| S-04 | Medium | Changing a Mines or Memory connection's `base_url` keeps the stored bearer token, so the next sync or test sends it to the new host. The URL is free-form with no host allow-list or private-range block, and parts of the response come back to the admin (SSRF). The test routes are unthrottled | `MinesConnectionController.php:29,38-62`; `MemoryConnectionController.php:15,21-26`; private file |
| S-05 | Medium | No re-authentication or typed confirmation on control-plane actions: connection and token changes, room delete (cascades through 22+ tables, one audit row), member assignment, thresholds | `ControlRoomController.php:115-121` |
| S-06 | Medium | InfoDot "viewer" maps to Manager, which sees every room and the whole team's audit log with IPs, can export CSVs and can resolve conflicts (a write) | `SyncTeamsFromInfoDot.php:178-185`; `OperationalExceptionPolicy.php` |
| S-07 | Medium | Agents have no policy: any member can rewrite a shared agent's system prompt, delete knowledge or set any model string. Agent chat has no rate limit while spending the org's AI key. Knowledge ids are validated without a team filter | `AgentController.php:60-131`; `AgentKnowledgeController.php:38-92`; private file |
| S-08 | Medium | Audit trail gaps: team membership, role changes, invitations, room member assignment, agent changes, sign-ins and permission denials are not recorded (`login` and `permission_denied` exist as actions but are never written). Append-only holds only for model instances; query-level deletes work; there is no hash chain. `nullOnDelete` on team leaves orphaned rows nobody can read | `AuditEntry.php`; `create_audit_log_table.php:21-22` |
| S-09 | Medium | Blast radius: one shared host account and crontab for every Dot app. Code execution in Central, or a leaked deploy key, reaches every other app's `.env`, database and cron. Central holds the InfoDot service secret, the AI key, Mines tokens that can acknowledge and resolve alerts in Dot.Mines, and the Memory tokens | `deploy.yml:73,120-131` (**Owner**: infrastructure) |
| S-10 | Low | Mines webhook: the de-duplication id comes from an unsigned header; no throttle; status codes reveal which connection ids exist; a malformed date gives a 500 | `MinesWebhookController.php:48-68`; private file |
| S-11 | Low | `/auth/ecosystem` (CSRF-exempt) is unthrottled; the claim-code resend allows about 30 guesses a minute | `routes/web.php:38`; `ClaimService.php:110-119,178` |
| S-12 | Low | A manual alert notifies every team user, not only the room's members, so alert titles cross rooms | `AlertController.php:51` |
| S-13 | Low | `set-guardian-token.yml` passes the token on the remote command line and leaves `.env` at umask permissions | `set-guardian-token.yml:61-63` |
| S-14 | Low | `session.encrypt` false; `.env.example` ships `APP_DEBUG=true` (bootstrap forces production values, so live is unaffected) | `config/session.php:50`; `.env.example:4` |
| D-01 | Medium | SSO users cannot delete their own account (the dialog needs a password they never set), and there is no operator erasure command | Jetstream `accountDeletion` |
| D-02 | Medium | No retention on `audit_log` (IPs), notifications, conversations or operator records. The privacy policy does not cover operator (employee) data such as employee number and tag id, does not name the Dot.Mines or Dot.Memory transfers, and does not disclose the AI transfer abroad (POPIA s72) | `resources/markdown/policy.md:29`; `routes/console.php` |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | **High** | Memory outbox rows can be stranded. The per-team flush drops overlapping dispatches (`dontRelease()`), backed-off rows are retried only by the paused backstop, and the overlap lock has no expiry, so a killed worker stops that team's flush for good | `FlushMemoryOutbox.php:31,60-65`; `MemoryRecorder.php:45` |
| F-02 | **High** (latent while sync is paused) | `SyncMinesConnection` and `RefreshEngineHours` have `timeout=600` against the queue's `retry_after=90`, with a unique lock and no `uniqueFor`. A long sync is re-reserved by the next worker and fails, the lock is released and syncs overlap; a killed worker leaves a lock that never expires | `SyncMinesConnection.php:21-23`; `config/queue.php:43` |
| F-03 | Medium | Multi-step line-up actions are not atomic: edit face then place loaders, add face with loaders, copy from previous (check outside any lock, duplicates on a concurrent copy), and `confirm()` version read-modify-write | `Lineup.php:118-132`; `LineupService.php:281-300,1236-1272,1359-1371` |
| F-04 | Medium | A failed webhook apply returns 200 `{"status":"failed"}`, so Dot.Mines never redelivers, and the reconciling sync is paused; a concurrent duplicate gives a 500 | `MinesWebhookController.php:48-68` |
| F-05 | Low | Outbox de-duplication is check-then-insert without a unique `(team_id, event_id)` index | `MemoryRecorder.php:36-41` |
| F-06 | Low | `NotificationBell` binds the `notifications-refresh` event to "mark all read": a future refresh would silently clear unread alerts | `NotificationBell.php:43-44` |
| F-07 | Low | Default agent model id `claude-sonnet-4-6` hard-coded in three places | `config/services.php:40`; `AgentController.php:80,126` |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-01 | Medium | Every signed-in page has the title "Dot.Central" (WCAG 2.4.2) | `layouts/app.blade.php:7` |
| U-02 | Low | Fleet-board filter buttons show the selection by colour only (needs `aria-pressed`, as overview and line-up already do) | `fleet-board.blade.php:10-12` |
| U-03 | Medium | Live boards have no polite `aria-live` summary, so count changes after a poll are not announced | `fleet-board.blade.php`; `overview.blade.php` |
| U-04 | Low | Theme icon lacks `aria-hidden` | `layouts/app.blade.php:151` |
| A-01 | Medium | No accessibility check in CI and no recorded axe sweep, keyboard walk or screen-reader pass | `ci.yml` |

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** | Production mail is very probably `log` with sender `hello@example.com`: SSO claim codes (needed to link an existing account) and team invitations reach nobody, and go into `laravel.log` (feeds S-02). No deploy preflight warns | `bootstrap.yml:102`; `config/mail.php:114`; `CentralProvisioner.php:66` (**Owner**: confirm, approve copying InfoDot's `MAIL_*`) |
| E-02 | **High** | Alerts reach people only through the in-app bell (`database` channel). Mines-synced and system alerts, including the critical "Dot.Mines credential rejected", and escalations notify nobody. For a control room this means a critical event can go unseen | `AlertRaisedNotification.php:22`; `MinesSynchroniser.php:676`; `AlertWorkflow.php:38-43` |
| E-03 | Medium | The bell has no poll, so the unread count only changes on navigation | `NotificationBell.php` |
| E-04 | Low | No communication preferences (per-user choice of channel for alert severities) | none |
| E-05 | Medium | DMARC `p=none` with no `rua`; SPF softfail | `dig` (**Owner**: DNS) |

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | Medium | Fleet board: about four queries per machine every 15 s (`downAt` and stoppages per unit); about 400 per poll per tab at 100 machines, on SQLite | `LineupService.php:176-230`; `ShiftDerivation.php:145-146`; `FleetBoard.php:55` |
| P-02 | Medium | The fleet board polls without `.visible`, so background tabs keep costing a PHP request every 15 s on a host that hit 100% CPU on 2026-11-27 | `fleet-board.blade.php:2` |
| P-03 | Medium | Overview loads every open exception and alert with eager loads on each 30 s poll, then shows 8 and 6 | `Overview.php:85-88,138,143` |
| P-04 | Medium | No retention on status events, metrics, hour readings, sync runs, webhook deliveries (full payloads), audit, notifications or agent usage logs | migrations |
| P-05 | Medium | SQLite `transaction_mode` hard-coded `DEFERRED`, no busy timeout or WAL set in config. Line-up code works around it with write-first locks; any other read-then-write transaction can hit "database is locked" | `config/database.php:44` |
| P-06 | Low | Agent chat resends the full, unbounded conversation every turn | `AgentChatService.php:62-73` |
| M-01 | Medium | No response-time or concurrency figure for production (SQLite) | none |

### Code quality
| ID | Sev | Finding |
| --- | --- | --- |
| Q-01 | Medium | `LineupService.php` is 1,700 lines (pool, faces, splits, corrections, operators, checks, linking); `MinesSynchroniser.php` 748; `Livewire/Lineup.php` 499 |
| Q-02 | Low | PHPStan baseline of 45 entries (52 errors), mostly `property.notFound` and `argument.type` |
| Q-03 | Low | Dead root files: `index.html` ("Coming Soon"), `styles.css`, `wiki.md`, `dot.logos5.png`, `brand/assessment/` (denied over HTTP, referenced by nothing) |
| Q-04 | Low | `15-lineup-corrections-design.md:65` says the service uses no transaction (it now uses nine); the `routes/console.php` comment calls the Memory flush a running backstop; `.env.example` is pgsql, production is SQLite; `08-deployment-and-recovery.md` §4 promises "nightly dump plus WAL/point-in-time" with no restore procedure |
| Q-05 | Low | Untested: the `RefreshEngineHours` job, `ExceptionLedger`, the `memory:report-incidents` and `rules:evaluate` commands, `copyFromPrevious` concurrency, and essential-cron behaviour for notification jobs |

### Operations and CI
| ID | Sev | Finding | Owner |
| --- | --- | --- | --- |
| O-01 | **High** | The essential list is empty (`config/dot_cron.php:19`), so only the two heartbeats run. Paused since 2026-11-27: stale-session alerts (which notify), time-based rules (unacknowledged alerts, overrun shifts), Mines sync and engine hours, the Memory flush, prune and incident reports, and the app's nightly backup. `/up/scheduler` only checks the heartbeats, so the watchdog stays green. `EssentialCronTest` cannot catch an empty list | decide the exceptions |
| O-02 | **High** | No backup before migrations, on an app that auto-deploys on merge: `deploy.yml` goes from `artisan down` to `git reset --hard` and `migrate --force`. Shifts, line-ups and the audit log cannot be rebuilt from Dot.Mines. No restore procedure is written down | |
| O-03 | Medium | Deploy runs the tip of `main` (`git reset --hard origin/main`), not the SHA CI tested; with `strict: false` the merged result is never tested before it ships | |
| O-04 | Medium | `/up` is Laravel's default and touches no database, cache or queue, so a broken SQLite file or failed migration still passes the deploy check | |
| O-05 | Medium | No Dependabot; `composer audit` and `npm audit` do not block; no workflow declares `permissions:`; actions pinned by tag | |
| O-06 | Low | No `security.txt` and no root `SECURITY.md` | |
| O-07 | Low | No automatic rollback; no restore drill recorded | |

## 4. Verified sound (positive evidence)

**Access control and tenancy**
- Signed-in routes sit behind `auth:sanctum`, session, `verified` and the company entitlement check (`routes/web.php:64-71`); Livewire updates carry the entitlement middleware (`AppServiceProvider`).
- Global scopes `HasTeamScope`, `HasControlRoomTeamScope`, `HasUserScope`. Every mutating controller authorises through a policy; `ControlRoomPolicy` re-checks room access and role.
- Child ids are cross-checked against the room (`ControlRoomAdminController.php:50,74,98,108`, `EquipmentController.php:39`); `Rule::exists(...)->where('control_room_id')` and `Rule::in($teamUserIds)` on assignment.
- Line-up: `#[Locked]` state, every action through `run()` → `editable()`; `place()` refuses units from another room (`LineupService.php:618`).
- Settings and equipment-role changes require a reason and are audited.

**Integrations and secrets**
- Mines and Memory tokens and the webhook secret use `encrypted` casts, are `$hidden` and are redacted in audit entries and logs.
- Mines webhook: HMAC-SHA256 over timestamp and body, ±300 s window, `hash_equals`, fails closed without a secret.
- Guardian endpoint: bearer token with `hash_equals`, 503 when unset.
- Outbound clients disable redirects and set timeouts.

**SSO**
- RS256 only with iss, aud, exp, iat, nonce and azp checks; PKCE S256; single-use state; back-channel logout with single-use `jti`; claim attempts counted before comparison; local credential POSTs blocked while SSO is on. Verified live: every local auth door redirects to `/sso/login`.

**Data integrity**
- Face numbering under a write lock, a unique `(shift_id, seq)` index and a single retry. Lock ordering (machines by id, then the face) in every line-up transaction. Unique constraints back every upsert. The sync cursor advances only after the delta is applied.

**Output and input**
- No unsafe `{!! !!}` with user data. Search binds its parameters and strips wildcards. Knowledge uploads: 5 MB, txt/md/pdf, text extracted, nothing stored.

**Operations**
- Required CI gate (tests, Pint, PHPStan) under branch protection with `enforce_admins`. Deploy only after green CI on `main` or a typed manual confirmation, in a concurrency group, over SSH with pinned host keys. Crontab writes locked, read back and restored on mismatch. Scheduler watchdog retries three times. Branded 403/404/419/429/500/503 pages. Exposure probes return 403.

**Accessibility base**
- Skip link, `<main>` and labelled `<nav>`, global `:focus-visible`, reduced motion honoured, `alt` on every image, keyboard-operable line-up, theme applied before first paint.

## 5. Remediation plan

One PR per phase, each merged only on green CI **and the owner's go-ahead**, because merging deploys. Before every merge:
- InfoDot `backups.yml` for this app: mode=run, then mode=verify;
- no other Dot deploy running at the same time.

Phases run in the brief's priority order. EA-2 comes before any other code merge because it adds the pre-migration backup to the deploy. Design work in EA-5 stays within the control-room direction, goes through the installed design skills and ends with the Impeccable check.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1 Public log leak and headers** (small, first) | Replace the log tail in `server-logs.yml` with counts by level and redacted messages (or an expiring artifact). Security header middleware: nonce CSP, `frame-ancestors 'none'`, HSTS, X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy, tested and checked live. `security.txt` and `SECURITY.md` | S-02, S-03, O-06 |
| **EA-2 Deploy and data safety** | Consistent SQLite backup inside maintenance mode before `migrate` (`VACUUM INTO`, then `PRAGMA integrity_check`), with a written restore procedure and one restore test. Pin the deploy to the CI-tested SHA. `/up` that queries the database and checks the cache. SQLite WAL, `busy_timeout` and `IMMEDIATE` transactions with a concurrency test (and a check that nothing new holds a write lock across slow work, the Dot.Design lesson). Essential list: add `central:scan-stale-sessions` and `rules:evaluate`, plus any exceptions the owner approves; make `/up/scheduler` and `dot:cron-status` report paused jobs; a test that fails on an empty list here. Fix the job timeouts against `retry_after`, add `uniqueFor` and lock expiry, let the Memory flush release instead of drop | O-01, O-02, O-03, O-04, O-07, P-05, F-01, F-02 |
| **EA-3 Access, integrations and audit** | Sync company memberships and roles from InfoDot on every SSO sign-in and detach companies no longer listed (regression tests for the offboarding path). Require the secret again when a connection URL changes; host allow-list and private-range block; throttle test routes. Typed confirmation (room name) and a full audit entry on room delete, connection and token changes, member and role changes. Agent policy (managers read-only), chat rate limit, team-filtered knowledge ids, model allow-list. Record membership, role, invitation, assignment, agent, sign-in and permission-denied events; protect audit rows from query deletes; keep rows readable after a team is removed. Review the viewer mapping with the owner. Webhook: sign the delivery id, throttle, uniform errors. Throttle `/auth/ecosystem` and the claim resend. Scope manual-alert notifications to room members | S-01, S-04 to S-08, S-10 to S-13, F-04 |
| **EA-4 Communication** | With the owner's go-ahead, copy InfoDot's `MAIL_*` and the fleet sender to the host through a mail-config workflow, as for Dot.Files and Dot.Design, then one controlled test send; deploy preflight fails on `log`. Alerts by mail for critical and escalated alerts (Mines, system and manual), to room supervisors and managers, queued, after commit, idempotent. Bell polls when visible and stops marking all read on refresh. Per-user alert preferences | E-01 to E-04, F-06 |
| **EA-5 Functional, performance, UX and accessibility** | Make the multi-step line-up actions atomic and lock `copyFromPrevious`. Fleet-board and overview query budgets (batch the per-unit lookups, aggregate counts, `.visible` polling) with pinned query-count tests. Retention for the growing tables (owner approves periods, recorded in the privacy record). Measure response times on SQLite and record them. Rendered pass at 1440, 768 and 390 px in both themes; per-page titles, `aria-pressed`, `aria-live` summaries; axe sweep and keyboard walk wired into CI | F-03, F-05, P-01 to P-04, P-06, M-01, U-01 to U-04, A-01 |
| **EA-6 Privacy, quality and CI** | SSO-safe self-deletion (typed confirmation) and a `central:erase-user` operator command. Privacy policy update for the owner's approval (operator data, Mines and Memory transfers, the AI provider abroad, retention). Dependabot, blocking `composer audit` and `npm audit`, `permissions:` blocks. Split `LineupService` where it pays off, cut the PHPStan baseline, remove dead root files, reconcile the docs and `.env.example`, add the missing tests, update the default model id | D-01, D-02, Q-01 to Q-05, O-05, S-14, F-07 |
| **EA-7 Independent re-score** | Three fresh reviewers who did not do the work, on the merged result, checking also that no fix introduced a new problem. Fix what they find. Final report `docs/programme/EA_FINAL_REPORT.md` with the Phase 12 scorecard and Phase 13 deliverables | all |

## 6. Owner items (not done here)

| Item | Exact action |
| --- | --- |
| Merge and deploy | Every EA merge deploys. Give the go-ahead per phase; each is preceded by `backups.yml` run + verify |
| Mail | Confirm the host mailer (`php artisan about --only=drivers`), then approve copying InfoDot's `MAIL_*` and `MAIL_FROM_ADDRESS=no-reply@infodot.co.za` into Central's host `.env`, and one test send to an address you name |
| Cron exceptions | Decide which paused jobs run as exceptions to the essential-only order. Proposed: `central:scan-stale-sessions` and `rules:evaluate` (they raise and send alerts). Your call: `mines:sync`, `mines:refresh-hours`, `memory:flush`, `memory:report-incidents`, `central:backup-database` |
| Backups | Confirm the nightly `backups.yml` line covers Central (`mode=inventory`), and decide on an off-host copy |
| Viewer role | Confirm what an InfoDot "viewer" should be able to do in Central (S-06) |
| Retention | Approve retention periods for audit, events, metrics, notifications and conversations |
| Privacy policy | Approve the updated wording (EA-6 drafts it) |
| DMARC | Move `_dmarc.infodot.co.za` from `p=none` to `p=quarantine` with a `rua` address once mail is confirmed; tighten SPF to `-all` |
| Shared host | Longer term: a separate system user per app, so one app's compromise does not reach the others (S-09) |
| Repository visibility | Optional: make the repo private (closes S-02 at the source) |
| Branch protection | Your call; not changed (consider `strict: true`) |
| Screen reader | A manual VoiceOver or NVDA pass by a person |
