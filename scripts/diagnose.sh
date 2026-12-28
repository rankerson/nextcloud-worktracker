#!/usr/bin/env bash
set -Eeuo pipefail

CONTAINER="${NEXTCLOUD_CONTAINER:-}"
APP_ID="worktracker"

log() { printf '[worktracker-diagnose] %s\n' "$*"; }
warn() { printf '[worktracker-diagnose] WARNUNG: %s\n' "$*" >&2; }
fail() { printf '[worktracker-diagnose] FEHLER: %s\n' "$*" >&2; exit 1; }

command -v docker >/dev/null 2>&1 || fail "Docker wurde nicht gefunden."

validate_container() {
  local target="$1"
  docker inspect "$target" >/dev/null 2>&1 || fail "Docker-Container '$target' wurde nicht gefunden."
  [[ "$(docker inspect -f '{{.State.Running}}' "$target" 2>/dev/null)" == "true" ]] \
    || fail "Container '$target' läuft nicht."
  docker exec "$target" test -f /var/www/html/occ \
    || fail "Container '$target' enthält kein /var/www/html/occ."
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

  log "Suche laufende Nextcloud-Container anhand des Docker-Images und prüfe occ/PHP."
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
    fail "Kein geeigneter laufender Nextcloud-Container gefunden. Bei einem eigenen Image NEXTCLOUD_CONTAINER setzen."
  fi

  log "Geeignete Container:"
  for index in "${!ids[@]}"; do
    printf '  %d) %-30s Image: %s\n' "$((index + 1))" "${names[$index]}" "${images[$index]}"
  done

  if ((${#ids[@]} == 1)); then
    choice=1
    log "Ein passender Container gefunden; dieser wird verwendet."
  else
    [[ -r /dev/tty && -w /dev/tty ]] \
      || fail "Mehrere passende Container gefunden. Interaktiv starten oder NEXTCLOUD_CONTAINER setzen."
    printf 'Bitte zu untersuchenden Container auswählen [1-%d]: ' "${#ids[@]}" > /dev/tty
    read -r choice < /dev/tty
    [[ "$choice" =~ ^[0-9]+$ ]] && ((choice >= 1 && choice <= ${#ids[@]})) \
      || fail "Ungültige Auswahl."
  fi

  index=$((choice - 1))
  CONTAINER="${names[$index]}"
  validate_container "$CONTAINER"
  log "Ausgewählter Container: $CONTAINER (${images[$index]})"
}

select_container

log "Diagnosemodus: Es werden ausschließlich lesende Abfragen ausgeführt."
printf '\n===== Docker =====\n'
docker version --format 'Client: {{.Client.Version}} | Server: {{.Server.Version}}' 2>/dev/null || docker version
docker inspect -f 'Name: {{.Name}}{{println}}Image: {{.Config.Image}}{{println}}Status: {{.State.Status}}{{println}}Created: {{.Created}}' "$CONTAINER"
printf '\nMounts:\n'
docker inspect -f '{{range .Mounts}}{{println .Type .Source "->" .Destination}}{{end}}' "$CONTAINER"

printf '\n===== Laufzeit =====\n'
docker exec "$CONTAINER" php -v | head -n 2
docker exec "$CONTAINER" php -m | sort
printf '\n===== Nextcloud-Status =====\n'
docker exec -u www-data "$CONTAINER" php occ status || warn "occ status konnte nicht vollständig ausgeführt werden."

printf '\n===== WorkTracker =====\n'
if APP_LIST="$(docker exec -u www-data "$CONTAINER" php occ app:list 2>&1)"; then
  if ! printf '%s\n' "$APP_LIST" | grep -i -C 2 -E "^[[:space:]]*-[[:space:]]*${APP_ID}:"; then
    warn "WorkTracker wurde in der Ausgabe von 'occ app:list' nicht gefunden."
  fi
else
  warn "'occ app:list' konnte nicht ausgeführt werden."
  printf '%s\n' "$APP_LIST"
fi
if APP_PATH="$(docker exec -u www-data "$CONTAINER" php occ app:getpath "$APP_ID" 2>&1)"; then
  printf 'Registrierter App-Pfad: %s\n' "$APP_PATH"
else
  warn "Für WorkTracker ist aktuell kein App-Pfad registriert."
  printf '%s\n' "$APP_PATH"
fi
printf '\nApp-Verzeichnis:\n'
docker exec "$CONTAINER" sh -c 'if [ -d /var/www/html/custom_apps/worktracker ]; then ls -ld /var/www/html/custom_apps/worktracker; else echo "Nicht vorhanden: /var/www/html/custom_apps/worktracker"; fi'
printf '\nApp-Metadaten:\n'
docker exec "$CONTAINER" sh -c 'if [ -f /var/www/html/custom_apps/worktracker/appinfo/info.xml ]; then grep -E "<(id|name|version|min-version)>" /var/www/html/custom_apps/worktracker/appinfo/info.xml; else echo "Keine info.xml gefunden"; fi'

printf '\n===== Datenbankkonfiguration (ohne Kennwort) und WorkTracker-Schema =====\n'
if docker exec -i -u www-data "$CONTAINER" php <<'PHP'
<?php
$CONFIG = [];
$configFile = '/var/www/html/config/config.php';
if (!is_readable($configFile)) {
    fwrite(STDERR, "config.php nicht lesbar.\n");
    exit(2);
}
require $configFile;

$type = (string)($CONFIG['dbtype'] ?? 'unknown');
$hostRaw = (string)($CONFIG['dbhost'] ?? 'localhost');
$dbname = (string)($CONFIG['dbname'] ?? '');
$user = (string)($CONFIG['dbuser'] ?? '');
$password = (string)($CONFIG['dbpassword'] ?? '');
$prefix = (string)($CONFIG['dbtableprefix'] ?? 'oc_');

echo "DB-Typ: " . $type . "\n";
echo "DB-Host: " . $hostRaw . "\n";
echo "DB-Name: " . $dbname . "\n";
echo "DB-Tabellenpräfix: " . $prefix . "\n";
echo "PHP-PDO-Treiber: " . implode(', ', PDO::getAvailableDrivers()) . "\n";

try {
    if ($type === 'pgsql') {
        $host = $hostRaw;
        $port = '5432';
        if (preg_match('/^(.+):([0-9]+)$/', $hostRaw, $m)) {
            $host = $m[1];
            $port = $m[2];
        }
        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname}";
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sql = "SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name LIKE ? ORDER BY table_name";
        $driver = 'pgsql';
    } elseif ($type === 'mysql' || $type === 'mysqli') {
        $host = $hostRaw;
        $port = '3306';
        if (preg_match('/^(.+):([0-9]+)$/', $hostRaw, $m)) {
            $host = $m[1];
            $port = $m[2];
        }
        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sql = "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE ? ORDER BY table_name";
        $driver = 'mysql';
    } elseif ($type === 'sqlite') {
        $pdo = new PDO('sqlite:' . (string)($CONFIG['dbfile'] ?? ''));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sql = "SELECT name AS table_name FROM sqlite_master WHERE type = 'table' AND name LIKE ? ORDER BY name";
        $driver = 'sqlite';
    } else {
        throw new RuntimeException("Nicht unterstützter DB-Typ: " . $type);
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$prefix . 'worktracker_%']);
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$tables) {
        echo "Keine WorkTracker-Tabellen gefunden.\n";
    }

    foreach ($tables as $table) {
        echo "\nTabelle: " . $table . "\n";
        if ($driver === 'sqlite') {
            $columns = $pdo->query('PRAGMA table_info("' . str_replace('"', '""', $table) . '")')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($columns as $column) {
                echo "  " . $column['name'] . " | " . $column['type'] . " | notnull=" . $column['notnull'] . "\n";
            }
        } else {
            if ($driver === 'pgsql') {
                $columnSql = "SELECT column_name, data_type, is_nullable FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position";
            } else {
                $columnSql = "SELECT column_name, data_type, is_nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position";
            }
            $columnStmt = $pdo->prepare($columnSql);
            $columnStmt->execute([$table]);
            foreach ($columnStmt->fetchAll(PDO::FETCH_ASSOC) as $column) {
                echo "  " . $column['column_name'] . " | " . $column['data_type'] . " | nullable=" . $column['is_nullable'] . "\n";
            }
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Schema-Abfrage fehlgeschlagen: " . $e->getMessage() . "\n");
    exit(3);
}
PHP
then
  :
else
  warn "Datenbankschema konnte nicht ausgelesen werden."
fi

printf '\n===== Relevante letzte Nextcloud-Logeinträge =====\n'
docker exec "$CONTAINER" sh -c 'if [ -f /var/www/html/data/nextcloud.log ]; then tail -n 80 /var/www/html/data/nextcloud.log; else echo "Standard-Logdatei nicht gefunden; Logpfad kann abweichen."; fi' \
  || warn "Nextcloud-Log konnte nicht gelesen werden."

log "Diagnose abgeschlossen. Das Skript hat keine Konfiguration, App-Dateien oder Datenbankdaten verändert."
