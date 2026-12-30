#!/usr/bin/env bash
# ─────────────────────────────────────────────────────────────────────────────
# DriveFlow — test de restauration (ne touche PAS à la base de production)
#
# Charge la dernière sauvegarde (ou celle passée en argument) dans une base
# jetable « <base>_restore_test », compare quelques comptages avec la base en
# service, vérifie l'archive des fichiers, puis supprime la base jetable.
#
# Usage (root) :
#   /var/www/driveflow/deploy/restore-test.sh
#   /var/www/driveflow/deploy/restore-test.sh /var/backups/driveflow/daily/2026-12-30
#
# Besoin : un compte MySQL qui peut créer/supprimer une base. Par défaut root
# via le socket (Ubuntu/MariaDB) ; sinon MYSQL_ADMIN_DEFAULTS_FILE=/chemin.cnf
# ─────────────────────────────────────────────────────────────────────────────
set -Eeuo pipefail
umask 077

APP_ROOT="${APP_ROOT:-/var/www/driveflow}"
CONF_FILE="${BACKUP_CONF:-/etc/driveflow/backup.conf}"
# shellcheck disable=SC1090
[[ -f "$CONF_FILE" ]] && source "$CONF_FILE"
BACKUP_ROOT="${BACKUP_ROOT:-/var/backups/driveflow}"
ENV_FILE="$APP_ROOT/backend/.env"

log()  { echo "[$(date '+%F %T')] $*"; }
fail() { log "ÉCHEC : $*"; exit 1; }

CLIENT_BIN="$(command -v mariadb || command -v mysql || true)"
[[ -n "$CLIENT_BIN" ]] || fail "client mariadb / mysql introuvable"
ADMIN=("$CLIENT_BIN")
[[ -n "${MYSQL_ADMIN_DEFAULTS_FILE:-}" ]] && ADMIN=("$CLIENT_BIN" --defaults-extra-file="$MYSQL_ADMIN_DEFAULTS_FILE")
ADMIN+=(--batch --skip-column-names)

DIR="${1:-$(find "$BACKUP_ROOT/daily" -mindepth 1 -maxdepth 1 -type d ! -name '*.partial' 2>/dev/null | sort | tail -n1)}"
[[ -n "$DIR" && -f "$DIR/db.sql.gz" ]] || fail "aucune sauvegarde trouvée dans $BACKUP_ROOT/daily"
log "Sauvegarde testée : $DIR"

# --ignore-missing : une copie hors serveur n'a pas le .env (voulu) ; db.sql.gz
# est déjà exigé plus haut.
( cd "$DIR" && sha256sum --quiet --ignore-missing -c SHA256SUMS ) || fail "empreintes SHA256 différentes : fichiers abîmés"
log "  empreintes SHA256 : OK"

LIVE_DB="$(grep -E '^DB_DATABASE=' "$ENV_FILE" | tail -n1 | cut -d= -f2- | tr -d "\"'\r")"
[[ -n "$LIVE_DB" ]] || fail "DB_DATABASE vide dans $ENV_FILE"
TEST_DB="${LIVE_DB}_restore_test"
[[ "$TEST_DB" != "$LIVE_DB" ]] || fail "nom de base de test invalide"

"${ADMIN[@]}" -e "SELECT 1" >/dev/null || fail "connexion MySQL admin impossible (voir MYSQL_ADMIN_DEFAULTS_FILE)"
trap '"${ADMIN[@]}" -e "DROP DATABASE IF EXISTS \`$TEST_DB\`" >/dev/null 2>&1 || true' EXIT

"${ADMIN[@]}" -e "DROP DATABASE IF EXISTS \`$TEST_DB\`; CREATE DATABASE \`$TEST_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
log "Chargement dans « $TEST_DB »…"
START=$(date +%s)
zcat "$DIR/db.sql.gz" | "${ADMIN[@]}" "$TEST_DB"
log "  chargé en $(( $(date +%s) - START )) s"

count() { "${ADMIN[@]}" -e "SELECT COUNT(*) FROM \`$1\`.\`$2\`" 2>/dev/null || echo "?"; }

TABLES="$("${ADMIN[@]}" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$TEST_DB'")"
(( TABLES > 0 )) || fail "aucune table restaurée"
log "  $TABLES tables restaurées"

printf '\n  %-22s %12s %12s\n' "Table" "Sauvegarde" "En service"
STATUS=0
for t in companies users customers vehicles reservations contracts payments invoices files vehicle_accidents migrations; do
  b="$(count "$TEST_DB" "$t")"; l="$(count "$LIVE_DB" "$t")"
  printf '  %-22s %12s %12s\n' "$t" "$b" "$l"
  # La base en service peut avoir grossi depuis la sauvegarde, jamais l'inverse.
  if [[ "$b" == "?" ]]; then STATUS=1; elif [[ "$l" != "?" ]] && (( b > l )); then STATUS=1; fi
  if [[ "$t" =~ ^(companies|users|migrations)$ && "$b" == 0 ]]; then STATUS=1; fi
done
echo

if [[ -f "$DIR/storage-app.tar.gz" ]]; then
  N="$(tar -tzf "$DIR/storage-app.tar.gz" | grep -vc '/$' || true)"
  log "  archive des fichiers lisible : $N fichiers"
fi
[[ -f "$DIR/backend.env" ]] && log "  .env sauvegardé : OK" || { log "  .env absent"; STATUS=1; }

(( STATUS == 0 )) || fail "comptages incohérents (voir tableau ci-dessus)"
log "RESTAURATION OK — la sauvegarde du $(basename "$DIR") est utilisable."
