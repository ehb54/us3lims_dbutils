#!/bin/bash
# Run by tests/run.sh inside a test container, as root: the modes write /etc/crontab, /etc/cron.d
# and us3's crontab. uslims_upgrade.php --cron-off and --cron-on (ultrascan-tickets#1416) turn the
# LIMS cron lines off for an upgrade and back on, so nobody edits a crontab by hand.
set -u
fixture=$(mktemp -d)
cp -R /repo/. "$fixture/utils" || exit 1
UP="$fixture/utils/uslims_upgrade.php"
id us3 >/dev/null 2>&1 || useradd -m us3
mkdir -p ~us3/lims/etc /etc/cron.d
# crontab -l -u us3 and crontab -u us3 FILE, kept in $fixture/crontab.us3; $fixture/crontab.broken makes -l fail
mkdir -p "$fixture/bin"
cat > "$fixture/bin/crontab" <<SH
#!/bin/sh
[ -f $fixture/crontab.broken ] && { echo "crontab: cannot open" >&2; exit 1; }
if [ "\$1" = "-l" ]; then [ -f $fixture/crontab.\$3 ] && { cat $fixture/crontab.\$3; exit 0; }; echo "no crontab for \$3" >&2; exit 1; fi
if [ "\$1" = "-u" ]; then cp "\$3" $fixture/crontab.\$2; exit 0; fi
exit 2
SH
chmod +x "$fixture/bin/crontab"
export PATH="$fixture/bin:$PATH"
web=$(id -un apache 2>/dev/null || echo root)

fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
run() { ( cd "$fixture/utils" && php "$UP" --web-user "$web" "$@" ) > "$fixture/out" 2>&1; echo $? > "$fixture/rc"; }
has()   { grep -qF -- "$1" "$fixture/out" && ok "$2" || { bad "$2"; echo "     wanted: $1"; sed 's/^/     got: /' "$fixture/out"; }; }
hasnt() { grep -qF -- "$1" "$fixture/out" && { bad "$2"; sed 's/^/     got: /' "$fixture/out"; } || ok "$2"; }
same()  { cmp -s "$1" "$2" && ok "$3" || { bad "$3"; diff "$2" "$1" | sed 's/^/     /'; }; }
rc()    { [ "$(cat "$fixture/rc")" = "$1" ] && ok "$2" || bad "$2 (exit $(cat "$fixture/rc"))"; }

