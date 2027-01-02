<?php

## Row versions in place (ultrascan-tickets#1567): the instance_row_versions and instance_procedures
## migrations on an instance built from the SQL before row versions, against a fresh install of the
## SQL after. tests/in-container.sh runs it in a throwaway container. Never point it at a real server.
##
## env SRC_SOCK: the server's socket, root reachable without a password; it also listens on 3306
##     US3_SQL_DIR: us3_sql with row versions; US3_SQL_BASE_DIR: us3_sql from before them

$repo = dirname( __DIR__ );
require_once "$repo/utility.php";
require_once "$repo/migrations.php";
require_once "$repo/instance_import.php";

$sock     = getenv( 'SRC_SOCK' );
$sql_dir  = getenv( 'US3_SQL_DIR' );
$base_dir = getenv( 'US3_SQL_BASE_DIR' );
$failures = 0;
$changes  = 0;
$reports  = [];

require_once __DIR__ . '/migration_helpers.php';


function value( $h, $sql ) {
    $row = mysqli_fetch_row( must( $h, $sql ) );
    return $row ? $row[ 0 ] : null;
}
function rows( $h, $sql ) {
    return mysqli_fetch_all( must( $h, $sql ), MYSQLI_ASSOC );
}
function load( $dir, $db, $file ) {
    global $sock;
    sh( "cd " . escapeshellarg( $dir ) . " && mysql --no-defaults -S $sock -u root $db < $file" );
}

if ( !$sql_dir || !$base_dir || !is_file( "$sql_dir/us3_row_version_tables.tsv" ) || !is_file( "$base_dir/us3.sql" ) ) {
    echo "FAIL: US3_SQL_DIR and US3_SQL_BASE_DIR must name us3_sql with and before row versions\n";
    exit( 1 );
}

$root = mysqli_connect( 'localhost', 'root', '', '', 0, $sock ); // NOSONAR a throwaway test server's root, as in-container.sh makes it
$backup_dir = '/var/tmp/rv-backups';
@mkdir( $backup_dir );

## An instance as the release before row versions built it, with its account, and data the
## migration must repair or keep: identical duplicate link rows, an empty solution GUID, report
## links from profile XML (one report named twice), history runs with no stages row, and two
## experiments of one investigator sharing a run ID.
function old_instance( $db ) {
    global $root, $base_dir;
    must( $root, "DROP DATABASE IF EXISTS $db" );
    must( $root, "CREATE DATABASE $db" );
    load( $base_dir, $db, 'us3.sql' );
    load( $base_dir, $db, 'us3_procedures.sql' );
    must( $root, "CREATE USER IF NOT EXISTS '{$db}_user'@'%' IDENTIFIED BY 'pw'" );
    must( $root, "GRANT ALL ON $db.* TO '{$db}_user'@'%'" );
    must( $root, "GRANT SELECT ON mysql.time_zone_name TO '{$db}_user'@'%'" );
    $d = $db;
    foreach ( [
        "INSERT INTO $d.people ( personID, personGUID, email, password, activated, userlevel, gmpReviewerRole, userNamePAM )
         VALUES ( 2, UUID(), 'a@example.org', MD5( 'pw' ), 1, 2, 'NONE', 'a' )",
        "SET FOREIGN_KEY_CHECKS = 0",
        "SET SESSION sql_mode = ''",
        "INSERT INTO $d.protocolPerson VALUES ( 1, 2 ), ( 1, 2 ), ( 1, 2 ), ( 2, 2 )",
        "INSERT INTO $d.projectPerson VALUES ( 5, 2 ), ( 5, 2 )",
        "INSERT INTO $d.solution ( solutionGUID, description ) VALUES ( NULL, 's-null' ), ( '', 's-empty' ), ( UUID(), 's-ok' )",
        "INSERT INTO $d.autoflowReport ( reportID, reportGUID ) VALUES ( 11, UUID() ), ( 12, UUID() ), ( 13, UUID() ), ( 14, UUID() )",
        "INSERT INTO $d.analysisprofile ( aprofileID, aprofileGUID, name, xml ) VALUES
           ( 1, UUID(), 'p1', '<AnalysisProfileData><analysis_profile><channel_parms report_id=\"11,12\"/><channel_parms report_id=\"13\"/></analysis_profile></AnalysisProfileData>' ),
           ( 2, UUID(), 'p2', '<AnalysisProfileData><analysis_profile><channel_parms report_id=\"13\"/></analysis_profile></AnalysisProfileData>' )",
        "INSERT INTO $d.autoflowHistory ( ID, protName, runName, status, corrRadii, expAborted, gmpRun, devRecord, expType )
         VALUES ( 40, 'p', 'r', 'E-SIGNATURES', 'NO', 'NO', 'YES', 'NO', 'VELOCITY' ),
                ( 41, 'p', 'r', 'E-SIGNATURES', 'NO', 'NO', 'YES', 'NO', 'VELOCITY' )",
        "INSERT INTO $d.experiment ( experimentID, instrumentID, experimentGUID, runID, type, runType, runTemp, label, comment, centrifugeProtocol )
         VALUES ( 7, 1, UUID(), 'dup-run', 'velocity', 'RA', 20, 'l', '', '' ), ( 8, 1, UUID(), 'other-run', 'velocity', 'RA', 20, 'l', '', '' ),
                ( 1, 1, UUID(), 'one-run', 'velocity', 'RA', 20, 'l', '', '' )",
        "INSERT INTO $d.experimentPerson VALUES ( 7, 2 ), ( 7, 2 ), ( 8, 2 ), ( 1, 2 )",
        "SET FOREIGN_KEY_CHECKS = 1",
        "SET SESSION sql_mode = DEFAULT",
    ] as $sql ) {
        must( $root, $sql );
    }
}

