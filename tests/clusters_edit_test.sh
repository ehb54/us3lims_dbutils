#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1411, #1418): uslims_clusters.php
# --add, --edit, --activate, --deactivate (one entry or a list; with --in-lists, --set, --set-from-template,
# --apply) on a fixture document root.
set -u
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has()   { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3"; echo "  expected: $2"; sed 's/^/  | /' "$1"; }; }
hasnt() { grep -qF -- "$2" "$1" && { bad "$3"; sed 's/^/  | /' "$1"; } || ok "$3"; }

useradd -m us3 2>/dev/null
mkdir -p ~us3/lims/bin ~us3/lims/etc && echo '<?php' > ~us3/lims/bin/listen-config.php
# A stand-in for gridctl's cluster_status.php: it says who ran it, where, with which HOME.
status_stub() { printf '<?php echo "cluster_status.php:  stub run by " . trim( shell_exec( "id -un" ) ) . " in " . getcwd() . " HOME=" . getenv( "HOME" ) . "\\n"; exit( %s );\n' "${1:-0}" > ~us3/lims/bin/cluster_status.php; }
status_stub
work=$(mktemp -d)
chmod 755 $work
www=$work/www
gc=$www/common/global_config.php
list=$www/uslims3/uslims3_newlims/cluster_config.php
mkdir -p $www/common $www/uslims3/uslims3_newlims $work/run
cat > $work/gc.php <<'PHP'
<?php
$subport = 8080;

$cluster_details =
    [
     'us3iab-node0' => [
         'active'              => true
         ,'name'               => 'us3iab-node0.localhost'
         ,'localhost'          => true
         ,'httpport'           => $subport
         ,'queue'              => 'batch'
         ,'ppn'                => 8
         ,'maxproc'            => 16
         ,'env_script_lines'   => "module purge\nmodule load ultrascan/mpi"
     ]
     ,'over' => [
         'active'              => true
         ,'queue'              => 'batch'
     ]
     ,'quiet' => [
         'active'              => false
         ,'queue'              => 'batch'
     ]
    ];

## BEGIN uslims_upgrade.php settings (edit in or after this block; a line above it is overridden)
$cluster_details['over']['active'] = true;
## END uslims_upgrade.php settings
PHP
cat > $work/list.php <<'PHP'
<?php
# cluster configuration

$cluster_configuration =
    [
     "us3iab-node0" => [
         "active" => true
         ,"type"   => "local"
     ]
     ,"quiet" => [
         "active" => false
     ]
    ];
PHP
cat > $www/common/global_config.php.template <<'PHP'
<?php
$global_max_queue_time_hours = 0;
$global_max_run_time_hours   = 0;
$global_cluster_abandon_hours = 72;
$admin_list = [ 'a@example.org', 'b@example.org' ];
$global_site_admin_email = 'TODO: the admin';
$cluster_details = [
    'anvil' => [ 'active' => false, 'queue' => 'shared', 'maxproc' => 128, 'env_script_lines' => '' ],
    'us3iab-node0' => [ 'active' => true, 'queue' => 'batch', 'login' => 'us3@us3iab-node0',
                        'env_script_lines' => "module purge\nmodule load mpi/mpich-x86_64\n## MPICH: every rank through Slurm, in the job's allocation\nexport HYDRA_RMK=slurm" ],
    'todo' => [ 'active' => false, 'env_script_lines' => "module purge\n## TODO: load the cluster's modules" ],
];
PHP
cp $www/common/global_config.php.template $work/tpl.php
reset() { cp $work/gc.php $gc; cp $work/list.php $list; chown us3:us3 $gc $list; chmod 644 $gc $list; rm -rf ~us3/lims/etc/uslims_clusters-backup-*; }
cd $work/run
tool() { php /repo/uslims_clusters.php --wwwpath $www "$@" > $work/out 2>&1; echo $? > $work/rc; }
rc() { cat $work/rc; }
entry() { php -r 'include $argv[1]; echo json_encode( $cluster_details[ $argv[2] ] ?? null );' $gc "$1"; }
listed() { php -r 'include $argv[1]; echo json_encode( $cluster_configuration[ $argv[2] ] ?? null );' $list "$1"; }

# --add: a dry run shows the copy as a diff and changes nothing.
reset
tool --add us3iab-node0-bigmem --from us3iab-node0 --set mempercore=1900 --set maxproc=8
[ "$(rc)" = 0 ] && ok "--add dry run exits 0" || { bad "--add dry run exit $(rc)"; cat $work/out; }
cmp -s $work/gc.php $gc && ok "a dry run leaves global_config.php as it was" || bad "a dry run changed global_config.php"
has $work/out "+     ,'us3iab-node0-bigmem' => [" "the dry run shows the new entry"
has $work/out "+         ,'httpport'           => \$subport" "the copy is the entry's own text, \$subport and all"
has $work/out "+         ,'maxproc'            => 8" "a --set key the entry has is changed in place"
has $work/out "+         ,'mempercore'         => 1900" "a --set key it lacks is added, lined up"
has $work/out "dry run: nothing was changed" "the dry run says so"
has $work/out "and to run cluster_status.php as us3 for the entry's status row" "the dry run says cluster_status.php will run"
ls -d ~us3/lims/etc/uslims_clusters-backup-* >/dev/null 2>&1 && bad "a dry run made a backup directory" || ok "a dry run makes no backup directory"

# --apply writes it, after the entry it was copied from, and keeps owner and mode.
tool --add us3iab-node0-bigmem --from us3iab-node0 --set mempercore=1900 --set maxproc=8 --apply
[ "$(rc)" = 0 ] && ok "--add --apply exits 0" || { bad "--add --apply exit $(rc)"; cat $work/out; }
php -l $gc >/dev/null && ok "the result parses" || bad "the result does not parse"
want=$(php -r 'include $argv[1]; $e = $cluster_details["us3iab-node0"]; $e["maxproc"] = 8; $e["mempercore"] = 1900; echo json_encode( $e );' $work/gc.php)
[ "$(entry us3iab-node0-bigmem)" = "$want" ] && ok "the new entry reads as the source with the --set keys" || bad "new entry: $(entry us3iab-node0-bigmem)"
for e in us3iab-node0 over quiet; do
    [ "$(entry $e)" = "$(php -r 'include $argv[1]; echo json_encode( $cluster_details[ $argv[2] ] );' $work/gc.php $e)" ] || bad "$e changed"
done; ok "the other entries read as before"
[ "$(grep -n "'us3iab-node0-bigmem'" $gc | cut -d: -f1)" -gt "$(grep -n "'us3iab-node0' =>" $gc | cut -d: -f1)" ] \
    && [ "$(grep -n "'us3iab-node0-bigmem'" $gc | cut -d: -f1)" -lt "$(grep -n "'over' =>" $gc | cut -d: -f1)" ] \
    && ok "it is placed right after the source" || bad "placed elsewhere"
[ "$(stat -c '%U:%G %a' $gc)" = "us3:us3 644" ] && ok "owner and mode are kept" || bad "now $(stat -c '%U:%G %a' $gc)"
b=$(ls -d ~us3/lims/etc/uslims_clusters-backup-*)
cmp -s $b/1-*global_config.php $work/gc.php && ok "the original is in the backup directory" || bad "no original in $b"
[ "$(stat -c %a $b)" = 700 ] && [ "$(stat -c %a $b/1-*global_config.php)" = 600 ] && ok "the backup is root's alone" || bad "backup modes $(stat -c %a $b) $(stat -c %a $b/1-*)"
has $b/uslims_clusters.log "--add' 'us3iab-node0-bigmem'" "the log has the command"
has $b/uslims_clusters.log "add 'us3iab-node0-bigmem', copied from 'us3iab-node0', with mempercore, maxproc set; original in" "the log has the change"
has $work/out "Users can submit to 'us3iab-node0-bigmem' once it is active in global_config.php, on in their instance's cluster_config.php list (--in-lists)" "it says what else a user needs"
has $work/out "cluster_status.php, run as us3 for a status row now:" "--add --apply runs cluster_status.php"
has $work/out "cluster_status.php:  stub run by us3 in /home/us3/lims/bin HOME=/home/us3" "as us3, from gridctl's directory, with us3's HOME"

# What --add refuses.
tool --add us3iab-node0 --from over
[ "$(rc)" != 0 ] && has $work/out "global_config.php already has a 'us3iab-node0' entry" "an existing name is refused" || bad "an existing name: exit $(rc)"
tool --add new1 --from nosuch
has $work/out "has no 'nosuch' entry to copy" "a missing source is refused"
tool --add 'bad name' --from us3iab-node0
has $work/out "'bad name' is not a cluster name" "a name with a space is refused"
tool --add new1
has $work/out "--add requires --from or --from-template" "--add needs a source"
tool --activate quiet --set maxproc=1
has $work/out "--set goes with --add or --edit only" "--set goes with --add or --edit only"
tool --activate quiet --from over
has $work/out "--from and --from-template go with --add only" "--from goes with --add only"
tool --apply
has $work/out "go with --add, --edit, --activate, --deactivate, --slurm-memory-on or --slurm-memory-off" "--apply alone is refused"
tool --add new1 --from us3iab-node0 --compare
has $work/out "can't be combined with --compare" "an edit with a report is refused"

# --set reads JSON when the value is JSON.
reset
tool --add new2 --from quiet --set 'sbatch_directives=["#SBATCH --mem=4G"]' --set 'env_script_lines="module purge\nmodule load x"' --set note=plain --apply
[ "$(entry new2)" = '{"active":false,"queue":"batch","sbatch_directives":["#SBATCH --mem=4G"],"env_script_lines":"module purge\nmodule load x","note":"plain"}' ] \
    && ok "--set: a JSON array, a JSON string with a line break, and plain text" || { bad "--set values: $(entry new2)"; cat $work/out; }
grep -qF "'sbatch_directives'" $gc && grep -qF '"module purge\nmodule load x"' $gc && ok "written as PHP literals" || bad "literals: $(grep -n new2 -A6 $gc)"

# An entry added inactive gets no status run; a missing or failing cluster_status.php is said so.
reset
tool --add idle1 --from quiet --apply
grep -q "stub run by" $work/out && bad "an inactive new entry ran cluster_status.php" || ok "an entry added inactive gets no status run"
rm ~us3/lims/bin/cluster_status.php
tool --activate quiet --apply
has $work/out "no /home/us3/lims/bin/cluster_status.php, so no status row was written; run it as us3 when gridctl is there" "no cluster_status.php: said so"
status_stub 1
tool --deactivate quiet --apply
tool --activate quiet --apply
has $work/out "it exited 1; run it again as us3: sudo -u us3 php /home/us3/lims/bin/cluster_status.php" "a failing cluster_status.php: the command to run"
[ "$(rc)" = 0 ] && ok "and the edit itself still succeeds" || bad "failing status: exit $(rc)"
status_stub

# --skip-cluster-status: the same change, with cluster_status.php not run and the command to run it printed.
reset
tool --activate quiet --skip-cluster-status
has $work/out "add --apply to make the changes above; cluster_status.php won't run (--skip-cluster-status)" "--skip-cluster-status: the dry run says cluster_status.php won't run"
hasnt $work/out "and to run cluster_status.php" "and not that it will"
tool --activate quiet --skip-cluster-status --apply
[ "$(rc)" = 0 ] && [ "$(entry quiet)" = '{"active":true,"queue":"batch"}' ] && ok "--activate --skip-cluster-status --apply makes the change" || { bad "--skip-cluster-status: exit $(rc), $(entry quiet)"; cat $work/out; }
hasnt $work/out "stub run by" "and doesn't run cluster_status.php"
has $work/out "cluster_status.php wasn't run (--skip-cluster-status); to run it: sudo -u us3 php /home/us3/lims/bin/cluster_status.php" "it prints the command to run it"
tool --deactivate quiet --skip-cluster-status --apply
[ "$(rc)" = 0 ] && ok "--deactivate takes it too" || { bad "--deactivate --skip-cluster-status: exit $(rc)"; cat $work/out; }
hasnt $work/out "cluster_status.php" "and, as it never runs cluster_status.php, says nothing of it"
mkdir ~us3/lims/bin/gridctl && mv ~us3/lims/bin/cluster_status.php ~us3/lims/bin/gridctl/
tool --add skip1 --from us3iab-node0 --skip-cluster-status --apply
hasnt $work/out "stub run by" "--add --skip-cluster-status doesn't run it"
has $work/out "to run it: sudo -u us3 php /home/us3/lims/bin/gridctl/cluster_status.php" "the command names gridctl's own directory when it has one"
rm -r ~us3/lims/bin/gridctl
tool --edit us3iab-node0 --set queue=other --skip-cluster-status --apply
has $work/out "no /home/us3/lims/bin/cluster_status.php, so no status row was written" "with no cluster_status.php, it says so rather than print a command that can't run"
status_stub
tool --skip-cluster-status
has $work/out "--skip-cluster-status goes with --add, --edit, --activate and --deactivate only" "--skip-cluster-status alone is refused"
tool --skip-cluster-status --compare
has $work/out "--skip-cluster-status goes with --add, --edit, --activate and --deactivate only" "with --compare too"
tool --set-from-template global_cluster_abandon_hours --skip-cluster-status
has $work/out "--set-from-template without --edit copies settings, and goes with --apply only" "with settings too, which never run it"
tool --slurm-memory-off --skip-cluster-status
has $work/out "--slurm-memory-off goes with" "and with --slurm-memory-off"

# --edit changes keys of an existing entry: one in place, a new one on a line of its own.
reset
tool --edit us3iab-node0 --set maxproc=12 --set tier=local
[ "$(rc)" = 0 ] && ok "--edit dry run exits 0" || { bad "--edit dry run exit $(rc)"; cat $work/out; }
has $work/out "-         ,'maxproc'            => 16" "the dry run shows the old value"
has $work/out "+         ,'maxproc'            => 12" "and the new one in its place"
has $work/out "+         ,'tier'               => 'local'" "a new key on a line of its own, lined up"
cmp -s $work/gc.php $gc && ok "an --edit dry run changes nothing" || bad "an --edit dry run changed global_config.php"
tool --edit us3iab-node0 --set maxproc=12 --set tier=local --apply
want=$(php -r 'include $argv[1]; $e = $cluster_details["us3iab-node0"]; $e["maxproc"] = 12; $e["tier"] = "local"; echo json_encode( $e );' $work/gc.php)
[ "$(rc)" = 0 ] && [ "$(entry us3iab-node0)" = "$want" ] && ok "--edit --apply: the entry reads with the keys set" || { bad "--edit: $(entry us3iab-node0)"; cat $work/out; }
for e in over quiet; do [ "$(entry $e)" = "$(php -r 'include $argv[1]; echo json_encode( $cluster_details[ $argv[2] ] );' $work/gc.php $e)" ] || bad "$e changed"; done; ok "the other entries read as before"
has $work/out "done: $gc: set maxproc, tier in 'us3iab-node0'" "it says what it set"
hasnt $work/out "stub run by" "an active entry's edit of keys cluster_status.php doesn't read doesn't run it"
has $work/out "cluster_status.php wasn't run (it doesn't read maxproc, tier); to run it: sudo -u us3 php /home/us3/lims/bin/cluster_status.php" "it says why, with the command to run it"
tool --edit us3iab-node0 --set prediction_cluster_name=x
has $work/out "make the changes above; cluster_status.php won't run (it doesn't read prediction_cluster_name)" "and so does the dry run"
tool --edit us3iab-node0 --set maxproc=12 --set login=us3@node0 --apply
has $work/out "cluster_status.php:  stub run by us3" "an active entry's edit of a key it reads (login) runs cluster_status.php"
tool --edit us3iab-node0 --set login=us3@node0 --set ppn=4 --apply
hasnt $work/out "stub run by" "a key it reads that already has the value doesn't count"
has $work/out "(it doesn't read ppn)" "only the changed key is named"
tool --edit quiet --set active=true --apply
has $work/out "cluster_status.php:  stub run by us3" "an edit that turns an entry on runs it"
# remote_exec refuses an entry with one of these removed keys, so the cluster is no longer asked: they count too.
for k in ssh_connect_timeout ssh_command_timeout ssh_copy_timeout ssh_retries ssh_retry_wait; do
    reset
    tool --edit us3iab-node0 --set $k=5 --apply
    has $work/out "cluster_status.php:  stub run by us3" "an edit of $k, a key remote_exec refuses, runs it"
done
# cluster_status.php names an entry it can't ask on stderr and exits 0.
printf '<?php echo "stub run\\n"; fwrite( STDERR, "cluster_status: cluster us3iab-node0 is not probed: refused\\n" );\n' > ~us3/lims/bin/cluster_status.php
tool --edit us3iab-node0 --set ssh_retries=6 --apply
has $work/out "cluster_status: cluster us3iab-node0 is not probed: refused" "what cluster_status.php says of an entry it can't ask is shown, though it exits 0"
hasnt $work/out "it exited" "and not as a failed run"
status_stub
reset
tool --edit us3iab-node0 --set maxproc=12 --set tier=local --apply
grep -q "Users can submit" $work/out && bad "--edit printed the add/activate advice" || ok "--edit prints no add/activate advice"
tool --edit us3iab-node0 --set maxproc=12
has $work/out "'us3iab-node0' already has maxproc 12" "a key already at that value is said so"
has $work/out "nothing to change" "and nothing changes"
tool --edit quiet --set maxproc=2 --apply
grep -q "stub run by" $work/out && bad "an inactive entry's edit ran cluster_status.php" || ok "an inactive entry's edit runs no status"
tool --edit nosuch --set maxproc=2
has $work/out "global_config.php has no 'nosuch' entry" "--edit of a missing entry is refused"
tool --edit quiet
has $work/out "--edit requires at least one --set key=value" "--edit with no --set is refused"
tool --edit quiet --set maxproc=2 --in-lists
has $work/out "--in-lists goes with --add, --activate and --deactivate" "--edit with --in-lists is refused"

# A setting made from __DIR__ reads as in the file itself while the result is checked (review on #73).
reset
printf '$site_data_dir = __DIR__ . "/data";\n' >> $gc
cp $gc $work/gc-dir.php
tool --edit us3iab-node0 --set maxproc=12
[ "$(rc)" = 0 ] && ok "--edit dry run with a __DIR__ setting exits 0" || { bad "--edit with a __DIR__ setting: exit $(rc)"; cat $work/out; }
grep -q "site_data_dir" $work/out && { bad "it reported \$site_data_dir"; cat $work/out; } || ok "... and doesn't report \$site_data_dir as differing"
tool --edit us3iab-node0 --set maxproc=12 --apply
[ "$(rc)" = 0 ] && [ "$(php -r 'include $argv[1]; echo $cluster_details["us3iab-node0"]["maxproc"], " ", $site_data_dir;' $gc)" = "12 $www/common/data" ] \
    && ok "--edit --apply sets maxproc, and \$site_data_dir still reads as the file's directory" || { bad "--edit --apply with a __DIR__ setting: exit $(rc)"; cat $work/out; }
[ -z "$(ls -A $www/common | grep -v -e '^global_config.php$' -e '^global_config.php.template$')" ] && ok "... and leaves no check file next to global_config.php" || bad "left next to it: $(ls -A $www/common)"
# The same edit through a symlinked document root and a relative one (review on #73)
reset
printf '$site_data_dir = __DIR__ . "/data";\n' >> $gc
ln -sfn $www $work/www-link
php /repo/uslims_clusters.php --wwwpath $work/www-link --edit us3iab-node0 --set maxproc=8 --apply > $work/out 2>&1; echo $? > $work/rc
[ "$(rc)" = 0 ] && [ "$(php -r 'include $argv[1]; echo $cluster_details["us3iab-node0"]["maxproc"];' $gc)" = 8 ] \
    && ok "--edit --apply through a symlinked document root" || { bad "through a symlinked document root: exit $(rc)"; cat $work/out; }
( cd $work/run && php /repo/uslims_clusters.php --wwwpath ../www --edit us3iab-node0 --set maxproc=6 --apply ) > $work/out 2>&1; echo $? > $work/rc
[ "$(rc)" = 0 ] && [ "$(php -r 'include $argv[1]; echo $cluster_details["us3iab-node0"]["maxproc"];' $gc)" = 6 ] \
    && ok "--edit --apply with a relative document root (--wwwpath ../www)" || { bad "with a relative document root: exit $(rc)"; cat $work/out; }
[ -z "$(ls -A $www/common | grep -v -e '^global_config.php$' -e '^global_config.php.template$')" ] && ok "... and neither leaves a check file" || bad "left: $(ls -A $www/common)"
rm -f $work/www-link
reset
tool --edit over --set active=false --apply
has $work/out "27: \$cluster_details['over']['active'] = true;" "an --edit a later line would undo is refused, with the line named"
cmp -s $work/gc.php $gc && ok "and changes nothing" || bad "edit over: changed"

# --from-template copies the template's entry.
reset
tool --add anvil --from-template anvil --apply
[ "$(entry anvil)" = '{"active":false,"queue":"shared","maxproc":128,"env_script_lines":""}' ] && ok "--from-template copies the template's entry" || { bad "template copy: $(entry anvil)"; cat $work/out; }

# --activate / --deactivate change 'active' only; --in-lists does the same in the instance list.
reset
tool --activate quiet --in-lists --apply
[ "$(entry quiet)" = '{"active":true,"queue":"batch"}' ] && ok "--activate sets active" || bad "activate: $(entry quiet)"
has $work/out "cluster_status.php:  stub run by us3" "--activate --apply runs cluster_status.php"
[ "$(listed quiet)" = '{"active":true}' ] && ok "--in-lists turns it on in the list" || { bad "list: $(listed quiet)"; cat $work/out; }
tool --deactivate us3iab-node0 --in-lists --apply
[ "$(entry us3iab-node0)" = "$(php -r 'include $argv[1]; $e = $cluster_details["us3iab-node0"]; $e["active"] = false; echo json_encode( $e );' $work/gc.php)" ] && ok "--deactivate sets active false, and nothing else" || bad "deactivate: $(entry us3iab-node0)"
[ "$(listed us3iab-node0)" = '{"active":false,"type":"local"}' ] && ok "--in-lists turns it off in the list" || bad "list: $(listed us3iab-node0)"
grep -q "stub run by" $work/out && bad "--deactivate ran cluster_status.php" || ok "--deactivate doesn't run cluster_status.php"
tool --deactivate us3iab-node0
has $work/out "'us3iab-node0' is already inactive" "an entry already inactive is said so"
has $work/out "nothing to change" "and nothing is changed"

# --add --in-lists copies the list entry of the source, in the list's own quotes.
reset
tool --add us3iab-node0-bigmem --from us3iab-node0 --in-lists --apply
[ "$(listed us3iab-node0-bigmem)" = '{"active":true,"type":"local"}' ] && ok "the list gets a copy of the source's list entry" || bad "list: $(listed us3iab-node0-bigmem)"
grep -qF ',"us3iab-node0-bigmem" => [' $list && ok "in the list's double quotes" || bad "quotes: $(grep -n bigmem $list)"
has $work/out "note: us3lims-roles' config-lims-lims copies a fixed $list" "it warns that the roles may replace the newlims list"
[ "$(ls -d ~us3/lims/etc/uslims_clusters-backup-*/2-* | wc -l)" = 1 ] && ok "the list's original is backed up too" || bad "no list backup"

# A line after the array that sets the entry wins over the literal: refused, with the line named.
reset
tool --deactivate over --apply
[ "$(rc)" != 0 ] && ok "an edit a later line would undo is refused" || bad "over: exit $(rc)"
has $work/out "\$cluster_details['over'] would differ" "it says what would not read as intended"
has $work/out "27: \$cluster_details['over']['active'] = true;" "it names the line that wins"
cmp -s $work/gc.php $gc && ok "and changes nothing" || bad "over: global_config.php changed"

# Not writable by the account running it: refused before anything is written. The result is
# checked in the file's own directory, so an account that can't write there is refused at the check.
reset
chown root:root $gc
su -s /bin/bash us3 -c "cd $work/run && php /repo/uslims_clusters.php --wwwpath $www --activate quiet --apply" > $work/out 2>&1
has $work/out "cannot activate 'quiet': could not write a file in $www/common to check the result there, as the file itself reads: run this as root; nothing was changed" "an account that can't write the file's directory is refused at the check"
cmp -s $work/gc.php $gc && ok "and is left as it was" || bad "unwritable: changed"
# A directory it may write, but a file it may not: refused at the write.
chown us3 $www/common
su -s /bin/bash us3 -c "cd $work/run && php /repo/uslims_clusters.php --wwwpath $www --activate quiet --apply" > $work/out 2>&1
has $work/out "cannot write $gc: run this as root or as its owner; nothing was changed" "an unwritable file is refused"
cmp -s $work/gc.php $gc && ok "and is left as it was" || bad "unwritable: changed"
chown root $www/common

# --edit --set-from-template: keys from the template's entry of the same name, as a diff, then written.
reset
tool --edit us3iab-node0 --set-from-template env_script_lines,login
[ "$(rc)" = 0 ] && ok "--set-from-template dry run exits 0" || { bad "--set-from-template dry run exit $(rc)"; cat $work/out; }
cmp -s $work/gc.php $gc && ok "the dry run changes nothing" || bad "the dry run changed global_config.php"
has $work/out "set env_script_lines, login in 'us3iab-node0' (env_script_lines, login from the template's 'us3iab-node0')" "it says the keys come from the template"
has $work/out "-         ,'env_script_lines'   => \"module purge\nmodule load ultrascan/mpi\"" "the diff shows the old value"
has $work/out "+         ,'env_script_lines'   => \"module purge\nmodule load mpi/mpich-x86_64\n## MPICH: every rank through Slurm, in the job's allocation\nexport HYDRA_RMK=slurm\"" "and the template's, changed where it stands"
has $work/out "+         ,'login'              => 'us3@us3iab-node0'" "a key the entry lacks is added"
tool --edit us3iab-node0 --set-from-template env_script_lines --set-from-template login --apply
[ "$(rc)" = 0 ] && ok "--set-from-template --apply exits 0" || { bad "--set-from-template --apply exit $(rc)"; cat $work/out; }
want=$(php -r 'include $argv[1]; $e = $cluster_details["us3iab-node0"]; include $argv[2]; $t = $cluster_details["us3iab-node0"]; $e["env_script_lines"] = $t["env_script_lines"]; $e["login"] = $t["login"]; echo json_encode( $e );' $work/gc.php $www/common/global_config.php.template)
[ "$(entry us3iab-node0)" = "$want" ] && ok "the entry reads with the template's values, and nothing else changed" || { bad "entry: $(entry us3iab-node0)"; cat $work/out; }
has ~us3/lims/etc/uslims_clusters-backup-*/uslims_clusters.log "set env_script_lines, login in 'us3iab-node0' (env_script_lines, login from the template's 'us3iab-node0'); original in" "the log has the change"
tool --edit us3iab-node0 --set-from-template env_script_lines
has $work/out "'us3iab-node0' already has env_script_lines" "a key already the template's is said so"
has $work/out "nothing to change" "and nothing is changed"

# --from-template names another template entry; a placeholder is noted.
reset
tool --edit quiet --from-template us3iab-node0 --set-from-template login --apply
[ "$(entry quiet)" = '{"active":false,"queue":"batch","login":"us3@us3iab-node0"}' ] && ok "--from-template: keys from another template entry" || { bad "quiet: $(entry quiet)"; cat $work/out; }
has $work/out "(login from the template's 'us3iab-node0')" "it names the template entry"
tool --edit quiet --from-template todo --set-from-template env_script_lines
has $work/out "note: the template's env_script_lines in 'todo' is a placeholder (TODO); set the cluster's own value with --set env_script_lines=..." "a template TODO is noted"

# What --set-from-template refuses, changing nothing.
reset
tool --edit quiet --set-from-template login
has $work/out "has no 'quiet' entry; name the template entry to copy from with --from-template entry; nothing was changed" "an entry the template lacks: name one"
tool --edit us3iab-node0 --set-from-template nosuch,login
has $work/out "the template's 'us3iab-node0' entry has no nosuch; nothing was changed" "a key the template entry lacks"
tool --edit us3iab-node0 --set login=x --set-from-template login
has $work/out "login: given by both --set and --set-from-template; pick one" "a key from both --set and --set-from-template"
tool --activate quiet --set-from-template login
has $work/out "--set-from-template goes with --edit (an entry's keys), or on its own (settings)" "--set-from-template with --activate"
tool --edit quiet --from over --set-from-template login
has $work/out "--edit takes --from-template only with --set-from-template" "--edit with --from"
tool --edit quiet --from-template us3iab-node0 --set maxproc=1
has $work/out "--edit takes --from-template only with --set-from-template" "--edit --from-template with --set alone"
tool --edit quiet --set-from-template 'a,,b'
has $work/out "Option --set-from-template requires a key or key,key,..." "an empty key in the list"
cmp -s $work/gc.php $gc && ok "none of these changed global_config.php" || bad "a refusal changed global_config.php"

# --set-from-template alone: settings, the variables other than $cluster_details. The last top-level
# assignment is changed where it stands (here one in uslims_upgrade.php's block); a setting the file
# lacks goes on a line of its own before $cluster_details.
cat > $work/gc-settings.php <<'PHP'
<?php
$global_max_queue_time_hours = 24;
$global_max_run_time_hours   = 24;

$cluster_details =
    [
     'us3iab-node0' => [
         'active'              => true
         ,'queue'              => 'batch'
     ]
    ];

## BEGIN uslims_upgrade.php settings (edit in or after this block; a line above it is overridden)
$global_max_run_time_hours = 12;
## END uslims_upgrade.php settings
PHP
settings_reset() { cp $work/gc-settings.php $gc; chown us3:us3 $gc; chmod 644 $gc; rm -rf ~us3/lims/etc/uslims_clusters-backup-*; }
settings_reset
tool --set-from-template global_max_queue_time_hours,global_max_run_time_hours,global_cluster_abandon_hours
[ "$(rc)" = 0 ] && ok "settings dry run exits 0" || { bad "settings dry run exit $(rc)"; cat $work/out; }
cmp -s $work/gc-settings.php $gc && ok "the settings dry run changes nothing" || bad "the settings dry run changed global_config.php"
has $work/out 'set $global_max_queue_time_hours, $global_max_run_time_hours, $global_cluster_abandon_hours to the template'"'"'s value' "it names the settings"
has $work/out '+$global_max_queue_time_hours = 0;' "a setting changed where it stands"
has $work/out '+$global_max_run_time_hours = 0;' "a setting the block sets is changed there"
has $work/out '+$global_cluster_abandon_hours = 72;' "a setting the file lacks is added"
hasnt $work/out 'cluster_status.php' "settings run no cluster_status.php"
tool --set-from-template global_max_queue_time_hours,global_max_run_time_hours,global_cluster_abandon_hours --apply
[ "$(rc)" = 0 ] && ok "settings --apply exits 0" || { bad "settings --apply exit $(rc)"; cat $work/out; }
r=$(php -r 'include $argv[1]; echo json_encode( [ $global_max_queue_time_hours, $global_max_run_time_hours, $global_cluster_abandon_hours ] );' $gc)
[ "$r" = '[0,0,72]' ] && ok "the settings read as the template's" || bad "settings read $r"
grep -qx '$global_max_run_time_hours   = 24;' $gc && grep -qx '$global_max_run_time_hours = 0;' $gc && ok "the earlier assignment is left, the last one changed" || bad "run time lines: $(grep -n run_time $gc)"
[ "$(grep -n '^\$global_cluster_abandon_hours' $gc | cut -d: -f1)" -lt "$(grep -n '^\$cluster_details' $gc | cut -d: -f1)" ] && ok "the new setting is before \$cluster_details" || bad "placed: $(grep -n -e abandon -e '^\$cluster_details' $gc)"
[ "$(stat -c '%U:%G %a' $gc)" = "us3:us3 644" ] && ok "owner and mode are kept" || bad "now $(stat -c '%U:%G %a' $gc)"
cmp -s ~us3/lims/etc/uslims_clusters-backup-*/1-*global_config.php $work/gc-settings.php && ok "the original is backed up" || bad "no backup"
tool --set-from-template global_max_queue_time_hours
has $work/out '$global_max_queue_time_hours is already 0, as in the template' "a setting already the template's is said so"
has $work/out "nothing to change" "and nothing is changed"
tool --set-from-template admin_list --apply
[ "$(php -r 'include $argv[1]; echo json_encode( $admin_list );' $gc)" = '["a@example.org","b@example.org"]' ] && ok "an array setting is copied" || { bad "admin_list: $(grep -n admin_list $gc)"; cat $work/out; }
tool --set-from-template global_site_admin_email
has $work/out "note: the template's \$global_site_admin_email is a placeholder (TODO); this host needs its own value" "a placeholder setting is noted"

# What settings refuse.
settings_reset
tool --set-from-template cluster_details
has $work/out '$cluster_details is not a setting' "\$cluster_details is refused"
tool --set-from-template nosuch,global_max_queue_time_hours
has $work/out 'global_config.php.template sets no $nosuch; nothing was changed' "a setting the template lacks"
tool --set-from-template global_max_queue_time_hours --set x=1
has $work/out "--set-from-template without --edit copies settings, and goes with --apply only" "settings with --set"
tool --set-from-template global_max_queue_time_hours --compare
has $work/out "--set-from-template without --edit copies settings, and goes with --apply only" "settings with --compare"
cmp -s $work/gc-settings.php $gc && ok "none of these changed global_config.php" || bad "a settings refusal changed global_config.php"

# Several entries in one run (ultrascan-tickets#1418): --edit a,b,c, --activate a,b, --deactivate a,b.
# These entries are written with trailing commas ("'k' => v," lines), as a host's national entries can be:
# one in var_export()'s "array (" form with a comment after its last key, one whose last key has no comma.
# Their template entries have a status_script, but bridges2's; a later line holds bridges2 inactive.
cat > $work/gc-nat.php <<'PHP'
<?php
$cluster_details = [
    'us3iab-node0' => [
        'active' => true,
        'queue' => 'batch',
    ],
    'anvil' => [
        'active' => true,
        'name' => 'anvil.example.org',
        'workdir' => '/anvil/scratch',
    ],
    'anvil-bigmem' =>
    array (
      'active' => true,
      'workdir' => '/anvil/scratch', // the cluster's scratch
    ),
    'expanse' => [
        'active' => false,
        'workdir' => '/expanse/lustre'
    ],
    'bridges2' => [
        'active' => false,
        'workdir' => '/ocean',
    ],
];

$cluster_details['bridges2']['active'] = false;
PHP
cat > $work/tpl-nat.php <<'PHP'
<?php
$cluster_details = [
    'anvil'        => [ 'active' => false, 'status_script' => 'us3lims_gridctl/status/slurm', 'maxtime' => 5760 ],
    'anvil-bigmem' => [ 'active' => false, 'status_script' => 'us3lims_gridctl/status/slurm', 'maxtime' => 1440 ],
    'expanse'      => [ 'active' => false, 'status_script' => 'us3lims_gridctl/status/slurm', 'maxtime' => 2880 ],
    'bridges2'     => [ 'active' => false, 'maxtime' => 2880 ],
];
PHP
nat_reset() { cp $work/gc-nat.php $gc; cp $work/tpl-nat.php $www/common/global_config.php.template; chown us3:us3 $gc; chmod 644 $gc; rm -rf ~us3/lims/etc/uslims_clusters-backup-*; }
runs() { grep -c "stub run by" $work/out; }
nat_entry() { php -r 'include $argv[1]; echo json_encode( $cluster_details[ $argv[2] ] ?? null );' $work/gc-nat.php "$1"; }
with_status() { php -r 'include $argv[1]; $e = $cluster_details[ $argv[2] ]; $e["status_script"] = "us3lims_gridctl/status/slurm"; echo json_encode( $e );' $work/gc-nat.php "$1"; }
no_backup() { ls -d ~us3/lims/etc/uslims_clusters-backup-* >/dev/null 2>&1 && bad "$1: a backup directory was made" || ok "$1: no backup directory"; }

nat_reset
tool --edit anvil,anvil-bigmem,expanse --set-from-template status_script
[ "$(rc)" = 0 ] && ok "--edit a,b,c dry run exits 0" || { bad "--edit a,b,c dry run exit $(rc)"; cat $work/out; }
cmp -s $work/gc-nat.php $gc && ok "the dry run changes nothing" || bad "the dry run changed global_config.php"
no_backup "the dry run"
[ "$(grep -c "^$gc: " $work/out)" = 1 ] && ok "one change for the three entries" || { bad "changes: $(grep -c "^$gc: " $work/out)"; cat $work/out; }
has $work/out "$gc: set status_script in 'anvil', 'anvil-bigmem', 'expanse' (status_script from the template's entries of the same names)" "it names them, and where the values come from"
grep -qx "+        'status_script' => 'us3lims_gridctl/status/slurm'," $work/out && ok "a trailing-comma entry gets a trailing-comma line" || { bad "no trailing-comma line"; cat $work/out; }
hasnt $work/out ",'status_script'" "no leading-comma line in a trailing-comma entry"
grep -qx "+      'status_script' => 'us3lims_gridctl/status/slurm'," $work/out && ok "the array ( ... ) entry too, at its own indent" || { bad "array ( ) entry"; cat $work/out; }
hasnt $work/out "-      'workdir' => '/anvil/scratch', // the cluster's scratch" "a comment after the last key stays on its line"
grep -qx "+        'workdir' => '/expanse/lustre'," $work/out && grep -qx "+        'status_script' => 'us3lims_gridctl/status/slurm'" $work/out \
    && ok "a last key with no comma gets one, and the new last key none" || { bad "expanse lines"; cat $work/out; }
has $work/out "and to run cluster_status.php as us3 once, for the status rows of 'anvil', 'anvil-bigmem'" "the dry run says cluster_status.php runs once, for the active ones"

tool --edit anvil,anvil-bigmem,expanse --set-from-template status_script --apply
[ "$(rc)" = 0 ] && ok "--edit a,b,c --apply exits 0" || { bad "--edit a,b,c --apply exit $(rc)"; cat $work/out; }
php -l $gc >/dev/null && ok "the result parses" || bad "the result does not parse"
for e in anvil anvil-bigmem expanse; do
    [ "$(entry $e)" = "$(with_status $e)" ] || bad "$e: $(entry $e)"
done; ok "each entry reads with the template's status_script, and nothing else of it changed"
for e in us3iab-node0 bridges2; do [ "$(entry $e)" = "$(nat_entry $e)" ] || bad "$e changed"; done; ok "the other entries read as before"
grep -q "^ *,'status_script'" $gc && bad "a leading-comma line was written" || ok "the file keeps its trailing commas"
[ "$(ls -d ~us3/lims/etc/uslims_clusters-backup-* | wc -l)" = 1 ] && ok "one backup directory" || bad "backup directories: $(ls -d ~us3/lims/etc/uslims_clusters-backup-*)"
b=$(ls -d ~us3/lims/etc/uslims_clusters-backup-* | head -1)
[ "$(ls $b | wc -l)" = 2 ] && cmp -s $b/1-*global_config.php $work/gc-nat.php && ok "holding one copy of global_config.php, the original, and the log" || bad "backup holds: $(ls $b)"
[ "$(grep -c "global_config.php: set status_script in 'anvil', 'anvil-bigmem', 'expanse'" $b/uslims_clusters.log)" = 1 ] && ok "the log has the one change" || bad "log: $(cat $b/uslims_clusters.log)"
[ "$(runs)" = 1 ] && ok "cluster_status.php runs once for the three" || { bad "cluster_status.php ran $(runs) times"; cat $work/out; }
tool --edit anvil,anvil-bigmem,expanse --set-from-template status_script
has $work/out "'anvil-bigmem' already has status_script" "an entry already at the template's value is said so"
has $work/out "nothing to change" "and with all three so, nothing is changed"
nat_reset
tool --edit anvil --edit expanse --set-from-template status_script
has $work/out "set status_script in 'anvil', 'expanse'" "--edit repeated is one list"
tool --edit anvil,expanse --set maxtime=60 --apply
[ "$(rc)" = 0 ] && [ "$(php -r 'include $argv[1]; echo $cluster_details["anvil"]["maxtime"], $cluster_details["expanse"]["maxtime"];' $gc)" = 6060 ] \
    && ok "--edit a,b --set sets the key in each" || { bad "--edit a,b --set: exit $(rc)"; cat $work/out; }
[ "$(runs)" = 0 ] && ok "and, as cluster_status.php doesn't read maxtime, doesn't run it" || bad "ran $(runs) times"
tool --edit anvil,anvil-bigmem --set queue=other --apply
[ "$(runs)" = 1 ] && ok "a key it reads runs it once for both" || { bad "ran $(runs) times"; cat $work/out; }
nat_reset
tool --edit us3iab-node0,anvil --set maxtime=60 --set queue=batch
has $work/out "and to run cluster_status.php as us3 for the entry's status row" "one entry of the list with a changed key it reads is enough (us3iab-node0 already has the queue)"
hasnt $work/out "won't run" "and the other's keys don't keep it from running"

# A list is all or nothing: one entry that can't be changed, and none is.
nat_reset
tool --edit anvil,nosuch,expanse --set-from-template status_script --apply
[ "$(rc)" != 0 ] && has $work/out "global_config.php has no 'nosuch' entry; nothing was changed" "an unknown entry in the list is refused" || { bad "unknown entry: exit $(rc)"; cat $work/out; }
tool --edit anvil,bridges2 --set-from-template status_script --apply
[ "$(rc)" != 0 ] && has $work/out "the template's 'bridges2' entry has no status_script; nothing was changed" "a key the template lacks for one entry is refused" || bad "template key: exit $(rc)"
tool --edit anvil,us3iab-node0 --set-from-template status_script --apply
has $work/out "has no 'us3iab-node0' entry; edit 'us3iab-node0' on its own, naming the template entry to copy from with --from-template entry; nothing was changed" "an entry the template lacks is refused"
tool --activate expanse,bridges2 --apply
[ "$(rc)" != 0 ] && has $work/out "\$cluster_details['bridges2'] would differ" "a list with an entry a later line holds is refused" || bad "later line: exit $(rc)"
has $work/out "27: \$cluster_details['bridges2']['active'] = false;" "with that line named"
cmp -s $work/gc-nat.php $gc && ok "none of these changed global_config.php, the entries that could change included" || bad "a refused list changed global_config.php"
no_backup "a refused list"
grep -q "stub run by" $work/out && bad "a refused list ran cluster_status.php" || ok "a refused list runs no cluster_status.php"
tool --edit 'anvil,,expanse' --set maxtime=1
has $work/out "Option --edit requires a cluster name or name,name,... ('anvil,,expanse' has an empty name)" "an empty name in the list is refused"
tool --add anvil2,anvil3 --from anvil
has $work/out "--add takes one new entry's name; add each with its own --add" "--add takes one name"
tool --edit anvil --activate expanse
has $work/out "Only one of --add, --edit, --activate and --deactivate at a time" "--edit with --activate is refused"
cmp -s $work/gc-nat.php $gc && ok "and none of those changed global_config.php" || bad "changed"

# --deactivate a,b and --activate a,b: one change, cluster_status.php once for an activation.
nat_reset
tool --deactivate anvil,anvil-bigmem --apply
[ "$(rc)" = 0 ] && [ "$(php -r 'include $argv[1]; echo json_encode( [ $cluster_details["anvil"]["active"], $cluster_details["anvil-bigmem"]["active"] ] );' $gc)" = '[false,false]' ] \
    && ok "--deactivate a,b turns both off" || { bad "--deactivate a,b: exit $(rc)"; cat $work/out; }
has $work/out "done: $gc: deactivate 'anvil', 'anvil-bigmem'" "as one change"
[ "$(runs)" = 0 ] && ok "--deactivate runs no cluster_status.php" || bad "--deactivate ran it"
tool --activate anvil,anvil-bigmem,us3iab-node0 --apply
has $work/out "'us3iab-node0' is already active" "an entry already active is said so"
has $work/out "done: $gc: activate 'anvil', 'anvil-bigmem'" "the others are activated as one change"
[ "$(runs)" = 1 ] && ok "--activate a,b runs cluster_status.php once" || { bad "--activate a,b ran it $(runs) times"; cat $work/out; }
has $work/out "Users can submit to 'anvil', 'anvil-bigmem' once each is active" "it names both in its advice"

# --activate a,b --in-lists: one change per file, the site's list and uslims3_newlims's.
cp $work/tpl.php $www/common/global_config.php.template
site=$www/uslims3/cluster_config.php
site_reset() { printf '<?php\n$cluster_configuration = [ "us3iab-node0" => [ "active" => true ] ];\n' > $site; chown us3:us3 $site; chmod 644 $site; }
reset
tool --add idle2 --from quiet --apply
site_reset
rm -rf ~us3/lims/etc/uslims_clusters-backup-*
tool --activate quiet,idle2 --in-lists --apply
[ "$(rc)" = 0 ] && [ "$(entry quiet)$(entry idle2)" = '{"active":true,"queue":"batch"}{"active":true,"queue":"batch"}' ] \
    && ok "--activate a,b --in-lists activates both" || { bad "--activate a,b --in-lists: exit $(rc)"; cat $work/out; }
[ "$(listed quiet)$(listed idle2)" = '{"active":true}{"active":true}' ] && ok "and turns both on in the newlims list" || bad "list: $(listed quiet) $(listed idle2)"
grep -qF '[ "us3iab-node0" => [ "active" => true ], "quiet" => [ "active" => true ], "idle2" => [ "active" => true ] ];' $site \
    && ok "and adds both to the site's one-line list, on its line" || { bad "site list: $(cat $site)"; cat $work/out; }
has $work/out "done: $list: activate 'quiet'; list 'idle2' as active" "each list's change is one"
has $work/out "done: $site: list 'quiet', 'idle2' as active" "the site list's too"
[ "$(ls ~us3/lims/etc/uslims_clusters-backup-*/ | grep -c '^[0-9]-')" = 3 ] && ok "three files, one backup directory" || bad "backup: $(ls ~us3/lims/etc/uslims_clusters-backup-*)"
[ "$(runs)" = 1 ] && ok "cluster_status.php runs once" || bad "cluster_status.php ran $(runs) times"

# A file that doesn't read back as intended: every file the run wrote is put back. This newlims list reads
# otherwise once it is itself (not the check's copy of it) and has 'quiet' on: a stand-in for a write that
# doesn't read back. It is the last of the three files written.
reset
site_reset
cat >> $list <<'PHP'
if ( basename( __FILE__ ) === 'cluster_config.php' && ( $cluster_configuration['quiet']['active'] ?? false ) === true ) {
    $cluster_configuration['quiet']['note'] = 'reads otherwise';
}
PHP
cp $gc $work/gc-before.php; cp $list $work/list-before.php; cp $site $work/site-before.php
tool --activate quiet --in-lists --apply
[ "$(rc)" != 0 ] && ok "a file that doesn't read back fails the run" || { bad "read back: exit $(rc)"; cat $work/out; }
has $work/out "$list did not read back as intended, so it and the 2 files written before it were put back from their copies in" "it says the files were put back"
has $work/out "; nothing was changed" "and that nothing was changed"
cmp -s $work/gc-before.php $gc && cmp -s $work/site-before.php $site && cmp -s $work/list-before.php $list \
    && ok "global_config.php and both lists are as they were" || bad "a file was left changed"
[ "$(stat -c '%U:%G %a' $gc)" = "us3:us3 644" ] && ok "with owner and mode kept" || bad "now $(stat -c '%U:%G %a' $gc)"
grep -q "stub run by" $work/out && bad "a failed run ran cluster_status.php" || ok "a failed run runs no cluster_status.php"
has ~us3/lims/etc/uslims_clusters-backup-*/uslims_clusters.log "did not read back as intended" "the log has the failure"
rm -f $site

# A new key or entry follows the array's own comma style (php_array_element_edits()).
{ echo '<?php'; awk '/^function (php_token_text|php_token_blank|php_token_skip|php_token_closing|php_assigned_array|php_string_value|php_array_entries|php_tokens_text|php_tokens_edited|php_token_line_indent|php_value_text|php_key_like|php_array_comma_style|php_line_end_insert|php_array_element_edits|php_array_set_edits|array_entry_key_set|array_entry_added)\(/,/^}/' /repo/uslims_clusters.php; } > $work/c.php
cat > $work/c-test.php <<'PHP'
<?php
require $argv[1];
## Each case: what, the result, what it should be (the arrays as text, after "<?php\n$c = ").
function check( $what, $got, $want ) {
    $want = "<?php\n\$c = $want";
    echo ( $got === $want ? "ok   " : "FAIL " ), "comma style: $what\n";
    if ( $got !== $want ) {
        echo "  got:\n$got\n  want:\n$want\n";
    }
}
$c = function ( $array ) { return "<?php\n\$c = $array"; };
$set = function ( $array, $key, $value ) use ( $c ) { return array_entry_key_set( $c( $array ), 'c', 'a', $key, $value ); };
check( "trailing, the last key with a comma", $set( "[\n    'a' => [\n        'x' => 1,\n        'workdir' => '/w',\n    ],\n];\n", 'status_script', 's' ),
       "[\n    'a' => [\n        'x' => 1,\n        'workdir' => '/w',\n        'status_script' => 's',\n    ],\n];\n" );
check( "trailing, the last key without one", $set( "[\n    'a' => [\n        'x' => 1,\n        'workdir' => '/w'\n    ],\n];\n", 'status_script', 's' ),
       "[\n    'a' => [\n        'x' => 1,\n        'workdir' => '/w',\n        'status_script' => 's'\n    ],\n];\n" );
check( "trailing, a comment after the last key", $set( "[\n    'a' => [\n        'x' => 1,\n        'workdir' => '/w', // scratch\n    ],\n];\n", 'status_script', 's' ),
       "[\n    'a' => [\n        'x' => 1,\n        'workdir' => '/w', // scratch\n        'status_script' => 's',\n    ],\n];\n" );
check( "trailing, lined up", $set( "[\n    'a' => [\n        'x'                => 1,\n        'workdir'          => '/w',\n    ],\n];\n", 'status_script', 's' ),
       "[\n    'a' => [\n        'x'                => 1,\n        'workdir'          => '/w',\n        'status_script'    => 's',\n    ],\n];\n" );
check( "trailing, var_export()'s array ( )", $set( "array (\n  'a' =>\n  array (\n    'x' => 1,\n  ),\n);\n", 'k', 3 ),
       "array (\n  'a' =>\n  array (\n    'x' => 1,\n    'k' => 3,\n  ),\n);\n" );
check( "leading, as gridctl writes it", $set( "[\n 'a' => [\n     'active' => true\n     ,'queue'  => 'b'\n ]\n];\n", 'k', 1 ),
       "[\n 'a' => [\n     'active' => true\n     ,'queue'  => 'b'\n     ,'k'      => 1\n ]\n];\n" );
check( "leading, a comment after the last key", $set( "[\n 'a' => [\n     'active' => true\n     ,'queue'  => 'b' // q\n ]\n];\n", 'k', 1 ),
       "[\n 'a' => [\n     'active' => true\n     ,'queue'  => 'b' // q\n     ,'k'      => 1\n ]\n];\n" );
check( "leading, one key", $set( "[\n 'a' => [\n     'active' => true\n ]\n];\n", 'k', 1 ),
       "[\n 'a' => [\n     'active' => true\n     ,'k'      => 1\n ]\n];\n" );
check( "inline", $set( "[ 'a' => [ 'x' => 1, 'yy' => 2 ] ];\n", 'k', 3 ), "[ 'a' => [ 'x' => 1, 'yy' => 2, 'k' => 3 ] ];\n" );
check( "inline, a trailing comma", $set( "[ 'a' => [ 'x' => 1, ] ];\n", 'k', 3 ), "[ 'a' => [ 'x' => 1, 'k' => 3, ] ];\n" );
check( "inline, one key", $set( "[ 'a' => [ 'x' => 1 ] ];\n", 'k', 3 ), "[ 'a' => [ 'x' => 1, 'k' => 3 ] ];\n" );
check( "an entry added to a trailing-comma array", array_entry_added( $c( "[\n    'a' => [\n        'x' => 1,\n    ],\n];\n" ), 'c', "'b' => [ 'x' => 2 ]" ),
       "[\n    'a' => [\n        'x' => 1,\n    ],\n    'b' => [ 'x' => 2 ],\n];\n" );
check( "an entry added after another, trailing", array_entry_added( $c( "[\n    'a' => 1,\n    'c' => 3,\n];\n" ), 'c', "'b' => 2", 'a' ),
       "[\n    'a' => 1,\n    'b' => 2,\n    'c' => 3,\n];\n" );
check( "an entry added after another, leading", array_entry_added( $c( "[\n     'a' => 1\n     ,'c' => 3\n];\n" ), 'c', "'b' => 2", 'a' ),
       "[\n     'a' => 1\n     ,'b' => 2\n     ,'c' => 3\n];\n" );
$tokens = token_get_all( $c( "[ 'a' => 1,\n  'b' => 2,\n  'c' => 3\n  ,'d' => 4 ];\n" ) );
$open   = php_assigned_array( $tokens, 'c' );
echo ( php_array_comma_style( $tokens, $open, php_array_entries( $tokens, $open ) ) === 'trailing' ? "ok   " : "FAIL " ),
     "comma style: the most common style wins\n";
PHP
php $work/c-test.php $work/c.php > $work/c.out 2>&1
cat $work/c.out
grep -q '^FAIL\|rror' $work/c.out && fail=1
[ "$(grep -c '^ok' $work/c.out)" = 15 ] || { echo "FAIL comma style: $(grep -c '^ok' $work/c.out) of 15 cases ran ok"; fail=1; }


# The pure helpers.
{ echo '<?php'; awk '/^function (php_value_text|cluster_set_option|php_string_value|php_key_like)\(/,/^}/' /repo/uslims_clusters.php; } > $work/f.php
r=$(php -r 'require $argv[1]; echo php_value_text( "a\nb" ), " ", php_value_text( "it'"'"'s" ), " ", php_value_text( [ 1, "x" ] ), " ", php_value_text( [ "k" => true ] ), " ", php_value_text( [] );' $work/f.php)
[ "$r" = '"a\nb" '"'"'it\'"'"'s'"'"' [ 1, '"'"'x'"'"' ] [ '"'"'k'"'"' => true ] []' ] && ok "php_value_text() writes PHP literals" || bad "php_value_text(): $r"
r=$(php -r 'require $argv[1]; foreach ( [ "a=1", "a=true", "a=x y", "a=", "a=08", "=1", "1a=2", "noeq" ] as $o ) { $p = cluster_set_option( $o ); echo $p === null ? "null" : json_encode( $p ), " "; }' $work/f.php)
[ "$r" = '["a",1] ["a",true] ["a","x y"] ["a",""] ["a","08"] null null null ' ] && ok "cluster_set_option() reads key=value" || bad "cluster_set_option(): $r"
r=$(php -r 'require $argv[1]; echo php_string_value( "'"'"'a\\'"'"'b\\\\c'"'"'" ), "|", php_string_value( "\"a\\nb\"" ), "|", php_key_like( "k", "\"x\"" ), php_key_like( "k", "'"'"'x'"'"'" );' $work/f.php)
[ "$r" = "a'b\\c|a
b|\"k\"'k'" ] && ok "php_string_value() and php_key_like() read and write keys in either quotes" || bad "string/key helpers: $r"

{ echo '<?php'; awk '/^function (php_token_text|php_token_blank|php_token_skip|php_tokens_edited|php_token_line_indent|php_value_text|php_statement_end|php_top_level_assignments|setting_set_text|name_list_option|template_placeholder)\(/,/^}/' /repo/uslims_clusters.php; } > $work/s.php
r=$(php -r 'require $argv[1]; foreach ( [ "a", "a,b", " a , b ", "a,a", "a,,b", "", "1a" ] as $o ) { $n = name_list_option( $o, "/^[A-Za-z_][A-Za-z0-9_]*\$/" ); echo $n === null ? "null" : json_encode( $n ), " "; }' $work/s.php)
[ "$r" = '["a"] ["a","b"] ["a","b"] ["a"] null null null ' ] && ok "name_list_option() reads name,name lists" || bad "name_list_option(): $r"
r=$(php -r 'require $argv[1]; echo json_encode( array_keys( php_top_level_assignments( token_get_all( "<?php\n\$a = 1;\nif ( \$x ) { \$b = 2; }\n\$c[\"k\"] = 3;\n\$d = [ \"x\" => \$e = 4 ];\nfunction f() { \$g = 5; }\n\$a = 6;\n" ) ) ) );' $work/s.php)
[ "$r" = '["a","d"]' ] && ok "php_top_level_assignments(): only top-level \$name = ...;" || bad "php_top_level_assignments(): $r"
r=$(php -r 'require $argv[1]; echo setting_set_text( "<?php\n\$a = [ 1,\n  2 ];\n\$cluster_details = [];\n", "a", [ 3 ] ), "|", setting_set_text( "<?php\n  \$cluster_details = [];\n", "b", "x" ), "|", setting_set_text( "<?php\n\$a = 1;\n?>\n", "c", true ), "|", setting_set_text( "<?php\nif ( 1 ) { \$d = 1; }", "d", 2 );' $work/s.php)
want='<?php
$a = [ 3 ];
$cluster_details = [];
|<?php
  $b = '"'x'"';

  $cluster_details = [];
|<?php
$a = 1;
$c = true;
?>
|<?php
if ( 1 ) { $d = 1; }

$d = 2;'
[ "$r" = "$want" ] && ok "setting_set_text(): in place, before \$cluster_details, before ?>, or at the end" || { bad "setting_set_text()"; echo "$r"; }
r=$(php -r 'require $argv[1]; echo json_encode( [ template_placeholder( "x" ), template_placeholder( "## TODO: x" ), template_placeholder( [ "a", "TODO" ] ), template_placeholder( "TODOS" ), template_placeholder( 1 ) ] );' $work/s.php)
[ "$r" = '[false,true,true,false,false]' ] && ok "template_placeholder() finds a TODO" || bad "template_placeholder(): $r"

# uslims_upgrade.php's [input] for an active entry with no env_script_lines names a uslims_clusters.php
# command on the upgrade's --www root, and --compare names commands on its --wwwpath. Run as printed,
# each changes the selected root's global_config.php and not the default root's. A copy of the tool has
# its default root moved to $work/default-www, a stand-in for /srv/www/htdocs. The selected root has a
# space and a quote in its name, so the printed command has to quote it.
tools=$work/tools
def=$work/default-www
sel="$work/the site's www"
mkdir -p $tools "$def/common" "$sel/common"
cp /repo/utility.php $tools/
php -r '$n = 0; $t = str_replace( "\$wwwpath             = \"/srv/www/htdocs\";", "\$wwwpath             = \"" . $argv[3] . "\";", file_get_contents( $argv[1] ), $n ); file_put_contents( $argv[2], $t ); exit( $n === 1 ? 0 : 1 );' /repo/uslims_clusters.php $tools/uslims_clusters.php "$def" \
    && ok "a copy of the tool whose default root is $def" || bad "could not move the copy's default root"
{ echo '<?php'; awk '/^function (is_metascheduler_pool_entry|placeholder_value|clusters_without_env_script_lines)\(/,/^}/' /repo/uslims_upgrade.php
  awk '/^function shell_word\(/,/^}/' /repo/utility.php; } > $tools/m.php
cat > $work/gc-www.php <<'PHP'
<?php
$cluster_details = [
    'copyme' => [ 'active' => true, 'queue' => 'batch' ],
    'byhand' => [ 'active' => true, 'queue' => 'batch' ],
];
PHP
cat > $work/tpl-www.php <<'PHP'
<?php
$cluster_details = [
    'copyme' => [ 'active' => true, 'queue' => 'batch', 'env_script_lines' => "module purge\nmodule load ultrascan/mpi" ],
    'byhand' => [ 'active' => true, 'queue' => 'batch', 'env_script_lines' => "module purge\n## TODO: load the modules" ],
];
PHP
for r in "$def" "$sel"; do
    cp $work/gc-www.php "$r/common/global_config.php"; cp $work/tpl-www.php "$r/common/global_config.php.template"
    chown us3:us3 "$r/common/global_config.php"; chmod 644 "$r/common/global_config.php"
done
cp "$def/common/global_config.php" $work/def-before
rm -rf ~us3/lims/etc/uslims_clusters-backup-*
(cd $work/run && php $tools/uslims_clusters.php --wwwpath "$sel" --compare --cluster copyme) > $work/out 2>&1
cmd=$(perl -ne 'print "$1\n" if /to copy keys from the template: (php .*?) \(a diff/' $work/out)
eval "set -- $cmd"
[ "$#" = 8 ] && [ "$2 $3" = "$tools/uslims_clusters.php --wwwpath" ] && [ "$4" = "$sel" ] && [ "$5 $6" = "--edit copyme" ] \
    && ok "--compare names its command on the --wwwpath root, quoted for the shell" || { bad "--compare's command: $cmd"; cat $work/out; }
php -r 'require $argv[1]; $read = function ( $f ) { include $f; return $cluster_details; };
        foreach ( clusters_without_env_script_lines( $read( "$argv[2]/common/global_config.php" ),
                  $read( "$argv[2]/common/global_config.php.template" ), $argv[2] ) as $m ) { echo "$m\n"; }' $tools/m.php "$sel" > $work/msgs
perl -ne 'print "$1\n" if /: (php .*? --apply) /' $work/msgs > $work/cmds
[ "$(wc -l < $work/cmds)" -eq 2 ] && grep -qF -- "--wwwpath '$work/the site'\\''s www' --edit copyme --set-from-template env_script_lines --apply" $work/cmds \
    && grep -qF -- "--edit byhand --set 'env_script_lines=<setup lines>' --apply" $work/cmds \
    && ok "the [input] names both commands with --wwwpath and the selected root" || { bad "the [input] commands"; cat $work/msgs; }
: > $work/out
while IFS= read -r cmd; do (cd $work/run && bash -c "$cmd") >> $work/out 2>&1 || echo "rc $? for: $cmd" >> $work/out; done < $work/cmds
hasnt $work/out "rc " "both commands run as printed and exit 0"
r=$(php -r 'include $argv[1]; echo json_encode( [ $cluster_details["copyme"]["env_script_lines"] ?? null, $cluster_details["byhand"]["env_script_lines"] ?? null ], JSON_UNESCAPED_SLASHES );' "$sel/common/global_config.php")
[ "$r" = '["module purge\nmodule load ultrascan/mpi","<setup lines>"]' ] \
    && ok "they set env_script_lines in the selected root's global_config.php: the template's, and the --set placeholder as one word" || { bad "the selected root: $r"; cat $work/out; }
cmp -s "$def/common/global_config.php" $work/def-before && ok "the default root's global_config.php is unchanged" || { bad "the default root changed"; diff $work/def-before "$def/common/global_config.php"; }
# The same command without --wwwpath, as printed before ultrascan-tickets#1418's review, edits the default root.
cmd=$(head -1 $work/cmds | perl -pe 's/ --wwwpath .*? --edit / --edit /')
(cd $work/run && bash -c "$cmd") > $work/out 2>&1
cmp -s "$def/common/global_config.php" $work/def-before && { bad "without --wwwpath the stand-in default root was not edited: the check above proves nothing"; cat $work/out; } \
    || ok "without --wwwpath the same command edits the default root instead (the check above can fail)"
rm -rf ~us3/lims/etc/uslims_clusters-backup-*

[ $fail = 0 ] && echo "clusters edit: all passed" || echo "clusters edit: FAILURES"
exit $fail
