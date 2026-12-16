#!/bin/bash
# Run by tests/run.sh inside a test container, as root: the tool moves files other accounts own into
# ~us3/lims/etc, and step 7 writes /etc/httpd/conf.d and the test starts httpd to fetch files from it.
# Backup copies of credential files in the web root (ultrascan-tickets#1448): webroot_backups.php's name
# rule and Apache rule reader, uslims_webroot_backups.php, and uslims_upgrade.php steps 7 and 10, each
# step run alone, as upgrade_heartbeat_cron_test.sh runs step 6.
set -u
repo=/repo
tool=$repo/uslims_webroot_backups.php
fixture=$(mktemp -d)
trap 'httpd -k stop > /dev/null 2>&1; rm -rf "$fixture"' EXIT
cd "$fixture"

fail=0
ok()    { echo "ok   $1"; }
bad()   { echo "FAIL $1"; fail=1; }
has()   { grep -qF -- "$1" output && ok "$2" || { bad "$2"; echo "     wanted: $1"; sed 's/^/     got: /' output; }; }
hasnt() { grep -qF -- "$1" output && { bad "$2"; sed 's/^/     got: /' output; } || ok "$2"; }
# Every file under $1 with its type, owner, mode, time and contents: a snapshot to compare.
snap()  { find "$1" -printf '%P %y %u:%g %m %T@ %l\n' | sort; find "$1" -type f -exec sha256sum {} + | sort; }
# The same for the named paths under $W, one line each.
state() { local f; for f; do
    if [ -L "$W/$f" ]; then echo "$f link $(readlink "$W/$f")"
    else echo "$f $(stat -c '%F %U:%G %a %Y %s' "$W/$f") $(sha256sum < "$W/$f")"; fi
done; }
TAB=$'\t'

# A value that stands for a password: no output may show it.
SECRET='Pa55-w0rd-1448-never-printed'
W=/srv/www/htdocs
ETC=/home/us3/lims/etc
id us3 > /dev/null 2>&1 || useradd -m -d /home/us3 us3
mkdir -p $ETC && chown -R us3:us3 /home/us3/lims

# ------------------------------------------------------------------ the name rule (pure)

