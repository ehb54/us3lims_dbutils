#!/bin/bash
# Exercise step 3 in a disposable document root. Skip unrelated host and DB steps.
set -eu
repo=$(cd "$(dirname "$0")/.." && pwd)
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
cd "$fixture"
mkdir common backups bin
cp "$repo"/{utility,migrations}.php .
awk '
    /^step\( "3\. global_config/ { print "fixture_step_three:" }
    /^step\( "4\. SSH/ { print "echo \"STEP 3 FINISHED input=$needs_input pending=$pending\\n\"; return;" }
    { print }
    /^require_once __DIR__ .*migrations.php/ { print "require __DIR__ . \"/setup.php\"; goto fixture_step_three;" }
' "$repo/uslims_upgrade.php" > driver.php
cat > setup.php <<'PHP'
<?php
$plain = ['queue' => 'batch'];
$empty = $plain + ['sbatch_directives' => [], 'account' => '', 'exclusive' => false];
if (duplicate_cluster_entries(['node' => $plain, 'copy' => $empty], 'batch') !== [['node', 'copy']]
    || duplicate_cluster_entries(['node' => $plain, 'variant' => ['queue' => 'batch', 'exclusive' => true]], 'batch')
    || config_value_matches(['a', 'b'], ['b', 'a']) || config_value_matches(1, '1')) {
    throw new RuntimeException('Unexpected cluster equality or Slurm resource grouping');
}
$wwwpath = $us3bin = $gridctl_dir = __DIR__;
$global_config = "$wwwpath/common/global_config.php";
$util_backup_dir = __DIR__ . '/backups';
$apply = in_array('--apply', $argv, true);
$convert_http = in_array('--convert-http', $argv, true);
$assume_yes = true;
$advisory_off = false;
$remove_retired = in_array('--remove-retired', $argv, true);
$single_tenant = null;
$web_user = 'us3';
$local_cluster = $convert_http ? 'us3iab-node0' : 'node';
if ($convert_http) { $single_tenant = true; }
$site_admin_email = $advisory_source = $cluster_values_file = null;
$old_listen = ['admin_email' => 'admin@example.test'];
$activate_want = $env_values = $overwrite_edited = $prediction_clusters = [];
$cluster_values = ['clusters' => [], 'local' => []];
if (in_array('--import', $argv, true)) {
    $cluster_values_file = 'fixture';
    $cluster_values['clusters']['added'] = ['name' => 'added', 'queue' => 'other'];
}
$failures = $pending = $needs_input = $changes = 0;
PHP
printf '#!/bin/sh\necho "NodeName=node CPUEfctv=16 Partitions=batch"\n' > bin/su
printf '#!/bin/sh\necho "batch*"\n' > bin/sinfo
chmod +x bin/{su,sinfo}
export PATH="$fixture/bin:$PATH"
config=common/global_config.php
cat > base.php <<'PHP'
<?php
$cluster_details = [
    'node' => ['name'=>'node','queue'=>'batch','localhost'=>true,'active'=>true,
               'env_script_lines'=>'old', 'single_node'=>true, 'ppn'=>16, 'maxproc'=>16, 'ppbj'=>4],
    'remote' => ['active'=>false],
];
$global_max_queue_time_hours = 0;
$single_tenant_deployment = true;
$default_local_cluster = 'node';
$global_site_admin_email = 'admin@example.test';
## BEGIN uslims_upgrade.php settings (rerun the script rather than editing by hand)
$cluster_details['remote']['active'] = true;
$cluster_details['node']['ppn'] = 16;
$cluster_details['node']['env_script_lines'] = 'old launcher';
$global_max_run_time_hours = 12;
$single_tenant_deployment = true;
## END uslims_upgrade.php settings
$single_tenant_deployment = false;
$cluster_details['remote']['active'] = false;
$cluster_details['node']['ppn'] = 4;
$cluster_details['node']['env_script_lines'] = 'roles MPI';
$cluster_details['node']['tier'] = 'local';
$timestamp = microtime(true);
PHP
run() {
    if ! php driver.php "$@" > output 2>&1 || ! grep -q 'STEP 3 FINISHED' output || grep -Eq 'PHP (Warning|Fatal|Notice)' output; then
        cat output; return 1
    fi
}
# The site adds tier after the array; the converter must add a missing key before it.
sed "s/, 'ppbj'=>4//" base.php > "$config"
cp "$config" untouched
chmod 600 "$config"
run --check
cmp untouched "$config"
# The roles' MPI block set the host's own cluster's env_script_lines without the Slurm launcher
# settings: the check reports it and the apply adds them, on this first run and on later ones.
grep -q '\[todo \] add the Slurm launcher settings to env_script_lines for node' output || { cat output; exit 1; }
run --apply
grep -q 'input=0' output
# A block written under the old header is found and gets the header that says where to edit.
grep -q '^## BEGIN uslims_upgrade.php settings (edit in or after this block' "$config"
! grep -q 'rerun the script rather than editing' "$config"
php -r 'require $argv[1]; exit(!($cluster_details["node"]["ppn"] === 4 && $cluster_details["remote"]["active"] === false
    && strpos($cluster_details["node"]["env_script_lines"], "roles MPI\n") === 0
    && strpos($cluster_details["node"]["env_script_lines"], "HYDRA_RMK=slurm") !== false && $single_tenant_deployment === false
    && $global_max_run_time_hours === 12));' "$config"
