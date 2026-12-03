<?php

## Tests for creating the LIMS report tables in place (lims_reports.php, migrations/4.3.0_lims_reports.php).
## tests/in-container.sh runs it in a throwaway container. Never point it at a real server: it creates and drops a database.
##
## env SRC_SOCK: socket of a server with root reachable without a password.
## env LIMS_REPORTS_SQL: us3_sql's us3_lims_reports.sql (the test is skipped without it).

$repo = dirname( __DIR__ );
require_once "$repo/lims_reports.php";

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

$file = (string) getenv( "LIMS_REPORTS_SQL" );
if ( $file === "" || !is_readable( $file ) ) {
    echo "SKIPPED lims_reports: no us3_lims_reports.sql (set LIMS_REPORTS_SQL)\n";
    exit( 0 );
}

mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( "localhost", "root", (string) getenv( "SRC_ROOT_PW" ), "", 0, getenv( "SRC_SOCK" ) );
if ( !$conn ) {
    echo "FAIL cannot connect: " . mysqli_connect_error() . "\n";
    exit( 1 );
}
mysqli_set_charset( $conn, 'utf8mb4' );
$db = "uslims3_lims_reports_test";
mysqli_query( $conn, "DROP DATABASE IF EXISTS `$db`" );
mysqli_query( $conn, "CREATE DATABASE `$db`" );
mysqli_select_db( $conn, $db );
$q = function ( $sql ) use ( $conn ) {
    try {
        return @mysqli_query( $conn, $sql ) ? '' : mysqli_error( $conn );
    } catch ( mysqli_sql_exception $e ) {
        return $e->getMessage();
    }
};

check( lims_reports_state( $conn, $db ) === 'missing', "a database without the tables is reported missing" );
check( lims_reports_ensure( $conn, "bad`name", $file ) !== [], "a database name that is not an identifier is refused" );
check( lims_reports_ensure( $conn, $db, "$file.nothing" ) !== [], "an unreadable file is an error" );

$errors = lims_reports_ensure( $conn, $db, $file );
check( $errors === [], "the tables are created", implode( "\n", $errors ) );
check( lims_reports_state( $conn, $db ) === 'present', "the state is present afterwards" );

## Another run changes nothing and keeps the rows
$q( "INSERT INTO limsReportRequest (operationUUID, requesterID, purpose, requestDigest) VALUES ('11111111-1111-4111-8111-111111111111', 1, 'historical', '" . str_repeat( 'a', 64 ) . "')" );
$q( "INSERT INTO limsReport (reference, requestID, autoflowHistoryID, sourceReportID, purpose, requesterID, pdf, pdfSha256)"
  . " VALUES ('LR-000001', 1, 9001, 1, 'historical', 1, 'x', '" . str_repeat( 'b', 64 ) . "')" );
$errors = lims_reports_ensure( $conn, $db, $file );
check( $errors === [], "a second run succeeds", implode( "\n", $errors ) );
$n = mysqli_fetch_row( mysqli_query( $conn, "SELECT (SELECT COUNT(*) FROM limsReport), (SELECT COUNT(*) FROM limsReportRequest)" ) );
check( $n[ 0 ] == 1 && $n[ 1 ] == 1, "the rows are kept by a second run" );
check( lims_reports_state( $conn, $db ) === 'present', "the state is still present" );

## What the tables enforce
check( $q( "UPDATE limsReport SET runName = 'x'" ) !== '', "a report cannot be updated" );
check( $q( "DELETE FROM limsReport" ) !== '', "a report cannot be deleted" );
check( $q( "INSERT INTO limsReportRequest (operationUUID, requesterID, requestDigest) VALUES ('11111111-1111-4111-8111-111111111111', 2, '" . str_repeat( 'c', 64 ) . "')" ) !== '',
       "an operation ID cannot be reserved twice" );
$q( "SET SESSION sql_mode = 'STRICT_ALL_TABLES'" );
check( $q( "INSERT INTO limsReportRequest (operationUUID, requesterID, purpose, requestDigest) VALUES ('22222222-2222-4222-8222-222222222222', 1, 'rerun', '" . str_repeat( 'd', 64 ) . "')" ) !== '',
       "the purpose rerun is refused; it is historical" );

## Partial and outdated states
$q( "DROP TRIGGER limsReport_bd_immutable" );
check( lims_reports_state( $conn, $db ) === 'partial', "a missing trigger is reported partial" );
$errors = lims_reports_ensure( $conn, $db, $file );
check( $errors === [] && lims_reports_state( $conn, $db ) === 'present', "the trigger is restored by the create", implode( "\n", $errors ) );
check( $q( "DELETE FROM limsReport" ) !== '', "the restored trigger refuses a delete" );
$q( "DROP TABLE limsReportRequest" );
check( lims_reports_state( $conn, $db ) === 'partial', "one table is reported partial" );
$q( "DROP TABLE limsReport" );
$q( "CREATE TABLE limsReportRequest (ID INT PRIMARY KEY, purpose ENUM('custom','rerun') NOT NULL)" );
$q( "CREATE TABLE limsReport (ID INT PRIMARY KEY, purpose ENUM('custom','rerun') NOT NULL)" );
check( lims_reports_state( $conn, $db ) === 'outdated', "a purpose column from an earlier draft is reported outdated" );

## The statements of a client script
$s = lims_reports_statements( "-- c\nCREATE TABLE IF NOT EXISTS a (x INT);\nDELIMITER \$\$\nCREATE TRIGGER t BEFORE UPDATE ON a FOR EACH ROW\n  SET @x = 1;\n  SET @y = 2\$\$\nDELIMITER ;\nDROP TRIGGER IF EXISTS t;\n" );
check( count( $s ) === 3 && strpos( $s[ 1 ], 'SET @y = 2' ) !== false && substr( $s[ 1 ], -1 ) === '2', "DELIMITER blocks are one statement", print_r( $s, true ) );

mysqli_query( $conn, "DROP DATABASE IF EXISTS `$db`" );
echo $failures ? "$failures FAILED\n" : "lims_reports: all passed\n";
exit( $failures ? 1 : 0 );
