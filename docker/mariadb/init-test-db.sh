#!/bin/bash
# Runs once, when the data volume is first initialised.
set -e

MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_TEST_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON \`${DB_TEST_NAME}\`.* TO '${MARIADB_USER}'@'%';
SQL
