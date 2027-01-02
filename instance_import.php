<?php
require_once __DIR__ . '/row_versions.php';

## Import (dbupgrade stage2, dbmigrate stage3) into an instance built from this release's us3.sql.
## Before the data: drop the keys an older dump's data may break (identical duplicate link rows,
## empty or null solution GUIDs). After it: the same repairs and backfills an in-place upgrade makes,
## which put the keys back, then every step recorded as done. [ ok, error ].
function row_version_import_relax( $conn, $db ) {
    foreach ( array_keys( row_version_link_keys() ) as $t ) {
        if ( rv_has_primary_key( $conn, $db, $t ) && !mysqli_query( $conn, "ALTER TABLE `$db`.`$t` DROP PRIMARY KEY" ) ) { // NOSONAR $db is a validated instance name, $t one of this file's table names
            return [ false, mysqli_error( $conn ) ];
        }
    }
    if ( !mysqli_query( $conn, "ALTER TABLE `$db`.solution MODIFY solutionGUID CHAR(36) NULL, DROP INDEX IF EXISTS solutionGUID" ) ) { // NOSONAR $db is a validated instance name, $t one of this file's table names
        return [ false, mysqli_error( $conn ) ];
    }
    return [ true, '' ];
}

function row_version_import_finish( $conn, $db, $sql_dir ) {
    $manifest = row_version_manifest( $sql_dir );
    if ( $manifest === null ) {
        return [ false, "$sql_dir/us3_row_version_tables.tsv cannot be read" ];
    }
    if ( !prepare_imported_instance_schema( $conn, $db ) ) {
        return [ false, mysqli_error( $conn ) ];
    }
    ## An older export may contain the source host's completed steps.
    sql_identifier_or_die( $db );
    $clear = mysqli_prepare( $conn, "DELETE FROM `$db`._dbutils_row_versions" );
    if ( !$clear || !mysqli_stmt_execute( $clear ) ) {
        return [ false, mysqli_error( $conn ) ];
    }
    foreach ( array_merge( [ 'link-keys', 'solution-guid' ], row_version_data_steps() ) as $step ) {
        list( $ok, $why ) = row_version_run_step( $conn, $db, $step, $manifest, $sql_dir, function () { return [ true, '' ]; } );
        if ( !$ok ) {
            return [ false, "$step: $why" ];
        }
    }
    ## Every step but the counter reset, which the import runs next and records itself
    foreach ( array_diff( array_keys( row_version_steps() ), [ 'counters' ] ) as $step ) {
        if ( !row_version_mark_done( $conn, $db, $step ) ) {
            return [ false, mysqli_error( $conn ) ];
        }
    }
    return [ true, '' ];
}

## The rest of an import after its data, as dbupgrade's stage2 and dbmigrate's stage3 run it:
## the repairs and backfills, the counter reset and the triggers ($mysql: the mysql command line
## for $db, run in $sql_dir), then a check of every versioned table before the routines and
## triggers are recorded as loaded, as $instance_link (the instance account). '' or the error.
function row_version_import_complete( $conn, $db, $sql_dir, $mysql, $instance_link ) {
    list( $finished, $why ) = row_version_import_finish( $conn, $db, $sql_dir );
    if ( !$finished ) {
        return "the imported data needs repair before its keys can be restored ($why). Fix those rows in $db,"
             . " then run uslims_upgrade.php, whose step 9 finishes its row versions";
    }
    foreach ( [ 'us3_counter_reset.sql', 'us3_row_version_triggers.sql' ] as $file ) {
        list( , $err, $rc ) = capture( 'cd ' . escapeshellarg( $sql_dir ) . " && $mysql < $file" );
        if ( $rc !== 0 ) {
            return "loading $file failed: " . trim( $err ) . "; uslims_upgrade.php's step 9 finishes it";
        }
        if ( $file === 'us3_counter_reset.sql' && !row_version_mark_done( $conn, $db, 'counters' ) ) {
            return "could not record the counter reset: " . mysqli_error( $conn );
        }
    }
    $problems = row_version_problems( $conn, $db, row_version_manifest( $sql_dir ), true, $sql_dir );
    if ( $problems ) {
        return "row versions incomplete after the import: " . implode( '; ', $problems );
    }
    if ( !$instance_link || !record_instance_procedures_marker( $instance_link, $db, $sql_dir ) ) {
        echo "note: could not record $db's stored procedures and triggers as this release's; the next uslims_upgrade.php --apply reloads them\n";
    }
    return '';
}

