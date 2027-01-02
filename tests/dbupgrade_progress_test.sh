#!/bin/bash
# Run by tests/run.sh inside a test container, as root, with us3_sql at /us3_sql (the standard) and
# /us3_sql_base (a latin1 schema from before it). dbupgrade's stage1 and stage2 show the progress of their
# long phases (progress_db.php). First tests/progress_db_test.php checks its parts against a throwaway server;
# then both stages run on three latin1 instances, to a log and on a terminal. With the base's dbutils
# (BASE_REF, from /repo's git; by default the last access upgrade before progress was merged) they also
# run on the same instances, and everything they write -- the output apart from the progress lines, the
# package's files, the imported databases and the import's record counts -- must be the same.
set -u
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has() { grep -qaE -- "$2" "$1" && ok "$3" || { bad "$3: no /$2/ in:"; sed 's/^/       /' "$1" | tail -40; }; }

if [ ! -f /us3_sql/us3.sql ] || [ ! -f /us3_sql_base/us3.sql ]; then
    echo "note: no us3_sql mounted; tests/dbupgrade_progress_test.sh is skipped"
    exit 0
fi

work=$(mktemp -d)
chmod 755 "$work"
dbdir=$work/datadir
mkdir -p "$dbdir" /var/lib/mysql
chown mysql: "$dbdir" /var/lib/mysql
init=$(command -v mariadb-install-db || command -v mysql_install_db)
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$init" --user=mysql --datadir="$dbdir" > "$work/init.log" 2>&1 || { tail "$work/init.log"; exit 1; }
# the clients' and PHP's default socket, so localhost reaches it as on a LIMS host
"$server" --no-defaults --user=mysql --datadir="$dbdir" --socket=/var/lib/mysql/mysql.sock --pid-file="$dbdir/server.pid" \
    --skip-networking --skip-name-resolve --log-error="$dbdir/server.log" --max-allowed-packet=256M &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true' EXIT
for i in $(seq 1 60); do
    mysql --no-defaults -uroot -e 'SELECT 1' > /dev/null 2>&1 && break
    sleep 1
done
mysql --no-defaults -uroot -e 'SELECT 1' > /dev/null 2>&1 || { echo "the server did not start:"; tail -5 "$dbdir/server.log"; exit 1; }
PW=fixture-root-pw
mysql --no-defaults -uroot -e "SET PASSWORD FOR 'root'@'localhost' = PASSWORD('$PW')" 2>/dev/null \
    || mysql --no-defaults -uroot -e "ALTER USER 'root'@'localhost' IDENTIFIED VIA mysql_native_password USING PASSWORD('$PW')" || exit 1
sql() { mysql --no-defaults -uroot -p"$PW" -N -B -e "$1"; }
echo "MariaDB $(sql 'SELECT VERSION()'), PHP $(php -r 'echo PHP_VERSION;')"

# what stage2 reads on a LIMS host: the us3_sql checkout and the LIMS accounts' passwords
mkdir -p /home/us3/lims/database
cp -R /us3_sql /home/us3/lims/database/sql
printf '[us3php]\npassword = us3php-pw\n[gfac]\npassword = gfac-pw\n' > /home/us3/lims/.us3lims.ini

mkdir -p "$work/units"
WORK="$work/units" DB_PW="$PW" php -d error_reporting=E_ALL -d display_errors=1 /repo/tests/progress_db_test.php || fail=1

