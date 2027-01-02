#!/bin/bash
# Run by tests/run.sh inside a test container, as root, with a common checkout at /common.
# uslims_runtime_advisory.php end to end against a throwaway MariaDB: --status, --enable (staging
# checks, table creation and completion, model install, switch), --disable, and what each refuses.
# The models are synthetic, pinned for the test with RUNTIME_ADVISORY_TEST_PINS.
set -u
[ -f /common/class/prediction/runtime_model.php ] || { echo "skip runtime_advisory_test.sh: no common at /common"; exit 0; }
fixture=$(mktemp -d)
cp -R /repo/. "$fixture" || exit 1
dbdir=$(mktemp -d)
chown mysql: "$dbdir"
init=$(command -v mariadb-install-db || command -v mysql_install_db)
server=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
"$init" --user=mysql --datadir="$dbdir" > /var/tmp/ra-init.log 2>&1 || { tail /var/tmp/ra-init.log; exit 1; }
SOCK="$dbdir/server.sock"
"$server" --no-defaults --user=mysql --datadir="$dbdir" --socket="$SOCK" --pid-file="$dbdir/server.pid" \
    --bind-address=127.0.0.1 --port=3306 --skip-name-resolve --log-error="$dbdir/server.log" &
SPID=$!
trap 'kill "$SPID" 2>/dev/null || true' EXIT
for attempt in $(seq 1 60); do
    mysql --no-defaults --socket="$SOCK" -uroot -e 'SELECT 1' > /dev/null 2>&1 && break
    sleep 1
done
sql() { mysql --no-defaults --socket="$SOCK" -uroot -N -B -e "$1"; }
sql "CREATE DATABASE gfac; CREATE USER 'gfac'@'127.0.0.1' IDENTIFIED BY 'gfac-pw';
     GRANT SELECT, INSERT, UPDATE, DELETE ON gfac.* TO 'gfac'@'127.0.0.1';
     CREATE USER 'dbadmin'@'127.0.0.1' IDENTIFIED BY 'dbadmin-pw';
     GRANT ALL PRIVILEGES ON *.* TO 'dbadmin'@'127.0.0.1' WITH GRANT OPTION" || exit 1
echo "MariaDB $(sql 'SELECT VERSION()'), PHP $(php -r 'echo PHP_VERSION;')"

cat > "$fixture/db_config.php" <<'PHP'
<?php
$dbhost = '127.0.0.1';
$user   = 'dbadmin';
$passwd = 'dbadmin-pw';
PHP
chmod 600 "$fixture/db_config.php"

# The host: us3 with its lims tree, the web account apache, common in the web root.
id us3 > /dev/null 2>&1 || useradd -m us3
mkdir -p ~us3/lims/etc ~us3/lims/bin
cat > ~us3/lims/bin/listen-config.php <<'PHP'
<?php
$dbhost  = '127.0.0.1';
$guser   = 'gfac';
$gpasswd = 'gfac-pw';
$gDB     = 'gfac';
PHP
chown -R us3: ~us3/lims
WWW=/srv/www/htdocs
mkdir -p $WWW/uslims3/uslims3_demo
cp -R /common $WWW/common
GC=$WWW/common/global_config.php
# A working checkout can link to the host config. Write only inside this fixture.
if [ -L "$GC" ]; then unlink "$GC" || exit 1; fi
cat > $GC <<'PHP'
<?php
$org_name = 'test host';
$global_runtime_advisory_enabled = false;   // the pilot's switch
$cluster_details = [
    'demeler9' => [ 'name' => 'demeler9.uleth.ca', 'active' => true ],
    'nrch'     => [ 'name' => 'nrch-login', 'prediction_cluster_name' => 'nrch.umt.edu', 'active' => true ],
    'ls6'      => [ 'name' => 'ls6.tacc.utexas.edu', 'active' => true ],
    'us3iab-node0' => [ 'name' => 'us3iab-node0', 'active' => true ],
    'old'      => [ 'name' => 'expanse.sdsc.edu', 'active' => false ],
    'pool'     => [ 'clusters' => [ 'demeler9', 'ls6' ], 'active' => true ],
];
$after = 'kept';
PHP
chown apache:apache $GC
chmod 0640 $GC

