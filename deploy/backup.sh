#!/usr/bin/env bash
# ─────────────────────────────────────────────────────────────────────────────
# DriveFlow — sauvegarde nocturne
#
#   Base MariaDB (dump compressé) + fichiers envoyés (backend/storage/app)
#   + backend/.env, dans  $BACKUP_ROOT/daily/AAAA-MM-JJ/
#   Copie hebdomadaire le dimanche dans  $BACKUP_ROOT/weekly/
#   Rotation : 14 jours, 8 semaines. Copie hors serveur optionnelle (rclone).
#
# Usage (root) :   /var/www/driveflow/deploy/backup.sh
# Cron (root)  :   17 2 * * * /var/www/driveflow/deploy/backup.sh >> /var/log/driveflow-backup.log 2>&1
#
# Réglages facultatifs dans /etc/driveflow/backup.conf (lu s'il existe) :
#   BACKUP_ROOT=/var/backups/driveflow
#   KEEP_DAILY=14
#   KEEP_WEEKLY=8
#   RCLONE_REMOTE=contabo:driveflow-backups   # vide = pas de copie hors serveur
#   OFFSITE_INCLUDE_ENV=0   # 1 = envoyer aussi le .env (secrets) — seulement
#                           # vers un remote rclone chiffré (type « crypt »)
#   MYSQL_DEFAULTS_FILE=/etc/driveflow/mysql.cnf   # secours si le .env ne se connecte pas
#
# Code de sortie ≠ 0 en cas d'échec ; « last-success » n'est écrit qu'en cas
# de succès complet (à surveiller).
# ─────────────────────────────────────────────────────────────────────────────
set -Eeuo pipefail
umask 077

APP_ROOT="${APP_ROOT:-/var/www/driveflow}"
CONF_FILE="${BACKUP_CONF:-/etc/driveflow/backup.conf}"
# shellcheck disable=SC1090
[[ -f "$CONF_FILE" ]] && source "$CONF_FILE"

BACKUP_ROOT="${BACKUP_ROOT:-/var/backups/driveflow}"
KEEP_DAILY="${KEEP_DAILY:-14}"
KEEP_WEEKLY="${KEEP_WEEKLY:-8}"
RCLONE_REMOTE="${RCLONE_REMOTE:-}"
OFFSITE_INCLUDE_ENV="${OFFSITE_INCLUDE_ENV:-0}"
MYSQL_DEFAULTS_FILE="${MYSQL_DEFAULTS_FILE:-/etc/driveflow/mysql.cnf}"   # secours seulement
MIN_FREE_MB="${MIN_FREE_MB:-2048}"

BACKEND="$APP_ROOT/backend"
ENV_FILE="$BACKEND/.env"
STAMP="$(date +%F)"
DAY_DIR="$BACKUP_ROOT/daily/$STAMP"
TMP_DIR=""

log()  { echo "[$(date '+%F %T')] $*"; }
fail() { log "ERREUR : $*"; exit 1; }
cleanup() {
  [[ -n "$TMP_DIR" && -d "$TMP_DIR" ]] && rm -rf "$TMP_DIR"
  # Dossier du jour incomplet : on ne le garde pas (il passerait pour valide).
  if [[ "${BACKUP_OK:-0}" != 1 && -d "$DAY_DIR.partial" ]]; then rm -rf "$DAY_DIR.partial"; fi
}
trap cleanup EXIT
trap 'fail "ligne $LINENO : $BASH_COMMAND"' ERR

# Une seule sauvegarde à la fois.
mkdir -p "$BACKUP_ROOT"
exec 9>"$BACKUP_ROOT/.lock"
flock -n 9 || fail "une autre sauvegarde est déjà en cours"

log "Début sauvegarde DriveFlow → $DAY_DIR"
[[ -f "$ENV_FILE" ]] || fail "$ENV_FILE introuvable"
command -v gzip >/dev/null || fail "gzip introuvable"
DUMP_BIN="$(command -v mariadb-dump || command -v mysqldump || true)"
CLIENT_BIN="$(command -v mariadb || command -v mysql || true)"
[[ -n "$DUMP_BIN" ]] || fail "mariadb-dump / mysqldump introuvable"

