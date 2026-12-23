#!/usr/bin/env bash
# Usage: bin/restore.sh FILE.sql.gz [target database] [--yes]
# Replaces the contents of the target database (DB_NAME by default) with the
# backup. --yes is required when the target is DB_NAME. See docs/backup.md.
set -euo pipefail

# shellcheck source=bin/db-common.sh
. "$(dirname -- "${BASH_SOURCE[0]}")/db-common.sh"

usage='usage: bin/restore.sh FILE.sql.gz [target database] [--yes]'

confirmed=0
args=()
for arg in "$@"; do
    case $arg in
        --yes) confirmed=1 ;;
        -*) fail "$usage" ;;
        *) args+=("$arg") ;;
    esac
done
[ "${#args[@]}" -ge 1 ] && [ "${#args[@]}" -le 2 ] || fail "$usage"

trap clean_up_common EXIT
trap 'exit 130' HUP INT TERM

load_database_settings

file=${args[0]}
target=${args[1]:-$DB_NAME}

[ -f "$file" ] || fail "no such file: $file"
# The name goes into an SQL statement below.
[[ $target =~ ^[A-Za-z0-9_]+$ ]] || fail 'the target database name may only hold letters, digits and _'
if [ "$target" = "$DB_NAME" ] && [ "$confirmed" -ne 1 ]; then
    fail "$target is the live database and would be overwritten, add --yes to go ahead"
fi

client=$(command -v mariadb || command -v mysql) || fail 'the mariadb client is not installed'

# All checks run before anything in the target is touched.
"$client" "${DB_ARGS[@]}" --batch -e 'SELECT 1' "$target" > /dev/null \
    || fail "cannot open database $target: check that it exists, that the server is up and that DB_USER may use it"
gzip -t -- "$file" || fail "damaged archive: $file"
dump_is_complete "$file" || fail "not a complete dump: $file"

acquire_lock

# The dump only replaces the tables it contains. Tables added after the backup was
# taken would stay behind and make the next migration fail, so empty the target.
drops=$("$client" "${DB_ARGS[@]}" --batch --skip-column-names --raw -e \
    "SELECT CONCAT('DROP ', IF(table_type = 'VIEW', 'VIEW', 'TABLE'), ' IF EXISTS \`', table_name, '\`;')
       FROM information_schema.tables WHERE table_schema = '$target'") \
    || fail "cannot read database $target"

if [ -n "$drops" ]; then
    printf 'SET FOREIGN_KEY_CHECKS = 0;\n%s\n' "$drops" \
        | "$client" "${DB_ARGS[@]}" "$target" \
        || fail "cannot empty database $target"
fi

gzip -cd -- "$file" | "$client" "${DB_ARGS[@]}" "$target" \
    || fail "restore failed, database $target is incomplete"

printf 'Restored %s into database %s\n' "$file" "$target"
