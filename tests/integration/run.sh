#!/usr/bin/env bash
set -Eeuo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
COMPOSE_FILE="$SCRIPT_DIR/docker-compose.yml"
APP_HOME="$(mktemp -d "${RUNNER_TEMP:-/tmp}/worktracker-ci-app.XXXXXXXX")"
APP_COPY="$APP_HOME/worktracker"
mkdir -p "$APP_COPY"
tar -C "$SCRIPT_DIR/../.." --exclude=.git --exclude=.github --exclude=tests --exclude=scripts -cf - . | tar -C "$APP_COPY" -xf -
export WORKTRACKER_APP_PATH="$APP_HOME"
COMPOSE=(docker compose -p "worktracker-ci-${GITHUB_RUN_ID:-$$}-${GITHUB_RUN_ATTEMPT:-1}" -f "$COMPOSE_FILE")
ZAP_NAME="worktracker-zap-${GITHUB_RUN_ID:-$$}-${GITHUB_RUN_ATTEMPT:-1}"

cleanup() {
    if [[ "${WORKTRACKER_ZAP:-0}" == 1 ]]; then docker rm -f "$ZAP_NAME" >/dev/null 2>&1 || true; fi
    "${COMPOSE[@]}" down --volumes --remove-orphans >/dev/null 2>&1 || true
    rm -rf -- "$APP_HOME"
}
trap cleanup EXIT

if [[ "${WORKTRACKER_UPGRADE:-0}" == 1 ]]; then
    rm -rf -- "$APP_COPY"
    mkdir -p "$APP_COPY"
    git -C "$SCRIPT_DIR/../.." archive 7e174cd12db0be3aa5088f0e5ff313a08ab33bf9 | tar -C "$APP_COPY" -xf -
fi

# The disposable bind mount must be writable by www-data for OCC removal.
chmod a+rwx "$APP_HOME"
chmod -R a+rwX "$APP_COPY"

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
"${COMPOSE[@]}" exec -T -u www-data nextcloud php occ config:system:set appcodechecker --type=boolean --value=true
# Do not let the disposable Nextcloud welcome wizard obscure theme screenshots.
"${COMPOSE[@]}" exec -T -u www-data nextcloud php occ app:disable firstrunwizard
"${COMPOSE[@]}" exec -T -u www-data nextcloud php occ app:enable worktracker
for user in wt_alice wt_bob; do
    "${COMPOSE[@]}" exec -T -u www-data -e OC_PASS=integration-only nextcloud php occ user:add --password-from-env "$user"
done
if [[ "${WORKTRACKER_UPGRADE:-0}" == 1 ]]; then
    "${COMPOSE[@]}" exec -T db psql -v ON_ERROR_STOP=1 -U nextcloud -d nextcloud -c "INSERT INTO oc_worktracker_work (user_id,start_ts,end_ts,created_at,updated_at) VALUES ('wt_alice',1700000059,1700003659,1700000059,1700003659)"
    tar -C "$SCRIPT_DIR/../.." --exclude=.git --exclude=.github --exclude=tests --exclude=scripts --exclude=vendor -cf - . | tar -C "$APP_COPY" -xf -
    "${COMPOSE[@]}" exec -T -u www-data nextcloud php occ upgrade
fi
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
"${COMPOSE[@]}" exec -T db psql -U nextcloud -d nextcloud -c 'SELECT version();'
"${COMPOSE[@]}" exec -T nextcloud php occ app:list
export WORKTRACKER_TEST_URL="http://$("${COMPOSE[@]}" port nextcloud 80)"
if [[ "${WORKTRACKER_ZAP:-0}" == 1 ]]; then
    docker run -d --name "$ZAP_NAME" --network host ghcr.io/zaproxy/zaproxy:stable zap.sh -daemon -host 127.0.0.1 -port 8090 -config api.disablekey=true
    for attempt in $(seq 1 60); do
        if curl -fsS http://127.0.0.1:8090/JSON/core/view/version/; then break; fi
        sleep 2
    done
    curl -fsS http://127.0.0.1:8090/JSON/core/view/version/
    export WORKTRACKER_ZAP_PROXY=http://127.0.0.1:8090
fi
python "$SCRIPT_DIR/api.py"
if [[ "${WORKTRACKER_ZAP:-0}" == 1 ]]; then
    python "$SCRIPT_DIR/zap-report.py"
fi
"${COMPOSE[@]}" exec -T -u www-data nextcloud php occ app:disable worktracker
"${COMPOSE[@]}" exec -T -u www-data nextcloud php occ app:enable worktracker
# Only synthetic data in the disposable fixture: verify account retirement and
# retain data across actual app removal and reinstallation.
"${COMPOSE[@]}" exec -T -u www-data -e OC_PASS=integration-only nextcloud php occ user:add --password-from-env wt_retired
"${COMPOSE[@]}" exec -T db psql -v ON_ERROR_STOP=1 -U nextcloud -d nextcloud -c "INSERT INTO oc_worktracker_work (user_id,start_ts,end_ts,created_at,updated_at) VALUES ('wt_retired',1700000040,1700003640,1700000040,1700003640)"
"${COMPOSE[@]}" exec -T -u www-data nextcloud php occ user:delete wt_retired
marker="deleted_$(printf %s wt_retired | sha256sum | cut -c1-48)"
test "$("${COMPOSE[@]}" exec -T -u www-data nextcloud php occ config:app:get worktracker "$marker")" = 1
"${COMPOSE[@]}" exec -T -u www-data -e OC_PASS=integration-only nextcloud php occ user:add --password-from-env wt_retired
WORKTRACKER_ACCOUNT_CHECK=1 python "$SCRIPT_DIR/api.py"

test "$("${COMPOSE[@]}" exec -T db psql -U nextcloud -d nextcloud -Atc "SELECT count(*) FROM oc_worktracker_work WHERE user_id='wt_retired'")" = 1
# Reinstall the code without deleting data, using a populated fixture.
chmod -R a+rwX "$APP_COPY"
"${COMPOSE[@]}" exec -T -u www-data nextcloud php occ app:remove --keep-data worktracker
test ! -e "$APP_COPY/appinfo/info.xml"
mkdir -p "$APP_COPY"
tar -C "$SCRIPT_DIR/../.." --exclude=.git --exclude=.github --exclude=tests --exclude=scripts --exclude=vendor -cf - . | tar -C "$APP_COPY" -xf -
"${COMPOSE[@]}" exec -T -u www-data nextcloud php occ app:enable worktracker
test "$("${COMPOSE[@]}" exec -T -u www-data nextcloud php occ config:app:get worktracker installed_version)" = 1.0.18
test "$("${COMPOSE[@]}" exec -T db psql -U nextcloud -d nextcloud -Atc "SELECT count(*) FROM oc_worktracker_work WHERE user_id='wt_retired'")" = 1
WORKTRACKER_ACCOUNT_CHECK=1 python "$SCRIPT_DIR/api.py"
echo "[SUCCESS] Neuinstallation, Datenbankmigration, API-Tests und Wiederinstallation mit Datenerhalt erfolgreich."