function instance_link( $db ) {
    return mysqli_connect( '127.0.0.1', "{$db}_user", 'pw', $db, 3306 );
}

function context( $db, $backup_dir ) {
    global $sql_dir;
    return [ 'label' => $db, 'sql_dir' => $sql_dir, 'sql_missing' => [], 'backup_dir' => $backup_dir,
             'cfg' => [ 'dbname' => $db, 'dbhost' => '127.0.0.1', 'dbusername' => "{$db}_user", 'dbpasswd' => 'pw' ],
             'mysql_options' => '--port=3306' ];
}

function migration( $id ) {
    foreach ( discover_migrations() as $m ) {
        if ( $m[ 'id' ] === $id ) {
            return $m[ 'run' ];
        }
    }
    echo "SETUP FAILED: no migration $id\n";
    exit( 2 );
}

function take_backup( $db ) {
    global $backup_dir, $sock;
    sleep( 1 );
    $file = "$backup_dir/$db-dump-" . date( 'Ymd-His' ) . ".sql";
    file_put_contents( $file, "-- dbutils dump started " . time() . "\n" );
    sh( "mysqldump --no-defaults -S $sock -u root --single-transaction --routines --triggers --events $db >> $file" );
    sh( "gzip -f $file" );
    return "$file.gz";
}

function upgrade( $db, $apply ) {
    global $reports, $root;
    $reports = [];
    $conn = instance_link( $db );
    migration( 'instance_row_versions' )( $conn, $db, $apply, context( $db, $GLOBALS[ 'backup_dir' ] ) );
    if ( !reports_with( 'FAIL' ) ) {
        migration( 'instance_access_tables' )( $conn, $db, $apply, context( $db, $GLOBALS[ 'backup_dir' ] ) );
    }
    if ( !reports_with( 'FAIL' ) ) {
        migration( 'instance_procedures' )( $conn, $db, $apply, context( $db, $GLOBALS[ 'backup_dir' ] ) );
    }
    mysqli_close( $conn );
}

