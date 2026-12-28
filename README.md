# Nextcloud Work Tracker

A multi-user time tracking app for Nextcloud 35+ with dashboard widget, project tracking, pause management, daily reporting and CSV/XLSX export.

## Development status

The canonical development branch is `main`. The application includes dashboard controls, project management, day-level time entries, reporting and CSV/XLSX exports. GitHub Actions checks PHP 8.3 and 8.5, JavaScript and shell syntax, validates app metadata, audits Composer dependencies, runs PHPUnit and starts an isolated Nextcloud 35/PostgreSQL/Redis smoke-test environment.

Automated syntax and unit tests do not replace integration testing against a real Nextcloud installation. Test upgrades and exports on a separate test instance before updating a production installation.

## Requirements

- Nextcloud 35 or newer.
- The PHP version required by the installed Nextcloud release (Nextcloud 35 requires PHP 8.3 or newer).
- Docker Engine on the host for the supplied installation and diagnostic scripts.
- A running Nextcloud container with `/var/www/html/occ` and PHP available.
- Personal and optionally shared projects, with validity dates and extensible metadata (including WBS element).
- Dashboard controls for work start/stop, pauses and project start/stop.
- Dashboard and app page show daily start/end clock times, individually recorded pauses and gaps between separate working-time intervals as distinct work interruptions; the app page supports selecting a historical day.
- A project can be started directly; this also starts the work interval when none is running.
- Recorded entries can be edited and deleted with server-side ownership checks and explicit success/error feedback. Running intervals can be corrected without closing them.
- Daily project totals show exact and rounded durations side by side; the app page provides previous/next-day navigation.
- Starting a project automatically ends an active pause and stops the previously active project.
- Project time is only recorded inside working intervals.
- Multiple pauses per day; pauses can be entered and corrected individually with start/end timestamps.
- Store exact timestamps and exact durations. Store rounded reporting values separately.
- Rounding is to 15-minute increments, nearest quarter hour, with 7m30s rounded upward.
- Work duration is rounded on the daily aggregate; each pause interval is rounded individually; project durations are rounded per project and calendar day.
- Daily, weekly and arbitrary-period views; CSV and XLSX exports. Report export links update automatically when the selected date range changes. Both downloads are sent as raw HTTP responses so Nextcloud does not pass file contents through its JSON responder.
- Per-user data isolation, with explicit sharing for shared projects.
- Safe schema migrations and preservation of historical records across updates.
- Nextcloud background jobs are best-effort; day boundaries are also handled lazily on subsequent requests so correctness does not depend on a job firing exactly at midnight.

## Install / update

The installation script runs on the Docker host. It discovers running containers whose image name contains `nextcloud`, then verifies that each candidate contains `/var/www/html/occ` and can execute PHP. Database, Redis, proxy and AIO master containers are not offered because they do not pass these checks. The actual Nextcloud application container managed by AIO is a valid candidate.

Run the installer:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/rankerson/nextcloud-worktracker/main/scripts/install-update.sh)
```

If exactly one suitable container is found, the script proposes and selects it. If several are found, it displays their container names and images and asks which one to use. It stops without installing if the selection is ambiguous and no interactive terminal is available.

You can explicitly select a container, for example:

```bash
NEXTCLOUD_CONTAINER=nextcloud-test bash <(curl -fsSL https://raw.githubusercontent.com/rankerson/nextcloud-worktracker/main/scripts/install-update.sh)
```

The same variable can be used when the container uses a custom image whose name does not contain `nextcloud`. The selected container must still be running and contain `/var/www/html/occ` with PHP available. The optional `WORKTRACKER_BRANCH` variable selects the branch from which the app code is installed; it defaults to `main`. This is independent of the branch from which you downloaded the installer. To install app code from a feature branch while testing a pull request, download the installer from main and set the target branch explicitly:

```bash
WORKTRACKER_BRANCH=<branch-name> bash <(curl -fsSL https://raw.githubusercontent.com/rankerson/nextcloud-worktracker/main/scripts/install-update.sh)
```

Before replacing an existing installation, the script creates a code backup under `/var/backups/nextcloud-worktracker`. It enables maintenance mode, copies the app from the selected branch, runs `occ upgrade`, enables the app and turns maintenance mode off. On failure it attempts to restore the previous app code. Database backups remain the responsibility of the Nextcloud backup process.

## Read-only diagnostics

After installing or updating the app, collect runtime and schema information with:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/rankerson/nextcloud-worktracker/main/scripts/diagnose.sh)
```

The diagnostic script uses the same container discovery and selection rules. It checks the app registration with `occ app:list` and `occ app:getpath`, which are available in Nextcloud 35; it does not rely on an `app:info` command. It reports Docker image and mounts, PHP modules, Nextcloud status, WorkTracker version and installation state, database type/host/name (never the password), and the WorkTracker table/column inventory when a supported PDO connection is available. It also prints the last 80 lines of the standard Nextcloud log if that file exists.

The diagnostic script is intended to be read-only: it does not install or enable apps, change configuration, run migrations, restart containers, or modify database records. Review its output before sharing it, because container names, mount paths, database names and log messages may contain environment-specific information.

For a custom image or a host with multiple Nextcloud instances, select the target explicitly:

```bash
NEXTCLOUD_CONTAINER=nextcloud-test bash <(curl -fsSL https://raw.githubusercontent.com/rankerson/nextcloud-worktracker/main/scripts/diagnose.sh)
```

## Development target

Nextcloud 35+, the PHP version required by that release (8.3+ for Nextcloud 35), Nextcloud database abstraction and background jobs. The scripts support Docker-based deployments and are not tied to Nextcloud AIO.


## Security and data integrity

Time-tracking mutations are serialized per user through Nextcloud's locking provider and committed transactionally with their daily-summary updates. Manual intervals are checked for full interval overlap, including across local midnight, and pauses cannot overlap project-time bookings. Project-share replacements validate all recipients before changing existing shares and are transactional. CSV exports neutralize formula-like text cells; XLSX values are emitted as inline strings.

## Release notes

See [CHANGELOG.md](CHANGELOG.md) for changes in each release. Security issues should be reported privately using GitHub's vulnerability reporting feature where available; please do not publish exploit details in public issues.
