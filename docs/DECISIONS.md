# Decisions and assumptions (proposed engineering defaults)
| ID | Decision | Rationale / confirmation |
|---|---|---|
| D01 | Single organization, package-owned clients/projects/tasks | Future CRM adapters and multi-tenancy excluded; never claim tenant isolation |
| D02 | Laravel 13.x, Filament 5.x, Livewire 4.x, PHP >=8.4 within tested range | Verify actual Composer constraints; no unbounded future majors |
| D03 | Fixed timesheet_ table prefix | Avoid migration/table-name drift |
| D04 | Host user model configured; initial support integer IDs, configurable UUID/ULID only after tests | Confirm first host key type before migration; no user table created by package |
| D05 | UTC timer instants; configurable organization IANA timezone and Monday week start | Client to confirm timezone and week start; freeze after first entries unless migration planned |
| D06 | Split timers crossing local midnight into separate dated rows at finalization | Preserves daily reports; handle DST via UTC boundaries; note shared across segments |
| D07 | Manual duration entered HH:MM; store integer seconds; no automatic rounding | Display exact HH:MM:SS or clearly labeled rounded presentation; totals use raw seconds |
| D08 | Project and task assignment both required | Explicit authorization; manager visibility via assigned projects plus permission |
| D09 | Employee drafts editable; submitted/approved locked; returned editable; audited reopen | Client to confirm approval and self-approval rules; default prohibit self-approval |
| D10 | Reports default all finalized statuses, optional status filter | Consistent totals; client to confirm accounting preference |
| D11 | Internal is protected seeded client type, not magic name | Internal subtotal separated; still has projects/tasks |
| D12 | Private proprietary package; no public release | Owner must confirm license text and reuse rights under client contract |
| D13 | Overlap checks for timer intervals; manual entries have duration only | Cannot infer manual overlap; reject daily aggregate above actual local day length, flag long running timers |
| D14 | Single running or pending-finalization session per user | Simplifies concurrency; discard audited; no new timer until resolve |

D05/D06/D09/D10/D13 are not explicitly prescribed in source. Defaults are usable for development; confirm before production. If host constraints differ, record an ADR and adjust tests before migration. No credentials or production records in package.
