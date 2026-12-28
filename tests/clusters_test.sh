#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1411): uslims_clusters.php
# --compare and --slurm-memory on a fixture document root, with a stand-in scontrol that prints
# tests/fixtures/slurm/{off,on}-*.txt (cut from a Slurm 26.05.5 host before and after us3lims-roles'
# upgrade-lims-slurm turned its memory limits on: RealMemory 15809, DefMemPerCPU 988).
set -u
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has()  { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3"; echo "  expected: $2"; sed 's/^/  | /' "$1"; }; }
hasnt() { grep -qF -- "$2" "$1" && { bad "$3"; sed 's/^/  | /' "$1"; } || ok "$3"; }

useradd -m us3 2>/dev/null
mkdir -p ~us3/lims/bin && echo '<?php' > ~us3/lims/bin/listen-config.php
work=$(mktemp -d)
www=$work/www
mkdir -p $www/common/class $work/bin $work/run
cat > $www/common/global_config.php <<'PHP'
<?php
$global_max_queue_time_hours = 24;
$subport = 8080;
$cluster_details = [
    'us3iab-node0' => [ 'active' => true, 'name' => 'us3iab-node0.localhost', 'localhost' => true,
                        'queue' => 'batch', 'ppn' => 8, 'maxproc' => 16, 'airavata' => false,
                        'env_script_lines' => "module purge\nmodule load ultrascan/mpi" ],
    'us3iab-node0-bigmem' => [ 'active' => true, 'localhost' => true, 'queue' => 'batch', 'maxproc' => 8,
                               'mempercore' => 2000, 'env_script_lines' => '' ],
    'directives' => [ 'active' => true, 'localhost' => true, 'queue' => 'batch', 'maxproc' => 4,
                      'env_script_lines' => '', 'mempercore' => 1000, 'sbatch_directives' => [ '#SBATCH --mem=4G' ] ],
    'shared' => [ 'active' => true, 'localhost' => true, 'queue' => 'batch', 'maxproc' => 4,
                  'env_script_lines' => '', 'sharing' => 'shared' ],
    'remote1' => [ 'active' => true, 'queue' => 'normal', 'maxproc' => 16, 'login' => 'us3@remote1' ],
    'oldhpc' => [ 'active' => false, 'queue' => 'x' ],
];
PHP
cat > $www/common/global_config.php.template <<'PHP'
<?php
$global_max_queue_time_hours = 0;
$global_cluster_abandon_hours = 72;
$cluster_details = [
    'us3iab-node0' => [ 'active' => true, 'name' => 'us3iab-node0.localhost', 'localhost' => true,
                        'queue' => 'batch', 'ppn' => 8, 'maxproc' => 8, 'fixed_capacity' => true,
                        'env_script_lines' => "module purge\nmodule load ultrascan/mpi" ],
    'anvil' => [ 'active' => false, 'queue' => 'shared' ],
];
PHP
echo 4.3.0-dev > $www/common/VERSION
# A stand-in for common's jobsubmit::site_directive_error(): the wiring is what is tested here.
cat > $www/common/class/jobsubmit.php <<'PHP'
<?php
class jobsubmit {
    public static function site_directive_error( $cluster, array $cfg ) {
        return ( $cfg[ 'sharing' ] ?? '' ) === 'shared' && !isset( $cfg[ 'mempercore' ] ) && !isset( $cfg[ 'sbatch_directives' ] )
            ? "cluster $cluster is set for shared execution but requests no memory" : '';
    }
}
PHP
cat > $work/bin/scontrol <<'SH'
#!/bin/sh
d=/repo/tests/fixtures/slurm
case "$*" in
    "show config") cat $d/${SLURM_FIXTURE:-off}-config.txt ;;
    "show node -o") cat $d/${SLURM_FIXTURE:-off}-node.txt ;;
    *) echo "scontrol: unexpected $*" >&2; exit 1 ;;
esac
SH
# slurmd -C, MariaDB's settings and its resident size, for the recommendation.
printf '#!/bin/sh\necho "NodeName=limshost CPUs=16 Boards=1 SocketsPerBoard=16 CoresPerSocket=1 ThreadsPerCore=1 RealMemory=24001"\n' > $work/bin/slurmd
cat > $work/bin/mariadbd <<'SH'
#!/bin/sh
[ "$*" = "--verbose --help" ] || exit 1
printf '%s\n' "mariadbd  Ver 10.3.39-MariaDB" "" "Variables (--variable-name=value)" "and boolean options {FALSE|TRUE}  Value (after reading options)" \
  "--------------------------------------------------------- ---------------" \
  "aria-pagecache-buffer-size                                 134217728" "innodb-buffer-pool-size                                    2147483648" \
  "innodb-log-buffer-size                                     16777216" "key-buffer-size                                            268435456" \
  "max-connections                                            6770" "query-cache-size                                           536870912" "performance-schema                                         FALSE"
