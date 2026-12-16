#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1449). uslims_upgrade.php step 4 looks a
# cluster's host key up, fetches it and records it where the account's own ssh reaches the login (ssh -G): its
# ~/.ssh/config may map the login's host to another (a tunnel: HostName localhost, with the entry's port), and ssh
# looks the key up under that one, or under a HostKeyAlias. Runs step 4 alone, as upgrade_cluster_settings_test.sh
# runs step 3, with stand-ins for su, ssh, ssh-keyscan and ssh-keygen (the images have no OpenSSH).
set -u
repo=/repo
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
cd "$fixture"
mkdir backups bin
cp "$repo"/{utility,migrations}.php .
awk '
    /^step\( "4\. SSH/ { print "fixture_step_four:" }
    /^step\( "5\. Circuit/ { print "echo \"STEP 4 FINISHED pending=$pending changes=$changes failures=$failures\\n\"; return;" }
    { print }
    /^require_once __DIR__ .*migrations.php/ { print "require __DIR__ . \"/setup.php\"; goto fixture_step_four;" }
' "$repo/uslims_upgrade.php" > driver.php
useradd -m us3 2>/dev/null
cat > setup.php <<'PHP'
<?php
$us3_entry = posix_getpwnam( 'us3' );
$web_user = 'us3';
$web_entry = $us3_entry;
$util_backup_dir = __DIR__ . '/backups';
$apply = in_array( '--apply', $argv, true );
$accept_keys = in_array( '--accept-host-keys', $argv, true );
$assume_yes = true;
$failures = $pending = $needs_input = $changes = $declined = 0;
$host_cluster = 'node0';
$pools = [];
$active = [ 'tunnel' => [ 'name' => 'hpc.example.org', 'login' => 'us3@hpc.example.org', 'sshport' => 22035, 'active' => true ] ];
PHP
F=$fixture
# su -s /bin/sh ACCOUNT -c CMD: runs CMD with the account's HOME, recording the account
cat > bin/su <<SH
#!/bin/bash
while [ \$# -gt 0 ] && [ "\$1" != -c ]; do [ "\$1" = -s ] && shift; acct=\$1; shift; done
echo "\$acct" >> $F/su.log
HOME=/home/\$acct exec /bin/sh -c "\$2"
SH
# ssh -G [-p P] login: hostname from \$HOME/ssh.map (host=hostname), the port from -p, hostkeyalias from \$HOME/ssh.alias;
# exit 255 with SSH_G_FAILS. ssh -n -p P ... login true: 0 when known_hosts has the key under the name ssh looks it up as.
cat > bin/ssh <<'SH'
#!/bin/bash
port=22; G=0; login=
while [ $# -gt 0 ]; do
    case $1 in -G) G=1;; -p) port=$2; shift;; -o) shift;; -n) ;; *) [ -z "$login" ] && login=$1;; esac; shift
