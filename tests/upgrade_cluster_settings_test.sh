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
if (in_array('--no-local-cluster', $argv, true)) { $local_cluster = null; }
if ($convert_http) { $single_tenant = true; }
$site_admin_email = $advisory_source = $cluster_values_file = null;
$old_listen = ['admin_email' => 'admin@example.test'];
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
# Cluster edits are a hand edit of global_config.php, not an upgrade option.
for option in "--cluster-values file" "--overwrite-edited node" "--activate node" "--env node=x" "--prediction-cluster node=x"; do
    # shellcheck disable=SC2086
    php "$repo/uslims_upgrade.php" --check $option > output 2>&1 && { echo "$option was accepted"; cat output; exit 1; }
    grep -q "Unknown option '${option%% *}'" output || { echo "$option was not refused as an unknown option"; cat output; exit 1; }
done
# The site adds tier after the array; the converter must add a missing key before it.
sed "s/, 'ppbj'=>4//" base.php > "$config"
cp "$config" untouched
chmod 600 "$config"
run --check
cmp untouched "$config"
# The upgrade leaves the host's own cluster entry as the site has it: no launcher settings, no sizing.
! grep -q 'launcher\|single_node\|ppn' output || { cat output; exit 1; }
run --apply
grep -q 'input=0' output
# A block written under the old header is found and gets the header that says where to edit.
grep -q '^## BEGIN uslims_upgrade.php settings (edit in or after this block' "$config"
! grep -q 'rerun the script rather than editing' "$config"
php -r 'require $argv[1]; exit(!($cluster_details["node"]["ppn"] === 4 && $cluster_details["remote"]["active"] === false
    && $cluster_details["node"]["env_script_lines"] === "roles MPI" && $single_tenant_deployment === false
    && $global_max_run_time_hours === 12));' "$config"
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

