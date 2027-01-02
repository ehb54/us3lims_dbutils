#!/bin/bash
# Run by tests/run.sh inside a test container, as root (uslims_permissions.php requires root), with
# us3_sql at /us3_sql. ultrascan-tickets#1447: older timestamp2UTC() definitions read mysql.time_zone_name
# with its definer's privileges, and uslims_upgrade.php's step 9 loads the stored procedures with the
# instance's own account, which had no privilege there. Against a throwaway MariaDB with
# skip-name-resolve, no PAM and a global time zone of +02:00, first without the server's time zone
# tables, then with them loaded. Step 9 is its migration (migrations/4.3.0_instance_procedures.php)
# run as uslims_upgrade.php runs it, with uslims_upgrade.php's own report(), report_input() and
# time_zone_grants_remedy().
set -u
if [ ! -f /us3_sql/us3_procedures.sql ]; then
    echo "note: no us3_sql at /us3_sql; tests/time_zone_grants_test.sh is skipped"
    exit 0
fi
fixture=$(mktemp -d)
cp -R /repo/. "$fixture" || exit 1
dbdir=$(mktemp -d)
chown mysql: "$dbdir"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$init" --user=mysql --datadir="$dbdir" > /var/tmp/tz-grants-init.log 2>&1 || { tail /var/tmp/tz-grants-init.log; exit 1; }
SOCK="$dbdir/server.sock"
SPID=
start() {
    "$server" --no-defaults --user=mysql --datadir="$dbdir" --socket="$SOCK" --pid-file="$dbdir/server.pid" \
        --bind-address=127.0.0.1 --port=3306 --skip-name-resolve --default-time-zone=+02:00 \
        --log-error="$dbdir/server.log" &
    SPID=$!
    for attempt in $(seq 1 60); do
        mysql --no-defaults --socket="$SOCK" -uroot -e 'SELECT 1' > /dev/null 2>&1 && return 0
        sleep 1
    done
    echo "server did not start:"; tail -5 "$dbdir/server.log"; exit 1
}
stop() { kill "$SPID"; wait "$SPID" 2>/dev/null; }
trap 'kill "$SPID" 2>/dev/null || true' EXIT
sql() { mysql --no-defaults --socket="$SOCK" -uroot -N -B -e "$1"; }
# as user password db statement: over the socket, as that account. stderr goes to /var/tmp/as.err.
as() { mysql --no-defaults --socket="$SOCK" -u"$1" -p"$2" -N -B "$3" -e "$4" 2>/var/tmp/as.err; }

start
echo "MariaDB $(sql 'SELECT VERSION()'), PHP $(php -r 'echo PHP_VERSION;')"
# Instance uslims3_tz with its accounts as instance_grants.php made them before #1447: ALL on the
# instance's database at localhost and '%', us3php's ALL, and a desktop user with EXECUTE only.
sql "CREATE DATABASE uslims3_tz" || exit 1
( cd /us3_sql && mysql --no-defaults --socket="$SOCK" -uroot uslims3_tz < us3.sql ) || exit 1
for h in localhost %; do
    sql "GRANT ALL ON uslims3_tz.* TO 'uslims3_tz_user'@'$h' IDENTIFIED BY 'tz-pw'" || exit 1
done
sql "GRANT ALL ON uslims3_tz.* TO 'us3php'@'localhost' IDENTIFIED BY 'us3php-pw';
     GRANT EXECUTE ON uslims3_tz.* TO 'reader'@'localhost' IDENTIFIED BY 'reader-pw';
     CREATE DATABASE uslims3_tz2;
     CREATE USER 'permadmin'@'127.0.0.1' IDENTIFIED BY 'permadmin-pw';
     GRANT ALL PRIVILEGES ON *.* TO 'permadmin'@'127.0.0.1' WITH GRANT OPTION" || exit 1
# Triggers load with the routines, so both instances need tables.
( cd /us3_sql && mysql --no-defaults --socket="$SOCK" -uroot uslims3_tz2 < us3.sql ) || exit 1
# An account at a host name, made before a restart, so that the server ignores it, as on hosts that
# older roles set up.
sql "CREATE USER 'hn'@'db.example.org' IDENTIFIED BY 'hn-pw'" 2>&1 | grep -v -i warning
stop
start
cat > "$fixture/db_config.php" <<'PHP'
<?php
$dbhost = '127.0.0.1';
$user   = 'permadmin';
$passwd = 'permadmin-pw';
PHP
chmod 600 "$fixture/db_config.php"

