# Enterprise readiness audit: final report (Dot.Central)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).

This repository is public. Exploit detail is kept in the owner's private audit folder, and this report describes findings at the level of what was
wrong and what was done.

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0) | **5.8 / 10**, no Critical, 9 High |
| Independent re-score (EA-7, `57416b3`) | **7.1 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-8 PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |

No Critical is open. The reviewers' attacks on cross-team and role access, the Dot.Mines webhook (replays, stale timestamps, wrong secrets), the
integration address rule, the append-only audit log, the enforced CSP and the login throttle all held; both dependency audits are clean. They found
two High security gaps (a person with no current team could use another company's AI agents, and the local owner of an InfoDot company could delete
the whole company), both fixed in EA-8.

**Why the target is not reached.**

1. **Backups (O-1, O-2).** The nightly database backup is paused by the default cron scope. The only copies are the pre-deploy restore points and the
   InfoDot archive, on the same host; there is no off-host copy and no restore drill.
2. **Performance (6.2, the weakest area).** Per-machine queries remain on the shift pages, the dashboard and the sync (P-2, P-6, P-7): the dashboard runs
   about 1,500 queries at 250 machines. EA-8 fixed the worst (a missing index, an audit write storm), not the structure.
3. **Retention is built but off (O-4).** `central:prune` waits for the owner's approval of the periods, and status events, alerts, exceptions and the audit
   log are not covered yet.
4. **Code size (C-1 to C-4).** A 1,757-line `LineupService`, a PHPStan baseline, no `strict_types`, a large inline-style surface.
5. **Fail-open entitlement and membership checks (S-5)** are a deliberate availability choice that needs the owner's decision.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #181 | Baseline 5.8, findings register, plan |
| EA-1 log leak and headers | #182 | Redacted server-logs, security headers, security.txt |
| EA-2 deploy safety | #183 | Deploy pinned to the tested commit, pre-deploy restore point, deep `/up`, IMMEDIATE transactions, essential cron list |
| EA-3 access, integrations, audit | #184 | Offboarding follows InfoDot, address allow-list, agent policy, append-only audit, webhook replay and retry |
| EA-4 communication | #185 | Alerts by email, per-person setting, bell polling, mail-config workflow |
| EA-5 functional, performance, UX, accessibility | #186 | Atomic line-up actions, batched down state, titles, aria, axe as a CI gate, retention command, measured response times |
| EA-6 privacy, quality, CI | #188 | SSO-safe account deletion, erase command, Dependabot, blocking audits, dead files removed |
| EA-7 independent re-score | n/a | Three fresh reviewers on `57416b3` |
| EA-8 fixes from the re-score | this PR | See section 4 |

## 3. Final scorecard

Scores are the independent reviewers' scores on `57416b3`. The EA-8 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **7.3** | Security and operations | Cross-team, role and webhook attacks held; deducted for agent access with no team, company deletion by its local owner, IP addresses left after erasure, no AI spend cap, fail-open membership checks |
| Functional correctness | 15% | **7.3** | Functional | Parallel line-up writers made no double allocation; a locally resolved Dot.Mines alert reopened at the next sync, maintenance alerts were auto-cleared, shifts could open for any date |
| UX/UI quality | 15% | **7.6** | UX and code | A consistent control-room language; a room page that looks like another design family, weak error pages, no stale indicator on polled pages |
| Accessibility | 10% | **7.4** | UX and code | axe clean on most pages; account-button name, fleet badge and other contrast failures, legal pages without h1 or main |
| Email and notifications | 10% | **7.0** | Functional | Per-person setting and recipient scoping worked; escalation had no cooldown, nobody was told of assignments, reopen was silent |
| Performance and scalability | 10% | **6.2** | Functional | The line-up page is fine (82 queries); a missing index and about 1,500 queries on the dashboard, 125,000 audit rows a day from the rule engine |
| Code quality and architecture | 10% | **7.3** | UX and code | Pint and PHPStan pass, 946 tests; a 1,757-line class, a 259-line baseline, no `strict_types`, 521 inline styles |
| Infrastructure and operations | 10% | **6.6** | Security and operations | Pinned, backed-up deploys; nightly backup paused, same-host copies, no automated rollback, retention off |
| **Weighted total** | 100% | **7.1** | | 5.8 at baseline |

