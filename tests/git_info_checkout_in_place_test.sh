#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1449). uslims_git_info.php
# --checkout-in-place makes an untracked copy of webinfo (copied into place years ago, no .git) a checkout of its
# release branch where it stands, keeping config.php and the instance directories under it. root's git reads the
# repository's GitHub URL as a local fixture origin (url.<origin>.insteadOf), so nothing is fetched from the network.
# Review 86-1: a path standing where the branch needs the other kind refuses it; 86-2: an untracked file keeps its own
# owner and mode; 86-3: an instance directory is known from the database inventory, as step 0's remedy needs.
set -u
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
work=$(mktemp -d)
chmod 755 "$work"
trap 'rm -rf "$work"' EXIT
useradd -m us3 2>/dev/null
groupadd apache 2>/dev/null
mkdir -p /home/us3/lims/etc && chown -R us3: /home/us3/lims
git config --global user.email test@example.org; git config --global user.name test

# An origin for webinfo: an old release (the copy's) and the release branch, which changes index.php and adds
# csp-report.php and js/app.js (a new directory)
git init -q --bare "$work/webinfo.git"
git clone -q "$work/webinfo.git" "$work/seed" 2>/dev/null
( cd "$work/seed" && git checkout -q -b main && echo 4.2.0 > VERSION && echo '<?php // old index' > index.php \
  && echo '<?php // header' > header.php && printf 'config.php\nuslims3_*/\n' > .gitignore && git add . && git commit -qm old \
  && git tag old && echo 4.3.0 > VERSION && echo '<?php // new index' > index.php && echo '<?php // csp' > csp-report.php \
  && mkdir js && echo 'app' > js/app.js && git add . && git commit -qm release && git push -q origin main old ) || { echo "setup failed"; exit 2; }
# Each fixture rewrite is set from a fixture repository (git -C) and checked (review 86-7): a failed one would send the
# tool to GitHub, and a test run from a linked worktree has a .git file naming a directory outside the container
git -C "$work/seed" config --global url."$work/webinfo.git".insteadOf https://github.com/ehb54/us3lims_webinfo.git || { echo "setup failed: root's webinfo rewrite"; exit 2; }
# us3 reads it so too, and trusts root's fixture origin (newer git refuses a local fetch from another owner's repository)
U3="runuser -u us3 -- env HOME=/home/us3"
$U3 git config --global url."$work/webinfo.git".insteadOf https://github.com/ehb54/us3lims_webinfo.git || { echo "setup failed: us3's webinfo rewrite"; exit 2; }
$U3 git config --global --add safe.directory "$work/webinfo.git" || { echo "setup failed: us3's safe.directory"; exit 2; }
NEW=$(git -C "$work/seed" rev-parse --short HEAD)

# The web root: webinfo's old files copied in (no .git, no VERSION), its config.php, and an instance that is its own checkout
W=/srv/www/htdocs/uslims3
mkdir -p $W
git -C "$work/seed" archive old | tar -x -C $W
rm $W/VERSION
echo '<?php $site = "kept";' > $W/config.php
mkdir $W/uslims3_X && git -C $W/uslims3_X init -q && echo inst > $W/uslims3_X/file && git -C $W/uslims3_X add file && git -C $W/uslims3_X commit -qm inst
echo extra > $W/stray.html
chown -R us3:apache /srv/www/htdocs
# Untracked files root keeps for itself (86-2): config.php, and a directory with a file in it
chown root:root $W/config.php && chmod 600 $W/config.php
mkdir $W/private && echo secret > $W/private/notes && chown -R root:root $W/private && chmod 700 $W/private && chmod 600 $W/private/notes
INST_HEAD=$(git -c safe.directory='*' -C $W/uslims3_X rev-parse HEAD)
# Obstructions (86-1): a directory, with an operator's file, where the release has csp-report.php, and a file where it has js/
mkdir $W/csp-report.php && echo operator > $W/csp-report.php/note.txt
echo not-a-dir > $W/js
snapshot() { find $W -not -path '*/.git/*' -not -path '*/.git' | sort | while read -r f; do printf '%s %s ' "$f" "$(stat -c '%U:%G:%a' "$f")"; [ -f "$f" ] && sha256sum < "$f" || echo; done; }
snapshot > $work/before.snap

# The tools, with a db_config.php naming webinfo's branch
cp -R /repo/. $work/utils
cat > $work/utils/db_config.php <<'PHP'
<?php
$repo_branches = [ "https://github.com/ehb54/us3lims_webinfo.git" => "main" ];
PHP
chmod 600 $work/utils/db_config.php
cd $work/utils
G="php uslims_git_info.php --no-db"