# Three latin1 instances, as stage1 finds them on a host before the upgrade: one with 40 MB of raw data and
# 60,000 models, one nearly empty, one with UTF-8 stored in latin1 (repaired at the import). The same each
# time it is made (fixed GUIDs and clock), so that two runs' packages can be compared.
fixture() {
    sql "DROP DATABASE IF EXISTS newus3; DROP DATABASE IF EXISTS gfac;
         CREATE DATABASE newus3; CREATE DATABASE gfac;
         CREATE TABLE gfac.analysis ( id int PRIMARY KEY, status varchar(32) );
         CREATE TABLE newus3.metadata ( dbname varchar(80), dbuser varchar(80), dbpasswd varchar(80),
                                        secure_user varchar(80), secure_pw varchar(80) )" || exit 1
    local db
    for db in uslims3_alpha uslims3_beta uslims3_gamma; do
        sql "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db CHARACTER SET latin1 COLLATE latin1_swedish_ci;
             INSERT INTO newus3.metadata VALUES ( '$db', '${db}_u', '${db}-pw', '${db}_s', '${db}-spw' )" || exit 1
        ( cd /us3_sql_base && mysql --no-defaults -uroot -p"$PW" --init-command='SET TIMESTAMP = 1600000000' $db < us3.sql ) || exit 1
    done
    sql "SET FOREIGN_KEY_CHECKS = 0; SET SESSION sql_mode = ''; SET TIMESTAMP = 1600000000;
         INSERT INTO uslims3_alpha.people ( personID, personGUID, fname, lname, email, password, activated, userlevel )
             VALUES ( 2, 'a0000000-0000-0000-0000-000000000002', 'Ana', 'Lee', 'a@example.org', MD5( 'pw' ), 1, 2 );
         INSERT INTO uslims3_alpha.rawData ( rawDataGUID, label, filename, data, comment, experimentID, solutionID, channelID, lastUpdated )
             SELECT CONCAT( 'b0000000-0000-0000-0000-', LPAD( s.seq, 12, '0' ) ), CONCAT( 'run ', s.seq ), CONCAT( 'f', s.seq, '.auc' ),
                    ( SELECT GROUP_CONCAT( SHA2( CONCAT( s.seq, '-', x.seq ), 256 ) SEPARATOR '' ) FROM uslims3_alpha.seq_1_to_15000 x ),
                    'raw', 1, 1, 1, '2021-03-04 05:06:07' FROM uslims3_alpha.seq_1_to_40 s;
         INSERT INTO uslims3_alpha.model ( editedDataID, modelGUID, description, xml, lastUpdated )
             SELECT 1, CONCAT( 'c0000000-0000-0000-0000-', LPAD( seq, 12, '0' ) ), CONCAT( 'model ', seq ), REPEAT( CONCAT( '<s v=\"', seq, '\"/>' ), 12 ), '2021-03-04 05:06:07'
             FROM uslims3_alpha.seq_1_to_60000;
         INSERT INTO uslims3_gamma.people ( personID, personGUID, fname, lname, email, password, activated, userlevel )
             VALUES ( 2, 'd0000000-0000-0000-0000-000000000002', X'4AC3BC7267656E', X'4DFC6C6C6572', 'j@example.org', MD5( 'pw' ), 1, 2 );
         INSERT INTO uslims3_gamma.project ( projectID, projectGUID, description, goals, status, lastUpdated )
             VALUES ( 1, 'e0000000-0000-0000-0000-000000000001', X'53C3A46E6765', 'plain', 'other', '2020-01-02 03:04:05' );
         INSERT INTO uslims3_gamma.rawData ( rawDataGUID, label, filename, data, comment, experimentID, solutionID, channelID, lastUpdated )
             SELECT CONCAT( 'f0000000-0000-0000-0000-', LPAD( seq, 12, '0' ) ), CONCAT( 'run ', seq ), 'g.auc', REPEAT( SHA2( seq, 256 ), 4000 ), NULL, 1, 1, 1, '2021-03-04 05:06:07'
             FROM uslims3_gamma.seq_1_to_8;" || exit 1
}

# a dbutils copy as installed, with its db_config.php and the my.cnf files the stages read
install() { # $1 source tree, $2 destination
    rm -rf "$2"
    mkdir -p "$2"
    cp -R "$1"/. "$2" || exit 1
    printf "<?php\n\$dbhost = 'localhost';\n\$user = 'root';\n\$passwd = '%s';\n" "$PW" > "$2/db_config.php"
    printf '[client]\npassword=%s\nmax_allowed_packet=256M\n[mysqldump]\npassword=%s\nmax_allowed_packet=256M\n' "$PW" "$PW" > "$2/my.cnf"
    cp "$2/my.cnf" "$2/dbupgrade/my.cnf"
    chmod 600 "$2/db_config.php" "$2/my.cnf" "$2/dbupgrade/my.cnf"
}