SH
printf '#!/bin/sh\necho " 451584"\n' > $work/bin/ps
chmod +x $work/bin/scontrol $work/bin/slurmd $work/bin/mariadbd $work/bin/ps
cd $work/run          # no db_config.php here
tool() { php /repo/uslims_clusters.php "$@" --wwwpath $www > $work/out 2>&1; echo $? > $work/rc; }

# --help names the new options.
php /repo/uslims_clusters.php --help > $work/out 2>&1
has $work/out "--compare" "--help lists --compare"
has $work/out "--slurm-memory" "--help lists --slurm-memory"
has $work/out '(true, 1900, "a\nb", ["#SBATCH --mem=4G"]), else as text' "--help shows --set's \\n example as written, on one line"

# --compare: entry by entry against the template, with submission's checks for the active ones.
tool --compare
[ "$(cat $work/rc)" = 0 ] && ok "--compare exits 0 with no db_config.php" || { bad "--compare exit $(cat $work/rc)"; cat $work/out; }
has $work/out "us3iab-node0 (active, local)" "an entry in both is named with its state"
grep -qE '^   maxproc +this host 16 +template 8$' $work/out && ok "a value that differs shows both" || { bad "maxproc difference"; cat $work/out; }
has $work/out "keys only this host has: airavata" "a key only this host has"
has $work/out "keys only the template has: fixed_capacity" "a key only the template has"
hasnt $work/out "   name " "a value that is the same is not shown"
grep -A1 '^us3iab-node0-bigmem (active, local)$' $work/out | grep -q 'not in the template' && ok "an entry only this host has" || bad "bigmem not marked as only on this host"
has $work/out "entries only the template has: anvil" "an entry only the template has"
has $work/out "problem: no env_script_lines" "an active entry with no env_script_lines"
has $work/out "problem: remote, with no status_script" "an active remote entry with no status_script"
has $work/out "problem: mempercore is ignored, because the entry has sbatch_directives" "a mempercore the directives override"
has $work/out "problem: submission refuses every job: cluster shared is set for shared execution but requests no memory" "submission's own directive check"
grep -A4 '^oldhpc (inactive' $work/out | grep -q problem && bad "an inactive entry got problems" || ok "an inactive entry gets no problem lines"
hasnt $work/out "dbinst:" "--compare alone prints no instance listing"
hasnt $work/out "note:" "common 4.3.0-dev: no note about skipped checks"

# common before 4.3.0: its entries are compared, but not held to 4.3.0's submission rules.
echo 4.2.0 > $www/common/VERSION
tool --compare
has $work/out "maxproc" "common 4.2.0: still compared with the template"
hasnt $work/out "problem:" "common 4.2.0: no 4.3.0 problem lines"
has $work/out "note: common is 4.2.0, so the active entries were not checked against 4.3.0's submission rules" "common 4.2.0: says why"
echo 4.3.0-dev > $www/common/VERSION

# --compare also lists the settings (the variables other than $cluster_details) by name.
tool --compare
has $work/out 'settings that differ from the template: $global_max_queue_time_hours' "a setting that differs, by name"
has $work/out 'settings only the template has: $global_cluster_abandon_hours' "a setting only the template has"
has $work/out 'settings only this host has: $subport' "a setting only this host has"
has $work/out "--compare --setting name[,name...] shows their values" "it says how to see their values"
has $work/out "shows their values; php /repo/uslims_clusters.php --wwwpath $www --set-from-template name[,name...] copies the template's" "and names the command that copies them, on its --wwwpath"

