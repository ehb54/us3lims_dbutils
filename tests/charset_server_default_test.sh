#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1449). uslims_charset.php --server-default
# sets the server's default character set to utf8mb4 with utf8mb4_unicode_ci, as README.md's "Upgrading a host" step 8
# had the operator do by hand: it writes /etc/my.cnf.d/server-charset.cnf after checking that no option file the
# server reads after it sets another, restarts MariaDB (a stand-in systemctl restarts the container's own server,
# which reads the image's real /etc/my.cnf), waits for it and checks @@character_set_server and @@collation_server.
set -u
fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
work=$(mktemp -d)
chmod 755 "$work"
SERVER=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
INIT=$(command -v mariadb-install-db || command -v mysql_install_db)
INIT_OPTS=""
$INIT --help 2>/dev/null | grep -q auth-root-authentication-method && INIT_OPTS="--auth-root-authentication-method=normal"
DROPIN=/etc/my.cnf.d/server-charset.cnf
SOCK=/var/lib/mysql/mysql.sock
# The server runs as mysql: its log and pid file go where mysql can write
SRV=$work/srv
mkdir -p $SRV && chown mysql: $SRV

# The container's server, started from the image's own option files, as systemd would
start_server() {
    $SERVER --user=mysql --log-error=$SRV/server.err --pid-file=$SRV/server.pid > /dev/null 2>&1 &
    echo $! > $work/server.ppid
    for i in $(seq 1 60); do
        mysql --no-defaults -S $SOCK -uroot -e 'SELECT 1' > /dev/null 2>&1 && return 0
        sleep 1
    done
    echo "server did not start:"; tail -5 $SRV/server.err; return 1
}
stop_server() {
    local pid; pid=$(cat $work/server.ppid 2>/dev/null)
    [ -n "$pid" ] && kill "$pid" 2>/dev/null && while kill -0 "$pid" 2>/dev/null; do sleep 0.2; done
    return 0
}
trap 'stop_server; rm -rf "$work"' EXIT
rm -rf /var/lib/mysql/*
$INIT $INIT_OPTS --user=mysql --datadir=/var/lib/mysql > $work/init.log 2>&1 || { echo "init failed"; tail $work/init.log; exit 1; }
start_server || exit 1
mysql --no-defaults -S $SOCK -uroot -e "CREATE USER 'cstest'@'127.0.0.1' IDENTIFIED BY 'cs'; GRANT ALL PRIVILEGES ON *.* TO 'cstest'@'127.0.0.1'" || exit 1
Q() { mysql --no-defaults -h127.0.0.1 -ucstest -pcs -N -B -e "$1"; }

# Stand-ins: systemctl (show, and restart of the container's server; RESTART_FAILS once), logged
mkdir -p $work/bin
cat > $work/bin/systemctl <<SH
#!/bin/bash
[ "\$1" = restart ] && echo "\$*" >> $work/systemctl.log
case "\$1" in
    show) [ "\$4" = mariadb.service ] && echo LoadState=loaded || echo LoadState=not-found ;;
    restart)
        pid=\$(cat $work/server.ppid 2>/dev/null)
        [ -n "\$pid" ] && kill "\$pid" 2>/dev/null && while kill -0 "\$pid" 2>/dev/null; do sleep 0.2; done
        if [ -f $work/restart.fails ]; then rm $work/restart.fails; echo "Job for mariadb.service failed" >&2; exit 1; fi
        $SERVER --user=mysql --log-error=$SRV/server.err --pid-file=$SRV/server.pid > /dev/null 2>&1 &
        echo \$! > $work/server.ppid
        ;;
esac
exit 0
SH
chmod +x $work/bin/systemctl
export PATH="$work/bin:$PATH"

# A copy of the tools with their db_config.php
cp -R /repo/. $work/utils
cat > $work/utils/db_config.php <<'PHP'
<?php
$dbhost = '127.0.0.1';
$user = 'cstest';
$passwd = 'cs';
PHP
chmod 600 $work/utils/db_config.php
cd $work/utils
T="php uslims_charset.php"
cp /etc/my.cnf $work/my.cnf.orig

# -- the pure parts: the option files as the server reads them
mkdir -p $work/cnf/d
printf '[client-server]\n\n!includedir %s/cnf/d\n[mysqld]\ncollation_server = latin1_bin\n' $work > $work/cnf/my.cnf
printf '[client]\ncharacter-set-server=koi8r\n[mariadb-10.3]\nloose-character-set-server = "latin1"\n' > $work/cnf/d/a.cnf
printf '[mysqld]\ncharacter-set-server=utf8mb4\n!include %s/cnf/extra\n' $work > $work/cnf/d/b.cnf
printf '[server]\ncollation-server=utf8mb4_unicode_ci\n' > $work/cnf/extra
printf '[mysqld]\ncharacter-set-server=latin1\n' > $work/cnf/d/c.cnf.bak
r=$(php -r 'require "charset.php"; $o = mariadb_server_options([$argv[1] . "/cnf/my.cnf"]);
    $s = charset_server_default_settings($o);
    echo json_encode([array_map(function ($x) use ($argv) { return str_replace($argv[1] . "/cnf/", "", $x["file"]) . ":" . $x["line"] . ":" . $x["option"] . "=" . $x["value"]; }, $o),
        $s["character-set-server"]["value"], $s["collation-server"]["value"],
        charset_server_default_overrides(mariadb_server_options([$argv[1] . "/cnf/my.cnf"], [$argv[1] . "/cnf/d/server-charset.cnf" => charset_server_default_text()]), $argv[1] . "/cnf/d/server-charset.cnf"),
        charset_server_default_overrides(mariadb_server_options([$argv[1] . "/cnf/my.cnf"], [$argv[1] . "/cnf/other/server-charset.cnf" => charset_server_default_text()]), $argv[1] . "/cnf/other/server-charset.cnf"),
        charset_print_defaults_values("--datadir=/x\n--character_set_server=latin1\n--loose-collation-server=utf8mb4_bin\n--character-set-server=utf8mb4\n")], JSON_UNESCAPED_SLASHES);' $work)
want='[["d/a.cnf:4:character-set-server=latin1","d/b.cnf:2:character-set-server=utf8mb4","extra:2:collation-server=utf8mb4_unicode_ci","my.cnf:5:collation-server=latin1_bin"],"utf8mb4","latin1_bin",["'$work'/cnf/my.cnf line 5 ([mysqld]) sets collation-server = latin1_bin, and the server reads it after '$work'/cnf/d/server-charset.cnf"],["the server does not read '$work'/cnf/other/server-charset.cnf: no option file has an !includedir of '$work'/cnf/other"],{"character-set-server":"utf8mb4","collation-server":"utf8mb4_bin"}]'
[ "$r" = "$want" ] && ok "mariadb_server_options() reads the files in the server's order (!includedir's *.cnf sorted, !include where it stands, a line after the !includedir last), the server's groups only, '_' as '-', no loose-; the overrides name the file and line read after the drop-in, or a drop-in the server doesn't read" \
    || { bad "option file reading"; echo "     got:    $r"; echo "     wanted: $want"; }

# Only the server's own version groups count (review 86-4): [mariadb-10.3] for 10.3, not for 10.11
r=$(php -r 'require "charset.php"; $f = function ($v) use ($argv) { return array_map(function ($x) use ($argv) { return str_replace($argv[1] . "/cnf/", "", $x["file"]) . ":" . $x["line"]; }, mariadb_server_options([$argv[1] . "/cnf/my.cnf"], [], $v)); };
    echo json_encode([$f("10.11"), $f("10.3"), mariadb_major_minor("10.11.6-MariaDB-log"), mariadb_major_minor("10.3.39-MariaDB"), mariadb_major_minor("")], JSON_UNESCAPED_SLASHES);' $work)
want='[["d/b.cnf:2","extra:2","my.cnf:5"],["d/a.cnf:4","d/b.cnf:2","extra:2","my.cnf:5"],"10.11","10.3",null]'
[ "$r" = "$want" ] && ok "with the server's version, a group of another version ([mariadb-10.3] on 10.11) is not read; mariadb_major_minor() reads VERSION()" \
    || { bad "version groups"; echo "     got:    $r"; echo "     wanted: $want"; }

# -- a dry run: what it would do, nothing changed
out=$($T --server-default 2>&1); rc=$?
[ $rc = 0 ] && echo "$out" | grep -q "server default now: latin1 latin1_swedish_ci" && echo "$out" | grep -q "to write $DROPIN" \
    && echo "$out" | grep -q "collation-server     = utf8mb4_unicode_ci" && echo "$out" | grep -q "then: systemctl restart mariadb" \
    && echo "$out" | grep -q "dry run: nothing was changed" && [ ! -e $DROPIN ] && [ ! -e $work/systemctl.log ] \
    && ok "a dry run shows the server's default, the file and its text, and the restart, and changes nothing" || { bad "dry run (exit $rc)"; echo "$out" | sed 's/^/     /'; }

# -- an option file read after the drop-in sets another default: refused, nothing changed
printf '[mysqld]\ncharacter-set-server = latin1\n' > /etc/my.cnf.d/zz-site.cnf
out=$($T --server-default --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "/etc/my.cnf.d/zz-site.cnf line 2 (\[mysqld\]) sets character-set-server = latin1, and the server reads it after $DROPIN" \
    && echo "$out" | grep -q "nothing was changed" && [ ! -e $DROPIN ] && [ ! -e $work/systemctl.log ] \
    && ok "a later option file with another default is named, file and line, and nothing is changed" || { bad "a later option file (exit $rc)"; echo "$out" | sed 's/^/     /'; }
rm /etc/my.cnf.d/zz-site.cnf
# A later file's group for another MariaDB version is not the server's (86-4); its own version's group is
VER=$(Q "SELECT VERSION()" | grep -oE '^[0-9]+\.[0-9]+')
OTHER=10.3; [ "$VER" = 10.3 ] && OTHER=10.11
printf '[mariadb-%s]\ncharacter-set-server = latin1\n' $OTHER > /etc/my.cnf.d/zz-old.cnf
out=$($T --server-default 2>&1); rc=$?
[ $rc = 0 ] && ! echo "$out" | grep -q zz-old.cnf && echo "$out" | grep -q "dry run: nothing was changed" \
    && ok "a later [mariadb-$OTHER] group, which this $VER server doesn't read, neither refuses nor is listed" || { bad "another version's group (exit $rc)"; echo "$out" | sed 's/^/     /'; }
my_print_defaults --mysqld | grep -q 'character-set-server=latin1' && bad "(my_print_defaults reads [mariadb-$OTHER] here)" || ok "... as my_print_defaults --mysqld doesn't read it either"
printf '[mariadb-%s]\ncharacter-set-server = latin1\n' $VER > /etc/my.cnf.d/zz-old.cnf
out=$($T --server-default --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "/etc/my.cnf.d/zz-old.cnf line 2 (\[mariadb-$VER\]) sets character-set-server = latin1" && [ ! -e $DROPIN ] \
    && ok "... while its own version's group [mariadb-$VER] is refused" || { bad "its own version's group (exit $rc)"; echo "$out" | sed 's/^/     /'; }
rm /etc/my.cnf.d/zz-old.cnf
printf '[mariadb]\ncollation_server=latin1_bin\n' >> /etc/my.cnf
out=$($T --server-default --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "/etc/my.cnf line [0-9]* (\[mariadb\]) sets collation-server = latin1_bin" && [ ! -e $DROPIN ] \
    && ok "... also a line of /etc/my.cnf after its !includedir" || { bad "a line after the !includedir (exit $rc)"; echo "$out" | sed 's/^/     /'; }
cp $work/my.cnf.orig /etc/my.cnf

# -- another client running a statement: refused
mysql --no-defaults -h127.0.0.1 -ucstest -pcs -e 'SELECT SLEEP(30)' > /dev/null 2>&1 &
sleeper=$!
sleep 2
out=$($T --server-default --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "another client is running a statement (cstest@" && [ ! -e $DROPIN ] && [ ! -e $work/systemctl.log ] \
    && ok "another client running a statement: refused, nothing changed" || { bad "a busy server (exit $rc)"; echo "$out" | sed 's/^/     /'; }
kill $sleeper 2>/dev/null; wait $sleeper 2>/dev/null
Q "KILL QUERY $(Q "SELECT ID FROM information_schema.PROCESSLIST WHERE INFO LIKE 'SELECT SLEEP%'" | head -1)" > /dev/null 2>&1

# -- not root: refused
useradd -m us3 2>/dev/null
cp -R $work/utils $work/utils-us3; chown -R us3: $work/utils-us3
out=$(cd $work/utils-us3 && runuser -u us3 -- php uslims_charset.php --server-default --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "run it as root" && [ ! -e $DROPIN ] && ok "--apply as another account than root is refused" || { bad "not root (exit $rc)"; echo "$out" | sed 's/^/     /'; }

# -- a restart that fails: the file is put back (here: none) and MariaDB restarted with it
touch $work/restart.fails
out=$($T --server-default --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "systemctl restart mariadb failed" && echo "$out" | grep -q "$DROPIN taken away again, as it was; MariaDB restarted with it" \
    && [ ! -e $DROPIN ] && [ "$(grep -c '^restart mariadb' $work/systemctl.log)" = 2 ] \
    && [ "$(Q 'SELECT @@character_set_server')" = latin1 ] \
    && ok "a failed restart: the file is taken away again and MariaDB restarted with the old default" || { bad "a failed restart (exit $rc)"; echo "$out" | sed 's/^/     /'; cat $work/systemctl.log; }
rm -f $work/systemctl.log

# -- a failed restart with a drop-in already there, root's and mode 600 (86-5): its text, owner and mode put back, and said so
printf '[mysqld]\ncharacter-set-server = utf8mb4\ncollation-server = utf8mb4_general_ci\n' > $DROPIN
chmod 600 $DROPIN
cp -p $DROPIN $work/dropin.600
touch $work/restart.fails
out=$($T --server-default --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "$DROPIN put back as it was (its text, owner and mode 600); MariaDB restarted with it" \
    && cmp -s $DROPIN $work/dropin.600 && [ "$(stat -c '%a %U:%G' $DROPIN)" = "600 root:root" ] \
    && ok "a failed restart puts an existing drop-in back with its text, owner and mode 600, and says so" \
    || { bad "a failed restart over a mode-600 drop-in (exit $rc): now $(stat -c '%a %U:%G' $DROPIN)"; echo "$out" | sed 's/^/     /'; }
rm -f $DROPIN $work/systemctl.log
systemctl restart mariadb
for i in $(seq 1 60); do Q 'SELECT 1' > /dev/null 2>&1 && break; sleep 1; done
rm -f $work/systemctl.log

# -- a drop-in that is a symbolic link, to a mode-600 file, or a directory (86-6): refused before anything is changed,
# in the dry run and with --apply (a failed restart armed): the link, the file it names and the server as they were
mkdir -p /etc/charset-managed
printf '[mysqld]\ncharacter-set-server = utf8mb4\ncollation-server = utf8mb4_general_ci\n' > /etc/charset-managed/server-charset.cnf
chmod 600 /etc/charset-managed/server-charset.cnf
cp -p /etc/charset-managed/server-charset.cnf $work/managed.600
ln -s /etc/charset-managed/server-charset.cnf $DROPIN
backups=$(ls -d /home/us3/lims/etc/uslims_charset-backup-* 2>/dev/null | wc -l)
out=$($T --server-default 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "ERROR: $DROPIN is a symbolic link (to /etc/charset-managed/server-charset.cnf), not a file" \
    && echo "$out" | grep -q "Replace it with a regular file, or remove it, then run this again (nothing was changed)" && ! echo "$out" | grep -q "to replace" \
    && ok "a dry run refuses a drop-in that is a symbolic link, naming what it points to, and exits 1" || { bad "a symbolic link, dry run (exit $rc)"; echo "$out" | sed 's/^/     /'; }
touch $work/restart.fails
out=$($T --server-default --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "ERROR: $DROPIN is a symbolic link" && [ -L $DROPIN ] && [ "$(readlink $DROPIN)" = /etc/charset-managed/server-charset.cnf ] \
    && cmp -s /etc/charset-managed/server-charset.cnf $work/managed.600 && [ "$(stat -c '%a %U:%G' /etc/charset-managed/server-charset.cnf)" = "600 root:root" ] \
    && [ ! -e $work/systemctl.log ] && [ "$(ls -d /home/us3/lims/etc/uslims_charset-backup-* 2>/dev/null | wc -l)" = "$backups" ] \
    && ok "... and --apply refuses it too: the link, the file it names (text, owner, mode 600) and the server as they were, nothing saved" \
    || { bad "a symbolic link, --apply (exit $rc): now $(stat -c '%F %a' $DROPIN)"; echo "$out" | sed 's/^/     /'; }
rm -f $DROPIN; rm -rf /etc/charset-managed
mkdir $DROPIN
out=$($T --server-default --apply 2>&1); rc=$?
[ $rc = 1 ] && echo "$out" | grep -q "ERROR: $DROPIN is a directory, not a file" && [ -d $DROPIN ] && [ ! -e $work/systemctl.log ] \
    && ok "a directory where the drop-in goes is refused too" || { bad "a directory (exit $rc)"; echo "$out" | sed 's/^/     /'; }
rmdir $DROPIN; rm -f $work/restart.fails

# -- --apply: written, MariaDB restarted, the default checked
out=$($T --server-default --apply 2>&1); rc=$?
[ $rc = 0 ] && echo "$out" | grep -q "wrote $DROPIN" && echo "$out" | grep -q "MariaDB restarted; the server's default is now utf8mb4 with utf8mb4_unicode_ci" \
    && ok "--apply writes the file, restarts MariaDB and says the default is the standard" || { bad "--apply (exit $rc)"; echo "$out" | sed 's/^/     /'; }
[ "$(cat $DROPIN)" = "$(printf '[mysqld]\ncharacter-set-server = utf8mb4\ncollation-server     = utf8mb4_unicode_ci')" ] && [ "$(stat -c '%a %U' $DROPIN)" = "644 root" ] \
    && ok "... the README's file, mode 644, root's" || { bad "the file:"; ls -l $DROPIN; cat $DROPIN; }
[ "$(Q 'SELECT @@character_set_server, @@collation_server')" = "utf8mb4	utf8mb4_unicode_ci" ] && ok "... and the server's default is utf8mb4 with utf8mb4_unicode_ci" || bad "the server's default is $(Q 'SELECT @@character_set_server, @@collation_server')"
[ "$(grep -c '^restart mariadb' $work/systemctl.log)" = 1 ] && ok "... restarted once" || bad "restarts: $(cat $work/systemctl.log)"
my_print_defaults --mysqld | grep -q -- '--character-set-server=utf8mb4' && ok "... which MariaDB reads from its option files" || bad "my_print_defaults: $(my_print_defaults --mysqld)"

# -- a rerun: nothing to do
rm -f $work/systemctl.log
out=$($T --server-default --apply 2>&1); rc=$?
[ $rc = 0 ] && echo "$out" | grep -q "nothing to do" && ! grep -q restart $work/systemctl.log 2>/dev/null \
    && ok "a rerun has nothing to do and restarts nothing" || { bad "rerun (exit $rc)"; echo "$out" | sed 's/^/     /'; }

# -- a file of another text is saved, then replaced
printf '[mysqld]\ncharacter-set-server = utf8mb4\ncollation-server = utf8mb4_general_ci\n' > $DROPIN
systemctl restart mariadb
for i in $(seq 1 60); do Q 'SELECT 1' > /dev/null 2>&1 && break; sleep 1; done
out=$($T --server-default --apply 2>&1); rc=$?
saved=$(ls -d /home/us3/lims/etc/uslims_charset-backup-*/server-charset.cnf 2>/dev/null | head -1)
[ $rc = 0 ] && [ -n "$saved" ] && grep -q utf8mb4_general_ci "$saved" && [ "$(stat -c %a "$saved")" = 600 ] && grep -q utf8mb4_unicode_ci $DROPIN \
    && [ "$(Q 'SELECT @@collation_server')" = utf8mb4_unicode_ci ] \
    && ok "a file with another text is saved outside the option directories, mode 600, then replaced" || { bad "replace (exit $rc)"; echo "$out" | sed 's/^/     /'; }
rm -f $DROPIN

# -- the README and uslims_upgrade.php name the tool, not a hand edit
grep -q "php uslims_charset.php --server-default --apply" /repo/README.md && ! grep -q "printf '\[mysqld\]" /repo/README.md \
    && ok "README.md's step 8 names the tool, with no hand-written drop-in" || bad "README.md step 8"
grep -q "php uslims_charset.php --server-default, then with --apply" /repo/uslims_upgrade.php \
    && ok "uslims_upgrade.php's refusal names it too" || bad "uslims_upgrade.php's step 8 refusal"

[ $fail = 0 ] && echo "charset server default: all passed" || echo "charset server default: FAILURES"
exit $fail
