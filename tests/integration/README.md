# Integration test plan

These checks must run only against a disposable Nextcloud test instance with synthetic users and data. Do not run them against a production installation.

## Target environment

- Nextcloud 35.0.4 or newer
- PHP version supported by the selected Nextcloud release (the project test environment used PHP 8.5)
- PostgreSQL or MariaDB supported by Nextcloud
- Redis configured as the Nextcloud locking/cache backend
- Work Tracker 1.0.18 installed from the branch under test (upgrade fixture starts at 1.0.17)

## Pre-flight

1. Confirm the Docker container is the intended test instance.
2. Run php occ status and confirm maintenance mode is disabled and no database upgrade is pending.
3. Run the standalone Nextcloud App Code Checker against the app directory if the tool is installed. It is not an OCC command in Nextcloud 35.
4. Run php occ app:list and confirm Work Tracker is enabled.
5. Run the read-only scripts/diagnose.sh and retain the output with environment-specific values redacted before sharing.

## Functional and data-integrity scenarios

Use two synthetic Nextcloud users, Alice and Bob.

- Alice creates a private project; Bob cannot see it or book time against it.
- Alice shares a project with Bob; Bob can use it but cannot edit or archive it.
- Alice revokes Bob's share; subsequent project operations by Bob are denied, while historical time entries remain readable by their owner.
- Submitting an invalid share recipient leaves all existing shares unchanged.
- Create, update and delete work, pause and project intervals; verify only Alice's rows and summaries change.
- A pause cannot overlap a project-time interval, including when either interval crosses local midnight.
- Work, pause and project transitions leave at most one open interval of each relevant type.
- Run simultaneous start-work requests for one user; exactly one succeeds. Repeat for pause and project transitions.
- Edit a booking while another request attempts a conflicting change; verify the user lock serializes the operations and the final rows do not overlap.
- Test intervals that touch at an endpoint; adjacent intervals must not be treated as overlapping.
- Test a cross-midnight interval and the Europe/Berlin spring and autumn daylight-saving transitions.
- Test minute normalization where raw timestamps differ by seconds but normalize to the same minute; the invalid zero-duration interval must be rejected.
- Verify 15-minute rounding at 7:29 and 7:30, per-pause rounding, per-project/day rounding and exact totals.
- Delete an open interval and verify every affected daily and project-day summary is rebuilt.
- Force a summary write failure in the test database and verify the corresponding entry mutation is rolled back.
- Open the CSV export in Excel/LibreOffice using synthetic project names beginning with =, +, -, @, tab and whitespace; values must remain text.
- Open the XLSX export and verify project names are inline strings, file contents are valid, and no temporary files remain after success or simulated failure.
- Test exports at the maximum supported date range and verify larger/invalid ranges return HTTP 400.
- Verify desktop/mobile layout, keyboard focus, light theme, dark theme and Nextcloud content scrolling.

## Upgrade and preservation

1. Install the previous published version on a disposable instance and create synthetic work, pause, project, share and summary rows.
2. Back up the database and app code separately.
3. Upgrade to the branch version.
4. Confirm all seven tables, existing IDs, sequence values, shares, project references, configuration and historical summaries are preserved.
5. Re-run the functional scenarios and export tests.

## Evidence

Record the Nextcloud/PHP/database/Redis versions, exact branch commit, standalone App Code Checker output (if available), PHPUnit output, and results for each scenario. CI success alone is not evidence that these integration scenarios passed.

## Automated CI coverage

The CI workflow creates its own isolated Nextcloud, PostgreSQL and Redis containers and synthetic accounts. It exposes Nextcloud only on a dynamically assigned loopback port. The fresh fixture runs authenticated and anonymous application requests through a local OWASP ZAP passive proxy; the upgrade fixture starts at the known 1.0.17 commit and inserts a synthetic historical interval before upgrading.

The API script checks project permissions, global admin boundaries, CSRF, account data isolation, overlaps, unchanged edits, minute precision, revoked-share historical corrections, CSV/XLSX, live transitions and concurrent start. Chromium checks native settings and DOM text escaping and captures light/dark/mobile screenshots. The workflow enables Nextcloud's app code checker before app activation. CI additionally exercises app disable/re-enable, a synthetic deleted/recreated UID, and removal with `--keep-data` followed by reinstall. Recovery from database backups and account deletion while disabled remain manual gates. No scan is launched against an externally provided server.
