#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1449). uslims_git_info.php
# --checkout-in-place makes an untracked copy of webinfo (copied into place years ago, no .git) a checkout of its
# release branch where it stands, keeping config.php and the instance directories under it. root's git reads the
# repository's GitHub URL as a local fixture origin (url.<origin>.insteadOf), so nothing is fetched from the network.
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

# An origin for webinfo: an old release (the copy's) and the release branch, which changes index.php and adds csp-report.php
git init -q --bare "$work/webinfo.git"
git clone -q "$work/webinfo.git" "$work/seed" 2>/dev/null
( cd "$work/seed" && git checkout -q -b main && echo 4.2.0 > VERSION && echo '<?php // old index' > index.php \
  && echo '<?php // header' > header.php && printf 'config.php\nuslims3_*/\n' > .gitignore && git add . && git commit -qm old \
  && git tag old && echo 4.3.0 > VERSION && echo '<?php // new index' > index.php && echo '<?php // csp' > csp-report.php \
  && git add . && git commit -qm release && git push -q origin main old ) || { echo "setup failed"; exit 2; }
git config --global url."$work/webinfo.git".insteadOf https://github.com/ehb54/us3lims_webinfo.git
# us3 reads it so too, and trusts root's fixture origin (newer git refuses a local fetch from another owner's repository)
U3="runuser -u us3 -- env HOME=/home/us3"
$U3 git config --global url."$work/webinfo.git".insteadOf https://github.com/ehb54/us3lims_webinfo.git
$U3 git config --global --add safe.directory "$work/webinfo.git"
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
INST_HEAD=$(git -c safe.directory='*' -C $W/uslims3_X rev-parse HEAD)
find $W -type f -not -path '*/.git/*' | sort | xargs md5sum > $work/before.md5

# The tools, with a db_config.php naming webinfo's branch
cp -R /repo/. $work/utils
cat > $work/utils/db_config.php <<'PHP'
<?php
$repo_branches = [ "https://github.com/ehb54/us3lims_webinfo.git" => "main" ];
PHP
chmod 600 $work/utils/db_config.php
cd $work/utils
G="php uslims_git_info.php --no-db"

# A dry run: lists what differs from the branch and what is missing, changes nothing
out=$($G --checkout-in-place $W/ 2>&1); rc=$?
[ $rc = 0 ] && echo "$out" | grep -q "to make it a checkout of https://github.com/ehb54/us3lims_webinfo.git, branch main ($NEW), in place" \
    && echo "$out" | grep -qx "  index.php" && echo "$out" | grep -q "^2 tracked file(s) missing, to be added" && echo "$out" | grep -qx "  csp-report.php" \
    && echo "$out" | grep -qx "  VERSION" && echo "$out" | grep -q "dry run: nothing was changed" \
    && ok "a dry run lists the files that differ from the branch (index.php) and those missing (VERSION, csp-report.php)" || { bad "dry run (exit $rc)"; echo "$out" | sed 's/^/     /'; }
[ ! -e $W/.git ] && find $W -type f -not -path '*/.git/*' | sort | xargs md5sum | cmp -s - $work/before.md5 && [ -z "$(ls -d /home/us3/lims/etc/uslims_git_info-backup-* 2>/dev/null)" ] \
    && ok "... and changes nothing" || bad "the dry run changed $W"

# --apply: a checkout of the branch, its files the branch's, everything else as it was
out=$($G --checkout-in-place $W --apply 2>&1); rc=$?
[ $rc = 0 ] && echo "$out" | grep -q "$W is a checkout of https://github.com/ehb54/us3lims_webinfo.git, branch main, at $NEW" \
    && ok "--apply makes it a checkout of the branch" || { bad "--apply (exit $rc)"; echo "$out" | sed 's/^/     /'; }
# (before this test's own git runs as root in it)
[ -z "$(find $W -user root)" ] && [ "$(stat -c %U:%G $W/.git $W/csp-report.php | sort -u)" = us3:apache ] \
    && ok "... nothing root-owned left, .git included: the directory's owner and group" || { bad "root-owned: $(find $W -user root | head -5)"; }
[ "$(git -c safe.directory='*' -C $W rev-parse --show-toplevel)" = $W ] && [ "$(git -c safe.directory='*' -C $W branch --show-current)" = main ] \
    && [ "$(git -c safe.directory='*' -C $W rev-parse --abbrev-ref @{upstream})" = origin/main ] \
    && [ -z "$(git --no-optional-locks -c safe.directory='*' -C $W status --porcelain --untracked-files=no)" ] \
    && ok "... on branch main, tracking origin/main, with no local change" || { bad "the checkout"; git --no-optional-locks -c safe.directory='*' -C $W status; }
[ "$(cat $W/index.php)" = '<?php // new index' ] && [ "$(cat $W/VERSION)" = 4.3.0 ] && [ -f $W/csp-report.php ] \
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
rm -rf $W/.git
git -C "$work/seed" archive old | tar -x -C $W
find $W -type f -not -path '*/.git/*' | sort | xargs md5sum > $work/before2.md5
cat > db_config.php <<'PHP'
<?php
$repo_branches = [ "https://github.com/ehb54/us3lims_webinfo.git" => "no-such-branch" ];
PHP
chmod 600 db_config.php
out=$($G --checkout-in-place $W --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "could not fetch no-such-branch" && [ ! -e $W/.git ] \
    && find $W -type f -not -path '*/.git/*' | sort | xargs md5sum | cmp -s - $work/before2.md5 \
    && ok "a branch that can't be fetched: refused, nothing changed" || { bad "a missing branch (exit $rc)"; echo "$out" | sed 's/^/     /'; }
printf '<?php\n$repo_branches = [ "https://github.com/ehb54/us3lims_webinfo.git" => "SET-THIS" ];\n' > db_config.php
out=$($G --checkout-in-place $W --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q 'set $repo_branches\["https://github.com/ehb54/us3lims_webinfo.git"\] in db_config.php' && [ ! -e $W/.git ] \
    && ok "a branch not set in \$repo_branches: refused, naming the repository" || { bad "an unset branch (exit $rc)"; echo "$out" | sed 's/^/     /'; }
out=$($G --checkout-in-place /srv/www/htdocs/elsewhere --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "is not one of the checkouts this tool knows" && ok "a directory it doesn't know: refused, listing the ones it does" || { bad "an unknown directory (exit $rc)"; echo "$out" | sed 's/^/     /'; }
out=$($G --apply 2>&1); rc=$?
[ $rc != 0 ] && echo "$out" | grep -q -- "--apply goes with --checkout-in-place only" && ok "--apply alone is refused" || { bad "--apply alone (exit $rc)"; echo "$out" | sed 's/^/     /'; }

[ $fail = 0 ] && echo "git info checkout in place: all passed" || echo "git info checkout in place: FAILURES"
exit $fail