# uslims_upgrade.php's own functions for step 9's reports, in the fixture so that the remedy names it.
{ echo '<?php'; awk '/^function (report|report_input|reason|apply_log_text|time_zone_grants_remedy)\(/,/^}/' "$fixture/uslims_upgrade.php"; } \
    > "$fixture/upgrade_funcs.php"
cat > /var/tmp/tzlib.php <<PHP
<?php
mysqli_report( MYSQLI_REPORT_OFF );
require '$fixture/utility.php';
require '$fixture/migrations.php';
require '$fixture/upgrade_funcs.php';
require '$fixture/instance_grants.php';
\$failures = \$pending = \$needs_input = \$changes = 0;
\$sock = '$SOCK';
function instance( \$db, \$user, \$pw ) {
    global \$sock;
    \$conn = mysqli_connect( 'localhost', \$user, \$pw, \$db, 0, \$sock );
    if ( !\$conn ) { echo "cannot connect to \$db as \$user\n"; exit( 2 ); }
    return [ \$conn, [ 'dbname' => \$db, 'dbhost' => 'localhost', 'dbusername' => \$user, 'dbpasswd' => \$pw ] ];
}
PHP
# step9.php check|apply db user password: step 9's procedures migration, as uslims_upgrade.php runs it.
cat > /var/tmp/step9.php <<'PHP'
<?php
require '/var/tmp/tzlib.php';
list( , $mode, $db, $user, $pw ) = $argv;
list( $conn, $cfg ) = instance( $db, $user, $pw );
run_instance_migrations( $conn, $db, '4.3.0', $mode === 'apply',
    [ 'label' => 'tz', 'cfg' => $cfg, 'sql_dir' => '/us3_sql', 'sql_missing' => [],
      'mysql_options' => '--socket=' . escapeshellarg( $sock ) ], [ 'instance_procedures' ] );
echo "failures=$failures pending=$pending needs_input=$needs_input changes=$changes\n";
PHP
# oldload.php db user password: what step 9 did before #1447, loading the procedures with the
# instance's account whatever it can read, and recording them as this release's.
cat > /var/tmp/oldload.php <<'PHP'
<?php
require '/var/tmp/tzlib.php';
list( , $db, $user, $pw ) = $argv;
list( $conn, $cfg ) = instance( $db, $user, $pw );
$want = release_procedures_checksum( '/us3_sql' );
list( $ok, $why ) = load_instance_procedures( $cfg, '/us3_sql', function () use ( $conn, $db, $want ) {
    return instance_procedures_marker( $want, instance_routines( $conn, $db ) );
}, '--socket=' . escapeshellarg( $sock ) );
echo $ok ? "loaded\n" : "failed: $why\n";
exit( $ok ? 0 : 1 );
PHP
# stage2.php: dbupgrade stage2's and dbmigrate stage3's grants (instance_grants.php) for uslims3_tz2,
# then the procedures loaded with its account, as step 9 loads them.
cat > /var/tmp/stage2.php <<'PHP'
<?php
require '/var/tmp/tzlib.php';
$root = mysqli_connect( 'localhost', 'root', '', '', 0, $sock );
$meta = (object) [ 'dbuser' => 'uslims3_tz2_user', 'dbpasswd' => 'tz2-pw', 'secure_user' => 'uslims3_tz2_sec', 'secure_pw' => 'tz2-sec-pw' ];
$errors = apply_instance_grants( $root, [ 'uslims3_tz2' => $meta ], 'us3php-pw', 'gfac-pw' );
if ( $errors !== '' ) { echo "grants failed:\n$errors"; exit( 1 ); }
list( $conn, $cfg ) = instance( 'uslims3_tz2', 'uslims3_tz2_user', 'tz2-pw' );
list( $ok, $why ) = load_instance_procedures( $cfg, '/us3_sql', 'test', '--socket=' . escapeshellarg( $sock ) );
echo $ok ? "granted and loaded\n" : "load failed: $why\n";
exit( $ok ? 0 : 1 );
PHP

fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has() { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3: no '$2' in:"; sed 's/^/       /' "$1"; }; }
hasnt() { grep -qF -- "$2" "$1" && { bad "$3: '$2' in:"; sed 's/^/       /' "$1"; } || ok "$3"; }
perm() { ( cd "$fixture" && php uslims_permissions.php "$@" db_config.php ) > /var/tmp/perm.out 2>&1; }
step9() { php /var/tmp/step9.php "$1" uslims3_tz uslims3_tz_user tz-pw > /var/tmp/step9.out 2>&1; }
definer() { sql "SELECT DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = '$1' AND ROUTINE_NAME = 'timestamp2UTC'"; }
tz_granted() { sql "SHOW GRANTS FOR '$1'@'$2'" | grep -c 'ON `mysql`.`time_zone_name`'; }
revoke_tz() { for h in localhost %; do sql "REVOKE SELECT ON mysql.time_zone_name FROM 'uslims3_tz_user'@'$h'" 2>/dev/null; done; }
remedy="as root, in $fixture, run php uslims_permissions.php --time-zone-grants --time-zone-grants-fix (it grants the instance accounts SELECT on mysql.time_zone_name), then rerun"
ts="'2026-07-01 12:00:00'"
utc="2026-07-01 10:00:00"

sql "SHOW PLUGINS" | grep -qi '^pam' && bad "the server has PAM loaded; this test needs a server without it" || ok "the server has no PAM loaded"

# $1: "without" or "with" the time zone tables; $2: what timestamp2UTC() gives before config() has
# set @UTC_DIFF (NULL from its fallback; the conversion itself with the tables).
phase() {
    local tables=$1 before_config=$2 out
    echo "-- $tables the server's time zone tables"
    revoke_tz
    [ "$(tz_granted uslims3_tz_user localhost)$(tz_granted uslims3_tz_user %)" = 00 ] \
        && ok "($tables) the instance's accounts have no privilege on mysql.time_zone_name" || bad "($tables) setup: a time zone grant is left"

    # A host that step 9 upgraded before this fix.
    php /var/tmp/oldload.php uslims3_tz uslims3_tz_user tz-pw > /var/tmp/oldload.out 2>&1 \
        && ok "($tables) the procedures load with the instance's account, as step 9 loaded them" || { bad "($tables) old load:"; cat /var/tmp/oldload.out; }
    [ "$(definer uslims3_tz)" = "uslims3_tz_user@localhost" ] && ok "($tables) the instance's account defines timestamp2UTC()" || bad "($tables) definer: $(definer uslims3_tz)"
    # The access release uses CONVERT_TZ to avoid touching a nontransactional
    # system table inside a savepoint. Older definitions require a direct grant.
    if grep -Eiq '^[[:space:]]*FROM[[:space:]]+mysql\.time_zone_name' /us3_sql/us3_procedures.sql; then
        for u in "uslims3_tz_user tz-pw" "reader reader-pw"; do
            set -- $u
            if as "$1" "$2" uslims3_tz "SELECT timestamp2UTC($ts)" > /dev/null; then
                bad "($tables) timestamp2UTC() ran for $1 without the grant"
            else
                grep -q "ERROR 1142.*time_zone_name" /var/tmp/as.err && ok "($tables) without the grant, timestamp2UTC() called by $1 fails with error 1142 on mysql.time_zone_name" \
                    || { bad "($tables) $1's error:"; cat /var/tmp/as.err; }
            fi
        done

        # uslims_upgrade.php --check reports that host.
        step9 check
        has /var/tmp/step9.out "[ok   ] tz (uslims3_tz): stored procedures are this release's" "($tables) step 9 sees the procedures as this release's"
        has /var/tmp/step9.out "[input] tz (uslims3_tz): timestamp2UTC() fails, and so does every procedure that calls it: its definer, uslims3_tz_user@localhost, can't read mysql.time_zone_name; $remedy" \
            "($tables) step 9 reports the host already upgraded, naming the definer and the command"
        has /var/tmp/step9.out "failures=0 pending=1 needs_input=1" "($tables) it is an [input], so --apply's check pass refuses"
    else
        for u in "uslims3_tz_user tz-pw" "reader reader-pw"; do
            set -- $u
            out=$(as "$1" "$2" uslims3_tz "CALL config(); SELECT timestamp2UTC($ts)")
            [ "$out" = "$utc" ] && ok "($tables) $1 gets UTC without the grant" || bad "($tables) $1 without the grant: $out"
        done
        step9 check
        has /var/tmp/step9.out "[ok   ] tz (uslims3_tz): timestamp2UTC() runs" "($tables) no direct time zone read"
        has /var/tmp/step9.out "failures=0 pending=0 needs_input=0" "($tables) no unnecessary grant prompt"
    fi

    perm --time-zone-grants; rc=$?
    [ $rc = 1 ] && ok "($tables) --time-zone-grants exits 1 while an account lacks it" || bad "($tables) --time-zone-grants exited $rc, not 1"
    for h in localhost %; do
        has /var/tmp/perm.out "'uslims3_tz_user'@'$h' (uslims3_tz): can't read mysql.time_zone_name" "($tables) --time-zone-grants names 'uslims3_tz_user'@'$h'"
    done
    hasnt /var/tmp/perm.out "us3php" "($tables) us3php, which loads no procedures, is not checked"
    hasnt /var/tmp/perm.out "'reader'" "($tables) an account that can't create routines is not checked"
    grep -qi 'PAM plugin is not loaded' /var/tmp/perm.out && bad "($tables) --time-zone-grants stopped at the PAM check" || ok "($tables) --time-zone-grants runs without PAM"
    [ "$(tz_granted uslims3_tz_user localhost)$(tz_granted uslims3_tz_user %)" = 00 ] && ok "($tables) --time-zone-grants alone changes nothing" || bad "($tables) --time-zone-grants alone granted something"

    perm --time-zone-grants --time-zone-grants-fix; rc=$?
    [ $rc = 0 ] && ok "($tables) --time-zone-grants --time-zone-grants-fix exits 0" || { bad "($tables) --time-zone-grants --time-zone-grants-fix exited $rc"; cat /var/tmp/perm.out; }
    for h in localhost %; do
        has /var/tmp/perm.out "'uslims3_tz_user'@'$h' (uslims3_tz): granted SELECT on mysql.time_zone_name" "($tables) --time-zone-grants-fix grants 'uslims3_tz_user'@'$h'"
        out=$(sql "SHOW GRANTS FOR 'uslims3_tz_user'@'$h'")
        echo "$out" | grep -q 'GRANT SELECT ON `mysql`.`time_zone_name` TO' && echo "$out" | grep -q 'GRANT ALL PRIVILEGES ON `uslims3_tz`.\*' \
            && ok "($tables) 'uslims3_tz_user'@'$h' keeps ALL on its database and has SELECT on mysql.time_zone_name" || { bad "($tables) 'uslims3_tz_user'@'$h' grants:"; echo "$out"; }
    done
    as uslims3_tz_user tz-pw uslims3_tz "SELECT 1" > /dev/null && ok "($tables) the instance's password is unchanged" || bad "($tables) the instance's account can't log in"

    # The routines its account defined now run, for it and for a desktop user, and give UTC.
    for u in "uslims3_tz_user tz-pw" "reader reader-pw"; do
        set -- $u
        out=$(as "$1" "$2" uslims3_tz "SELECT IFNULL( timestamp2UTC($ts), 'NULL' )")
        [ "$out" = "$before_config" ] && ok "($tables) timestamp2UTC() called by $1 runs: $out before config()" || { bad "($tables) $1, before config(): '$out'"; cat /var/tmp/as.err; }
        out=$(as "$1" "$2" uslims3_tz "CALL config(); SELECT timestamp2UTC($ts)")
        [ "$out" = "$utc" ] && ok "($tables) after config(), timestamp2UTC() called by $1 gives UTC: $out" || { bad "($tables) $1, after config(): '$out'"; cat /var/tmp/as.err; }
    done
    step9 check
    has /var/tmp/step9.out "[ok   ] tz (uslims3_tz): timestamp2UTC() runs" "($tables) step 9 then finds timestamp2UTC() runs"
    has /var/tmp/step9.out "failures=0 pending=0 needs_input=0" "($tables) and has nothing left to do"

    perm --time-zone-grants; rc=$?
    [ $rc = 0 ] && has /var/tmp/perm.out "'uslims3_tz_user'@'localhost' (uslims3_tz): can read mysql.time_zone_name" "($tables) a second --time-zone-grants finds it" \
        || bad "($tables) a second --time-zone-grants exited $rc"
    perm --time-zone-grants --time-zone-grants-fix; rc=$?
    [ $rc = 0 ] && ! grep -q 'granted' /var/tmp/perm.out && ok "($tables) a second --time-zone-grants-fix grants nothing" || bad "($tables) a second --time-zone-grants-fix: rc $rc"

    # Step 9 about to load: procedures that are not this release's, defined by root (as stage2
    # loads them), while the instance's account still lacks the grant.
    revoke_tz
    ( cd /us3_sql && mysql --no-defaults --socket="$SOCK" -uroot uslims3_tz < us3_procedures.sql ) || bad "($tables) setup: root's load"
    sql "DROP FUNCTION uslims3_tz._dbutils_procedures_checksum" || bad "($tables) setup: the marker"
    [ "$(as uslims3_tz_user tz-pw uslims3_tz "CALL config(); SELECT timestamp2UTC($ts)")" = "$utc" ] && ok "($tables) defined by root, timestamp2UTC() runs" || bad "($tables) root's timestamp2UTC()"
    for mode in check apply; do
        step9 $mode
        has /var/tmp/step9.out "[input] tz (uslims3_tz): this release's stored procedures are loaded with this instance's account, uslims3_tz_user@localhost, which then defines them, and it can't read mysql.time_zone_name: timestamp2UTC() reads it, so every procedure that calls it would fail; $remedy" \
            "($tables) step 9's $mode names the account that would define them, and the command"
        hasnt /var/tmp/step9.out "[todo ]" "($tables) step 9's $mode has no load to do while the account can't read it"
    done
    [ "$(definer uslims3_tz)" = "root@localhost" ] && ok "($tables) --apply loaded nothing: root still defines timestamp2UTC()" || bad "($tables) --apply changed the definer: $(definer uslims3_tz)"
    [ "$(as uslims3_tz_user tz-pw uslims3_tz "CALL config(); SELECT timestamp2UTC($ts)")" = "$utc" ] && ok "($tables) and it still runs" || bad "($tables) root's timestamp2UTC() after --apply"

    perm --time-zone-grants --time-zone-grants-fix; rc=$?
    [ $rc = 0 ] && ok "($tables) --time-zone-grants-fix grants it before the load" || { bad "($tables) the fix before the load: rc $rc"; cat /var/tmp/perm.out; }
    step9 check
    has /var/tmp/step9.out "[todo ] tz (uslims3_tz): load this release's stored procedures" "($tables) step 9's check then has the load to do"
    step9 apply
    has /var/tmp/step9.out "[done ] tz (uslims3_tz): loaded this release's stored procedures" "($tables) step 9's apply loads them"
    has /var/tmp/step9.out "[ok   ] tz (uslims3_tz): timestamp2UTC() runs" "($tables) and finds timestamp2UTC() runs"
    has /var/tmp/step9.out "failures=0 pending=1 needs_input=0 changes=1" "($tables) with no failure and nothing left open"
    [ "$(definer uslims3_tz)" = "uslims3_tz_user@localhost" ] && ok "($tables) the instance's account now defines timestamp2UTC()" || bad "($tables) definer after the load: $(definer uslims3_tz)"
    out=$(as reader reader-pw uslims3_tz "SELECT IFNULL( timestamp2UTC($ts), 'NULL' )")
    [ "$out" = "$before_config" ] && ok "($tables) and it runs for a desktop user: $out before config()" || { bad "($tables) reader after the load: '$out'"; cat /var/tmp/as.err; }

    # dbupgrade stage2 and dbmigrate stage3 (instance_grants.php): the new instance's account has it
    # from the start, so step 9 loading with it later leaves timestamp2UTC() running.
    php /var/tmp/stage2.php > /var/tmp/stage2.out 2>&1 && ok "($tables) instance_grants.php's grants apply" || { bad "($tables) instance_grants.php:"; cat /var/tmp/stage2.out; }
    for h in localhost %; do
        [ "$(tz_granted uslims3_tz2_user $h)" = 1 ] && ok "($tables) instance_grants.php gives 'uslims3_tz2_user'@'$h' SELECT on mysql.time_zone_name" || bad "($tables) 'uslims3_tz2_user'@'$h' lacks it"
    done
    [ "$(definer uslims3_tz2)" = "uslims3_tz2_user@localhost" ] && ok "($tables) the new instance's account defines its procedures" || bad "($tables) uslims3_tz2 definer: $(definer uslims3_tz2)"
    out=$(as uslims3_tz2_user tz2-pw uslims3_tz2 "CALL config(); SELECT timestamp2UTC($ts)")
    [ "$out" = "$utc" ] && ok "($tables) and its timestamp2UTC() gives UTC: $out" || { bad "($tables) uslims3_tz2's timestamp2UTC(): '$out'"; cat /var/tmp/as.err; }
    perm --time-zone-grants; rc=$?
    [ $rc = 0 ] && has /var/tmp/perm.out "'uslims3_tz2_user'@'localhost' (uslims3_tz2): can read mysql.time_zone_name" "($tables) --time-zone-grants finds nothing missing after instance_grants.php" \
        || { bad "($tables) --time-zone-grants after instance_grants.php: rc $rc"; cat /var/tmp/perm.out; }
}

phase without NULL
[ "$(sql "SELECT COUNT(*) FROM mysql.time_zone_name")" = 0 ] && ok "(without) the time zone tables were empty" || bad "(without) the time zone tables were not empty"
mysql_tzinfo_to_sql /usr/share/zoneinfo 2>/dev/null | mysql --no-defaults --socket="$SOCK" -uroot mysql || bad "loading the time zone tables"
[ "$(sql "SELECT COUNT(*) FROM mysql.time_zone_name WHERE name IN ('UTC', 'GMT')")" -gt 0 ] && ok "the time zone tables are loaded" || bad "the time zone tables did not load"
phase with "$utc"

echo "-- options, refusals and other accounts"
perm --time-zone-grants-fix; rc=$?
[ $rc != 0 ] && grep -qF -- "--time-zone-grants-fix requires --time-zone-grants" /var/tmp/perm.out && ok "--time-zone-grants-fix alone is refused" || bad "--time-zone-grants-fix alone: rc $rc"
for other in "--list --all-users" "--gfac-grants" "--user someone" "--system-users"; do
    perm --time-zone-grants $other; rc=$?
    [ $rc != 0 ] && grep -qF -- "can not be combined" /var/tmp/perm.out && ok "--time-zone-grants with $other is refused" || bad "--time-zone-grants $other: rc $rc"
done
( cd "$fixture" && php uslims_permissions.php --help ) | grep -q -- '--time-zone-grants-fix' && ok "--help lists --time-zone-grants-fix" || bad "--help has no --time-zone-grants-fix"

# Accounts that can load the procedures through other grants than ALL on the instance's own
# database (review 87-1): a database pattern, a role granted through another role as the default,
# and a global grant. For the first two, step 9 loads with that account: it asks for the grant, the
# remedy it names grants it, and the load then goes ahead.
# loader_cycle label user password: step 9's check asks, the remedy grants, the check and apply then load.
loader_cycle() {
    local label=$1 user=$2 pw=$3
    sql "DROP FUNCTION IF EXISTS uslims3_tz._dbutils_procedures_checksum"
    php /var/tmp/step9.php check uslims3_tz "$user" "$pw" > /var/tmp/step9.out 2>&1
    has /var/tmp/step9.out "[input] tz (uslims3_tz): this release's stored procedures are loaded with this instance's account, $user@localhost," \
        "$label: step 9 asks for the grant for $user@localhost"
    perm --time-zone-grants --time-zone-grants-fix; rc=$?
    [ $rc = 0 ] && has /var/tmp/perm.out "'$user'@'localhost' (uslims3_tz, uslims3_tz2): granted SELECT on mysql.time_zone_name" \
        "$label: the remedy grants $user@localhost, for both instances" || { bad "$label: the remedy: rc $rc"; cat /var/tmp/perm.out; }
    php /var/tmp/step9.php check uslims3_tz "$user" "$pw" > /var/tmp/step9.out 2>&1
    hasnt /var/tmp/step9.out "[input]" "$label: step 9's check then asks for nothing"
    php /var/tmp/step9.php apply uslims3_tz "$user" "$pw" > /var/tmp/step9.out 2>&1
    has /var/tmp/step9.out "[done ] tz (uslims3_tz): loaded this release's stored procedures" "$label: step 9's apply loads them"
    has /var/tmp/step9.out "[ok   ] tz (uslims3_tz): timestamp2UTC() runs" "$label: and finds timestamp2UTC() runs"
    [ "$(definer uslims3_tz)" = "$user@localhost" ] && ok "$label: $user@localhost defines them" || bad "$label: definer $(definer uslims3_tz)"
}
sql "GRANT ALL ON \`uslims3%\`.* TO 'patloader'@'localhost' IDENTIFIED BY 'pat-pw'" || exit 1
loader_cycle "database pattern" patloader pat-pw
sql "CREATE ROLE tz_inner_role; GRANT ALL ON uslims3_tz.* TO tz_inner_role; GRANT ALL ON uslims3_tz2.* TO tz_inner_role;
     CREATE ROLE tz_outer_role; GRANT tz_inner_role TO tz_outer_role;
     CREATE USER 'roleloader'@'localhost' IDENTIFIED BY 'role-pw'; GRANT tz_outer_role TO 'roleloader'@'localhost';
     SET DEFAULT ROLE tz_outer_role FOR 'roleloader'@'localhost'" || exit 1
loader_cycle "role" roleloader role-pw
sql "GRANT CREATE ROUTINE ON *.* TO 'globloader'@'localhost' IDENTIFIED BY 'glob-pw'" || exit 1
perm --time-zone-grants; rc=$?
[ $rc = 1 ] && has /var/tmp/perm.out "'globloader'@'localhost' (uslims3_tz, uslims3_tz2): can't read mysql.time_zone_name" \
    "a global grant: --time-zone-grants names the account for every instance" || { bad "a global grant: rc $rc"; cat /var/tmp/perm.out; }
hasnt /var/tmp/perm.out "tz_inner_role" "roles themselves are not listed"
perm --time-zone-grants --time-zone-grants-fix; rc=$?
[ $rc = 0 ] && has /var/tmp/perm.out "'globloader'@'localhost' (uslims3_tz, uslims3_tz2): granted SELECT on mysql.time_zone_name" \
    "a global grant: --time-zone-grants-fix grants it" || { bad "a global grant, fixed: rc $rc"; cat /var/tmp/perm.out; }

# A routine whose definer has no account, or is at a host name the server ignores, fails whatever
# is granted (review 87-2): each is reported, exit 1.
for d in "ghost localhost" "retired old.example.org" "hn db.example.org"; do
    set -- $d
    sql "CREATE DEFINER='$1'@'$2' FUNCTION uslims3_tz.${1}_f() RETURNS INT RETURN 1" 2>/dev/null
    sql "SELECT uslims3_tz.${1}_f()" > /dev/null 2>/var/tmp/call.err
    grep -q "ERROR 1449" /var/tmp/call.err && ok "(setup) a routine defined by '$1'@'$2' fails with error 1449" \
        || { bad "(setup) '$1'@'$2' routine:"; cat /var/tmp/call.err; }
    perm --time-zone-grants; rc=$?
    case $1 in
        hn) why="is at a host name, which the server ignores under skip-name-resolve" ;;
        *)  why="has no account on this server" ;;
    esac
    [ $rc = 1 ] && has /var/tmp/perm.out "ERROR: '$1'@'$2' defines routines in uslims3_tz but $why, so they fail (error 1449)" \
        "a definer '$1'@'$2' is reported, exit 1" || { bad "a definer '$1'@'$2': rc $rc"; cat /var/tmp/perm.out; }
    sql "DROP FUNCTION uslims3_tz.${1}_f"