# ~us3/lims/bin/cluster_config.php, the status probes before 4.3.0 (ultrascan-tickets#1410): 4.3.0 no
# longer reads it, so --check lists the move and --apply moves it into the backup directory, unchanged,
# without editing a cluster; a host without it gets nothing reported. While the installed
# cluster_status.php still reads it (a release before 4.3.0), it stays.
cp base.php "$config"
cat > cluster_config.php <<'PHP'
<?php
$cluster_configuration = [ 'remote' => [ 'active' => true, 'status' => 'ssh remote /x/status/slurm batch' ] ];
PHP
cp cluster_config.php cluster_config.before
run --check
grep -q "\[todo \] move $PWD/cluster_config.php, which 4.3.0 no longer reads, into the backup directory" output || { echo "--check did not list the move"; cat output; exit 1; }
[ -f cluster_config.php ] || { echo "--check moved the file"; exit 1; }
run --apply
[ ! -e cluster_config.php ] || { echo "--apply left cluster_config.php"; cat output; exit 1; }
cmp cluster_config.before backups/lims-bin-cluster_config.php || { echo "the backup copy differs"; cat output; exit 1; }
grep -q "\[done \] $PWD/cluster_config.php is in $PWD/backups/lims-bin-cluster_config.php" output || { echo "--apply did not say where it went"; cat output; exit 1; }
grep -qi 'probe' output && { echo "the upgrade reported on status probes"; cat output; exit 1; }
run --check
grep -q 'cluster_config.php' output && { echo "a host without the file got a report about it"; cat output; exit 1; }
rm backups/lims-bin-cluster_config.php
cp cluster_config.before cluster_config.php
printf '<?php\n$us3bin = exec( "ls -d ~us3/lims/bin" );\nrequire "$us3bin/cluster_config.php";\n' > cluster_status.php
run --apply
cmp cluster_config.before cluster_config.php || { echo "a file the installed cluster_status.php reads was moved"; cat output; exit 1; }
grep -q "\[note \] $PWD/cluster_config.php stays: the installed $PWD/cluster_status.php still reads it" output || { echo "no note for a file still read"; cat output; exit 1; }
# Only a require or include line counts: a cluster_status.php that just names the file in a comment
# doesn't read it, so the file is moved.
printf '<?php\n## cluster_config.php is retired: the clusters come from global_config.php\n# require "$us3bin/cluster_config.php";\n' > cluster_status.php
run --apply
[ ! -e cluster_config.php ] && cmp cluster_config.before backups/lims-bin-cluster_config.php || { echo "a comment that names the file kept it in place"; cat output; exit 1; }
rm backups/lims-bin-cluster_config.php cluster_config.before cluster_status.php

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
        if ($n !== 9 || $cluster_details["us3iab-node0"]["env_script_lines"] !== "roles MPI"
            || $global_max_run_time_hours !== 0 || $global_max_queue_time_hours !== 0) { exit(1); }
        echo "All nine legacy national entries retained their site login and work directory.\n";' "$config"
    # A converted entry says it is no longer a gateway's (ultrascan-tickets#1449): 'airavata' => true becomes false.
    php -r 'require "before.php"; $old = $cluster_details; require $argv[1]; $left = []; $n = 0;
        foreach ($old as $name => $entry) {
            if (($entry["submittype"] ?? "") !== "http" || empty($entry["airavata"]) || $cluster_details[$name]["submittype"] !== "slurm") { continue; }
            ++$n;
            if (($cluster_details[$name]["airavata"] ?? null) !== false) { $left[] = $name; }
        }
        if ($n !== 9 || $left) { echo "airavata left on: " . implode(", ", $left) . " ($n converted)\n"; exit(1); }
        echo "All nine converted entries have airavata false.\n";' "$config"
}
# The same conversion against a template that carries the community accounts' values instead of
# placeholders (ultrascan-tickets#1273): an entry keeps its own login, account, workdir and
# env_script_lines, gets the template's where it has none, an empty one or a placeholder, and still
# takes the template's partition and limits.
cat > community_template.php <<'PHP'
<?php
// The 4.3.0 template with community values for each national entry's login, work area, account and modules.
$t = file_get_contents( $argv[1] );
$t = preg_replace( "/'TODO@([^']*)'/", "'community@$1'", $t, -1, $logins );
$t = preg_replace( "#(,'workdir'\s*=>\s*)'/TODO'#", "$1'/community/work', 'account' => 'community-alloc'", $t, -1, $workdirs );
$t = preg_replace( '/(,\'env_script_lines\'\s*=>\s*)"[^"]*TODO[^"]*"/', '$1"module load community"', $t, -1, $envs );
if ( $logins !== 9 || $workdirs !== 9 || $envs !== 9 ) { fwrite( STDERR, "template: $logins logins, $workdirs workdirs, $envs module lines\n" ); exit( 1 ); }
file_put_contents( $argv[2], $t );
PHP
{
    cp "${LEGACY_TEMPLATE:-$repo/tests/fixtures/global_config.php.template.4.2.0}" "$config"
    php community_template.php "${COMMON_TEMPLATE:-$repo/tests/fixtures/global_config.php.template.4.3.0}" \
        common/global_config.php.template
    sed -i.bak '/^?>/d' "$config"
    cat >> "$config" <<'PHP'
$cluster_details['us3iab-node0']['env_script_lines'] = 'roles MPI';
$cluster_details['anvil']['env_script_lines'] = 'module load site';
$cluster_details['anvil']['account'] = 'site-alloc';
$cluster_details['expanse']['login'] = 'TODO@login.expanse.sdsc.edu';
$cluster_details['expanse']['workdir'] = '';
$cluster_details['expanse']['sbatch_directives'] = ['#SBATCH -A site-allocation'];
$cluster_details['expanse-bigmem']['sbatch_directives'] = ['#SBATCH --account=site-allocation', '#SBATCH --mem=100G'];
$cluster_details['anvil-bigmem']['sbatch_directives'] = '#SBATCH --account=site-string';
$cluster_details['anvil-gamc']['sbatch_directives'] = '#SBATCH -A site-string';
$cluster_details['bridges2']['sbatch_directives'] = ['#SBATCH -A site-allocation'];
$cluster_details['bridges2']['account'] = 'TODO';
PHP
    cp "$config" before.php
    run --check --convert-http
    cmp before.php "$config"
    run --apply --convert-http
    grep -q 'input=0' output || { cat output; exit 1; }
    php -r 'require "before.php"; $old = $cluster_details; require "common/global_config.php.template"; $tpl = $cluster_details;
        require $argv[1]; $bad = []; $n = 0;
        $want = function ($name, $key, $value) use (&$bad, &$cluster_details) {
            if (($cluster_details[$name][$key] ?? null) !== $value) {
                $bad[] = "$name.$key is " . var_export($cluster_details[$name][$key] ?? null, true) . ", not " . var_export($value, true);
            }
        };
        // The account a job is charged: the rule of common jobsubmit::plan_directive_fields(), which
        // takes it from an account directive or the account key and refuses the two disagreeing.
        $charged = function ($name, $value) use (&$bad, &$cluster_details) {
            $e = $cluster_details[$name]; $directive = null;
            foreach ((array) ($e["sbatch_directives"] ?? []) as $line) {
                if (preg_match("/^#SBATCH\s+(?:--account=|-A\s*)(\S+)$/", $line, $m)) { $directive = $m[1]; }
            }
            $key = (string) ($e["account"] ?? "");
            $got = $directive !== null && $key !== "" && $key !== $directive ? "refused: $key and $directive" : ($directive ?? $key);
            if ($got !== $value) { $bad[] = "$name charges " . var_export($got, true) . ", not " . var_export($value, true); }
        };
        foreach ($old as $name => $entry) {
            if (($entry["submittype"] ?? "") !== "http" || !isset($tpl[$name])) { continue; }
            ++$n;
            $want($name, "submittype", "slurm");
            $want($name, "active", false);
            $want($name, "queue", $tpl[$name]["queue"]);
            $want($name, "maxtime", $tpl[$name]["maxtime"]);
            if ($name === "anvil") {
                foreach (["login", "workdir"] as $key) { $want($name, $key, $entry[$key]); }
                $want($name, "env_script_lines", "module load site");
                $want($name, "account", "site-alloc");
                $charged($name, "site-alloc");
            } elseif ($name === "expanse") {
                $want($name, "login", "community@login.expanse.sdsc.edu");
                $want($name, "workdir", "/community/work");
                $want($name, "env_script_lines", "module load community");
                // Its allocation is in its directives, which the template has none of.
                $want($name, "account", null);
                $want($name, "sbatch_directives", ["#SBATCH -A site-allocation"]);
                $charged($name, "site-allocation");
            } elseif ($name === "expanse-bigmem") {
                foreach (["login", "workdir"] as $key) { $want($name, $key, $entry[$key]); }
                $want($name, "env_script_lines", "module load community");
                // The memory directive of the template replaces that of the entry; the account line of the entry stays.
                $want($name, "account", null);
                $want($name, "sbatch_directives", ["#SBATCH --mem=500000M", "#SBATCH --account=site-allocation"]);
                $charged($name, "site-allocation");
            } elseif ($name === "anvil-bigmem") {
                foreach (["login", "workdir"] as $key) { $want($name, $key, $entry[$key]); }
                $want($name, "env_script_lines", "module load community");
                // A single directive string, beside the template directives: the template list, with the line of the entry.
                $want($name, "account", null);
                $want($name, "sbatch_directives", ["#SBATCH --mem-per-cpu=3000", "#SBATCH --account=site-string"]);
                $charged($name, "site-string");
            } elseif ($name === "anvil-gamc") {
                foreach (["login", "workdir"] as $key) { $want($name, $key, $entry[$key]); }
                $want($name, "env_script_lines", "module load community");
                // A single directive string, and no template directives: the string stays as it is.
                $want($name, "account", null);
                $want($name, "sbatch_directives", "#SBATCH -A site-string");
                $charged($name, "site-string");
            } elseif ($name === "bridges2") {
                foreach (["login", "workdir"] as $key) { $want($name, $key, $entry[$key]); }
                $want($name, "env_script_lines", "module load community");
                // A placeholder account beside the directive takes the account of the directive.
                $want($name, "account", "site-allocation");
                $want($name, "sbatch_directives", ["#SBATCH -A site-allocation"]);
                $charged($name, "site-allocation");
            } else {
                foreach (["login", "workdir"] as $key) { $want($name, $key, $entry[$key]); }
                $want($name, "env_script_lines", "module load community");
                $want($name, "account", "community-alloc");
                $charged($name, "community-alloc");
            }
        }
        if ($n !== 9) { $bad[] = "$n national entries converted, not 9"; }
        if ($cluster_details["us3iab-node0"]["env_script_lines"] !== "roles MPI") { $bad[] = "us3iab-node0 lost its env_script_lines"; }
        if ($bad) { echo implode("\n", $bad), "\n"; exit(1); }
        echo "With community values in the template, the converted entries kept their own login, account (one their directives charge included), work directory and modules, took the community ones only where they had none or a placeholder, and took the template partition and limits.\n";' "$config"
}
# Two local entries (a bigmem copy of the node) and no $default_local_cluster: with no
# --default-local-cluster, step 3 takes the one the template names, and says why; with a template that
# names neither, it asks, listing only the local entries (ultrascan-tickets#1418).
cat > two-local.php <<'PHP'
<?php
$cluster_details = [
    'node' => ['name'=>'node','queue'=>'batch','localhost'=>true,'active'=>true,
               'env_script_lines'=>'x', 'single_node'=>true, 'ppn'=>16, 'maxproc'=>16, 'ppbj'=>8],
    'node-bigmem' => ['name'=>'node','queue'=>'batch','localhost'=>true,'active'=>true,
               'env_script_lines'=>'x', 'single_node'=>true, 'ppn'=>16, 'maxproc'=>8, 'ppbj'=>8, 'mempercore'=>2000],
    'remote' => ['active'=>true,'queue'=>'normal','login'=>'us3@remote','status_script'=>'/s','env_script_lines'=>''],
];
$global_max_queue_time_hours = 0;
$global_max_run_time_hours = 0;
$single_tenant_deployment = true;
$global_site_admin_email = 'admin@example.test';
PHP
printf '<?php\n$default_local_cluster = %s;\n$cluster_details = [];\n' "'node'" > common/global_config.php.template
cp two-local.php "$config"
run --check --no-local-cluster
grep -qF "set \$default_local_cluster = 'node' (the template's choice among the local entries node, node-bigmem; --default-local-cluster picks another)" output \
    || { echo "the template's choice was not taken"; cat output; exit 1; }
