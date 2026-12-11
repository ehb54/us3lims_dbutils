#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1411): uslims_clusters.php
# --slurm-memory-on and --slurm-memory-off against stand-ins for systemctl, scontrol, slurmd, sbatch
# and squeue. The stand-ins read the fixture's own slurm.conf and cgroup.conf (in a temporary
# directory, named by SLURM_CONF), so Slurm "reads" what the tool wrote, and the probe job reports
# a limit from them; PROBE=bad makes it report a wrong one. No system file is touched.
set -u
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has()   { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3"; echo "  expected: $2"; sed 's/^/  | /' "$1"; }; }

useradd -m us3 2>/dev/null
mkdir -p ~us3/lims/bin ~us3/lims/etc && echo '<?php' > ~us3/lims/bin/listen-config.php
work=$(mktemp -d)
chmod 755 $work
etc=$work/etc
mkdir -p $etc $work/bin $work/plugins $work/run
touch $work/plugins/cgroup_v2.so
export SLURM_FIXTURE_DIR=$work
cat > $work/slurm.conf.orig <<'CONF'
ClusterName=localhost
ControlMachine=localhost
ProctrackType=proctrack/pgid
#TaskPlugin=
SelectType=select/cons_tres
SelectTypeParameters=CR_Core
NodeName=localhost Procs=16 State=UNKNOWN
PartitionName=batch Nodes=ALL Default=YES MaxTime=INFINITE State=UP
CONF

# The stand-ins.
cat > $work/bin/scontrol <<'SH'
#!/bin/bash
c=$SLURM_FIXTURE_DIR/etc/slurm.conf; g=$SLURM_FIXTURE_DIR/etc/cgroup.conf
v() { grep -i -m1 -E "^\s*$1\s*=" "$2" 2>/dev/null | sed -E 's/^[^=]*=\s*//'; }
case "$*" in
  "show config")
    echo "SLURM_CONF              = $c"; echo "PluginDir               = $SLURM_FIXTURE_DIR/plugins"
    echo "SelectTypeParameters    = $(v SelectTypeParameters $c | tr a-z A-Z)"; echo "TaskPlugin              = $(v TaskPlugin $c)"
    d=$(v DefMemPerCPU $c); [ -n "$d" ] && echo "DefMemPerCPU            = $d"
    echo; echo "Cgroup Support Configuration:"; echo "ConstrainRAMSpace       = $(v ConstrainRAMSpace $g)" ;;
  "show node -o")
    r=$(grep -i -E '^NodeName' $c | grep -o -i -E 'RealMemory=[0-9]+' | cut -d= -f2)
    echo "NodeName=localhost CPUTot=16 RealMemory=${r:-1} State=IDLE Partitions=batch" ;;
  ping) echo "Slurmctld(primary) at localhost is UP" ;;
  "-o show job 77") echo "JobId=77 JobState=COMPLETED" ;;
  *) exit 1 ;;