done
perm --time-zone-grants; rc=$?
[ $rc = 0 ] && ok "with those routines gone, --time-zone-grants exits 0" || { bad "after the definers: rc $rc"; cat /var/tmp/perm.out; }

# A db_config.php login that can't grant: the error says it must be MariaDB root or hold GRANT OPTION.
revoke_tz
sql "CREATE USER 'weak'@'127.0.0.1' IDENTIFIED BY 'weak-pw'; GRANT SELECT ON *.* TO 'weak'@'127.0.0.1'" || exit 1
cp -p "$fixture/db_config.php" "$fixture/db_config.root"
printf '<?php\n$dbhost = %s;\n$user   = %s;\n$passwd = %s;\n' "'127.0.0.1'" "'weak'" "'weak-pw'" > "$fixture/db_config.php"
perm --time-zone-grants --time-zone-grants-fix; rc=$?
[ $rc = 1 ] && has /var/tmp/perm.out "This logs in as db_config.php's \$user ('weak'), which must be MariaDB root" "a refused grant names db_config.php's login and what it must be" \
    || { bad "a refused grant: rc $rc"; cat /var/tmp/perm.out; }
cp -p "$fixture/db_config.root" "$fixture/db_config.php"
sql "DROP USER 'weak'@'127.0.0.1'"

