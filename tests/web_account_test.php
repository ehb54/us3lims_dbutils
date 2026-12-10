<?php

## The instance_web_account migration on an instance upgraded in place: the account_session table, the
## restricted web account, its overlay entries, and a rerun that finds nothing to do. tests/in-container.sh
## runs it in a throwaway container. Never point it at a real server.
##
## env SRC_SOCK: the server's socket, root reachable without a password; it also listens on 3306
##     US3_SQL_DIR: us3_sql with the account procedures and tools/web_runtime_account.sh

$repo = dirname( __DIR__ );
require_once "$repo/utility.php";
require_once "$repo/migrations.php";
require_once "$repo/row_versions.php";

$sock    = getenv( 'SRC_SOCK' );
$sql_dir = getenv( 'US3_SQL_DIR' );
$failures = 0;
$changes  = 0;
$reports  = [];

function check( $ok, $what, $detail = "" ) {
    global $failures;
    echo ( $ok ? "ok   " : "FAIL " ) . $what . "\n";
    if ( !$ok ) {
        $failures++;
        if ( $detail != "" ) {
            echo "       " . str_replace( "\n", "\n       ", rtrim( $detail ) ) . "\n";
        }
    }
}
function report( $status, $msg ) {
    global $reports;
    $reports[] = [ $status, $msg ];
}
function reason( $text ) {
    return trim( (string) $text );
}
function reports_with( $status ) {
    global $reports;
    return array_values( array_filter( $reports, function ( $r ) use ( $status ) { return $r[ 0 ] === $status; } ) );
}
function report_text() {
    global $reports;
    return implode( "\n", array_map( function ( $r ) { return "[{$r[0]}] {$r[1]}"; }, $reports ) );
}
## uslims_upgrade.php's own writer keeps a backup; the test needs only the write.
function write_file( $path, $contents ) {
    global $changes;
    file_put_contents( $path, $contents );
    $changes++;
}
function must( $h, $sql ) {
    $r = mysqli_query( $h, $sql );
    if ( !$r ) {
        echo "SETUP FAILED: " . substr( $sql, 0, 300 ) . ": " . mysqli_error( $h ) . "\n";
        exit( 2 );
    }
    return $r;
}
function sh( $cmd ) {
    exec( "( $cmd ) 2>&1", $out, $rc );
    if ( $rc !== 0 ) {
        echo "SETUP FAILED: $cmd\n" . implode( "\n", $out ) . "\n";
        exit( 2 );
    }
}
function denied( $h, $sql ) {
    try {
        return !mysqli_query( $h, $sql ) && in_array( mysqli_errno( $h ), [ 1142, 1143, 1044 ], true );
    } catch ( mysqli_sql_exception $e ) {
        return in_array( $e->getCode(), [ 1142, 1143, 1044 ], true );
    }
}

if ( !$sql_dir || !is_executable( "$sql_dir/tools/web_runtime_account.sh" ) ) {
    echo "skipped: US3_SQL_DIR must name us3_sql with tools/web_runtime_account.sh\n";
    exit( 0 );
}