# The pure parts
{ echo '<?php'; awk '/^function (gridctl_cron_line|lims_upgrade_cron_mark|lims_cron_line_live|crontab_lims_off|crontab_lims_on|live_lims_crontabs|backup_copy_name)\(/,/^}/' "$UP"; } > "$fixture/f.php"
r=$(cd "$fixture/utils" && php -r 'require "utility.php"; require $argv[1];
    $t = "MAILTO=root\n*/12 * * * * us3 php /b/cluster_status.php\n#*/20 * * * * us3 php /b/update_notice.php\n15 2 * * * root /b/other.sh\n0 1 * * * us3 /usr/bin/test -f /b/dispatch_heartbeat_check.php\n0 * * * * us3 php /b/gridctl.php\n";
    $off = crontab_lims_off($t, true, $o);
    $on = crontab_lims_on($off, true, $n, $r, $x);
    echo json_encode([$o, $off, $n, $r, $x, $on === str_replace("0 * * * * us3 php /b/gridctl.php", "#lims-upgrade#0 * * * * us3 php /b/gridctl.php", $t),
                      crontab_lims_off($off, true, $again), $again]);' "$fixture/f.php")
want='[["*\/12 * * * * us3 php \/b\/cluster_status.php","0 * * * * us3 php \/b\/gridctl.php"],"MAILTO=root\n#lims-upgrade#*\/12 * * * * us3 php \/b\/cluster_status.php\n#*\/20 * * * * us3 php \/b\/update_notice.php\n15 2 * * * root \/b\/other.sh\n0 1 * * * us3 \/usr\/bin\/test -f \/b\/dispatch_heartbeat_check.php\n#lims-upgrade#0 * * * * us3 php \/b\/gridctl.php\n",["*\/12 * * * * us3 php \/b\/cluster_status.php"],["0 * * * * us3 php \/b\/gridctl.php"],["#*\/20 * * * * us3 php \/b\/update_notice.php"],true,"MAILTO=root\n#lims-upgrade#*\/12 * * * * us3 php \/b\/cluster_status.php\n#*\/20 * * * * us3 php \/b\/update_notice.php\n15 2 * * * root \/b\/other.sh\n0 1 * * * us3 \/usr\/bin\/test -f \/b\/dispatch_heartbeat_check.php\n#lims-upgrade#0 * * * * us3 php \/b\/gridctl.php\n",[]]'
[ "$r" = "$want" ] && ok "crontab_lims_off() marks only lines that run a LIMS program (not test -f on one) and is idempotent; crontab_lims_on() unmarks all but a retired gridctl line and lists a LIMS line commented out without the mark" \
    || { bad "pure functions"; echo "     got:    $r"; echo "     wanted: $want"; }

# A host as the roles leave it: LIMS lines in /etc/crontab, a job line in /etc/cron.d, others in us3's crontab,
# a line off on purpose, an unrelated line, and a leftover retired controller
cat > /etc/crontab <<'TAB'
SHELL=/bin/bash
MAILTO="root"
#Ansible: cluster_status cronjob
*/12 * * * * us3 /usr/bin/cronic php /home/us3/lims/bin/cluster_status.php
#Ansible: dispatch heartbeat cronjob
*/5 * * * * us3 /usr/bin/php /home/us3/lims/bin/dispatch_heartbeat_check.php >/dev/null 2>&1
# update_notice off on purpose
#*/20 * * * * us3 /usr/bin/cronic php /home/us3/lims/bin/update_notice.php
30 1 * * * root /usr/local/sbin/unrelated.sh
# nightly inventory: only checks that the file is there
0 1 * * * us3 /usr/bin/test -f /home/us3/lims/bin/dispatch_heartbeat_check.php
# nightly lint: only checks the syntax
0 2 * * * us3 php -l /home/us3/lims/bin/dispatch_heartbeat_check.php
# a monitor started through the shell's exec
*/5 * * * * us3 exec /usr/bin/php /home/us3/lims/bin/jobmonitor.php
TAB
# A file in /etc/cron.d named like /etc/crontab, with its own LIMS line: its backup must not take /etc/crontab's place
printf '*/20 * * * * us3 /usr/bin/cronic php /home/us3/lims/bin/update_notice.php\n' > /etc/cron.d/crontab
printf '0 3 * * * root php /home/us3/lims/database/utils/uslims_daily_backup.php\n' > /etc/cron.d/lims-backup
ln -sf /etc/cron.d/lims-backup /etc/cron.d/lims-backup-link
printf '*/12 * * * * cd /home/us3/lims/bin; cronic /usr/bin/php /home/us3/lims/bin/update_notice.php\n15 2 * * * /home/us3/lims/bin/save-jobstats.sh\n0 * * * * php /home/us3/lims/bin/gridctl.php\n' > "$fixture/crontab.us3"
cp /etc/crontab "$fixture/etc.orig"; cp /etc/cron.d/lims-backup "$fixture/crond.orig"; cp /etc/cron.d/crontab "$fixture/crond-crontab.orig"; cp "$fixture/crontab.us3" "$fixture/us3.orig"
INV="0 1 * * * us3 /usr/bin/test -f /home/us3/lims/bin/dispatch_heartbeat_check.php"
LINT="0 2 * * * us3 php -l /home/us3/lims/bin/dispatch_heartbeat_check.php"
EXEC="*/5 * * * * us3 exec /usr/bin/php /home/us3/lims/bin/jobmonitor.php"
# While live, the exec'd monitor blocks step 1's idle check; the inventory and lint lines don't (review on #75)
{ echo '<?php'; awk '/^function (lims_cron_line_live|live_lims_crontabs)\(/,/^}/' "$UP"; } > "$fixture/g.php"
r=$(cd "$fixture/utils" && php -r 'require "utility.php"; require $argv[1]; $l = live_lims_crontabs(); echo json_encode($l["/etc/crontab"] ?? []);' "$fixture/g.php")
case "$r" in *jobmonitor.php*) ok "the exec'd monitor blocks step 1 while live";; *) bad "step 1 misses the exec'd monitor: $r";; esac
case "$r" in *test\ -f*|*php\ -l*) bad "step 1 counts the inventory or lint line: $r";; *) ok "... and the inventory and lint lines don't";; esac