cases=(
    'config.php~=served' '#config.php#=served' '.config.php.swp=served' '.config.php.swo=served'
    'config.php.bak=served' 'config.php.orig=served' 'config.php.save=served' 'config.php.swp=served'
    'config.php.20250102=served' 'config.php-2025-01-02=served' 'config.php.1=served' 'config.php.~1~=served'
    'config.php-save=served' 'config.phps=served' 'CONFIG.PHP.BAK=served' 'global_config.php~=served'
    'global_config.php.bak=served' 'global_config.php.template~=served' 'listen-config.php.save=served'
    'uslims3_A.config.php.legacy-20250102101010=served' 'config.php.base-overlay-candidate~=served'
    'airavata-client-properties.ini~=served' 'airavata-client-properties.ini.bak=served'
    '#airavata-client-properties.ini#=served' '.airavata-client-properties.ini.swp=served' '.user.ini~=served'
    'config.php.old.php=executed' 'config.ini.php=executed' 'config.php.bak.phtml=served' 'config.php.bak.phar=served'
    'CONFIG.PHP.OLD.PHP=served'
    'config.php=-' 'global_config.php=-' 'listen-config.php=-' 'airavata-client-properties.ini=-'
    'config.php.template=-' 'global_config.php.template=-' 'priority_config.php.template=-'
    'config.php.base-overlay-candidate=-' 'index.php~=-' 'queue_setup_1.php~=-' 'jquery.init.js=-'
    '#notes#=-' '.index.php.swp=-' '.#config.php=-'
)
names=()
for c in "${cases[@]}"; do names+=("${c%=*}"); done
r=$(php -r 'require "/repo/webroot_backups.php"; $o = [];
    foreach (array_slice($argv, 1) as $n) { $k = webroot_backup_kind($n); $o[] = "$n=" . ($k === "" ? "-" : $k); }
    echo implode(" ", $o);' "${names[@]}")
[ "$r" = "${cases[*]}" ] \
    && ok "webroot_backup_kind(): every backup name of config.php, global_config.php, listen-config.php and .ini is served; with Apache's handler not known only .php-ending copies run (not .phtml, .phar or .PHP); live files, templates and other files are not backups" \
    || { bad "webroot_backup_kind()"; echo "     got:    $r"; echo "     wanted: ${cases[*]}"; }
# With Apache's PHP handler known: a copy runs only where a handler section takes its name, in that directory
kind() { php -r 'require "/repo/webroot_backups.php"; $o = [];
    foreach (array_slice($argv, 3) as $n) { $k = webroot_backup_kind($n, json_decode($argv[1], true), $argv[2]); $o[] = "$n=" . ($k === "" ? "-" : $k); }
    echo implode(" ", $o);' "$@"; }
r=$(kind '[["\\.php$",[]]]' /srv/www/htdocs/uslims3 config.php.old.php config.php.bak.phtml config.php.bak.phar config.php~)
[ "$r" = "config.php.old.php=executed config.php.bak.phtml=served config.php.bak.phar=served config.php~=served" ] \
    && ok "... a handler for \.php\$ only (the LIMS image): .phtml and .phar copies are served" || bad "kind with \.php\$: $r"
r=$(kind '[["\\.(php|phar)$",[]]]' /srv/www/htdocs config.php.bak.phar config.php.bak.phtml)
[ "$r" = "config.php.bak.phar=executed config.php.bak.phtml=served" ] && ok "... RHEL's \.(php|phar)\$: a .phar copy runs, a .phtml one is served" || bad "kind with php|phar: $r"
r=$(kind '[]' /srv/www/htdocs config.php.old.php)
[ "$r" = "config.php.old.php=served" ] && ok "... no PHP handler in Apache at all: a .php copy is served" || bad "kind with no handler: $r"
r=$(kind '[["\\.php$",[["directory","/srv/www/htdocs/uslims3"]]]]' /srv/www/htdocs/common config.php.old.php)
[ "$r" = "config.php.old.php=served" ] && ok "... a handler in a <Directory> that leaves the copy's directory out does not count" || bad "kind with a directory handler: $r"

# ------------------------------------------------------------------ the Apache rule reader (pure)

# The conf on stdin as the only file Apache reads (or as included from main.conf, with $INCLUDE_FROM as its
# text holding the Include line; @INC@ is the included file), with the modules in $MODULES loaded.
deny() {
    cat > "$fixture/t.conf"
    local dump="Included configuration files:"$'\n'"  (*) $fixture/t.conf"
    if [ -n "${INCLUDE_FROM:-}" ]; then
        printf '%s\n' "${INCLUDE_FROM//@INC@/$fixture/t.conf}" > "$fixture/main.conf"
        local at; at=$(grep -n 'Include' "$fixture/main.conf" | head -1 | cut -d: -f1)
        dump="Included configuration files:"$'\n'"  (*) $fixture/main.conf"$'\n'"    ($at) $fixture/t.conf"
    fi
    php -r 'require "/repo/webroot_backups.php";
        $facts = apache_backup_facts(apache_files_sections($argv[2]), $argv[3] === "-" ? null : explode(" ", $argv[3]));
        echo apache_denying_files($facts, $argv[1]) ? "yes" : "no";' "$1" "$dump" "${MODULES:-authz_core_module ssl_module}"
}
ours=$(php -r 'require "/repo/webroot_backups.php"; echo webroot_deny_backups_conf("/srv/www/htdocs/");')
full='"(?i)(^#|#$|~$|\.(bak|orig|save|swp)$)"'
check_deny() { # $1 wanted, $2 web root, $3 description; the conf text on stdin
    local got; got=$(deny "$2")
    [ "$got" = "$1" ] && ok "the Apache reader: $3" || bad "the Apache reader: $3 (got $got)"
}
echo "$ours" | check_deny yes $W "the conf step 7 installs refuses them under its web root"
echo "$ours" | check_deny no /var/www/html "... and not under another"
echo "$ours" | grep -q '<Directory "/srv/www/htdocs">' && ok "webroot_deny_backups_conf() drops a trailing slash from the web root" || bad "webroot_deny_backups_conf() web root"
printf '<FilesMatch %s>\n  Require all denied\n</FilesMatch>\n' "$full" | check_deny yes $W "a rule outside any <Directory>"
printf '<FilesMatch "(^#|#$|~$)">\n  Require all denied\n</FilesMatch>\n' | check_deny no $W "a rule for ~ and # only leaves .bak and the rest served"
# A rule for config.php's backup names alone: it refuses every config.php probe, so only knowing the
# general rule tells it from that one, and it leaves airavata-client-properties.ini.bak served
limited='"(?i)^(#config\.php#?|config\.php(#|~|\.(bak|orig|save|swp))|\.config\.php\.swp)$"'
printf '<FilesMatch %s>\n  Require all denied\n</FilesMatch>\n' "$limited" | check_deny no $W "a rule limited to config.php's backup names does not count"
r=$(php -r 'require "/repo/webroot_backups.php"; $x = $argv[1]; $ok = 1;
    foreach (["config.php~", "#config.php#", "#config.php", "config.php#", "config.php.bak", "config.php.orig", "config.php.save", ".config.php.swp"] as $n) $ok &= preg_match("\x01$x\x01", $n);
    echo $ok, preg_match("\x01$x\x01", "airavata-client-properties.ini.bak");' "$(php -r 'echo substr($argv[1], 1, -1);' "$limited")")
[ "$r" = 10 ] && ok "... though it refuses every config.php backup name, and not airavata-client-properties.ini.bak" || bad "the limited rule: $r"
printf '<FilesMatch "(^#|#$|~$|\\.(bak|orig|save|swp)$)">\n  Require all denied\n</FilesMatch>\n' | check_deny no $W "nor the general rule without (?i), which leaves .BAK served"
printf '<FilesMatch %s>\n  Require all granted\n</FilesMatch>\n' "$full" | check_deny no $W "Require all granted"
printf '#<FilesMatch %s>\n#  Require all denied\n#</FilesMatch>\n' "$full" | check_deny no $W "a commented-out rule"
printf '<Directory "/srv/www/htdocs/uslims3">\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</Directory>\n' "$full" | check_deny no $W "a rule for a directory below the web root only"
printf '<Directory />\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</Directory>\n' "$full" | check_deny yes $W "a rule for /"
printf '<DirectoryMatch "^/srv/www">\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</DirectoryMatch>\n' "$full" | check_deny yes $W "a rule in a <DirectoryMatch> that matches the web root"
printf '<Directory "/srv/www/htdocs">\n<Files ~ %s>\nOrder allow,deny\nDeny from all\n</Files>\n</Directory>\n' "$full" | check_deny yes $W "<Files ~> with 2.2's Deny from all"
printf '<VirtualHost *:443>\n<Directory "/srv/www/htdocs">\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</Directory>\n</VirtualHost>\n' "$full" | check_deny no $W "a rule inside a <VirtualHost> refuses them for that virtual host only: not counted"
printf '<VirtualHost *:8080>\nDocumentRoot /srv/other\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</VirtualHost>\n' "$full" | check_deny no $W "... nor one in another virtual host with its own document root"
INCLUDE_FROM=$'<VirtualHost *:443>\n  Include @INC@\n</VirtualHost>' check_deny no $W "... nor the conf step 7 installs, when it is included inside a <VirtualHost>" <<< "$ours"
INCLUDE_FROM=$'ServerRoot /etc/httpd\nInclude @INC@' check_deny yes $W "... which counts when included outside any" <<< "$ours"
printf '<IfModule mod_ssl.c>\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</IfModule>\n' "$full" | check_deny yes $W "a rule inside <IfModule> of a loaded module"
printf '<IfModule mod_ssl.c>\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</IfModule>\n' "$full" | MODULES=authz_core_module check_deny no $W "... not of one that is not loaded"
printf '<IfModule !nosuch_module>\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</IfModule>\n' "$full" | check_deny yes $W "... <IfModule !module> of one that is not loaded"
printf '<IfModule mod_ssl.c>\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</IfModule>\n' "$full" | MODULES=- check_deny no $W "... and none when the loaded modules are not known"
printf '<IfDefine LIMS>\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</IfDefine>\n' "$full" | check_deny no $W "a rule inside <IfDefine>, which depends on how Apache is started"
printf '<If "%%{HTTP_HOST} == \x27a\x27">\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</If>\n' "$full" | check_deny no $W "... <If>"
printf '<Location /uslims3>\n<FilesMatch %s>\nRequire all denied\n</FilesMatch>\n</Location>\n' "$full" | check_deny no $W "... <Location>"
printf '<FilesMatch %s>\nRequire all denied\nRequire ip 10.0.0.0/8\n</FilesMatch>\n' "$full" | check_deny no $W "Require all denied beside a Require that lets some requests in"
printf '<FilesMatch %s>\n<RequireAny>\nRequire all denied\n</RequireAny>\n</FilesMatch>\n' "$full" | check_deny no $W "a Require inside a nested <RequireAny>"
printf '<FilesMatch \\\n  %s>\n  Require all denied\n</FilesMatch>\n' "$full" | check_deny yes $W "a <FilesMatch> line continued with a backslash"
printf '<FilesMatch ".*">\n  Require all denied\n</FilesMatch>\n' | check_deny no $W "a rule that refuses every file is not the backup rule"

# PHP's handler as the reader takes it from a conf on stdin: the kinds of the names after the directory
php_of() {
    cat > "$fixture/p.conf"
    php -r 'require "/repo/webroot_backups.php"; $o = [];
        $facts = apache_backup_facts(apache_files_sections("  (*) " . $argv[1]), ["proxy_fcgi_module"]);
        foreach (array_slice($argv, 3) as $n) { $k = webroot_backup_kind($n, $facts["php"], $argv[2]); $o[] = "$n=" . ($k === "" ? "-" : $k); }
        echo implode(" ", $o);' "$fixture/p.conf" "$@"
}
fpm='"proxy:unix:/run/php-fpm/www.sock|fcgi://localhost"'
r=$(printf '<IfModule !mod_php7.c>\n<FilesMatch \\.(php|phar)$>\nSetHandler %s\n</FilesMatch>\n</IfModule>\n' "$fpm" | php_of $W config.php.old.php config.php.bak.phar config.php.bak.phtml)
[ "$r" = "config.php.old.php=executed config.php.bak.phar=executed config.php.bak.phtml=served" ] \
    && ok "PHP's handler, read from RHEL's php.conf: .php and .phar copies run, a .phtml one is served" || bad "PHP's handler from php.conf: $r"
r=$(printf '<VirtualHost *:443>\n<FilesMatch \\.php$>\nSetHandler application/x-httpd-php\n</FilesMatch>\n</VirtualHost>\n' | php_of $W config.php.old.php)
[ "$r" = "config.php.old.php=served" ] && ok "... a handler inside a <VirtualHost> is that virtual host's alone: a .php copy is served" || bad "handler in a vhost: $r"
r=$(printf '<FilesMatch \\.php$>\nSetHandler application/x-httpd-php-source\n</FilesMatch>\n' | php_of $W config.php.old.php)
[ "$r" = "config.php.old.php=served" ] && ok "... and php-source, which shows the source, runs nothing" || bad "php-source handler: $r"

# ------------------------------------------------------------------ the tool

# A copy of a config file, holding the stand-in password, with an owner, a mode and a time.
mk() { # path [owner [mode]]
    mkdir -p "$(dirname "$1")"
    printf '<?php\n$dbpasswd = "%s";\n' "$SECRET" > "$1"
    chown "${2:-root:root}" "$1"; chmod "${3:-644}" "$1"; touch -d '2026-12-01 10:00:00' "$1"
}
moves=(
    uslims3/uslims3_A/config.php~ 'uslims3/uslims3_A/#config.php#' uslims3/uslims3_A/.config.php.swp
    uslims3/uslims3_A/config.php.bak uslims3/uslims3_A/config.php.orig uslims3/uslims3_A/config.php.save
    uslims3/uslims3_A/config.php.20250102 uslims3/uslims3_A/config.php.1 'uslims3/uslims3_A/config.php.~1~'
    uslims3/uslims3_A/uslims3_A.config.php.legacy-20250102101010 'uslims3/uslims3_A/config.php old copy'
    uslims3/config.php~ common/global_config.php~ common/global_config.php.template~
    common/class/ultrascan-airavata-bridge/airavata-client-properties.ini~
    common/class/ultrascan-airavata-bridge/airavata-client-properties.ini.bak
    uslims3/uslims3_A/data/deep/listen-config.php.save uslims3/uslims3_A/config.php.bak.phtml uslims3/uslims3_A/config.php.bak.phar
    uslims3/uslims3_A/CONFIG.PHP.OLD.PHP linked/config.php.bak linked/deeper/global_config.php~
)
stays=(
    uslims3/config.php uslims3/uslims3_A/config.php uslims3/uslims3_B/config.php common/global_config.php
    common/global_config.php.template uslims3/uslims3_A/config.php.template
    common/class/ultrascan-airavata-bridge/airavata-client-properties.ini uslims3/uslims3_A/config.php.old.php
    uslims3/uslims3_A/queue_setup_1.php~ uslims3/uslims3_A/.git/config.php~ uslims3/uslims3_A/config.php.d/x
    uslims3/uslims3_A/js/jquery.init.js linked/config.php
)
# Apache's PHP handler as the LIMS image has it: names ending in .php only, through php-fpm
cat > /etc/httpd/conf.d/php.conf <<'CONFEOF'
<FilesMatch \.php$>
    SetHandler "proxy:unix:/run/php-fpm/www.sock|fcgi://localhost"
</FilesMatch>
CONFEOF
# linked/ is a link to a directory outside the web root, which Apache follows; uslims3/self leads back
# into the web root, which is scanned once
rm -rf $W /srv/linked-1448; mkdir -p $W/uslims3 /srv/linked-1448
ln -s /srv/linked-1448 $W/linked; ln -s .. $W/uslims3/self
for f in "${moves[@]}" "${stays[@]}"; do mk "$W/$f"; done
chown apache:apache "$W/uslims3/uslims3_A/config.php~"; chmod 640 "$W/uslims3/uslims3_A/config.php~"
chown us3:apache "$W/common/global_config.php~"; chmod 600 "$W/common/global_config.php~"
ln -s ../uslims3_A/config.php "$W/uslims3/uslims3_B/link.config.php.bak"; moves+=(uslims3/uslims3_B/link.config.php.bak)
touch -h -d '2020-01-02 10:00:00' "$W/uslims3/uslims3_B/link.config.php.bak"
ln -s user@host.1234 "$W/uslims3/uslims3_A/.#config.php"; stays+=('uslims3/uslims3_A/.#config.php')
mkdir -p orig && (cd $W && cp -a --parents "${moves[@]}" "$fixture/orig/")
snap $W > snap.before
state "${stays[@]}" > stays.before

# No option, two modes, a bad option
php $tool > output 2>&1; rc=$?
[ $rc = 1 ] && has "usage: $tool" "no option: the help, exit 1" || bad "no option exited $rc"
php $tool --check --apply > output 2>&1 && bad "--check --apply accepted" || has "cannot be combined" "--check with --apply is refused"
php $tool --apply --www /nonexistent > output 2>&1 && bad "a missing web root accepted" || has "no web root at /nonexistent" "a missing web root is refused"

# --check
php $tool --check --www $W > output 2>&1; rc=$?
[ $rc = 1 ] && ok "--check exits 1 while copies are there" || bad "--check exited $rc"
missing=0; for f in "${moves[@]}"; do grep -qxF "  $W/$f" output || { missing=1; echo "     not listed: $f"; }; done
[ $missing = 0 ] && ok "--check lists every backup name: ~, #...#, .swp, .bak, .orig, .save, a date, a number, emacs' .~1~, .legacy-<time>, in a docroot, in common/, an .ini, deep in a data directory, a link, .phtml, .phar and .PHP copies the handler does not take, in a directory reached through a link" || bad "--check missed copies"
extra=0; for f in "${stays[@]}"; do grep -qxF "  $W/$f" output && { extra=1; echo "     listed: $f"; }; done
[ $extra = 0 ] && ok "... and none of the live files, the templates, a .php-ending copy PHP runs, another file's ~ copy, .git, a directory, an emacs lock link" || bad "--check listed files it must leave"
[ "$(grep -c "^  $W/" output)" = "${#moves[@]}" ] && ok "... each once (${#moves[@]}), uslims3/self leading back into the web root" || bad "--check listed $(grep -c "^  $W/" output) lines, wanted ${#moves[@]}"
hasnt "could not scan" "... with nothing left unscanned"
hasnt "$SECRET" "--check prints no password"
snap $W > snap.after; cmp -s snap.before snap.after && ok "--check changes nothing" || bad "--check changed the web root"
[ -z "$(ls $ETC)" ] && ok "... and makes no backup directory" || bad "--check made something in $ETC"

# --apply, refused without root
runuser -u us3 -- php $tool --apply --www $W > output 2>&1 && bad "--apply as us3 accepted" || has "you must be root" "--apply needs root"
snap $W > snap.after; cmp -s snap.before snap.after && ok "... and changes nothing" || bad "--apply as us3 changed the web root"

# --apply
php $tool --apply --www $W > output 2>&1; rc=$?
[ $rc = 0 ] && ok "--apply exits 0 once every copy is moved" || { bad "--apply exited $rc"; sed 's/^/     got: /' output; }
hasnt "$SECRET" "--apply prints no password"
dirs=( $ETC/webroot-backups-* ); dest=${dirs[0]}
[ ${#dirs[@]} = 1 ] && [ -d "$dest" ] && ok "one new directory: $(basename "$dest")" || bad "backup directories: ${dirs[*]}"
[ "$(stat -c '%a %U:%G' "$dest")" = "700 root:root" ] && ok "... mode 700, root's" || bad "backup directory is $(stat -c '%a %U:%G' "$dest")"
[ -z "$(find "$dest" -mindepth 1 -type d ! -perm 700)" ] && ok "... every directory in it 700" || bad "directories not 700: $(find "$dest" -mindepth 1 -type d ! -perm 700)"
gone=0; same=0
for f in "${moves[@]}"; do
    { [ -e "$W/$f" ] || [ -L "$W/$f" ]; } && { gone=1; echo "     still there: $f"; }
    a=$(stat -c '%F %U:%G %a %Y' "orig/$f"); b=$(stat -c '%F %U:%G %a %Y' "$dest/$f" 2>/dev/null)
    if [ -L "orig/$f" ]; then
        [ "$(readlink "orig/$f")" = "$(readlink "$dest/$f" 2>/dev/null)" ] && [ "$a" = "$b" ] || { same=1; echo "     link: $f: $a / $b"; }
    else
        [ "$a" = "$b" ] && cmp -s "orig/$f" "$dest/$f" || { same=1; echo "     differs: $f: $a / $b"; }
    fi
    grep -qF "moved: $W/$f" output || { same=1; echo "     not reported: $f"; }
done
[ $gone = 0 ] && ok "every copy left the web root" || bad "copies left in the web root"
[ $same = 0 ] && ok "... each at its path under the new directory, with its contents, owner, group, mode and time, a link as the link with its own time (2020-01-02)" || bad "moved copies differ"
state "${stays[@]}" > stays.after
cmp -s stays.before stays.after && [ "$(wc -l < stays.after)" = "${#stays[@]}" ] && ok "the live config.php files, global_config.php, the .ini, the templates and the other files are untouched" || { bad "files that stay changed"; diff stays.before stays.after; }
[ "$(stat -c %a "$dest/moved.txt")" = 600 ] && ok "moved.txt is 600" || bad "moved.txt is $(stat -c %a "$dest/moved.txt")"
listed=0; for f in "${moves[@]}"; do grep -qF "$W/$f$TAB" "$dest/moved.txt" || { listed=1; echo "     not in moved.txt: $f"; }; done
[ $listed = 0 ] && grep -qF "$W/uslims3/uslims3_A/config.php~${TAB}0640${TAB}apache:apache$TAB" "$dest/moved.txt" && ok "... listing each with its mode and owner" || bad "moved.txt"
! grep -qF "$SECRET" "$dest/moved.txt" && ok "... and no password" || bad "moved.txt holds the password"
has "none is left under $W" "--apply scans again and finds none left"
has "To put one back: mv $dest/<path> $W/<path>" "... and says how to put one back"

php $tool --apply --www $W > output 2>&1; rc=$?
[ $rc = 0 ] && has "  none" "a second --apply finds none and exits 0" || bad "second --apply exited $rc"
dirs=( $ETC/webroot-backups-* ); [ ${#dirs[@]} = 1 ] && ok "... and makes no second directory" || bad "second --apply made ${dirs[*]}"
php $tool --check --www $W > output 2>&1 && ok "--check exits 0 on a clean web root" || bad "--check on a clean web root exited non-zero"

# Another file system: rename() copies, then removes the original
W2=/dev/shm/htdocs-1448   # the container's own /dev/shm, a tmpfs of its own
mk "$W2/uslims3/config.php.bak" apache:apache 640; mk "$W2/uslims3/config.php"
cp -a "$W2/uslims3/config.php.bak" orig/x-fs.bak
if [ "$(stat -c %d $W2)" != "$(stat -c %d $ETC)" ]; then
    php $tool --apply --www $W2 > output 2>&1; rc=$?
    d=$(ls -d $ETC/webroot-backups-* | grep -v "^$dest\$")
    [ $rc = 0 ] && [ ! -e "$W2/uslims3/config.php.bak" ] && [ -f "$W2/uslims3/config.php" ] \
        && [ "$(stat -c '%U:%G %a %Y' orig/x-fs.bak)" = "$(stat -c '%U:%G %a %Y' "$d/uslims3/config.php.bak")" ] \
        && cmp -s orig/x-fs.bak "$d/uslims3/config.php.bak" \
        && ok "a copy on another file system moves with its contents, owner, mode and time" \
        || { bad "move across file systems (exit $rc)"; sed 's/^/     got: /' output; ls -l "$d/uslims3" 2>&1; }
    rm -rf "$d"
else
    echo "skip a move across file systems: /dev/shm is on the same device here"
fi
rm -rf "$W2"

# A directory the account cannot read: the scan says so and does not call the web root clean
mkdir -p $W/private && mk $W/private/config.php~ && chmod 700 $W/private
runuser -u us3 -- php $tool --check --www $W > output 2>&1; rc=$?
[ $rc = 1 ] && has "could not scan" "an unreadable directory is reported, exit 1" || { bad "unreadable directory: exit $rc"; sed 's/^/     got: /' output; }
hasnt "  none" "... and the web root is not called clean"
rm -rf $W/private

# A link to a directory this account cannot read is reported the same way
mkdir -p /srv/private-1448 && mk /srv/private-1448/config.php~ && chmod 700 /srv/private-1448 && ln -s /srv/private-1448 $W/private
runuser -u us3 -- php $tool --check --www $W > output 2>&1; rc=$?
[ $rc = 1 ] && has "could not scan: find: '$W/private" "a linked directory the account cannot read is reported, exit 1" || { bad "unreadable linked directory: exit $rc"; sed 's/^/     got: /' output; }
rm -rf $W/private /srv/private-1448

# A link that leads to a directory holding the web root is reported, not followed
ln -s /srv/www $W/up
php $tool --check --www $W > output 2>&1; rc=$?
[ $rc = 1 ] && has "could not scan: $W/up leads to /srv/www, which holds the web root; not scanned" "a link to a parent of the web root is reported, not followed, exit 1" || { bad "link to a parent: exit $rc"; sed 's/^/     got: /' output; }
rm -f $W/up

# Apache's configuration cannot be read: only names ending in .php count as run by PHP
echo 'BogusDirective x' > /etc/httpd/conf.d/zz-broken.conf
mk $W/uslims3/config.php.bak.phar; mk $W/uslims3/config.php.old.php
php $tool --check --www $W > output 2>&1
has "Apache's configuration could not be read (httpd -t failed: " "Apache's configuration does not load: the tool says so"
has "  $W/uslims3/config.php.bak.phar" "... and lists a .phar copy"
hasnt "  $W/uslims3/config.php.old.php" "... but not a .php one"
rm -f /etc/httpd/conf.d/zz-broken.conf
# RHEL's php.conf hands .phar names to PHP too: read from Apache, a .phar copy then stays
cp /etc/httpd/conf.d/php.conf lims-php.conf
printf '<IfModule !mod_php7.c>\n<FilesMatch \\.(php|phar)$>\n    SetHandler "proxy:unix:/run/php-fpm/www.sock|fcgi://localhost"\n</FilesMatch>\n</IfModule>\n' > /etc/httpd/conf.d/php.conf
php $tool --check --www $W > output 2>&1
hasnt "  $W/uslims3/config.php.bak.phar" "RHEL's php.conf (\\.(php|phar)\$): the tool leaves a .phar copy, which PHP runs"
cp lims-php.conf /etc/httpd/conf.d/php.conf
rm -f $W/uslims3/config.php.bak.phar $W/uslims3/config.php.old.php

# ------------------------------------------------------------------ uslims_upgrade.php step 7

mkdir -p backups bin
cp "$repo"/{utility,migrations,webroot_backups}.php .
cp -r "$repo/util" .
awk '
    /^step\( "7\. Apache/ { print "fixture_step:" }
    /^## -+ 8\. verify/ { print "echo \"STEP 7 FINISHED pending=$pending changes=$changes failures=$failures\\n\"; return;" }
    { print }
    /^require_once __DIR__ .*migrations.php/ { print "require __DIR__ . \"/setup.php\"; goto fixture_step;" }
    /^\$deny_conf = / { print "if ( getenv( \"FIXTURE_ENABLE\" ) !== false ) { $apache[ \"enable\" ] = getenv( \"FIXTURE_ENABLE\" ); }" }
    /^\$deny_conf = / { print "if ( getenv( \"FIXTURE_APACHE_ROOT\" ) !== false ) { $r = getenv( \"FIXTURE_APACHE_ROOT\" ); $apache = [ \"root\" => $r, \"conf\" => \"$r/conf-available/lims-csp.conf\", \"enable\" => \"a2enconf -q lims-csp\", \"disable\" => \"a2disconf -q lims-csp\", \"service\" => \"apache2\" ]; $deny_conf = \"$r/conf-available/lims-deny-backups.conf\"; }" }
' "$repo/uslims_upgrade.php" > step7.php
grep -q 'FIXTURE_ENABLE' step7.php && grep -q 'FIXTURE_APACHE_ROOT' step7.php || echo "FAIL fixture: no FIXTURE_ENABLE or FIXTURE_APACHE_ROOT hook in step7.php"
cat > setup.php <<'PHP'
<?php
require_once __DIR__ . '/webroot_backups.php';
$wwwpath = '/srv/www/htdocs';
$util_backup_dir = __DIR__ . '/backups';
$apply = in_array('--apply', $argv, true);
$skip_deny_backups = in_array('--skip-deny-backups', $argv, true);
$assume_yes = true;
$quiet = false;
$failures = $pending = $needs_input = $changes = $declined = 0;
PHP
# apachectl, failing configtest while lims-deny-backups.conf is there when $fixture/reject exists
cat > bin/apachectl <<SH
#!/bin/sh
[ "\$1" = configtest ] && [ -f $fixture/reject ] && [ -f /etc/httpd/conf.d/lims-deny-backups.conf ] && { echo "Syntax error on line 5 (test)" >&2; exit 1; }
[ "\$1" = configtest ] && [ -f $fixture/reject-deb ] && { echo "Syntax error on line 5 (test)" >&2; exit 1; }
exec /usr/sbin/apachectl "\$@"
SH
chmod +x bin/apachectl
# httpd, leaving lims-deny-backups.conf out of the files Apache lists as loaded while $fixture/hide exists
cat > bin/httpd <<SH
#!/bin/sh
if [ -f $fixture/hide ] && [ "\$*" = "-t -D DUMP_INCLUDES" ]; then
    /usr/sbin/httpd "\$@" | grep -v lims-deny-backups.conf; exit 0
fi
exec /usr/sbin/httpd "\$@"
SH
chmod +x bin/httpd
export PATH="$fixture/bin:$PATH"
CONF=/etc/httpd/conf.d/lims-deny-backups.conf
run() {
    rm -rf backups; mkdir backups
    php step7.php "$@" > output 2>&1
    grep -q 'STEP 7 FINISHED' output && ! grep -Eq 'PHP (Warning|Fatal|Notice|Deprecated)' output || { echo "     step 7 did not finish:"; sed 's/^/     /' output; }
}
# Serve the web root, so what Apache sends can be fetched
cat > /etc/httpd/conf.d/zz-test-docroot.conf <<CONFEOF
ServerName localhost
DocumentRoot "$W"
<Directory "$W">
  Require all granted
</Directory>
CONFEOF
httpd -k start
code() { curl -s -o body -w '%{http_code}' "http://127.0.0.1/$1"; }
fetched() { # $1 wanted code, $2 url path, $3 description
    local c; c=$(code "$2"); [ "$c" = "$1" ] && ok "$3" || bad "$3 (got $c)"
}
# common/ is a link to the checkout's real directory, as an operator may make it
rm -rf $W /srv/common-1448; mkdir -p $W /srv/common-1448; ln -s /srv/common-1448 $W/common
mk $W/uslims3/config.php; mk $W/uslims3/uslims3_A/config.php
mk $W/uslims3/uslims3_A/config.php~ apache:apache 640; mk "$W/uslims3/uslims3_A/#config.php#"; mk $W/uslims3/uslims3_A/.config.php.swp
mk $W/common/global_config.php.bak; mk $W/common/global_config.php.orig; mk $W/common/x.save; mk $W/uslims3/uslims3_A/config.php.20250102
mk $W/uslims3/uslims3_A/config.php.bak.phtml; mk $W/uslims3/uslims3_A/config.php.old.php
echo hello > $W/ok.txt; echo '<html></html>' > $W/index.html
# The rule, confined to another virtual host with its own document root
mkdir -p /srv/other-1448
printf 'Listen 8080\n<VirtualHost *:8080>\n  DocumentRoot /srv/other-1448\n  <FilesMatch %s>\n    Require all denied\n  </FilesMatch>\n</VirtualHost>\n' "$full" > /etc/httpd/conf.d/zz-vhost.conf
httpd -k graceful; sleep 2
fetched 200 uslims3/uslims3_A/config.php~ "before step 7, with the rule only in another virtual host, Apache serves config.php~"
grep -qF "$SECRET" body && ok "... as text, password and all" || bad "config.php~ body"
fetched 200 common/global_config.php.bak "... and global_config.php.bak in common/, through its link"
fetched 200 uslims3/uslims3_A/config.php.bak.phtml "... and a .phtml copy, which the PHP handler does not take"
grep -qF "$SECRET" body && ok "... as text" || bad ".phtml body"

run --check
has "[todo ] install $CONF so that Apache refuses every name under $W that ends in ~, .bak, .orig, .save or .swp, or starts or ends with # (/etc/httpd/conf.d/zz-vhost.conf refuses them only inside <VirtualHost *:8080>)" "--check lists the conf as a change: the rule in another virtual host does not count, and it says why"
has "[FAIL ] a backup of a credential file in the web root, which Apache sends as plain text: $W/uslims3/uslims3_A/config.php~" "... and FAILs each backup of a credential file"
has "[FAIL ] a backup of a credential file in the web root, which Apache sends as plain text: $W/common/global_config.php.bak" "... in common/, reached through its link, too"
has "[FAIL ] a backup of a credential file in the web root, which Apache sends as plain text: $W/uslims3/uslims3_A/config.php.bak.phtml" "... and the .phtml copy"
hasnt "$W/uslims3/uslims3_A/config.php.old.php" "... but not a .php copy, which the PHP handler takes"
has "[note ] move them out of the web root, into a directory only root can read, keeping their paths: php $fixture/uslims_webroot_backups.php --apply --www '$W'" "... naming the tool that moves them"
[ "$(grep -c 'a backup of a credential file in the web root' output)" = 7 ] && ok "... seven of them, common/ once though it is scanned as the web root's and as itself" || bad "FAIL count $(grep -c 'a backup of a credential file in the web root' output)"
has "failures=7" "... counted as failures"
hasnt "$SECRET" "... printing no password"
[ ! -e $CONF ] && ok "--check writes no conf" || bad "--check wrote $CONF"

run --apply
has "[ok   ] $CONF installed; httpd is not running, so it takes effect when it starts" "--apply installs it (systemd does not run httpd here)"
php -r 'require "/repo/webroot_backups.php"; echo webroot_deny_backups_conf("/srv/www/htdocs");' > want.conf
cmp -s want.conf $CONF && ok "... as webroot_deny_backups_conf() writes it" || { bad "conf contents"; diff want.conf $CONF; }
[ "$(stat -c %U $CONF)" = root ] && [ -z "$(find $CONF -perm /022)" ] && ok "... root's, writable by root only" || bad "conf is $(stat -c '%a %U' $CONF)"
! grep -qs lims-deny-backups backups/created.txt && ok "... and not in created.txt: a backout leaves it" || bad "created.txt lists it"
httpd -t > t.out 2>&1 && grep -q 'Syntax OK' t.out && ok "httpd -t: Syntax OK" || { bad "httpd -t"; cat t.out; }
has "failures=7" "the backups are still FAILs: step 7 does not move them"
httpd -k graceful; sleep 2
fetched 403 uslims3/uslims3_A/config.php~ "then Apache refuses config.php~"
fetched 403 uslims3/uslims3_A/%23config.php%23 "... #config.php#"
fetched 403 uslims3/uslims3_A/.config.php.swp "... .config.php.swp"
fetched 403 common/global_config.php.bak "... global_config.php.bak, through the link"
fetched 403 common/global_config.php.orig "... .orig"
fetched 403 common/x.save "... .save"
fetched 200 uslims3/uslims3_A/config.php.20250102 "... but not a dated copy, which only the scan finds"
fetched 200 uslims3/uslims3_A/config.php.bak.phtml "... nor the .phtml copy, which only the scan finds"
rm -f /etc/httpd/conf.d/zz-vhost.conf
fetched 200 ok.txt "... and still serves ordinary files"
fetched 200 index.html "... and the index"

run --apply
has "[ok   ] Apache already refuses backup file names under $W ($CONF)" "a rerun finds it"
has "changes=0" "... and changes nothing"

printf '<FilesMatch "(^#|#$|~$)">\n  Require all denied\n</FilesMatch>\n' > $CONF; cp $CONF minimal.conf
run --apply
has "[todo ] rewrite $CONF, which leaves some backup names served, so that Apache refuses" "a conf by that name that misses .bak and the rest is rewritten"
cmp -s want.conf $CONF && cmp -s minimal.conf backups/lims-deny-backups.conf && ok "... backing the old one up first" || bad "rewrite"

rm -f $CONF
printf '<FilesMatch %s>\n  Require all denied\n</FilesMatch>\n' "$full" > /etc/httpd/conf.d/zz-site.conf
run --apply
has "[ok   ] Apache already refuses backup file names under $W (/etc/httpd/conf.d/zz-site.conf)" "another file Apache loads with the rule is enough"
[ ! -e $CONF ] && ok "... and none is installed" || bad "installed $CONF next to zz-site.conf"
rm -f /etc/httpd/conf.d/zz-site.conf

# A rule for config.php's backup names alone: Apache refuses config.php~ but serves the .ini's .bak
printf '<Directory "%s">\n<FilesMatch %s>\n  Require all denied\n</FilesMatch>\n</Directory>\n' $W "$limited" > /etc/httpd/conf.d/zz-limited.conf
mk $W/common/class/airavata-client-properties.ini.bak
httpd -k graceful; sleep 2
fetched 403 uslims3/uslims3_A/config.php~ "with a rule limited to config.php's names, Apache refuses config.php~"
fetched 200 common/class/airavata-client-properties.ini.bak "... and serves airavata-client-properties.ini.bak"
run --check
has "[todo ] install $CONF so that Apache refuses every name" "step 7 does not count that rule: it installs the general one"
has "(/etc/httpd/conf.d/zz-limited.conf refuses only the names its own expression matches, so it does not count;" "... naming the rule and why"
run --apply
httpd -k graceful; sleep 2
fetched 403 common/class/airavata-client-properties.ini.bak "... and after --apply Apache refuses the .ini's .bak too"
rm -f /etc/httpd/conf.d/zz-limited.conf $W/common/class/airavata-client-properties.ini.bak $CONF

# Enabling the conf fails (as a2enconf can on Debian): no success, and the conf is taken out
FIXTURE_ENABLE='false lims-csp' run --apply
has "[FAIL ] false lims-deny-backups failed, so it was removed: exit 1" "a failed enable is a FAIL, not success"
[ ! -e $CONF ] && ok "... and the conf is taken out" || bad "the conf stayed after a failed enable"
hasnt "$CONF installed" "... with no word of it installed"

# configtest passes but Apache does not load the conf: no success either
touch hide
run --apply
has "[FAIL ] lims-deny-backups.conf is not in force for every request under $W, so it was removed: Apache does not load it" "a conf Apache does not load is a FAIL, read back from Apache's own list"
[ ! -e $CONF ] && ok "... and taken out" || bad "the inactive conf stayed"
cp minimal.conf $CONF
run --apply
has "[FAIL ] lims-deny-backups.conf is not in force for every request under $W, so it was put back as it was: Apache does not load it" "... a rewrite puts the old one back"
cmp -s minimal.conf $CONF && ok "... byte for byte" || bad "the old conf was not put back"
rm -f hide $CONF

# Debian's layout for step 7's conf (FIXTURE_APACHE_ROOT): conf-available, conf-enabled, and stand-ins for
# a2enconf and a2disconf that make and remove the link there as Debian's do, and for apache2ctl, which
# lists the confs enabled. The images are OL, so the rest of Apache stays the host's own.
DEB=$fixture/apache2; mkdir -p $DEB/conf-available $DEB/conf-enabled
printf 'IncludeOptional conf-enabled/*.conf\n' > $DEB/apache2.conf
cat > bin/a2enconf <<'SH'
#!/bin/sh
[ "$1" = -q ] && shift
[ -f "$FIXTURE_APACHE_ROOT/conf-available/$1.conf" ] || { echo "ERROR: Conf $1 does not exist!" >&2; exit 1; }
ln -sfn "../conf-available/$1.conf" "$FIXTURE_APACHE_ROOT/conf-enabled/$1.conf"
SH
cat > bin/a2disconf <<'SH'
#!/bin/sh
[ "$1" = -q ] && shift
rm -f "$FIXTURE_APACHE_ROOT/conf-enabled/$1.conf"
SH
cat > bin/apache2ctl <<'SH'
#!/bin/sh
case "$*" in
    "-t -D DUMP_INCLUDES")
        echo "Included configuration files:"; echo "  (*) $FIXTURE_APACHE_ROOT/apache2.conf"
        for f in "$FIXTURE_APACHE_ROOT"/conf-enabled/*.conf; do [ -e "$f" ] && echo "    (1) $f"; done ;;
    "-t -D DUMP_MODULES") printf 'Loaded Modules:\n core_module (static)\n authz_core_module (shared)\n' ;;
esac
exit 0
SH
chmod +x bin/a2enconf bin/a2disconf bin/apache2ctl
DCONF=$DEB/conf-available/lims-deny-backups.conf; DLINK=$DEB/conf-enabled/lims-deny-backups.conf
deb() { FIXTURE_APACHE_ROOT=$DEB run "$@"; }
deb --apply
has "[ok   ] $DCONF installed; apache2 is not running, so it takes effect when it starts" "Debian layout: step 7 writes the conf in conf-available, enables it, and reads it back in force through conf-enabled"
[ -L $DLINK ] && ok "... a2enconf's link in conf-enabled" || bad "Debian layout: no link in conf-enabled"
# 88-4: a conf the operator had disabled is disabled again when its rewrite is rolled back
rm -f $DLINK; cp minimal.conf $DCONF; touch reject-deb
deb --apply
has "[FAIL ] Apache rejected lims-deny-backups.conf, so it was put back as it was, disabled: Syntax error on line 5 (test)" "Debian layout: a disabled conf whose rewrite Apache rejects is put back and disabled again"
cmp -s minimal.conf $DCONF && [ ! -e $DLINK ] && [ ! -L $DLINK ] && ok "... byte for byte, with no link in conf-enabled" || { bad "Debian layout: the disabled conf was left changed or enabled"; ls -l $DEB/conf-enabled; }
# ... one the operator had enabled stays enabled
ln -s ../conf-available/lims-deny-backups.conf $DLINK
deb --apply
has "[FAIL ] Apache rejected lims-deny-backups.conf, so it was put back as it was: Syntax error on line 5 (test)" "Debian layout: an enabled conf whose rewrite Apache rejects is put back"
cmp -s minimal.conf $DCONF && [ -L $DLINK ] && ok "... and stays enabled" || bad "Debian layout: the enabled conf was changed or disabled"
# ... and a new one is removed, with its link
rm -f $DLINK $DCONF
deb --apply
has "[FAIL ] Apache rejected lims-deny-backups.conf, so it was removed: Syntax error on line 5 (test)" "Debian layout: a new conf Apache rejects is removed"
[ ! -e $DCONF ] && [ ! -L $DLINK ] && ok "... with no link left in conf-enabled" || bad "Debian layout: the new conf or its link was left"
rm -f reject-deb

run --apply --skip-deny-backups
has "[note ] --skip-deny-backups: $CONF not installed" "--skip-deny-backups leaves it out, with a note"
[ ! -e $CONF ] && has "changes=0" "... and installs nothing" || bad "--skip-deny-backups installed it"

touch reject
run --apply
has "[FAIL ] Apache rejected lims-deny-backups.conf, so it was removed: Syntax error on line 5 (test)" "a conf Apache rejects is taken out, with Apache's reason"
[ ! -e $CONF ] && ok "... and is gone" || bad "rejected conf still there"
cp minimal.conf $CONF
run --apply
has "[FAIL ] Apache rejected lims-deny-backups.conf, so it was put back as it was" "a rewrite Apache rejects puts the old one back"
cmp -s minimal.conf $CONF && ok "... byte for byte" || bad "the old conf was not put back"
rm -f reject $CONF

echo 'BogusDirective here' > /etc/httpd/conf.d/zz-broken.conf
run --apply
has "[note ] lims-deny-backups.conf not checked: Apache's configuration does not load (see above)" "a broken Apache configuration: a note here, beside the FAILs above"
[ ! -e $CONF ] && ok "... and nothing installed" || bad "installed into a broken configuration"
rm -f /etc/httpd/conf.d/zz-broken.conf

printf '<FilesMatch \\.(php|phar)$>\n    SetHandler "proxy:unix:/run/php-fpm/www.sock|fcgi://localhost"\n</FilesMatch>\n' > /etc/httpd/conf.d/php.conf
mk $W/uslims3/config.php.bak.phar
run --check
hasnt "plain text: $W/uslims3/config.php.bak.phar" "step 7 reads PHP's handler from Apache: with RHEL's \\.(php|phar)\$ a .phar copy runs, so no FAIL"
cp lims-php.conf /etc/httpd/conf.d/php.conf
run --check
has "plain text: $W/uslims3/config.php.bak.phar" "... with the LIMS image's \\.php\$ it is served: FAIL"
rm -f $W/uslims3/config.php.bak.phar

php "$tool" --apply --www $W > /dev/null 2>&1
run --check
has "[ok   ] no backup of a credential file in $W" "once the tool has moved them, step 7 finds none"
hasnt "[FAIL" "... and fails nothing"

# ------------------------------------------------------------------ uslims_upgrade.php step 10

mkdir -p inst/tools
awk '
    /^step\( "10\. Installation/ { print "fixture_step:" }
    /^echoline\( \047=\047 \);$/ && !done { print "echo \"STEP 10 FINISHED failures=$failures\\n\"; return;"; done = 1 }
    { print }
    /^require_once __DIR__ .*migrations.php/ { print "require __DIR__ . \"/setup10.php\"; goto fixture_step;" }
' "$repo/uslims_upgrade.php" > step10.php
cat > setup10.php <<'PHP'
<?php
require_once __DIR__ . '/webroot_backups.php';
$wwwpath = '/srv/www/htdocs';
$inventory = [ 'dirs' => [ __DIR__ . '/inst' ] ];
$webroot_backups = [ '/srv/www/htdocs/uslims3/uslims3_A/config.php~' ];
$apply = false; $quiet = false;
$failures = $pending = $needs_input = $changes = $declined = 0;
PHP
# A stand-in for dbinst's checker: its FAIL lines in its own format
checker() { # lines: name|detail
    { echo '<?php'; for l in "$@"; do printf 'printf("  [%%-4s] %%-46s %%s\\n", "FAIL", %s, %s);\n' \
        "$(php -r 'echo var_export(explode("|", $argv[1])[0], true);' "$l")" "$(php -r 'echo var_export(explode("|", $argv[1])[1], true);' "$l")"; done; } > inst/tools/check_installation.php
}
checker "no credential backups in the web root|$W/uslims3/uslims3_A/config.php~" \
        "no credential backups in the web root|/elsewhere/uslims3_Z/config.php.bak" \
        "base org_name is configured|still the shipped placeholder: CHANGE-ME"
php step10.php > output 2>&1
has "[note ] installation check: base org_name is configured: still the shipped placeholder: CHANGE-ME" "step 10: the checker's other failures stay notes"
has "[FAIL ] installation check: no credential backups in the web root: /elsewhere/uslims3_Z/config.php.bak" "... a backup step 7 did not list is a FAIL"
hasnt "installation check: no credential backups in the web root: $W/uslims3/uslims3_A/config.php~" "... and one step 7 listed is not reported twice"
has "STEP 10 FINISHED failures=1" "... one failure"
checker "no credential backups in the web root|$W/uslims3/uslims3_A/config.php~"
php step10.php > output 2>&1
has "[ok   ] dbinst's installation check reports no failure but the 1 backup(s) step 7 listed" "... only listed ones: ok, saying so"
has "STEP 10 FINISHED failures=0" "... no failure"
r=$(php -r 'require "/repo/webroot_backups.php"; var_export([installation_check_backup_path("no credential backups in the web root: /a b/config.php~"), installation_check_backup_path("web root located: /srv")]);' | tr -d ' \n')
[ "$r" = "array(0=>'/ab/config.php~',1=>NULL,)" ] && ok "installation_check_backup_path() takes the path from that failure only" || bad "installation_check_backup_path(): $r"

[ $fail = 0 ] && echo "webroot_backups_test: all passed" || echo "webroot_backups_test: FAILURES"
exit $fail
