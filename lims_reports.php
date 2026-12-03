<?php
## The LIMS report tables (limsReportRequest and limsReport, us3_sql us3_lims_reports.sql): their state on an
## instance and the in-place create. Used by migrations/4.3.0_lims_reports.php and tests/lims_reports_test.php.

require_once __DIR__ . '/utility.php';

const LIMS_REPORT_TABLES   = [ 'limsReportRequest', 'limsReport' ];
const LIMS_REPORT_TRIGGERS = [ 'limsReport_bu_immutable', 'limsReport_bd_immutable' ];

## 'present', 'missing' (neither table), 'partial' (one table, or a trigger missing) or 'outdated'
## (a purpose column from an earlier draft, without 'historical'); null when the schema cannot be read.
function lims_reports_state( $conn, $db ) {
    $tables = schema_query( $conn, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?"
                                 . " AND TABLE_NAME IN ('limsReportRequest', 'limsReport')", $db );
    if ( $tables === false ) {
        return null;
    }
    $have = [];
    while ( $row = mysqli_fetch_row( $tables ) ) {
        $have[] = $row[ 0 ];
    }
    if ( !$have ) {
        return 'missing';
    }
    if ( count( $have ) < count( LIMS_REPORT_TABLES ) ) {
        return 'partial';
    }
    $purposes = schema_query( $conn, "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?"
                                   . " AND TABLE_NAME IN ('limsReportRequest', 'limsReport') AND COLUMN_NAME = 'purpose'", $db );
    if ( $purposes === false ) {
        return null;
    }
    while ( $row = mysqli_fetch_row( $purposes ) ) {
        if ( strpos( (string) $row[ 0 ], "'historical'" ) === false ) {
            return 'outdated';
        }
    }
    $triggers = schema_query( $conn, "SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?"
                                   . " AND EVENT_OBJECT_TABLE = 'limsReport'", $db );
    if ( $triggers === false ) {
        return null;
    }
    $names = [];
    while ( $row = mysqli_fetch_row( $triggers ) ) {
        $names[] = $row[ 0 ];
    }
    return array_diff( LIMS_REPORT_TRIGGERS, $names ) ? 'partial' : 'present';
}

## The statements of a mysql-client script: comments dropped, DELIMITER lines obeyed.
function lims_reports_statements( $sql ) {
    $delimiter = ';';
    $statements = [];
    $current = '';
    foreach ( preg_split( '/\R/', $sql ) as $line ) {
        $trimmed = trim( $line );
        if ( $current === '' && ( $trimmed === '' || strpos( $trimmed, '--' ) === 0 ) ) {
            continue;
        }
        if ( $current === '' && preg_match( '/^DELIMITER\s+(\S+)$/i', $trimmed, $m ) ) {
            $delimiter = $m[ 1 ];
            continue;
        }
        $current .= $line . "\n";
        if ( substr( $trimmed, -strlen( $delimiter ) ) === $delimiter ) {
            $statements[] = trim( substr( rtrim( $current ), 0, -strlen( $delimiter ) ) );
            $current = '';
        }
    }
    if ( trim( $current ) !== '' ) {
        $statements[] = trim( $current );
    }
    return $statements;
}

## Runs the file against the connection's database (CREATE TABLE IF NOT EXISTS, DROP TRIGGER IF EXISTS and
## CREATE TRIGGER only, so a second run changes nothing); returns a list of errors, empty on success.
function lims_reports_ensure( $conn, $db, $sql_file ) {
    if ( !is_sql_identifier( $db ) ) {
        return [ "'$db' is not a usable database name" ];
    }
    $sql = is_readable( $sql_file ) ? file_get_contents( $sql_file ) : false;
    if ( $sql === false ) {
        return [ "$sql_file cannot be read" ];
    }
    if ( !@mysqli_select_db( $conn, $db ) ) {
        return [ "cannot use $db: " . mysqli_error( $conn ) ];
    }
    $errors = [];
    foreach ( lims_reports_statements( $sql ) as $statement ) {
        if ( !preg_match( '/^(CREATE TABLE IF NOT EXISTS|DROP TRIGGER IF EXISTS|CREATE TRIGGER)\s/i', $statement ) ) {
            $errors[] = "$sql_file: unexpected statement: " . substr( $statement, 0, 60 );
            continue;
        }
        try {
            if ( !@mysqli_query( $conn, $statement ) ) {
                $errors[] = substr( $statement, 0, 50 ) . ': ' . mysqli_error( $conn );
            }
        } catch ( mysqli_sql_exception $e ) {
            $errors[] = substr( $statement, 0, 50 ) . ': ' . $e->getMessage();
        }
    }
    return $errors;
}
