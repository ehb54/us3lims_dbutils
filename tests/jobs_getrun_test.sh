#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1422): uslims_jobs.php
# --getrundir and --copyrun, run as us3 against a throwaway MariaDB, with 'localhost' => true
# cluster entries and a stand-in rsync that copies between local paths.
#  - The run directory comes from the job's script; a request whose script names none is in the
#    layout before #1422. A query for the script that fails exits non-zero instead of naming the
#    old layout's directory.
#  - Two LIMS hosts copying the same database and request into one shared work area each get their
#    own test copy, named by listen-config.php's $host_name.
set -u
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has()   { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3: no '$2' in:"; sed 's/^/       /' "$1"; }; }
hasnt() { grep -qF -- "$2" "$1" && { bad "$3: '$2' in:"; sed 's/^/       /' "$1"; } || ok "$3"; }

useradd -m us3 2>/dev/null
work=$(mktemp -d)
chmod 755 "$work"
fixture=$work/dbutils
cp -R /repo/. "$fixture" || exit 1
www=$work/www
shared=$work/shared
mkdir -p "$www/common/class" "$work/bin" "$work/run" "$shared"
mkdir -p ~us3/lims/bin

dbdir=$(mktemp -d)
chown mysql: "$dbdir"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$init" --user=mysql --datadir="$dbdir" > /var/tmp/jobs-getrun-init.log 2>&1 || { tail /var/tmp/jobs-getrun-init.log; exit 1; }
SOCK="$dbdir/server.sock"
"$server" --no-defaults --user=mysql --datadir="$dbdir" --socket="$SOCK" --pid-file="$dbdir/server.pid" \
    --bind-address=127.0.0.1 --port=3306 --skip-name-resolve --log-error="$dbdir/server.log" &
SPID=$!
trap 'kill "$SPID" 2>/dev/null || true' EXIT
for attempt in $(seq 1 60); do
    mysql --no-defaults --socket="$SOCK" -uroot -e 'SELECT 1' > /dev/null 2>&1 && break
    sleep 1
done
sql() { mysql --no-defaults --socket="$SOCK" -uroot -N -B -e "$1"; }
sql 'SELECT 1' > /dev/null || { echo "server did not start:"; tail -5 "$dbdir/server.log"; exit 1; }

script() { printf '#!/bin/bash\n#SBATCH -o %s/stdout\nmodule purge\ncd /tmp\n\ncd %s\n\nmpirun -n 8 us_mpi_analysis x.tar\n' "$1" "$1"; }
sql "CREATE DATABASE uslims3_Demo;
     CREATE TABLE uslims3_Demo.HPCAnalysisRequest ( HPCAnalysisRequestID INT PRIMARY KEY, clusterName TEXT, method TEXT );
     CREATE TABLE uslims3_Demo.HPCAnalysisResult ( HPCAnalysisResultID INT AUTO_INCREMENT PRIMARY KEY,
                                                  HPCAnalysisRequestID INT, gfacID TEXT, jobfile TEXT );
     INSERT INTO uslims3_Demo.HPCAnalysisRequest VALUES ( 42, 'nat.example.org', '2DSA' ), ( 43, 'nat.example.org', '2DSA' );
     INSERT INTO uslims3_Demo.HPCAnalysisResult ( HPCAnalysisRequestID, gfacID, jobfile )
            VALUES ( 43, '9043', NULL ), ( 42, '9042', '$(script "$shared/ultrascan/host-a.example.org/uslims3_Demo-000042")' );
     CREATE USER 'jobs'@'127.0.0.1' IDENTIFIED BY 'jobs-pw';
     GRANT ALL PRIVILEGES ON *.* TO 'jobs'@'127.0.0.1';
     CREATE USER 'nores'@'127.0.0.1' IDENTIFIED BY 'nores-pw';
     GRANT SELECT ON uslims3_Demo.HPCAnalysisRequest TO 'nores'@'127.0.0.1';" || exit 1

config() {  # account, password: the db_config.php uslims_jobs.php reads
    printf '<?php\n$dbhost = "127.0.0.1";\n$user = "%s";\n$passwd = "%s";\n' "$1" "$2" > "$fixture/db_config.php"
    chown us3: "$fixture/db_config.php"; chmod 600 "$fixture/db_config.php"
}
listen() {  # $host_name
    printf '<?php\n$class_dir = "%s/common/class";\n$host_name = "%s";\n' "$www" "$1" > ~us3/lims/bin/listen-config.php
}
cat > "$www/common/global_config.php" <<PHP
<?php
\$cluster_details = [
    'nat'      => [ 'active' => true, 'name' => 'nat.example.org', 'login' => 'us3@nat.example.org', 'localhost' => true,
                    'workdir' => '$shared', 'queue' => 'normal' ],
    'nat-test' => [ 'active' => true, 'name' => 'nat-test.example.org', 'login' => 'us3@nat.example.org', 'localhost' => true,
                    'workdir' => '$shared', 'queue' => 'test' ],
];
PHP
# rsync -avz [--ignore-missing-args] SOURCE... DEST between local paths; a source that is not there is skipped.
cat > "$work/bin/rsync" <<'SH'
#!/bin/bash
args=()
for a in "$@"; do case "$a" in -*) ;; *) args+=( "$a" ) ;; esac; done
dest=${args[-1]}
unset 'args[-1]'
for s in "${args[@]}"; do [ -e "$s" ] && cp -R "$s" "$dest"/; done
exit 0
SH
chmod 755 "$work/bin/rsync"
chown -R us3: "$work/run" "$shared"
jobs() {  # output file, options...
    local out=$1; shift
    ( cd "$work/run" && runuser -u us3 -- env PATH="$work/bin:$PATH" php "$fixture/uslims_jobs.php" --db uslims3_Demo "$@" ) > "$out" 2>&1
}
echo "MariaDB $(sql 'SELECT VERSION()'), PHP $(php -r 'echo PHP_VERSION;')"

