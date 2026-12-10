# Nextcloud Work Tracker

A multi-user time tracking app for Nextcloud 35+ with dashboard widget, project tracking, pause management, daily reporting and CSV/XLSX export.

## Development status

The canonical development branch is `main`. The application includes dashboard controls, project management, day-level time entries, reporting and CSV/XLSX exports. GitHub Actions checks PHP, JavaScript and shell syntax and runs the PHPUnit unit tests.

**Testing note:** Automated syntax and unit tests do not replace integration testing against a real Nextcloud AIO instance. In particular, verify dashboard rendering, live-entry corrections, reports and exports after each release.

## Requirements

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

## Install / update on Nextcloud AIO

Run the script on the Docker host:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/rankerson/nextcloud-worktracker/main/scripts/install-update.sh)
```

The script uses the AIO container name `nextcloud-aio-nextcloud` by default. If yours differs:

```bash
NEXTCLOUD_CONTAINER=your-container-name bash scripts/install-update.sh
```

Before replacing an existing installation, it creates a code backup under `/var/backups/nextcloud-worktracker`. It enables maintenance mode, copies the app from `main`, runs `occ upgrade`, enables the app and turns maintenance mode off. On failure it attempts to restore the previous app code. Database backups remain the responsibility of the Nextcloud backup process.

## Development target

Nextcloud 35.0.2 (AIO/Docker deployment), PHP app framework, Nextcloud database abstraction and background jobs.
