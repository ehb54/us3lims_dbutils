#!/bin/bash
# Run by tests/run.sh inside a test container, as root. Builds a stack of 4.3.0 checkouts whose
# gridctl lacks its bootstrap, so uslims_upgrade.php passes step 0's version check and then stops.
# Checks that --check writes nothing, and that --apply keeps report-<time>-pid<pid>.log with the software versions,
# each checkout's commit, the step lines and how the run ended.
set -u
# The repo mount is read-only. Inventory now runs before the version check.
fixture_utils=$(mktemp -d)
cp -R /repo/. "$fixture_utils" || exit 1
UP="$fixture_utils/uslims_upgrade.php"
dbdir=$(mktemp -d)
chown mysql: "$dbdir"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
"$init" --user=mysql --datadir="$dbdir" >/var/tmp/inventory-init.log 2>&1 || exit 1
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$server" --no-defaults --user=mysql --datadir="$dbdir" --socket="$dbdir/server.sock" \
    --pid-file="$dbdir/server.pid" --bind-address=127.0.0.1 --port=3306 --log-error="$dbdir/server.log" &
inventory_pid=$!
trap 'kill "$inventory_pid" 2>/dev/null || true' EXIT
for attempt in $(seq 1 60); do
    mysql --no-defaults --socket="$dbdir/server.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break
    sleep 1
