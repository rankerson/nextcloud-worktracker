# Nextcloud Work Tracker

Track work hours, breaks and project time in Nextcloud. Work Tracker supports multiple users, personal and shared projects, global projects, a dashboard widget, corrections, daily reporting and CSV/XLSX exports.

## Requirements

- Nextcloud 35 (the major version currently targeted and covered by CI).
- A supported 64-bit PHP version (8.3–8.5 for Nextcloud 35), with zip and mbstring.
- A Nextcloud-supported database. PostgreSQL is the integration-test target; other databases have not been independently verified.
- Keep Nextcloud transactional file locking enabled; a shared locking backend such as Redis is recommended for multi-worker installations.
- No Composer vendor directory or npm build is required at runtime.

The Store's published XML schema requires a Nextcloud maximum version; the declared maximum is 35 because later major versions have not yet been verified. Reassess it with every Nextcloud release.

## Installation and updates

**App Store:** publication is pending. Once approved and published, open Nextcloud's Apps page, search for Work Tracker and select Download and enable. The current development version is not a signed Store release.

**Manual installation:** obtain the reviewed app package or source for the intended version. Extract the application into a configured writable app directory as `worktracker`; ensure the web server can read it. Enable it from Apps or run `occ app:enable worktracker` as the Nextcloud web-server user. For updates, back up the database and app code independently, replace only the app code, then run `occ upgrade` and verify the installed version. Do not copy development dependencies into a release package.

**Optional Docker installer:** run on the Docker host. Download and inspect the script before invoking it. Explicitly select the correct Nextcloud application container.

```bash
curl -fsSL https://raw.githubusercontent.com/rankerson/nextcloud-worktracker/main/scripts/install-update.sh -o install-update.sh
bash -n install-update.sh
NEXTCLOUD_CONTAINER=nextcloud-test bash install-update.sh --dry-run
NEXTCLOUD_CONTAINER=nextcloud-test bash install-update.sh
```

The installer supports AIO and ordinary Docker deployments using the standard image layout. `WORKTRACKER_BRANCH` defaults to main; select a feature branch only on a test environment. The script creates an app-code backup under `/var/backups/nextcloud-worktracker` (override with `WORKTRACKER_BACKUP_DIR`); it does not back up the database. It prevents known downgrades and stops if Nextcloud is already in maintenance or requires a core upgrade. It restores code only before migration starts; after a migration failure, recover from a coordinated database/app backup rather than blindly downgrading. Keep backup permissions restricted.

## Configuration and project management

Open **Settings → Personal → Additional settings → Work Tracker** to create and edit personal projects. Enter a name, optional code, WBS, description, and start/end validity dates. To share, enter the exact Nextcloud user IDs separated by commas. Recipients can book their own time against the project but cannot change or archive it. Revoking a share prevents new bookings; existing recorded time remains available and can be corrected without changing the historical project reference.

Administrators can use **Settings → Administration → Additional settings → Work Tracker** to manage global projects available to all app users. A global project is not a shared time record: each user's bookings remain private to that user, including from other project users and ordinary app-level administrator requests. Scope is fixed at creation; existing personal projects remain personal. Archiving stops new live timers without removing historical references.

## Recording time

Use the app or the Nextcloud dashboard widget to start and stop working time, start or end a pause, or select a project. Starting a project opens work if necessary, ends a running pause and closes the previous project. Stopping work closes running project and pause intervals. Pauses and project time must be inside work and cannot overlap each other. Gaps between separate work intervals appear as work interruptions, not as pauses.

Use the date selector to review historical days. Actual and rounded project durations appear side by side. New start/end timestamps are stored to the minute; the UI, collision comparisons and totals use minute precision. Older raw timestamps are retained to avoid altering original historical records; edited entries are normalized.

### Rounding

Rounding is to the nearest quarter hour (7 minutes 30 seconds rounds upward, so at minute precision 7 minutes rounds down and 8 minutes rounds up). Daily saved summaries round net work on the daily aggregate, each pause separately, and project time per project and local calendar day. A pause's rounded amount is assigned to its start day. The detailed CSV/XLSX export retains individual booking rows and shows per-row rounding; it is not the same as the daily aggregate.

### Corrections

Select the relevant day, then add, edit or delete a booking. Enter the date and time to the minute. Entries must be within the current or past minutes, with a positive duration for manual bookings. Overlap checks exclude the edited entry itself, reject conflicting intervals across midnight, and prevent moving or deleting a work interval with dependent bookings. Historical project references remain intact. Timed actions started and stopped in the same minute may have zero duration.

## Export

Select From and To to generate CSV or Excel (.xlsx) download links. Downloads contain your own matching booking rows, start/end timestamps and exact/rounded durations in seconds (multiples of 60 for minute-precision durations). Formula-like CSV text is escaped and XLSX uses inline strings rather than formulas. The date range is limited to ten years and 50,000 entries; select a shorter period if necessary. The list includes entries that overlap the selected range.

## Permissions, privacy and security

The app derives the user from the authenticated Nextcloud session, not a supplied user-ID parameter. Access checks are performed on the server for time entries, projects and sharing; global project mutations require a Nextcloud administrator. CSRF protection applies to mutation endpoints; download routes are authenticated, read-only and use private, non-cacheable responses. Named query parameters and Nextcloud's database and locking APIs are used.

Records contain user IDs, timestamps, project information, shares and derived summaries in the Nextcloud database. Project names and metadata are shared with selected recipients or all app users for global projects; their time records are not shared. No analytics, external tracking service or background outbound requests are implemented by the app. Support and issue links are voluntary external navigation. When Nextcloud deletes an account while Work Tracker is enabled, the app records a retirement marker and denies subsequent Work Tracker requests for that UID. Existing records remain intact. An administrator must review retention and disposition before allowing a reused UID; do not reuse IDs if deletion occurred with the app disabled. The operator is responsible for backups, retention and privacy notices. Disabling an app is not data erasure.

Report suspected vulnerabilities privately via [SECURITY.md](SECURITY.md). See the [security audit](docs/SECURITY-AUDIT.md) and [integration plan](tests/integration/README.md) for scope and known limitations.

## Troubleshooting

- If the app is not visible, verify it is enabled and its app directory is readable.
- If an entry fails, check whether an overlapping booking or a dependent project or pause is blocking the change.
- If a project is not available, verify its validity dates, archive status and sharing.
- If XLSX fails, check PHP's zip extension.
- If Docker is used, `scripts/diagnose.sh` collects read-only status, runtime and schema details. Review/redact local paths, account details and log content before sharing.
- For unexpected errors, provide the app and Nextcloud versions, the steps to reproduce and sanitized messages without real time records or credentials.

## Feedback and license

[Repository](https://github.com/rankerson/nextcloud-worktracker) · [Bug reports and feature requests](https://github.com/rankerson/nextcloud-worktracker/issues) · [Support development](https://www.buymeacoffee.com/rankerson)

Licensed under [AGPL-3.0-or-later](LICENSE). See the [changelog](CHANGELOG.md). The canonical development branch is `main`; no Store release has been published yet.
