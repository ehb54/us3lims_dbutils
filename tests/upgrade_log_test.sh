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
        step( "A. only ok and a note" ); report( "ok", "a1" ); report( "note", "a2" ); step( "B. has a todo" ); report( "ok", "b1" ); report( "note", "b2" ); report( "note", "b4 act", true ); report( "todo", "b3" ); echo "notes=$quiet_notes\n";' > /var/tmp/sr.out 2>&1
! grep -q 'A. only ok' /var/tmp/sr.out && [ "$(grep -cx '== B. has a todo' /var/tmp/sr.out)" = 1 ] && ! grep -qF '[ok   ]' /var/tmp/sr.out && ! grep -qF '[note ] b2' /var/tmp/sr.out \
    && grep -qF '[todo ] b3' /var/tmp/sr.out && grep -qF '[note ] b4 act' /var/tmp/sr.out && grep -qx 'notes=2' /var/tmp/sr.out && ! grep -q '^=====' /var/tmp/sr.out \
    && ok "--quiet: no [ok] or informational [note] line, a note that asks for action still shown, a one-line label only for a step with something else, and the notes counted" || { bad "--quiet step()/report():"; cat /var/tmp/sr.out; }
# How the services are stopped and started (ultrascan-tickets#1406): through the us3-listen unit when it is installed.
{ echo '<?php'; awk '/^function services_(stop|start)_hint\(/,/^}/' $UP; } > /var/tmp/sh.php
hint() { php -r 'require "/var/tmp/sh.php"; $a = array_map( function ( $v ) { return $v === "1"; }, array_slice( $argv, 2 ) ); echo $argv[1] === "stop" ? services_stop_hint( $a[0], $a[1], "/u/bin" ) : services_start_hint( $a[0], $a[1], "/u/bin" );' "$@"; }
[ "$(hint stop 1 0)" = "systemctl stop us3-listen" ] && [ "$(hint stop 1 1)" = "systemctl stop us3-listen" ] && ok "stop: systemctl stop us3-listen where the unit is installed" || bad "stop with the unit: $(hint stop 1 1)"
hint stop 0 1 | grep -q "once the us3-listen unit is installed (it is not" && hint stop 0 1 | grep -qF "sudo -u us3 bash -c 'cd /u/bin && php services.php stop'" && ok "stop without the unit: install it; until then services.php as us3" || bad "stop without the unit: $(hint stop 0 1)"
hint stop 0 0 | grep -q "kill those processes as us3 (services.php cannot run yet" && ok "stop: no unit and an old listen-config says why services.php can't" || bad "stop, no unit, old config: $(hint stop 0 0)"
[ "$(hint start 1 0)" = "start the services:   systemctl start us3-listen" ] && ok "start: systemctl start us3-listen" || bad "start with the unit: $(hint start 1 0)"
hint start 1 1 | grep -q "systemctl restart us3-listen" && ok "start: restart when the unit still reads active" || bad "start, unit active: $(hint start 1 1)"
hint start 0 0 | grep -q "install the us3-listen unit, which every LIMS host must have" && ! hint start 0 0 | grep -q "services.php" && ok "start without the unit: install it; no services.php" || bad "start without the unit: $(hint start 0 0)"
# Every LIMS host must have the us3-listen unit: a missing one, or one systemctl can't show, is a FAIL.
{ echo '<?php'; awk '/^function us3_listen_unit_user_outcome\(/,/^}/' $UP; } > /var/tmp/uo.php
uo() { php -r 'require "/var/tmp/uo.php"; echo us3_listen_unit_user_outcome( (int) $argv[1], $argv[2], $argv[3] )[0];' "$@"; }
[ "$(uo 0 not-found '')" = FAIL ] && [ "$(uo 1 '' '')" = FAIL ] && [ "$(uo 0 loaded us3)" = ok ] && [ "$(uo 0 loaded '')" = FAIL ] \
    && ok "a missing or unreadable us3-listen unit is a FAIL; one running as us3 is ok" || bad "us3-listen unit outcomes: $(uo 0 not-found '') $(uo 1 '' '') $(uo 0 loaded us3) $(uo 0 loaded '')"
{ grep -nF "start the services as us3:   sudo -u us3 bash -c 'cd \$us3bin" $UP; grep -nF '? "cd $us3bin && php services.php stop"' $UP; } \
    && bad "uslims_upgrade.php still prints the old services.php advice" || ok "the old services.php start and stop advice is gone"
! grep -nF 'php services.php restart' /repo/uslims_domain_info.php && grep -qxF 'systemctl restart us3-listen' /repo/uslims_domain_info.php \
    && ok "uslims_domain_info.php leaves the restart to root's systemctl restart us3-listen" || bad "uslims_domain_info.php still restarts through services.php"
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