for limit in 8 12; do
    echo "\$cluster_details['node']['ppn'] = $limit;" >> "$config"
    echo "\$cluster_details['node']['env_script_lines'] = 'modules HYDRA_RMK=slurm';" >> "$config"
    cp "$config" before
    run --apply
    cmp before "$config"
done
# A rerun still reports and adds the launcher settings when a later line took them out.
echo "\$cluster_details['node']['env_script_lines'] = 'roles MPI';" >> "$config"
run --check
grep -q 'add the Slurm launcher settings to env_script_lines for node' output || { cat output; exit 1; }
run --apply
php -r 'require $argv[1]; exit(strpos($cluster_details["node"]["env_script_lines"], "HYDRA_RMK=slurm") === false);' "$config"
run --check
grep -q 'launcher settings' output && { cat output; exit 1; }
# Single-node limits that do not fit the node (16 CPUs) are left as they are and still need action.
for limits in "'ppn'=>32,'maxproc'=>16,'ppbj'=>8" "'ppn'=>16,'maxproc'=>16,'ppbj'=>32" "'ppn'=>16,'maxproc'=>24,'ppbj'=>8"; do
    cat > "$config" <<PHP
<?php
\$cluster_details = ['node' => ['name'=>'node','queue'=>'batch','localhost'=>true,'active'=>true,
    'env_script_lines'=>'modules HYDRA_RMK=slurm', 'single_node'=>true, $limits]];
\$default_local_cluster = 'node';
\$global_max_queue_time_hours = 0;
\$global_max_run_time_hours = 0;
\$global_site_admin_email = 'admin@example.test';
\$single_tenant_deployment = true;
PHP
    cp "$config" before
    run --check
    grep -Eq '\[hand \] node: .*(ppn|ppbj|maxproc)' output || { echo "limit not reported for $limits"; cat output; exit 1; }
    # A limit only the operator can set is not a change --apply makes: it must not count as pending,
    # which would skip step 8's checks and block the roles' preflight on every run.
    grep -q 'pending=0' output || { echo "limit counted as pending for $limits"; cat output; exit 1; }
    grep -q '\[todo \]' output && { echo "limit reported as a todo for $limits"; cat output; exit 1; }
    run --apply
    cmp before "$config"
done
# Limits that fit are not reported.
sed -i.bak "s/'ppn'=>[0-9]*,'maxproc'=>[0-9]*,'ppbj'=>[0-9]*/'ppn'=>16,'maxproc'=>16,'ppbj'=>8/" "$config"
run --check
grep -q 'pending=0' output || { cat output; exit 1; }
# An entry not yet marked single_node is sized by this run, so it gets the set todo and no leave-as-is one.
cat > "$config" <<PHP
<?php
\$cluster_details = ['node' => ['name'=>'node','queue'=>'batch','localhost'=>true,'active'=>true,
    'env_script_lines'=>'modules HYDRA_RMK=slurm', 'ppn'=>32, 'maxproc'=>16, 'ppbj'=>8]];
\$default_local_cluster = 'node';
\$global_max_queue_time_hours = 0;
\$global_max_run_time_hours = 0;
\$global_site_admin_email = 'admin@example.test';
\$single_tenant_deployment = true;
PHP
run --check
grep -q '\[todo \] set ppn for node to 16' output || { cat output; exit 1; }
! grep -q 'this run leaves it as it is' output || { cat output; exit 1; }
# A first conversion (no tenant setting yet) zeroes any non-zero 4.2.0 timer; later values are the site's.
for tenant in absent present; do
    cat > "$config" <<PHP
<?php
\$cluster_details = ['node' => ['name'=>'node','queue'=>'batch','localhost'=>true,'active'=>true,
    'env_script_lines'=>'modules HYDRA_RMK=slurm', 'single_node'=>true, 'ppn'=>16, 'maxproc'=>16, 'ppbj'=>8]];
\$default_local_cluster = 'node';
\$global_max_queue_time_hours = 48;
\$global_max_run_time_hours = 48;
\$global_site_admin_email = 'admin@example.test';
PHP
    [ "$tenant" = present ] && echo "\$single_tenant_deployment = true;" >> "$config"
    run --apply
    want=$([ "$tenant" = absent ] && echo 0 || echo 48)
    php -r 'require $argv[1]; exit(!($global_max_queue_time_hours === (int) $argv[2] && $global_max_run_time_hours === (int) $argv[2]));' "$config" "$want" \
        || { echo "timers not $want with the tenant setting $tenant"; cat output; exit 1; }
done
cp base.php "$config"
# Change a literal key and add a cluster where tier and a pool were appended by the site.
echo "\$cluster_details['pool'] = ['active'=>false, 'clusters'=>['node']];" >> "$config"
run --apply --import
grep -q 'input=0' output
php -r 'require $argv[1]; exit(!isset($cluster_details["added"], $cluster_details["pool"], $cluster_details["node"]["tier"]));' "$config"