# The pure functions, and that no hand-typed time zone SQL is printed by uslims_upgrade.php or migrations/.
php -r 'require "/repo/time_zone_grants.php";
    $bad = 0;
    foreach ( [
        [ [ "GRANT USAGE ON *.* TO `u`@`localhost`", "GRANT ALL PRIVILEGES ON `uslims3_x`.* TO `u`@`localhost`" ], true ],
        [ [ "GRANT SELECT ON `mysql`.`time_zone_name` TO `u`@`localhost`" ], false ],
        [ [ "GRANT SELECT ON `mysql`.`time_zone_name` TO '"'"'u'"'"'@'"'"'%'"'"'" ], false ],
        [ [ "GRANT SELECT ON `mysql`.* TO `u`@`localhost`" ], false ],
        [ [ "GRANT SELECT, INSERT ON *.* TO `u`@`localhost`" ], false ],
        [ [ "GRANT ALL PRIVILEGES ON *.* TO `u`@`localhost` WITH GRANT OPTION" ], false ],
        [ [ "GRANT SELECT ON `mysql`.`time_zone` TO `u`@`localhost`" ], true ],
        [ [ "GRANT SELECT (`Name`) ON `mysql`.`time_zone_name` TO `u`@`localhost`" ], true ],
        [ [ "GRANT INSERT ON `mysql`.`time_zone_name` TO `u`@`localhost`" ], true ],
        [ [ "GRANT SELECT ON `other`.* TO `u`@`localhost`" ], true ],
    ] as $i => $c ) { if ( time_zone_grant_missing( $c[0] ) !== $c[1] ) { echo "missing case $i\n"; $bad++; } }
    if ( definer_account( "u_user@localhost" ) !== [ "u_user", "localhost" ] || definer_account( "a@b@%" ) !== [ "a@b", "%" ]
         || definer_account( "nohost" ) !== null || definer_account( "@x" ) !== null ) { echo "definer_account\n"; $bad++; }
    $a = time_zone_grant_accounts(
        [ [ "x_user", "localhost", "uslims3_x" ], [ "x_user", "%", "uslims3_x" ], [ "us3php", "localhost", "uslims3_x" ],
          [ "y_user", "localhost", "uslims3_other" ] ],
        [ [ "uslims3_x", "x_user@localhost" ], [ "uslims3_x", "us3php@localhost" ], [ "uslims3_y", "root@localhost" ],
          [ "uslims3_other", "z@localhost" ], [ "uslims3_x", "bad" ] ],
        [ "uslims3_x", "uslims3_y" ], [ "us3php", "root" ] );
    $want = [
        "'"'"'root'"'"'@'"'"'localhost'"'"'"   => [ "user" => "root", "host" => "localhost", "dbs" => [ "uslims3_y" ], "definer" => true ],
        "'"'"'us3php'"'"'@'"'"'localhost'"'"'" => [ "user" => "us3php", "host" => "localhost", "dbs" => [ "uslims3_x" ], "definer" => true ],
        "'"'"'x_user'"'"'@'"'"'%'"'"'"         => [ "user" => "x_user", "host" => "%", "dbs" => [ "uslims3_x" ], "definer" => false ],
        "'"'"'x_user'"'"'@'"'"'localhost'"'"'" => [ "user" => "x_user", "host" => "localhost", "dbs" => [ "uslims3_x" ], "definer" => true ],
    ];
    if ( $a !== $want ) { echo "accounts: " . json_encode( $a ) . "\n"; $bad++; }
    foreach ( [ [ "uslims3%", "uslims3_x", true ], [ "uslims3\\_%", "uslims3_x", true ], [ "uslims3\\_%", "uslims3Ax", false ],
                [ "uslims3_x", "uslims3Ax", true ], [ "uslims3\\_x", "uslims3Ax", false ], [ "uslims3_x", "uslims3_x", true ],
                [ "%", "uslims3_y", true ], [ "uslims3_X", "uslims3_x", false ], [ "uslims3_x", "uslims3_xy", false ],
                [ "a.b", "aXb", false ], [ "uslims3\\%x", "uslims3%x", true ], [ "uslims3\\%x", "uslims3_x", false ] ] as $c ) {
        if ( db_grant_pattern_matches( $c[0], $c[1] ) !== $c[2] ) { echo "pattern " . json_encode( $c ) . "\n"; $bad++; } }
    $c = routine_creators(
        [ [ "g", "localhost" ], [ "grole", "" ] ],
        [ [ "p", "localhost", "uslims3%" ], [ "e", "%", "uslims3\\_y" ], [ "n", "localhost", "other%" ], [ "inner", "", "uslims3_x" ] ],
        [ [ "r", "localhost", "outer" ], [ "outer", "", "inner" ], [ "s", "localhost", "grole" ], [ "t", "localhost", "nothing" ] ],
        [ "uslims3_x", "uslims3_y" ] );
    $want = [ [ "e", "%", "uslims3_y" ], [ "g", "localhost", "uslims3_x" ], [ "g", "localhost", "uslims3_y" ],
              [ "p", "localhost", "uslims3_x" ], [ "p", "localhost", "uslims3_y" ], [ "r", "localhost", "uslims3_x" ],
              [ "s", "localhost", "uslims3_x" ], [ "s", "localhost", "uslims3_y" ] ];
    if ( $c !== $want ) { echo "creators: " . json_encode( $c ) . "\n"; $bad++; }
    exit( $bad ? 1 : 0 );' && ok "time_zone_grant_missing(), definer_account(), db_grant_pattern_matches(), routine_creators() and time_zone_grant_accounts() cases" || bad "time_zone_grants.php cases"
php -r "require '$fixture/upgrade_funcs.php'; echo time_zone_grants_remedy();" > /var/tmp/remedy.out
has /var/tmp/remedy.out "$remedy" "the remedy names the command"
grep -rqiE 'GRANT +SELECT +ON +`?mysql`?\.`?time_zone_name' "$fixture/uslims_upgrade.php" "$fixture/migrations" \
    && bad "uslims_upgrade.php or migrations/ print hand-typed time zone SQL" || ok "no hand-typed time zone SQL in uslims_upgrade.php or migrations/"

sql "DROP DATABASE uslims3_tz; DROP DATABASE uslims3_tz2"
perm --time-zone-grants; rc=$?
[ $rc = 0 ] && has /var/tmp/perm.out "no LIMS instance databases (uslims3_*) on this server; nothing to check" "a server without LIMS databases is reported, exit 0" \
    || { bad "no LIMS databases: rc $rc"; cat /var/tmp/perm.out; }

[ $fail = 0 ] && echo "time zone grants: all passed" || echo "time zone grants: FAILURES"
exit $fail
