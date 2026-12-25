#!/bin/bash
# Run by tests/run.sh inside a test container, as root (uslims_permissions.php requires root).
# uslims_permissions.php --gfac-grants and --gfac-grants-fix (ultrascan-tickets#1406), against a
# throwaway MariaDB with skip-name-resolve and no PAM: gfac accounts at localhost, 127.0.0.1 and
# ::1 with what a host the roles built before 4.3.0 has (SELECT, INSERT, UPDATE, DELETE on gfac),
# and one at a host name, which the server ignores.
set -u
fixture=$(mktemp -d)
cp -R /repo/. "$fixture" || exit 1
dbdir=$(mktemp -d)
chown mysql: "$dbdir"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$init" --user=mysql --datadir="$dbdir" > /var/tmp/gfac-grants-init.log 2>&1 || { tail /var/tmp/gfac-grants-init.log; exit 1; }
SOCK="$dbdir/server.sock"
SPID=
start() {
    "$server" --no-defaults --user=mysql --datadir="$dbdir" --socket="$SOCK" --pid-file="$dbdir/server.pid" \
        --bind-address=127.0.0.1 --port=3306 --skip-name-resolve --log-error="$dbdir/server.log" &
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

start
sql "CREATE DATABASE gfac" || exit 1
for h in localhost 127.0.0.1 ::1; do
    sql "CREATE USER 'gfac'@'$h' IDENTIFIED BY 'gfac-pw'; GRANT SELECT, INSERT, UPDATE, DELETE ON gfac.* TO 'gfac'@'$h'" || exit 1
done
sql "CREATE USER 'gfac'@'db.example.org' IDENTIFIED BY 'gfac-pw'; GRANT SELECT ON gfac.* TO 'gfac'@'db.example.org'" 2>&1 | grep -v -i warning
sql "CREATE USER 'permadmin'@'127.0.0.1' IDENTIFIED BY 'permadmin-pw'; GRANT ALL PRIVILEGES ON *.* TO 'permadmin'@'127.0.0.1' WITH GRANT OPTION" || exit 1
stop
start
cat > "$fixture/db_config.php" <<'PHP'
<?php
$dbhost = '127.0.0.1';
$user   = 'permadmin';
$passwd = 'permadmin-pw';
PHP
chmod 600 "$fixture/db_config.php"
echo "MariaDB $(sql 'SELECT VERSION()'), PHP $(php -r 'echo PHP_VERSION;')"

fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has() { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3: no '$2' in:"; sed 's/^/       /' "$1"; }; }
perm() { ( cd "$fixture" && php uslims_permissions.php "$@" db_config.php ) > /var/tmp/perm.out 2>&1; }

sql "SHOW PLUGINS" | grep -qi '^pam' && bad "the server has PAM loaded; this test needs a server without it" || ok "the server has no PAM loaded"

perm --gfac-grants; rc=$?
[ $rc = 1 ] && ok "--gfac-grants exits 1 while an account lacks them" || bad "--gfac-grants exited $rc, not 1"
for h in localhost 127.0.0.1 ::1; do
    has /var/tmp/perm.out "'gfac'@'$h': lacks CREATE, ALTER, INDEX on gfac" "--gfac-grants names what 'gfac'@'$h' lacks"
done
has /var/tmp/perm.out "'gfac'@'db.example.org': skipped" "--gfac-grants skips the account at a host name"
grep -qi 'PAM plugin is not loaded' /var/tmp/perm.out && bad "--gfac-grants stopped at the PAM check" || ok "--gfac-grants runs without PAM"
[ "$(sql "SHOW GRANTS FOR 'gfac'@'localhost'" | grep -c 'CREATE')" = 0 ] && ok "--gfac-grants alone changes nothing" || bad "--gfac-grants alone granted something"

perm --gfac-grants-fix; rc=$?
[ $rc != 0 ] && grep -qF -- "--gfac-grants-fix requires --gfac-grants" /var/tmp/perm.out && ok "--gfac-grants-fix alone is refused" || bad "--gfac-grants-fix alone: rc $rc"
perm --gfac-grants --list --all-users; rc=$?
[ $rc != 0 ] && grep -qF -- "can not be combined" /var/tmp/perm.out && ok "--gfac-grants with another action is refused" || bad "--gfac-grants --list: rc $rc"

perm --gfac-grants --gfac-grants-fix; rc=$?
[ $rc = 0 ] && ok "--gfac-grants --gfac-grants-fix exits 0" || { bad "--gfac-grants --gfac-grants-fix exited $rc"; cat /var/tmp/perm.out; }
for h in localhost 127.0.0.1 ::1; do
    has /var/tmp/perm.out "'gfac'@'$h': granted CREATE, ALTER, INDEX on gfac" "--gfac-grants-fix grants 'gfac'@'$h'"
    sql "SHOW GRANTS FOR 'gfac'@'$h'" | grep -q 'SELECT, INSERT, UPDATE, DELETE, CREATE, INDEX, ALTER ON `gfac`' \
        && ok "'gfac'@'$h' keeps its grants and has the new ones" || { bad "'gfac'@'$h' grants:"; sql "SHOW GRANTS FOR 'gfac'@'$h'"; }
done
[ "$(sql "SHOW GRANTS FOR 'gfac'@'db.example.org'" 2>/dev/null | grep -c 'CREATE')" = 0 ] && ok "the account at a host name is left alone" || bad "the account at a host name was granted"
mysql --no-defaults -h 127.0.0.1 -u gfac -pgfac-pw -e 'SELECT 1' > /dev/null 2>&1 && ok "gfac's password is unchanged" || bad "gfac can't log in with its password"

# The account can now do what uslims_upgrade.php's gfac migrations do, and uslims_upgrade.php's own
# privilege probes (copied from it, not reimplemented) see it.
mysql --no-defaults -h 127.0.0.1 -u gfac -pgfac-pw gfac \
    -e 'CREATE TABLE t (i int); ALTER TABLE t ADD COLUMN j int; CREATE INDEX t_j ON t (j)' 2>/var/tmp/gfac-ddl.err \
    && ok "gfac can create, alter and index a table in gfac" || { bad "gfac DDL:"; cat /var/tmp/gfac-ddl.err; }
sql "DROP TABLE IF EXISTS gfac.t"   # gfac has no DROP, nor needs it
{ echo '<?php'; awk '/^function (gfac_runtime_table_(create|alter)_privileged|mysqli_grant_rows)\(/,/^}/' "$fixture/uslims_upgrade.php"; } > /var/tmp/probes.php
php -r 'require "/var/tmp/probes.php"; $l = mysqli_connect("127.0.0.1", "gfac", "gfac-pw"); $g = mysqli_grant_rows($l);
        exit(gfac_runtime_table_create_privileged($g) && gfac_runtime_table_alter_privileged($g) ? 0 : 1);' \
    && ok "uslims_upgrade.php's CREATE and ALTER probes pass for gfac" || bad "uslims_upgrade.php's probes still see no CREATE or ALTER"

perm --gfac-grants; rc=$?
[ $rc = 0 ] && has /var/tmp/perm.out "'gfac'@'localhost': has CREATE, ALTER, INDEX on gfac" "a second --gfac-grants finds them" || bad "a second --gfac-grants exited $rc"
perm --gfac-grants --gfac-grants-fix; rc=$?
[ $rc = 0 ] && ! grep -q 'granted' /var/tmp/perm.out && ok "a second --gfac-grants-fix grants nothing" || bad "a second --gfac-grants-fix: rc $rc"
perm --gfac-grants --system-users; rc=$?
[ $rc != 0 ] && grep -qF -- "can not be combined" /var/tmp/perm.out && ok "--gfac-grants with --system-users is refused" || bad "--gfac-grants --system-users: rc $rc"

# A db_config.php login that can't grant: the error says it must be MariaDB root or hold GRANT OPTION.
sql "REVOKE CREATE, ALTER, INDEX ON gfac.* FROM 'gfac'@'localhost'; CREATE USER 'weak'@'127.0.0.1' IDENTIFIED BY 'weak-pw'; GRANT SELECT ON mysql.* TO 'weak'@'127.0.0.1'" || exit 1
cp -p "$fixture/db_config.php" "$fixture/db_config.root"
printf '<?php\n$dbhost = %s;\n$user   = %s;\n$passwd = %s;\n' "'127.0.0.1'" "'weak'" "'weak-pw'" > "$fixture/db_config.php"
perm --gfac-grants --gfac-grants-fix; rc=$?
[ $rc = 1 ] && has /var/tmp/perm.out "This logs in as db_config.php's \$user ('weak'), which must be MariaDB root" "a refused grant names db_config.php's login and what it must be" \
    || { bad "a refused grant: rc $rc"; cat /var/tmp/perm.out; }
cp -p "$fixture/db_config.root" "$fixture/db_config.php"
sql "GRANT CREATE, ALTER, INDEX ON gfac.* TO 'gfac'@'localhost'; DROP USER 'weak'@'127.0.0.1'" || exit 1

# The pure functions, and the remedy uslims_upgrade.php prints.
php -r 'require "/repo/gfac_grants.php";
    $t = [
      [ [ "GRANT ALL PRIVILEGES ON *.* TO `x`@`localhost`" ], [] ],
      [ [ "GRANT ALL PRIVILEGES ON `gfac`.* TO `x`@`localhost`" ], [] ],
      [ [ "GRANT CREATE TEMPORARY TABLES, CREATE VIEW ON `gfac`.* TO `x`@`localhost`" ], [ "CREATE", "ALTER", "INDEX" ] ],
      [ [ "GRANT CREATE, ALTER, INDEX ON `other`.* TO `x`@`localhost`" ], [ "CREATE", "ALTER", "INDEX" ] ],
      [ [ "GRANT USAGE ON *.* TO `x`@`localhost`", "GRANT SELECT, CREATE ON `gfac`.* TO `x`@`localhost`" ], [ "ALTER", "INDEX" ] ],
    ];
    $bad = 0;
    foreach ( $t as $i => $c ) { if ( gfac_grants_missing( $c[0] ) !== $c[1] ) { echo "case $i: " . json_encode( gfac_grants_missing( $c[0] ) ) . "\n"; $bad++; } }
    foreach ( [ "localhost" => true, "127.0.0.1" => true, "::1" => true, "%" => true, "192.168.%" => true,
                "10.0.0.0/255.0.0.0" => true, "fe80::1%eth0" => false, "::ffff:127.0.0.1" => true,
                "db.example.org" => false, "lims-host" => false, "x\x27:\x27y" => false, "1\x27 OR 1" => false ] as $h => $want ) {
        if ( gfac_grants_host_matchable( $h ) !== $want ) { echo "host $h\n"; $bad++; } }
    exit( $bad ? 1 : 0 );' && ok "gfac_grants_missing() and gfac_grants_host_matchable() cases" || bad "gfac_grants.php cases"
{ echo '<?php'; awk '/^function gfac_grants_remedy\(/,/^}/' "$fixture/uslims_upgrade.php"; } > /var/tmp/remedy.php
php -r 'require "/var/tmp/remedy.php"; echo gfac_grants_remedy();' > /var/tmp/remedy.out
has /var/tmp/remedy.out "php uslims_permissions.php --gfac-grants --gfac-grants-fix" "the remedy names the command"
# The web and token account migrations read DBPW for their own accounts, not for gfac.
grep -rl -E 'DBPW|can run it by hand|as an account with ALTER' --exclude='4.3.0_instance_web_account.php' --exclude='4.3.0_instance_token_accounts.php' /repo/uslims_upgrade.php /repo/migrations > /dev/null \
    && bad "uslims_upgrade.php or migrations/ still print a hand-typed gfac remedy" || ok "no hand-typed gfac remedy is left"

for h in localhost 127.0.0.1 ::1 db.example.org; do sql "DROP USER 'gfac'@'$h'"; done
perm --gfac-grants; rc=$?
[ $rc = 1 ] && has /var/tmp/perm.out "there is no 'gfac' account" "--gfac-grants reports a server without a gfac account" || bad "no gfac account: rc $rc"

[ $fail = 0 ] && echo "gfac grants: all passed" || echo "gfac grants: FAILURES"
exit $fail