# Synthetic models: cluster codes 10 (demeler9) and 34 (NRCH) known, 23 (LS6) not.
STAGE=/root/ra-stage
mkdir -m 0700 $STAGE
for fam in 2DSA GA PCSA; do
    cat > $STAGE/runtime_advisory_$fam.json <<JSON
{"family":"$fam","names":["cluster","x"],"cats":["cluster"],
 "encoding":{"vocabulary":{"cluster":[10.0,34.0]},"n_columns":5,
             "column_order":["cluster==10.0","cluster==34.0","isnan(cluster)","log1p(x)","isnan(x)"]},
 "imputer_statistics":[0,0,0,1,0],"scaler_mean":[0,0,0,0,0],"scaler_scale":[1,1,1,1,1],
 "coef":[0.1,0.2,0,0.5,0],"intercept":2.0,"k":1.0,
 "gate":{"columns":[],"median":[],"mean":[],"sd":[]},"inputs":["cluster","x"]}
JSON
done
chmod 0644 $STAGE/*.json
PINS=/var/tmp/ra-pins.php
{
    echo '<?php define( "RUNTIME_ADVISORY_TEST_PINS", ['
    for fam in 2DSA GA PCSA; do echo "  '$fam' => '$(sha256sum < $STAGE/runtime_advisory_$fam.json | cut -d' ' -f1)',"; done
    echo ']);'
} > $PINS

fail=0
ok()  { echo "ok   $1"; }
bad() { echo "FAIL $1"; fail=1; }
has() { grep -qF -- "$2" "$1" && ok "$3" || { bad "$3: no '$2' in:"; sed 's/^/       /' "$1"; }; }
hasnt() { grep -qF -- "$2" "$1" && { bad "$3: '$2' in:"; sed 's/^/       /' "$1"; } || ok "$3"; }
OUT=/var/tmp/ra.out
ra() { ( cd "$fixture" && php -d auto_prepend_file=$PINS uslims_runtime_advisory.php --www $WWW --web-user apache "$@" ) > $OUT 2>&1; }
exits() { [ "$1" = "$2" ] && ok "$3 exits $2" || { bad "$3 exited $1, not $2:"; sed 's/^/       /' $OUT; }; }
switch() { php -r "include '$GC'; echo empty( \$global_runtime_advisory_enabled ) ? 'off' : 'on';"; }
table() { sql "SHOW TABLES IN gfac LIKE 'runtime_prediction'"; }
gc_sum() { sha256sum < $GC; }

# --status on a host with nothing done.
ra --status; exits $? 0 "--status before setup"
has $OUT "the switch is off in $GC" "--status reports the switch off"
has $OUT "runtime_advisory_2DSA.json is not installed" "--status reports a missing model"
has $OUT "gfac.runtime_prediction does not exist" "--status reports the missing table"
hasnt $OUT "pool" "--status leaves the pool entry out of coverage"

# A dry run changes nothing and says what it would do.
before=$(gc_sum)
ra --enable $STAGE; exits $? 2 "--enable dry run"
has $OUT "[todo] create gfac.runtime_prediction" "the dry run plans the table"
has $OUT "[todo] install $(echo ~us3)/lims/etc/runtime_advisory_GA.json" "the dry run plans the models"
has $OUT "[todo] turn the runtime advisory on" "the dry run plans the switch"
has $OUT "demeler9 is scored as 'demeler9.uleth.ca' (code 10, fallback_name): 2DSA yes, GA yes, PCSA yes" "coverage by name"
has $OUT "nrch is scored as 'nrch.umt.edu' (code 34, configured)" "coverage by prediction_cluster_name"
has $OUT "ls6 is scored as 'ls6.tacc.utexas.edu' (code 23, fallback_name): 2DSA no" "an identity the models lack is named"
has $OUT "us3iab-node0 is scored as 'us3iab-node0', which has no cluster code" "an identity with no code is named"
[ -z "$(table)" ] && [ "$(gc_sum)" = "$before" ] && [ ! -e ~us3/lims/etc/runtime_advisory_GA.json ] \
    && ok "the dry run changed nothing" || bad "the dry run changed something"

# The staging checks.
chmod 0775 $STAGE
ra --enable $STAGE --apply; exits $? 1 "--enable from a group-writable directory"
has $OUT "is writable by its group or by others" "a group-writable staging directory is refused"
chmod 0700 $STAGE
mkdir -m 0700 $WWW/stage && cp -p $STAGE/*.json $WWW/stage/
ra --enable $WWW/stage --apply; exits $? 1 "--enable from inside the web root"
has $OUT "is inside the web root" "a staging directory in the web root is refused"
rm -rf $WWW/stage
BAD=/root/ra-bad; mkdir -m 0700 $BAD; cp -p $STAGE/*.json $BAD/
echo ' ' >> $BAD/runtime_advisory_GA.json
ra --enable $BAD --apply; exits $? 1 "--enable with a changed model"
has $OUT "is not the frozen GA model" "a model that is not the pinned one is refused"
ln -sf $STAGE/runtime_advisory_PCSA.json $BAD/runtime_advisory_PCSA.json 2>/dev/null || { rm -f $BAD/runtime_advisory_PCSA.json; ln -s $STAGE/runtime_advisory_PCSA.json $BAD/runtime_advisory_PCSA.json; }
ra --enable $BAD --apply; exits $? 1 "--enable with a linked model"
has $OUT "runtime_advisory_PCSA.json is a symbolic link" "a staged symbolic link is refused"
[ -z "$(table)" ] && [ "$(gc_sum)" = "$before" ] && ok "a refused --enable changed nothing" || bad "a refused --enable changed something"

# A staging directory of the account that ran sudo is accepted; another account's is not.
id usadmin > /dev/null 2>&1 || useradd -m usadmin
UST=~usadmin/runtime-advisory; install -d -m 0700 -o usadmin -g usadmin $UST
install -m 0600 -o usadmin -g usadmin $STAGE/*.json $UST/
SUDO_UID=$(id -u usadmin) SUDO_USER=usadmin ra --enable $UST; exits $? 2 "--enable from the sudo user's directory"
has $OUT "$UST/runtime_advisory_GA.json is the frozen GA model" "the sudo user's staged models are accepted"
ra --enable $UST; exits $? 1 "--enable from another account's directory"
has $OUT "not by root, the account running this or the sudo user" "another account's staging directory is refused"

# An instance file that can override the switch stops --enable.
echo '<?php $global_runtime_advisory_enabled = false;' > $WWW/uslims3/uslims3_demo/cluster_config.php
ra --enable $STAGE --apply; exits $? 1 "--enable with an instance override"
has $OUT "uslims3_demo/cluster_config.php names an advisory setting" "an instance override is named"
echo '<?php $cluster_list = [];' > $WWW/uslims3/uslims3_demo/cluster_config.php

# The setup, in one run.
ra --enable $STAGE --apply; exits $? 2 "--enable --apply"
has $OUT "[done] gfac.runtime_prediction created" "the table is created"
[ "$(switch)" = on ] && ok "the switch reads on" || bad "the switch reads $(switch)"
for fam in 2DSA GA PCSA; do
    f=~us3/lims/etc/runtime_advisory_$fam.json
    [ "$(stat -c '%U:%G %a' $f)" = "us3:apache 640" ] && cmp -s $f $STAGE/runtime_advisory_$fam.json \
        && ok "$fam is installed us3:apache 0640" || bad "$fam: $(stat -c '%U:%G %a' $f 2>&1)"
done
[ "$(stat -c '%U:%G %a' $GC)" = "apache:apache 640" ] && ok "global_config.php keeps its owner and mode" || bad "global_config.php is $(stat -c '%U:%G %a' $GC)"
grep -q "^\$global_runtime_advisory_enabled = true;   // the pilot's switch" $GC && ok "the switch is changed where it stands" || { bad "the switch line:"; grep -n runtime_advisory $GC; }
grep -q "^\$after = 'kept';" $GC && ok "the rest of global_config.php is kept" || bad "global_config.php lost a line"
grep -q "action=enable switch=on switched=yes" /var/lib/uslims_runtime_advisory/history.log && ok "the change is logged" || bad "no log line"
[ "$(stat -c %a /var/lib/uslims_runtime_advisory/history.log)" = 600 ] && ok "the log is readable by root only" || bad "history.log is $(stat -c %a /var/lib/uslims_runtime_advisory/history.log)"
ls -d /var/lib/uslims_runtime_advisory/backup-*/global_config.php > /dev/null 2>&1 && ok "global_config.php is backed up" || bad "no backup"
ra --enable $STAGE --apply; exits $? 0 "a second --enable --apply"

