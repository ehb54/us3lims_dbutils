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

## The report of undated profiles that the desktop refuses.
$entries = [];
for ( $nm = 190; $nm <= 800; $nm++ ) {
    $entries[] = "($nm,0.001)";
}
$good = implode( ' ', $entries );
foreach ( [ [ $good, '' ], [ " $good\n", '' ], [ '', '' ], [ null, '' ], [ str_replace( '(249,0.001) ', '', $good ), 'entry 60 ' ],
            [ str_replace( '(191,', '(190,', $good ), 'entry 2 ' ], [ str_replace( '(250,0.001)', '(250,nan)', $good ), 'entry 61 ' ],
            [ str_replace( ' (800,0.001)', '', $good ), 'ends before 800' ], [ "$good (801,0)", 'after 800' ], [ 'legacy', 'entry 1 ' ] ]
          as [ $text, $why ] ) {
    $got = chromatic_profile_problem( $text );
    check( $why === '' ? $got === '' : strpos( $got, $why ) !== false, "Expected '$why', got '$got'" );
}
$insert = $conn->prepare( "INSERT INTO instrument (instrumentID, labID, name, chromaticAB) VALUES (?, 1, ?, ?)" );
foreach ( [ [ 102, 'Good', $good ], [ 103, 'Empty', null ], [ 104, 'Bad', '(190,0)' ] ] as [ $id, $name, $text ] ) {
    $insert->bind_param( 'iss', $id, $name, $text );
    $insert->execute();
}
## 101's undated profile is invalid too, but it has dated entries.
$found = optima_profile_findings( $conn, $db );
check( count( $found ) === 1 && strpos( $found[ 0 ], "$db: instrument 104 (Bad): it ends before 191 nm" ) === 0, 'Expected only 104: ' . implode( '; ', $found ) );
check( $conn->query( 'SELECT chromaticAB FROM instrument WHERE instrumentID=104' )->fetch_row()[0] === '(190,0)', 'The check changed a profile' );
$conn->query( 'DELETE FROM instrument WHERE instrumentID=104' );
check( optima_profile_findings( $conn, $db ) === [], 'No invalid profile' );
$conn->query( 'RENAME TABLE instrumentChromaticProfile TO history_away' );
$found = optima_profile_findings( $conn, $db );
check( count( $found ) === 1 && strpos( $found[ 0 ], 'instrument 101 ' ) !== false, 'Without the history table 101 is reported' );
$conn->query( 'RENAME TABLE history_away TO instrumentChromaticProfile' );

$conn->query( 'ALTER TABLE instrumentChromaticProfile CHANGE effectiveFromUTC wrongStart DATETIME(6) NOT NULL' );
run_schema( true, [ 'FAIL' ] );
$conn->query( "DROP DATABASE $db" );
echo "Chromatic upgrade passed\n";