# Each stage runs under PHP's default memory_limit, 128M, and writes its peak memory (PHP's own, as
# memory_get_peak_usage( true ) gives it) to $3.peak.
cat > "$work/peak.php" <<'PHP'
<?php
register_shutdown_function( function () {
    file_put_contents( getenv( 'PEAK_FILE' ), memory_get_peak_usage( true ) );
} );
PHP
PHP_OPTS="-d memory_limit=128M -d auto_prepend_file=$work/peak.php"
# runs stage $1 of the dbutils at $2 to $3 (a log), or on a terminal when $4 is "tty"; its exit status in $3.rc;
# STAGE_OPTS: the stage's options
stage() {
    local cmd=stage1_export_dbinsts.php answers=''
    [ "$1" = 2 ] && { cmd=stage2_import_dbinsts.php; answers='y\ny\ny\ny\n'; }
    sleep 1   # the work directories are named to the second
    if [ "${4:-}" = tty ]; then
        ( cd "$2/dbupgrade" && printf "$answers" | PEAK_FILE="$3.peak" COLUMNS=100 script -qec "php $PHP_OPTS $cmd ${STAGE_OPTS:-} testhost" /dev/null ) > "$3" 2>&1
    else
        ( cd "$2/dbupgrade" && printf "$answers" | PEAK_FILE="$3.peak" php $PHP_OPTS $cmd ${STAGE_OPTS:-} testhost ) > "$3" 2>&1
    fi
    echo $? > "$3.rc"
}
mib() { awk -v b="$(cat "$1" 2>/dev/null || echo 0)" 'BEGIN { printf "%.1f", b / 1048576 }'; }