env_value() {
  # Valeur d'une clé du .env, guillemets retirés.
  local v
  v="$(grep -E "^$1=" "$ENV_FILE" | tail -n1 | cut -d= -f2- || true)"
  v="${v%$'\r'}"; v="${v#\"}"; v="${v%\"}"; v="${v#\'}"; v="${v%\'}"
  printf '%s' "$v"
}

DB_NAME="$(env_value DB_DATABASE)"
[[ -n "$DB_NAME" ]] || fail "DB_DATABASE vide dans $ENV_FILE"

# Espace disque : le dump + les fichiers doivent tenir.
FREE_MB="$(df -Pm "$BACKUP_ROOT" | awk 'NR==2 {print $4}')"
(( FREE_MB >= MIN_FREE_MB )) || fail "espace disque insuffisant sur $BACKUP_ROOT (${FREE_MB} Mo libres, ${MIN_FREE_MB} requis)"

TMP_DIR="$(mktemp -d)"
# Identifiants MySQL, essayés dans cet ordre (le premier qui se connecte à
# la base gagne) :
#   1. ceux du .env — ce que l'application utilise réellement ;
#   2. MYSQL_DEFAULTS_FILE (ancien /etc/driveflow/mysql.cnf) s'il existe ;
#   3. root par le socket local (MariaDB Ubuntu, quand le script tourne en root).
# Les mots de passe passent par un fichier temporaire, jamais sur la ligne
# de commande (visible dans `ps`).
ENV_CNF="$TMP_DIR/env.cnf"
{
  echo "[client]"
  echo "host=$(env_value DB_HOST)"
  [[ -n "$(env_value DB_PORT)" ]] && echo "port=$(env_value DB_PORT)"
  echo "user=$(env_value DB_USERNAME)"
  printf 'password="%s"\n' "$(env_value DB_PASSWORD | sed 's/\\/\\\\/g; s/"/\\"/g')"
} > "$ENV_CNF"

DB_ARGS=()
DB_SOURCE=""
try_db() {
  local label="$1"; shift
  [[ -n "$CLIENT_BIN" ]] || { DB_ARGS=("$@"); DB_SOURCE="$label"; return 0; }
  if "$CLIENT_BIN" "$@" -e "SELECT 1" "$DB_NAME" >/dev/null 2>"$TMP_DIR/db-error"; then
    DB_ARGS=("$@"); DB_SOURCE="$label"; return 0
  fi
  log "  connexion refusée avec $label : $(head -n1 "$TMP_DIR/db-error")"
  return 1
}
try_db ".env (DB_USERNAME=$(env_value DB_USERNAME))" --defaults-file="$ENV_CNF" \
  || { [[ -f "$MYSQL_DEFAULTS_FILE" ]] && try_db "$MYSQL_DEFAULTS_FILE" --defaults-file="$MYSQL_DEFAULTS_FILE"; } \
  || { [[ "$(id -u)" == 0 ]] && try_db "root (socket local)" --user=root; } \
  || fail "aucun identifiant MySQL ne permet d'ouvrir « $DB_NAME »"
log "  connexion MySQL : $DB_SOURCE"

rm -rf "$DAY_DIR.partial"
mkdir -p "$DAY_DIR.partial"

# ── 1. Base de données ───────────────────────────────────────────────────────
log "Dump de la base « $DB_NAME »…"
"$DUMP_BIN" "${DB_ARGS[@]}" \
  --single-transaction --quick --routines --triggers --events \
  --hex-blob --default-character-set=utf8mb4 \
  "$DB_NAME" | gzip -6 > "$DAY_DIR.partial/db.sql.gz"
gzip -t "$DAY_DIR.partial/db.sql.gz" || fail "dump compressé illisible"
# Un dump complet se termine par « -- Dump completed » : sinon il est tronqué.
zcat "$DAY_DIR.partial/db.sql.gz" | tail -n 1 | grep -q "Dump completed" \
  || fail "dump incomplet (pas de ligne « Dump completed »)"
TABLES="$(zcat "$DAY_DIR.partial/db.sql.gz" | grep -c '^CREATE TABLE' || true)"
(( TABLES > 0 )) || fail "le dump ne contient aucune table"
log "  base OK : $TABLES tables, $(du -h "$DAY_DIR.partial/db.sql.gz" | cut -f1)"

