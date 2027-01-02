#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1485). A people_audit table from before
# 4.3.0 that has no rows also has to get its created_at_utc column: from migrate_people_audit_created_at_to_utc()
# itself, from migrate_people_audit_utc.php --apply and from uslims_upgrade.php --apply, whose check pass and
# migration ask people_audit_utc_migration_done() first. Four instances:
#   uslims3_E  the old table, no rows          uslims3_L  the old table, one row in local time (+02:00)
#   uslims3_N  the new table, one UTC row      uslims3_A  no people_audit table
# Steps 0 to 8 of uslims_upgrade.php need a whole host, so a copy of it jumps from the character set check to
# step 9's per-instance loop, as in tests/stage2_skip_db_test.sh, and runs only the instance migrations that need
# neither us3_sql nor common.
set -u
fail=0
ok()    { echo "ok   $1"; }
bad()   { echo "FAIL $1"; fail=1; }
is()    { [ "$1" = "$2" ] && ok "$3" || bad "$3: '$1', not '$2'"; }
added() { # $1 output, $2 what ran: it names the two tables that got the column, and no other
    is "$(grep -o 'Added the created_at_utc column to .*' "$1" | sort | tr '\n' ' ')" \
       "Added the created_at_utc column to uslims3_E.people_audit Added the created_at_utc column to uslims3_L.people_audit " \
       "$2 says which tables got the column"
}
not_added() { is "$(grep -c 'Added the created_at_utc column' "$1")" 0 "$2 does not say a column was added"; }
has()   { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3: no '$2'"; sed 's/^/  | /' "$1"; }; }

work=$(mktemp -d)
chmod 711 "$work"   # the server runs as mysql, with its datadir in here
mkdir "$work/db"
chown mysql: "$work/db"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
"$init" --user=mysql --datadir="$work/db" > "$work/init.log" 2>&1 || { echo "init failed"; tail "$work/init.log"; exit 1; }
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$server" --no-defaults --user=mysql --datadir="$work/db" --socket="$work/db/server.sock" --pid-file="$work/db/server.pid" \
    --bind-address=127.0.0.1 --port=3306 --skip-name-resolve --default-time-zone=+02:00 --log-error="$work/db/server.log" &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null' EXIT
Q="mysql --no-defaults --socket=$work/db/server.sock -uroot -N -B -e"
up=
for attempt in $(seq 1 60); do
    $Q 'SELECT 1' > /dev/null 2>&1 && { up=1; break; }
    sleep 1
done
[ -n "$up" ] || { echo "server did not start:"; tail -5 "$work/db/server.log"; exit 1; }
echo "MariaDB $($Q 'SELECT VERSION()'), PHP $(php -r 'echo PHP_VERSION;')"

# 'limited' can do all the migration needs except ALTER
$Q "CREATE USER 'lims'@'127.0.0.1' IDENTIFIED BY 'fixture'; GRANT ALL ON *.* TO 'lims'@'127.0.0.1';
    CREATE USER 'blind'@'127.0.0.1' IDENTIFIED BY 'fixture';
    GRANT INSERT ON uslims3_E.* TO 'blind'@'127.0.0.1';
    CREATE USER 'writer'@'127.0.0.1' IDENTIFIED BY 'fixture';
    GRANT SELECT, INSERT ON uslims3_E.* TO 'writer'@'127.0.0.1';
    CREATE USER 'limited'@'127.0.0.1' IDENTIFIED BY 'fixture';
    GRANT SELECT, INSERT, UPDATE, CREATE ON uslims3_E.* TO 'limited'@'127.0.0.1'" || exit 1
OLD="auditID INT AUTO_INCREMENT PRIMARY KEY, personID INT, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP"
fixtures() { # the four instances as they were before any migration
    $Q "DROP DATABASE IF EXISTS uslims3_E; DROP DATABASE IF EXISTS uslims3_L; DROP DATABASE IF EXISTS uslims3_N; DROP DATABASE IF EXISTS uslims3_A;
        CREATE DATABASE uslims3_E; CREATE DATABASE uslims3_L; CREATE DATABASE uslims3_N; CREATE DATABASE uslims3_A;
        CREATE TABLE uslims3_E.people_audit ( $OLD ) ENGINE=InnoDB;
        CREATE TABLE uslims3_L.people_audit ( $OLD ) ENGINE=InnoDB;
        INSERT INTO uslims3_L.people_audit ( personID, created_at ) VALUES ( 1, '2026-06-01 12:00:00' );
        CREATE TABLE uslims3_N.people_audit ( $OLD, created_at_utc TINYINT(1) NOT NULL DEFAULT 0 ) ENGINE=InnoDB;
        INSERT INTO uslims3_N.people_audit ( personID, created_at, created_at_utc ) VALUES ( 1, '2026-06-01 12:00:00', 1 )" || exit 1
}
column() { # $1 database: the flag column's type, NULL and default; empty without one
    $Q "SELECT CONCAT_WS( ' ', DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT ) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = '$1' AND TABLE_NAME = 'people_audit' AND COLUMN_NAME = 'created_at_utc'"
}
row()    { $Q "SELECT created_at, created_at_utc FROM $1.people_audit" | tr '\t' ' '; }
tables() { $Q "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$1' AND TABLE_NAME = 'people_audit'"; }
# How many statements of each kind that writes the server has been sent, refused ones and no-ops included
writes() { $Q "SHOW GLOBAL STATUS WHERE Variable_name IN ( 'Com_alter_table', 'Com_create_table', 'Com_insert', 'Com_update' )"; }
migrated() { # $1 what ran: the result on all four instances
    is "$(column uslims3_E)" "tinyint NO 0" "$1 adds created_at_utc to the empty table"
    is "$(row uslims3_L)" "2026-06-01 10:00:00 1" "$1 converts the old row once"
    is "$(row uslims3_N)" "2026-06-01 12:00:00 1" "$1 leaves the UTC row alone"
    is "$(tables uslims3_A)" 0 "$1 makes no people_audit where there is none"
}

utils=$work/utils
mkdir "$utils"
cp -R /repo/. "$utils" || exit 1
printf "<?php\n\$dbhost = '127.0.0.1';\n\$user = 'lims';\n\$passwd = 'fixture';\n" > "$utils/db_config.php"
chmod 600 "$utils/db_config.php"
cd "$utils" || exit 1

echo "-- the functions themselves"
cat > "$work/helper.php" <<'PHP'
<?php
## helper.php done|migrate user database: the answer is the last line
require 'utility.php';
mysqli_report( MYSQLI_REPORT_OFF );
list( , $what, $user, $db ) = $argv;
$h = mysqli_connect( '127.0.0.1', $user, 'fixture', $db );
$answer = $what === 'done' ? people_audit_utc_migration_done( $h, $db ) : migrate_people_audit_created_at_to_utc( $h, $db );
echo "\n", $answer ? 'true' : 'false', "\n";
PHP
helper() { php -d include_path="$utils" "$work/helper.php" "$@" > "$work/helper.out" 2>&1; tail -1 "$work/helper.out"; }
fixtures
is "$(helper done blind uslims3_E)" false "unreadable audit data is not an absent table"
is "$(helper migrate blind uslims3_E)" false "an unreadable table stops the migration"
has "$work/helper.out" "cannot read uslims3_E.people_audit" "the warning names the instance"
$Q "CREATE TABLE uslims3_A.peopleXaudit (id INT)" || exit 1
before=$(writes)
is "$(helper done lims uslims3_E)" false "the empty old table is not done"
is "$(helper done lims uslims3_L)" false "the old table with a row is not done"
is "$(helper done lims uslims3_N)" true "the new table is done"
is "$(helper done lims uslims3_A)" true "no table is done"
is "$(writes)" "$before" "asking sends no DDL and writes nothing"
for pass in first second; do
    for d in uslims3_E uslims3_L uslims3_N uslims3_A; do
        is "$(helper migrate lims $d)" true "the $pass migration of $d succeeds"
        is "$(helper done lims $d)" true "... and $d is then done"
    done
    migrated "the $pass direct call"
done

echo "-- an account without ALTER"
fixtures
is "$(helper migrate limited uslims3_E)" false "the migration reports the failure"
has "$work/helper.out" "grant it CREATE, ALTER and INSERT on uslims3_E.* and rerun" "... and says what to grant"
not_added "$work/helper.out" "the failed migration"
is "$(column uslims3_E)" "" "... the column is still missing"
is "$(helper done lims uslims3_E)" false "... and the table is still not done"
php migrate_people_audit_utc.php --apply --db-host 127.0.0.1 --db-name uslims3_E --db-user limited --db-pass fixture > "$work/sa-denied.out" 2>&1
is $? 1 "migrate_people_audit_utc.php --apply exits 1"
has "$work/sa-denied.out" "grant it CREATE, ALTER and INSERT on uslims3_E.* and rerun" "... and says what to grant"

# The host: each instance served from uslims3/<dbname>
useradd -m us3 2>/dev/null
WWW=/srv/www/htdocs
SQL_DIR=/home/us3/lims/database/sql
mkdir -p $WWW/common $SQL_DIR /home/us3/lims/etc
touch $SQL_DIR/us3.sql $SQL_DIR/us3_dispatch.sql $SQL_DIR/us3_procedures.sql   # only looked for: see the copy below
config() { # $1 database, $2 its account
    mkdir -p "$WWW/uslims3/$1"
    printf "<?php\n\$dbname = '%s';\n\$dbhost = '127.0.0.1';\n\$dbusername = '%s';\n\$dbpasswd = 'fixture';\n\$common_dir = '$WWW/common/';\n" \
        "$1" "$2" > "$WWW/uslims3/$1/config.php"
}
for d in uslims3_E uslims3_L uslims3_N uslims3_A; do config $d lims; done
chown -R us3: /home/us3/lims $WWW

echo "-- migrate_people_audit_utc.php"
fixtures
before=$(writes)
php migrate_people_audit_utc.php --check > "$work/sa-check.out" 2>&1
is $? 0 "--check exits 0"
has "$work/sa-check.out" "[todo] uslims3_E (uslims3_E)" "--check lists the empty old table"
has "$work/sa-check.out" "[ok] uslims3_A (uslims3_A)" "--check has nothing to do without the table"
is "$(writes)" "$before" "--check sends no DDL and writes nothing"
php migrate_people_audit_utc.php --apply > "$work/sa-apply.out" 2>&1
is $? 0 "--apply exits 0"
migrated "--apply"
added "$work/sa-apply.out" "--apply"
before=$(writes)
php migrate_people_audit_utc.php --apply > "$work/sa-again.out" 2>&1
is $? 0 "a second --apply exits 0"
is "$(grep -c '^\[ok\]' "$work/sa-again.out")" 4 "a second --apply finds all four done"
not_added "$work/sa-again.out" "a second --apply"
is "$(writes)" "$before" "a second --apply writes nothing"

echo "-- uslims_upgrade.php, step 9"
# Step 9 also checks for the row-version SQL on releases that ship it.
# Stub those inputs just like the other unrelated instance migrations.
expected=3
if grep -q "'instance_row_versions'" uslims_upgrade.php; then
    touch "$SQL_DIR"/us3_row_version_tables.tsv "$SQL_DIR"/us3_row_versions.sql \
          "$SQL_DIR"/us3_counter_reset.sql "$SQL_DIR"/us3_row_version_triggers.sql
    expected=4
fi
awk '
    /^\$stack = upgrade_stack_checkouts\(/ { print "goto fixture_step_nine;" }
    { sub( /\[ .(dispatch_instance_tables|instance_schema|instance_procedures|instance_row_versions). \]/, "[ \"fixture_none\" ]" ); print }
    /^\$dispatch_gfac_server = / {
        print "fixture_step_nine:"
        print "step( \"9. Per-instance catch-up (the test)\" );"
        print "$instance_configs = $inventory[ \"configs\" ]; $instance_paths = $inventory[ \"paths\" ];"
        print "$sql_dir = \"$us3_home/lims/database/sql\"; $dispatch_gfac_server = \"\";"
    }
' uslims_upgrade.php > upgrade_step9.php
[ "$(grep -c fixture_step_nine upgrade_step9.php)" = 2 ] && [ "$(grep -c fixture_none upgrade_step9.php)" = "$expected" ] \
    && ok "the copy of uslims_upgrade.php jumps to step 9" || { bad "the copy of uslims_upgrade.php: its anchors moved"; exit 1; }
upgrade() { php upgrade_step9.php "$1" --web-user us3 > "$2" 2>&1; }
todo="[todo ] uslims3_E (uslims3_E): migrate people_audit.created_at to UTC"
fixtures
before=$(writes)
upgrade --check "$work/up-check.out"
is $? 0 "--check exits 0"
has "$work/up-check.out" "$todo" "--check lists the empty old table"
is "$(writes)" "$before" "--check sends no DDL and writes nothing"
upgrade --apply "$work/up-apply.out"
rc=$?
is $rc 0 "--apply exits 0"
[ $rc = 0 ] || sed 's/^/  | /' "$work/up-apply.out"
migrated "--apply"
added "$work/up-apply.out" "--apply"
has "$work/up-apply.out" "2 change(s) made." "--apply counts the two old tables as its changes"
report=$(sed -n 's/^Report of this run: //p' "$work/up-apply.out")
sed -n '/^---- check pass ----$/,/^---- apply ----$/p' "$report" > "$work/up-pass.out"
has "$work/up-pass.out" "$todo" "--apply's own check pass lists the empty old table"
before=$(writes)
upgrade --apply "$work/up-again.out"
is $? 0 "a second --apply exits 0"
has "$work/up-again.out" "0 change(s) made." "a second --apply changes nothing"
not_added "$work/up-again.out" "a second --apply"
is "$(writes)" "$before" "a second --apply writes nothing"

# The first web write after upgrade supplies UTC and its flag, with no schema privileges.
mysql --no-defaults -h127.0.0.1 -uwriter -pfixture uslims3_E \
    -e "INSERT INTO people_audit (personID, created_at, created_at_utc) VALUES (1, UTC_TIMESTAMP(), 1)" \
    || bad "first audit write without ALTER"
is "$($Q 'SELECT created_at_utc FROM uslims3_E.people_audit')" 1 "the first web write is flagged UTC"
first_row=$(row uslims3_E)
upgrade --apply "$work/up-after-write.out"
is $? 0 "upgrade after first write exits 0"
is "$(row uslims3_E)" "$first_row" "upgrade preserves the first UTC timestamp"

fixtures
config uslims3_E limited
upgrade --apply "$work/up-denied.out"
is $? 1 "--apply with an account without ALTER exits 1"
has "$work/up-denied.out" "[FAIL ] uslims3_E (uslims3_E): people_audit.created_at was not migrated" "... failing that instance"
has "$work/up-denied.out" "grant it CREATE, ALTER and INSERT on uslims3_E.* and rerun" "... and saying what to grant"
is "$(row uslims3_L)" "2026-06-01 10:00:00 1" "... and still migrates the others"

[ $fail = 0 ] && echo "people_audit_utc_test: all passed" || echo "people_audit_utc_test: FAILURES"
exit $fail