done
host=${login#*@}
real=$host
[ -f "$HOME/ssh.map" ] && m=$(grep "^$host=" "$HOME/ssh.map" | cut -d= -f2) && [ -n "$m" ] && real=$m
alias=; [ -f "$HOME/ssh.alias" ] && alias=$(cat "$HOME/ssh.alias")
if [ $G = 1 ]; then
    [ -f "$HOME/ssh.G.fails" ] && { echo "ssh: unknown option -- G" >&2; exit 255; }
    printf 'user us3\nhostname %s\nport %s\n' "$real" "$port"; [ -n "$alias" ] && echo "hostkeyalias $alias"; exit 0
fi
lookup=$alias; [ -z "$lookup" ] && { [ "$port" = 22 ] && lookup=$real || lookup="[$real]:$port"; }
awk -v l="$lookup" '$1 == l { f = 1 } END { exit !f }' "$HOME/.ssh/known_hosts" 2>/dev/null && exit 0
echo "Host key verification failed." >&2; exit 255
SH
# ssh-keyscan -p P host: a key only from the tunnel's end, localhost:22035
cat > bin/ssh-keyscan <<'SH'
#!/bin/bash
[ "$1" = -p ] && port=$2 && host=$3
[ "$host:$port" = localhost:22035 ] && { echo "[localhost]:22035 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFIXTUREKEY"; exit 0; }
exit 1
SH
# ssh-keygen -F name -f file, and -lf file
cat > bin/ssh-keygen <<'SH'
#!/bin/bash
if [ "$1" = -F ]; then
    [ -f "$4" ] || { echo "do_known_hosts: hostkeys_foreach failed for $4: No such file or directory" >&2; exit 255; }
    awk -v l="$2" '$1 == l { print; f = 1 } END { exit !f }' "$4"
fi
[ "$1" = -lf ] && { echo "256 SHA256:fixture $(cut -d' ' -f1 "$2" | head -1) (ED25519)"; exit 0; }
exit 2
SH
chmod +x bin/*
export PATH="$fixture/bin:$PATH"
K=/home/us3/.ssh/known_hosts
mkdir -p /home/us3/.ssh

fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
run() {
    rm -rf backups; mkdir backups
    php driver.php "$@" > output 2>&1
    grep -q 'STEP 4 FINISHED' output && ! grep -Eq 'PHP (Warning|Fatal|Notice|Deprecated)' output || { echo "     step 4 did not finish:"; sed 's/^/     /' output; }
}
has()  { grep -qF -- "$1" output && ok "$2" || { bad "$2"; echo "     wanted: $1"; sed 's/^/     got: /' output; }; }
hasnt() { grep -qF -- "$1" output && { bad "$2"; sed 's/^/     got: /' output; } || ok "$2"; }

# The pure parts
{ echo '<?php'; awk '/^function (ssh_g_values|ssh_host_key_target|host_keys_for_target)\(/,/^}/' "$repo/uslims_upgrade.php"; } > f.php
r=$(php -r 'require $argv[1];
    $g = ssh_g_values("user us3\nhostname localhost\nport 22035\nidentityfile ~/.ssh/id_rsa\nidentityfile ~/.ssh/id_ed25519\nHostKeyAlias none\n");
    $a = ssh_host_key_target($g, "hpc.example.org", 22035);
    $b = ssh_host_key_target([], "hpc.example.org", 22035);
    $c = ssh_host_key_target(["hostname" => "h2", "port" => "22"], "x", 2222);
    $d = ssh_host_key_target(["hostname" => "localhost", "port" => "22035", "hostkeyalias" => "tun"], "x", 22035);
    echo json_encode([$g["identityfile"], $a["lookup"], $a["alias"], $b["lookup"], $c["lookup"], $d["lookup"],
        host_keys_for_target("[localhost]:22035 ssh-ed25519 K1\n# comment\n[localhost]:22035 ssh-rsa K2", $d),
        host_keys_for_target("[localhost]:22035 ssh-ed25519 K1", $a)]);' "$fixture/f.php")
want='["~\/.ssh\/id_rsa","[localhost]:22035","","[hpc.example.org]:22035","h2","tun","tun ssh-ed25519 K1\n# comment\ntun ssh-rsa K2","[localhost]:22035 ssh-ed25519 K1"]'
[ "$r" = "$want" ] && ok "ssh_g_values(), ssh_host_key_target() and host_keys_for_target() read ssh -G, give the name ssh looks a key up as, and put an alias on fetched keys" \
    || { bad "pure functions"; echo "     got:    $r"; echo "     wanted: $want"; }

# us3's ~/.ssh/config maps the entry's host to the tunnel's end, and known_hosts has the key there: no FAIL
echo "hpc.example.org=localhost" > /home/us3/ssh.map
echo "[localhost]:22035 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFIXTUREKEY" > $K
cp $K known.before
run --check
has "[ok   ] tunnel: us3 can ssh to its login" "a key known where us3's ssh reaches the login: ssh passes"
hasnt "[FAIL ]" "... with no FAIL (none fetched from the entry's own host and port)"
has "us3's ssh configuration reaches hpc.example.org:22035 at localhost:22035; its host key is looked up and recorded as [localhost]:22035" "... and a note says where ssh goes"
grep -qx us3 su.log && ok "... ssh -G runs as the account" || bad "ssh -G did not run as us3: $(cat su.log 2>/dev/null)"
cmp -s $K known.before && ok "... and known_hosts is left as it is" || bad "known_hosts changed"

# No key yet: --check proposes the tunnel's end; --apply records it there, and ssh then passes
: > $K
run --check
has "tunnel: record hpc.example.org's host key, as [localhost]:22035, for us3" "--check proposes the key fetched from where ssh goes"
hasnt "no host key could be fetched" "... not a FAIL for the entry's own host and port"
[ ! -s $K ] && ok "... writing nothing" || bad "--check wrote known_hosts"
run --apply --accept-host-keys
grep -qx "\[localhost\]:22035 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFIXTUREKEY" $K && ok "--apply records it as [localhost]:22035" || { bad "known_hosts after --apply:"; cat $K; }
has "[ok   ] tunnel: us3 can ssh to its login" "... and ssh then passes"
[ "$(stat -c '%U %a' $K)" = "us3 600" ] && ok "... known_hosts us3's, mode 600" || bad "known_hosts is $(stat -c '%U %a' $K)"

# A HostKeyAlias: looked up and recorded under the alias
: > $K
echo "hpc-tunnel" > /home/us3/ssh.alias
run --apply --accept-host-keys
grep -qx "hpc-tunnel ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFIXTUREKEY" $K && ok "with a HostKeyAlias, the key is recorded under the alias" || { bad "known_hosts with an alias:"; cat $K; }
has "[ok   ] tunnel: us3 can ssh to its login" "... and ssh then passes"
rm /home/us3/ssh.alias

# No mapping: as before, the entry's own host and port
rm /home/us3/ssh.map
: > $K
run --check
has "tunnel: no host key could be fetched from hpc.example.org:22035" "without a mapping, the entry's own host and port, as before"
hasnt "its host key is looked up and recorded as" "... with no note"

# ssh -G fails (an old ssh): a note, and the entry's own host and port
echo "hpc.example.org=localhost" > /home/us3/ssh.map
touch /home/us3/ssh.G.fails
run --check
has "[note ] tunnel: ssh -G as us3 failed, so its ssh configuration is not read" "an ssh -G that fails is a note"
has "tunnel: no host key could be fetched from hpc.example.org:22035" "... and the entry's own host and port are used"
rm /home/us3/ssh.G.fails

[ $fail = 0 ] && echo "upgrade ssh keys: all passed" || echo "upgrade ssh keys: FAILURES"
exit $fail
