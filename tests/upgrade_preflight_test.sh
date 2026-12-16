#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1449). uslims_upgrade.php step 1:
# the cleanup-claim check looks only where a live claim can be, not in every job's directory, and an UltraScan
# program running from /opt/ultrascan3/bin is listed with its user and program. And --site-admin-email says it
# takes one address.
set -u
repo=/repo
UP=$repo/uslims_upgrade.php
work=$(mktemp -d)
trap 'rm -rf "$work"; pkill -u us3 -f /opt/ultrascan3/bin/ 2>/dev/null' EXIT
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
useradd -m us3 2>/dev/null
useradd -m alice 2>/dev/null
{ echo '<?php'; awk '/^function (cleanup_claim_dirs|cleanup_claims|ultrascan_processes|ultrascan_process_lines)\(/,/^}/' "$UP"; } > "$work/f.php"

# -- cleanup claims: a job log tree where only some directories can hold a live claim
J=$work/joblog
mkdir -p $J/uslims3_A/{100,101@node1,102,103,999} $J/uslims3_B/{7,8@node1} $J/etc
mkdir $J/uslims3_A/100/cleanup.claim                       # fresh, no owner: live; its job is in gfac.analysis
mkdir $J/uslims3_A/101@node1/cleanup.claim                 # its owner runs: live; gfac.analysis names it with its cluster
echo "$$ 12345" > $J/uslims3_A/101@node1/cleanup.claim/owner
mkdir $J/uslims3_A/103/cleanup.claim                       # its owner is gone: abandoned
echo "999999 1" > $J/uslims3_A/103/cleanup.claim/owner
mkdir $J/uslims3_A/999/cleanup.claim                       # a claim of a job neither gfac.analysis nor a monitor names
mkdir $J/uslims3_B/7/cleanup.claim                         # a running jobmonitor's job, its row already deleted
mkdir $J/uslims3_B/8@node1/cleanup.claim                   # not named
mkdir $J/etc/cleanup.claim
r=$(php -r 'require $argv[1];
    $rows = [ ["us3_db" => "uslims3_A", "gfacID" => "100", "cluster" => "node0", "metaschedulerClusterExecuting" => null],
              ["us3_db" => "uslims3_A", "gfacID" => "101", "cluster" => "node1", "metaschedulerClusterExecuting" => ""],
              ["us3_db" => "uslims3_A", "gfacID" => "103", "cluster" => "node0", "metaschedulerClusterExecuting" => null],
              ["us3_db" => "../joblog", "gfacID" => "etc", "cluster" => "", "metaschedulerClusterExecuting" => null],
              ["us3_db" => "uslims3_A", "gfacID" => "..", "cluster" => "", "metaschedulerClusterExecuting" => null],
              ["us3_db" => "uslims3_C", "gfacID" => "1", "cluster" => "", "metaschedulerClusterExecuting" => null] ];
    $monitors = [ 4242 => ["pid" => 4242, "db" => "uslims3_B", "gfacID" => "7"] ];
    $dirs = cleanup_claim_dirs($argv[2], $rows, $monitors);
    sort($dirs);
    $claims = cleanup_claims($dirs);
    sort($claims);
    echo json_encode([array_map(function ($d) use ($argv) { return substr($d, strlen($argv[2]) + 1); }, $dirs), $claims]);' "$work/f.php" "$J")
want='[["uslims3_A\/100","uslims3_A\/101@node1","uslims3_A\/103","uslims3_B\/7"],["100","101@node1 (pid '$$')","7"]]'
[ "$r" = "$want" ] && ok "only the directories of the jobs gfac.analysis lists (<gfacID> or <gfacID>@<cluster>) or a running jobmonitor names are looked at; a live claim there is found, an abandoned one is not, and names that leave the job log are skipped" \
    || { bad "cleanup_claim_dirs() / cleanup_claims()"; echo "     got:    $r"; echo "     wanted: $want"; }
r=$(php -r 'require $argv[1]; echo json_encode([cleanup_claim_dirs($argv[2], [], []), cleanup_claims([])]);' "$work/f.php" "$J")
[ "$r" = '[[],[]]' ] && ok "with no job in gfac.analysis and no jobmonitor, no job directory is looked at" || bad "an idle host: $r"
! grep -q 'joblog/\*/\*' "$UP" && ok "step 1 no longer walks every job's directory (no joblog/*/* glob)" || bad "uslims_upgrade.php still globs joblog/*/*"
grep -q 'cleanup_claims( cleanup_claim_dirs( "$us3_home/lims/etc/joblog", $claim_rows, $monitors ) )' "$UP" \
    && ok "step 1 checks the claims of the jobs in gfac.analysis and the running jobmonitors" || bad "step 1 does not call cleanup_claim_dirs()"

# -- UltraScan programs: each with its user and program
r=$(php -r 'require $argv[1];
    $ps = "  4100 alice    /opt/ultrascan3/bin/us\n  4105 alice    /opt/ultrascan3/bin/us_somo -x\n"
        . "  5000 us3      /opt/ultrascan3/bin/us_mpi_analysis -walltime 60\n  6000 bob      /usr/bin/vim /opt/ultrascan3/bin/x\n"
        . "    77 root     /opt/ultrascan3/bin/us\n";
    $found = ultrascan_processes($ps, [77]);
    echo json_encode([array_keys($found), ultrascan_process_lines($found)]);' "$work/f.php")
want='[[4100,4105,5000],["alice: us (pid 4100), us_somo (pid 4105)","us3: us_mpi_analysis (pid 5000)"]]'
[ "$r" = "$want" ] && ok "ultrascan_processes() and ultrascan_process_lines() list each program by user, leaving out this script's own processes and a process that only names the path" \
    || { bad "ultrascan_processes()"; echo "     got:    $r"; echo "     wanted: $want"; }
# The ps line step 1 runs, on real processes: a user's desktop and an analysis job
mkdir -p /opt/ultrascan3/bin
cp "$(command -v sleep)" /opt/ultrascan3/bin/us
cp "$(command -v sleep)" /opt/ultrascan3/bin/us_mpi_analysis
( runuser -u alice -- /opt/ultrascan3/bin/us 60 > /dev/null 2>&1 & )
( runuser -u us3 -- /opt/ultrascan3/bin/us_mpi_analysis 60 > /dev/null 2>&1 & )
sleep 1
cmd=$(grep -o "capture( 'ps -eo pid=,user:32=,args=' )" "$UP" | head -1)
[ -n "$cmd" ] && ok "step 1 reads the processes with their users (ps -eo pid=,user:32=,args=)" || bad "step 1's ps command"
r=$(php -r 'require $argv[1]; echo implode("|", ultrascan_process_lines(ultrascan_processes(shell_exec("ps -eo pid=,user:32=,args="))));' "$work/f.php")
echo "$r" | grep -qE '^alice: us \(pid [0-9]+\)\|us3: us_mpi_analysis \(pid [0-9]+\)$' \
    && ok "... which lists alice's us and us3's us_mpi_analysis apart" || bad "real processes: $r"
grep -q 'ultrascan_process_lines( $analysis )' "$UP" && ok "step 1 reports them that way" || bad "step 1 does not report ultrascan_process_lines()"
pkill -f /opt/ultrascan3/bin/ 2>/dev/null; sleep 1
rm -rf /opt/ultrascan3

# -- --site-admin-email: one address
out=$(php "$UP" --help 2>&1)
echo "$out" | grep -q "One address only: common and gridctl also send those notices from it" \
    && echo "$out" | grep -q "a mail alias or list that forwards to them" \
    && ok "--help says --site-admin-email takes one address, and why, and what to give for several" || bad "--help on --site-admin-email"
out=$(php "$UP" --check --site-admin-email 'a@example.org,b@example.org' 2>&1); rc=$?
[ $rc != 0 ] && echo "$out" | grep -q "takes one address, not 'a@example.org,b@example.org'" && echo "$out" | grep -q "mail alias" \
    && ok "a list is refused, saying why and what to give instead" || { bad "a list of addresses (exit $rc)"; echo "$out" | sed 's/^/     /'; }
out=$(php "$UP" --check --site-admin-email 'a@example.org b@example.org' 2>&1); rc=$?
[ $rc != 0 ] && echo "$out" | grep -q "takes one address" && ok "... a list with a space too" || bad "a space-separated list (exit $rc)"

[ $fail = 0 ] && echo "upgrade preflight: all passed" || echo "upgrade preflight: FAILURES"
exit $fail
