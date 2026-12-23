# Shared by backup.sh and restore.sh. Source it, do not run it.

ROOT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
LOCK_DIR=''
OPTION_FILE=''

fail() {
    printf '%s: %s\n' "${0##*/}" "$*" >&2
    exit 1
}

trim() {
    local value=$1
    value=${value#"${value%%[![:space:]]*}"}
    printf '%s' "${value%"${value##*[![:space:]]}"}"
}

# Prints a setting from the environment, or else from .env. The file is read as
# text, the same way Core\Env reads it, so nothing in it is ever executed.
setting() {
    local name=$1 value line
    value=${!name-}
    if [ -z "$value" ] && [ -f "$ROOT/.env" ]; then
        while IFS= read -r line || [ -n "$line" ]; do
            line=$(trim "$line")
            case $line in
                '#'*) continue ;;
                *=*) ;;
                *) continue ;;
            esac
            [ "$(trim "${line%%=*}")" = "$name" ] || continue
            value=$(trim "${line#*=}")
            case $value in
                \"*\" | \'*\')
                    if [ "${#value}" -ge 2 ]; then
                        value=${value:1:${#value}-2}
                    fi
                    ;;
            esac
            break
        done < "$ROOT/.env"
    fi
    printf '%s' "$value"
}

# Sets DB_NAME and DB_ARGS. The password is handed to the clients in a temporary
# option file that only its owner can read: an argument would show in the process
# list, and with MYSQL_PWD the MariaDB client takes the login for passwordless
# and stops verifying the server certificate.
load_database_settings() {
    local host port user password
    host=$(setting DB_HOST)
    port=$(setting DB_PORT)
    user=$(setting DB_USER)
    DB_NAME=$(setting DB_NAME)
    password=$(setting DB_PASSWORD)
    [ -n "$host" ] || fail 'DB_HOST is not set'
    [ -n "$user" ] || fail 'DB_USER is not set'
    [ -n "$DB_NAME" ] || fail 'DB_NAME is not set'
    [ -n "$password" ] || fail 'DB_PASSWORD is not set'

    password=${password//\\/\\\\}
    password=${password//\"/\\\"}
    OPTION_FILE=$(mktemp)
    printf '[client]\npassword="%s"\n' "$password" > "$OPTION_FILE"

    # --defaults-file has to come first. With it no other option file is read, so
    # none can change the credentials or the format of the dump.
    DB_ARGS=(
        --defaults-file="$OPTION_FILE"
        --protocol=TCP
        --host="$host"
        --port="${port:-3306}"
        --user="$user"
        --default-character-set=utf8mb4
    )
}

# One lock for both scripts, so a dump is never taken in the middle of a restore.
# flock releases it when the script exits.
acquire_lock() {
    mkdir -p "$ROOT/storage/locks"
    if command -v flock > /dev/null 2>&1; then
        exec 9> "$ROOT/storage/locks/backup.lock"
        flock -n 9 || fail 'another backup or restore is running'
    else
        local dir="$ROOT/storage/locks/backup.lock.d"
        mkdir "$dir" 2> /dev/null \
            || fail "another backup or restore is running (if none is, remove $dir)"
        LOCK_DIR=$dir
    fi
}

# Removes what the two functions above leave behind.
clean_up_common() {
    if [ -n "$OPTION_FILE" ]; then
        rm -f -- "$OPTION_FILE"
    fi
    if [ -n "$LOCK_DIR" ]; then
        rmdir "$LOCK_DIR" 2> /dev/null || true
    fi
}

# The dump tools write this comment last, so a truncated dump does not have it.
dump_is_complete() {
    gzip -cd -- "$1" | tail -n 1 | grep -q '^-- Dump completed'
}
