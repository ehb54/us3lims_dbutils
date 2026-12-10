#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1407). uslims_git_info.php
# runs as root; its git commands now run as each checkout's owner (git_cmd()), and an update first
# hands back files an earlier version left to root (give_back_root_files_cmd()). This runs the
# commands those two functions build, taken from uslims_git_info.php itself, on a real checkout.
set -u
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }

useradd -m us3 2>/dev/null
work=$(mktemp -d)
chmod 755 "$work"
# The functions, and a PHP one-liner that prints the command one builds.
{ echo '<?php'; awk '/^function (git_cmd|give_back_root_files_cmd)\(/,/^}/' /repo/uslims_git_info.php; } > "$work/f.php"
cmd() { php -r 'require $argv[1]; echo $argv[2] === "git" ? git_cmd( $argv[3], $argv[4] ) : give_back_root_files_cmd( $argv[3] );' "$work/f.php" "$@"; }
others() { find "$1" ! -user "$2" | wc -l; }

# An origin with two branches; "next" changes a file and adds a directory, as a release does.
git config --global user.email test@example.org; git config --global user.name test
git config --global --add safe.directory '*'     # root's setup only; the checkout under test is us3's
chmod 600 /root/.gitconfig                       # root's git config, which us3 can't read
git init -q --bare "$work/origin.git"
git clone -q "$work/origin.git" "$work/seed" 2>/dev/null
( cd "$work/seed" && git checkout -q -b main && echo 1 > a && mkdir d && echo x > d/x && git add . && git commit -qm main \
  && git push -q origin main && git checkout -q -b next && echo 2 > a && mkdir newdir && echo b > newdir/b \
  && git add . && git commit -qm next && git push -q origin next ) || { echo "setup failed"; exit 2; }
chown -R us3: "$work/origin.git"        # us3 clones it; newer git refuses a local clone from another owner's repo
ck=/home/us3/ck
runuser -u us3 -- env HOME=/home/us3 git clone -q -b main "$work/origin.git" $ck || { echo "clone failed"; exit 2; }

c=$(cmd git $ck "status -s")
echo "$c" | grep -q "runuser -u 'us3' -- env HOME='/home/us3' git --no-optional-locks -c safe.directory='$ck' -C '$ck' status -s" \
    && ok "git_cmd() runs git as the checkout's owner, with its HOME" || bad "git_cmd(): $c"
idx=$(stat -c '%U %Y' $ck/.git/index)
out=$(eval "$c" 2>&1); rc=$?
[ $rc = 0 ] && ! echo "$out" | grep -qi 'gitconfig\|dubious' && ok "a status as the owner works, root's config unreadable" || bad "status as the owner: rc $rc: $out"
[ "$(stat -c '%U %Y' $ck/.git/index)" = "$idx" ] && ok "a status leaves .git/index alone" || bad "a status rewrote .git/index"

# What an earlier version did: git as root writes root-owned files into us3's checkout.
git -c safe.directory='*' -C $ck checkout -q next
[ "$(find $ck -user root | wc -l)" -gt 0 ] && ok "(setup) git as root left root-owned files" || bad "(setup) git as root left no root-owned files"
# A checkout inside this one keeps its root-owned file until its own turn.
runuser -u us3 -- env HOME=/home/us3 git clone -q -b main "$work/origin.git" $ck/inner
touch $ck/inner/rootfile
g=$(cmd give $ck)
eval "$g"
[ "$(find $ck -path $ck/inner -prune -o -user root -print | wc -l)" = 0 ] && ok "give_back_root_files_cmd() hands every root-owned file back" || bad "root-owned files left: $(find $ck -path $ck/inner -prune -o -user root -print | head -3)"
[ "$(stat -c %U $ck/inner/rootfile)" = root ] && ok "a checkout inside it is left to its own turn" || bad "the inner checkout was changed"
eval "$(cmd give $ck/inner)"
[ "$(stat -c %U $ck/inner/rootfile)" = us3 ] && ok "the inner checkout's own turn hands its file back" || bad "the inner checkout's file is still root's"
rm -rf $ck/inner
[ "$(stat -c %G $ck/newdir/b)" = us3 ] && ok "handed back with the checkout's group" || bad "group is $(stat -c %G $ck/newdir/b)"

# An update as the owner writes only owner-owned files.
out=$(eval "$(cmd git $ck "checkout -q main")" 2>&1) && [ "$(others $ck us3)" = 0 ] && ok "a checkout as the owner leaves nothing root-owned" || bad "checkout as the owner: $out; $(others $ck us3) other-owned"
out=$(eval "$(cmd git $ck "checkout -q next")" 2>&1) && [ -f $ck/newdir/b ] && [ "$(others $ck us3)" = 0 ] && ok "a branch change that adds a directory leaves nothing root-owned" || bad "branch change: $out"
runuser -u us3 -- env HOME=/home/us3 git -C $ck checkout -q main 2>/dev/null && ok "us3 can then change the branch itself" || bad "us3 can't change the branch"

# A checkout root owns runs plain git, and gets nothing handed back.
git clone -q -b main "$work/origin.git" "$work/rootck" 2>/dev/null
c=$(cmd git "$work/rootck" "status -s")
! echo "$c" | grep -q runuser && ok "git_cmd() runs a root-owned checkout's git as root" || bad "root-owned checkout: $c"
[ -z "$(cmd give "$work/rootck")" ] && ok "give_back_root_files_cmd() leaves a root-owned checkout alone" || bad "give_back for a root-owned checkout: $(cmd give "$work/rootck")"

# No git call in uslims_git_info.php runs as root in a checkout any more. (get_rev()'s clone into its own temp
# directory is root's and stays so.)
grep -nE '"cd \$[vk] && git|safe\.directory \$' /repo/uslims_git_info.php && bad "uslims_git_info.php still runs git as root in a checkout" || ok "every git call in a checkout goes through git_cmd()"

[ $fail = 0 ] && echo "git info owner: all passed" || echo "git info owner: FAILURES"
exit $fail
