#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1446). End to end on one server, as an
# upgrade runs it on a host still on the previous release:
#   1. dbupgrade stage1 exports every instance, one of them built from the previous release's us3.sql plus a
#      column that the release's us3.sql does not define, with data in it;
#   2. stage2 --skip-db that instance: it is left exactly as it was, and every other instance is rebuilt;
#   3. uslims_charset.php --convert-shared --apply, and the server's default switched to utf8mb4 (README step 8);
#   4. uslims_upgrade.php --check, then --apply: the instance inventory and the character set check, then step 9.
#      Steps 0 to 8 need a whole host (gridctl, Slurm, Apache, crontabs), so a copy of the script jumps from the
#      character set check to step 9's per-instance loop. dispatch_instance_tables needs common's
#      class/dispatch_schema.php, which the image does not have, so the copy runs no migration for it.
# Also the options themselves: --db and --skip-db together, an option with no dbhost after it (exit non-zero), a name
# not on the server, a name with no dump in the package, and no option at all (the preflight refuses the extra
# column, dropping nothing).
# Needs /us3_sql (the release's us3_sql) and /us3_sql_prev (the previous release's), which tests/run.sh mounts;
# skipped without /us3_sql, failed when /us3_sql is there without /us3_sql_prev.
set -u
if [ ! -f /us3_sql/us3.sql ]; then
    echo "note: no us3_sql mounts; tests/stage2_skip_db_test.sh is skipped"
    exit 0
fi
if [ ! -f /us3_sql_prev/us3.sql ]; then
    echo "FAIL /us3_sql is mounted but /us3_sql_prev has no us3.sql: tests/stage2_skip_db_test.sh cannot run"
    exit 1