grep -q 'input=0' output || { cat output; exit 1; }
run --apply --no-local-cluster
php -r 'require $argv[1]; exit($default_local_cluster === "node" ? 0 : 1);' "$config" || { echo "not set to node"; cat output; exit 1; }
for tpl in "'elsewhere'" "''"; do
    printf '<?php\n$default_local_cluster = %s;\n$cluster_details = [];\n' "$tpl" > common/global_config.php.template
    cp two-local.php "$config"
    run --check --no-local-cluster
    grep -qF "set \$default_local_cluster, the cluster a request naming 'localhost' goes to; every entry with 'localhost' => true stays local either way (pass --default-local-cluster; local entries: node, node-bigmem)" output \
        || { echo "template $tpl: no [input] naming the local entries"; cat output; exit 1; }
    grep -q 'input=1' output || { cat output; exit 1; }
done
rm common/global_config.php.template
cp two-local.php "$config"
run --check --no-local-cluster
grep -qF "(pass --default-local-cluster; local entries: node, node-bigmem)" output || { echo "no template: no [input]"; cat output; exit 1; }
# One local entry needs no template; the given cluster wins over the template's.
printf '<?php\n$default_local_cluster = %s;\n$cluster_details = [];\n' "'node'" > common/global_config.php.template
sed "/'node-bigmem' =>/,/'mempercore'=>2000\],/d" two-local.php > "$config"
run --check --no-local-cluster
grep -qF "set \$default_local_cluster = 'node'" output && ! grep -q "template's choice" output || { echo "one local entry"; cat output; exit 1; }
cp two-local.php "$config"
run --check
grep -qF "set \$default_local_cluster = 'node'" output && ! grep -q "picks another" output || { echo "the given cluster"; cat output; exit 1; }
rm common/global_config.php.template
# Both option names are read; an empty value is refused with the name given.
for option in --default-local-cluster --local-cluster; do
    php "$repo/uslims_upgrade.php" --check "$option" '' > output 2>&1 && { echo "$option '' was accepted"; exit 1; }
    grep -qF -- "$option needs a cluster name" output || { echo "$option was not read"; cat output; exit 1; }
done
# The proposal on its own.
php -r '
$src = file_get_contents($argv[1]);
preg_match("/^function default_local_cluster_proposal\\(.*?^}\\n/ms", $src, $m) || exit(2);
eval($m[0]);
$r = [];
foreach ([["x", ["a","b"], "a"], [null, ["a"], "b"], [null, ["a","b"], "b"], [null, ["a","b"], "c"], [null, ["a","b"], null], [null, [], "a"]] as $c) {
    $r[] = var_export(default_local_cluster_proposal($c[0], $c[1], $c[2], $why), true) . "/" . $why;
}
$want = ["\x27x\x27/--default-local-cluster", "\x27a\x27/the only local entry",
         "\x27b\x27/the template\x27s choice among the local entries a, b", "NULL/", "NULL/", "NULL/"];
if ($r !== $want) { echo implode(" | ", $r), "\n"; exit(1); }' "$repo/uslims_upgrade.php" || { echo "default_local_cluster_proposal()"; exit 1; }
echo 'Step 3 cluster settings regressions passed.'