$root = mysqli_connect( 'localhost', 'root', '', '', 0, $sock ); // NOSONAR a throwaway test server's root, as in-container.sh makes it
$db   = 'uslims3_webacct';
must( $root, "DROP DATABASE IF EXISTS $db" );
must( $root, "CREATE DATABASE $db" );
foreach ( [ 'us3.sql', 'us3_procedures.sql', 'us3_counter_reset.sql', 'us3_row_version_triggers.sql' ] as $file ) {
    sh( "cd " . escapeshellarg( $sql_dir ) . " && mysql --no-defaults -S $sock -u root $db < $file" );
}
must( $root, "CREATE USER IF NOT EXISTS 'webacct_owner'@'%' IDENTIFIED BY 'owner-pw'" );
must( $root, "GRANT ALL ON $db.* TO 'webacct_owner'@'%'" );
## An instance upgraded in place has no sign-in table yet
must( $root, "DROP TABLE $db.account_session" );
must( $root, "INSERT INTO $db.people ( personID, personGUID, email, password, activated, userlevel, gmpReviewerRole, userNamePAM )
              VALUES ( 2, UUID(), 'a@example.org', MD5( 'pw' ), 1, 4, 'NONE', 'a' )" );

$overlay_dir = sys_get_temp_dir() . '/webacct-overlay';
@mkdir( $overlay_dir );
$overlay = "$overlay_dir/$db.php";
$values  = [ 'org_site' => 'x/' . $db, 'admin' => 'A', 'admin_phone' => '', 'admin_email' => 'a@example.org',
             'dbusername' => 'webacct_owner', 'dbpasswd' => 'owner-pw', 'dbname' => $db, 'dbhost' => '127.0.0.1',
             'secure_user' => '', 'secure_pw' => '', 'last_update' => '2026/12/10', 'copyright_date' => '2026' ];
file_put_contents( $overlay, "<?php\nreturn " . var_export( [ 'schema_version' => 1, 'instance' => $db, 'values' => $values ], true ) . ";\n" );

$cfg  = [ 'dbhost' => '127.0.0.1', 'dbusername' => 'webacct_owner', 'dbpasswd' => 'owner-pw', 'dbname' => $db ];
$conn = mysqli_connect( '127.0.0.1', 'webacct_owner', 'owner-pw', $db );
$context = [ 'label' => $db, 'cfg' => $cfg, 'sql_dir' => $sql_dir, 'sql_missing' => [], 'instance_path' => $overlay ];
putenv( 'DBPW=' );   // the throwaway server's root has no password
$migration = null;
foreach ( discover_migrations() as $m ) {
    if ( $m[ 'id' ] === 'instance_web_account' ) {
        $migration = $m;
    }
}
check( $migration !== null, 'the migration is discovered' );

## The schema check leaves the sign-in table to this migration
check( in_array( 'account_session', web_account_added_objects(), true ), 'account_session is an in-place addition' );

## A dry run reports what it would do and changes nothing
$reports = [];
$migration[ 'run' ]( $conn, $db, false, $context );
check( count( reports_with( 'todo' ) ) >= 2, 'a dry run lists the table and the account as todo', report_text() );
$still = mysqli_query( $root, "SHOW TABLES FROM $db LIKE 'account_session'" );
check( mysqli_num_rows( $still ) === 0, 'and creates nothing' );

## Applying makes all three
$reports = [];
$migration[ 'run' ]( $conn, $db, true, $context );
check( !reports_with( 'FAIL' ), 'applying reports no failure', report_text() );
$made = mysqli_query( $root, "SHOW TABLES FROM $db LIKE 'account_session'" );
check( mysqli_num_rows( $made ) === 1, 'the sign-in table exists' );

$web_pw = web_account_password( $db, 'owner-pw' );
$web    = @mysqli_connect( '127.0.0.1', 'webacct_owner_web', $web_pw, $db );
check( (bool) $web, 'the web account connects with the derived password' );
if ( $web ) {
    check( mysqli_query( $web, 'SELECT COUNT(*) FROM people' ) !== false, 'it reads people' );
    check( denied( $web, 'UPDATE people SET userlevel = 5 WHERE personID = 2' ), 'it cannot change a role' );
    check( denied( $web, "UPDATE people SET password = 'x' WHERE personID = 2" ), 'it cannot change a password' );
    check( denied( $web, 'DELETE FROM people WHERE personID = 2' ), 'it cannot delete a person' );
    check( denied( $web, 'SELECT * FROM account_session' ), 'it cannot read the sign-in table' );
    check( denied( $web, 'CREATE TABLE zz ( a INT )' ), 'it cannot change the schema' );
    check( mysqli_query( $web, "UPDATE people SET phone = '1' WHERE personID = 2" ) !== false, 'it updates a contact field' );
    $opened = mysqli_fetch_row( mysqli_query( $web, "CALL account_session_open( '" . str_repeat( 'a', 40 ) . "', 'a@example.org', MD5( 'pw' ) )" ) );
    check( $opened && (int) $opened[ 0 ] === 0, 'it opens a sign-in through the procedure', var_export( $opened, true ) );
    mysqli_close( $web );
}

$contract = include $overlay;
check( ( $contract[ 'values' ][ 'web_dbusername' ] ?? '' ) === 'webacct_owner_web'
       && ( $contract[ 'values' ][ 'web_dbpasswd' ] ?? '' ) === $web_pw,
       'the overlay names the web account', var_export( $contract[ 'values' ], true ) );
check( ( $contract[ 'values' ][ 'dbusername' ] ?? '' ) === 'webacct_owner' && ( $contract[ 'values' ][ 'dbpasswd' ] ?? '' ) === 'owner-pw',
       'and keeps the owner for the tools' );

## A rerun finds nothing to do
$reports = [];
$migration[ 'run' ]( $conn, $db, true, $context );
check( !reports_with( 'todo' ) && !reports_with( 'FAIL' ) && count( reports_with( 'ok' ) ) >= 3, 'a rerun finds nothing to do', report_text() );

## A grant the release changes is made again: the marker no longer matches
must( $conn, "UPDATE _dbutils_web_account SET checksum = 'stale'" );
$reports = [];
$migration[ 'run' ]( $conn, $db, true, $context );
check( count( reports_with( 'done' ) ) === 1 && !reports_with( 'FAIL' ), 'a stale marker makes the grants again', report_text() );

## A dry run on a host without root's password says what is needed, and applying says so too
putenv( 'DBPW' );
must( $conn, "UPDATE _dbutils_web_account SET checksum = 'stale'" );
$reports = [];
$migration[ 'run' ]( $conn, $db, true, $context );
check( count( reports_with( 'FAIL' ) ) === 1 && strpos( report_text(), 'DBPW' ) !== false, 'no root password in DBPW is reported', report_text() );
putenv( 'DBPW=' );

## A legacy config.php cannot carry the overlay entries, so the account is made and the pages are left alone
$legacy = "$overlay_dir/legacy.php";
file_put_contents( $legacy, "<?php\n\$dbusername = 'webacct_owner';\n" );
$reports = [];
$migration[ 'run' ]( $conn, $db, true, array_merge( $context, [ 'instance_path' => $legacy ] ) );
check( !reports_with( 'FAIL' ) && strpos( report_text(), 'not a base+overlay' ) !== false, 'a legacy configuration gets a note', report_text() );

## The access administration tables: made in place when missing, baseline filled, and a rerun finds nothing to do
$access = null;
foreach ( discover_migrations() as $m ) {
    if ( $m[ 'id' ] === 'instance_access_tables' ) {
        $access = $m;
    }
}
check( $access !== null, 'the access tables migration is discovered' );
must( $root, "SET FOREIGN_KEY_CHECKS = 0" );
foreach ( array_reverse( access_tables() ) as $t ) {
    must( $root, "DROP TABLE IF EXISTS $db.$t" );
}
must( $root, "SET FOREIGN_KEY_CHECKS = 1" );
$reports = [];
$access[ 'run' ]( $conn, $db, false, $context );
check( count( reports_with( 'todo' ) ) === 1, 'a dry run lists the missing access tables', report_text() );
$reports = [];
$access[ 'run' ]( $conn, $db, true, $context );
check( !reports_with( 'FAIL' ) && count( reports_with( 'done' ) ) === 1, 'applying creates them', report_text() );
foreach ( access_tables() as $t ) {
    check( mysqli_num_rows( mysqli_query( $root, "SHOW TABLES FROM $db LIKE '$t'" ) ) === 1, "$t exists" );
}
$n = mysqli_fetch_row( mysqli_query( $root, "SELECT COUNT(*) FROM $db.access_policy_baseline" ) );
check( (int) $n[ 0 ] === 12, 'the policy baseline is filled', (string) $n[ 0 ] );
$reports = [];
$access[ 'run' ]( $conn, $db, true, $context );
check( !reports_with( 'todo' ) && !reports_with( 'FAIL' ) && count( reports_with( 'ok' ) ) === 1, 'a rerun finds nothing to do', report_text() );
must( $root, "DELETE FROM $db.access_policy_baseline" );
$reports = [];
$access[ 'run' ]( $conn, $db, true, $context );
$n = mysqli_fetch_row( mysqli_query( $root, "SELECT COUNT(*) FROM $db.access_policy_baseline" ) );
check( (int) $n[ 0 ] === 12 && !reports_with( 'FAIL' ), 'an emptied baseline is filled again', report_text() );

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
