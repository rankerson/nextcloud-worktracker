#!/usr/bin/env bash
set -Eeuo pipefail

APP_ID="worktracker"
REPO="https://github.com/rankerson/nextcloud-worktracker.git"
BRANCH="${WORKTRACKER_BRANCH:-main}"
CONTAINER="${NEXTCLOUD_CONTAINER:-}"
APP_ROOT="/var/www/html/custom_apps"
APP_DIR="${APP_ROOT}/${APP_ID}"
WORK_DIR="$(mktemp -d)"
BACKUP_DIR="${WORKTRACKER_BACKUP_DIR:-/var/backups/nextcloud-worktracker}"
BACKUP_FILE=""
CONTAINER_ARCHIVE="/tmp/worktracker-install-$$.tar.gz"
MAINTENANCE_ENABLED=0
INSTALL_STARTED=0
MIGRATION_STARTED=0
DRY_RUN=0
if [[ "${1:-}" == "--dry-run" ]]; then DRY_RUN=1; shift; fi
[[ $# == 0 ]] || { echo "Usage: $0 [--dry-run]" >&2; exit 2; }

log() { printf '[worktracker] %s\n' "$*"; }
fail() { log "FEHLER: $*" >&2; exit 1; }

validate_container() {
  local target="$1"
  docker inspect "$target" >/dev/null 2>&1 || fail "Docker-Container '$target' wurde nicht gefunden."
  [[ "$(docker inspect -f '{{.State.Running}}' "$target" 2>/dev/null)" == "true" ]] \
    || fail "Container '$target' läuft nicht."
  docker exec "$target" test -f /var/www/html/occ \
    || fail "Container '$target' enthält kein /var/www/html/occ und ist daher kein geeignetes Nextcloud-Ziel."
  docker exec "$target" php -v >/dev/null 2>&1 \
    || fail "Im Container '$target' ist PHP nicht ausführbar."
}

select_container() {
  local id name image index choice
  local -a ids=() names=() images=()

  if [[ -n "$CONTAINER" ]]; then
    log "Verwende den explizit vorgegebenen Container: $CONTAINER"
    validate_container "$CONTAINER"
    return
  fi

  log "Suche laufende Nextcloud-Container anhand des Docker-Images und prüfe anschließend occ/PHP."
  while IFS='|' read -r id name image; do
    [[ -n "$id" ]] || continue
    [[ "${image,,}" == *nextcloud* ]] || continue
    if docker exec "$id" test -f /var/www/html/occ >/dev/null 2>&1 \
      && docker exec "$id" php -v >/dev/null 2>&1; then
      ids+=("$id")
      names+=("$name")
      images+=("$image")
    fi
  done < <(docker ps --no-trunc --format '{{.ID}}|{{.Names}}|{{.Image}}')

  if ((${#ids[@]} == 0)); then
    fail "Kein geeigneter laufender Nextcloud-Container gefunden. Falls Du ein eigenes Image verwendest, setze NEXTCLOUD_CONTAINER auf den Container-Namen. Es wird nichts installiert."
  fi

  log "Geeignete Container:"
  for index in "${!ids[@]}"; do
    printf '  %d) %-30s Image: %s\n' "$((index + 1))" "${names[$index]}" "${images[$index]}"
  done

  if ((${#ids[@]} == 1)); then
    choice=1
    log "Ein passender Container gefunden; dieser wird vorgeschlagen."
  else
    [[ -r /dev/tty && -w /dev/tty ]] \
      || fail "Mehrere passende Container gefunden. Bitte interaktiv starten oder NEXTCLOUD_CONTAINER explizit setzen. Es wird nichts installiert."
    printf 'Bitte Zielcontainer auswählen [1-%d]: ' "${#ids[@]}" > /dev/tty
    read -r choice < /dev/tty
    [[ "$choice" =~ ^[0-9]+$ ]] && ((choice >= 1 && choice <= ${#ids[@]})) \
      || fail "Ungültige Auswahl. Es wird nichts installiert."
  fi

  index=$((choice - 1))
  CONTAINER="${names[$index]}"
  validate_container "$CONTAINER"
  log "Ausgewählter Zielcontainer: $CONTAINER (${images[$index]})"
}

cleanup() {
  local rc=$?
  if [[ -n "$CONTAINER" ]]; then
    if (( rc != 0 && INSTALL_STARTED )); then
      if (( MIGRATION_STARTED )); then
        log "Fehler während/nach der Migrationsphase. Der neue App-Code bleibt installiert, da ein Code-Rollback bei möglicherweise bereits geänderten Datenbanktabellen inkonsistent wäre."
      else
        log "Installation fehlgeschlagen. Stelle den vorherigen App-Code wieder her."
        docker exec "$CONTAINER" rm -rf "$APP_DIR" || true
        if [[ -n "$BACKUP_FILE" && -f "$BACKUP_FILE" ]]; then
          docker cp "$BACKUP_FILE" "$CONTAINER:$CONTAINER_ARCHIVE" || true
          docker exec "$CONTAINER" tar -xzf "$CONTAINER_ARCHIVE" -C "$APP_ROOT" || true
          docker exec "$CONTAINER" rm -f "$CONTAINER_ARCHIVE" || true
        fi
      fi
      docker exec -u www-data "$CONTAINER" php occ maintenance:mode --off || true
      MAINTENANCE_ENABLED=0
      if [[ -n "$BACKUP_FILE" && -f "$BACKUP_FILE" ]] && (( ! MIGRATION_STARTED )); then
        docker exec -u www-data "$CONTAINER" php occ app:enable "$APP_ID" >/dev/null 2>&1 || true
      fi
    elif (( MAINTENANCE_ENABLED )); then
      docker exec -u www-data "$CONTAINER" php occ maintenance:mode --off || true
    fi
    if (( INSTALL_STARTED )); then docker exec "$CONTAINER" rm -f "$CONTAINER_ARCHIVE" >/dev/null 2>&1 || true; fi
  fi
  rm -rf "$WORK_DIR"
  exit "$rc"
}

command -v docker >/dev/null 2>&1 || fail "Docker wurde nicht gefunden."
command -v git >/dev/null 2>&1 || fail "git wurde nicht gefunden."
trap cleanup EXIT
select_container

log "Prüfe Nextcloud im Container '$CONTAINER'."
docker exec -u www-data "$CONTAINER" php occ status
STATUS="$(docker exec -u www-data "$CONTAINER" php occ status --output=json)"
docker exec -i "$CONTAINER" php -r '$s=json_decode(stream_get_contents(STDIN),true); if (!$s || empty($s["installed"]) || !empty($s["maintenance"]) || !empty($s["needsDbUpgrade"])) exit(1);' <<<"$STATUS" || fail "Nextcloud ist nicht bereit; bestehender Wartungsmodus bleibt unverändert."

log "Lade Branch '$BRANCH'."
git clone --depth 1 --branch "$BRANCH" "$REPO" "$WORK_DIR/repo"
[[ -f "$WORK_DIR/repo/appinfo/info.xml" ]] || fail "Download enthält keine gültige Nextcloud-App."
grep -q '<id>worktracker</id>' "$WORK_DIR/repo/appinfo/info.xml" || fail "App-ID stimmt nicht."
VERSION="$(sed -n 's/.*<version>\([^<]*\)<\/version>.*/\1/p' "$WORK_DIR/repo/appinfo/info.xml")"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "App-Version fehlt oder ist ungültig."
INSTALLED="$(docker exec -u www-data "$CONTAINER" php occ config:app:get "$APP_ID" installed_version 2>/dev/null || true)"
if [[ -n "$INSTALLED" ]]; then
  docker exec "$CONTAINER" php -r 'exit(version_compare($argv[1], $argv[2], "<") ? 1 : 0);' "$VERSION" "$INSTALLED" || fail "Downgrade $INSTALLED → $VERSION nicht zulässig."
fi
log "Version: ${INSTALLED:-nicht installiert} → $VERSION; Commit: $(git -C "$WORK_DIR/repo" rev-parse HEAD)"
if (( DRY_RUN )); then log "Dry-Run: keine Änderungen an App, Datenbank oder Wartungsmodus."; exit 0; fi
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
tar -C "$WORK_DIR/repo" --exclude=.git --exclude=.github --exclude=tests --exclude=scripts --exclude=vendor -czf "$WORK_DIR/worktracker.tar.gz" .

if docker exec "$CONTAINER" test -d "$APP_DIR"; then
  STAMP="$(date +%Y%m%d-%H%M%S)-$$"
  BACKUP_FILE="$BACKUP_DIR/worktracker-$STAMP.tar.gz"
  docker exec "$CONTAINER" tar -czf "$CONTAINER_ARCHIVE" -C "$APP_ROOT" "$APP_ID"
  docker cp "$CONTAINER:$CONTAINER_ARCHIVE" "$BACKUP_FILE"
  chmod 600 "$BACKUP_FILE"
  tar -tzf "$BACKUP_FILE" >/dev/null
  docker exec "$CONTAINER" rm -f "$CONTAINER_ARCHIVE"
  log "Code-Backup erstellt: $BACKUP_FILE"
fi

INSTALL_STARTED=1
docker exec -u www-data "$CONTAINER" php occ maintenance:mode --on
MAINTENANCE_ENABLED=1

docker cp "$WORK_DIR/worktracker.tar.gz" "$CONTAINER:$CONTAINER_ARCHIVE"
docker exec "$CONTAINER" rm -rf "$APP_DIR"
docker exec "$CONTAINER" mkdir -p "$APP_DIR"
docker exec "$CONTAINER" tar -xzf "$CONTAINER_ARCHIVE" -C "$APP_DIR"
docker exec "$CONTAINER" rm -f "$CONTAINER_ARCHIVE"
docker exec -u www-data "$CONTAINER" test -x "$APP_DIR"
docker exec -u www-data "$CONTAINER" test -r "$APP_DIR/appinfo/info.xml"

docker exec -u www-data "$CONTAINER" php occ maintenance:mode --off
MAINTENANCE_ENABLED=0

MIGRATION_STARTED=1
docker exec -u www-data "$CONTAINER" php occ upgrade
docker exec -u www-data "$CONTAINER" php occ app:enable "$APP_ID"
FINAL_VERSION="$(docker exec -u www-data "$CONTAINER" php occ config:app:get "$APP_ID" installed_version)"
[[ "$FINAL_VERSION" == "$VERSION" ]] || fail "Installierte Version $FINAL_VERSION stimmt nicht mit $VERSION überein."
docker exec -u www-data "$CONTAINER" php occ status

log "Work Tracker wurde erfolgreich aus '$BRANCH' in '$CONTAINER' installiert/aktualisiert."
