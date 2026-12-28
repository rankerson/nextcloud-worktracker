#!/usr/bin/env bash
set -Eeuo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
COMPOSE_FILE="$SCRIPT_DIR/docker-compose.yml"
APP_COPY="${RUNNER_TEMP:-/tmp}/worktracker-integration-${GITHUB_RUN_ID:-$(date +%s)-$$}"
rm -rf -- "$APP_COPY"
mkdir -p "$APP_COPY"
tar -C "$SCRIPT_DIR/../.." --exclude=.git --exclude=.github --exclude=tests --exclude=scripts -cf - . | tar -C "$APP_COPY" -xf -
export WORKTRACKER_APP_PATH="$APP_COPY"
COMPOSE=(docker compose -f "$COMPOSE_FILE")

cleanup() {
    "${COMPOSE[@]}" down --volumes --remove-orphans >/dev/null 2>&1 || true
    rm -rf -- "$APP_COPY"
}
trap cleanup EXIT

echo "[INFO] Starte eine isolierte Nextcloud-35/PostgreSQL/Redis-Testumgebung ..."
"${COMPOSE[@]}" up -d

installed=0
for attempt in $(seq 1 120); do
    if "${COMPOSE[@]}" exec -T nextcloud php occ status --output=json 2>/dev/null | grep -Eq '"installed"[[:space:]]*:[[:space:]]*true'; then
        installed=1
        break
    fi
    sleep 5
done

if [[ "$installed" -ne 1 ]]; then
    echo "[ERROR] Nextcloud wurde innerhalb von zehn Minuten nicht installiert." >&2
    "${COMPOSE[@]}" logs --no-color nextcloud >&2 || true
    exit 1
fi

echo "[INFO] Aktiviere Work Tracker und prüfe App-Pfad und Aktivierung ..."
"${COMPOSE[@]}" exec -T nextcloud php occ app:enable worktracker
"${COMPOSE[@]}" exec -T nextcloud php occ app:getpath worktracker
app_list=$("${COMPOSE[@]}" exec -T nextcloud php occ app:list)
if [[ "$app_list" != *worktracker* ]]; then
    echo "[ERROR] Work Tracker ist nach der Aktivierung nicht in app:list enthalten." >&2
    exit 1
fi

echo "[INFO] Prüfe das migrierte WorkTracker-Datenbankschema ..."
table_count=$("${COMPOSE[@]}" exec -T db psql -U nextcloud -d nextcloud -Atc "
    SELECT COUNT(*)
    FROM information_schema.tables
    WHERE table_schema = 'public'
      AND table_name IN (
        'oc_worktracker_work',
        'oc_worktracker_pauses',
        'oc_worktracker_project_times',
        'oc_worktracker_projects',
        'oc_worktracker_project_shares',
        'oc_worktracker_day_summaries',
        'oc_worktracker_project_days'
      );
")
if [[ "$table_count" != "7" ]]; then
    echo "[ERROR] Erwartet wurden sieben WorkTracker-Tabellen, gefunden: $table_count" >&2
    exit 1
fi

echo "[INFO] Runtime:"
"${COMPOSE[@]}" exec -T nextcloud php -v | head -n 1
"${COMPOSE[@]}" exec -T nextcloud php occ status
echo "[SUCCESS] App-Aktivierung und Datenbankmigration erfolgreich."