# --status with records.
# Rows as the hook writes them, so the paper's readout can read an export of them.
GA_SHA=$(sha256sum < $STAGE/runtime_advisory_GA.json | cut -d' ' -f1)
sql "INSERT INTO gfac.runtime_prediction (record_schema, artifact_sha256, adapter_version, us3_db, request_id, decided_at,
         family, destination, prediction_cluster, prediction_cluster_source, features, prediction_seconds, multiplier,
         allowance_seconds, formula_reference_seconds, maxwall_reference_seconds, formula_version, emitted_directive,
         requested_ranks, gate_accepted, status, evaluate_us)
     VALUES (1, '$GA_SHA', 'test', 'uslims3_demo', 1, UTC_TIMESTAMP(), 'GA', 'demeler9', 'demeler9.uleth.ca', 'fallback_name',
             '{\"cluster\": 10, \"x\": 5}', 100, 2, 240, 3600, 3600, 'test', '--time=60', 16, 1, 'ok', 900),
            (1, '$GA_SHA', 'test', 'uslims3_demo', 2, UTC_TIMESTAMP() - INTERVAL 3 DAY, 'GA', 'demeler9', 'demeler9.uleth.ca',
             'fallback_name', '{\"cluster\": 10, \"x\": 7}', 150, 2, 300, 3600, 3600, 'test', '--time=60', 16, 1, 'ok', 800)" 2>&1 | head -3