echo "== --cron-off"
run --cron-off
rc 0 "a dry run exits 0"
has "[todo ] /etc/crontab: turn off: */12 * * * * us3 /usr/bin/cronic php /home/us3/lims/bin/cluster_status.php" "a dry run lists each live line"
has "[todo ] us3's crontab: turn off: 0 * * * * php /home/us3/lims/bin/gridctl.php" "... in us3's crontab too"
has "Dry run: nothing was changed. 8 line(s) would be turned off; rerun with --apply." "... eight lines, nothing changed"
hasnt "turn off: $INV" "... not the inventory line, which only checks the file"
hasnt "turn off: $LINT" "... nor the lint line, which only checks the syntax"
has "turn off: $EXEC" "... and the exec'd monitor among them"
n=$(grep -c 'uslims_daily_backup' "$fixture/out"); [ "$n" = 1 ] && ok "a symlink in /etc/cron.d is read once" || bad "symlinked cron.d file listed $n times"
hasnt "0. Stack code" "no other step runs"
same /etc/crontab "$fixture/etc.orig" "a dry run leaves /etc/crontab alone"
same "$fixture/crontab.us3" "$fixture/us3.orig" "... and us3's crontab"
[ -z "$(ls -A ~us3/lims/etc)" ] && ok "... and creates no backup directory" || bad "a dry run created $(ls ~us3/lims/etc)"

run --cron-off --apply
rc 0 "--cron-off --apply exits 0"
has "[done ] /etc/crontab: turned off: */5 * * * * us3 /usr/bin/php /home/us3/lims/bin/dispatch_heartbeat_check.php >/dev/null 2>&1" "--apply turns each line off and says so"
has "4 crontab(s) changed." "four crontabs changed"
sed -e 's|^\*/12 \* \* \* \* us3 /usr/bin/cronic|#lims-upgrade#&|' -e 's|^\*/5 \* \* \* \* us3 /usr/bin/php|#lims-upgrade#&|' -e 's|^\*/5 \* \* \* \* us3 exec|#lims-upgrade#&|' "$fixture/etc.orig" > "$fixture/etc.want"
same /etc/crontab "$fixture/etc.want" "/etc/crontab: only the two live LIMS lines marked; the line off on purpose, the unrelated line and the inventory line as they were"
grep -qxF "$INV" /etc/crontab && ok "... the inventory line still runs through the upgrade" || bad "the inventory line was turned off"
grep -qxF "$LINT" /etc/crontab && ok "... the lint line too" || bad "the lint line was turned off"
grep -qxF "#lims-upgrade#$EXEC" /etc/crontab && ok "... and the exec'd monitor is marked off" || bad "the exec'd monitor was left live"
r=$(cd "$fixture/utils" && php -r 'require "utility.php"; require $argv[1]; echo json_encode(live_lims_crontabs());' "$fixture/f.php")
[ "$r" = "[]" ] && ok "step 1's idle check sees no live LIMS line after --cron-off, the inventory line included" || bad "step 1 still sees live lines: $r"
[ "$(cat /etc/cron.d/lims-backup)" = "#lims-upgrade#0 3 * * * root php /home/us3/lims/database/utils/uslims_daily_backup.php" ] && ok "/etc/cron.d: the backup line marked, through the file and not twice through its link" || { bad "/etc/cron.d/lims-backup:"; cat /etc/cron.d/lims-backup; }
[ -L /etc/cron.d/lims-backup-link ] && ok "... the link is still a link" || bad "the cron.d link was replaced by a file"
sed 's/^/#lims-upgrade#/' "$fixture/us3.orig" > "$fixture/us3.want"
same "$fixture/crontab.us3" "$fixture/us3.want" "us3's crontab: every LIMS line marked"
b=$(ls -d ~us3/lims/etc/uslims_upgrade-backup-* | head -1)
same "$b/crontab" "$fixture/etc.orig" "the original /etc/crontab is in the backup directory, byte for byte"
same "$b/cron.d_crontab" "$fixture/crond-crontab.orig" "... and /etc/cron.d/crontab's under its own name, cron.d_crontab, byte for byte"
cp "$b/crontab" "$fixture/restore.etc"; cp "$b/cron.d_crontab" "$fixture/restore.crond"
cmp -s "$fixture/restore.etc" "$fixture/etc.orig" && cmp -s "$fixture/restore.crond" "$fixture/crond-crontab.orig" && ok "... so both originals restore as the README's table says" || bad "the two originals don't both restore"
same "$b/us3.crontab" "$fixture/us3.orig" "... and us3's crontab"
ls "$b"/report-*.log >/dev/null 2>&1 && ok "... with the run's report" || bad "no report file"

