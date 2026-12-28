# Work Tracker — security and store readiness audit

**Baseline:** main at 7e174cd12db0be3aa5088f0e5ff313a08ab33bf9 (1.0.17; PR #20). **Candidate:** 1.0.18.
**Scope:** appinfo, controllers, PHP services, migrations and jobs, JS and CSS, templates, database access, repository scripts, dependencies and workflow. Static/manual review plus automated tests targeted at disposable Nextcloud 35/PostgreSQL/Redis. No production access, no private data, no store publication.

## Inventory and priority

- Baseline already includes session-based ownership, bound query parameters, per-user locking, transactional interval operations, raw CSV/XLSX downloads, basic unit tests and a database activation smoke test.
- No open issues or pull requests and no published GitHub releases at the baseline inspection. The previous CI smoke test did not exercise HTTP endpoints.
- Priority 1: fix server-side authorization and data integrity gaps, privacy lifecycle, minute precision and compatible public APIs.
- Priority 2: native settings, global projects, schema-valid Store metadata and public documentation.
- Priority 3: expand CI with authenticated API, browser, static, dependency and passive dynamic scans; separately verify the operator's test instance and Store packaging.

## Findings and remediation

Severity is based on the app's confidentiality (C), integrity (I) and availability (A); it is not a scanner CVSS score. The result column reports code changes and intended evidence, not an assertion that tests have passed.

| ID / severity | Finding, path and scenario | CIA / impact | Remediation and evidence |
|---|---|---|---|
| WT-01 High | Account lifecycle and time/project tables: stale records associated with deleted/recreated accounts require an explicit retention policy. | C/I: account isolation on lifecycle | Non-destructive retirement marker on UserDeletedEvent; app middleware refuses access for a marked UID. Records remain intact. Residual: events missed while disabled or before deployment; explicit retention/anonymization policy still required before Store publication. Avoid UID reuse until operator review. |
| WT-02 Medium | Project settings, ProjectService and TimeTrackingService: no global-project boundary or native administration; global metadata must be protected by server-side authorization. | I/C: project integrity | Immutable scope, server-side admin check for global creation/change/archive and owner checks for personal projects; API tests including admin attempting private mutation. |
| WT-03 Medium | EntryService: historical seconds could cause false overlaps and a revoked share could prevent corrections to the user's own historical entry. | I/A: legitimate corrections blocked | Minute comparison and display, exclude current row, maintain unchanged historical project IDs, full cross-type conflict dates. No destructive historical rewrite. API tests. |
| WT-04 Medium | EntryService/ApiController: large or malformed time ranges could increase memory and recalculation work; invalid timestamps could produce implausible intervals. | A/I | Validate scalar export bounds and manual timestamps, limit responses to 50,000 rows, individual intervals to 366 days. Long recalculations still require monitoring. |
| WT-05 Medium | ApiController, main.js: error context could include a user ID, entry ID, database exceptions or raw unexpected HTML. | C: excessive disclosure | Generic errors, exception class only for affected catches, no HTML response snippets in client. Core server diagnostics are outside app control. |
| WT-06 Medium | ExportService/RawResponse: XML-invalid text could damage spreadsheet files; private download caching not explicitly disabled. | C/A | XML substitution/escaping, private no-store and nosniff; raw download regression tests. Prior CSV formula protection and XLSX inline strings retained. |
| WT-07 Medium | Background job: old constructor did not pass required ITimeFactory to Nextcloud Job; concurrent workers could be wasteful. | I/A: stale daily summaries | Use the NC35 public constructor and disallow parallel job execution. Static analysis and runtime checks; long-running cross-day aggregate refresh remains a follow-up scenario. |
| WT-08 Low | ProjectService: duplicate owner rows when multiple shares exist, incomplete scalar validation and archive represented as validity ending today. | I/A | DISTINCT project list, bound/validated fields and share count, explicit archive state with non-destructive migration. |
| WT-09 Medium | Installer: no dry run, downgrade guard or final version verification, potential maintenance state interference. | I/A: deployment errors | Inspect target status, version checks, dry run and protected code backups. DB backups remain independent and required. Do not execute against production automatically. |
| WT-10 Informational | App metadata and test workflow lacked Store XSD validation and real API security coverage. | Quality / assurance | Correct SPDX license, extension dependencies, schema ordering and required NC maximum, public settings registration; add PHPStan, Semgrep, Composer audit, dep-scan, app-code-checker enablement, multi-user tests and ZAP passive scans. |
| WT-12 Medium | NC35 controller middleware: obsolete NoAdminRequired annotations resulted in legitimate normal-user API requests being denied. | A: app unusable for ordinary users | Replace legacy annotations with supported NC35 PHP attributes; preserve CSRF for mutations. Discovered by real multi-user API testing. |
| WT-11 Low | Time precision in legacy stored values and second-level UI display. | I: reporting consistency | Minute precision for new/edited booking values and UI/calculation; legacy raw values remain intact. Daily summary caches are rebuilt when affected; export rows still report per-booking rounding, not daily rounding. |

## Manual OWASP review

- SQL injection: all application query values use named parameters; dynamically selected table names are from fixed internal allowlists. No arbitrary SQL is exposed via app routes. The optional diagnostic script's SQL is fixed and local.
- XSS: project names, descriptions, errors and other variable data are assigned with DOM textContent or escaped PHP template output. No user-controlled href, inline JS or innerHTML sink found. CSV formula injection and XML injection handled separately; regression tests exercise malicious-looking synthetic labels.
- Authentication, CSRF, IDOR, privilege escalation: all routes require a Nextcloud session; only read-only exports and landing page skip CSRF, mutations keep standard middleware. Entry queries derive identity from IUserSession. Global privileges use IGroupManager and cannot be selected by a normal user.
- SSRF, unsafe deserialization, path traversal and command injection: no app endpoint fetches external URLs, deserializes untrusted objects, runs shell commands or accepts a filesystem path. Installer/diagnostics are opt-in operator scripts, not runtime web routes. XLSX uses a local temporary file, fixed archive member names, and finally cleanup.
- Concurrent writes: shared user lock plus DB transaction for time updates. Concurrent project permission revocation and booking have a narrow ordering window; app authorization applies when the request checks permission. Locking requires a functioning backend. Simultaneous same-user start is covered by the API test.
- Privacy: no production service URLs, credentials or fixed user IDs in runtime code. Test credentials and fixture IDs are restricted to disposable integration environment. Support links are user-initiated external navigation. Non-destructive retirement marker prevents access through reused UIDs when the deletion event is received. Data retention on account deletion remains an open release gate.

## Test evidence and release gates

The workflow results are recorded per commit in GitHub Actions. CI includes PHP 8.3/8.5 lint and PHPUnit; Composer audit; PHPStan using public Nextcloud 35 stubs; Semgrep PHP/JS; OWASP dep-scan; fresh install and upgrade fixture (1.0.17); Nextcloud code-checker configuration; real user/admin HTTP authorization/CSRF, time mutations, exports, native settings DOM checks and passive ZAP traffic from authenticated and unauthenticated API requests. No npm dependencies are shipped; npm audit is not applicable.

ZAP is passive and runs only against an ephemeral loopback test server. Its output needs alert triage (including possible Nextcloud core, HTTP-only fixture and scanner false positives). It does not replace active authenticated penetration testing. No active scan against a real deployment has been run. Browser screenshots are synthetic and are to be visually reviewed before publication; CSS and layout tests do not establish full accessibility.

**Before Store publication:** agree account retention policy and verify WT-01 including accounts deleted while the app was disabled, review the current CI run and dependency/ZAP artifacts, obtain a manual authenticated security and theme/accessibility check on the owner's separated test installation, verify full uninstall/reinstall and migration/backup recovery including real-like data volume, test additional supported DBs if advertised, approve screenshot and listing, generate a clean signed package, and obtain owner approval. No certificate, release tag or Store submission has been created. There is no claim of complete security.