PROGRESS='^  (character set check|record counts|export|fingerprints|compress|package|extract|reading the dumps|import|content check)( [0-9]+/[0-9]+ [^ ]+)? +[0-9.]+%  '
# the output as it reads on a terminal, without the progress lines and with the work directories' times
plain() {
    sed 's/\r$//' "$1" | awk -F'\r' '{ print $NF }' | grep -avE "$PROGRESS" \
        | sed -E 's/(export|import)-testhost-[0-9]{14}/\1-testhost-TS/g'
}
# the package's files, the dumps decompressed without mysqldump's date line
package() { # $1 dbutils copy, $2 output directory
    rm -rf "$2"; mkdir -p "$2"
    tar tf "$1/dbupgrade/export-full-testhost.tar" > "$2.list"
    tar xf "$1/dbupgrade/export-full-testhost.tar" -C "$2"
    local f
    for f in "$2"/*.gz; do zcat "$f" | grep -v '^-- Dump completed on' > "${f%.gz}.unzipped"; rm "$f"; done
}
# the imported instances, routines and triggers included; the time stage2 records its people_audit
# migration at is the run's own, so that table's rows are listed with it masked
databases() { # $1 output file
    local db m=_dbutils_people_audit_utc_migrated rv=_dbutils_row_versions
    for db in uslims3_alpha uslims3_beta uslims3_gamma; do
        mysqldump --no-defaults -uroot -p"$PW" --skip-dump-date --routines --triggers --events --ignore-table=$db.$m --ignore-table=$db.$rv \
            --ignore-table=$db._dbutils_web_account --ignore-table=$db._dbutils_token_accounts $db
        mysqldump --no-defaults -uroot -p"$PW" --skip-dump-date --no-data $db $m $rv
        # The base predates the foreign-keys marker. Check it separately below.
        sql "SELECT step, doneAt IS NOT NULL FROM $db.$rv WHERE step <> 'foreign-keys' ORDER BY step"
        sql "SELECT * FROM $db.$m" | sed -E 's/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\t/(the run'"'"'s time)\t/'
    done | grep -v '^-- Dump completed' > "$1"
}
# a diff, its long lines (a dump's INSERT) cut
short() { cut -c1-300 | head -${1:-20}; }

# Every run installs at the same path, which stage2's lines name.
U=$work/dbutils

# 1. This branch, to a log.
B=$U
install /repo "$B"
fixture
# The historical exporter omitted counters such as AUTO_INCREMENT=1.
# Capture live values before export independently of either exporter.
for db in uslims3_alpha uslims3_beta uslims3_gamma; do
    sql "SELECT CONCAT('alter table ', TABLE_NAME, ' auto_increment=', AUTO_INCREMENT, ';')
         FROM information_schema.TABLES WHERE TABLE_SCHEMA='$db' AND AUTO_INCREMENT IS NOT NULL
         AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME" > "$work/$db.sql" || exit 1
    [ -s "$work/$db.sql" ] || exit 1
done
stage 1 "$B" "$work/s1.log"
stage 2 "$B" "$work/s2.log"
[ "$(cat "$work/s1.log.rc")" = 0 ] && ok "log: stage1 exits 0" || { bad "log: stage1 exited $(cat "$work/s1.log.rc")"; tail -30 "$work/s1.log"; }
[ "$(cat "$work/s2.log.rc")" = 0 ] && ok "log: stage2 exits 0" || { bad "log: stage2 exited $(cat "$work/s2.log.rc")"; tail -30 "$work/s2.log"; }
grep -q $'\r' "$work/s1.log" "$work/s2.log" && bad "log: there are carriage returns in a log" || ok "log: no carriage returns"
done_line() { # $1 log, $2 label (a regex), $3 what follows the time, $4 what it is
    has "$1" "^  $2 100\.0%  done in [0-9]+[smhd]\S*  $3$" "$4"
}
done_line "$work/s1.log" "character set check" "[0-9.]+[kM]? rows/s  3 databases" "log: stage1's character set check ends with a line for all 3 databases"
done_line "$work/s1.log" "record counts" "[0-9.]+[kM]? rows/s  3 databases" "log: stage1's record counts end with a line for all 3 databases"
for i in 1 2 3; do
    db=$(echo alpha beta gamma | cut -d' ' -f$i)
    done_line "$work/s1.log" "export $i/3 uslims3_$db" "[0-9.]+/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B/s  table ([0-9]+)/\1" "log: stage1's export of $i/3 uslims3_$db ends at 100% with all its tables"
    done_line "$work/s1.log" "fingerprints $i/3 uslims3_$db" "([0-9.]+[kM]? rows/s  )?[0-9]+ tables" "log: stage1's fingerprints of $i/3 uslims3_$db end at 100%"
    done_line "$work/s1.log" "compress $i/3 uslims3_$db" "[0-9.]+/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B/s" "log: stage1's compression of $i/3 uslims3_$db ends at 100%"
    done_line "$work/s2.log" "import $i/3 uslims3_$db" "[0-9.]+/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B/s" "log: stage2's import of $i/3 uslims3_$db ends at 100%"
    done_line "$work/s2.log" "content check $i/3 uslims3_$db" "([0-9.]+[kM]? rows/s  )?[0-9]+ tables" "log: stage2's content check of $i/3 uslims3_$db ends at 100%"
done
done_line "$work/s1.log" "package" "[0-9.]+/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B/s" "log: stage1's package ends at 100%"
done_line "$work/s2.log" "extract" "[0-9.]+/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B/s" "log: stage2's extraction ends at 100%"
done_line "$work/s2.log" "reading the dumps" "[0-9.]+/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B/s  3 databases" "log: stage2's reading of the dumps ends with a line for all 3 databases"
done_line "$work/s2.log" "record counts" "[0-9.]+[kM]? rows/s  3 databases" "log: stage2's record counts end with a line for all 3 databases"
has "$work/s2.log" "^uslims3_gamma: every table's content matches the export$" "log: the imported content matches the export's fingerprints"
has "$work/s2.log" "^repaired uslims3_gamma\.people\.fname: 1 rows$" "log: the UTF-8 stored in latin1 is repaired"
# each progress line sits between the lines it belongs between, as the stage prints them
awk '/^starting: exporting uslims3_alpha to /{a=NR} /^  export 1\/3 uslims3_alpha 100\.0%/{b=NR} /^complete: exporting uslims3_alpha to /{c=NR}
     END { exit !( a && b > a && c > b ) }' "$work/s1.log" \
    && ok "log: an export's last line comes between its starting and complete lines" || bad "log: the export's line is out of place"
# The older baseline does not record destination grants. Check both
# local markers against the grants for each restored owner before comparing dumps.
cat > "$work/check_markers.php" <<'PHP'
<?php
require '/repo/utility.php';
$conn = mysqli_connect( 'localhost', 'root', getenv( 'DB_PW' ) );
foreach ( [ 'uslims3_alpha', 'uslims3_beta', 'uslims3_gamma' ] as $db ) {
    $user = $db . '_u';
    $pw = $db . '-pw';
    $web = web_account_statements( '/us3_sql', 'mysql --defaults-file=' . $argv[1] . ' -u root', $db, $user, $pw );
    if ( !$web ) exit( 1 );
    $expected = [ '_dbutils_web_account' => hash( 'sha256', implode( "\n", $web ) ),
                  '_dbutils_token_accounts' => token_grant_checksum( $conn, $db, $user, $pw ) ];
    foreach ( $expected as $table => $checksum ) {
        $result = mysqli_query( $conn, "SELECT checksum FROM $db.$table" );
        if ( !$result || mysqli_num_rows( $result ) !== 1 || mysqli_fetch_row( $result )[0] !== $checksum ) {
            echo "incorrect marker in $db.$table\n";
            exit( 1 );
        }
    }
}
PHP
DB_PW="$PW" php "$work/check_markers.php" "$B/my.cnf" && ok "restored account markers match" || bad "restored account markers"
# Check every source count plus the version sequence and access seeds.
versioned=0
[ -f /us3_sql/us3_row_versions.sql ] && versioned=1
for name in alpha beta gamma; do
    [ "$(sql "SELECT COUNT(*) FROM uslims3_$name._dbutils_row_versions WHERE step = 'foreign-keys' AND doneAt IS NOT NULL")" = 1 ] \
        && ok "log: $name completed foreign-key validation" || bad "log: $name missing foreign-key validation"
    counts=testhost-uslims3_$name-record-counts.txt
    awk -v versioned="$versioned" '
        NR == FNR { old[$1] = $2; next }
        $1 in old { if (old[$1] != $2) bad=1; delete old[$1]; next }
        $1 == "us3_row_version_seq" && $2 == 1 { seq++; next }
        $1 == "access_policy_baseline" && $2 == 12 { baseline++; next }
        $1 == "authSessionIssuer" && $2 == 1 { issuer++; next }
        $2 != 0 { bad=1 }
        END { exit (bad || length(old) || seq+0 != versioned || baseline != 1 || issuer != 1) }
    ' "$B"/dbupgrade/import-testhost-*/"export-$counts" "$B"/dbupgrade/import-testhost-*/"import-$counts" \
        && ok "log: $name preserves source counts and expected seeds" || bad "log: $name record counts differ"
done
package "$B" "$work/branch-package"
databases "$work/branch-databases.sql"
mkdir -p "$work/branch-counts" && cp "$B"/dbupgrade/import-testhost-*/import-testhost-*-record-counts.txt "$work/branch-counts/"

# 2. Compare both runs with identical migration semantics. The parent of
# progress_db.php predates row versions, shared tables and token accounts.
BASE_REF=${BASE_REF:-502cfdf95177d8b26f55edbbf2d9a9966e41b941}
if [ -n "$BASE_REF" ] && git -c safe.directory='*' -C /repo rev-parse -q --verify "$BASE_REF^{commit}" > /dev/null 2>&1; then
    mkdir -p "$work/base-src"
    git -c safe.directory='*' -C /repo archive "$BASE_REF" | tar -x -C "$work/base-src"
    A=$U
    install "$work/base-src" "$A"
    fixture
    stage 1 "$A" "$work/b1.log"
    stage 2 "$A" "$work/b2.log"
    # Require the rehearsal and its two expected repairs before replacement.
    sed -i '/^All dumps fit$/i\
Checking imported rows for uslims3_alpha before replacement\
Checking imported rows for uslims3_beta before replacement\
Checking imported rows for uslims3_gamma before replacement\
repaired _dbutils_rehearsal.people.fname: 1 rows\
repaired _dbutils_rehearsal.project.description: 1 rows' "$work/b2.log"
    echo "base: $BASE_REF ($(git -c safe.directory='*' -C /repo rev-parse --short "$BASE_REF"))"
    for s in 1 2; do
        [ "$(cat "$work/b$s.log.rc")" = "$(cat "$work/s$s.log.rc")" ] && ok "stage$s exits as the base's does" \
            || bad "stage$s exited $(cat "$work/s$s.log.rc"), the base's $(cat "$work/b$s.log.rc")"
        grep -qaE "$PROGRESS" "$work/b$s.log" && bad "the base's stage$s has progress lines" || true
        diff <(plain "$work/b$s.log") <(plain "$work/s$s.log") > "$work/out$s.diff" \
            && ok "stage$s's output without its progress lines is the base's, line for line" \
            || { bad "stage$s's output differs from the base's:"; short 40 < "$work/out$s.diff"; }
    done
    # the progress doesn't need more memory: each stage's peak is the base's, give or take 2 MiB (PHP
    # takes memory in 2 MiB pieces)
    for s in 1 2; do
        b=$(cat "$work/b$s.log.peak" 2>/dev/null || echo 0); n=$(cat "$work/s$s.log.peak" 2>/dev/null || echo 0)
        [ "$b" -gt 0 ] && [ "$n" -gt 0 ] && [ "$n" -le $(( b + 2097152 )) ] \
            && ok "stage$s's peak memory is the base's or within 2 MiB of it: $(mib "$work/s$s.log.peak") MiB, the base's $(mib "$work/b$s.log.peak") MiB" \
            || bad "stage$s's peak memory: $(mib "$work/s$s.log.peak") MiB, the base's $(mib "$work/b$s.log.peak") MiB"
    done
    package "$A" "$work/base-package"
    cmp -s "$work/base-package.list" "$work/branch-package.list" && ok "the package lists the base's files, in its order" \
        || { bad "the package's files differ from the base's:"; diff "$work/base-package.list" "$work/branch-package.list"; }
    for db in uslims3_alpha uslims3_beta uslims3_gamma; do
        cp "$work/$db.sql" "$work/base-package/export-testhost-$db-autoincrements.sql" || exit 1
    done
    diff -r "$work/base-package" "$work/branch-package" > "$work/package.diff" \
        && ok "the exported counters match the source and all other files match the base" \
        || { bad "the package's files differ from the base's:"; short < "$work/package.diff"; }
    databases "$work/base-databases.sql"
    # The access baseline already includes triggers. Only older baselines
    # need the procedure-only marker upgraded before the exact dump comparison.
    if [ -f /us3_sql/us3_row_version_triggers.sql ]; then
        read -r old new < <(php -r '
            require "/repo/utility.php";
            $sql = sql_file_expanded("/us3_sql", "us3_procedures.sql");
            $triggers = file_get_contents("/us3_sql/us3_row_version_triggers.sql");
            if (!$sql || !$triggers) exit(1);
            echo hash("sha256", $sql), " ", hash("sha256", $sql . $triggers), PHP_EOL;
        ') || exit 1
        if [ "$(grep -c "RETURN '$new:" "$work/base-databases.sql")" != 3 ]; then
            [ "$(grep -c "RETURN '$old:" "$work/base-databases.sql")" = 3 ] || bad "expected three legacy procedure markers"
            sed -i "s/RETURN '$old:/RETURN '$new:/" "$work/base-databases.sql"
        fi
    fi
    cmp -s "$work/base-databases.sql" "$work/branch-databases.sql" && ok "the imported databases are the base's, routines and triggers included" \
        || { bad "the imported databases differ from the base's:"; diff "$work/base-databases.sql" "$work/branch-databases.sql" | short; }
    mkdir -p "$work/base-counts" && cp "$A"/dbupgrade/import-testhost-*/import-testhost-*-record-counts.txt "$work/base-counts/"
    diff -r "$work/base-counts" "$work/branch-counts" > /dev/null && ok "the import's record counts are the base's" \
        || bad "the import's record counts differ from the base's"
else
    bad "setup: no base to compare with: ${BASE_REF:-the access upgrade before progress was merged} is not in /repo's git (a shallow clone?); set BASE_REF to a revision of dbutils without the progress"
fi

# 3. This branch on a terminal (script gives it a pty): each long phase is one line, redrawn in place.
T=$U
install /repo "$T"
fixture
stage 1 "$T" "$work/s1.tty" tty
stage 2 "$T" "$work/s2.tty" tty
for s in 1 2; do
    [ "$(cat "$work/s$s.tty.rc")" = 0 ] && ok "terminal: stage$s exits 0" || { bad "terminal: stage$s exited $(cat "$work/s$s.tty.rc")"; tail -30 "$work/s$s.tty"; }
done
# a pty turns each \n into \r\n, so a redraw is a \r that doesn't end a line
redrawn() { # $1 transcript, $2 label (a regex)
    grep -qaP "[^\r\n]\r  $2 100\.0%  done in" "$1" && ok "terminal: the $2 line is redrawn in place, ending at 100%" \
        || { bad "terminal: no in-place line for $2:"; cat -A "$1" | short; }
}
# a phase over all the instances, whose lines the stage's own come between: drawn for each instance, then
# a last line at 100%
spanning() { # $1 transcript, $2 label, $3 which
    local n
    n=$(grep -aoP "\r  \Q$2\E [123]/3 uslims3_\w+ +[0-9.]+%  ETA " "$1" | sed -E 's/.* ([123])\/3 .*/\1/' | sort -u | wc -l)
    [ "$n" = 3 ] && grep -qaP "\r  \Q$2\E 100\.0%  done in \S+  .*3 databases" "$1" \
        && ok "terminal: $3's line is drawn in place for each of the 3 instances, then ends at 100%" \
        || { bad "terminal: $3's line is drawn for $n instances, or it has no last line:"; cat -A "$1" | short; }
}
spanning "$work/s1.tty" "character set check" "stage1's character set check"
spanning "$work/s1.tty" "record counts" "stage1's record counts"
redrawn "$work/s1.tty" "export 1/3 uslims3_alpha"
redrawn "$work/s1.tty" "fingerprints 1/3 uslims3_alpha"
redrawn "$work/s1.tty" "compress 1/3 uslims3_alpha"
redrawn "$work/s1.tty" "package"
redrawn "$work/s2.tty" "extract"
redrawn "$work/s2.tty" "reading the dumps"
redrawn "$work/s2.tty" "import 1/3 uslims3_alpha"
redrawn "$work/s2.tty" "content check 1/3 uslims3_alpha"
spanning "$work/s2.tty" "record counts" "stage2's record counts"
long=$(sed 's/\r$//' "$work/s1.tty" "$work/s2.tty" | tr '\r' '\n' | grep -aE "$PROGRESS" | awk 'length > 99' | head -3)
[ -z "$long" ] && ok "terminal: no progress line is wider than the terminal's 100 columns, less one" || bad "terminal: lines wider than 99: $long"
# a terminal also shows stage2's prompts, each with the answer typed, and the answers as they are typed
for s in 1 2; do
    diff <(plain "$work/s$s.log") <(plain "$work/s$s.tty" | grep -avE '^y$|\(y or n\) : y$') > "$work/tty$s.diff" \
        && ok "terminal: stage$s's own lines are those it writes to a log, each on a line of its own" \
        || { bad "terminal: stage$s's lines differ from the log's:"; short < "$work/tty$s.diff"; }
done
has "$work/s2.tty" "uslims3_gamma: every table's content matches the export" "terminal: the imported content matches the export's fingerprints"

# 4. stage2 with --skip-db (#1446) on the same package: the place (i/n) and the totals count only the
#    dbinstances it processes.
STAGE_OPTS="--skip-db uslims3_beta" stage 2 "$T" "$work/skip.log"
[ "$(cat "$work/skip.log.rc")" = 0 ] && ok "--skip-db: stage2 exits 0" || { bad "--skip-db: stage2 exited $(cat "$work/skip.log.rc")"; tail -30 "$work/skip.log"; }
done_line "$work/skip.log" "import 1/2 uslims3_alpha" "[0-9.]+/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B/s" "--skip-db: the first instance imported is 1 of 2"
done_line "$work/skip.log" "import 2/2 uslims3_gamma" "[0-9.]+/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B/s" "--skip-db: the second is 2 of 2"
done_line "$work/skip.log" "reading the dumps" "[0-9.]+/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B/s  2 databases" "--skip-db: the dumps read are the 2 processed"
done_line "$work/skip.log" "record counts" "[0-9.]+[kM]? rows/s  2 databases" "--skip-db: the record counts are of the 2 processed"
grep -qaE "^  [a-z ]+ [0-9]/[0-9] uslims3_beta " "$work/skip.log" && bad "--skip-db: a progress line names the skipped dbinstance" \
    || ok "--skip-db: no progress line names the skipped dbinstance"
has "$work/skip.log" "^uslims3_beta: skipped, left as it was$" "--skip-db: the skipped dbinstance is left as it was"

for s in s1.log s2.log s1.tty s2.tty; do echo "peak memory, $s: $(mib "$work/$s.peak") MiB"; done
[ $fail = 0 ] && echo "dbupgrade progress: all passed" || echo "dbupgrade progress: FAILURES"
exit $fail
