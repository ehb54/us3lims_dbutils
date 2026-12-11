#!/bin/bash
# An active cluster with no env_script_lines key is an open [input]: --check exits 3, not 1.
set -eu
repo=$(cd "$(dirname "$0")/.." && pwd)
php -r '
$src = file_get_contents($argv[1]);
foreach (["report", "report_input", "is_metascheduler_pool_entry", "clusters_without_env_script_lines",
          "report_clusters_without_env_script_lines", "upgrade_exit_code", "placeholder_value"] as $f) {
    if (!preg_match("/^function $f\\(.*?^}\\n/ms", $src, $m)) { fwrite(STDERR, "no function $f\n"); exit(1); }
    eval($m[0]);
}
$failures = $pending = $needs_input = 0;
function check($ok, $what) { echo ($ok ? "ok   " : "FAIL ") . "$what\n"; if (!$ok) { exit(1); } }

report_clusters_without_env_script_lines(["a" => ["active" => true, "env_script_lines" => ""],
                                          "b" => ["active" => false], "c" => ["active" => true, "env_script_lines" => "x"]]);
check($needs_input === 0 && upgrade_exit_code(false, $failures, $needs_input, false) === 0,
      "an empty value, an inactive entry and a set value leave nothing open");

ob_start();
report_clusters_without_env_script_lines(["a" => ["active" => true, "env_script_lines" => ""],
                                          "node" => ["active" => true, "queue" => "batch"]]);
$out = ob_get_clean();
check(strpos($out, "[input]") !== false && strpos($out, "node has no") !== false, "the missing key is reported as [input]");
check($failures === 0 && $needs_input === 1, "it is an input, not a failure");
check(upgrade_exit_code(false, $failures, $needs_input, false) === 3, "--check exits 3");
check(upgrade_exit_code(true, $failures, $needs_input, false) === 1, "--apply exits 1 until the key is set");

## The [input] names the uslims_clusters.php command: a copy of the template value when its entry has
## env_script_lines with no TODO, else the lines of the cluster itself (no single quotes in this php -r).
$c = ["node" => ["active" => true], "hpc" => ["active" => true], "site" => ["active" => true]];
$t = ["node" => ["env_script_lines" => "module purge\nmodule load ultrascan/mpi"],
      "hpc"  => ["env_script_lines" => "module purge\n## TODO: load the modules"]];
$m = clusters_without_env_script_lines($c, $t);
check(count($m) === 3 && strpos($m[0], "node has no \x27env_script_lines\x27: php ") === 0
      && strpos($m[0], "/uslims_clusters.php --edit node --set-from-template env_script_lines --apply copies the template\x27s") !== false,
      "a template value: the --set-from-template command");
check(strpos($m[0], "--set env_script_lines= if the cluster needs none") !== false, "and the command for none");
check(strpos($m[1], "--edit hpc --set \x27env_script_lines=<the cluster\x27s lines>\x27 --apply sets it") !== false,
      "a template TODO: the --set command, not a copy");
check(strpos($m[2], "--edit site --set \x27env_script_lines=<the cluster\x27s lines>\x27 --apply sets it") !== false,
      "no template entry: the --set command");
check(strpos(implode(" ", $m), "by hand") === false, "nothing is left to do by hand");
' "$repo/uslims_upgrade.php"
