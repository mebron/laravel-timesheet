# Instructions for Codex
Package: `mebron/laravel-timesheet`; namespace `Mebron\Timesheet`.
Read docs/PRD.md, ARCHITECTURE.md, DATABASE.md, DECISIONS.md, SECURITY.md, QUALITY_GATE.md, TASKS.md and PROGRESS.md before implementation. Requirements take precedence over convenience; resolve contradictions explicitly. Never silently expand scope.

## Workflow
- Inspect repository and git status; preserve unrelated user changes. Never reset, force push or overwrite untracked work.
- Select earliest unblocked task whose dependencies are complete. Implement smallest complete vertical slice; add tests covering failure cases.
- Use Laravel conventions, typed PHP, dependency injection where useful, Eloquent and policies. Keep domain code independent of Filament. Avoid generic repository layers and premature abstractions.
- Verify actual package APIs and dependency constraints from installed versions or official documentation. Never fabricate commands, test results or compatibility.
- Run targeted tests, Pint and relevant static checks. Run complete suite at phase boundaries and release; widen testing for shared logic/security changes. Record commands and results in PROGRESS.md.
- Mark task complete only when acceptance criteria pass. Commit scoped changes locally if authorized by loop prompt; do not push, publish, deploy or manipulate production databases without explicit authorization.
- Continue without asking after each task. On a genuine blocker, record evidence and continue independent tasks; stop before dependent work. Stop for destructive changes, credentials, legal/license decisions or material scope changes.
- Do not weaken tests to make them pass; do not disable security or leave placeholder implementations. Never expose secrets or use real client records in tests.
- All UI text translatable; accessible, responsive, clean Filament-native UI. All time calculations server authoritative.