ra --status; exits $? 0 "--status after setup"
has $OUT "has every column the record writer uses" "--status checks the table's columns"
has $OUT "records in the last 24 h (UTC): ok 1; 2 in all" "--status counts records in the window"
has $OUT "the switch last changed: " "--status says when the switch last changed"
ra --status --json; exits $? 0 "--status --json"
php -r '$j = json_decode( file_get_contents( "/var/tmp/ra.out" ), true ); exit( $j["state"]["switch"]["on"] === true && $j["state"]["models"]["GA"]["frozen"] === true ? 0 : 1 );' \
    && ok "--json reports the switch and models" || bad "--json: $(head -c 300 $OUT)"
mv ~us3/lims/etc/runtime_advisory_GA.json /root/ga-model.json
ra --status; exits $? 4 "--status with a model missing while the switch is on"
has $OUT "[FAIL] $(echo ~us3)/lims/etc/runtime_advisory_GA.json is not installed" "the missing model is a FAIL"
mv /root/ga-model.json ~us3/lims/etc/runtime_advisory_GA.json

# A model that differs while the advisory is on is never replaced.
echo '{}' > ~us3/lims/etc/runtime_advisory_GA.json
ra --enable $STAGE --apply; exits $? 1 "--enable over a changed model while on"
has $OUT "run --disable --apply first" "a changed model is not replaced while on"

# --disable turns only the switch off.
ra --disable --apply; exits $? 2 "--disable --apply"
[ "$(switch)" = off ] && ok "the switch reads off" || bad "the switch reads $(switch)"
[ -n "$(table)" ] && [ -f ~us3/lims/etc/runtime_advisory_2DSA.json ] && ok "--disable keeps the table and models" || bad "--disable removed something"
ra --disable --apply; exits $? 0 "a second --disable --apply"

# Off: a changed model is replaced, with a copy kept, and an older table is completed.
sql "ALTER TABLE gfac.runtime_prediction DROP COLUMN prediction_cluster, DROP COLUMN maxwall_reference_seconds"
ra --enable $STAGE --apply; exits $? 2 "--enable over a changed model and an older table"
has $OUT "[done] gfac.runtime_prediction completed" "the older table is completed"
cmp -s ~us3/lims/etc/runtime_advisory_GA.json $STAGE/runtime_advisory_GA.json && ok "the changed model is replaced" || bad "GA was not replaced"
ls /var/lib/uslims_runtime_advisory/backup-*/runtime_advisory_GA.json > /dev/null 2>&1 && ok "the replaced model is backed up" || bad "no copy of the replaced model"
[ "$(sql 'SELECT COUNT(*) FROM gfac.runtime_prediction')" = 2 ] && ok "completing the table keeps its records" || bad "records lost"

