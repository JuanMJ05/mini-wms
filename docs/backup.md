# Backups

## What is backed up

The whole application database (`DB_NAME`): users, products, locations, stock
and its ledger, customers, orders and the received webhooks.

Not included:

- Uploaded files. The application has none.
- Logs (`storage/logs`) and sessions.
- `.env`. It holds the secrets and is not part of the database. Keep your own
  copy of it in a safe place; without it a restored system needs new secrets.
- The test database and the database server's users and grants.

A backup contains personal data (customer names, addresses, email addresses and
webhook payloads). Treat the files accordingly.

## Where backups go

`storage/backups/DATABASE-YYYYMMDD-HHMMSS.sql.gz`, with the time in UTC, for
example `mini_wms-20261223-210551.sql.gz`. `DATABASE` is `DB_NAME`, with every
character other than letters, digits and `_` replaced by `_`. The directory is
outside the web root and ignored by Git.

The scripts create files that only their owner can read. With Docker they run as
root in the `app` container, so on a Linux host you need `sudo` to read or copy
them. Docker Desktop does not apply these permissions to the project folder on
Windows (and may not on macOS), so protect the folder itself there.

## Running a backup

By hand, with the containers up:

```sh
docker compose exec app bash bin/backup.sh
```

It prints the file name and size. On failure it prints the reason, exits with a
non-zero code and leaves no new backup file.

From cron on a Docker host, add this line with `crontab -e` and adjust the
project path. The output goes to `storage/logs/backup.log`:

```
15 2 * * * cd /var/www/mini-wms && docker compose exec -T app bash bin/backup.sh >> storage/logs/backup.log 2>&1
```

On a plain server without Docker, use the backup line in
[docker/cron/crontab.example](../docker/cron/crontab.example), which mails
errors. The optional `scheduler` service does not take backups.

Check the date of the newest file from time to time. Nothing else tells you that
backups have stopped being made.

A backup does not stop the application. It reads one consistent snapshot. Do
not apply migrations while it runs. Only one backup or restore runs at a time.

## Retention

The newest 14 backups of each database are kept. Set `BACKUP_KEEP` in `.env` to
keep another number. Older files of the same database, named like the one above,
are deleted after a new backup has succeeded. A run also removes the partial
files (`.partial-*`) that a killed run left behind. Other files in the directory
are left alone. With one backup a day,
14 means two weeks. To keep a particular backup for longer, rename it or move
it elsewhere.

## Copies off the machine

A backup on the same disk as the database does not survive the loss of that
disk, so copy `storage/backups` to another machine on a schedule of your own;
this project does not do it for you.

## Restoring

A restore replaces everything in the target database. Whatever was written after
the backup was taken is lost.

1. Choose the file:

   ```sh
   ls -l storage/backups
   ```

2. Stop the application so nothing writes during the restore. The database keeps
   running. The second name is the optional scheduler, which also writes; it
   does no harm to name it when it is not in use.

   ```sh
   docker compose stop app scheduler
   ```

3. If the current data is still readable, back it up first. The new file counts
   towards the retention limit.

   ```sh
   docker compose run --rm --entrypoint bash app bin/backup.sh
   ```

4. Restore, replacing `FILE` with the chosen name. `--yes` is required because
   the target is the live database.

   ```sh
   docker compose run --rm --entrypoint bash app bin/restore.sh storage/backups/FILE --yes
   ```

5. Start the application again. On start it applies any migration newer than the
   backup.

   ```sh
   docker compose start app
   ```

   If you use the scheduler, start it again with
   `docker compose --profile scheduler up -d`.

6. Verify, as described below.

If the restore fails partway, the database is incomplete. Keep the application
stopped, fix the cause and run step 4 again.

On a new machine, set up the project as described in the README (with your saved
`.env`), copy the backup into `storage/backups` and follow the steps above.

## Verifying a restore

After a restore of the live database:

- Sign in and check that the latest orders and stock movements you expect are
  there.
- Check that the stock balances match the ledger. This query must return no
  rows:

  ```sql
  SELECT s.product_id, s.location_id, s.on_hand, COALESCE(SUM(m.on_hand_delta), 0) AS ledger
    FROM stock s
    LEFT JOIN stock_movements m ON m.product_id = s.product_id AND m.location_id = s.location_id
   GROUP BY s.product_id, s.location_id, s.on_hand
  HAVING s.on_hand <> ledger;
  ```

To test a backup without touching the live data, restore it into another
database and compare. The application's database user cannot create databases,
so create one and grant access to it as the database root user first. The drill
below shows the commands.

## Restore drill

Run this after changing the scripts or the database image, and every few months.

Last run: 2026-12-23, on Windows with Docker Desktop (Compose v5.1.4), from Git
Bash in the project directory, against the seeded demo database. Server: MariaDB
11.8.10. Client in the `app` image (Debian 13): `mariadb-dump` and `mariadb`
11.8.9. Result: the restored copy was identical to the source, 15 tables and 264
rows.