## Both importers seed a new instance before loading its data. Old dumps can
## contain duplicate links and solution GUIDs. Restore those keys after import.
function prepare_instance_data_load( $conn, $db, $record_file ) {
    sql_identifier_or_die( $db );
    $tables = [ 'abstractCenterpiece', 'abstractRotor', 'bufferComponent', 'editedData', 'lab', 'rotor', 'rotorCalibration' ];
    if ( imported_policy_has_rows( $record_file ) ) {
        $tables[] = 'access_policy_baseline';
    }
    foreach ( $tables as $table ) {
        if ( rv_rows( $conn, "DELETE FROM `$db`.`$table`" ) === null ) {
            return [ false, "clearing $table: " . mysqli_error( $conn ) ];
        }
    }
    if ( !prepare_imported_instance_schema( $conn, $db ) ) {
        return [ false, mysqli_error( $conn ) ];
    }
    return row_version_import_relax( $conn, $db );
}

## Load the procedures only after text repairs. The GMP evidence triggers
## refuse updates once installed. Record the result with the instance account.
function finish_instance_data_load( $db, $sql_dir, $mysql, $dbhost, $dbuser, $dbpasswd ) {
    global $db_handle;
    $cmd = "cd " . shell_word( $sql_dir ) . " && $mysql < us3_procedures.sql";
    echo "running: $cmd\n";
    $res = run_cmd( $cmd );
    if ( trim( $res ) !== '' ) {
        echo "command returns: $res\n";
    }
    check_db();
    $link = @mysqli_connect( $dbhost, $dbuser, $dbpasswd, $db );
    try {
        $error = row_version_import_complete( $db_handle, $db, $sql_dir, $mysql, $link );
    } finally {
        if ( $link ) {
            mysqli_close( $link );
        }
    }
    if ( $error !== '' ) {
        return $error;
    }
    echo "granting the web account on $db\n";
    return restore_instance_accounts( $db_handle, $db, $sql_dir, $mysql, $dbhost, $dbuser, $dbpasswd );
}

## Stage2 replaces live data. Rehearse each trusted stage1 dump in its own temporary
## schema before grants or drops. At most one extra instance occupies disk at a time.
function rehearse_instance_data( $conn, $mysql, $sql_dir, $file, $record ) {
    ## Exclusive creation refuses concurrent rehearsals and leaves any prior schema intact.
    $scratch = '_dbutils_rehearsal';
    if ( !mysqli_query( $conn, 'CREATE DATABASE _dbutils_rehearsal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' ) ) {
        return [ 'cannot create _dbutils_rehearsal. Check for another run or a previous interruption' ];
    }
    try {
        list( , , $rc ) = capture( 'cd ' . escapeshellarg( $sql_dir ) . " && $mysql $scratch < us3.sql" );
        if ( $rc ) {
            return [ 'cannot load us3.sql for the rehearsal' ];
        }
        list( $ok, $why ) = prepare_instance_data_load( $conn, $scratch, $record );
        if ( !$ok ) {
            return [ $why ];
        }
        $read = [ 'gz' => 'gzip -dc', 'xz' => 'xz -dc', 'sql' => 'cat' ][pathinfo( $file, PATHINFO_EXTENSION )] ?? null;
        if ( !$read ) {
            return [ "unsupported dump $file" ];
        }
        $load = "$read " . escapeshellarg( $file ) . " | $mysql --default-character-set=utf8mb4 $scratch";
        list( , , $rc ) = capture( 'bash -o pipefail -c ' . escapeshellarg( $load ) );
        if ( $rc ) {
            return [ "could not load $file in the rehearsal database" ];
        }
        $errors = charset_import_finish( $conn, $scratch, $record );
        return array_merge( $errors, rv_data_problems( $conn, $scratch ) );
    } finally {
        if ( !mysqli_query( $conn, 'DROP DATABASE _dbutils_rehearsal' ) ) {
            error_exit( "Cannot remove $scratch. Stop and clean up the rehearsal database." );
        }
    }
}