# ── 2. Fichiers envoyés (contrats, scans, photos de sinistre…) ───────────────
if [[ -d "$BACKEND/storage/app" ]]; then
  log "Archive des fichiers (storage/app)…"
  tar -C "$BACKEND/storage" -czf "$DAY_DIR.partial/storage-app.tar.gz" \
    --exclude='app/livewire-tmp' --exclude='app/tmp' app
  tar -tzf "$DAY_DIR.partial/storage-app.tar.gz" >/dev/null || fail "archive des fichiers illisible"
  FILES="$(tar -tzf "$DAY_DIR.partial/storage-app.tar.gz" | grep -vc '/$' || true)"
  log "  fichiers OK : $FILES fichiers, $(du -h "$DAY_DIR.partial/storage-app.tar.gz" | cut -f1)"
else
  log "  (pas de dossier storage/app — ignoré)"
fi

# ── 3. Configuration (.env : contient les secrets, lisible par root seul) ────
cp "$ENV_FILE" "$DAY_DIR.partial/backend.env"
chmod 600 "$DAY_DIR.partial/backend.env"
COMMIT="$(git -c safe.directory="$APP_ROOT" -C "$APP_ROOT" rev-parse --short HEAD 2>/dev/null || true)"
[[ -n "$COMMIT" ]] && echo "$COMMIT" > "$DAY_DIR.partial/git-commit.txt"

( cd "$DAY_DIR.partial" && sha256sum -- * > SHA256SUMS )

# Remplace une éventuelle sauvegarde du même jour seulement maintenant
# qu'une nouvelle est complète.
rm -rf "$DAY_DIR"
mv "$DAY_DIR.partial" "$DAY_DIR"

# ── 4. Copie hebdomadaire (dimanche) ─────────────────────────────────────────
if [[ "$(date +%u)" == 7 ]]; then
  WEEK_DIR="$BACKUP_ROOT/weekly/$(date +%G-W%V)"
  rm -rf "$WEEK_DIR"; mkdir -p "$BACKUP_ROOT/weekly"
  cp -al "$DAY_DIR" "$WEEK_DIR" 2>/dev/null || cp -a "$DAY_DIR" "$WEEK_DIR"
  log "Copie hebdomadaire → $WEEK_DIR"
fi

# ── 5. Rotation ──────────────────────────────────────────────────────────────
prune() {
  local dir="$1" keep="$2"
  [[ -d "$dir" ]] || return 0
  find "$dir" -mindepth 1 -maxdepth 1 -type d ! -name '*.partial' -printf '%f\n' \
    | sort -r | tail -n +"$((keep + 1))" \
    | while read -r old; do rm -rf -- "${dir:?}/$old"; log "  supprimé : $dir/$old"; done
}
prune "$BACKUP_ROOT/daily" "$KEEP_DAILY"
prune "$BACKUP_ROOT/weekly" "$KEEP_WEEKLY"

# ── 6. Copie hors serveur (facultative) ──────────────────────────────────────
if [[ -n "$RCLONE_REMOTE" ]]; then
  command -v rclone >/dev/null || fail "RCLONE_REMOTE défini mais rclone n'est pas installé"
  log "Copie hors serveur → $RCLONE_REMOTE/daily/$STAMP"
  # Le .env (APP_KEY, mots de passe) reste sur le serveur sauf demande explicite.
  ENV_FILTER=(--exclude backend.env)
  [[ "$OFFSITE_INCLUDE_ENV" == 1 ]] && ENV_FILTER=()
  rclone copy --checksum "${ENV_FILTER[@]}" "$DAY_DIR" "$RCLONE_REMOTE/daily/$STAMP"
  # Rotation distante alignée sur la rotation locale.
  rclone delete --min-age "${KEEP_DAILY}d" "$RCLONE_REMOTE/daily" && rclone rmdirs --leave-root "$RCLONE_REMOTE/daily" || true
else
  log "  (pas de copie hors serveur : RCLONE_REMOTE vide)"
fi

date '+%F %T' > "$BACKUP_ROOT/last-success"
BACKUP_OK=1
log "Sauvegarde terminée : $(du -sh "$DAY_DIR" | cut -f1) dans $DAY_DIR"
