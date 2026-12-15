# Product requirements
## Goal
One place for consulting staff to track time across client companies, projects and tasks. Management understands allocation of staff time. One employee per entry; multiple clients per day. The deliverable is a reusable Laravel package with a built-in, optional Filament plugin. The package core runs independently of Filament. Consuming applications own authentication, user management, branding and deployment. The workbench and Laravel fixtures serve package development and verification.

## Source requirements (original brief)
| ID | Requirement | Source page |
|---|---|---|
| R01 | Client company → project → task → time entry; employee ownership | 1 |
| R02 | Start/stop timer; select hierarchy, stop, add note and save; one active timer per employee | 2 |
| R03 | Manual date, hours, client/project/task and note; multiple entries per day | 2 |
| R04 | Shared daily/weekly timesheet with totals; staff login and assigned projects/tasks | 1,2,4 |
| R05 | Client hours and distinct staff; drill into projects, staff, tasks; internal work separately visible | 3 |
| R06 | Employee weekly/monthly hours, clients/projects/tasks and original dated activity entries | 3 |
| R07 | Project total hours, breakdown by task and employee | 4 |
| R08 | Dates/client/employee/project/task filters; weekly/monthly totals; Excel/PDF exports; identical totals across reports | 4 |
| R09 | Proposed manager review and locking of approved time | 4 |

## Actors
Employee records and views own time for assigned work. Manager reviews scoped entries and reports. Admin manages master data and permissions. Authentication and user lifecycle belong to host. Client contacts get a read-only portal limited to services of clients where they are the contact (D16).

## Experiences
Employee landing page: current timer, today/week totals, start/stop, manual entry modal, day/week navigation, grid rows per task with client/project labels, cell drill-down and entry edit when permitted. Multiple notes per cell remain distinct. Mobile fallback is a list. Stop opens note finalization; unfinished entries can be resumed for finalization but never counted as completed. No simulated timer state after refresh.
Management: summary widgets; one report page with grouping tabs Client / Employee / Project, date range and period buckets, hierarchy drill-down to individual entries, scoped filtered XLSX and PDF. Internal work separate from external client subtotal; grand total includes both. Distinct staff is not the sum of group counts.
Approvals (proposed in brief, adopted for v1): submit individual or bulk weekly entries, manager approves/returns, authorized reopen with reason, immutable approved records. Reports default to all finalized entries with explicit approval filter. No silent inclusion of running or unfinished entries.

## Non-goals
Standalone application development, a separate host repository, payroll, attendance, billing, GPS, screenshots, mobile app, external CRM adapters, SaaS tenancy, exact Odoo pivot replication. No WebSockets required.

## Success criteria
All R01–R09 delivered; browser reload preserves timer; parallel starts cannot both succeed; unauthorized direct requests fail; same scoped filters yield same seconds in all reports and exports; approved entries cannot be altered without audited reopen; fresh host can install via documented steps.