fi
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has()   { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3: no '$2' in $(basename "$1")"; }; }
hasnt() { grep -qF -- "$2" "$1" && bad "$3: '$2' in $(basename "$1")" || ok "$3"; }

# Only the intentionally skipped instance should fail the schema check.
check_skipped_failure() {
    local log=$1 label=$2 count
    local -r marker='[FAIL'
    local -r expected="[FAIL ] uslims3_skip (uslims3_skip): not on this release's schema"
    count=$(grep -Fc -- "$marker" "$log")
    if [[ $count == 1 ]] && grep -qF -- "$expected" "$log"; then
        ok "$label: only the skipped instance failed the schema check"
    else
        bad "$label: expected only the skipped instance schema error, found ${count:-unknown} failure lines"
        grep -F -- "$marker" "$log"
    fi
}

work=$(mktemp -d)
chmod 711 "$work"   # the server runs as mysql, with its datadir in here
utils=$work/utils
cp -R /repo/. "$utils" || exit 1
rm -f "$utils"/dbupgrade/export-full-*.tar "$utils"/dbupgrade/my.cnf "$utils"/my.cnf "$utils"/db_config.php
out=$work/out
mkdir -p "$out"
echo UTC > /etc/timezone

# The server as on a host before the upgrade: latin1 by default, skip-name-resolve
db=$work/db
mkdir -p "$db"
chown mysql: "$db"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
"$init" --user=mysql --datadir="$db/data" > "$out/init.log" 2>&1 || { echo "init failed"; tail "$out/init.log"; exit 1; }
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
server_pid=
start_server() {
    "$server" --no-defaults --user=mysql --datadir="$db/data" --socket="$db/server.sock" --pid-file="$db/server.pid" \
        --bind-address=127.0.0.1 --port=3306 --skip-name-resolve --log-error="$db/server.log" "$@" &
    server_pid=$!
    for attempt in $(seq 1 60); do
        mysql --no-defaults --socket="$db/server.sock" -uroot -e 'SELECT 1' > /dev/null 2>&1 && return 0
        sleep 1
    done
    echo "server did not start:"; tail -5 "$db/server.log"; exit 1
}
trap 'kill "$server_pid" 2>/dev/null' EXIT
start_server
M="mysql --no-defaults --socket=$db/server.sock -uroot"
Q="$M -N -B -e"
echo "MariaDB $($Q 'SELECT VERSION()'), PHP $(php -r 'echo PHP_VERSION;')"
# 10.3's install already has root at 127.0.0.1, with no password
$M -e "CREATE USER IF NOT EXISTS 'root'@'127.0.0.1'; ALTER USER 'root'@'127.0.0.1' IDENTIFIED BY 'rootpw';
       GRANT ALL ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION" || exit 1

# The host: us3's ini and the release's us3_sql checkout; dbutils' db_config.php and dbupgrade/my.cnf
useradd -m us3 2>/dev/null
mkdir -p /home/us3/lims/database /home/us3/lims/etc
ln -sfn /us3_sql /home/us3/lims/database/sql
printf '[us3php]\npassword = us3phppw\n[gfac]\npassword = gfacpw\n' > /home/us3/lims/.us3lims.ini
printf "<?php\n\$dbhost = '127.0.0.1';\n\$user = 'root';\n\$passwd = 'rootpw';\n" > "$utils/db_config.php"
printf '[client]\nhost=127.0.0.1\nport=3306\npassword=rootpw\nmax_allowed_packet=256M\n[mysqldump]\nhost=127.0.0.1\nport=3306\npassword=rootpw\nmax_allowed_packet=256M\n' > "$utils/dbupgrade/my.cnf"
cp "$utils/dbupgrade/my.cnf" "$utils/my.cnf"   # dbutils' own, which uslims_db_schemas.php reads in stage1
chmod 600 "$utils/db_config.php" "$utils/dbupgrade/my.cnf" "$utils/my.cnf"
# stage1 compresses with pigz, which the image does not have
mkdir -p "$work/bin"
printf '#!/bin/sh\nexec gzip "$@"\n' > "$work/bin/pigz"
chmod +x "$work/bin/pigz"
export PATH="$work/bin:$PATH"

# The shared databases and the instances, from the previous release's us3_sql
for f in gfac/gfac.sql newus3/newus3.sql uslims3_global/global.sql us3_notice/us3_notice.sql; do
    ( cd "/us3_sql_prev/$(dirname $f)" && $M < "$(basename $f)" ) > "$out/shared.log" 2>&1 || { echo "loading $f failed"; cat "$out/shared.log"; exit 1; }
done
instance() { # $1 database, $2 its account
    $M -e "CREATE DATABASE $1" || exit 1
    ( cd /us3_sql_prev && $M "$1" < us3.sql && $M "$1" < us3_procedures.sql ) > "$out/$1.load" 2>&1 || { echo "loading $1 failed"; tail "$out/$1.load"; exit 1; }
    $M -e "INSERT INTO newus3.metadata (institution, inst_abbrev, dbname, dbuser, dbpasswd, dbhost, limshost, secure_user, secure_pw, admin_email, admin_pw, status)
           VALUES ('Test $1', 'T', '$1', '$2', '${2}pw', '127.0.0.1', 'localhost', '${2}_sec', '${2}secpw', 'admin@example.org', 'x', 'completed');
           GRANT ALL ON $1.* TO '$2'@'localhost' IDENTIFIED BY '${2}pw';
           GRANT ALL ON $1.* TO '$2'@'%' IDENTIFIED BY '${2}pw';
           GRANT EXECUTE ON $1.* TO '${2}_sec'@'%' IDENTIFIED BY '${2}secpw' REQUIRE SSL;
           GRANT ALL ON $1.* TO 'us3php'@'localhost' IDENTIFIED BY 'us3phppw';
           GRANT SELECT,INSERT,UPDATE ON $1.* TO 'gfac'@'localhost' IDENTIFIED BY 'gfacpw'" || exit 1
    # UTF-8 sent over a latin1 connection, as the pages write it: stage2 repairs it in the instances it rebuilds
    $M --default-character-set=latin1 "$1" -e "SET FOREIGN_KEY_CHECKS=0;
           INSERT INTO rawData (rawDataGUID, label, comment, experimentID, solutionID, channelID) VALUES (UUID(), 'r1', 'caf$(printf '\xc3\xa9')', 1, 1, 1);
           INSERT INTO people_audit (personID, action, created_at) VALUES (1, 'CREATE', '2026-06-01 12:00:00')" || exit 1
}
instance uslims3_a ua
instance uslims3_b ub
instance uslims3_skip us
# The skipped instance: a column from a us3_sql branch that is not merged, holding data, and a routine of its own
$M uslims3_skip -e "ALTER TABLE rawData ADD asciiDescription VARCHAR(240) NULL;
       UPDATE rawData SET asciiDescription = 'work in progress';
       CREATE PROCEDURE skip_own_routine() SELECT asciiDescription FROM rawData" || exit 1

DUMP="mysqldump --defaults-file=$utils/dbupgrade/my.cnf -u root --skip-dump-date --routines --triggers --events uslims3_skip"
snapshot() { # what stage2 must leave alone: the database, its accounts' grants, its metadata row
    $DUMP
    $Q "SELECT * FROM mysql.db WHERE Db LIKE 'uslims3%skip' ORDER BY User, Host"
    for a in "'us'@'localhost'" "'us'@'%'" "'us_sec'@'%'"; do $Q "SHOW GRANTS FOR $a"; done
    $Q "SELECT * FROM newus3.metadata WHERE dbname = 'uslims3_skip'"
}
snapshot > "$out/skip.before"

## 1. stage1 exports every instance
cd "$utils/dbupgrade" || exit 1
php stage1_export_dbinsts.php testhost > "$out/stage1.out" 2>&1
rc=$?
[ $rc = 0 ] && [ -f export-full-testhost.tar ] && ok "stage1 exports every instance (exit 0)" || { bad "stage1 (exit $rc)"; tail -20 "$out/stage1.out"; exit 1; }
for d in uslims3_a uslims3_b uslims3_skip; do
    tar tf export-full-testhost.tar | grep -qx "export-testhost-$d.sql.gz" && ok "the package has $d's dump" || bad "the package has $d's dump"
done

stage2() { # the options and dbhost; the y/n answers on stdin
    printf 'y\ny\ny\ny\n' | php stage2_import_dbinsts.php "$@" > "$out/stage2.out" 2>&1
}
dbs() { $Q "SHOW DATABASES LIKE 'uslims3_%'" | sort | tr '\n' ' '; }
dbs_before=$(dbs)

## The options
php stage2_import_dbinsts.php --help > "$out/help.out" 2>&1
has "$out/help.out" "--skip-db              : leave this db exactly as it is" "--help names --skip-db"
has "$out/help.out" "upgraded stays on its old schema and character set, with its double-encoded text" "--help says what a skipped db keeps"
ls -d import-testhost-* > /dev/null 2>&1 && rm -rf import-testhost-*
stage2 --db uslims3_a --skip-db uslims3_skip testhost
rc=$?
[ $rc != 0 ] && grep -q "cannot be combined" "$out/stage2.out" && ! grep -q "PHP" "$out/stage2.out" && ! ls -d import-testhost-* > /dev/null 2>&1 \
    && ok "--db with --skip-db is refused before anything is made (exit $rc)" || { bad "--db with --skip-db (exit $rc)"; cat "$out/stage2.out"; }
for args in "--skip-db" "--bogus testhost"; do
    stage2 $args
    rc=$?
    [ $rc != 0 ] && grep -q -E "requires an argument|Unknown option" "$out/stage2.out" && grep -q "^usage:" "$out/stage2.out" && ! grep -q "PHP" "$out/stage2.out" \
        && ! ls -d import-testhost-* > /dev/null 2>&1 && ok "stage2 $args: refused with the usage (exit $rc)" || { bad "stage2 $args (exit $rc)"; cat "$out/stage2.out"; }
done
# An option with no dbhost after it (or too many arguments) is an error, so a script running stage2 stops there
for args in "--db uslims3_a" "--skip-db uslims3_skip" "--skip-db uslims3_skip testhost ../db_config.php extra"; do
    stage2 $args
    rc=$?
    [ $rc != 0 ] && grep -q "need dbhost {config_file} after them" "$out/stage2.out" && grep -q "^usage:" "$out/stage2.out" && ! grep -q "PHP" "$out/stage2.out" \
        && ! ls -d import-testhost-* > /dev/null 2>&1 && [ "$(dbs)" = "$dbs_before" ] \
        && ok "stage2 $args: refused with the usage, nothing made (exit $rc)" || { bad "stage2 $args (exit $rc)"; cat "$out/stage2.out"; }
done
# Without an option, a bare command still prints the usage and exits 0, as it always has
php stage2_import_dbinsts.php > "$out/stage2.out" 2>&1
rc=$?
[ $rc = 0 ] && grep -q "^usage:" "$out/stage2.out" && ok "stage2 with no arguments prints the usage (exit 0, unchanged)" || { bad "stage2 with no arguments (exit $rc)"; cat "$out/stage2.out"; }
stage2 --skip-db uslims3_nosuch testhost
rc=$?
[ $rc != 0 ] && grep -q "not a uslims3_% database on this server: uslims3_nosuch" "$out/stage2.out" \
    && [ -z "$(ls import-testhost-*/ 2>/dev/null)" ] && [ "$(dbs)" = "$dbs_before" ] \
    && ok "a name not on the server is refused before the package is extracted (exit $rc)" || { bad "a name not on the server (exit $rc)"; cat "$out/stage2.out"; }
rm -rf import-testhost-*
$M -e "CREATE DATABASE uslims3_extra"
sleep 1
stage2 --db uslims3_extra testhost
rc=$?
[ $rc != 0 ] && grep -q "no dump in export-full-testhost.tar for: uslims3_extra" "$out/stage2.out" && ! grep -q "Dropping" "$out/stage2.out" \
    && ok "a name with no dump in the package is refused, dropping nothing (exit $rc)" || { bad "a name with no dump in the package (exit $rc)"; cat "$out/stage2.out"; }
$M -e "DROP DATABASE uslims3_extra"
rm -rf import-testhost-*
sleep 1
stage2 testhost
rc=$?
cp "$out/stage2.out" "$out/stage2-no-option.out"
[ $rc != 0 ] && grep -q "uslims3_skip: not in the imported schema: rawData.asciiDescription" "$out/stage2.out" \
    && grep -q "ERRORS (nothing was dropped)" "$out/stage2.out" && [ "$(dbs)" = "$dbs_before" ] \
    && ok "without an option, the preflight refuses the extra column, dropping nothing (exit $rc)" || { bad "stage2 without an option (exit $rc)"; tail -20 "$out/stage2.out"; }
hasnt "$out/stage2.out" "skipping" "without an option, nothing is said about skipping"
rm -rf import-testhost-*
snapshot > "$out/skip.refused"
cmp -s "$out/skip.before" "$out/skip.refused" && ok "the refused runs left the instance as it was" || { bad "the refused runs changed the instance"; diff "$out/skip.before" "$out/skip.refused" | head; }

## 2. stage2 --skip-db
sleep 1
stage2 --skip-db uslims3_skip testhost
rc=$?
cp "$out/stage2.out" "$out/stage2-skip.out"
S=$out/stage2-skip.out
[ $rc = 0 ] && ok "stage2 --skip-db uslims3_skip finishes (exit 0)" || { bad "stage2 --skip-db (exit $rc)"; tail -30 "$S"; }
[ "$(grep -n 'skipping 1, left exactly as they are' "$S" | cut -d: -f1)" -lt "$(grep -n 'Checking for valid metadata' "$S" | cut -d: -f1)" ] 2>/dev/null \
    && grep -A2 'skipping 1, left exactly as they are' "$S" | grep -qx 'uslims3_skip' \
    && ok "the start names the skipped instance, before any check" || { bad "the start names the skipped instance"; head -30 "$S"; }
for d in uslims3_a uslims3_b; do
    grep -q "Dropping dbinstance: $d" "$S" && grep -q "Creating dbinstance: $d" "$S" && ok "$d is dropped and rebuilt" || bad "$d is dropped and rebuilt"
done
grep -E "uslims3_skip" "$S" | grep -v -E "^uslims3_skip$|uslims3_skip: skipped, left as it was|Left untouched this run: uslims3_skip" > "$out/skip-lines"
[ ! -s "$out/skip-lines" ] && ok "uslims3_skip appears only in the skip lines (not dropped, created, granted, checked or verified)" || { bad "uslims3_skip appears elsewhere"; cat "$out/skip-lines"; }
has "$S" "uslims3_skip: skipped, left as it was; no record counts to verify" "the record counts report it as skipped"
grep -q "^ERROR" "$S" && bad "an ERROR line in stage2's output" || ok "no ERROR line in stage2's output"
tail -3 "$S" | grep -q "^Left untouched this run: uslims3_skip$" && ok "the end names the skipped instance" || { bad "the end names the skipped instance"; tail -5 "$S"; }
snapshot > "$out/skip.after"
cmp -s "$out/skip.before" "$out/skip.after" \
    && ok "the skipped instance is unchanged: schema, rows, routines, its accounts' grants and its metadata row" || { bad "the skipped instance changed"; diff "$out/skip.before" "$out/skip.after" | head -20; }
cs() { $Q "SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$1'"; }
[ "$(cs uslims3_skip)" = latin1 ] && [ "$(cs uslims3_a)" = utf8mb4 ] && [ "$(cs uslims3_b)" = utf8mb4 ] \
    && ok "the rebuilt instances are utf8mb4, the skipped one still latin1" || bad "character sets: a $(cs uslims3_a), b $(cs uslims3_b), skip $(cs uslims3_skip)"
# The same five bytes in both; the rebuilt instance reads them as four characters, the skipped one as five (double-encoded)
text() { $Q "SELECT CONCAT(HEX(comment), ' ', CHAR_LENGTH(comment)) FROM $1.rawData"; }
[ "$(text uslims3_a)" = "636166C3A9 4" ] && [ "$(text uslims3_skip)" = "636166C3A9 5" ] \
    && ok "the rebuilt instance's text is repaired; the skipped one's is still UTF-8 stored in latin1" || bad "text: a $(text uslims3_a), skip $(text uslims3_skip)"
[ "$($Q "SELECT asciiDescription FROM uslims3_skip.rawData")" = "work in progress" ] && ok "the skipped instance keeps its column's data" || bad "the skipped instance's column data"
[ "$($Q "SHOW TABLES IN uslims3_a LIKE 'autoflowAnalysisVelMwl'")" = autoflowAnalysisVelMwl ] && [ -z "$($Q "SHOW TABLES IN uslims3_skip LIKE 'autoflowAnalysisVelMwl'")" ] \
    && ok "the rebuilt instances have the release's tables; the skipped one does not" || bad "the release's tables"

## stage2 --db: only the named instance
rm -rf import-testhost-*
sleep 1
stage2 --db uslims3_b testhost
rc=$?
cp "$out/stage2.out" "$out/stage2-db.out"
D=$out/stage2-db.out
[ $rc = 0 ] && grep -q "Creating dbinstance: uslims3_b" "$D" && ! grep -q -E "(Dropping|Creating) dbinstance: uslims3_(a|skip)" "$D" \
    && grep -q "^Left untouched this run: uslims3_a uslims3_skip$" "$D" \
    && grep -q "^Any of these not yet upgraded is still on its old schema" "$D" \
    && ok "stage2 --db uslims3_b rebuilds only uslims3_b, naming the others as left untouched this run (exit $rc)" || { bad "stage2 --db (exit $rc)"; tail -20 "$D"; }
snapshot > "$out/skip.after-db"
cmp -s "$out/skip.before" "$out/skip.after-db" && ok "... and leaves the skipped instance as it was" || bad "stage2 --db changed the skipped instance"

## 3. README step 8: the shared databases, then the server's default
cd "$utils" || exit 1
php uslims_charset.php --convert-shared --apply > "$out/convert-shared.out" 2>&1
rc=$?
[ $rc = 0 ] && ok "uslims_charset.php --convert-shared --apply (exit 0)" || { bad "--convert-shared --apply (exit $rc)"; tail -20 "$out/convert-shared.out"; }
kill "$server_pid"; wait "$server_pid"
start_server --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci
[ "$($Q 'SELECT @@character_set_server')" = utf8mb4 ] && ok "the server's default is utf8mb4" || bad "the server's default"

## 4. uslims_upgrade.php: the inventory and the character set check, then step 9
mkdir -p /srv/www/htdocs/common /srv/www/htdocs/uslims3
for spec in uslims3_a:ua uslims3_b:ub uslims3_skip:us; do
    d=${spec%%:*}; a=${spec#*:}
    mkdir -p "/srv/www/htdocs/uslims3/$d"
    printf "<?php\n\$dbname = '%s';\n\$dbhost = '127.0.0.1';\n\$dbusername = '%s';\n\$dbpasswd = '%spw';\n\$common_dir = '/srv/www/htdocs/common/';\n" "$d" "$a" "$a" \
        > "/srv/www/htdocs/uslims3/$d/config.php"
done
chown -R us3: /home/us3/lims /srv/www/htdocs
awk '
    /^\$stack = upgrade_stack_checkouts\(/ { print "goto fixture_step_nine;" }
    { sub( /\[ .dispatch_instance_tables. \]/, "[ \"fixture_none\" ]" ); print }
    /^\$dispatch_gfac_server = / {
        print "fixture_step_nine:"
        print "step( \"9. Per-instance catch-up (the test: steps 0 to 8, the host migrations and dispatch_instance_tables skipped)\" );"
        print "$instance_configs = $inventory[ \"configs\" ]; $instance_paths = $inventory[ \"paths\" ];"
        print "$sql_dir = \"$us3_home/lims/database/sql\"; $dispatch_gfac_server = \"\";"
    }
' uslims_upgrade.php > upgrade_step9.php
[ "$(grep -c fixture_step_nine upgrade_step9.php)" = 2 ] && [ "$(grep -c fixture_none upgrade_step9.php)" = 1 ] \
    && ok "the copy of uslims_upgrade.php jumps to step 9" || { bad "the copy of uslims_upgrade.php: its anchors moved"; exit 1; }

php upgrade_step9.php --check --web-user us3 > "$out/check.out" 2>&1
rc=$?
C=$out/check.out
hasnt "$C" "step 8 of README.md" "--check: the character set check passes with the skipped latin1 instance"
grep -q "Per-instance catch-up (the test" "$C" && ok "--check reaches step 9" || { bad "--check reaches step 9 (exit $rc)"; tail -20 "$C"; }
for d in uslims3_a uslims3_b; do
    has "$C" "[ok   ] $d ($d): has this release's tables, columns and enum values (us3.sql)" "--check: $d is on the release's schema"
done
check_skipped_failure "$C" "--check"
[ $rc = 1 ] && grep -q "^SUMMARY failures=1 .*instance_failures=1$" "$C" && ok "--check exits 1, SUMMARY failures=1 instance_failures=1" || { bad "--check exit $rc, $(grep ^SUMMARY "$C")"; }

php upgrade_step9.php --apply --web-user us3 > "$out/apply.out" 2>&1
rc=$?
A=$out/apply.out
grep -q "Per-instance catch-up (the test" "$A" && ok "--apply is not refused by the FAIL and reaches step 9" || { bad "--apply reaches step 9 (exit $rc)"; tail -20 "$A"; }
check_skipped_failure "$A" "--apply"
[ $rc = 1 ] && grep -q "^SUMMARY failures=1 .*instance_failures=1$" "$A" && ok "--apply exits 1, SUMMARY failures=1 instance_failures=1" || bad "--apply exit $rc, $(grep ^SUMMARY "$A")"
hasnt "$A" "Finish the upgrade in this order" "--apply prints no closing steps after the FAIL"
[ "$($Q "SELECT created_at_utc FROM uslims3_skip.people_audit")" = 1 ] && ok "--apply converted the skipped instance's people_audit to UTC in place" \
    || { bad "the skipped instance's people_audit"; grep -i "uslims3_skip" "$A"; }
[ "$($Q "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = 'uslims3_skip' AND ROUTINE_NAME = 'skip_own_routine'")" = 1 ] \
    && [ "$($Q "SELECT asciiDescription FROM uslims3_skip.rawData")" = "work in progress" ] \
    && ok "--apply loaded no routines into the skipped instance: its own is still there, and its column's data" || bad "the skipped instance's routine or data after --apply"

## uslims_db_checks.php --check-optima-profiles, on its own and from step 10: read-only, a note at most.
$Q "INSERT INTO uslims3_a.instrument (instrumentID, labID, name, opsys1, opsys2, opsys3, chromaticAB)
    SELECT 901, MIN(labID), 'Optima 1', 'UV/visible', '(not installed)', '(not installed)', '(190,0) (190,0)' FROM uslims3_a.lab"
finding="uslims3_a: instrument 901 (Optima 1): entry 2 should be 191 nm with one number"
php uslims_db_checks.php --check-optima-profiles > "$out/profiles.out" 2>&1
rc=$?
[ $rc = 0 ] && grep -qF "invalid: $finding" "$out/profiles.out" && grep -q " checked, 1 invalid Optima calibration profile" "$out/profiles.out" \
    && ok "uslims_db_checks.php lists the invalid profile" || { bad "uslims_db_checks.php --check-optima-profiles (exit $rc)"; cat "$out/profiles.out"; }
php uslims_db_checks.php --check-optima-profiles --db uslims3_b > "$out/profiles.out" 2>&1 \
    && grep -q "^1 db(s) checked, 0 invalid" "$out/profiles.out" && ok "--db checks only that one" || { bad "--db uslims3_b"; cat "$out/profiles.out"; }
php uslims_db_checks.php --check-optima-profiles --fix > "$out/profiles.out" 2>&1 && bad "--fix is accepted with it" || ok "--fix is refused with it"
php upgrade_step9.php --check --web-user us3 > "$out/check.out" 2>&1
has "$C" "[note ] Optima calibration: $finding" "step 10 notes the invalid profile"
check_skipped_failure "$C" "invalid Optima profile"
[ "$($Q "SELECT chromaticAB FROM uslims3_a.instrument WHERE instrumentID = 901")" = "(190,0) (190,0)" ] \
    && ok "the profile is unchanged" || bad "the profile was changed"

exit $fail