# --compare --cluster: only the entries named, each value in full, the template's for a key this host lacks.
tool --compare --cluster us3iab-node0
[ "$(cat $work/rc)" = 0 ] && ok "--compare --cluster exits 0" || { bad "--compare --cluster exit $(cat $work/rc)"; cat $work/out; }
grep -A2 '^   maxproc$' $work/out | tr -s ' ' | tr '\n' '|' | grep -qF ' maxproc| this host 16| template 8|' && ok "a value that differs, both in full" || { bad "maxproc in full"; cat $work/out; }
grep -A2 '^   fixed_capacity$' $work/out | tr -s ' ' | tr '\n' '|' | grep -qF ' fixed_capacity| this host (none)| template true|' && ok "a key only the template has, with its value" || { bad "fixed_capacity in full"; cat $work/out; }
has $work/out "to copy keys from the template: php /repo/uslims_clusters.php --wwwpath $www --edit us3iab-node0 --set-from-template key[,key...]" "it names the command that copies keys"
hasnt $work/out "remote1" "another entry is not compared"
hasnt $work/out "Settings (" "no settings section with --cluster alone"
hasnt $work/out "entries only the template has" "no list of the template's other entries"
tool --compare --cluster anvil,nosuch
has $work/out "only the template has it: php /repo/uslims_clusters.php --wwwpath $www --add anvil --from-template anvil adds it" "an entry only the template has: how to add it"
has $work/out "neither this host nor the template has it" "an entry neither has"
tool --compare --cluster us3iab-node0 --cluster us3iab-node0-bigmem
has $work/out "us3iab-node0-bigmem (active, local)" "--cluster is repeatable"

# --compare --setting: only the settings named, each value in full.
tool --compare --setting global_max_queue_time_hours,global_cluster_abandon_hours,nosuch
grep -A2 'global_max_queue_time_hours$' $work/out | tr -s ' ' | tr '\n' '|' | grep -qF 'this host 24| template 0|' && ok "a setting that differs, both values" || { bad "setting values"; cat $work/out; }
grep -A2 'global_cluster_abandon_hours$' $work/out | tr -s ' ' | tr '\n' '|' | grep -qF 'this host (not set)| template 72|' && ok "a setting only the template has: (not set)" || { bad "unset setting"; cat $work/out; }
has $work/out "neither this host nor the template sets it" "a setting neither has"
hasnt $work/out "us3iab-node0 (" "no cluster entries with --setting alone"
tool --cluster us3iab-node0
has $work/out "--cluster and --setting go with --compare only" "--cluster without --compare is refused"
tool --compare --cluster 'bad name'
has $work/out "Option --cluster requires a cluster name" "a bad --cluster name is refused"

# --slurm-memory, limits off: CR_CORE and no RealMemory, as a roles install leaves Slurm by default.
export PATH=$work/bin:$PATH SLURM_FIXTURE=off
tool --slurm-memory
[ "$(cat $work/rc)" = 0 ] && ok "--slurm-memory exits 0" || bad "--slurm-memory exit $(cat $work/rc)"
has $work/out "memory limits: OFF: memory is not a consumable resource (SelectTypeParameters=CR_CORE); node localhost has no RealMemory; no task/cgroup (TaskPlugin=(null)); cgroup.conf does not set ConstrainRAMSpace=yes." "limits off, with what is missing"
grep -qE '^   node localhost +16 CPUs, RealMemory 1 MB, partitions batch$' $work/out && ok "the node line, read past a value with spaces" || { bad "the node line"; cat $work/out; }
has $work/out "us3iab-node0         queue batch: no memory request; nothing limits its jobs' memory" "limits off, no request: no limit"
has $work/out "us3iab-node0-bigmem  queue batch: REFUSED: mempercore 2000: a job of 8 tasks asks for 16000 MB, and Slurm refuses every job that asks for memory while the node has no RealMemory" "limits off, a request: refused"
has $work/out "remote1              remote: its own Slurm sets the limits; no memory request" "a remote entry"
hasnt $work/out "oldhpc" "an inactive entry is not listed"
has $work/out "recommended for this host: RealMemory 15921 MB, DefMemPerCPU 995 MB" "the recommendation: memory - MariaDB - headroom, per CPU"
has $work/out "   = memory 24001 MB (slurmd -C)" "memory from slurmd -C"
has $work/out "   - MariaDB 3984 MB (its buffers 2960 MB + 1024 MB for connections; it holds 441 MB now)" "MariaDB's share from its settings, and what it holds"
has $work/out "   - headroom 4096 MB" "the headroom"

# Limits on, as upgrade-lims-slurm set them: RealMemory 15809, DefMemPerCPU 988.
SLURM_FIXTURE=on tool --slurm-memory
has $work/out "memory limits: ON." "limits on"
has $work/out "us3iab-node0         queue batch: no memory request: a job of 16 tasks is held to DefMemPerCPU 988 x 16 = 15808 MB of the node's 15809 MB" "limits on, no request: DefMemPerCPU x tasks"
has $work/out "us3iab-node0-bigmem  queue batch: REFUSED: mempercore 2000: a job of 8 tasks asks for 16000 MB, more than the node's 15809 MB, so Slurm refuses it" "limits on, a request past RealMemory: refused"
has $work/out "directives           queue batch: #SBATCH --mem=4G: a job asks for 4096 MB of the node's 15809 MB, and is held to it" "a --mem directive, per node, in G"