## 4. Findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| S-1 | High | With no current team (what offboarding sets) the team scope switched off, so another company's agents could be listed and chatted with | **Fixed**: the scopes return nothing for a signed-in person with no team; the chat routes and component authorize the agent on every message and require it to be active. Test added |
| S-2 | High | The local owner of an InfoDot company could delete the whole team and its control rooms from Jetstream | **Fixed**: a team that is InfoDot-linked or holds control rooms is refused. Test added |
| S-3 | Medium | Erasing a person left their IP addresses on the audit lines | **Fixed**: the IP is nulled (the line stays with the company). Test added |
| P-1, P-9 | High/Low | `production_records` had no `equipment_id` index and the per-machine query used `whereDate`, a full scan each time (dashboard 263 to 839 ms at 90,000 rows) | **Fixed**: a plain range on the column and an `(equipment_id, record_date)` index; indexes on `alert_events.alert_id` and `lineup_allocations.lineup_face_id`. Not re-measured at 250 machines |
| P-3 | High | Every `rules:evaluate` run wrote one append-only audit row per open exception just for `last_seen_at` (about 125,000 a day) | **Fixed**: a repeat sighting is a quiet column update. Test added |
| F-1 | High | A locally resolved Dot.Mines alert reopened silently at the next sync | **Fixed**: an alert a person resolved (it has `resolved_by`) stays resolved. Test added |
| F-2 | Medium | Webhook maintenance alerts were cleared by the next sync | **Fixed**: they are excluded from the clear. Test added |
| F-3 | Medium | The webhook `machine.offline` handler wrote no status event | **Fixed**. Test added |
| F-4 | Medium | Shifts could be opened for any date (2019 and 2031 both opened) | **Fixed**: today and three days either side, in the room's calendar. Test added |
| F-6 | Medium | Memory outbox rows that used up their attempts were dead for good | **Fixed**: `memory:requeue`. Test added |
| F-7 | Low | An alert could be assigned to someone who cannot see the room | **Fixed** |
| E-1 | Medium | Four escalation clicks sent four notices and four emails | **Fixed**: a ten-minute cooldown. Test added |
| E-2 | Medium | Nobody was told when an alert was assigned to them | **Fixed** for assignment (bell, and email by the person's own setting). Approvals awaiting decision, handovers and rule findings still notify nobody: **open** |
| A-2, A-3 | High/Med | Fleet badge, muted-text, danger-button and fade contrast failures | **Fixed**: lifted text tokens, a badge text token per tone, and stale machines marked by an edge instead of a fade. Re-swept with filled data (6 machines, 2 alerts) |
| A-4 to A-6 | Medium | Legal pages had no h1 or main; unlabeled room inputs; repeated Clear and Delete buttons | **Fixed**; legal pages also have their own titles |
| C-5 | Low | The axe sweep ran only against empty rooms | **Fixed**: the local pilot seed now adds machines and alerts |
| A-1 | High | The account button's name leaves out its visible initials | **Open, upstream**: a shared dot-ui file (a drift test blocks a local edit) |
| O-1, O-2, O-4 | High/Med | Nightly backup paused, same-host copies, retention off | **Owner**: cron scope, off-host copy, restore drill, retention periods |
| O-3 | Medium | No automated rollback; the health gate is the framework `/up` | Open |
| S-4, S-5 | Medium | No AI spend cap or prompt-length limit; InfoDot membership and entitlement checks fail open for 60 s | Open: S-5 is a deliberate availability choice, the owner's decision |
| P-2, P-4 to P-8 | High/Med | Per-machine queries on the dashboard, shift pages and sync; unbounded lists; authorization N+1; the fleet board re-sends 460 KB per refresh | Open: structural work |
| F-5, F-8 to F-11, E-3 to E-6, U-1 to U-7, A-5 to A-10, C-1 to C-4, C-6, C-7, S-6 to S-10, O-5, O-6 | Low/Med | Rule-engine side effects on a page view, repeat-action guards, notice wording, design consistency, error pages, class size, baseline, CSP, workflow pinning | Open |

## 5. Regression check

The scope change fails closed only for a signed-in person with no team; console and queue work has no signed-in user and is unaffected. The
production range query returns the same rows as the date comparison for dates stored with or without a time. The ledger change skips a model save
only when nothing but `last_seen_at` changed. The shift date guard is relative to the room's own calendar. The full suite (964 tests, 7 skipped),
PHPStan (0 errors) and Pint pass, and the axe sweep passes locally with filled data. Not re-measured: the response-time gain at 250 machines.

## 6. What the owner needs to do

1. Decide the cron scope so the nightly backup runs; copy backups off the host and rehearse a restore.
2. Dispatch Mail Config `status`, then `copy` (changes the host `.env`), then `test` (needs the `MAIL_TEST_TO` secret) so alert email reaches inboxes.
3. Approve the retention periods (they match the draft policy), then set `RETENTION_ENABLED=true`.
4. Approve or change the draft privacy policy (PR #187; merging deploys it).
5. Decide the S-6 mapping of an InfoDot viewer to a Dot.Central role, and whether a failed InfoDot membership check should keep failing open.
6. Change the account menu in dot-ui to name its initials (A-1) and sync it; run a screen-reader pass on the fleet board and line-up.