# A model with the right content but the wrong mode is rewritten by a rename, not changed where it stands.
F=~us3/lims/etc/runtime_advisory_2DSA.json
chmod 0644 $F; inode=$(stat -c %i $F)
ra --enable $STAGE --apply; exits $? 2 "--enable over a model with the wrong mode"
[ "$(stat -c '%U:%G %a' $F)" = "us3:apache 640" ] && [ "$(stat -c %i $F)" != "$inode" ] \
    && ok "the model is rewritten with its owner and mode" || bad "after the rewrite: $(stat -c '%U:%G %a %i' $F), was inode $inode"

# A switch a later block sets is turned on by a final line.
ra --disable --apply > /dev/null
cat >> $GC <<'PHP'
if ( PHP_INT_SIZE > 0 ) { $global_runtime_advisory_enabled = false; }
PHP
ra --enable $STAGE --apply; exits $? 2 "--enable with the switch set in a later block"
[ "$(switch)" = on ] && ok "a switch set in a later block is turned on" || bad "the switch reads $(switch)"
has $OUT "appended \$global_runtime_advisory_enabled = true" "a switch set in a later block gets a final line"
ra --disable --apply; exits $? 2 "--disable with the switch set in a later block"
[ "$(switch)" = off ] && ok "it is turned off again" || bad "the switch reads $(switch)"

# --export writes the readout's records and outcomes; the latest result decides a request's outcome.
sql "CREATE DATABASE uslims3_demo;
     CREATE TABLE uslims3_demo.HPCAnalysisRequest (HPCAnalysisRequestID int PRIMARY KEY, submitTime datetime, method varchar(16));
     CREATE TABLE uslims3_demo.HPCAnalysisResult (HPCAnalysisResultID int PRIMARY KEY, HPCAnalysisRequestID int,
         startTime datetime, endTime datetime, queueStatus varchar(16), lastMessage text, CPUTime double, CPUCount int);
     INSERT INTO uslims3_demo.HPCAnalysisRequest VALUES (1, '2026-12-01 10:00:00', 'GA');
     INSERT INTO uslims3_demo.HPCAnalysisResult VALUES
         (10, 1, '2026-12-01 10:01:00', '2026-12-01 10:02:00', 'failed', 'FAILED: node', 60, 16),
         (11, 1, '2026-12-01 11:00:00', '2026-12-01 11:02:00', 'completed', 'Finished', 120.5, 16);
     INSERT INTO gfac.runtime_prediction (record_schema, artifact_sha256, adapter_version, us3_db, request_id, decided_at, family, destination, status, reason)
         VALUES (1, '$GA_SHA', 'test', 'uslims3_gone', 5, UTC_TIMESTAMP(), 'GA', 'ls6', 'unsupported', 'tab\there')"
EXP=~usadmin/pilot-export
SUDO_UID=$(id -u usadmin) ra --export $EXP; exits $? 0 "--export"
[ "$(stat -c '%U %a' $EXP)" = "usadmin 700" ] && [ "$(stat -c '%U %a' $EXP/records.tsv)" = "usadmin 600" ] \
    && ok "the export is the sudo user's, private" || bad "export owner and mode: $(stat -c '%U %a' $EXP $EXP/records.tsv)"
[ "$(wc -l < $EXP/records.tsv)" = 4 ] && head -1 $EXP/records.tsv | grep -q "^id	record_schema	artifact_sha256" \
    && ok "records.tsv has a header and every record" || { bad "records.tsv:"; cat $EXP/records.tsv; }
grep -q "	tab here	" $EXP/records.tsv && ok "a tab in a value does not split it" || bad "the tab in reason was kept"
head -1 $EXP/outcomes.tsv | grep -q "^us3_db	request_id	cpu_time	CPUCount	result_completed	queue_status	result_count" \
    && ok "outcomes.tsv has the readout's columns" || { bad "outcomes.tsv header:"; head -1 $EXP/outcomes.tsv; }
grep -q "^instance-1	1	120.5	16	1	completed	2	GA	" $EXP/outcomes.tsv \
    && ok "the latest result is the outcome" || { bad "outcomes.tsv:"; cat $EXP/outcomes.tsv; }
php -r '$m = json_decode( file_get_contents( "'$EXP'/manifest.json" ), true );
        exit( $m["records"]["rows"] === 3 && $m["outcomes"]["rows"] === 1 && $m["outcomes"]["requests_not_found"] === 1
              && $m["outcomes"]["databases_not_found"] === [ "instance-2" ]
              && $m["records"]["sha256"] === hash_file( "sha256", "'$EXP'/records.tsv" ) ? 0 : 1 );' \
    && ok "the manifest counts what was and wasn't found" || { bad "manifest:"; cat $EXP/manifest.json; }