config jobs jobs-pw
listen host-a.example.org
jobs /var/tmp/rundir42.out --reqid 42 --getrundir; rc=$?
[ $rc = 0 ] && ok "--getrundir exits 0 for a job whose script names its directory" || bad "--getrundir exited $rc"
has /var/tmp/rundir42.out "us3@nat.example.org:$shared/ultrascan/host-a.example.org/uslims3_Demo-000042" \
    "--getrundir names the directory the job's script changed into"
jobs /var/tmp/rundir43.out --reqid 43 --getrundir; rc=$?
[ $rc = 0 ] && ok "--getrundir exits 0 for a job whose script names no directory" || bad "--getrundir exited $rc"
has /var/tmp/rundir43.out "us3@nat.example.org:$shared/uslims3_Demo-000043" \
    "a job whose script names no directory is in the layout before #1422"

config nores nores-pw
jobs /var/tmp/rundir-nores.out --reqid 42 --getrundir; rc=$?
[ $rc != 0 ] && ok "--getrundir exits non-zero ($rc) when the job's script cannot be read" || bad "--getrundir exited 0 when the job's script could not be read"
has /var/tmp/rundir-nores.out "could not read request 42's job script from uslims3_Demo.HPCAnalysisResult" \
    "--getrundir says the job's script could not be read"
hasnt /var/tmp/rundir-nores.out "$shared/uslims3_Demo-000042" "--getrundir names no directory when the job's script cannot be read"
jobs /var/tmp/copy-nores.out --reqid 42 --copyrun nat-test; rc=$?
[ $rc != 0 ] && ok "--copyrun exits non-zero ($rc) when the job's script cannot be read" || bad "--copyrun exited 0 when the job's script could not be read"
[ ! -e "$work/run/getrun/uslims3_Demo/42" ] && ok "--copyrun fetches nothing when the job's script cannot be read" \
    || bad "--copyrun fetched into $work/run/getrun/uslims3_Demo/42 when the job's script could not be read"

# Two LIMS hosts, each with its own uslims3_Demo request 42 run in its own directory of the shared work area.
config jobs jobs-pw
for h in host-a host-b; do
    d="$shared/ultrascan/$h.example.org/uslims3_Demo-000042"
    mkdir -p "$d"
    echo "$h stdout" > "$d/stdout"
    script "$d" > "$d/us3.slurm"
done
chown -R us3: "$shared"
for h in host-a host-b; do
    sql "UPDATE uslims3_Demo.HPCAnalysisResult SET jobfile='$(script "$shared/ultrascan/$h.example.org/uslims3_Demo-000042")'
         WHERE HPCAnalysisRequestID=42"
    listen "$h.example.org"
    rm -rf "$work/run/getrun"
    jobs /var/tmp/copy-$h.out --reqid 42 --copyrun nat-test; rc=$?
    [ $rc = 0 ] && ok "$h: --copyrun exits 0" || { bad "$h: --copyrun exited $rc"; sed 's/^/       /' /var/tmp/copy-$h.out; }
    has /var/tmp/copy-$h.out "$shared/test/$h.example.org/uslims3_Demo/42" "$h: --copyrun copies into its own test directory"
done
for h in host-a host-b; do
    got=$(cat "$shared/test/$h.example.org/uslims3_Demo/42/stdout" 2>&1)
    [ "$got" = "$h stdout" ] && ok "$h's test copy holds $h's stdout" || bad "$h's test copy holds '$got', not '$h stdout'"
done
[ ! -e "$shared/test/uslims3_Demo" ] && ok "no copy goes to the shared test/<database> directory" \
    || bad "a copy went to $shared/test/uslims3_Demo"

listen CHANGE-ME.example.org
jobs /var/tmp/copy-placeholder.out --reqid 42 --copyrun nat-test; rc=$?
[ $rc != 0 ] && ok "--copyrun exits non-zero ($rc) while \$host_name is the template's placeholder" \
    || bad "--copyrun exited 0 while \$host_name was the template's placeholder"
has /var/tmp/copy-placeholder.out "listen-config.php's \$host_name ('CHANGE-ME.example.org') is not this host's name" \
    "--copyrun says \$host_name is not set"

# Exercise the shared formatter independently of the run directory fixture's minimal SQL schema.
{
    echo '<?php'
    awk '/^function echoline\(/,/^}/' /repo/utility.php
    awk '/^function job_report_row\(/,/^}/' /repo/uslims_jobs.php
    cat <<'PHP'
$row = [ 'gfacID' => 'A-42', 'stdout' => "one\ntwo\n", 'jobfile' => "a\nb", 'lastMessage' => "x\ny" ];
$fields = [ 'gfacID', 'stdout', 'jobfile', 'lastMessage' ];
$prefix = str_repeat( '-', 80 ) . "\nJob ID                 A-42\n";
$tail = "lastMessage            x\ny\n";
if ( job_report_row( $row, $fields, false ) !== $prefix . "stdout                 two\njobfile                b\n" . $tail
     || job_report_row( $row, $fields, true ) !== $prefix . "stdout                 one\ntwo\n\njobfile                a\nb\n" . $tail ) {
    exit(1);
}
PHP
} > "$work/report.php"
php "$work/report.php" && ok "short and full job reports keep labels, spacing and multiline values" || bad "job report formatting"

echo "jobs_getrun_test: $( [ $fail = 0 ] && echo passed || echo FAILED )"
exit $fail
