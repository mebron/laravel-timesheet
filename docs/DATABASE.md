# Database design
MySQL/MariaDB production; SQLite useful for unit tests but concurrency constraints must be verified on production engine. Use unsigned bigint PKs for package entities; host user references use configured matching type. Host user deletion must be restricted or explicitly handled; no cascade erasure of history. Avoid cross-connection FKs; v1 same connection. Timestamps UTC, work_date local DATE. All durations unsigned integer seconds.

| Table | Columns (in addition to id/timestamps unless noted) | Constraints / indexes |
|---|---|---|
| timesheet_clients | name, code, type external/internal, archived_at nullable | unique code; protected internal code |
| timesheet_projects | client_id, name, code, archived_at | FK restrict; unique(client_id,code) |
| timesheet_tasks | project_id, name, code, archived_at | FK restrict; unique(project_id,code) |
| timesheet_project_user | project_id,user_id, timestamps | composite unique; user_id index |
| timesheet_task_user | task_id,user_id,timestamps | composite unique; user_id index |
| timesheet_entries | user_id, task_id, work_date, started_at nullable, stopped_at nullable, duration_seconds, activity_note, entry_type, status, operation_id nullable, segment_no nullable, submitted_at, approved_by nullable, approved_at nullable, returned_reason nullable | FK restrict; unique(operation_id,segment_no); indexes (user_id,work_date), (task_id,work_date), (status,work_date), work_date |
| timesheet_timer_sessions | user_id, task_id, started_at, stopped_at nullable, state running/pending_note, operation_id | unique user_id and operation_id; FK restrict |
| timesheet_audit_events | actor_id nullable, subject_type, subject_id, event, reason nullable, metadata JSON, created_at | indexes subject_type/subject_id, actor_id/created_at; append only |
| timesheet_role_settings | singleton id, staff_role nullable, client_role nullable | role names interpreted in the Timesheet guard |
| timesheet_client_contacts | client_id, user_id | one optional contact per external client; restrictive foreign keys and user index |

## Invariants
- Task determines project and client; no redundant foreign keys on entry. Prevent reparenting any task/project once historical entries exist; also protect active sessions. Archive instead of delete. Historical labels may change when names edited; snapshots not in v1.
- Project and task membership required for entry creation; validate hierarchy, active records and actor scope server-side. Revoked assignment must not make active session impossible to discard; manager recovery audited.
- Manual entry timestamps null, timer entries have positive interval duration matching UTC difference; final entries require nonblank activity note. Status enum draft/submitted/approved/returned. Approved metadata consistent with status; audit preserves earlier approval after reopen.
- Serialize entry create/update and timer finalization for the same user by locking the host user row inside transaction; lock order user → session → entry rows, sorted IDs for bulk operations. Validate per-day totals under lock; reject duration above local day length; reject overlapping timer intervals. No future work dates by default. Manual entries cannot prove actual interval overlap.
- For midnight split, generate local midnight boundaries using timezone-aware date library and convert to UTC; segments sum exactly to original interval. Roll back all segments on failure.
- Foreign keys restrict deletions; pivot cleanup allowed when safe. Audit records contain no passwords/tokens and cannot be edited by ordinary application UI.

## Migration rules
Versioned forward migrations, no edit to released migrations. Explicit index names within engine limits. Verify fresh install, migrate twice, upgrade from previous tagged version, rollback in disposable DB. Seed internal record idempotently; never seed real employees or credentials. Do not run production migrations from Codex loop.