## Everything about a schema that the migration must make match a fresh install
function schema_shape( $db ) {
    global $root;
    $shape = [];
    foreach ( rows( $root, "SELECT TABLE_NAME t, COLUMN_NAME c, ORDINAL_POSITION p, COLUMN_TYPE ty, IS_NULLABLE n, COLUMN_DEFAULT d, EXTRA e
                            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME NOT LIKE '\\_dbutils%'
                            ORDER BY t, p" ) as $r ) {
        $shape[] = "column {$r['t']}.{$r['p']} {$r['c']} {$r['ty']} null={$r['n']} default={$r['d']} {$r['e']}";
    }
    foreach ( rows( $root, "SELECT TABLE_NAME t, INDEX_NAME i, NON_UNIQUE u, GROUP_CONCAT( COLUMN_NAME ORDER BY SEQ_IN_INDEX ) c
                            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME NOT LIKE '\\_dbutils%'
                            GROUP BY t, i, u ORDER BY t, i" ) as $r ) {
        $shape[] = "index {$r['t']}.{$r['i']} unique=" . ( $r[ 'u' ] ? 0 : 1 ) . " ({$r['c']})";
    }
    foreach ( rows( $root, "SELECT TRIGGER_NAME n, EVENT_OBJECT_TABLE t, ACTION_TIMING a, EVENT_MANIPULATION e, ACTION_STATEMENT s
                            FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '$db' ORDER BY n" ) as $r ) {
        $shape[] = "trigger {$r['n']} {$r['t']} {$r['a']} {$r['e']} " . hash( 'sha256', $r[ 's' ] );
    }
    foreach ( rows( $root, "SELECT TABLE_NAME t FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$db' AND TABLE_TYPE = 'SEQUENCE'" ) as $r ) {
        $shape[] = "sequence {$r['t']}";
    }
    return $shape;
}

check( rv_checkout_problems( $sql_dir ) === [], "complete row-version checkout" );
$partial_dir = '/var/tmp/rv-' . bin2hex( random_bytes( 8 ) );
mkdir( $partial_dir );
file_put_contents( "$partial_dir/us3_procedures.sql", "SOURCE nested_missing.sql; -- note\n\\. another_missing.sql\n" );
file_put_contents( "$partial_dir/us3_claim_procs.sql", "SELECT 1;" );
check( in_array( 'us3_claim_procs.sql lacks the server clock function claim_clock_utc', rv_checkout_problems( $partial_dir ), true ),
       'refuse a checkout predating the server clock fix' );
check( in_array( 'nested_missing.sql is missing, empty or unreadable', rv_checkout_problems( $partial_dir ), true ),
       'name a missing included file before changing the database' );

check( in_array( 'another_missing.sql is missing, empty or unreadable', rv_checkout_problems( $partial_dir ), true ),
       'check shorthand include directives' );

## ------------------------------------------------------------------ fresh install, for comparison
must( $root, "DROP DATABASE IF EXISTS rv_fresh" );
must( $root, "CREATE DATABASE rv_fresh" );
foreach ( [ 'us3.sql', 'us3_procedures.sql', 'us3_counter_reset.sql', 'us3_row_version_triggers.sql' ] as $f ) {
    load( $sql_dir, 'rv_fresh', $f );
}

check( !rv_missing_foreign_keys( $root, 'rv_fresh', $sql_dir ), "fresh install has all four required foreign keys" );

## ------------------------------------------------------------------ preflight refusals
old_instance( 'rv_pre' );
$manifest = row_version_manifest( $sql_dir );
$conn = instance_link( 'rv_pre' );
$problems = row_version_preflight( $conn, 'rv_pre', $manifest, [ 'backup_dir' => $backup_dir ] );
check( count( preg_grep( '/no backup of rv_pre found/', $problems ) ) === 1, "preflight: no backup refuses", implode( "\n", $problems ) );
$dump = take_backup( 'rv_pre' );
check( rv_complete_dump( $dump, 'rv_pre' ) && !rv_complete_dump( $dump, 'rv_other' ), 'compressed dump must identify the expected instance' );
must( $root, "INSERT INTO rv_pre.lab ( labGUID, name ) VALUES ( UUID(), 'after the backup' )" );
touch( $dump, time() + 60 );
clearstatcache();
$problems = row_version_preflight( $conn, 'rv_pre', $manifest, [ 'backup_dir' => $backup_dir ] );
check( count( preg_grep( '/is not later than its last change/', $problems ) ) === 1, "preflight: a backup older than the last write refuses", implode( "\n", $problems ) );
## A binary backup newer than the last write counts too
sleep( 1 );
$binary = "$backup_dir/mariadb-binary-backup-" . date( 'YmdHis' );
mkdir( $binary );
check( (bool) row_version_backup_problems( $conn, 'rv_pre', $backup_dir ), 'an empty binary directory cannot authorize an upgrade' );
$partial = "$backup_dir/rv_pre-dump-incomplete.sql.gz";
touch( $partial );
check( (bool) row_version_backup_problems( $conn, 'rv_pre', $backup_dir ), 'a zero-byte dump refuses' );
file_put_contents( $partial, substr( file_get_contents( $dump ), 0, -8 ) );
check( (bool) row_version_backup_problems( $conn, 'rv_pre', $backup_dir ), 'a compressed dump without its checksum refuses' );
unlink( $partial );
mkdir( "$binary/rv_pre" );
file_put_contents( "$binary/BACKUP_MANIFEST.txt", "files: 1\nbytes: 4\nverification: per-file name+size match PASSED at noon\n" );
file_put_contents( "$binary/FILE_MANIFEST.txt", "rv_pre/lab.ibd\t4\n" );
check( (bool) row_version_backup_problems( $conn, 'rv_pre', $backup_dir ), 'missing binary data refuses even with a success manifest' );
file_put_contents( "$binary/rv_pre/lab.ibd", 'data' );
check( !row_version_backup_problems( $conn, 'rv_pre', $backup_dir ), 'a verified binary backup after the last write is accepted' );
unlink( "$binary/BACKUP_MANIFEST.txt" );
take_backup( 'rv_pre' );
must( $root, "CREATE TRIGGER rv_pre.site_trigger BEFORE UPDATE ON rv_pre.lab FOR EACH ROW SET NEW.name = NEW.name" );
must( $root, "INSERT INTO rv_pre.solution ( solutionGUID, description ) SELECT solutionGUID, 'copy' FROM rv_pre.solution WHERE description = 's-ok'" );
$other = instance_link( 'rv_pre' );
take_backup( 'rv_pre' );
$problems = row_version_preflight( $conn, 'rv_pre', $manifest, [ 'backup_dir' => $backup_dir ] );
check( count( preg_grep( '/already has trigger site_trigger/', $problems ) ) === 1, "preflight: a site trigger on a versioned table refuses", implode( "\n", $problems ) );
check( count( preg_grep( '/share GUID/', $problems ) ) === 1, "preflight: duplicate solution GUIDs refuse", implode( "\n", $problems ) );
check( count( preg_grep( '/other session/', $problems ) ) === 1, "preflight: another session refuses", implode( "\n", $problems ) );
mysqli_close( $other );
## Another account's session, seen through a connection with PROCESS
$desktop_link = mysqli_connect( 'localhost', 'root', '', 'rv_pre', 0, $sock ); // NOSONAR a throwaway test server's root, as in-container.sh makes it
$problems = row_version_preflight( $conn, 'rv_pre', $manifest, [ 'backup_dir' => $backup_dir, 'process_conn' => $root ] );
check( count( preg_grep( '/other session/', $problems ) ) === 1, "preflight: another account's session refuses through process_conn", implode( "\n", $problems ) );
mysqli_close( $desktop_link );
## A process_conn without PROCESS sees only its own sessions; the instance account's still count
must( $root, "CREATE USER IF NOT EXISTS 'rv_noprocess'@'%' IDENTIFIED BY 'pw'" );
$noprocess = mysqli_connect( '127.0.0.1', 'rv_noprocess', 'pw', '', 3306 );
$other = instance_link( 'rv_pre' );
$problems = row_version_preflight( $conn, 'rv_pre', $manifest, [ 'backup_dir' => $backup_dir, 'process_conn' => $noprocess ] );
check( count( preg_grep( '/other session/', $problems ) ) === 1, "preflight: an instance session counts though process_conn cannot see it", implode( "\n", $problems ) );
mysqli_close( $other );
mysqli_close( $noprocess );
$before = schema_shape( 'rv_pre' );
$reports = [];
migration( 'instance_row_versions' )( $conn, 'rv_pre', true, context( 'rv_pre', $backup_dir ) );
check( reports_with( 'FAIL' ) && !reports_with( 'done' ), "a failed preflight reports FAIL and changes nothing", report_text() );
check( schema_shape( 'rv_pre' ) === $before, "the schema is untouched after a failed preflight" );
mysqli_close( $conn );

## An instance off the release's schema, or with drifted live and history columns, is left alone
old_instance( 'rv_off' );
take_backup( 'rv_off' );
must( $root, "ALTER TABLE rv_off.people DROP COLUMN userNamePAM" );
must( $root, "ALTER TABLE rv_off.autoflowHistory ADD COLUMN extra INT NULL" );
take_backup( 'rv_off' );
$conn = instance_link( 'rv_off' );
$problems = row_version_preflight( $conn, 'rv_off', $manifest, [ 'backup_dir' => $backup_dir, 'sql_dir' => $sql_dir ] );
check( count( preg_grep( '/not on the release.s schema.*people.userNamePAM/', $problems ) ) === 1, "preflight: an instance off the release's schema refuses", implode( "\n", $problems ) );
check( count( preg_grep( '/autoflowHistory do not have the same columns/', $problems ) ) === 1, "preflight: drifted live and history columns refuse", implode( "\n", $problems ) );
mysqli_close( $conn );

## The earlier UTC migration's writes to people_audit do not make the backup look old
old_instance( 'rv_audit' );
take_backup( 'rv_audit' );
must( $root, "INSERT INTO rv_audit.people_audit ( personID, action ) SELECT 2, 'x' FROM DUAL WHERE 0" );
must( $root, "CREATE TABLE rv_audit._dbutils_people_audit_utc_migrated ( id INT )" );
must( $root, "INSERT INTO rv_audit._dbutils_people_audit_utc_migrated VALUES ( 1 )" );
$conn = instance_link( 'rv_audit' );
check( !preg_grep( '/backup/', row_version_preflight( $conn, 'rv_audit', $manifest, [ 'backup_dir' => $backup_dir ] ) ),
       "preflight: dbutils' own tables do not count as the last change" );
mysqli_close( $conn );

## ------------------------------------------------------------------ the migration
old_instance( 'rv_up' );
must( $root, "UPDATE rv_up.experiment SET runID='DUP-RUN' WHERE experimentID=8" );
foreach ( [ false, true ] as $apply ) {
    upgrade( 'rv_up', $apply );
    check( reports_with( 'FAIL' ) && stripos( report_text(), 'dup-run' ) !== false && strpos( report_text(), '7,8' ) !== false,
           "name both experiments before any procedure load", report_text() );
}
must( $root, "UPDATE rv_up.experiment SET runID='other-run' WHERE experimentID=8" );
take_backup( 'rv_up' );
$changes = 0;
upgrade( 'rv_up', false );
check( !reports_with( 'FAIL' ) && reports_with( 'todo' ) && $changes === 0, "dry run: todo, no change", report_text() );
upgrade( 'rv_up', true );
check( !reports_with( 'FAIL' ), "apply: no failure", report_text() );
$fresh = schema_shape( 'rv_fresh' );
$up    = schema_shape( 'rv_up' );
check( $up === $fresh, "the upgraded instance has the fresh install's columns, indexes, triggers and sequence",
       "only upgraded:\n  " . implode( "\n  ", array_diff( $up, $fresh ) ) . "\nonly fresh:\n  " . implode( "\n  ", array_diff( $fresh, $up ) ) );

check( !rv_missing_foreign_keys( $root, 'rv_up', $sql_dir ), "rv_up: all four required references installed" );
check( value( $root, "SELECT COUNT(*) FROM rv_up.experimentPerson WHERE experimentID = 7 AND personID = 2" ) == 1,
       "rv_up: one copy of the experiment link" );
check( value( $root, "SELECT COUNT(*) FROM rv_up.projectPerson WHERE projectID = 5 AND personID = 2" ) == 1,
       "rv_up: one copy of the project link" );
check( value( $root, "SELECT COUNT(*) FROM rv_up.protocolPerson" ) == 2, "identical duplicate link rows reduced to one" );
check( value( $root, "SELECT COUNT(*) FROM rv_up.solution WHERE solutionGUID = '' OR solutionGUID IS NULL" ) == 0, "empty solution GUIDs filled" );
check( value( $root, "SELECT GROUP_CONCAT( reportID, ':', COALESCE( aprofileID, '-' ) ORDER BY reportID ) FROM rv_up.autoflowReport" ) === '11:1,12:1,13:-,14:-',
       "reports linked to their one profile; a report named twice or never stays unlinked" );
check( value( $root, "SELECT GROUP_CONCAT( autoflowID, ':', reporting ORDER BY autoflowID ) FROM rv_up.autoflowStages" ) === '40:COMPLETED,41:COMPLETED',
       "history runs got a stages row with reporting COMPLETED" );
check( value( $root, "SELECT GROUP_CONCAT( runID ORDER BY runID ) FROM rv_up.experimentRunReservation WHERE personID = 2" ) === 'dup-run,one-run,other-run',
       "one reservation per investigator and run ID" );
check( value( $root, "SELECT COUNT(*) FROM rv_up.lab WHERE rowVersion <> 0 OR rowUpdatedAt IS NOT NULL" ) == 0, "existing rows read version 0 with no time" );
$conn = instance_link( 'rv_up' );
must( $conn, "SET @US3_ACTING_ID = 2, @US3_CLIENT = 'test/rv'" );
must( $conn, "UPDATE lab SET name = 'changed' WHERE labID = 1" );
$row = mysqli_fetch_assoc( must( $conn, "SELECT rowVersion, rowUpdatedBy, rowUpdatedVia FROM lab WHERE labID = 1" ) );
check( $row[ 'rowVersion' ] > 0 && $row[ 'rowUpdatedBy' ] == 2 && $row[ 'rowUpdatedVia' ] === 'test/rv', "the triggers version and attribute a change", json_encode( $row ) );
check( value( $root, "SELECT DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = 'rv_up' LIMIT 1" ) === 'rv_up_user@%',
       "the triggers' definer is the instance account" );
must( $conn, "INSERT INTO autoflow ( protName, runName, status, corrRadii, expAborted, gmpRun, devRecord, expType )
              VALUES ( 'p', 'r', 'LIVE_UPDATE', 'NO', 'NO', 'YES', 'NO', 'VELOCITY' )" );
check( mysqli_insert_id( $conn ) > 41, "a new run's ID is above the history runs" );
## An enum left out takes its first value under the trigger, in strict mode too
must( $conn, "SET SESSION sql_mode = 'STRICT_TRANS_TABLES'" );
must( $conn, "INSERT INTO autoflowGMPReportEsign ( autoflowID ) VALUES ( 42 )" );
check( value( $conn, "SELECT eSignStatusAll FROM autoflowGMPReportEsign WHERE ID = " . mysqli_insert_id( $conn ) ) === 'NO',
       "an enum left out of an insert takes its first value" );
mysqli_close( $conn );

## A dbutils tool's writes record no person, even after a procedure call set @US3_ID
$conn = instance_link( 'rv_up' );
must( $conn, "SET @US3_ID = 2" );
check( set_unattended_attribution( $conn ), "set_unattended_attribution" );
must( $conn, "UPDATE lab SET name = 'by a tool' WHERE labID = 1" );
$tool = mysqli_fetch_assoc( must( $conn, "SELECT rowUpdatedBy, rowUpdatedVia FROM lab WHERE labID = 1" ) );
check( $tool[ 'rowUpdatedBy' ] === null && strpos( $tool[ 'rowUpdatedVia' ], 'dbutils/row_versions_test' ) === 0,
       "a dbutils tool's change records no person and the tool", json_encode( $tool ) );
mysqli_close( $conn );
$row = mysqli_fetch_assoc( must( $root, "SELECT rowVersion, rowUpdatedBy, rowUpdatedVia FROM rv_up.lab WHERE labID = 1" ) );

check( value( $root, "SELECT COUNT(*) FROM rv_up.experiment JOIN rv_up.experimentPerson USING (experimentID)
                      WHERE experimentID = 1 AND personID = 2 AND runID = 'one-run'" ) == 1, 'experiment 1 and owner preserved' );
check( value( $root, "SELECT COUNT(*) FROM rv_up.experiment WHERE experimentID IN (7,8)" ) == 2, 'both experiments preserved' );
check( value( $root, "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = 'rv_up'
                       AND ROUTINE_NAME IN ('claim_take','claim_renew','claim_verify','verify_experiment_permission')" ) == 4,
       'claim and experiment checks installed' );

$counters = instance_auto_increments( $root, 'rv_up' );
check( isset( $counters['lab'], $counters['experiment'] ) && !isset( $counters['us3_row_version_seq'] )
       && $counters['experiment'] > value( $root, 'SELECT MAX(experimentID) FROM rv_up.experiment' ),
       'export retains live AUTO_INCREMENT counters alongside the sequence' );

$conn = instance_link( 'rv_up' );
must( $conn, "SET timestamp = 946684800" );
check( value( $conn, 'SELECT YEAR(claim_clock_utc())' ) > 2000, 'claim clock ignores a shifted session timestamp' );
must( $conn, 'SET timestamp = DEFAULT' );
$owner = value( $conn, "SELECT personGUID FROM people WHERE personID = 2" );
check( value( $conn, "SELECT verify_experiment_permission('$owner', 'pw', 1)" ) == 0, 'owner retains experiment 1' );
must( $conn, "INSERT INTO people (personGUID, email, password, activated, userlevel, gmpReviewerRole, userNamePAM)
              VALUES (UUID(), 'other@example.org', MD5('pw'), 1, 1, 'NONE', 'other')" );
$other = value( $conn, "SELECT personGUID FROM people WHERE email = 'other@example.org'" );
check( value( $conn, "SELECT verify_experiment_permission('$other', 'pw', 1)" ) != 0, 'unrelated user refused experiment 1' );
mysqli_close( $conn );

## A rerun changes nothing
$changes = 0;
upgrade( 'rv_up', true );
check( !reports_with( 'FAIL' ) && !reports_with( 'todo' ) && $changes === 0, "rerun: ok, nothing to change", report_text() );

## ------------------------------------------------------------------ resume after a failed step
old_instance( 'rv_resume' );
take_backup( 'rv_resume' );
$conn = instance_link( 'rv_resume' );
$steps = array_keys( row_version_steps() );
foreach ( array_slice( $steps, 0, 4 ) as $step ) {
    row_version_run_step( $conn, 'rv_resume', $step, $manifest, $sql_dir, function () { return [ true, '' ]; } );
    row_version_mark_done( $conn, 'rv_resume', $step );
}
mysqli_close( $conn );
## The steps done wrote to the instance after the backup; the resumed run still goes ahead
upgrade( 'rv_resume', true );
check( !reports_with( 'FAIL' ), "resumed from the recorded step", report_text() );
$resumed = array_column( reports_with( 'done' ), 1 );
check( !preg_grep( '/primary keys on the link tables/', $resumed ) && preg_grep( '/rowVersion, rowUpdatedAt/', $resumed ),
       "only the steps not yet recorded ran", implode( "\n", $resumed ) );
check( schema_shape( 'rv_resume' ) === $fresh, "the resumed instance matches the fresh install" );

if ( rv_reservation_rule( $sql_dir ) === 'CASCADE' ) {
    ## Upgrade the first 4.3 reservation rule even if the foreign-key step was recorded.
    must( $root, "ALTER TABLE rv_resume.experimentRunReservation DROP FOREIGN KEY fk_experimentRunReservation_personID" );
    must( $root, "ALTER TABLE rv_resume.experimentRunReservation ADD CONSTRAINT fk_experimentRunReservation_personID
                   FOREIGN KEY (personID) REFERENCES rv_resume.people(personID) ON DELETE RESTRICT ON UPDATE RESTRICT" );
    check( count( rv_missing_foreign_keys( $root, 'rv_resume', $sql_dir ) ) === 1, "old reservation constraint needs replacement" );
    take_backup( 'rv_resume' );
    upgrade( 'rv_resume', true );
    check( !reports_with( 'FAIL' ) && !rv_missing_foreign_keys( $root, 'rv_resume', $sql_dir ), "update only the reservation rule", report_text() );
    check( value( $root, "SELECT COUNT(*) FROM rv_resume.experimentRunReservation" ) == 3, "keep reservations during upgrade" );
}

## Recorded steps cannot stand in for keys lost during a restore.
must( $root, "ALTER TABLE rv_resume.projectPerson DROP PRIMARY KEY" );
upgrade( 'rv_resume', false );
check( strpos( report_text(), 'projectPerson' ) !== false, "check identifies the missing key", report_text() );
take_backup( 'rv_resume' );
upgrade( 'rv_resume', true );
check( !reports_with( 'FAIL' ) && rv_has_primary_key( $root, 'rv_resume', 'projectPerson' ), "apply restores the missing key", report_text() );

## A previously completed migration lacks the new keys. Orphans must stop it before any DDL.
foreach ( row_version_foreign_keys( rv_reservation_rule( $sql_dir ) ) as [ $table, $column, $parent ] ) {
    must( $root, "ALTER TABLE rv_resume.$table DROP FOREIGN KEY fk_{$table}_$column" );
}
must( $root, "DELETE FROM rv_resume._dbutils_row_versions WHERE step = 'foreign-keys'" );
must( $root, "INSERT INTO rv_resume.autoflowReportRunState (autoflowID, reportID) VALUES (40, 11), (999, 11)" );
take_backup( 'rv_resume' );
upgrade( 'rv_resume', true );
check( strpos( report_text(), 'autoflowID=999' ) !== false && count( rv_missing_foreign_keys( $root, 'rv_resume', $sql_dir ) ) === 4,
       "old migration: report an orphan before adding any keys", report_text() );
must( $root, "DELETE FROM rv_resume.autoflowReportRunState WHERE autoflowID = 999" );
take_backup( 'rv_resume' );
upgrade( 'rv_resume', true );
check( !reports_with( 'FAIL' ) && !rv_missing_foreign_keys( $root, 'rv_resume', $sql_dir ), "old migration: all four keys added", report_text() );
check( value( $root, "SELECT COUNT(*) FROM rv_resume.autoflowReportRunState WHERE autoflowID = 40" ) == 1,
       "archived state survives the upgrade" );
upgrade( 'rv_resume', true );
check( !reports_with( 'FAIL' ) && !reports_with( 'todo' ), "old migration: rerun has nothing to do", report_text() );

## ------------------------------------------------------------------ an instance built from the new us3.sql
must( $root, "CREATE USER IF NOT EXISTS 'rv_fresh_user'@'%' IDENTIFIED BY 'pw'" );
must( $root, "GRANT ALL ON rv_fresh.* TO 'rv_fresh_user'@'%'" );
must( $root, "GRANT SELECT ON mysql.time_zone_name TO 'rv_fresh_user'@'%'" );
$reports = [];
$changes = 0;
$conn = instance_link( 'rv_fresh' );
migration( 'instance_row_versions' )( $conn, 'rv_fresh', true, context( 'rv_fresh', '/nonexistent' ) );
check( !reports_with( 'FAIL' ) && !reports_with( 'todo' ) && $changes === 1, "a fresh instance verifies counters without a backup", report_text() );
check( count( row_version_steps_done( $conn, 'rv_fresh' ) ) === count( $steps ), "and is recorded as done" );
## Rebuilt instances and completed migrations must still check the run names.
must( $root, "INSERT INTO rv_fresh.people (personID,personGUID,email,password,activated,userlevel,gmpReviewerRole,userNamePAM)
               VALUES (2,UUID(),'rebuilt@example.org',MD5('pw'),1,2,'NONE','rebuilt')" );
must( $root, "SET FOREIGN_KEY_CHECKS=0" );
must( $root, "INSERT INTO rv_fresh.experiment (experimentID,instrumentID,experimentGUID,runID,type,runType,dateBegin,runTemp,label,comment,centrifugeProtocol)
               VALUES (7,1,UUID(),'rebuilt','velocity','RA',CURDATE(),20,'l','',''), (8,1,UUID(),'rebuilt','velocity','RA',CURDATE(),20,'l','','')" );
must( $root, "INSERT INTO rv_fresh.experimentPerson (experimentID,personID) VALUES (7,2),(8,2)" );
must( $root, "SET FOREIGN_KEY_CHECKS=1" );
migration( 'instance_row_versions' )( $conn, 'rv_fresh', false, context( 'rv_fresh', '/nonexistent' ) );
check( reports_with( 'FAIL' ) && strpos( report_text(), 'rebuilt' ) !== false && strpos( report_text(), '7,8' ) !== false,
       'rebuilt instance reports ambiguous runs', report_text() );
$reports = [];
must( $root, "UPDATE rv_fresh.experiment SET runID='resolved' WHERE experimentID=8" );

## A data-only restore can leave a new sequence below the restored versions.
must( $root, "INSERT INTO rv_fresh.lab (labGUID,name) VALUES(UUID(),'restored')" );
$version = value( $root, "SELECT MAX(rowVersion) FROM rv_fresh.lab" );
must( $root, "ALTER SEQUENCE rv_fresh.us3_row_version_seq RESTART WITH 1" );
check( (bool) row_version_problems( $conn, 'rv_fresh', $manifest, false, $sql_dir ), "detect stale sequence" );
must( $root, "DROP TABLE rv_fresh._dbutils_row_versions" );
migration( 'instance_row_versions' )( $conn, 'rv_fresh', true, context( 'rv_fresh', '/nonexistent' ) );
must( $root, "UPDATE rv_fresh.lab SET name='edited' WHERE name='restored'" );
check( !reports_with( 'FAIL' ) && value( $root, "SELECT rowVersion FROM rv_fresh.lab WHERE name='edited'" ) > $version,
       "first edit after restore advances the version", report_text() );
mysqli_close( $conn );

## ------------------------------------------------------------------ import: data, counter reset, triggers
## A data-only export of the upgraded instance, as dbupgrade's stage1 makes it, into an instance built
## from us3.sql as stage2 builds one. Versions and attribution are kept; the sequence ends above them.
must( $root, "DROP DATABASE IF EXISTS rv_import" );
must( $root, "CREATE DATABASE rv_import" );
foreach ( [ '_dbutils_web_account', '_dbutils_token_accounts' ] as $table ) {
    must( $root, "CREATE TABLE rv_up.$table ( checksum CHAR(64) NOT NULL )" );
    must( $root, "INSERT INTO rv_up.$table VALUES ('old')" );
}
check( access_checkout_problems( $sql_dir ) === [], 'complete access checkout' );
check( in_array( 'us3.sql lacks access_entitlement', access_checkout_problems( $partial_dir ), true ), 'fail before loading an incomplete access checkout' );
$export_path = '/var/tmp/rv_up.sql';
$dump_cmd = dbmigrate_export_command( 'rv_up', $export_path );
sh( str_replace( '--defaults-file=my.cnf', "--no-defaults -S $sock", $dump_cmd ) );
foreach ( instance_local_markers() as $table ) {
    check( strpos( file_get_contents( $export_path ), $table ) === false, "export excludes $table" );
}
check( strpos( file_get_contents( $export_path ), 'CREATE TRIGGER' ) === false, "the export carries no triggers" );
load( $sql_dir, 'rv_import', 'us3.sql' );
load( $sql_dir, 'rv_import', 'us3_procedures.sql' );
check( prepare_imported_instance_schema( $root, 'rv_import' ), "prepare_imported_instance_schema" );
foreach ( [ 'abstractCenterpiece', 'abstractRotor', 'bufferComponent', 'editedData', 'lab', 'rotor', 'rotorCalibration' ] as $t ) {
    must( $root, "DELETE FROM rv_import.$t" );
}
require_once "$repo/charset.php";
$record = '/var/tmp/rv_policy.json';
file_put_contents( $record, json_encode( [ 'tables' => [] ] ) );
check( !imported_policy_has_rows( $record ), 'older dumps keep the shipped baseline' );
file_put_contents( $record, json_encode( [ 'tables' => charset_fingerprints( $root, 'rv_up' ) ] ) );
if ( imported_policy_has_rows( $record ) ) {
    must( $root, "DELETE FROM rv_import.access_policy_baseline" );
}
sh( "mysql --no-defaults -S $sock -u root rv_import < /var/tmp/rv_up.sql" );
load( $sql_dir, 'rv_import', 'us3_counter_reset.sql' );
load( $sql_dir, 'rv_import', 'us3_row_version_triggers.sql' );
$imported = mysqli_fetch_assoc( must( $root, "SELECT rowVersion, rowUpdatedBy, rowUpdatedVia FROM rv_import.lab WHERE labID = 1" ) );
check( $imported == $row, "imported versions and attribution kept", json_encode( $imported ) . ' vs ' . json_encode( $row ) );
must( $root, "INSERT INTO rv_import.lab ( labGUID, name ) VALUES ( UUID(), 'after import' )" );
check( value( $root, "SELECT rowVersion FROM rv_import.lab WHERE name = 'after import'" ) > $row[ 'rowVersion' ], "new versions above the imported ones" );

## Stage2 must discover invalid data before touching the source instance.
$client = "mysql --no-defaults -S $sock -u root";
$trial = '/var/tmp/rv_trial.sql.gz';
$trial_record = '/var/tmp/rv_trial.json';
foreach ( [ 'rv_up', 'rv_pre' ] as $source ) {
    sh( "mysqldump --no-defaults -S $sock -u root --no-create-info --complete-insert --skip-triggers"
        . instance_export_exclusions( $source ) . " $source | gzip > $trial" );
    charset_write_record( $root, $source, [], [], $trial_record );
    $issues = rehearse_instance_data( $root, $client, $sql_dir, $trial, $trial_record );
    check( $source === 'rv_up' ? !$issues : (bool) preg_grep( '/share GUID/', $issues ),
           "stage2 rehearses $source before replacement", implode( "\n", $issues ) );
}
check( value( $root, "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '_dbutils_rehearsal'" ) == 0,
       'rehearsal removes its scratch database after success and refusal' );

must( $root, 'CREATE DATABASE _dbutils_rehearsal' );
check( (bool) rehearse_instance_data( $root, $client, $sql_dir, $trial, $trial_record ),
       'refuse a concurrent rehearsal' );
must( $root, 'DROP DATABASE _dbutils_rehearsal' );

## An import whose counter reset fails leaves that step for uslims_upgrade.php
must( $root, "DROP DATABASE IF EXISTS rv_import_fail" );
must( $root, "CREATE DATABASE rv_import_fail" );
load( $sql_dir, 'rv_import_fail', 'us3.sql' );
load( $sql_dir, 'rv_import_fail', 'us3_procedures.sql' );
row_version_mark_done( $root, 'rv_import_fail', 'counters' );
$error = row_version_import_complete( $root, 'rv_import_fail', $sql_dir, "false", $root );
check( strpos( $error, 'us3_counter_reset.sql' ) !== false, "a failed counter reset is reported", $error );
check( !isset( row_version_steps_done( $root, 'rv_import_fail' )[ 'counters' ] ), "and its step is not recorded as done" );

## An older instance's dump, with identical duplicate link rows and empty GUIDs, imports, and gets
## the same repairs and backfills as in place
old_instance( 'rv_old' );
must( $root, "DROP DATABASE IF EXISTS rv_import2" );
must( $root, "CREATE DATABASE rv_import2" );
sh( "mysqldump --no-defaults -S $sock -u root --no-create-info --complete-insert --skip-triggers rv_old > /var/tmp/rv_old.sql" );
load( $sql_dir, 'rv_import2', 'us3.sql' );
load( $sql_dir, 'rv_import2', 'us3_procedures.sql' );
prepare_imported_instance_schema( $root, 'rv_import2' );
check( row_version_import_relax( $root, 'rv_import2' )[ 0 ], "row_version_import_relax" );
foreach ( [ 'abstractCenterpiece', 'abstractRotor', 'bufferComponent', 'editedData', 'lab', 'rotor', 'rotorCalibration' ] as $t ) {
    must( $root, "DELETE FROM rv_import2.$t" );
}
sh( "mysql --no-defaults -S $sock -u root rv_import2 < /var/tmp/rv_old.sql" );
$error = row_version_import_complete( $root, 'rv_import2', $sql_dir, "mysql --no-defaults -S $sock -u root rv_import2", $root );
check( $error === '', "row_version_import_complete, as stage2 and stage3 run it", $error );
check( !rv_missing_foreign_keys( $root, 'rv_import2', $sql_dir ), "rv_import2: all four restrictive references installed" );
check( value( $root, "SELECT COUNT(*) FROM rv_import2.experimentPerson WHERE experimentID = 7 AND personID = 2" ) == 1,
       "rv_import2: one copy of the experiment link" );
check( value( $root, "SELECT COUNT(*) FROM rv_import2.projectPerson WHERE projectID = 5 AND personID = 2" ) == 1,
       "rv_import2: one copy of the project link" );
check( value( $root, "SELECT COUNT(*) FROM rv_import2.protocolPerson" ) == 2, "import: identical duplicate link rows reduced to one" );
check( value( $root, "SELECT GROUP_CONCAT( reportID, ':', COALESCE( aprofileID, '-' ) ORDER BY reportID ) FROM rv_import2.autoflowReport" ) === '11:1,12:1,13:-,14:-',
       "import: reports linked" );
check( value( $root, "SELECT COUNT(*) FROM rv_import2.autoflowStages WHERE reporting = 'COMPLETED'" ) == 2, "import: history runs got a stages row" );
check( value( $root, "SELECT GROUP_CONCAT( runID ORDER BY runID ) FROM rv_import2.experimentRunReservation WHERE personID = 2" ) === 'dup-run,one-run,other-run',
       "import: one reservation per investigator and run ID, as for the in-place upgrade" );
check( schema_shape( 'rv_import2' ) === $fresh, "import: the instance matches the fresh install" );
check( count( row_version_steps_done( $root, 'rv_import2' ) ) === count( $steps ), "import: every step recorded" );

## A dump can bypass even installed keys. Do not certify dangling state or delete it.
must( $root, "SET FOREIGN_KEY_CHECKS = 0" );
must( $root, "INSERT INTO rv_import2.autoflowReportRunState (autoflowID, reportID) VALUES (40, 999)" );
must( $root, "SET FOREIGN_KEY_CHECKS = 1" );
list( $ok, $why ) = row_version_import_finish( $root, 'rv_import2', $sql_dir );
check( !$ok && strpos( $why, 'reportID=999' ) !== false, "import: dangling report detected despite installed keys", $why );
check( value( $root, "SELECT COUNT(*) FROM rv_import2.autoflowReportRunState WHERE reportID = 999" ) == 1,
       "import: the unresolved record is preserved for repair" );
must( $root, "DELETE FROM rv_import2.autoflowReportRunState WHERE reportID = 999" );
list( $ok, $why ) = row_version_import_finish( $root, 'rv_import2', $sql_dir );
check( $ok && schema_shape( 'rv_import2' ) === $fresh, "import: retry after repair preserves the schema", $why );

## ------------------------------------------------------------------ a later release versions another table
## Its manifest names abstractChannel too; the upgraded instance gets the columns and the triggers
## without a migration of its own.
$earlier = $sql_dir;
$sql_dir = "$partial_dir/later";
sh( "cp -r " . escapeshellarg( $earlier ) . " " . escapeshellarg( $sql_dir ) );
file_put_contents( "$sql_dir/us3_row_version_tables.tsv",
                   "abstractChannel\tabstractChannel\treference\tabstractChannelID\tabstractChannelID = ?\t-\n", FILE_APPEND );
$excluded = preg_replace( '/^abstractChannel\t.*\n/m', '', file_get_contents( "$sql_dir/us3_row_version_excluded.tsv" ) );
file_put_contents( "$sql_dir/us3_row_version_excluded.tsv", $excluded );
sh( "php $sql_dir/tools/generate_row_versions.php" );
$changes = 0;
upgrade( 'rv_up', true );
check( count( preg_grep( '/backup/', array_column( reports_with( 'FAIL' ), 1 ) ) ) > 0 && $changes === 0,
       "a later manifest's table: refused without a backup newer than the last change", report_text() );
take_backup( 'rv_up' );
upgrade( 'rv_up', true );
check( !reports_with( 'FAIL' ) && $changes > 0, "a later manifest's table: columns added and triggers loaded", report_text() );
check( value( $root, "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = 'rv_up' AND EVENT_OBJECT_TABLE = 'abstractChannel'" ) == 2,
       "the later table has both triggers" );
$changes = 0;
upgrade( 'rv_up', true );
check( !reports_with( 'FAIL' ) && $changes === 0, "and a rerun changes nothing", report_text() );
$sql_dir = $earlier;

foreach ( [ 'rv_fresh', 'rv_pre', 'rv_up', 'rv_resume', 'rv_import', 'rv_import2', 'rv_old', 'rv_off', 'rv_audit', 'rv_import_fail' ] as $db ) {
    must( $root, "DROP DATABASE IF EXISTS $db" );
}
echo $failures ? "$failures FAILED\n" : "all passed\n";
exit( $failures ? 1 : 0 );