run --cron-off --apply
has "[ok   ] no LIMS cron line is live" "a second --cron-off finds nothing to do"
has "0 crontab(s) changed." "... and changes nothing"

echo "== --cron-on"
run --cron-on
has "[todo ] /etc/crontab: turn on: */12 * * * * us3 /usr/bin/cronic php /home/us3/lims/bin/cluster_status.php" "a dry run lists each marked line"
has "[note ] us3's crontab: left off, retired (per-job monitors handle jobs): 0 * * * * php /home/us3/lims/bin/gridctl.php" "... and the retired controller it leaves off"
has "[note ] /etc/crontab: left as it is, commented out without #lims-upgrade#, so it may be off on purpose: #*/20 * * * * us3 /usr/bin/cronic php /home/us3/lims/bin/update_notice.php" "... and the line off on purpose"
same /etc/crontab "$fixture/etc.want" "a dry run changes nothing"

# The heartbeat line uslims_upgrade.php's step 6 adds is marked the same way and comes back on with the others
echo "#lims-upgrade#*/5 * * * * us3 /usr/bin/php /home/us3/lims/bin/gridctl/dispatch_heartbeat_check.php >/dev/null 2>&1" >> /etc/crontab
run --cron-on --apply
rc 0 "--cron-on --apply exits 0"
has "[done ] /etc/crontab: turned on: */5 * * * * us3 /usr/bin/php /home/us3/lims/bin/gridctl/dispatch_heartbeat_check.php >/dev/null 2>&1" "the heartbeat line step 6 added comes back on"
{ cat "$fixture/etc.orig"; echo "*/5 * * * * us3 /usr/bin/php /home/us3/lims/bin/gridctl/dispatch_heartbeat_check.php >/dev/null 2>&1"; } > "$fixture/etc.back"
same /etc/crontab "$fixture/etc.back" "/etc/crontab is as before --cron-off, plus the heartbeat line"
same /etc/cron.d/lims-backup "$fixture/crond.orig" "/etc/cron.d is as before"
same /etc/cron.d/crontab "$fixture/crond-crontab.orig" "... /etc/cron.d/crontab too"
grep -qxF "$INV" /etc/crontab && ok "... and the inventory line is still as it was" || bad "the inventory line changed after --cron-on"
grep -qxF "$LINT" /etc/crontab && ok "... the lint line too" || bad "the lint line changed after --cron-on"
grep -qxF "$EXEC" /etc/crontab && ok "... and the exec'd monitor is back on" || bad "the exec'd monitor wasn't restored"
grep -v gridctl.php "$fixture/us3.orig" > "$fixture/us3.back"; echo "#lims-upgrade#0 * * * * php /home/us3/lims/bin/gridctl.php" >> "$fixture/us3.back"
same "$fixture/crontab.us3" "$fixture/us3.back" "us3's crontab is as before, but the retired controller stays off"
run --cron-on --apply
has "[ok   ] no LIMS cron line is off for an upgrade (#lims-upgrade#)" "a second --cron-on finds nothing to do"

echo "== refusals and failures"
run --cron-off --cron-on
has "--cron-off and --cron-on cannot be combined" "--cron-off with --cron-on is refused"
run --cron-on --status
has "--status cannot be combined with --cron-on" "--status with a cron mode is refused"
touch "$fixture/crontab.broken"
cp /etc/crontab "$fixture/before.broken"
run --cron-off --apply
rc 1 "an unreadable us3 crontab exits 1"
has "[FAIL ] could not read the us3 crontab, so it was left as it is" "... and says so"
has "[done ] /etc/crontab: turned off:" "... the other crontabs are still turned off"
rm "$fixture/crontab.broken"

[ $fail = 0 ] && echo "upgrade cron modes: all passed" || echo "upgrade cron modes: FAILURES"
exit $fail
