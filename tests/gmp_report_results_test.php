<?php

## Tests for the in-place add of autoflowGMPReport.results (gmp_report_results.php,
## migrations/4.3.0_gmp_report_results.php). tests/in-container.sh runs it in a throwaway
## container. Never point it at a real server: it creates and drops a database.
##
## env SRC_SOCK: socket of a server with root reachable without a password.

$repo = dirname( __DIR__ );
require_once "$repo/gmp_report_results.php";

$failures = 0;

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

mysqli_report( MYSQLI_REPORT_OFF );
$rootpw = (string) getenv( "SRC_ROOT_PW" );
$conn = mysqli_connect( "localhost", "root", $rootpw, "", 0, getenv( "SRC_SOCK" ) );
if ( !$conn ) {
    echo "FAIL cannot connect: " . mysqli_connect_error() . "\n";
    exit( 1 );
}
mysqli_set_charset( $conn, 'utf8mb4' );

$db = "uslims3_gmp_results_test";
mysqli_query( $conn, "DROP DATABASE IF EXISTS `$db`" );
mysqli_query( $conn, "CREATE DATABASE `$db`" );

check( gmp_report_results_state( $conn, $db ) === 'no_table', "a database without autoflowGMPReport is reported as such" );

## The table as us3.sql defined it before the column, with a stored report
mysqli_query( $conn, "CREATE TABLE `$db`.autoflowGMPReport (
    ID INT(11) NOT NULL AUTO_INCREMENT,
    autoflowHistoryID   INT(11) NOT NULL UNIQUE,
    autoflowHistoryName VARCHAR(300) NULL,
    protocolName        VARCHAR(80) NULL,
    timeCreated TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    data                LONGBLOB NULL,
    fileNamePdf         VARCHAR(300) NULL,
    html_s              LONGBLOB  NULL,
    PRIMARY KEY (ID) ) ENGINE = InnoDB DEFAULT CHARSET = latin1" );
mysqli_query( $conn, "INSERT INTO `$db`.autoflowGMPReport ( autoflowHistoryID, html_s, timeCreated )
                      VALUES ( 7, 'report', '2026-01-02 03:04:05' )" );

check( gmp_report_results_state( $conn, $db ) === 'missing', "the column is reported missing before the add" );
$error = gmp_report_results_add( $conn, $db );
check( $error === null, "the add succeeds", (string) $error );
check( gmp_report_results_state( $conn, $db ) === 'present', "the column is reported present after the add" );

$row = mysqli_fetch_assoc( mysqli_query( $conn, "SELECT results, html_s, timeCreated FROM `$db`.autoflowGMPReport WHERE autoflowHistoryID = 7" ) );
check( $row[ 'results' ] === null, "a stored report keeps results NULL" );
check( $row[ 'html_s' ] === 'report' && $row[ 'timeCreated' ] === '2026-01-02 03:04:05', "the stored report is otherwise unchanged",
       var_export( $row, true ) );

$columns = [];
$res = mysqli_query( $conn, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db'
                             AND TABLE_NAME = 'autoflowGMPReport' ORDER BY ORDINAL_POSITION" );
while ( $r = mysqli_fetch_row( $res ) ) {
    $columns[] = $r[ 0 ];
}
check( array_slice( $columns, -2 ) === [ 'html_s', 'results' ], "the column follows html_s, as in us3.sql", implode( ', ', $columns ) );
$info = mysqli_fetch_assoc( mysqli_query( $conn, "SELECT CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS
                                                 WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'autoflowGMPReport'
                                                 AND COLUMN_NAME = 'results'" ) );
check( $info[ 'CHARACTER_SET_NAME' ] === 'utf8mb4' && $info[ 'COLLATION_NAME' ] === 'utf8mb4_bin',
       "the column is utf8mb4 whatever the table's character set", var_export( $info, true ) );
$species = "\u{00C5}\u{03B2}"; ## Latin-1 and Greek: not representable in the table's character set
$ok = mysqli_query( $conn, "UPDATE `$db`.autoflowGMPReport SET results = '{\"species\":\"$species\"}' WHERE autoflowHistoryID = 7" );
$back = mysqli_fetch_row( mysqli_query( $conn, "SELECT results FROM `$db`.autoflowGMPReport WHERE autoflowHistoryID = 7" ) );
check( $ok !== false && $back[ 0 ] === "{\"species\":\"$species\"}", "non-Latin-1 text comes back byte for byte", var_export( $back, true ) );

$ok  = mysqli_query( $conn, "UPDATE `$db`.autoflowGMPReport SET results = '{\"version\":1}' WHERE autoflowHistoryID = 7" );
check( $ok !== false, "the column takes valid JSON", mysqli_error( $conn ) );
$bad = @mysqli_query( $conn, "UPDATE `$db`.autoflowGMPReport SET results = '{not json' WHERE autoflowHistoryID = 7" );
check( $bad === false, "the column refuses text that is not JSON" );

$again = gmp_report_results_add( $conn, $db );
check( $again !== null, "a second add is refused by the server, so the migration must check first" );

check( gmp_report_results_add( $conn, "bad`name" ) !== null, "a database name that is not an identifier is refused" );

mysqli_query( $conn, "DROP DATABASE `$db`" );
echo $failures ? "$failures FAILED\n" : "gmp_report_results: all passed\n";
exit( $failures ? 1 : 0 );