esac
SH
cat > $work/bin/sbatch <<'SH'
#!/bin/bash
c=$SLURM_FIXTURE_DIR/etc/slurm.conf; g=$SLURM_FIXTURE_DIR/etc/cgroup.conf
out=$(echo "$*" | sed -E 's/.* -o ([^ ]+) .*/\1/')
d=$(grep -i -m1 -E '^\s*DefMemPerCPU\s*=' $c | sed -E 's/^[^=]*=\s*//')
if grep -qi '^ConstrainRAMSpace=yes' $g 2>/dev/null; then limit=$(( d * 1048576 )); else limit=; d=; fi
[ "${PROBE:-good}" = bad ] && limit=12345
printf 'node=localhost mem_per_cpu=%s memcg=/slurm/uid_0/job_77/step_batch/task_0\nlimit=%s\nlevels: x\n' "$d" "$limit" > $out
echo 77
SH
printf '#!/bin/sh\necho "NodeName=localhost CPUs=16 Boards=1 SocketsPerBoard=16 CoresPerSocket=1 ThreadsPerCore=1 RealMemory=24001"\n' > $work/bin/slurmd
printf '#!/bin/sh\n[ "$1" = is-active ] && { echo active; exit 0; }\necho "$*" >> %s/systemctl.log\n' $work > $work/bin/systemctl
printf '#!/bin/sh\n[ -n "${SQUEUE_FAILS:-}" ] && { echo "squeue: error: controller unavailable" >&2; exit 1; }\n[ -n "${QUEUED:-}" ] && echo "$QUEUED"\nexit 0\n' > $work/bin/squeue
printf '#!/bin/sh\necho " 0"\n' > $work/bin/ps
# MariaDB's settings as the test VM had them (2960 MB of buffers), so the recommendation is known.
printf '#!/bin/sh\n[ "$*" = "--verbose --help" ] || exit 1\nprintf "%%s\\n" "innodb-buffer-pool-size 2147483648" "key-buffer-size 268435456" "aria-pagecache-buffer-size 134217728" "query-cache-size 536870912" "innodb-log-buffer-size 16777216"\n' > $work/bin/mariadbd
chmod +x $work/bin/*
export PATH=$work/bin:$PATH
reset() { cp $work/slurm.conf.orig $etc/slurm.conf; rm -f $etc/cgroup.conf $work/systemctl.log; rm -rf ~us3/lims/etc/uslims_clusters-backup-*; }
cd $work/run
tool() { php /repo/uslims_clusters.php "$@" > $work/out 2>&1; echo $? > $work/rc; }
rc() { cat $work/rc; }
real() { grep -o -E 'RealMemory=[0-9]+' $etc/slurm.conf; }

# A dry run: the changes as diffs, with the recommendation's values; nothing written.
reset
tool --slurm-memory-on
[ "$(rc)" = 0 ] && ok "--slurm-memory-on dry run exits 0" || { bad "dry run exit $(rc)"; cat $work/out; }
has $work/out "memory limits on: RealMemory 15921 MB, DefMemPerCPU 995 MB" "the values default to the recommendation"
has $work/out "+ProctrackType=proctrack/cgroup" "ProctrackType"
has $work/out "+TaskPlugin=task/cgroup" "TaskPlugin, in place of its commented line"
has $work/out "+SelectTypeParameters=CR_Core_Memory" "SelectTypeParameters with _Memory"
has $work/out "+DefMemPerCPU=995" "DefMemPerCPU"
has $work/out "+NodeName=localhost RealMemory=15921 Procs=16 State=UNKNOWN" "the node's RealMemory"
has $work/out "$etc/cgroup.conf (new)" "cgroup.conf, made when missing"
has $work/out "+ConstrainRAMSpace=yes" "ConstrainRAMSpace"
has $work/out "dry run: nothing was changed" "the dry run says so"
cmp -s $work/slurm.conf.orig $etc/slurm.conf && [ ! -e $etc/cgroup.conf ] && [ ! -e $work/systemctl.log ] && ok "a dry run writes and restarts nothing" || bad "the dry run changed something"

# --apply: written, Slurm restarted (controller first), Slurm reads it, the probe is held to DefMemPerCPU.
tool --slurm-memory-on --real-memory 16000 --def-mem-per-cpu 1000 --apply
[ "$(rc)" = 0 ] && ok "--slurm-memory-on --apply exits 0" || { bad "on --apply exit $(rc)"; cat $work/out; }
has $work/out "done: memory limits are on (RealMemory 16000 MB, DefMemPerCPU 1000 MB); Slurm restarted and a probe job was held to 1000 MB per CPU" "given values, done"
[ "$(real)" = RealMemory=16000 ] && grep -qx 'DefMemPerCPU=1000' $etc/slurm.conf && grep -qx 'SelectTypeParameters=CR_Core_Memory' $etc/slurm.conf && ok "slurm.conf has them" || bad "slurm.conf: $(cat $etc/slurm.conf)"
[ "$(sed -n 3,4p $etc/slurm.conf | tr '\n' ' ')" = "ProctrackType=proctrack/cgroup TaskPlugin=task/cgroup " ] && ok "each in its place" || bad "order: $(cat $etc/slurm.conf)"
[ "$(stat -c %a $etc/cgroup.conf)" = 644 ] && grep -qx 'AllowedSwapSpace=0' $etc/cgroup.conf && ok "cgroup.conf made, mode 644" || bad "cgroup.conf: $(stat -c %a $etc/cgroup.conf)"
[ "$(cat $work/systemctl.log | tr '\n' ' ')" = "restart slurmctld restart slurmd " ] && ok "slurmctld restarted, then slurmd" || bad "systemctl: $(cat $work/systemctl.log)"
b=$(ls -d ~us3/lims/etc/uslims_clusters-backup-*)
cmp -s $b/1-slurm.conf $work/slurm.conf.orig && ok "slurm.conf's original is in the backup" || bad "no slurm.conf backup"
has $b/uslims_clusters.log "$etc/cgroup.conf: memory limits on; new file" "the log names cgroup.conf as new"
has $b/uslims_clusters.log "probe: node=localhost mem_per_cpu=1000" "the log has the probe"
tool --slurm-memory-on --real-memory 16000 --def-mem-per-cpu 1000 --apply
has $work/out "memory limits are already on with RealMemory 16000 MB and DefMemPerCPU 1000 MB; nothing to change" "the same again changes nothing"

# --slurm-memory-off: _Memory off, DefMemPerCPU commented out, Constrain* no; RealMemory stays.
rm -f $work/systemctl.log
tool --slurm-memory-off --apply
[ "$(rc)" = 0 ] && has $work/out "done: memory limits are off; Slurm restarted and a probe job had no memory limit" "off --apply" || { bad "off exit $(rc)"; cat $work/out; }
grep -qx 'SelectTypeParameters=CR_Core' $etc/slurm.conf && grep -qx '#DefMemPerCPU=1000  # memory limits off (uslims_clusters.php)' $etc/slurm.conf \
    && [ "$(real)" = RealMemory=16000 ] && grep -qx 'ConstrainRAMSpace=no' $etc/cgroup.conf && ok "slurm.conf and cgroup.conf as off leaves them" || bad "off: $(cat $etc/slurm.conf $etc/cgroup.conf)"
tool --slurm-memory-on --def-mem-per-cpu 900 --apply
grep -qx 'DefMemPerCPU=900' $etc/slurm.conf && ! grep -q '#DefMemPerCPU' $etc/slurm.conf && ok "on again takes the commented DefMemPerCPU line back" || bad "on after off: $(cat $etc/slurm.conf)"

# A probe that shows the wrong limit: both files put back, Slurm restarted with them, an error.
reset
PROBE=bad tool --slurm-memory-on --apply
[ "$(rc)" != 0 ] && ok "a wrong probe stops with an error" || bad "bad probe exit $(rc)"
has $work/out "memory limits on did not work: the probe job was not held to DefMemPerCPU 995 MB (mem_per_cpu=995, limit=12345 bytes)" "it says why"
has $work/out "both files are back as they were, and Slurm runs with them" "and that it put them back"
cmp -s $work/slurm.conf.orig $etc/slurm.conf && [ ! -e $etc/cgroup.conf ] && ok "slurm.conf is back, the new cgroup.conf gone" || bad "not put back: $(cat $etc/slurm.conf; ls $etc)"
[ "$(cat $work/systemctl.log | tr '\n' ' ')" = "restart slurmctld restart slurmd restart slurmctld restart slurmd " ] && ok "Slurm restarted again with them" || bad "systemctl: $(cat $work/systemctl.log)"

# What is refused before anything changes.
reset
QUEUED=123 tool --slurm-memory-on --apply
has $work/out "Slurm has jobs queued or running (123); turn memory limits on when none is; nothing was changed" "jobs queued"
cmp -s $work/slurm.conf.orig $etc/slurm.conf && ok "and nothing changed" || bad "queued: changed"
# squeue failing prints nothing on stdout, like an idle queue: the queue is unknown, so nothing changes (review on #73).
reset
SQUEUE_FAILS=1 tool --slurm-memory-on --apply
[ "$(rc)" != 0 ] && ok "a failed squeue stops the switch (exit $(rc))" || bad "a failed squeue: exit 0"
has $work/out "could not read Slurm's queue (squeue exited 1: squeue: error: controller unavailable), so whether jobs are queued or running is unknown; nothing was changed" "... saying the queue is unknown"
cmp -s $work/slurm.conf.orig $etc/slurm.conf && [ ! -e $etc/cgroup.conf ] && ok "... slurm.conf as it was, no cgroup.conf written" || bad "a failed squeue: files changed"
[ ! -e $work/systemctl.log ] && ok "... and no restart" || bad "a failed squeue: restarted: $(cat $work/systemctl.log)"
ls -d ~us3/lims/etc/uslims_clusters-backup-* >/dev/null 2>&1 && bad "a failed squeue left a backup directory" || ok "... and no backup directory"
reset
SQUEUE_FAILS=1 tool --slurm-memory-off --apply
[ "$(rc)" != 0 ] && [ ! -e $work/systemctl.log ] && cmp -s $work/slurm.conf.orig $etc/slurm.conf && ok "--slurm-memory-off stops the same way" || bad "--slurm-memory-off with a failed squeue: exit $(rc)"
tool --slurm-memory-on --real-memory 30000
has $work/out "RealMemory 30000 MB and DefMemPerCPU 995 MB: both above 0, RealMemory at most this host's 24001 MB" "RealMemory above the host's memory"
su -s /bin/bash us3 -c "cd $work/run && PATH=$work/bin:\$PATH SLURM_FIXTURE_DIR=$work php /repo/uslims_clusters.php --slurm-memory-on --apply" > $work/out 2>&1
has $work/out "turning memory limits on restarts Slurm: run this as root; nothing was changed" "not root"
printf 'NodeName=node[1-2] Procs=8\n' >> $etc/slurm.conf
tool --slurm-memory-on
has $work/out "for a Slurm of several nodes, use us3lims-roles' upgrade-slurm-playbook.yml" "several nodes"
reset
sed -i 's/^SelectTypeParameters=CR_Core/SelectTypeParameters=CR_LLN/' $etc/slurm.conf
tool --slurm-memory-on
has $work/out "SelectTypeParameters=CR_LLN: set CR_Core, CR_CPU or CR_Socket first" "a SelectTypeParameters it can't add memory to"
reset
tool --slurm-memory-off --real-memory 100
has $work/out "--real-memory and --def-mem-per-cpu go with --slurm-memory-on only" "--real-memory with off"
tool --slurm-memory-on --compare
has $work/out "--slurm-memory-on goes with --real-memory, --def-mem-per-cpu (on only) and --apply only" "with another mode"

# The pure helpers, against what us3lims-roles' slurm_conf_tool.py does.
{ echo '<?php'; awk '/^function (slurm_conf_edited|slurm_conf_value|slurm_conf_nodes|slurm_probe_problem)\(/,/^}/' /repo/uslims_clusters.php; } > $work/f.php
r=$(php -r 'require $argv[1]; echo slurm_conf_edited( "A=1\n#B=x\nc=3\nC=4\nNodeName=n1 Procs=2\nNodeName=n2 RealMemory=5 Procs=2\n",
    [ "C" => 9, "B" => 2, "D" => 7, "E" => 8 ], [ "D" => "A" ], [ "A" ], [ "n1" => 100, "n2" => 200 ], "  # off" );' $work/f.php)
want='#A=1  # off
B=2
C=9
#C=4  # set above
NodeName=n1 RealMemory=100 Procs=2
NodeName=n2 RealMemory=200 Procs=2
D=7
E=8'
[ "$r" = "$want" ] && ok "slurm_conf_edited(): replace, take a commented line, comment out the rest, RealMemory, append" || bad "slurm_conf_edited(): $r"
r=$(php -r 'require $argv[1]; echo slurm_conf_edited( "A=1\nB=2\n", [ "D" => 7 ], [ "D" => "A" ] );' $work/f.php)
[ "$r" = "A=1
D=7
B=2" ] && ok "slurm_conf_edited(): insert after the named line" || bad "after: $r"
r=$(php -r 'require $argv[1]; echo json_encode( slurm_conf_nodes( "NodeName=DEFAULT RealMemory=1\nnodename=a realmemory=10 Procs=2\nNodeName=b\n" ) );' $work/f.php)
[ "$r" = '{"a":10,"b":0}' ] && ok "slurm_conf_nodes(): DEFAULT left out, keys in any case" || bad "nodes: $r"
r=$(php -r 'require $argv[1]; foreach ( [ [ "mem_per_cpu=995 m\nlimit=1043333120", true ], [ "mem_per_cpu=995 m\nlimit=2086666240", true ], [ "mem_per_cpu=995 m\nlimit=12345", true ],
    [ "mem_per_cpu=900 m\nlimit=1043333120", true ], [ "mem_per_cpu= m\nlimit=", false ], [ "mem_per_cpu= m\nlimit=9223372036854771712", false ], [ "mem_per_cpu= m\nlimit=1043333120", false ], [ "nothing", true ] ] as $c )
    { echo slurm_probe_problem( $c[0], $c[1], 15921, 995, 24001 ) === "" ? "ok " : "no "; }' $work/f.php)
[ "$r" = "ok ok no no ok ok no no " ] && ok "slurm_probe_problem(): on and off, held, not held, no output" || bad "probe: $r"

[ $fail = 0 ] && echo "clusters slurm: all passed" || echo "clusters slurm: FAILURES"
exit $fail