done
mysql --no-defaults --socket="$dbdir/server.sock" -uroot <<'SQL' || exit 1
CREATE DATABASE uslims3_T;
CREATE DATABASE uslims3_P;
CREATE USER 'inventory'@'127.0.0.1' IDENTIFIED BY 'fixture';
GRANT SHOW DATABASES ON *.* TO 'inventory'@'127.0.0.1';
SQL
cat > "$fixture_utils/db_config.php" <<'PHP'
<?php
$dbhost = '127.0.0.1';
$user = 'inventory';
$passwd = 'fixture';
PHP
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has() { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3: no '$2' in $(basename "$1")"; }; }

useradd -m us3 2>/dev/null
git config --global user.email test@example.org
git config --global user.name test
repo() { # $1 dir, $2 git|plain
    mkdir -p "$1"
    echo 4.3.0 > "$1/VERSION"
    [ "$2" = git ] && git -C "$1" init -q && git -C "$1" add VERSION && git -C "$1" commit -qm init
}
repo /home/us3/lims/bin git
repo /home/us3/lims/database/sql git
repo /srv/www/htdocs/common git
repo /srv/www/htdocs/uslims3 git
repo /srv/www/htdocs/uslims3/uslims3_T git
echo 4.3.0-dev > /srv/www/htdocs/uslims3/uslims3_T/VERSION
# A plain copy inside webinfo's checkout, so git would otherwise find webinfo's repository.
repo /srv/www/htdocs/uslims3/uslims3_P plain
# Checkouts belong to us3, as on a host, while the script runs as root.
for tenant in uslims3_T uslims3_P; do
    cat > "/srv/www/htdocs/uslims3/$tenant/config.php" <<PHP
<?php
\$dbname = '$tenant';
\$dbhost = '127.0.0.1';
\$dbusername = 'inventory';
\$dbpasswd = 'fixture';
PHP
done
chown -R us3: /home/us3/lims /srv/www/htdocs
SQL_COMMIT=$(git -C /home/us3/lims/database/sql rev-parse --short HEAD 2>/dev/null || git -c safe.directory='*' -C /home/us3/lims/database/sql rev-parse --short HEAD)
INDEX_BEFORE=$(stat -c '%U %Y' /srv/www/htdocs/uslims3/uslims3_T/.git/index)
ETC=/home/us3/lims/etc
mkdir -p $ETC

out=/var/tmp/check.out
php $UP --check --web-user us3 > $out 2>&1
has $out "us3_sql is 4.3.0 ($SQL_COMMIT)" "step 0 names a clean checkout's commit"
has $out "uslims3_T is 4.3.0-dev (" "step 0 reads the instance"
grep -qE "uslims3_T is 4\.3\.0-dev \([0-9a-f]+, modified\)" $out && ok "step 0 marks a modified checkout" || bad "step 0 marks a modified checkout"
has $out "uslims3_P is 4.3.0 (not a git checkout)" "step 0 does not credit webinfo's commit to a plain instance"
grep -qE "webinfo is 4\.3\.0 \([0-9a-f]+\)" $out && ok "step 0 names a checkout owned by us3" || bad "step 0 names a checkout owned by us3"
[ "$(stat -c '%U %Y' /srv/www/htdocs/uslims3/uslims3_T/.git/index)" = "$INDEX_BEFORE" ] && ok "--check leaves a modified checkout's index alone" || bad "--check rewrote a checkout's index"
[ -z "$(ls -d $ETC/uslims_upgrade-backup-* 2>/dev/null)" ] && ok "--check creates no backup directory" || bad "--check creates no backup directory"
[ $fail = 0 ] || sed -n '/^0\./,/^Terminating/p' $out

# Without the check pass (the env var --apply sets for it), --apply reaches step 0 and stops there.
useradd -m usadmin 2>/dev/null
SUDO_USER=usadmin USLIMS_UPGRADE_PREFLIGHT=batch php $UP --apply --web-user us3 > /var/tmp/apply.out 2>&1
rc=$?
[ $rc = 255 ] && ok "--apply stops at gridctl's contract (exit $rc)" || bad "--apply exit was $rc, not 255"
dirs=$(ls -d $ETC/uslims_upgrade-backup-* 2>/dev/null)
log=$dirs/report-${dirs##*/uslims_upgrade-backup-}.log
if [ "$(echo "$dirs" | grep -c .)" != 1 ] || [ ! -f "$log" ]; then
    bad "--apply keeps report-<time>-pid<pid>.log in one backup directory"
    ls -l $dirs; cat /var/tmp/apply.out
else
    ok "--apply keeps report-<time>-pid<pid>.log in one backup directory"
    [ "$(stat -c '%a %U' "$log")" = "600 usadmin" ] && ok "the log belongs to the operator who ran sudo, mode 600" || bad "the log is $(stat -c '%a %U' "$log")"
    has "$log" "uslims_upgrade.php --apply" "log header"
    has "$log" "command:  " "log records the command"
    has "$log" "backups:  $dirs" "log names its backup directory"
    has "$log" "php:      $(php -r 'echo PHP_VERSION;')" "log records PHP"
    has "$log" "mariadb:  " "log records MariaDB"
    has "$log" "os:       " "log records the OS"
    has "$log" "us3_sql is 4.3.0 ($SQL_COMMIT)" "log has step 0 with commits"
    has "$log" "gridctl is not the 4.3.0 contract" "log has error_exit's message"
    has "$log" "Terminating due to errors." "log has the termination line"
    has "$log" "exit 255 (stopped before the end)" "log records how the run ended"
    # A second run keeps its own log next to the first.
    sleep 1
    USLIMS_UPGRADE_PREFLIGHT=batch php $UP --apply --web-user us3 > /dev/null 2>&1
    [ "$(ls $ETC/uslims_upgrade-backup-*/report-*.log | sort -u | wc -l)" = 2 ] && ok "a second --apply keeps a second, separate log" || bad "a second --apply keeps a second, separate log"
fi

# --quiet: no [ok] lines and no header for a step with nothing else to show, on the terminal; the
# report file of an --apply still has both (ultrascan-tickets#1406).
php $UP --check --quiet --web-user us3 > /var/tmp/check-quiet.out 2>&1
grep -qF '[ok   ]' /var/tmp/check-quiet.out && bad "--check --quiet prints no [ok] line" || ok "--check --quiet prints no [ok] line"
[ "$(grep -c '0. Stack code' /var/tmp/check-quiet.out)" -le 1 ] && ok "--check --quiet prints step 0's header at most once" || bad "--check --quiet repeats step 0's header"
# step() and report() themselves: a step with only [ok] lines prints nothing, the next one its header once.
{ echo '<?php'; awk '/^function (apply_log_text|step|report)\(/,/^}/' $UP; awk '/^function (headerline|echoline)\(/,/^}/' /repo/utility.php; } > /var/tmp/sr.php
php -r 'require "/var/tmp/sr.php"; $quiet = true; $quiet_header = ""; $quiet_notes = 0; $failures = $pending = $needs_input = 0;
        step( "A. only ok and a note" ); report( "ok", "a1" ); report( "note", "a2" ); step( "B. has a todo" ); report( "ok", "b1" ); report( "note", "b2" ); report( "todo", "b3" ); echo "notes=$quiet_notes\n";' > /var/tmp/sr.out 2>&1
! grep -q 'A. only ok' /var/tmp/sr.out && [ "$(grep -cx '== B. has a todo' /var/tmp/sr.out)" = 1 ] && ! grep -qF '[ok   ]' /var/tmp/sr.out && ! grep -qF '[note ]' /var/tmp/sr.out \
    && grep -qF '[todo ] b3' /var/tmp/sr.out && grep -qx 'notes=2' /var/tmp/sr.out && ! grep -q '^=====' /var/tmp/sr.out \
    && ok "--quiet: no [ok] or [note] line, a one-line label only for a step with something else, and the notes counted" || { bad "--quiet step()/report():"; cat /var/tmp/sr.out; }
has /var/tmp/check-quiet.out "gridctl is not the 4.3.0 contract" "--check --quiet still prints the error that stops the run"
echo 4.2.0 > /srv/www/htdocs/common/VERSION
php $UP --check --quiet --web-user us3 > /var/tmp/check-quiet2.out 2>&1
echo 4.3.0 > /srv/www/htdocs/common/VERSION
[ "$(grep -c '0. Stack code' /var/tmp/check-quiet2.out)" = 1 ] && ok "--check --quiet prints a step's header once, for its FAIL" || { bad "--check --quiet header:"; cat /var/tmp/check-quiet2.out; }
has /var/tmp/check-quiet2.out "[FAIL ] common (/srv/www/htdocs/common) is 4.2.0" "--check --quiet prints the FAIL"
grep -qF '[ok   ]' /var/tmp/check-quiet2.out && bad "--check --quiet with a FAIL prints no [ok] line" || ok "--check --quiet with a FAIL prints no [ok] line"
[ "$(grep -n '0. Stack code' /var/tmp/check-quiet2.out | cut -d: -f1)" -lt "$(grep -n 'FAIL ] common' /var/tmp/check-quiet2.out | cut -d: -f1)" ] \
    && ok "--check --quiet prints the header before the FAIL" || bad "--check --quiet prints the header after the FAIL"
rm -rf $ETC/uslims_upgrade-backup-*
USLIMS_UPGRADE_PREFLIGHT=batch php $UP --apply --quiet --web-user us3 > /var/tmp/apply-quiet.out 2>&1
grep -qF '[ok   ]' /var/tmp/apply-quiet.out && bad "--apply --quiet prints no [ok] line" || ok "--apply --quiet prints no [ok] line"
qlog=$(ls $ETC/uslims_upgrade-backup-*/report-*.log 2>/dev/null | head -1)
if [ -f "$qlog" ]; then
    has "$qlog" "us3_sql is 4.3.0 ($SQL_COMMIT)" "--apply --quiet's report file keeps the [ok] lines"
    has "$qlog" "0. Stack code" "--apply --quiet's report file keeps the step headers"
    has "$qlog" "gridctl is not the 4.3.0 contract" "--apply --quiet's report file has the error"
else
    bad "--apply --quiet keeps a report file"
fi
{ echo "<?php"; awk "/^function apply_check_command\\(/,/^}/" $UP; } > /var/tmp/acc.php
acc=$(php -r 'require "/var/tmp/acc.php"; echo apply_check_command( "php", "up.php", [ "--apply", "--quiet", "--web-user", "us3" ], false );')
echo "$acc" | grep -q -- "--check" && ! echo "$acc" | grep -q -- "--quiet" && ok "--apply's check pass runs without --quiet" || bad "--apply's check pass: $acc"

# --status only reports, so it refuses --apply before anything is created.
rm -rf $ETC/uslims_upgrade-backup-*
php $UP --status --apply --web-user us3 > /var/tmp/status.out 2>&1
rc=$?
[ $rc != 0 ] && grep -q "cannot be combined with --apply" /var/tmp/status.out && [ -z "$(ls -d $ETC/uslims_upgrade-backup-* 2>/dev/null)" ] \
    && ok "--status --apply is refused and creates nothing" || bad "--status --apply is refused and creates nothing (exit $rc)"

# With the check pass, a refused --apply changes nothing and so keeps no log either.
rm -rf $ETC/uslims_upgrade-backup-*
php $UP --apply --web-user us3 > /var/tmp/apply2.out 2>&1
[ -z "$(ls -d $ETC/uslims_upgrade-backup-* 2>/dev/null)" ] && ok "a refused --apply creates nothing" || bad "a refused --apply creates nothing"

exit $fail
