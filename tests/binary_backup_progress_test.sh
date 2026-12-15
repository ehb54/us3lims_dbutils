#!/bin/bash
# Run by tests/run.sh inside a test container, as root (uslims_db_binary_backup.php requires root).
# uslims_db_binary_backup.php's progress for its copy and its sha256 verify: progress.php's parts
# (tests/progress_test.php), then backups of a throwaway MariaDB's datadir, with a stand-in for the
# "service mariadb stop|start" the script runs. The backup is checked against a plain cp -rp copy.
set -u
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has() { grep -qaE -- "$2" "$1" && ok "$3" || { bad "$3: no /$2/ in:"; sed 's/^/       /' "$1"; }; }

work=$(mktemp -d)
mkdir "$work/units"
WORK="$work/units" php -d error_reporting=E_ALL -d display_errors=1 /repo/tests/progress_test.php || fail=1

fixture=$(mktemp -d)
cp -R /repo/. "$fixture" || exit 1
dbdir=$work/datadir
run=$work/run
bin=$work/bin
mkdir -p "$dbdir" "$run" "$bin"
chmod 755 "$work"
chown mysql: "$dbdir" "$run"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$init" --user=mysql --datadir="$dbdir" > "$run/init.log" 2>&1 || { tail "$run/init.log"; exit 1; }
cat > "$bin/service" <<EOF
#!/bin/bash
# Stand-in for the "service mariadb stop|start" that uslims_db_binary_backup.php runs, for this test's server.
[ "\$1" = mariadb ] || { echo "this stand-in knows only mariadb"; exit 1; }
case "\$2" in
stop)
    kill "\$(cat $run/server.pid)" || exit 1
    for i in \$(seq 1 60); do [ -e $run/server.pid ] || exit 0; sleep 1; done
    echo "the server did not stop"; exit 1 ;;
start)
    $server --no-defaults --user=mysql --datadir=$dbdir --socket=$run/server.sock --pid-file=$run/server.pid \\
        --bind-address=127.0.0.1 --port=3306 --skip-name-resolve --log-error=$run/server.log < /dev/null > /dev/null 2>&1 &
    for i in \$(seq 1 60); do
        mysql --no-defaults --socket=$run/server.sock -uroot -e 'SELECT 1' > /dev/null 2>&1 && exit 0
        sleep 1
    done
    echo "the server did not start:"; tail -5 $run/server.log; exit 1 ;;
*)  echo "this stand-in knows only stop and start"; exit 1 ;;
esac
EOF
chmod 755 "$bin/service"
export PATH="$bin:$PATH"
trap 'service mariadb stop > /dev/null 2>&1 || true' EXIT
sql() { mysql --no-defaults --socket="$run/server.sock" -uroot -N -B -e "$1"; }

service mariadb start || exit 1
sql "CREATE USER 'bkadmin'@'127.0.0.1' IDENTIFIED BY 'bkadmin-pw'" || exit 1
# some InnoDB bulk beside the system tables, in a table with a blob per row
sql "CREATE DATABASE bk_test; CREATE TABLE bk_test.t (i int PRIMARY KEY, b longblob) ENGINE=InnoDB;
     INSERT INTO bk_test.t SELECT seq, REPEAT(SHA2(seq, 256), 16384) FROM bk_test.seq_1_to_40" || exit 1
cat > "$fixture/db_config.php" <<'PHP'
<?php
$dbhost = '127.0.0.1';
$user   = 'bkadmin';
$passwd = 'bkadmin-pw';
PHP
chmod 600 "$fixture/db_config.php"
echo "MariaDB $(sql 'SELECT VERSION()'), PHP $(php -r 'echo PHP_VERSION;')"

