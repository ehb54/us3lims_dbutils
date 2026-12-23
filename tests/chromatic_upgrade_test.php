<?php
## Run only on the disposable server in tests/in-container.sh.
require_once dirname( __DIR__ ) . '/utility.php';
$migration = require dirname( __DIR__ ) . '/migrations/4.3.0_instance_schema.php';
$socket = getenv( 'SRC_SOCK' );
$dir = getenv( 'US3_SQL_DIR' );
$db = 'chromatic_upgrade_test';
$changes = 0;
$events = [];

function report( $status, $message ) {
    global $events;
    $events[] = $status;
    if ( $status !== 'FAIL' ) {
        echo "migration [$status] $message\n";
    } else {
        echo "Schema check refused the instance: $message\n";
    }
}
function reason( $message ) {
    return $message;
}
function check( $ok, $what ) {
    if ( !$ok ) {
        throw new RuntimeException( $what );
    }
}
function run_schema( $apply, $expected ) {
    global $migration, $conn, $db, $dir, $events;
    $events = [];
    $migration['run']( $conn, $db, $apply, [ 'label' => 'test', 'sql_dir' => $dir ] );
    check( $events === $expected, 'Unexpected migration results: ' . implode( ',', $events ) );
}

check( $socket && is_file( "$dir/us3.sql" ), 'Missing test socket or release schema' );
$schema = release_instance_schema( $dir );
check( $schema !== null, 'Unreadable release schema' );
if ( !isset( $schema['instrumentChromaticProfile'] ) ) {
    echo "Skipping calibration upgrade for an older SQL release\n";
    exit( 0 );
}
mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
$conn = mysqli_connect( 'localhost', 'root', '', '', 0, $socket ); // NOSONAR a throwaway test server's root, as in-container.sh makes it
$conn->query( "CREATE DATABASE $db" );
$conn->select_db( $db );
chdir( $dir );
passthru( 'mysql --no-defaults -uroot -S ' . escapeshellarg( $socket ) . " $db < us3.sql", $rc );
check( $rc === 0, 'Fresh install failed' );
$show = 'SHOW CREATE TABLE instrumentChromaticProfile';
$fresh = $conn->query( $show )->fetch_row()[1];
$conn->query( "INSERT INTO instrument (instrumentID, labID, name, RadCalWvl, chromaticAB)
               VALUES (101, 1, 'Optima', 250, 'undated')" );
$conn->query( 'DROP TABLE instrumentChromaticProfile' );
run_schema( false, [ 'todo' ] );
check( !$conn->query( "SHOW TABLES LIKE 'instrumentChromaticProfile'" )->num_rows, 'Check mode wrote data' );
run_schema( true, [ 'todo', 'done', 'ok' ] );
$upgraded = $conn->query( $show )->fetch_row()[1];
check( $upgraded === $fresh, "Upgrade differs from fresh schema\n$fresh\n$upgraded" );
check( !$conn->query( 'SELECT * FROM instrumentChromaticProfile' )->num_rows, 'Upgrade invented dates' );
$conn->query( "INSERT INTO instrumentChromaticProfile VALUES
               (101, '2026-01-01', 250, 'dated'), (101, '2026-02-01', NULL, NULL)" );
run_schema( true, [ 'ok' ] );
check( $changes === 1, 'Upgrade should change the schema once' );
check( $conn->query( 'SELECT RadCalWvl, chromaticAB FROM instrument WHERE instrumentID=101' )->fetch_row()
       === [ '250', 'undated' ], 'Legacy profile changed' );
$result = $conn->query( 'SELECT chromaticAB FROM instrumentChromaticProfile ORDER BY effectiveFromUTC' );
check( $result->num_rows === 2 && $result->fetch_row() === [ 'dated' ] && $result->fetch_row() === [ null ],
       'Rerun lost history' );
$conn->query( 'ALTER TABLE instrumentChromaticProfile CHANGE effectiveFromUTC wrongStart DATETIME(6) NOT NULL' );
run_schema( true, [ 'FAIL' ] );
$conn->query( "DROP DATABASE $db" );
echo "Chromatic upgrade passed\n";
