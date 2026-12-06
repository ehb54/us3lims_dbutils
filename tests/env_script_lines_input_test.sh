#!/bin/bash
# An active cluster with no env_script_lines key is an open [input]: --check exits 3, not 1.
set -eu
repo=$(cd "$(dirname "$0")/.." && pwd)
php -r '
$src = file_get_contents($argv[1]);
foreach (["report", "report_input", "is_metascheduler_pool_entry", "clusters_without_env_script_lines",
          "report_clusters_without_env_script_lines", "upgrade_exit_code"] as $f) {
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
' "$repo/uslims_upgrade.php"