# The Airavata bridge older releases cloned under common: listed, then moved into the backup directory
# with --remove-retired, and left where it is when it has local changes.
cp base.php "$config"
bridge=common/class/ultrascan-airavata-bridge
mkdir -p $bridge && git -C $bridge init -q && echo x > $bridge/f && git -C $bridge add f && \
    git -C $bridge -c user.name=t -c user.email=t@example.invalid commit -q -m t
touch -t 202001010000 $bridge/f; sleep 1
cp $bridge/.git/index index.before
run --check
grep -q 'Airavata bridge, which 4.3.0 no longer uses' output || { cat output; exit 1; }
run --check --remove-retired
# Reading the bridge's status must not rewrite its index: run as root that would leave a root-owned file in it.
cmp index.before $bridge/.git/index || { echo "the bridge's index was rewritten"; exit 1; }
[ -d $bridge ] && [ ! -e backups/ultrascan-airavata-bridge ]
run --check --remove-retired
grep -q '\[todo \] move the Airavata bridge' output || { cat output; exit 1; }
[ -d $bridge ] && [ ! -e backups/ultrascan-airavata-bridge ]
echo y > $bridge/dirty
run --apply --remove-retired
grep -q 'has local changes, so --remove-retired left it in place' output || { cat output; exit 1; }
[ -d $bridge ]
rm $bridge/dirty
run --apply --remove-retired
[ ! -e $bridge ] && [ -d backups/ultrascan-airavata-bridge/.git ] || { cat output; exit 1; }
run --check --remove-retired
! grep -q 'Airavata bridge' output || { cat output; exit 1; }
# A directory git cannot read is not known to be clean: it stays where it is.
mkdir -p $bridge && echo x > $bridge/unread
run --apply --remove-retired
grep -q 'git could not read its status, so --remove-retired left it in place' output || { cat output; exit 1; }
[ -f $bridge/unread ] && [ ! -e backups/ultrascan-airavata-bridge/unread ] || { cat output; exit 1; }
rm -rf $bridge

# Unsupported sources reach the end of the check with an actionable input and no partial write.
for definition in copy function include nested; do
    cp base.php "$config"
    case "$definition" in
        copy) echo "\$cluster_details['copy'] = \$cluster_details['node'];" >> "$config" ;;
        function) echo "function site_entry() { return ['submittype'=>'pbs','active'=>true]; }
            \$cluster_details['copy'] = site_entry();" >> "$config" ;;
        include) echo "<?php return ['submittype'=>'pbs','active'=>true];" > common/site.php
            echo "\$cluster_details['copy'] = require __DIR__ . '/site.php';" >> "$config" ;;
        nested) awk '/^## END/ { print "$cluster_details[\047node\047][\047sbatch_directives\047][0] = 1;" } {print}' base.php > "$config" ;;
    esac
    if [ "$definition" = copy ]; then
        echo "\$cluster_details['copy']['submittype'] = 'pbs';" >> "$config"
    fi
    cp "$config" before
    run --check
    grep -q '\[input\]' output || { cat output; exit 1; }
    cmp before "$config"
    run --apply
    cmp before "$config"
done
# Common's 4.2.0 template converted with the 4.3.0 template beside it (frozen copies under tests/fixtures;
# LEGACY_TEMPLATE and COMMON_TEMPLATE name others).
{
    cp "${LEGACY_TEMPLATE:-$repo/tests/fixtures/global_config.php.template.4.2.0}" "$config"
    cp "${COMMON_TEMPLATE:-$repo/tests/fixtures/global_config.php.template.4.3.0}" common/global_config.php.template
    sed -i.bak '/^?>/d' "$config"
    echo "\$cluster_details['us3iab-node0']['env_script_lines'] = 'roles MPI';" >> "$config"
    cp "$config" before.php
    run --check --convert-http
    cmp before.php "$config"
    run --apply --convert-http
    grep -q 'input=0' output || { cat output; exit 1; }
    php -r 'require "before.php"; $old = $cluster_details; require $argv[1]; $n = 0;
        foreach ($old as $name => $entry) {
            if (($entry["submittype"] ?? "") !== "http" || $cluster_details[$name]["submittype"] !== "slurm") { continue; }
            foreach (["login","workdir"] as $key) {
                if ($entry[$key] !== $cluster_details[$name][$key]) { exit(1); }
            }
            if ($cluster_details[$name]["active"]) { exit(1); }
            ++$n;
        }
        if ($n !== 9 || strpos($cluster_details["us3iab-node0"]["env_script_lines"], "roles MPI\n") !== 0
            || strpos($cluster_details["us3iab-node0"]["env_script_lines"], "HYDRA_RMK=slurm") === false
            || $global_max_run_time_hours !== 0 || $global_max_queue_time_hours !== 0) { exit(1); }
        echo "All nine legacy national entries retained their site login and work directory.\n";' "$config"
}
echo 'Step 3 cluster settings regressions passed.'
