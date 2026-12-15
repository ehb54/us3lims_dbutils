#!/bin/bash
# An active cluster with no env_script_lines key is an open [input]: --check exits 3, not 1.
set -eu
repo=$(cd "$(dirname "$0")/.." && pwd)
php -r '
$src = file_get_contents($argv[1]) . file_get_contents($argv[2]);
foreach (["report", "report_input", "is_metascheduler_pool_entry", "clusters_without_env_script_lines",
          "report_clusters_without_env_script_lines", "upgrade_exit_code", "placeholder_value", "shell_word"] as $f) {
    if (!preg_match("/^function $f\\(.*?^}\\n/ms", $src, $m)) { fwrite(STDERR, "no function $f\n"); exit(1); }
    eval($m[0]);
}
$failures = $pending = $needs_input = 0;
function check($ok, $what) { echo ($ok ? "ok   " : "FAIL ") . "$what\n"; if (!$ok) { exit(1); } }

report_clusters_without_env_script_lines(["a" => ["active" => true, "env_script_lines" => ""],
                                          "b" => ["active" => false], "c" => ["active" => true, "env_script_lines" => "x"]], [], "/x/www");
check($needs_input === 0 && upgrade_exit_code(false, $failures, $needs_input, false) === 0,
      "an empty value, an inactive entry and a set value leave nothing open");

ob_start();
report_clusters_without_env_script_lines(["a" => ["active" => true, "env_script_lines" => ""],
                                          "node" => ["active" => true, "queue" => "batch"]], [], "/x/www");
$out = ob_get_clean();
check(strpos($out, "[input]") !== false && strpos($out, "node has no") !== false, "the missing key is reported as [input]");
check($failures === 0 && $needs_input === 1, "it is an input, not a failure");
check(upgrade_exit_code(false, $failures, $needs_input, false) === 3, "--check exits 3");
check(upgrade_exit_code(true, $failures, $needs_input, false) === 1, "--apply exits 1 until the key is set");

## The [input] names the uslims_clusters.php command, on the --www root of the upgrade: a copy of the template
## value when its entry has env_script_lines with no TODO, else the lines of the cluster itself (no single
## quotes in this php -r).
$c = ["node" => ["active" => true], "hpc" => ["active" => true], "site" => ["active" => true]];
$t = ["node" => ["env_script_lines" => "module purge\nmodule load ultrascan/mpi"],
      "hpc"  => ["env_script_lines" => "module purge\n## TODO: load the modules"]];
$m = clusters_without_env_script_lines($c, $t, "/x/www");
check(count($m) === 3 && strpos($m[0], "node has no \x27env_script_lines\x27: php ") === 0
      && strpos($m[0], "/uslims_clusters.php --wwwpath /x/www --edit node --set-from-template env_script_lines --apply copies the template\x27s") !== false,
      "a template value: the --set-from-template command, on the --www root");
check(strpos($m[0], "--set env_script_lines= if the cluster needs none") !== false, "and the command for none");
check(strpos($m[1], "--wwwpath /x/www --edit hpc --set \x27env_script_lines=<setup lines>\x27 --apply sets it, with the cluster\x27s") !== false,
      "a template TODO: the --set command, not a copy, on the --www root");
check(strpos($m[2], "--wwwpath /x/www --edit site --set \x27env_script_lines=<setup lines>\x27 --apply sets it") !== false,
      "no template entry: the --set command, on the --www root");
check(strpos(implode(" ", $m), "by hand") === false, "nothing is left to do by hand");

## Each command, as the shell reads it, is the words intended, for a root with a space and a quote in it.
$root = "/x/the site\x27s www";
$words = function ($m) {
    if (!preg_match("/: (php .*? --apply) /", $m, $cmd)) { return null; }
    return explode("\n", rtrim(shell_exec("set -- " . $cmd[1] . "; printf \x27%s\\n\x27 \"\$@\" 2>&1"), "\n"));
};
$m = clusters_without_env_script_lines($c, $t, $root);
$w = $words($m[0]);
check($w !== null && array_slice($w, 2) === ["--wwwpath", $root, "--edit", "node", "--set-from-template", "env_script_lines", "--apply"]
      && $w[0] === "php" && substr($w[1], -20) === "/uslims_clusters.php",
      "the template-copy command reads back as its words: " . json_encode($w));
$w = $words($m[1]);
check($w !== null && array_slice($w, 2) === ["--wwwpath", $root, "--edit", "hpc", "--set", "env_script_lines=<setup lines>", "--apply"],
      "the --set command reads back as its words: " . json_encode($w));
check(shell_word("a-b_1.c:d/e,f=g@h%i+j") === "a-b_1.c:d/e,f=g@h%i+j" && shell_word("a b") === "\x27a b\x27"
      && shell_word("") === "\x27\x27" && shell_word("~us3") === "\x27~us3\x27", "shell_word() quotes only what needs it");
' "$repo/uslims_upgrade.php" "$repo/utility.php"