backup() { # $1: output file; $2: the answers (stop?, restart?); the rest: options. PHP_OPTS: php's own options
    local out=$1 answers=$2
    shift 2
    sleep 1   # the backup directory is named to the second
    ( cd "$fixture" && printf "$answers" | php ${PHP_OPTS:-} uslims_db_binary_backup.php "$@" db_config.php ) > "$out" 2>&1
}
newest_backup() { ls -td "$fixture"/mariadb-binary-backup-* | head -1; }
# type, mode, owner, group, mtime, size (files) and path of everything in a tree but the manifests
meta() {
    ( cd "$1" && find . -mindepth 1 ! -name BACKUP_MANIFEST.txt ! -name FILE_MANIFEST.txt ! -name SHA256SUMS.txt \
        \( -type f -printf '%y %m %U:%G %T@ %s %p\n' -o -printf '%y %m %U:%G %T@ - %p\n' \) | LC_ALL=C sort )
}

# 1. Not a terminal (a log): a plain line per phase, no carriage returns. Leave the server stopped.
backup "$work/log.out" 'y\nn\n'; rc=$?
[ $rc = 0 ] && ok "a backup to a log exits 0" || { bad "a backup to a log exited $rc:"; cat "$work/log.out"; }
nfiles=$(find "$dbdir" -type f | wc -l)
has "$work/log.out" "^cp -rp $dbdir/\* mariadb-binary-backup-" "the copy is the same cp -rp, printed as before"
has "$work/log.out" "^  copy 100\.0%  done in [0-9]+[smhd]\S*  [0-9.]+/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B/s  $nfiles/$nfiles files$" "log: the copy's last line has 100%, the time, the bytes, the rate and all $nfiles files"
has "$work/log.out" "^  progress: 1/2 hashes the datadir, 2/2 the backup; the ETA is for both$" "log: the verify says what its two passes are"
has "$work/log.out" "^  1/2 datadir 100\.0%  done in .*  $nfiles/$nfiles files$" "log: the datadir pass's last line"
has "$work/log.out" "^  2/2 backup 100\.0%  done in .*  $nfiles/$nfiles files$" "log: the backup pass's last line"
has "$work/log.out" "^BACKUP VERIFICATION: PASSED$" "log: the backup verifies"
grep -q $'\r' "$work/log.out" && bad "log: there are carriage returns in the log" || ok "log: no carriage returns"
b1=$(newest_backup)
mkdir "$work/cp-rp"
cp -rp "$dbdir"/* "$work/cp-rp"
diff <(meta "$b1") <(meta "$work/cp-rp") > "$work/meta.diff" && ok "the backup is what a plain cp -rp gives: types, modes, owners, mtimes, sizes" \
    || { bad "the backup differs from a plain cp -rp copy:"; cat "$work/meta.diff"; }
diff <(meta "$b1") <(meta "$dbdir") > "$work/meta.diff" && ok "the backup has the datadir's modes, owners and mtimes" \
    || { bad "the backup differs from the datadir:"; cat "$work/meta.diff"; }
( cd "$dbdir" && sha256sum --quiet -c "$b1/SHA256SUMS.txt" ) && ok "the datadir checks against the backup's SHA256SUMS.txt" || bad "sha256sum -c of SHA256SUMS.txt failed"
cmp -s <(cd "$dbdir" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum) "$b1/SHA256SUMS.txt" \
    && ok "SHA256SUMS.txt is the verify pipeline's output, as before" || bad "SHA256SUMS.txt is not the verify pipeline's output"

# 2. A terminal (script gives it a pty): one line per phase, rewritten in place. Restart at the end.
service mariadb start || exit 1
sleep 1
( cd "$fixture" && printf 'y\ny\n' | script -qec "php uslims_db_binary_backup.php db_config.php" /dev/null ) > "$work/tty.out" 2>&1; rc=$?
[ $rc = 0 ] && ok "a backup on a terminal exits 0" || { bad "a backup on a terminal exited $rc:"; cat -A "$work/tty.out"; }
# a pty turns each \n into \r\n, so a redraw is a \r that doesn't end a line
for phase in "copy" "1/2 datadir" "2/2 backup"; do
    grep -qaP "[^\r\n]\r  \Q$phase\E 100\.0%  done in" "$work/tty.out" && ok "terminal: the $phase line is redrawn in place, ending at 100%" \
        || { bad "terminal: no in-place $phase line:"; cat -A "$work/tty.out"; }
done
long=$(tr '\r' '\n' < "$work/tty.out" | grep -aE '^  (copy|1/2 datadir|2/2 backup) ' | awk 'length > 79' | head -3)
[ -z "$long" ] && ok "terminal: no progress line is wider than 79 columns" || bad "terminal: lines wider than 79: $long"
has "$work/tty.out" "BACKUP VERIFICATION: PASSED" "terminal: the backup verifies"
has "$work/tty.out" "OK: db is running" "terminal: the server is restarted"

# 3. --no-checksum: the copy's progress; the name + size check is quick and has none.
backup "$work/nock.out" 'y\ny\n' --no-checksum; rc=$?
[ $rc = 0 ] && ok "a --no-checksum backup exits 0" || { bad "a --no-checksum backup exited $rc:"; cat "$work/nock.out"; }
has "$work/nock.out" "^  copy 100\.0%  done in .*  ([0-9]+)/\1 files$" "--no-checksum: the copy's last line"
grep -qE '^  (1/2|2/2) ' "$work/nock.out" && bad "--no-checksum: there is a sha256 progress line" || ok "--no-checksum: no sha256 progress"
has "$work/nock.out" "^BACKUP VERIFICATION: PASSED$" "--no-checksum: the backup verifies"

# 4. Very many files (250,000 more, empty, in one directory), one of them named with a trailing
#    space, so that one sha256sum line has a space before its newline, under PHP's default
#    memory_limit, 128M: the backup still verifies, writes its manifests and reaches the restart
#    prompt (ultrascan-tickets#1442 review, 81-1).
mkdir "$dbdir/scale" || exit 1
php -r 'for ( $i = 0; $i < 250000; ++$i ) { touch( sprintf( "%s/table_%06d.ibd", $argv[1], $i ) ); }' "$dbdir/scale"
touch "$dbdir/scale/trailing-space "
chown -R mysql: "$dbdir/scale" || exit 1
PHP_OPTS="-d memory_limit=128M" backup "$work/many.out" 'y\ny\n'; rc=$?
[ $rc = 0 ] && ok "250,001 more files, one with a trailing space, memory_limit 128M: the backup exits 0" || { bad "250,001 more files, memory_limit 128M: exited $rc:"; tail -20 "$work/many.out"; }
grep -q "Allowed memory size" "$work/many.out" && bad "250,001 more files: PHP ran out of memory" || ok "250,001 more files: PHP doesn't run out of memory"
has "$work/many.out" "^BACKUP VERIFICATION: PASSED$" "250,001 more files: the backup verifies"
has "$work/many.out" "^wrote into .*: BACKUP_MANIFEST.txt, FILE_MANIFEST.txt, SHA256SUMS.txt$" "250,001 more files: the three manifests are written"
has "$work/many.out" "^OK: db is running$" "250,001 more files: it reaches the restart prompt and restarts the server"
b4=$(newest_backup)
grep -qF "  ./scale/trailing-space" "$b4/SHA256SUMS.txt" && ! grep -qF "  ./scale/trailing-space " "$b4/SHA256SUMS.txt" \
    && ok "250,001 more files: SHA256SUMS.txt lists the trailing-space name without its space, as before" \
    || bad "250,001 more files: SHA256SUMS.txt's line for the trailing-space name: $(grep -F trailing-space "$b4/SHA256SUMS.txt" | cat -A)"

[ $fail = 0 ] && echo "binary backup progress: all passed" || echo "binary backup progress: FAILURES"
exit $fail
