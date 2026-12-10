#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1407). uslims_git_info.php
# runs git as root in checkouts us3 (or usadmin) owns. An update (git_update()) then hands what
# root owns there back to the checkout's owner (give_back_root_files_cmd()), and a read leaves
# .git/index alone. This runs the commands those functions build, taken from
# uslims_git_info.php itself (and run_cmd()/error_exit() from utility.php), on a real checkout.
set -u
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }

useradd -m us3 2>/dev/null
work=$(mktemp -d)
chmod 755 "$work"
fns='git_cmd|git_reads_safe_directory_from_c|safe_directory_global_cmds|give_back_root_files_cmd|git_update'
{ echo '<?php'; echo '$STDERR = fopen( "php://stderr", "w" ); $debug = false;'
  awk '/^function (run_cmd|error_exit)\(/,/^}/' /repo/utility.php
  awk "/^function ($fns)\\(/,/^}/" /repo/uslims_git_info.php; } > "$work/f.php"
# php_call 'expression': evaluates it with the functions loaded and prints the result.
php_call() { php -r 'require $argv[1]; $r = eval( "return " . $argv[2] . ";" ); echo is_array( $r ) ? implode( "\n", $r ) : $r;' "$work/f.php" "$1"; }
roots() { find "$1" -user root | wc -l; }

# An origin with two branches; "next" changes a file and adds a directory, as a release does.
git config --global user.email test@example.org; git config --global user.name test
git init -q --bare "$work/origin.git"
git clone -q "$work/origin.git" "$work/seed" 2>/dev/null
( cd "$work/seed" && git checkout -q -b main && echo 1 > a && mkdir d && echo x > d/x && git add . && git commit -qm main \
  && git push -q origin main && git checkout -q -b next && echo 2 > a && mkdir newdir && echo b > newdir/b \
  && git add . && git commit -qm next && git push -q origin next ) || { echo "setup failed"; exit 2; }
ck=/home/us3/ck
# us3's clone of root's local origin: newer git refuses a local clone from another owner's repo,
# and git 2.43 drops -c for it, so us3's own global config trusts it (real origins are https).
runuser -u us3 -- env HOME=/home/us3 git config --global --add safe.directory "$work/origin.git"
runuser -u us3 -- env HOME=/home/us3 git clone -q -b main "$work/origin.git" $ck || { echo "clone failed"; exit 2; }
git config --global --unset-all safe.directory 2>/dev/null   # root's global config trusts nothing

c=$(php_call "git_cmd( '$ck', 'status -s' )")
[ "$c" = "git --no-optional-locks -c safe.directory='$ck' -C '$ck' status -s" ] \
    && ok "git_cmd() runs git as root, trusting only this checkout" || bad "git_cmd(): $c"
idx=$(stat -c '%U %Y' $ck/.git/index)
out=$(eval "$c" 2>&1); rc=$?
[ $rc = 0 ] && ! echo "$out" | grep -qi dubious && ok "a status as root in us3's checkout works, with no global safe.directory" || bad "status as root: rc $rc: $out"
[ "$(stat -c '%U %Y' $ck/.git/index)" = "$idx" ] && ok "a status leaves .git/index alone" || bad "a status rewrote .git/index"
! git config --global --get-all safe.directory >/dev/null && ok "nothing was added to root's global git config" || bad "root's global config: $(git config --global --get-all safe.directory)"

# An update as root: what git wrote goes back to us3, with the checkout's group.
out=$(php_call "git_update( '$ck', 'checkout -q next' )" 2>&1); rc=$?
[ $rc = 0 ] && [ -f $ck/newdir/b ] && [ "$(roots $ck)" = 0 ] && ok "a branch change that adds a directory leaves nothing root-owned" || bad "branch change: rc $rc: $out; $(roots $ck) root-owned"
[ "$(stat -c %U:%G $ck/newdir/b)" = us3:us3 ] && ok "handed back with the checkout's owner and group" || bad "newdir/b is $(stat -c %U:%G $ck/newdir/b)"
( cd "$work/seed" && echo 3 > a && mkdir more && echo m > more/m && git add . && git commit -qm next2 && git push -q origin next ) || { echo "push failed"; exit 2; }
out=$(php_call "git_update( '$ck', 'pull -q' )" 2>&1); rc=$?
[ $rc = 0 ] && [ -f $ck/more/m ] && [ "$(roots $ck)" = 0 ] && ok "a pull leaves nothing root-owned, in .git too" || bad "pull: rc $rc: $out; $(roots $ck) root-owned: $(find $ck -user root | head -3)"
runuser -u us3 -- env HOME=/home/us3 git -C $ck checkout -q main 2>/dev/null && runuser -u us3 -- env HOME=/home/us3 git -C $ck checkout -q next 2>/dev/null \
    && ok "us3 can then change the branch itself" || bad "us3 can't change the branch"