! grep -q uslims3_ $EXP/records.tsv $EXP/outcomes.tsv $EXP/manifest.json && ok "the export names no instance database" \
    || { bad "an instance name is in the export:"; grep -l uslims3_ $EXP/*; }
KEY=/var/lib/uslims_runtime_advisory/instance-labels.tsv
[ "$(stat -c %a $KEY)" = 600 ] && [ "$(cat $KEY)" = "$(printf 'instance-1\tuslims3_demo\ninstance-2\tuslims3_gone')" ] \
    && ok "the label key stays on the host, root-only" || { bad "label key ($(stat -c %a $KEY)):"; cat $KEY; }
sql "INSERT INTO gfac.runtime_prediction (record_schema, artifact_sha256, adapter_version, us3_db, request_id, decided_at, family, destination, status)
         VALUES (1, '$GA_SHA', 'test', 'uslims3_alpha', 7, UTC_TIMESTAMP(), 'GA', 'ls6', 'unsupported')"
ra --export /root/again; exits $? 0 "a second --export"
grep -q "^instance-3	uslims3_alpha$" $KEY && grep -q "^instance-1	uslims3_demo$" $KEY && grep -q "	instance-3	" /root/again/records.tsv \
    && ok "labels are kept, and a new instance gets the next" || { bad "label key:"; cat $KEY; }
sql "DELETE FROM gfac.runtime_prediction WHERE us3_db = 'uslims3_alpha'"
cp -p $KEY /root/key.tsv
: > $KEY
ra --export /root/emptykey; exits $? 1 "--export with an empty label key"
has $OUT "labels must not change" "an empty label key is refused, not restarted"
printf 'instance-1\tuslims3_demo\ninstance-1\tuslims3_gone\n' > $KEY
ra --export /root/dupkey; exits $? 1 "--export with a label given twice"
cp -p /root/key.tsv $KEY
SUDO_UID=$(id -u usadmin) ra --export $EXP; exits $? 1 "--export into a full directory"
has $OUT "is not empty" "an export never overwrites one"
ra --export $WWW/pilot-export; exits $? 1 "--export into the web root"
has $OUT "is inside the web root" "an export is never in the web root"
ra --export /root/later --since 2099-01-01; exits $? 0 "--export --since"
[ "$(wc -l < /root/later/records.tsv)" = 1 ] && ok "--since leaves out earlier records" || bad "--since: $(wc -l < /root/later/records.tsv) lines"
ra --export /root/early --since 2000-01-01; exits $? 0 "--export --since an early date"
[ "$(wc -l < /root/early/records.tsv)" = 4 ] && ok "--since keeps later records" || bad "--since 2000-01-01: $(wc -l < /root/early/records.tsv) lines"
sed -i "s/^\$gDB .*/\$gDB     = 'gfac\`x';/" ~us3/lims/bin/listen-config.php
ra --export /root/badname; exits $? 1 "--export with a gfac database name that is not plain"
has $OUT "which is not a plain database name" "a gfac database name that is not plain is refused"
sed -i "s/^\$gDB .*/\$gDB     = 'gfac';/" ~us3/lims/bin/listen-config.php
ra --export /root/x --apply; exits $? 3 "--export --apply"
ra --export /root/named --names; exits $? 0 "--export --names"
grep -q "^uslims3_demo	1	" /root/named/outcomes.tsv && ! grep -q "instance-" /root/named/records.tsv /root/named/outcomes.tsv && ok "--names keeps the database names" || { bad "--names export:"; cat /root/named/outcomes.tsv; }
ra --status --names; exits $? 3 "--names without --export"
ra --status --db-config --apply; exits $? 3 "--db-config followed by an option"
ra --export /root/x --since 2026-13-45; exits $? 3 "--since with a date that does not exist"
mv ~us3/lims/bin/listen-config.php /root/listen-config.php
ra --export /root/nolisten; exits $? 1 "--export without listen-config.php"
has $OUT "listen-config.php does not exist" "the gfac database is not guessed"
mv /root/listen-config.php ~us3/lims/bin/listen-config.php

# --remove: off first, then the models go; the table stays unless --drop-table, which exports first.
ra --enable $STAGE --apply > /dev/null
ra --remove; exits $? 2 "--remove dry run"
[ "$(switch)" = on ] && [ -f ~us3/lims/etc/runtime_advisory_GA.json ] && ok "the dry run changed nothing" || bad "the --remove dry run changed something"
ra --remove --apply; exits $? 2 "--remove --apply"
[ "$(switch)" = off ] && ok "--remove turns the switch off" || bad "the switch reads $(switch)"
[ ! -e ~us3/lims/etc/runtime_advisory_GA.json ] && ls /var/lib/uslims_runtime_advisory/backup-*/runtime_advisory_GA.json > /dev/null 2>&1 \
    && ok "--remove removes the models and keeps copies" || bad "models after --remove: $(ls ~us3/lims/etc)"
[ -n "$(table)" ] && ok "--remove keeps the table" || bad "--remove dropped the table"
ra --remove --apply; exits $? 0 "a second --remove --apply"
echo '<?php $global_runtime_advisory_enabled = false;' > $WWW/uslims3/uslims3_demo/cluster_config.php
ra --remove --drop-table --apply; exits $? 1 "--remove --drop-table with an instance override"
[ -n "$(table)" ] && ok "the table is kept while an instance can still record" || bad "the table was dropped"
echo '<?php $cluster_list = [];' > $WWW/uslims3/uslims3_demo/cluster_config.php
sql "INSERT INTO gfac.runtime_prediction (record_schema, artifact_sha256, adapter_version, us3_db, request_id, decided_at, family, destination, status, features)
         SELECT 1, '$GA_SHA', 'test', 'uslims3_bulk', seq, UTC_TIMESTAMP(), 'GA', 'ls6', 'unsupported', REPEAT('x', 5000) FROM gfac.seq_1_to_2000"
( trap '' XFSZ; ulimit -f 1024; ra --export /root/short ); exits $? 1 "--export when records.tsv can't be written in full"
has $OUT "records.tsv was not written in full" "a short export fails"
( trap '' XFSZ; ulimit -f 1024; ra --remove --drop-table --apply ); exits $? 1 "--remove --drop-table when the export can't be written in full"
[ -n "$(table)" ] && [ "$(sql 'SELECT COUNT(*) FROM gfac.runtime_prediction')" -gt 2000 ] \
    && ok "the table is kept after a short export" || bad "the table was dropped after a short export"
has $OUT "records.tsv was not written in full" "the drop names the short export"
sql "DELETE FROM gfac.runtime_prediction WHERE us3_db = 'uslims3_bulk'"
ra --enable $STAGE --apply > /dev/null
ra --remove --drop-table --apply; exits $? 2 "--remove --drop-table --apply"
[ -z "$(table)" ] && ok "--drop-table drops the table" || bad "the table is still there"
DUMP=$(ls -d /var/lib/uslims_runtime_advisory/backup-*/export | tail -1)
[ "$(wc -l < $DUMP/records.tsv)" = 4 ] && ok "every record was exported before the drop" || bad "the export before the drop has $(wc -l < $DUMP/records.tsv) lines"
grep -q "	uslims3_demo	" $DUMP/records.tsv && ok "the export kept on the host names the instances" || bad "the backup export has no instance names"
php -r 'exit( json_decode( file_get_contents( "'$DUMP'/manifest.json" ), true )["switch_on"] === false ? 0 : 1 );' \
    && ok "the drop's manifest has the switch off" || bad "the drop's manifest: $(grep switch_on $DUMP/manifest.json)"
tail -1 /var/lib/uslims_runtime_advisory/history.log | grep -q "action=drop-table switch=off .* table=dropped" && ok "the drop is logged" || bad "log: $(tail -1 /var/lib/uslims_runtime_advisory/history.log)"
ra --status; exits $? 0 "--status after removal"
has $OUT "gfac.runtime_prediction does not exist" "--status reports the table gone"
ra --drop-table --disable; exits $? 3 "--drop-table without --remove"

# The upgrade no longer turns the pilot on.
( cd "$fixture" && php uslims_upgrade.php --runtime-advisory $STAGE ) > $OUT 2>&1
has $OUT "--runtime-advisory is retired" "uslims_upgrade.php refuses --runtime-advisory and names the tool"

[ $fail = 0 ] && echo "runtime_advisory_test.sh: all passed" || echo "runtime_advisory_test.sh: FAILURES"
exit $fail
