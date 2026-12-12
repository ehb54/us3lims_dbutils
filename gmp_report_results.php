<?php
## autoflowGMPReport.results (the GMP report's results as JSON): its state on an instance and the
## in-place add. Used by migrations/4.3.0_gmp_report_results.php and tests/gmp_report_results_test.php.

require_once __DIR__ . '/utility.php';

## 'present', 'missing' or 'no_table'; null when the columns cannot be read.
function gmp_report_results_state( $conn, $db ) {
    $result = schema_query( $conn, "SELECT COLUMN_NAME FROM information_schema.COLUMNS"
                                 . " WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'autoflowGMPReport'", $db );
    if ( $result === false ) {
        return null;
    }
    $columns = [];
    while ( $row = mysqli_fetch_row( $result ) ) {
        $columns[] = $row[ 0 ];
    }
    if ( !$columns ) {
        return 'no_table';
    }
    return in_array( 'results', $columns, true ) ? 'present' : 'missing';
}

## Adds the column as us3.sql defines it; null on success, else the server's error.
function gmp_report_results_add( $conn, $db ) {
    if ( !is_sql_identifier( $db ) ) {
        return "'$db' is not a usable database name";
    }
    ## JSON as MariaDB 10.4 and later define it, spelled out so 10.3 gets the same column
    $sql = "ALTER TABLE `$db`.autoflowGMPReport ADD COLUMN results LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin"
         . " NULL CHECK ( JSON_VALID( results ) ) AFTER html_s";
    try {
        $ok = @mysqli_query( $conn, $sql );
    } catch ( mysqli_sql_exception $e ) {
        return $e->getMessage();
    }
    return $ok ? null : mysqli_error( $conn );
}