# A path standing where the branch needs the other kind (86-1): the dry run and --apply refuse, naming each, and change nothing
out=$($G --checkout-in-place $W 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -qx "  csp-report.php: a directory where the branch has a file" && echo "$out" | grep -qx "  js: a file where the branch has a directory" \
    && echo "$out" | grep -q "nothing was changed" && ok "a dry run names a directory where the branch has a file, and a file where it has a directory, and exits 1" \
    || { bad "obstructions, dry run (exit $rc)"; echo "$out" | sed 's/^/     /'; }
out=$($G --checkout-in-place $W --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "2 path(s) stand where the branch needs something else" && [ "$(cat $W/csp-report.php/note.txt)" = operator ] \
    && [ ! -e $W/.git ] && snapshot | cmp -s - $work/before.snap && [ -z "$(ls -d /home/us3/lims/etc/uslims_git_info-backup-* 2>/dev/null)" ] \
    && ok "--apply refuses them too: the operator's file under the directory is kept, and nothing is changed or saved" \
    || { bad "obstructions, --apply (exit $rc)"; echo "$out" | sed 's/^/     /'; }
mv $W/csp-report.php $work/csp-report.php.moved && mv $W/js $work/js.moved
snapshot > $work/before.snap

# A dry run: lists what differs from the branch and what is missing, changes nothing
out=$($G --checkout-in-place $W/ 2>&1); rc=$?
[ $rc = 0 ] && echo "$out" | grep -q "to make it a checkout of https://github.com/ehb54/us3lims_webinfo.git, branch main ($NEW), in place" \
    && echo "$out" | grep -qx "  index.php" && echo "$out" | grep -q "^3 tracked file(s) missing, to be added" && echo "$out" | grep -qx "  csp-report.php" \
    && echo "$out" | grep -qx "  VERSION" && echo "$out" | grep -qx "  js/app.js" && echo "$out" | grep -q "dry run: nothing was changed" \
    && ok "a dry run lists the files that differ from the branch (index.php) and those missing (VERSION, csp-report.php, js/app.js)" || { bad "dry run (exit $rc)"; echo "$out" | sed 's/^/     /'; }
[ ! -e $W/.git ] && snapshot | cmp -s - $work/before.snap && [ -z "$(ls -d /home/us3/lims/etc/uslims_git_info-backup-* 2>/dev/null)" ] \
    && ok "... and changes nothing" || bad "the dry run changed $W"

# --apply: a checkout of the branch, its files the branch's, everything else as it was
out=$($G --checkout-in-place $W --apply 2>&1); rc=$?
[ $rc = 0 ] && echo "$out" | grep -q "$W is a checkout of https://github.com/ehb54/us3lims_webinfo.git, branch main, at $NEW" \
    && ok "--apply makes it a checkout of the branch" || { bad "--apply (exit $rc)"; echo "$out" | sed 's/^/     /'; }
# (before this test's own git runs as root in it)
[ "$(find $W -user root | sort | tr '\n' ' ')" = "$W/config.php $W/private $W/private/notes " ] \
    && [ "$(stat -c %U:%G $W/.git $W/index.php $W/VERSION $W/csp-report.php $W/js $W/js/app.js | sort -u)" = us3:apache ] \
    && [ -z "$(find $W/.git -not -user us3)" ] \
    && ok "... what it wrote (.git, the replaced and added files, the new directory) is the directory's owner's and group's" \
    || { bad "ownership after --apply: root-owned: $(find $W -user root | tr '\n' ' ')"; }
[ "$(stat -c '%U:%G %a' $W/config.php $W/private $W/private/notes | tr '\n' ' ')" = "root:root 600 root:root 700 root:root 600 " ] \
    && ok "... and untracked files keep their own owner and mode (root's config.php, 600; a root directory and its file)" \
    || bad "untracked owners: $(stat -c '%n %U:%G %a' $W/config.php $W/private $W/private/notes | tr '\n' ' ')"
[ "$(git -c safe.directory='*' -C $W rev-parse --show-toplevel)" = $W ] && [ "$(git -c safe.directory='*' -C $W branch --show-current)" = main ] \
    && [ "$(git -c safe.directory='*' -C $W rev-parse --abbrev-ref @{upstream})" = origin/main ] \
    && [ -z "$(git --no-optional-locks -c safe.directory='*' -C $W status --porcelain --untracked-files=no)" ] \
    && ok "... on branch main, tracking origin/main, with no local change" || { bad "the checkout"; git --no-optional-locks -c safe.directory='*' -C $W status; }
[ "$(cat $W/index.php)" = '<?php // new index' ] && [ "$(cat $W/VERSION)" = 4.3.0 ] && [ -f $W/csp-report.php ] && [ "$(cat $W/js/app.js)" = app ] \
    && ok "... its tracked files the branch's, the missing ones added" || bad "tracked files"
[ "$(cat $W/config.php)" = '<?php $site = "kept";' ] && [ "$(cat $W/stray.html)" = extra ] && [ "$(cat $W/uslims3_X/file)" = inst ] \
    && [ "$(git -c safe.directory='*' -C $W/uslims3_X rev-parse HEAD)" = "$INST_HEAD" ] \
    && ok "... config.php, an untracked file and the instance checkout under it as they were" || bad "untracked files changed"
tgz=$(ls /home/us3/lims/etc/uslims_git_info-backup-*/uslims3.tgz 2>/dev/null)
[ -n "$tgz" ] && [ "$(stat -c %a "$tgz")" = 600 ] && [ "$(tar -tzf "$tgz" | sort | tr '\n' ' ')" = "config.php index.php " ] \
    && [ "$(tar -xzOf "$tgz" index.php)" = '<?php // old index' ] \
    && ok "... the replaced file and config.php saved first, mode 600" || { bad "the saved files: $tgz"; tar -tzvf "$tgz"; }
$U3 git -C $W pull -q --ff-only 2>&1 && ok "us3 can then pull in it itself" || bad "us3 cannot pull"

# A rerun: nothing to do
out=$($G --checkout-in-place $W --apply 2>&1); rc=$?
[ $rc = 0 ] && echo "$out" | grep -q "already a git checkout: nothing to do" && ok "a rerun has nothing to do" || { bad "rerun (exit $rc)"; echo "$out" | sed 's/^/     /'; }

# Refusals, each changing nothing
rm -rf $W/.git $W/js $W/csp-report.php
git -C "$work/seed" archive old | tar -x -C $W
find $W -type f -not -path '*/.git/*' | sort | xargs sha256sum > $work/before2.sha256
cat > db_config.php <<'PHP'
<?php
$repo_branches = [ "https://github.com/ehb54/us3lims_webinfo.git" => "no-such-branch" ];
PHP
chmod 600 db_config.php
out=$($G --checkout-in-place $W --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "could not fetch no-such-branch" && [ ! -e $W/.git ] \
    && find $W -type f -not -path '*/.git/*' | sort | xargs sha256sum | cmp -s - $work/before2.sha256 \
    && ok "a branch that can't be fetched: refused, nothing changed" || { bad "a missing branch (exit $rc)"; echo "$out" | sed 's/^/     /'; }
printf '<?php\n$repo_branches = [ "https://github.com/ehb54/us3lims_webinfo.git" => "SET-THIS" ];\n' > db_config.php
out=$($G --checkout-in-place $W --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q 'set $repo_branches\["https://github.com/ehb54/us3lims_webinfo.git"\] in db_config.php' && [ ! -e $W/.git ] \
    && ok "a branch not set in \$repo_branches: refused, naming the repository" || { bad "an unset branch (exit $rc)"; echo "$out" | sed 's/^/     /'; }
out=$($G --checkout-in-place /srv/www/htdocs/elsewhere --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "is not one of the checkouts this tool knows" && ok "a directory it doesn't know: refused, listing the ones it does" || { bad "an unknown directory (exit $rc)"; echo "$out" | sed 's/^/     /'; }
out=$($G --apply 2>&1); rc=$?
[ $rc != 0 ] && echo "$out" | grep -q -- "--apply goes with --checkout-in-place only" && ok "--apply alone is refused" || { bad "--apply alone (exit $rc)"; echo "$out" | sed 's/^/     /'; }

# An instance directory (86-3), as step 0's remedy names one: known from the database inventory. A throwaway
# server with two tenant databases: uslims3_P, whose docroot is an untracked copy of dbinst with its config.php,
# and uslims3_Q, whose docroot has no config (an inventory problem).
dbdir=$(mktemp -d); chown mysql: "$dbdir"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
"$init" --user=mysql --datadir="$dbdir" > /dev/null 2>&1 || { echo "init failed"; exit 2; }
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$server" --no-defaults --user=mysql --datadir="$dbdir" --socket="$dbdir/server.sock" --pid-file="$dbdir/server.pid" \
    --bind-address=127.0.0.1 --port=3306 --log-error="$dbdir/server.log" &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null; rm -rf "$work"' EXIT
for attempt in $(seq 1 60); do mysql --no-defaults --socket="$dbdir/server.sock" -uroot -e 'SELECT 1' > /dev/null 2>&1 && break; sleep 1; done
mysql --no-defaults --socket="$dbdir/server.sock" -uroot -e "CREATE DATABASE uslims3_P; CREATE DATABASE uslims3_Q;
    CREATE USER 'inventory'@'127.0.0.1' IDENTIFIED BY 'fixture'; GRANT SHOW DATABASES ON *.* TO 'inventory'@'127.0.0.1'" || exit 2
git init -q --bare "$work/dbinst.git"
git clone -q "$work/dbinst.git" "$work/dseed" 2>/dev/null
( cd "$work/dseed" && git checkout -q -b main && echo 4.2.0 > VERSION && echo '<?php // old page' > page.php && echo config.php > .gitignore \
  && git add . && git commit -qm old && git tag old && echo 4.3.0 > VERSION && echo '<?php // new page' > page.php \
  && git add . && git commit -qm release && git push -q origin main old ) || { echo "dbinst setup failed"; exit 2; }
git -C "$work/dseed" config --global url."$work/dbinst.git".insteadOf https://github.com/ehb54/us3lims_dbinst.git || { echo "dbinst setup failed: root's dbinst rewrite"; exit 2; }
mkdir -p $W/uslims3_P $W/uslims3_Q
git -C "$work/dseed" archive old | tar -x -C $W/uslims3_P
printf '<?php\n$dbname = "uslims3_P";\n$dbhost = "127.0.0.1";\n$dbusername = "inventory";\n$dbpasswd = "fixture";\n' > $W/uslims3_P/config.php
chown -R us3:apache $W/uslims3_P $W/uslims3_Q
# (webinfo's own config.php above has no database settings, which the inventory reports as a problem with the whole uslims3/)
mv $W/config.php $work/webinfo-config.php
printf '[us3php]\npassword = fixture\n' > /home/us3/lims/.us3lims.ini
cat > db_config.php <<'PHP'
<?php
$dbhost = '127.0.0.1';
$user = 'inventory';
$passwd = 'fixture';
$repo_branches = [ "https://github.com/ehb54/us3lims_webinfo.git" => "main", "https://github.com/ehb54/us3lims_dbinst.git" => "main" ];
PHP
chmod 600 db_config.php
out=$($G --checkout-in-place $W/uslims3_P 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "An instance directory is known from the database inventory, which this run does not have" \
    && ok "with --no-db, an instance directory is refused, saying it is known from the database inventory" || { bad "instance with --no-db (exit $rc)"; echo "$out" | sed 's/^/     /'; }
out=$(php uslims_git_info.php --checkout-in-place $W/uslims3_P 2>&1); rc=$?
[ $rc = 0 ] && echo "$out" | grep -q "to make it a checkout of https://github.com/ehb54/us3lims_dbinst.git, branch main" && echo "$out" | grep -qx "  page.php" \
    && ok "step 0's remedy for an instance works: the inventory makes it known, a dbinst checkout to be" || { bad "instance dry run (exit $rc)"; echo "$out" | sed 's/^/     /'; }
out=$(php uslims_git_info.php --checkout-in-place $W/uslims3_P --apply 2>&1); rc=$?
[ $rc = 0 ] && [ "$(git -c safe.directory='*' -C $W/uslims3_P rev-parse --show-toplevel)" = $W/uslims3_P ] && [ "$(cat $W/uslims3_P/page.php)" = '<?php // new page' ] \
    && grep -q 'uslims3_P' $W/uslims3_P/config.php && ok "... and --apply makes it one, its config.php kept" || { bad "instance --apply (exit $rc)"; echo "$out" | sed 's/^/     /'; }
out=$(php uslims_git_info.php --checkout-in-place $W/uslims3_Q 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "the instance inventory has a problem with $W/uslims3_Q" && [ ! -e $W/uslims3_Q/.git ] \
    && ok "an instance directory the inventory has a problem with is refused" || { bad "a problem instance (exit $rc)"; echo "$out" | sed 's/^/     /'; }

[ $fail = 0 ] && echo "git info checkout in place: all passed" || echo "git info checkout in place: FAILURES"
exit $fail
