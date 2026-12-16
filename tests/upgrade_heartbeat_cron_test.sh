#!/bin/bash
# Run by tests/run.sh inside a test container, as root: step 6 writes /etc/crontab.
# uslims_upgrade.php step 6 adds gridctl's dispatch heartbeat check to /etc/crontab, commented out
# with #lims-upgrade# like the other LIMS lines while the host is idle, when no cron line names it
# (ultrascan-tickets#1415). Runs step 6 alone, as upgrade_cluster_settings_test.sh runs step 3.
set -u
repo=/repo
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
cd "$fixture"
mkdir backups bin gridctl
cp "$repo"/{utility,migrations}.php .
awk '
    /^step\( "6\. Crontabs/ { print "fixture_step_six:" }
    /^step\( "7\. Apache/ { print "echo \"STEP 6 FINISHED pending=$pending changes=$changes failures=$failures\\n\"; return;" }
    { print }
    /^require_once __DIR__ .*migrations.php/ { print "require __DIR__ . \"/setup.php\"; goto fixture_step_six;" }
' "$repo/uslims_upgrade.php" > driver.php
cat > setup.php <<'PHP'
<?php
$us3bin = __DIR__;
$gridctl_dir = __DIR__ . '/gridctl';
$util_backup_dir = __DIR__ . '/backups';
$apply = in_array('--apply', $argv, true);
$assume_yes = true;
$failures = $pending = $needs_input = $changes = 0;
PHP
# crontab -l -u us3: from $fixture/us3.crontab, "no crontab" when absent, unreadable when $fixture/us3.broken exists
cat > bin/crontab <<SH
#!/bin/sh
[ -f $fixture/us3.broken ] && { echo "crontab: permission denied" >&2; exit 1; }
[ -f $fixture/us3.crontab ] && { cat $fixture/us3.crontab; exit 0; }
echo "no crontab for us3" >&2; exit 1
SH
chmod +x bin/crontab
export PATH="$fixture/bin:$PATH"
H=$fixture/gridctl/dispatch_heartbeat_check.php
LINE="*/5 * * * * us3 /usr/bin/php $H >/dev/null 2>&1"
mkdir -p /etc/cron.d

fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
run() {
    rm -rf backups; mkdir backups
    php driver.php "$@" > output 2>&1
    grep -q 'STEP 6 FINISHED' output && ! grep -Eq 'PHP (Warning|Fatal|Notice|Deprecated)' output || { echo "     step 6 did not finish:"; sed 's/^/     /' output; }
}
has()  { grep -qF -- "$1" output && ok "$2" || { bad "$2"; echo "     wanted: $1"; sed 's/^/     got: /' output; }; }
hasnt() { grep -qF -- "$1" output && { bad "$2"; sed 's/^/     got: /' output; } || ok "$2"; }

# The pure parts
{ echo '<?php'; awk '/^function (lims_upgrade_cron_mark|heartbeat_cron_line|heartbeat_cron_comment|crontab_with_heartbeat|crontab_heartbeat_commented|cron_places_running)\(/,/^}/' "$repo/uslims_upgrade.php"; } > f.php
H0=/home/us3/lims/bin/dispatch_heartbeat_check.php
r=$(cd "$repo" && php -r 'require "utility.php"; require $argv[1];
    echo json_encode([crontab_with_heartbeat("SHELL=/bin/bash\n# keep\n\n", "/h/d.php"), crontab_with_heartbeat("", "/h/d.php"),
                      crontab_with_heartbeat("x", "/h/d.php"),
                      cron_places_running(["us3" => "", "/etc/crontab" => "#lims-upgrade#*/5 * * * * us3 php /h/dispatch_heartbeat_check.php\n",
                                           "/etc/cron.d/a" => "*/5 * * * * root /usr/bin/php /h/dispatch_heartbeat_check.php\n",
                                           "/etc/cron.d/inv" => "0 1 * * * us3 /usr/bin/test -f /h/dispatch_heartbeat_check.php\n"], "dispatch_heartbeat_check.php")]);' "$fixture/f.php")
# The comment line above the heartbeat line (ultrascan-tickets#1449)
C='# LIMS dispatch heartbeat check (uslims_upgrade.php): every 5 minutes, alerts the site administrator when the dispatch worker has stopped'
want='["SHELL=\/bin\/bash\n# keep\n'"$C"'\n#lims-upgrade#*\/5 * * * * us3 \/usr\/bin\/php \/h\/d.php >\/dev\/null 2>&1\n","'"$C"'\n#lims-upgrade#*\/5 * * * * us3 \/usr\/bin\/php \/h\/d.php >\/dev\/null 2>&1\n","x\n'"$C"'\n#lims-upgrade#*\/5 * * * * us3 \/usr\/bin\/php \/h\/d.php >\/dev\/null 2>&1\n",["\/etc\/crontab","\/etc\/cron.d\/a"]]'
[ "$r" = "$want" ] \
    && ok "crontab_with_heartbeat() appends its comment line and the marked line after the text, ending in one newline; cron_places_running() counts a commented-out run and not test -f" \
    || { bad "pure functions"; echo "     got:    $r"; echo "     wanted: $want"; }

# lims_cron_line_program(): what a line runs, through the wrappers LIMS crontabs use
r=$(cd "$repo" && php -r 'require "utility.php";
    $cases = [
        ["*/5 * * * * us3 /usr/bin/php $argv[1] >/dev/null 2>&1", true, false],
        ["*/12 * * * * us3 /usr/bin/cronic php /home/us3/lims/bin/cluster_status.php", true, false],
        ["*/5 * * * *   cd /home/us3/lims/bin; /usr/bin/php $argv[1] >/dev/null 2>&1", false, false],
        ["*/12 * * * *  cd /home/us3/lims/bin; cronic /usr/bin/php /home/us3/lims/bin/update_notice.php", false, false],
        ["15 2 * * * /home/us3/lims/bin/save-jobstats.sh", false, false],
        ["@reboot us3 cd /home/us3/lims/bin && php listen.php", true, false],
        ["0 3 * * * root nice -n 10 timeout 2h env X=1 php -d memory_limit=1G /u/uslims_daily_backup.php", true, false],
        ["0 1 * * * us3 /usr/bin/test -f $argv[1]", true, false],
        ["0 1 * * * us3 ls -l $argv[1] | mail root", true, false],
        ["#*/5 * * * * us3 /usr/bin/php $argv[1]", true, false],
        ["#*/5 * * * * us3 /usr/bin/php $argv[1]", true, true],
        ["#lims-upgrade#*/5 * * * * us3 /usr/bin/php $argv[1]", true, true],
        ["# the dispatch worker heartbeat check, see $argv[1]", true, true],
        ["MAILTO=root", true, false],
        ["@reboot root sudo -u us3 php /x/listen.php", true, false],
        ["@reboot root su - us3 -c \"cd /x; php listen.php\"", true, false],
        ["*/5 * * * * us3 flock -n /tmp/l /usr/bin/php $argv[1]", true, false],
        ["*/5 * * * * us3 /bin/sh -c \"php /x/cluster_status.php\"", true, false],
        ["*/5 * * * * root runuser -u us3 -- php /x/cluster_status.php", true, false],
        ["0 1 * * * us3 grep -q x /x/cluster_status.php && echo ok", true, false],
        ["0 1 * * * us3 php -l $argv[1]", true, false],
        ["0 1 * * * us3 /usr/bin/php -d x=1 --syntax-check $argv[1]", true, false],
        ["15 2 * * * us3 bash -n /x/save-jobstats.sh", true, false],
        ["*/5 * * * * us3 exec /usr/bin/php /x/jobmonitor.php", true, false],
        ["*/5 * * * * us3 command php /x/jobmonitor.php", true, false],
        ["*/5 * * * * us3 /usr/bin/php $argv[1] -l", true, false],
    ];
    $out = [];
    foreach ($cases as $c) { $p = lims_cron_line_program($c[0], $c[1], $a, $c[2]); $out[] = $p === "" ? "-" : $p . ($a !== "" ? "@$a" : ""); }
    echo implode(" ", $out);' "$H0")
want="dispatch_heartbeat_check.php@us3 cluster_status.php@us3 dispatch_heartbeat_check.php update_notice.php save-jobstats.sh listen.php@us3 uslims_daily_backup.php@root - - - dispatch_heartbeat_check.php@us3 dispatch_heartbeat_check.php@us3 - - listen.php@root listen.php@root dispatch_heartbeat_check.php@us3 cluster_status.php@us3 cluster_status.php@root - - - - jobmonitor.php@us3 jobmonitor.php@us3 dispatch_heartbeat_check.php@us3"
[ "$r" = "$want" ] \
    && ok "lims_cron_line_program() sees through cd, exec, command, cronic, nice, timeout, env, flock, sudo, su, runuser, sh -c and php options; test -f, ls, grep, php -l/--syntax-check, bash -n and prose run nothing; a commented line counts only when asked" \
    || { bad "lims_cron_line_program()"; echo "     got:    $r"; echo "     wanted: $want"; }

# No heartbeat script (a gridctl before 4.3.0): nothing about it
printf 'SHELL=/bin/bash\n#lims-upgrade#*/12 * * * * us3 /usr/bin/cronic php /home/us3/lims/bin/cluster_status.php\n' > /etc/crontab
cp /etc/crontab crontab.orig
run --apply
hasnt "dispatch heartbeat" "no heartbeat script: step 6 says nothing about it"
cmp -s /etc/crontab crontab.orig && ok "... and leaves /etc/crontab alone" || bad "/etc/crontab changed without the script"

echo '<?php' > "$H"
# --check: listed as a change, nothing written
run --check
has "[todo ] /etc/crontab: add the dispatch heartbeat check" "--check lists the addition as a change"
has "/etc/crontab: add the dispatch heartbeat check ($LINE), commented out with #lims-upgrade# like the other LIMS lines while the host is idle" "... naming the line and how it goes in"
has "pending=1" "... counted as pending"
cmp -s /etc/crontab crontab.orig && ok "--check writes nothing" || bad "--check wrote /etc/crontab"

# --apply: added at the end, commented out, every other line kept, the original backed up
run --apply
has "/etc/crontab: dispatch heartbeat check added, commented out with #lims-upgrade#; it comes back on with the other LIMS lines" "--apply adds it"
has "changes=1" "... as one change"
{ cat crontab.orig; echo "$C"; echo "#lims-upgrade#$LINE"; } > crontab.want
cmp -s /etc/crontab crontab.want && ok "... at the end of /etc/crontab, below a comment line saying what it does, the other lines unchanged" || { bad "/etc/crontab after --apply:"; cat /etc/crontab; }
cmp -s backups/crontab crontab.orig && ok "... the original backed up" || bad "no backup of the original /etc/crontab"
# The roles' printed restore turns it on, in the line the roles' own cron task writes
sed -E '/gridctl(_pro|_dev)?[.]php/!s/^#lims-upgrade#//' /etc/crontab | grep -qxF "$LINE" && ok "the roles' restore sed turns it on as the roles write it" || bad "restore did not give the roles' line"

# A rerun: it is there now, commented out, so it is left alone
cp /etc/crontab crontab.added
run --apply
has "[ok   ] a cron line runs the dispatch heartbeat check (/etc/crontab)" "a rerun finds it"
cmp -s /etc/crontab crontab.added && ok "... and adds no second line" || bad "rerun changed /etc/crontab"

# A line that only checks the file exists runs nothing: the check is still added, once
cp crontab.orig /etc/crontab
printf '0 1 * * * us3 /usr/bin/test -f %s\n' "$H" > /etc/cron.d/inventory
run --apply
has "/etc/crontab: dispatch heartbeat check added" "an inventory line (test -f on the script) doesn't count: the check is added"
[ "$(grep -cxF "#lims-upgrade#$LINE" /etc/crontab)" = 1 ] && ok "... exactly one marked entry" || { bad "marked entries:"; grep -n heartbeat /etc/crontab; }
[ "$(cat /etc/cron.d/inventory)" = "0 1 * * * us3 /usr/bin/test -f $H" ] && ok "... and the inventory line is left as it is" || bad "the inventory line changed"
run --apply
[ "$(grep -cxF "#lims-upgrade#$LINE" /etc/crontab)" = 1 ] && ok "... and a rerun adds no second one" || bad "a rerun added another"
rm /etc/cron.d/inventory
# A lint job (php -l on the script) checks syntax only and runs nothing: the check is still added, once (review on #74)
cp crontab.orig /etc/crontab
printf '0 1 * * * us3 php -l %s\n' "$H" > /etc/cron.d/lint
run --apply
has "/etc/crontab: dispatch heartbeat check added" "a lint job (php -l on the script) doesn't count: the check is added"
[ "$(grep -cxF "#lims-upgrade#$LINE" /etc/crontab)" = 1 ] && ok "... exactly one marked entry" || { bad "marked entries:"; grep -n heartbeat /etc/crontab; }
[ "$(cat /etc/cron.d/lint)" = "0 1 * * * us3 php -l $H" ] && ok "... alongside the lint job, left as it is" || bad "the lint job changed"
rm /etc/cron.d/lint

# A line elsewhere, live or commented out (possibly off on purpose): left alone
cp crontab.orig /etc/crontab
printf '# off on purpose\n#*/5 * * * * us3 /usr/bin/php %s\n' "$H" > /etc/cron.d/lims
run --apply
has "a cron line runs the dispatch heartbeat check (/etc/cron.d/lims)" "a commented-out line in /etc/cron.d counts"
cmp -s /etc/crontab crontab.orig && ok "... and /etc/crontab is left alone" || bad "/etc/crontab changed with a line in /etc/cron.d"
rm /etc/cron.d/lims
# gridctl's crontab_us3.txt line
printf '*/5 * * * *   cd /home/us3/lims/bin; /usr/bin/php /home/us3/lims/bin/dispatch_heartbeat_check.php >/dev/null 2>&1\n' > us3.crontab
run --apply
has "a cron line runs the dispatch heartbeat check (us3 crontab)" "gridctl's crontab_us3.txt line in us3's crontab counts"
cmp -s /etc/crontab crontab.orig && ok "... and /etc/crontab is left alone" || bad "/etc/crontab changed with a line in us3's crontab"
rm us3.crontab

# us3's crontab unreadable: not added, and said so
touch us3.broken
run --apply
has "[note ] the dispatch heartbeat check was not added: the us3 crontab could not be read, and a line there may run it" "an unreadable us3 crontab: not added, with a note"
cmp -s /etc/crontab crontab.orig && ok "... and /etc/crontab is left alone" || bad "/etc/crontab changed with us3's crontab unreadable"
rm us3.broken

# No /etc/crontab at all: created with the line
rm -f /etc/crontab
run --apply
[ "$(cat /etc/crontab)" = "$C"$'\n'"#lims-upgrade#$LINE" ] && ok "no /etc/crontab: created holding the comment and the line" || { bad "/etc/crontab created as:"; cat /etc/crontab; }
grep -qxF /etc/crontab backups/created.txt && ok "... and listed in created.txt" || bad "created /etc/crontab not in created.txt"

# A heartbeat line an earlier run added without its comment (ultrascan-tickets#1449): the tool adds the comment above it
r=$(cd "$repo" && php -r 'require "utility.php"; require $argv[1]; $l = heartbeat_cron_line("/h/d.php"); $m = lims_upgrade_cron_mark(); $c = heartbeat_cron_comment();
    $cases = [ "a\n$m$l\n", "a\n$l\n", "$m$l", "#Ansible: dispatch heartbeat\n$l\n", "$c\n$m$l\n",
               "$m*/12 * * * * us3 /usr/bin/cronic php /x/cluster_status.php\n$m$l\n", "a\n*/5 * * * * us3 /usr/bin/php /h/other.php\n" ];
    $out = [];
    foreach ($cases as $t) {
        $new = crontab_heartbeat_commented($t, "/h/d.php", $n);
        $above = strpos($new, "$c\n$m$l") !== false || strpos($new, "$c\n$l") !== false;
        $out[] = $n . ":" . ($n ? ($above && str_replace("$c\n", "", $new) === $t ? "y" : "n") : ($new === $t ? "same" : "changed"));
    }
    echo implode(" ", $out);' "$fixture/f.php")
want="1:y 1:y 1:y 0:same 0:same 1:y 0:same"
[ "$r" = "$want" ] && ok "crontab_heartbeat_commented() adds the comment above an earlier run's line, marked or not, and leaves one under any comment (the roles' #Ansible: line too) alone" \
    || { bad "crontab_heartbeat_commented()"; echo "     got:    $r"; echo "     wanted: $want"; }
r=$(cd "$repo" && php -r 'require "utility.php"; require $argv[1]; echo json_encode(crontab_heartbeat_commented("SHELL=/bin/bash\n#lims-upgrade#*/12 * * * * us3 php /x/cluster_status.php\n#lims-upgrade#" . heartbeat_cron_line("/h/d.php") . "\n", "/h/d.php"));' "$fixture/f.php")
want='"SHELL=\/bin\/bash\n#lims-upgrade#*\/12 * * * * us3 php \/x\/cluster_status.php\n'"$C"'\n#lims-upgrade#*\/5 * * * * us3 \/usr\/bin\/php \/h\/d.php >\/dev\/null 2>&1\n"'
[ "$r" = "$want" ] && ok "... right above the heartbeat line, every other line kept" || { bad "comment placement"; echo "     got:    $r"; echo "     wanted: $want"; }
{ cat crontab.orig; echo "#lims-upgrade#$LINE"; } > /etc/crontab
cp /etc/crontab crontab.uncommented
run --check
has "[todo ] /etc/crontab: add a comment line above the dispatch heartbeat check (\"$C\")" "--check lists the comment line for an earlier run's heartbeat line"
cmp -s /etc/crontab crontab.uncommented && ok "... and writes nothing" || bad "--check wrote /etc/crontab"
run --apply
{ cat crontab.orig; echo "$C"; echo "#lims-upgrade#$LINE"; } > crontab.want
cmp -s /etc/crontab crontab.want && ok "--apply adds it above the line, every other line kept" || { bad "/etc/crontab after adding the comment:"; cat /etc/crontab; }
cmp -s backups/crontab crontab.uncommented && ok "... the original backed up" || bad "no backup before adding the comment"
has "changes=1" "... as one change"
run --apply
cmp -s /etc/crontab crontab.want && has "[ok   ] a cron line runs the dispatch heartbeat check (/etc/crontab)" "a rerun leaves it as it is" || bad "a rerun changed /etc/crontab"
# The roles' line, under its own #Ansible: comment, is left as the roles keep it
printf '#Ansible: dispatch heartbeat\n%s\n' "$LINE" > /etc/crontab
cp /etc/crontab crontab.roles
run --apply
cmp -s /etc/crontab crontab.roles && ok "a heartbeat line under the roles' #Ansible: comment is left alone" || { bad "the roles' line changed:"; cat /etc/crontab; }

[ $fail = 0 ] && echo "upgrade heartbeat cron: all passed" || echo "upgrade heartbeat cron: FAILURES"
exit $fail