The commands below use the file name of that run; use yours. Do not use the
application between the backup and the comparison, or the two databases will
differ. Container start-up messages from Compose are left out of the output.

1. Back up:

   ```
   $ docker compose exec -T app bash bin/backup.sh
   Backup written: storage/backups/mini_wms-20261223-210551.sql.gz (7332 bytes)
   $ docker compose exec -T app ls -l storage/backups
   total 8
   -rw------- 1 root root 7332 Dec 23 21:05 mini_wms-20261223-210551.sql.gz
   ```

2. Create the scratch database and grant it to the application user, as the
   database root user. The password is read inside the `db` container and is
   never printed:

   ```
   $ docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot -e "CREATE DATABASE mini_wms_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL PRIVILEGES ON mini_wms_restore.* TO \"$MARIADB_USER\"@\"%\""'
   ```

3. Restore into it:

   ```
   $ docker compose run --rm --entrypoint bash app bin/restore.sh storage/backups/mini_wms-20261223-210551.sql.gz mini_wms_restore
   Restored storage/backups/mini_wms-20261223-210551.sql.gz into database mini_wms_restore
   ```

4. Compare the table list, the row count and checksum of every table, and the
   schema. The output is each table with its row count, then the same table with
   its checksum. `SAME` is only printed when all three comparisons match:

   ```
   $ docker compose exec -T db sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; for d in mini_wms mini_wms_restore; do mariadb -uroot -N $d -e "SHOW TABLES" > /tmp/t_$d; : > /tmp/c_$d; while read t; do mariadb -uroot -N $d -e "SELECT \"$t\", COUNT(*) FROM \`$t\`; CHECKSUM TABLE \`$t\`" | sed "s/^$d\.//" >> /tmp/c_$d; done < /tmp/t_$d; mariadb-dump -uroot --no-data --skip-comments --routines --triggers $d > /tmp/s_$d; done; diff /tmp/t_mini_wms /tmp/t_mini_wms_restore && diff /tmp/c_mini_wms /tmp/c_mini_wms_restore && diff /tmp/s_mini_wms /tmp/s_mini_wms_restore && cat /tmp/c_mini_wms && echo SAME'
   carrier_parcels    8
   carrier_parcels    2398452807
   customers          9
   customers          1842278767
   locations          13
   locations          2572603144
   login_attempts     0
   login_attempts     0
   order_allocations  19
   order_allocations  3071989847
   order_lines        22
   order_lines        629305023
   orders             14
   orders             2520648759
   products           12
   products           2016714890
   schema_migrations  17
   schema_migrations  1985299546
   shipment_events    25
   shipment_events    4062111958
   shipments          8
   shipments          1392104313
   stock              23
   stock              1491803150
   stock_movements    90
   stock_movements    2913582014
   users              2
   users              956255550
   webhook_events     2
   webhook_events     2411512427
   SAME
   ```

5. Check the stock ledger on the restored copy. No rows is the expected result:

   ```
   $ docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot mini_wms_restore -e "SELECT s.product_id, s.location_id, s.on_hand, COALESCE(SUM(m.on_hand_delta),0) AS ledger FROM stock s LEFT JOIN stock_movements m ON m.product_id=s.product_id AND m.location_id=s.location_id GROUP BY s.product_id, s.location_id, s.on_hand HAVING s.on_hand <> ledger"'
   ```

6. Check that the live database is not overwritten by accident:

   ```
   $ docker compose exec -T app bash bin/restore.sh storage/backups/mini_wms-20261223-210551.sql.gz
   restore.sh: mini_wms is the live database and would be overwritten, add --yes to go ahead
   ```

7. Drop the scratch database and its grant:

   ```
   $ docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot -e "DROP DATABASE mini_wms_restore; REVOKE ALL PRIVILEGES ON mini_wms_restore.* FROM \"$MARIADB_USER\"@\"%\""'
   ```

The same run also checked that:

- A restore over a database holding a table that is not in the backup removes
  that table.
- Of two backups started at the same moment, one ran and the other stopped with
  `backup.sh: another backup or restore is running`. So did a backup started
  while another container held the lock.
- With `BACKUP_KEEP=2`, three runs in a row each left the newest two files.
- A backup with a wrong password exited with code 1 and left no file:

  ```
  $ docker compose exec -T -e DB_PASSWORD=not-the-password app bash bin/backup.sh
  mariadb-dump: Got error: 1045: "Access denied for user 'mini_wms'@'172.23.0.3' (using password: YES)" when trying to connect
  backup.sh: the dump failed, no backup was written
  ```

The drill does not restore over the live database, so the stop and start of the
application in the steps under "Restoring" were not part of it.