# A converted database while the server's default is still latin1: --check and --apply refuse, naming the README step.
M="mysql --no-defaults --socket=$dbdir/server.sock -uroot"
$M -e "ALTER DATABASE uslims3_T CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
rm -rf $ETC/uslims_upgrade-backup-*
php $UP --check --web-user us3 > /var/tmp/cs-check.out 2>&1
rc=$?
[ $rc != 0 ] && grep -q "server's default character set is latin1, but uslims3_T has utf8mb4" /var/tmp/cs-check.out \
    && grep -q 'step 8 of README.md' /var/tmp/cs-check.out && ! grep -q 'us3_sql is 4.3.0' /var/tmp/cs-check.out \
    && ok "--check refuses a converted instance on a latin1 server, naming the step" || { bad "--check on a latin1 server (exit $rc)"; cat /var/tmp/cs-check.out; }
php $UP --apply --web-user us3 > /var/tmp/cs-apply.out 2>&1
rc=$?
[ $rc != 0 ] && grep -q 'step 8 of README.md' /var/tmp/cs-apply.out && [ -z "$(ls -d $ETC/uslims_upgrade-backup-* 2>/dev/null)" ] \
    && ok "--apply refuses it too, creating nothing" || { bad "--apply on a latin1 server (exit $rc)"; cat /var/tmp/cs-apply.out; }
# A converted shared database counts too
$M -e "ALTER DATABASE uslims3_T CHARACTER SET latin1 COLLATE latin1_swedish_ci; CREATE DATABASE newus3 CHARACTER SET utf8mb4"
php $UP --check --web-user us3 > /var/tmp/cs-check2.out 2>&1
grep -q "but newus3 has utf8mb4" /var/tmp/cs-check2.out && ok "--check refuses a converted shared database on a latin1 server" || { bad "a converted shared database"; cat /var/tmp/cs-check2.out; }
# With the server's default switched, an instance converted while a shared database is not is still refused
$M -e "SET GLOBAL character_set_server = utf8mb4, collation_server = utf8mb4_unicode_ci; ALTER DATABASE uslims3_T CHARACTER SET utf8mb4; ALTER DATABASE newus3 CHARACTER SET latin1"
php $UP --check --web-user us3 > /var/tmp/cs-check3.out 2>&1
grep -q "uslims3_T is converted to utf8mb4, but newus3 is not" /var/tmp/cs-check3.out && grep -q 'convert-shared' /var/tmp/cs-check3.out \
    && ok "--check refuses an unconverted shared database next to a converted instance" || { bad "an unconverted shared database"; cat /var/tmp/cs-check3.out; }
# Both converted and the server's default switched: the check passes on to step 0
$M -e "ALTER DATABASE newus3 CHARACTER SET utf8mb4"
php $UP --check --web-user us3 > /var/tmp/cs-check4.out 2>&1
! grep -q 'step 8 of README.md' /var/tmp/cs-check4.out && grep -q "us3_sql is 4.3.0 ($SQL_COMMIT)" /var/tmp/cs-check4.out \
    && ok "--check passes once the server's default is utf8mb4" || { bad "--check with the server's default switched"; cat /var/tmp/cs-check4.out; }
$M -e "DROP DATABASE newus3; ALTER DATABASE uslims3_T CHARACTER SET latin1 COLLATE latin1_swedish_ci; SET GLOBAL character_set_server = latin1, collation_server = latin1_swedish_ci"

# A webinfo that is an untracked copy (copied into place years ago: no .git, no VERSION), ultrascan-tickets#1449: step 0
# says it is not a checkout, names its repository, and gives the command that makes it one in place.
mv /srv/www/htdocs/uslims3/.git /var/tmp/webinfo.git
mv /srv/www/htdocs/uslims3/VERSION /var/tmp/webinfo.VERSION
php $UP --check --web-user us3 > /var/tmp/plain-webinfo.out 2>&1
has /var/tmp/plain-webinfo.out "webinfo (/srv/www/htdocs/uslims3) has no readable VERSION (not a git checkout)" "step 0 says an untracked webinfo copy is not a git checkout"
has /var/tmp/plain-webinfo.out '$repo_branches["https://github.com/ehb54/us3lims_webinfo.git"]' "... names its repository, us3lims_webinfo"
has /var/tmp/plain-webinfo.out "/srv/www/htdocs/uslims3 is not a git checkout (an untracked copy of us3lims_webinfo)" "... in the remedy too"
has /var/tmp/plain-webinfo.out "php uslims_git_info.php --checkout-in-place '/srv/www/htdocs/uslims3'" "... with the command that makes it a checkout in place"
grep -qF 'ehb54/.git' /var/tmp/plain-webinfo.out && bad "the remedy still names an empty repository (ehb54/.git)" || ok "... and no empty repository name"
mv /var/tmp/webinfo.git /srv/www/htdocs/uslims3/.git
mv /var/tmp/webinfo.VERSION /srv/www/htdocs/uslims3/VERSION

exit $fail
