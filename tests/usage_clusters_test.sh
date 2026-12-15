#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1461): uslims_usage.php
# --csv and --summary-info, run as us3 against a throwaway uslims3_global.
#  - By default, as before: the clusters are grouped into the sites of $usage_consolidation, and
#    only the approved sites are listed unless --csv-all.
#  - With --by-cluster, the CSV has a column for each cluster recorded in the usage of the years
#    asked for, under the name it was recorded with: no fixed list decides which clusters show,
#    or folds one into another, and a cluster used only in other years has no column; and
#    --summary-info lists each cluster with its first and last use.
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

dbdir=$(mktemp -d)
chown mysql: "$dbdir"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$init" --user=mysql --datadir="$dbdir" > /var/tmp/usage-init.log 2>&1 || { tail /var/tmp/usage-init.log; exit 1; }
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

# 2026: March, 1 h on 8 cores on the appliance's own node and 1 h on 16 cores on a remote
# cluster; April, 0.5 h on 4 cores on the remote cluster under another name it had.
# 2025: June, 1 h on 8 cores on a cluster retired since.
sql "CREATE DATABASE uslims3_global;
     CREATE TABLE uslims3_global.submissions ( HPCAnalysis_ID INT, db TEXT, DateTime DATETIME, EndDateTime DATETIME,
         CPUTime DOUBLE, Cluster_Name TEXT, CPU_Number INT, Result_Count INT, InvestigatorID INT,
         Investigator_Name TEXT, SubmitterID INT, Submitter_Name TEXT );
     INSERT INTO uslims3_global.submissions VALUES
       ( 1, 'uslims3_A', '2026-03-10 10:00:00', '2026-03-10 11:00:00', 3600, 'us3iab-node0.localhost',   8, 1, 1, 'Doe, J', 1, 'Doe, J' ),
       ( 2, 'uslims3_A', '2026-03-12 10:00:00', '2026-03-12 11:00:00', 3600, 'remote.example.org',      16, 1, 1, 'Doe, J', 1, 'Doe, J' ),
       ( 3, 'uslims3_A', '2026-04-02 10:00:00', '2026-04-02 10:30:00', 1800, 'remote-old.example.org',   4, 1, 1, 'Doe, J', 1, 'Doe, J' ),
       ( 4, 'uslims3_A', '2025-06-20 10:00:00', '2025-06-20 11:00:00', 3600, 'retired.example.org',      8, 1, 1, 'Doe, J', 1, 'Doe, J' );
     CREATE USER 'usage'@'127.0.0.1' IDENTIFIED BY 'usage-pw';
     GRANT ALL PRIVILEGES ON *.* TO 'usage'@'127.0.0.1';" || exit 1

# The remote cluster's two names make one site, which is approved; the others are not in the lists.
cat > "$fixture/db_config.php" <<'PHP'
<?php
$dbhost = "127.0.0.1";
$user = "usage";
$passwd = "usage-pw";
$usage_consolidation_add = [ 'remote.example.org' => 'remotesite', 'remote-old.example.org' => 'remotesite' ];
$usage_approvedList_add = [ 'remotesite' ];
PHP
chown us3: "$fixture/db_config.php"; chmod 600 "$fixture/db_config.php"

usage() {  # output file, options...
    local out=$1 rc; shift
    ( cd "$fixture" && runuser -u us3 -- php uslims_usage.php "$@" ) > "$out" 2>&1; rc=$?
    [ $rc = 0 ] && ok "$(basename "$out"): exits 0" || { bad "$(basename "$out"): exited $rc:"; sed 's/^/       /' "$out"; }
}
echo "MariaDB $(sql 'SELECT VERSION()'), PHP $(php -r 'echo PHP_VERSION;')"

head='"Server","Year","Month",'

# The default, as before: sites, the approved ones unless --csv-all.
usage /var/tmp/csv-site.out --csv 2026 2026
has   /var/tmp/csv-site.out "$head\"CpuHrs-remotesite\",\"CpuHrs-TOTAL\"" "default: the approved site alone"
has   /var/tmp/csv-site.out '"2026","Mar","16.00","16.00"' "default: March, the site's 16 core-hours"
has   /var/tmp/csv-site.out '"2026","Apr","2.00","2.00"' "default: April, the other name counts under the site"
usage /var/tmp/csv-site-all.out --csv 2026 2026 --csv-all
has   /var/tmp/csv-site-all.out "$head\"CpuHrs-remotesite\",\"CpuHrs-retired.example.org\",\"CpuHrs-us3iab-node0.localhost\",\"CpuHrs-TOTAL\"" \
    "--csv-all: every recorded cluster, of any year, grouped into sites"
