#!/bin/bash
# Run by tests/run.sh inside a test container, as root (ultrascan-tickets#1443). The instance inventory
# (utility.php's lims_instance_inventory()) takes the tenants from the database list alone: each uslims3_*
# database is served from uslims3/<dbname>, whose config.php, plain or loading the shared base and the
# tenant's overlay, must name that database on the inventory server. A host with two tenants, one plain and
# one overlay, next to leftover directories no database points to: every tool that uses the inventory says
# nothing about the leftovers. Then a tenant whose docroot is missing, or whose config names another
# database or another server, stops the upgrade, naming the database and the path.
set -u
fail=0
ok()    { echo "ok   $1"; }
bad()   { echo "FAIL $1"; fail=1; }
has()   { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3"; echo "  expected: $2"; sed 's/^/  | /' "$1"; }; }
names_none() { # $1 output file, $2 what it is: none of the leftover directories is named
    local l found=
    for l in $LEFTOVERS; do grep -qF -- "$l" "$1" && found="$found $l"; done
    [ -z "$found" ] && ok "$2 names no leftover directory" || { bad "$2 names leftover directories:$found"; sed 's/^/  | /' "$1"; }
}

# uslims_domain_info.php runs hostname, which the images lack.
mkdir -p /var/tmp/inventory-bin
printf '#!/bin/sh\ncat /proc/sys/kernel/hostname\n' > /var/tmp/inventory-bin/hostname
chmod 755 /var/tmp/inventory-bin/hostname
export PATH=/var/tmp/inventory-bin:$PATH

# A throwaway server, as tests/upgrade_log_test.sh starts it.
dbdir=$(mktemp -d)
chown mysql: "$dbdir"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
"$init" --user=mysql --datadir="$dbdir" > /var/tmp/inventory-init.log 2>&1 || { echo "init failed"; tail /var/tmp/inventory-init.log; exit 1; }
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$server" --no-defaults --user=mysql --datadir="$dbdir" --socket="$dbdir/server.sock" \
    --pid-file="$dbdir/server.pid" --bind-address=127.0.0.1 --port=3306 --log-error="$dbdir/server.log" &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true' EXIT
for attempt in $(seq 1 60); do
    mysql --no-defaults --socket="$dbdir/server.sock" -uroot -e 'SELECT 1' > /dev/null 2>&1 && break
    sleep 1
done
sql() { mysql --no-defaults --socket="$dbdir/server.sock" -uroot -e "$1"; }
sql "CREATE DATABASE uslims3_P; CREATE DATABASE uslims3_O; CREATE DATABASE newus3;
     CREATE TABLE newus3.metadata ( dbname varchar(80), dbhost varchar(80), limshost varchar(80), status varchar(20) );
     INSERT INTO newus3.metadata VALUES ('uslims3_P', '$(hostname)', '$(hostname)', 'completed'),
                                        ('uslims3_O', '$(hostname)', '$(hostname)', 'completed');
     CREATE USER 'inventory'@'127.0.0.1' IDENTIFIED BY 'fixture';
     GRANT ALL PRIVILEGES ON *.* TO 'inventory'@'127.0.0.1';" || exit 1

# dbutils, as installed: the repo mount is read-only.
U=$(mktemp -d)
cp -R /repo/. "$U" || exit 1
DBINST=https://github.com/ehb54/us3lims_dbinst.git
cat > "$U/db_config.php" <<'PHP'
<?php
$dbhost = '127.0.0.1';
$user = 'inventory';
$passwd = 'fixture';
$server_admin = 'admin@example.org';
$self_signed_certs = false;
$repo_branches = [
    "https://github.com/ehb54/us3_sql.git" => "main", "https://github.com/ehb54/ultrascan3.git" => "main",
    "https://github.com/ehb54/us3lims_dbutils.git" => "main", "https://github.com/ehb54/us3lims_gridctl.git" => "main",
    "https://github.com/ehb54/us3lims_common.git" => "main", "https://github.com/ehb54/us3lims_webinfo.git" => "main",
    "https://github.com/ehb54/us3lims_newinst.git" => "main", "https://github.com/ehb54/us3lims_dbinst.git" => "main",
];
PHP
chmod 600 "$U/db_config.php"
# uslims_git_info.php's revision cache, so it clones nothing.
php -r '$r = []; foreach ( [ "us3_sql", "ultrascan3", "us3lims_dbutils", "us3lims_gridctl", "us3lims_common", "us3lims_webinfo", "us3lims_newinst", "us3lims_dbinst" ] as $n ) { $r[ "https://github.com/ehb54/$n.git" ] = 1; } echo json_encode( $r );' > "$U/.git_info_rev_cache"

useradd -m us3 2>/dev/null
git config --global user.email test@example.org
git config --global user.name test
repo() { # $1 dir, $2 origin repository name: a git checkout at 4.3.0
    mkdir -p "$1"
    echo 4.3.0 > "$1/VERSION"
    git -C "$1" init -q && git -C "$1" add VERSION && git -C "$1" commit -qm init \
        && git -C "$1" remote add origin "https://github.com/ehb54/$2.git"
}
plain() { # $1 dir, $2 database, $3 server: a plain instance config
    mkdir -p "$1"
    printf "<?php\n\$dbname = '%s';\n\$dbhost = '%s';\n\$dbusername = 'inventory';\n\$dbpasswd = 'fixture';\n\$org_site = 'lims.example.org/%s';\n\$class_dir = '/srv/www/htdocs/common/class/';\n" \
        "$2" "$3" "$(basename "$1")" > "$1/config.php"
}
shim() { # $1 dir, $2 instance: the config.php dbinst generates for a base+overlay instance
    mkdir -p "$1"
    cat > "$1/config.php" <<PHP
<?php
/* Generated configuration entry point; do not edit by hand. */
\$is_cli = php_sapi_name() == 'cli';
\$lims_instance = '$2';

require_once __DIR__ . '/lib/dbinst_config_loader.php';
\$dbinst_config_values = us3_dbinst_config_bootstrap( \$lims_instance );
foreach ( \$dbinst_config_values as \$dbinst_config_key => \$dbinst_config_value )
  \${\$dbinst_config_key} = \$dbinst_config_value;
unset( \$dbinst_config_key, \$dbinst_config_value, \$dbinst_config_values );

include_once __DIR__ . '/elog.php';
PHP
}
overlay() { # $1 instance: its overlay, as dbinst writes it
    cat > /home/us3/lims/etc/config/instances/$1.php <<PHP
<?php
return array( 'schema_version' => 1, 'instance' => '$1', 'values' => array(
  'org_site' => 'lims.example.org/$1', 'admin' => 'Admin', 'admin_phone' => '', 'admin_email' => 'admin@example.org',
  'dbusername' => 'inventory', 'dbpasswd' => 'fixture', 'dbname' => '$1', 'dbhost' => '127.0.0.1',
  'secure_user' => '', 'secure_pw' => '', 'last_update' => '2026-12-14', 'copyright_date' => '2026' ) );
PHP
}

# The stack uslims_upgrade.php checks; gridctl has no bootstrap, so the upgrade stops after step 0.
repo /home/us3/lims/bin us3lims_gridctl
echo '<?php $class_dir = "/srv/www/htdocs/common/class/";' > /home/us3/lims/bin/listen-config.php
repo /home/us3/lims/database/sql us3_sql
repo /srv/www/htdocs/common us3lims_common
mkdir -p /srv/www/htdocs/common/class
cat > /srv/www/htdocs/common/global_config.php <<'PHP'
<?php
$cluster_details = [ 'node0' => [ 'active' => true, 'name' => 'node0.localhost', 'localhost' => true, 'queue' => 'batch',
                                  'ppn' => 8, 'maxproc' => 16, 'airavata' => false, 'env_script_lines' => '' ] ];
PHP
printf '[us3php]\npassword = fixture\n' > /home/us3/lims/.us3lims.ini
WWW=/srv/www/htdocs/uslims3
repo $WWW us3lims_webinfo
plain $WWW newus3 127.0.0.1
repo $WWW/uslims3_newlims us3lims_newinst
plain $WWW/uslims3_newlims newus3 127.0.0.1
# The tenants: P with a plain config, O with the shared base and its overlay.
repo $WWW/uslims3_P us3lims_dbinst
plain $WWW/uslims3_P uslims3_P 127.0.0.1
repo $WWW/uslims3_O us3lims_dbinst
shim $WWW/uslims3_O uslims3_O
mkdir -p /home/us3/lims/etc/config/instances
cat > /home/us3/lims/etc/config/dbinst-base.v1.php <<'PHP'
<?php
return array( 'schema_version' => 1, 'values' => array( 'class_dir' => '/srv/www/htdocs/common/class/',
  'common_dir' => '/srv/www/htdocs/common/', 'dbinst_root' => '/srv/www/htdocs/uslims3/', 'timezone' => 'UTC' ) );
PHP
overlay uslims3_O
# Leftovers no database points to: a retired instance's checkout, a .bak copy of the overlay instance's
# docroot, a copy of P's, a config that can't be read, a VERSION-only and a loader-only remnant, and a
# config naming a server that doesn't answer.
repo $WWW/uslims3_L us3lims_dbinst
plain $WWW/uslims3_L uslims3_L 127.0.0.1
cp -a $WWW/uslims3_O $WWW/uslims3_O.bak
cp -a $WWW/uslims3_P $WWW/uslims3_P-old
mkdir -p $WWW/uslims3_U && echo '<?php $dbname = ' > $WWW/uslims3_U/config.php
mkdir -p $WWW/uslims3_R && echo 4.2.0 > $WWW/uslims3_R/VERSION
mkdir -p $WWW/uslims3_K/lib && echo '<?php' > $WWW/uslims3_K/lib/dbinst_config_loader.php
plain $WWW/uslims3_S uslims3_P 127.0.0.1:3399
LEFTOVERS="uslims3_L uslims3_O.bak uslims3_P-old uslims3_U uslims3_R uslims3_K uslims3_S"
chown -R us3: /home/us3/lims /srv/www/htdocs

inventory() { php -r 'require $argv[1]; echo json_encode( lims_instance_inventory( "/srv/www/htdocs", "/home/us3", $argv[2] ) ), "\n";' \
                  "$U/utility.php" "$U/db_config.php"; }
inventory > /var/tmp/inv.json 2> /var/tmp/inv.err
php -r '$i = json_decode( file_get_contents( "/var/tmp/inv.json" ), true ); $w = "/srv/www/htdocs/uslims3";
    $want = [ "databases" => [ "uslims3_O", "uslims3_P" ], "configs" => [ "uslims3_O", "uslims3_P" ], "errors" => [],
              "dirs" => [ "uslims3_O" => "$w/uslims3_O", "uslims3_P" => "$w/uslims3_P" ],
              "host_dirs" => [ "default" => $w, "uslims3_newlims" => "$w/uslims3_newlims" ] ];
    $got  = [ "databases" => $i[ "databases" ], "configs" => array_keys( $i[ "configs" ] ), "errors" => $i[ "errors" ],
              "dirs" => $i[ "dirs" ], "host_dirs" => $i[ "host_dirs" ] ];
    if ( $got !== $want || isset( $i[ "notes" ] ) ) { echo json_encode( $i, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), "\n"; exit( 1 ); }' > /var/tmp/inv.diff \
    && ok "the tenants are exactly the databases, each at uslims3/<dbname>, with no error and no note; webinfo and newinst are host components" \
    || { bad "the inventory of the host with leftovers:"; sed 's/^/  | /' /var/tmp/inv.diff /var/tmp/inv.err; }
names_none /var/tmp/inv.json "the inventory"
php -r '$i = json_decode( file_get_contents( "/var/tmp/inv.json" ), true );
    exit( ( $i[ "paths" ][ "uslims3_O" ] ?? "" ) === "/home/us3/lims/etc/config/instances/uslims3_O.php"
          && ( $i[ "configs" ][ "uslims3_O" ][ "dbname" ] ?? "" ) === "uslims3_O"
          && ( $i[ "paths" ][ "uslims3_P" ] ?? "" ) === "/srv/www/htdocs/uslims3/uslims3_P/config.php" ? 0 : 1 );' \
    && ok "the overlay instance resolves through its base to its overlay; the plain one is read from its config.php" \
    || bad "overlay and plain paths: $(cat /var/tmp/inv.json)"
php -r '$i = json_decode( file_get_contents( "/var/tmp/inv.json" ), true );
    exit( array_keys( $i[ "host_configs" ] ) === [ "default", "uslims3_newlims" ]
          && $i[ "host_configs" ][ "default" ][ "path" ] === "/srv/www/htdocs/uslims3/config.php" ? 0 : 1 );' \
    && ok "webinfo's and newinst's own newus3 configs are still the host configs" || bad "host configs: $(cat /var/tmp/inv.json)"

# Every tool that uses the inventory, on that host.
cd "$U"
php uslims_upgrade.php --check --web-user us3 > /var/tmp/up.out 2>&1
has /var/tmp/up.out "uslims3_P is 4.3.0 (" "uslims_upgrade.php --check reaches step 0 with the plain tenant"
has /var/tmp/up.out "uslims3_O is 4.3.0 (" "... and the overlay tenant"
has /var/tmp/up.out "gridctl is not the 4.3.0 contract" "... and stops at gridctl's contract, not at the inventory"
names_none /var/tmp/up.out "uslims_upgrade.php --check"
php migrate_people_audit_utc.php > /var/tmp/mig.out 2>&1
grep -q 'uslims3_P' /var/tmp/mig.out && grep -q 'uslims3_O' /var/tmp/mig.out && ok "migrate_people_audit_utc.php goes through both tenants" || { bad "migrate_people_audit_utc.php goes through both tenants"; sed 's/^/  | /' /var/tmp/mig.out; }
names_none /var/tmp/mig.out "migrate_people_audit_utc.php"
php uslims_git_info.php > /var/tmp/git.out 2>&1
grep -qE "^$WWW/uslims3_P +\|" /var/tmp/git.out && grep -qE "^$WWW/uslims3_O +\|" /var/tmp/git.out && grep -qE "^$WWW/uslims3_newlims +\|" /var/tmp/git.out \
    && ok "uslims_git_info.php lists both tenants' checkouts and newinst's" || { bad "uslims_git_info.php lists both tenants' checkouts and newinst's"; sed 's/^/  | /' /var/tmp/git.out; }
names_none /var/tmp/git.out "uslims_git_info.php"
# Stop before any real pull. The inventory includes both a plain and an overlay tenant.
php uslims_git_info.php --update-pull lims > /var/tmp/audit-pull.out 2>&1
if [ $? != 0 ] && grep -q 'people_audit.created_at_utc' /var/tmp/audit-pull.out && ! grep -q 'Updating: pull' /var/tmp/audit-pull.out; then
    ok "missing audit column stops the update before the first checkout"
else
    bad "audit preflight missed an unprepared tenant"
    tail -10 /var/tmp/audit-pull.out
fi

# Exercise the success path without contacting any git remote.
sql "CREATE TABLE uslims3_P.people_audit (created_at_utc tinyint);
     CREATE TABLE uslims3_O.people_audit (created_at_utc tinyint)" || exit 1
sed '/^    foreach ( \$repos_to_update as \$k ) {/i\
    echo "preflight complete\n"; exit(0);
' uslims_git_info.php > preflight.php
grep -q "preflight complete" preflight.php || exit 1
php preflight.php --update-pull lims > /var/tmp/ready-pull.out 2>&1
has /var/tmp/ready-pull.out "preflight complete" "prepared plain and overlay tenants pass the pull preflight"
has /var/tmp/ready-pull.out "bf_window" "common update reminds the operator to check the scheduler"
sql "DROP TABLE uslims3_P.people_audit; DROP TABLE uslims3_O.people_audit"
# It asks before changing anything; every answer is no.
yes n | timeout 120 php uslims_domain_info.php > /var/tmp/dom.out 2>&1
has /var/tmp/dom.out "OK: All completed metadata dbs match existing mysql dbs" "uslims_domain_info.php gets past the instance check"
has /var/tmp/dom.out "$WWW/uslims3_O/config.php" "... and reads the overlay tenant's config"
names_none /var/tmp/dom.out "uslims_domain_info.php"
# A pool has no legacy gateway key. Only the overlay tenant disables it.
cat >> /srv/www/htdocs/common/global_config.php <<'PHP'
$cluster_details['pool'] = [ 'active' => true, 'name' => 'pool', 'clusters' => [ 'node0' ] ];
PHP
for tenant in uslims3_P uslims3_O; do
    cat > "$WWW/$tenant/cluster_config.php" <<'PHP'
<?php
$cluster_configuration = $cluster_details;
PHP
done
echo '$cluster_configuration["pool"]["active"] = false;' >> "$WWW/uslims3_O/cluster_config.php"
echo '$cluster_configuration["node0"] = false;' >> "$WWW/uslims3_O/cluster_config.php"
php uslims_clusters.php --list > /var/tmp/clu.out 2>&1 || bad "cluster listing did not finish"
has /var/tmp/clu.out 'for this entry is corrupt' "a malformed override is reported without stopping the listing"
has /var/tmp/clu.out "dbinst: uslims3_O" "uslims_clusters.php checks the tenants"
# The global and plain listings keep the pool enabled. The instance override must not leak.
[ "$(grep -Ec '^ pool +\| True +\| Meta\[1\]' /var/tmp/clu.out)" = 2 ] \
    && ok "global and plain tenant report one active pool member" || bad "active pool listings"
[ "$(grep -Ec '^ pool +\| False +\| Meta\[1\]' /var/tmp/clu.out)" = 1 ] \
    && ok "overlay tenant disables only its own pool" || bad "disabled pool listing"
if grep -qi airavata /var/tmp/clu.out; then bad "obsolete cluster column or required key"; fi
names_none /var/tmp/clu.out "uslims_clusters.php"
# dbmigrate stage2 stops at its own check of an export file left in place, after the instance check.
cd "$U/dbmigrate"
printf '[client]\npassword=x\n' > my.cnf && chmod 600 my.cnf
{ echo '<?xml version="1.0"?><resultset>'
  for d in uslims3_O uslims3_P; do echo "<row><field>x</field><field>x</field><field>$d</field></row>"; done
  echo '</resultset>'; } > metadata-test.xml
touch export-test-uslims3_P-config.php
php stage2_export_databases.php test 228 > /var/tmp/st2.out 2>&1
has /var/tmp/st2.out "You must move or remove 'export-test-uslims3_P-config.php'" "dbmigrate stage2 passes the instance check"
grep -q 'no config under' /var/tmp/st2.out && { bad "stage2 finds a tenant without its config"; sed 's/^/  | /' /var/tmp/st2.out; } || ok "... and finds both tenants' configs"
names_none /var/tmp/st2.out "dbmigrate stage2"
rm -f export-test-uslims3_P-config.php
cd "$U"

# A tenant that doesn't resolve stops the upgrade, naming the database and the path.
refused() { # $1 database, $2 the message, $3 what it is
    php uslims_upgrade.php --check --web-user us3 > /var/tmp/up-bad.out 2>&1
    if grep -qF -- "$1: $2" /var/tmp/up-bad.out && grep -qF 'instance inventory is incomplete; nothing was changed' /var/tmp/up-bad.out \
       && ! grep -qF 'is 4.3.0 (' /var/tmp/up-bad.out; then
        ok "$3 stops the upgrade before step 0: $1: $2"
    else
        bad "$3 stops the upgrade before step 0, naming $1 and its path"; echo "  expected: $1: $2"; sed 's/^/  | /' /var/tmp/up-bad.out
    fi
    names_none /var/tmp/up-bad.out "... and the refusal"
}
sql "CREATE DATABASE uslims3_M"
refused uslims3_M "tenant database has no readable config at $WWW/uslims3_M/config.php" "a tenant database with no uslims3/<dbname>"
sql "DROP DATABASE uslims3_M; CREATE DATABASE uslims3_W"
repo $WWW/uslims3_W us3lims_dbinst
plain $WWW/uslims3_W uslims3_P 127.0.0.1
refused uslims3_W "$WWW/uslims3_W/config.php names database 'uslims3_P', not uslims3_W" "a config naming another database"
sql "DROP DATABASE uslims3_W; CREATE DATABASE uslims3_V"
rm -rf $WWW/uslims3_W
cp -a $WWW/uslims3_O $WWW/uslims3_V
overlay uslims3_V
refused uslims3_V "$WWW/uslims3_V/config.php (its overlay /home/us3/lims/etc/config/instances/uslims3_O.php) names database 'uslims3_O', not uslims3_V" \
    "an overlay docroot whose config.php loads another instance's overlay"
sql "DROP DATABASE uslims3_V; CREATE DATABASE uslims3_X"
rm -rf $WWW/uslims3_V /home/us3/lims/etc/config/instances/uslims3_V.php
plain $WWW/uslims3_X uslims3_X 127.0.0.1:3399
refused uslims3_X "$WWW/uslims3_X/config.php names database server 127.0.0.1:3399, which cannot be verified as the inventory server 127.0.0.1" \
    "a config naming another server"
sql "DROP DATABASE uslims3_X"
rm -rf $WWW/uslims3_X

# One definition: no tool reads uslims3/ for instances on its own, or the result keys the inventory no longer has.
cd /repo
if grep -nE "discover_lims_instance_configs|reconcile_lims_instances|ignored_dirs|'notes'|uslims3/\*/(config\.php|VERSION|lib)" \
       utility.php uslims_upgrade.php migrate_people_audit_utc.php uslims_git_info.php uslims_domain_info.php uslims_clusters.php \
       dbmigrate/stage2_export_databases.php migrations/*.php; then
    bad "a tool still scans uslims3/ for instances or reads the inventory's notes"
else
    ok "no tool scans uslims3/ for instances or reads inventory notes"
fi
missing=
for f in uslims_upgrade.php migrate_people_audit_utc.php uslims_git_info.php uslims_domain_info.php uslims_clusters.php dbmigrate/stage2_export_databases.php; do
    grep -q 'lims_instance_inventory(' $f || missing="$missing $f"
done
[ -z "$missing" ] && ok "each tool named in ultrascan-tickets#1443 uses lims_instance_inventory()" || bad "not using lims_instance_inventory():$missing"
[ $fail = 0 ] && echo "inventory_test: all passed" || echo "inventory_test: FAILURES"
exit $fail
