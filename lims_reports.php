<?php
## The LIMS report tables (limsReportRequest and limsReport, us3_sql us3_lims_reports.sql): their state on an
## instance and the in-place create. Used by migrations/4.3.0_lims_reports.php and tests/lims_reports_test.php.

require_once __DIR__ . '/utility.php';

const LIMS_REPORT_TABLES   = [ 'limsReportRequest', 'limsReport' ];
const LIMS_REPORT_TRIGGERS = [ 'limsReport_bu_immutable', 'limsReport_bd_immutable' ];

## What a table that is present lacks of the definition in $sql_file (a column, an enum value such as the
## purpose 'historical'); [] when it matches or is absent, null when the schema cannot be read.
function lims_reports_problems( $conn, $db, $sql_file ) {
    $expected = release_instance_schema( dirname( $sql_file ), basename( $sql_file ) );
    if ( $expected === null ) {
        return null;
    }
    $res = schema_query( $conn, "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?"
                              . " AND TABLE_NAME IN ('limsReportRequest', 'limsReport')", $db );
    if ( $res === false ) {
        return null;
    }
    $have = [];
    while ( $row = mysqli_fetch_row( $res ) ) {
        $have[ $row[ 0 ] ][ strtolower( $row[ 1 ] ) ] = schema_enum_values( $row[ 2 ] );
    }
    $problems = [];
    foreach ( LIMS_REPORT_TABLES as $table ) {
        if ( !isset( $have[ $table ] ) ) {
            continue;
        }
        foreach ( $expected[ $table ] ?? [] as $column => $values ) {
            $c = strtolower( $column );
            if ( !array_key_exists( $c, $have[ $table ] ) ) {
                $problems[] = "$table.$column is missing";
                continue;
            }
            foreach ( (array) $values as $value ) {
                if ( !in_array( $value, (array) $have[ $table ][ $c ], true ) ) {
                    $problems[] = "$table.$column lacks the value '$value'";
                }
            }
        }
    }
    return $problems;
}

## The triggers of limsReport that exist: [ name => 'BEFORE UPDATE' ]; null when the schema cannot be read.
function lims_reports_triggers( $conn, $db ) {
    $res = schema_query( $conn, "SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?"
                              . " AND EVENT_OBJECT_TABLE = 'limsReport'", $db );
    if ( $res === false ) {
        return null;
    }
    $names = [];
    while ( $row = mysqli_fetch_row( $res ) ) {
        $names[ $row[ 0 ] ] = "{$row[ 1 ]} {$row[ 2 ]}";
    }
    return $names;
}

const LIMS_REPORT_TRIGGER_EVENTS = [ 'limsReport_bu_immutable' => 'BEFORE UPDATE', 'limsReport_bd_immutable' => 'BEFORE DELETE' ];

## 'present', 'missing' (neither table), 'partial' (one table that matches the definition, or a trigger missing) or
## 'outdated' (a table that lacks a column or enum value the definition has, such as an earlier draft's purpose, or a
## trigger on the wrong event); null when the schema cannot be read. A table that does not match is never 'partial':
## completing around it would report success on a schema the plugin cannot use.
function lims_reports_state( $conn, $db, $sql_file ) {
    $problems = lims_reports_problems( $conn, $db, $sql_file );
    if ( $problems === null ) {
        return null;
    }
    if ( $problems ) {
        return 'outdated';
    }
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
    $triggers = lims_reports_triggers( $conn, $db );
    if ( $triggers === null ) {
        return null;
    }
    foreach ( LIMS_REPORT_TRIGGER_EVENTS as $name => $event ) {
        if ( isset( $triggers[ $name ] ) && $triggers[ $name ] !== $event ) {
            return 'outdated';
        }
    }
    return array_diff( LIMS_REPORT_TRIGGERS, array_keys( $triggers ) ) ? 'partial' : 'present';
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

## Runs the file against the connection's database: CREATE TABLE IF NOT EXISTS for each table and, for each trigger
## that is missing, its DROP TRIGGER IF EXISTS and CREATE TRIGGER; a trigger that exists is not touched, so the
## protection of the surviving one never lapses during a repair. A second run changes nothing. Returns a list of
## errors, empty on success. $before, when given, is called with each statement just before it runs.
function lims_reports_ensure( $conn, $db, $sql_file, $before = null ) {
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
    $existing = lims_reports_triggers( $conn, $db );
    if ( $existing === null ) {
        return [ "cannot read the triggers of $db: " . mysqli_error( $conn ) ];
    }
    $errors = [];
    foreach ( lims_reports_statements( $sql ) as $statement ) {
        if ( !preg_match( '/^(CREATE TABLE IF NOT EXISTS|DROP TRIGGER IF EXISTS|CREATE TRIGGER)\s+`?(\w+)`?/i', $statement, $m ) ) {
            $errors[] = "$sql_file: unexpected statement: " . substr( $statement, 0, 60 );
            continue;
        }
        if ( stripos( $m[ 1 ], 'TRIGGER' ) !== false && isset( $existing[ $m[ 2 ] ] ) ) {
            continue;
        }
        if ( $before !== null ) {
            $before( $statement );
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