has   /var/tmp/csv-site-all.out '"2026","Mar","16.00","0.00","8.00","24.00"' "--csv-all: March"

# --by-cluster: each recorded cluster of the years asked for, under its recorded name.
usage /var/tmp/csv-2026.out --csv 2026 2026 --by-cluster
has   /var/tmp/csv-2026.out "$head\"CpuHrs-remote-old.example.org\",\"CpuHrs-remote.example.org\",\"CpuHrs-us3iab-node0.localhost\",\"CpuHrs-TOTAL\"" \
    "--by-cluster: a column for each cluster recorded in 2026, under its recorded name"
hasnt /var/tmp/csv-2026.out 'retired.example.org' "--by-cluster: a cluster used only in other years has no column"
hasnt /var/tmp/csv-2026.out 'CpuHrs-remotesite' "--by-cluster: no site grouping"
has   /var/tmp/csv-2026.out '"2026","Mar","0.00","16.00","8.00","24.00"' "--by-cluster: March, 16 and 8 core-hours"
has   /var/tmp/csv-2026.out '"2026","Apr","2.00","0.00","0.00","2.00"' "--by-cluster: April, 2 core-hours under the other name"
has   /var/tmp/csv-2026.out '"2026","Total","2.00","16.00","8.00","26.00"' "--by-cluster: the year's total row"
has   /var/tmp/csv-2026.out '"All","Total","2.00","16.00","8.00","26.00"' "--by-cluster: the all-years total row"
usage /var/tmp/csv-2026-all.out --csv 2026 2026 --by-cluster --csv-all
cmp -s /var/tmp/csv-2026.out /var/tmp/csv-2026-all.out && ok "--by-cluster: --csv-all changes nothing" \
    || { bad "--by-cluster: --csv-all changed the output:"; diff /var/tmp/csv-2026.out /var/tmp/csv-2026-all.out | sed 's/^/       /'; }
usage /var/tmp/csv-2025.out --csv 2025 2025 --by-cluster
has   /var/tmp/csv-2025.out "$head\"CpuHrs-retired.example.org\",\"CpuHrs-TOTAL\"" "--by-cluster 2025: the retired cluster alone"
has   /var/tmp/csv-2025.out '"2025","Jun","8.00","8.00"' "--by-cluster 2025: June's 8 core-hours"

# --summary-info: as before by default; first and last use with --by-cluster.
usage /var/tmp/summary-site.out --summary-info
has   /var/tmp/summary-site.out 'Clusters used' "default --summary-info lists the clusters used"
hasnt /var/tmp/summary-site.out 'first and last use' "default --summary-info: no first and last use"
has   /var/tmp/summary-site.out 'Clusters used but not consolidated' "default --summary-info: names outside the sites"
sed -n '/not consolidated/,$p' /var/tmp/summary-site.out > /var/tmp/summary-site.noconsol
has   /var/tmp/summary-site.noconsol 'us3iab-node0.localhost' "default --summary-info: the appliance node is outside the sites"
hasnt /var/tmp/summary-site.noconsol 'remote.example.org' "default --summary-info: the site's names are not listed as outside"
usage /var/tmp/summary.out --summary-info --by-cluster
has   /var/tmp/summary.out 'Clusters used, first and last use' "--by-cluster --summary-info lists the clusters used"
for c in 'remote-old.example.org 2026-04-02' 'remote.example.org 2026-03-12' 'retired.example.org 2025-06-20' \
         'us3iab-node0.localhost 2026-03-10'; do
    set -- $c
    has /var/tmp/summary.out "$(printf '%-40s %s .. %s' "$1" "$2 10:00:00" "$2 10:00:00")" \
        "--by-cluster --summary-info: $1 with its first and last use"
done
hasnt /var/tmp/summary.out 'not consolidated' "--by-cluster --summary-info: no site check"

[ $fail = 0 ] && echo "usage_clusters_test: all passed" || echo "usage_clusters_test: FAILURES"
exit $fail