# A failed update still hands back what root owns: here, files an earlier version left.
git -c safe.directory='*' -C $ck checkout -q main
[ "$(roots $ck)" -gt 0 ] && ok "(setup) git as root left root-owned files" || bad "(setup) git as root left no root-owned files"
out=$(php_call "git_update( '$ck', 'checkout -q no-such-branch' )" 2>&1); rc=$?
[ $rc != 0 ] && echo "$out" | grep -q 'Terminating due to errors' && ok "a failed update stops with git's error" || bad "failed update: rc $rc: $out"
[ "$(roots $ck)" = 0 ] && ok "a failed update still hands every root-owned file back" || bad "after a failed update: $(roots $ck) root-owned"

# A checkout inside this one keeps its root-owned file until its own turn.
runuser -u us3 -- env HOME=/home/us3 git clone -q -b main "$work/origin.git" $ck/inner
touch $ck/inner/rootfile
eval "$(php_call "give_back_root_files_cmd( '$ck' )")"
[ "$(stat -c %U $ck/inner/rootfile)" = root ] && ok "a checkout inside it is left to its own turn" || bad "the inner checkout was changed"
eval "$(php_call "give_back_root_files_cmd( '$ck/inner' )")"
[ "$(stat -c %U $ck/inner/rootfile)" = us3 ] && ok "the inner checkout's own turn hands its file back" || bad "the inner checkout's file is still root's"
rm -rf $ck/inner

# A root-owned symlink in the checkout that points outside it: the link is handed back, never
# its target (chown -h). The chown -R that --update-branch and --update-pull do leaves it too.
echo secret > "$work/outside"
ln -s "$work/outside" $ck/link
eval "$(php_call "give_back_root_files_cmd( '$ck' )")"
[ "$(stat -c %U "$work/outside")" = root ] && ok "a symlink pointing outside: its target stays root's" || bad "the hand-back chowned the target outside the checkout to $(stat -c %U "$work/outside")"
[ "$(stat -c %U $ck/link)" = us3 ] && ok "a symlink pointing outside: the link itself is handed back" || bad "the link is $(stat -c %U $ck/link)"
chown -h root:root $ck/link "$work/outside"
chown -R us3:us3 $ck
[ "$(stat -c %U "$work/outside")" = root ] && ok "chown -R of the checkout leaves a link's target outside it alone" || bad "chown -R chowned the target outside the checkout"
rm -f $ck/link

# A checkout root owns gets nothing handed back.
git clone -q -b main "$work/origin.git" "$work/rootck" 2>/dev/null
[ -z "$(php_call "give_back_root_files_cmd( '$work/rootck' )")" ] && ok "give_back_root_files_cmd() leaves a root-owned checkout alone" || bad "give_back for a root-owned checkout"

# git older than 2.38 ignores -c safe.directory: the global entry, once per checkout.
for v in 'git version 2.38.0' 'git version 2.43.5' 'git version 2.52.0'; do
    [ -z "$(php_call "implode( '', safe_directory_global_cmds( '$v', [], [ '/a' ] ) )")" ] && ok "$v: no global entry" || bad "$v: global entry added"
done
r=$(php_call "safe_directory_global_cmds( 'git version 2.37.3', [ '/a' ], [ '/a', '/b', '/b', '/c d' ] )")
[ "$r" = "git config --global --add safe.directory '/b'
git config --global --add safe.directory '/c d'" ] && ok "git 2.37: adds only the checkouts not yet listed, each once" || bad "git 2.37: $r"
[ -z "$(php_call "implode( '', safe_directory_global_cmds( 'git version 2.31.1', [ '*' ], [ '/a' ] ) )")" ] && ok "git 2.31 with '*' listed: nothing to add" || bad "'*' listed: entry added"
[ -n "$(php_call "implode( '', safe_directory_global_cmds( 'not a version', [], [ '/a' ] ) )")" ] && ok "an unreadable version is treated as old git" || bad "unreadable version: no entry"
gv=$(git --version)
php_call "git_reads_safe_directory_from_c( '$gv' ) ? 'yes' : 'no'" | grep -qx yes && ok "this container's $gv reads -c" || bad "$gv read as old git"

# Every git call in a checkout goes through git_cmd() or git_update(); no global entry every run.
# (get_rev()'s clone into its own temp directory is root's and stays so.)
grep -nE '"cd \$[vk] && git|safe\.directory \$' /repo/uslims_git_info.php && bad "uslims_git_info.php still runs git in a checkout another way" || ok "every git call in a checkout goes through git_cmd()"

[ $fail = 0 ] && echo "git info owner: all passed" || echo "git info owner: FAILURES"
exit $fail
