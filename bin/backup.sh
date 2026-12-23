#!/usr/bin/env bash
# Usage: bin/backup.sh
# Writes a compressed dump of the database to storage/backups. See docs/backup.md.
set -euo pipefail

# shellcheck source=bin/db-common.sh
. "$(dirname -- "${BASH_SOURCE[0]}")/db-common.sh"

tmp=''
cleanup() {
    if [ -n "$tmp" ]; then
        rm -f -- "$tmp"
    fi
    clean_up_common
}
trap cleanup EXIT
trap 'exit 130' HUP INT TERM

# The dump holds personal data.
umask 077

load_database_settings

keep=$(setting BACKUP_KEEP)
keep=${keep:-14}
[[ $keep =~ ^[1-9][0-9]*$ ]] || fail 'BACKUP_KEEP must be a positive whole number'

dump=$(command -v mariadb-dump || command -v mysqldump) || fail 'mariadb-dump is not installed'

acquire_lock

dir="$ROOT/storage/backups"
mkdir -p "$dir"
# A run that was killed leaves its partial dump behind. Only the holder of the lock writes one.
rm -f -- "$dir"/.partial-*

# Each database has its own files, so one never rotates the backups of another away.
prefix=${DB_NAME//[^A-Za-z0-9_]/_}
name="$prefix-$(date -u +%Y%m%d-%H%M%S).sql.gz"
tmp=$(mktemp "$dir/.partial-XXXXXX")

# --single-transaction gives one consistent snapshot of the InnoDB tables
# without blocking the application.
"$dump" "${DB_ARGS[@]}" \
    --single-transaction \
    --skip-lock-tables \
    --routines \
    --triggers \
    --hex-blob \
    "$DB_NAME" | gzip -c > "$tmp" || fail 'the dump failed, no backup was written'

[ -s "$tmp" ] && dump_is_complete "$tmp" || fail 'the dump is incomplete, no backup was written'

mv -- "$tmp" "$dir/$name"
tmp=''

# Glob results are sorted, and the timestamp in the name makes that oldest first.
shopt -s nullglob
date_glob='[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]'
time_glob='[0-9][0-9][0-9][0-9][0-9][0-9]'
backups=("$dir/$prefix"-$date_glob-$time_glob.sql.gz)
for ((i = 0; i < ${#backups[@]} - keep; i++)); do
    rm -f -- "${backups[i]}"
done

size=$(wc -c < "$dir/$name")
printf 'Backup written: storage/backups/%s (%d bytes)\n' "$name" "$size"