# No Slurm on the host.
PATH=/usr/bin:/bin SLURM_FIXTURE=off tool --slurm-memory
has $work/out "no local Slurm answered" "no scontrol: said so"
has $work/out "us3iab-node0         local, but no local Slurm answered; no memory request" "no scontrol: local entries still listed"

# --compare with --list still runs the listing, which needs db_config.php.
tool --compare --list
has $work/out "global_config.php compared with global_config.php.template" "--compare --list compares first"
has $work/out "db_config.php does not exist" "--compare --list goes on to the listing"

# The pure functions.
{ echo '<?php'; awk '/^function (slurm_mem_mb|slurm_records|slurm_config_values|mariadb_help_values|recommended_slurm_memory)\(/,/^}/' /repo/uslims_clusters.php; } > $work/f.php
r=$(php -r 'require $argv[1]; foreach ( [ "2000", "500000M", "16G", "1.5G", "1T", "512K", "x", "" ] as $v ) { $m = slurm_mem_mb( $v ); echo $v, "=", $m === null ? "null" : $m, " "; }' $work/f.php)
[ "$r" = "2000=2000 500000M=500000 16G=16384 1.5G=1536 1T=1048576 512K=0 x=null =null " ] && ok "slurm_mem_mb() reads Slurm's sizes" || bad "slurm_mem_mb(): $r"
r=$(php -r 'require $argv[1]; $n = slurm_records( file_get_contents( "/repo/tests/fixtures/slurm/on-node.txt" ) )[0]; echo $n["RealMemory"], " ", $n["OS"], " ", $n["CfgTRES"];' $work/f.php)
[ "$r" = "15809 Linux cpu=16,mem=15809M,billing=16" ] && ok "slurm_records() keeps a value's first word and a value with = in it" || bad "slurm_records(): $r"
r=$(php -r 'require $argv[1]; $c = slurm_config_values( file_get_contents( "/repo/tests/fixtures/slurm/on-config.txt" ) ); echo $c["DefMemPerCPU"], " ", $c["ConstrainRAMSpace"], " ", isset( $c["Slurmctld(primary)"] ) ? "x" : "-";' $work/f.php)
[ "$r" = "988 yes -" ] && ok "slurm_config_values() reads the cgroup section too, and skips other lines" || bad "slurm_config_values(): $r"

r=$(php -r 'require $argv[1];
    $big = recommended_slurm_memory( 515000, 128, [ "innodb-buffer-pool-size" => 64 * 1073741824 ], 3000 );
    $none = recommended_slurm_memory( 24001, 16, [], 0 );
    $held = recommended_slurm_memory( 24001, 16, [], 5000 );
    $more = recommended_slurm_memory( 24001, 16, [ "innodb-buffer-pool-size" => 134217728 ], 9000 );
    $tiny = recommended_slurm_memory( 3000, 2, [ "innodb-buffer-pool-size" => 134217728 ], 0 );
    foreach ( [ $big, $none, $held, $more, $tiny ] as $x ) { echo $x["real"], "/", $x["per_cpu"], "/", $x["mariadb"], "/", $x["headroom"], " "; }' $work/f.php)
[ "$r" = "396940/3101/66560/51500 19905/1244/0/4096 14905/931/5000/4096 10905/681/9000/4096 0/0/1152/4096 " ] \
    && ok "recommended_slurm_memory(): a large host, no MariaDB, MariaDB only running, holding more than its buffers, too small" || bad "recommended_slurm_memory(): $r"
r=$(php -r 'require $argv[1]; $v = mariadb_help_values( "Variables (--variable-name=value)\n---- ----\nkey-buffer-size    268435456\nperformance-schema FALSE\nsome line with spaces in it\n" ); echo json_encode( $v );' $work/f.php)
[ "$r" = '{"key-buffer-size":"268435456","performance-schema":"FALSE"}' ] && ok "mariadb_help_values() reads name value lines only" || bad "mariadb_help_values(): $r"

[ $fail = 0 ] && echo "clusters: all passed" || echo "clusters: FAILURES"
exit $fail
