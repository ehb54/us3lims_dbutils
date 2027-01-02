<?php
## Row versions in an existing instance (ultrascan-tickets#1567): the read-only preflight and the
## schema migration that put an instance on us3_sql's row-version schema in place. The migration
## runs in steps, each recorded in the instance's _dbutils_row_versions table when done, so a rerun
## resumes after the last finished step. Every step is also safe to repeat.
##
## Inputs come from the us3_sql checkout: us3_row_version_tables.tsv (the manifest), us3.sql (new
## tables), us3_row_versions.sql (the operation record table and the sequence) and
## us3_counter_reset.sql. The triggers are loaded with the routines (migrations/4.3.0_instance_procedures.php).

## Check the SQL checkout before step 9 can leave a partially migrated instance.
function rv_checkout_problems( $dir ) {
    $pending = [ 'us3.sql', 'us3_dispatch.sql', 'us3_procedures.sql', 'us3_claim_procs.sql', 'us3_exp_procs.sql',
                 'us3_row_versions.sql', 'us3_row_version_tables.tsv', 'us3_counter_reset.sql', 'us3_row_version_triggers.sql' ];
    $seen = $errors = [];
    while ( $pending ) {
        $file = array_pop( $pending );
        if ( isset( $seen[$file] ) ) {
            continue;
        }
        $seen[$file] = true;
        $text = @file_get_contents( "$dir/$file" );
        if ( $text === false || trim( $text ) === '' ) {
            $errors[] = "$file is missing, empty or unreadable";
            continue;
        }
        if ( $file === 'us3_claim_procs.sql' && !preg_match( '/^\s*CREATE\s+FUNCTION\s+`?claim_clock_utc`?\s*\(/mi', $text ) ) {
            $errors[] = "$file lacks the server clock function claim_clock_utc";
        }
        foreach ( preg_split( '/\R/', $text ) as $line ) {
            if ( preg_match( '/^\s*(?:SOURCE\b|\\\\\.)/i', $line ) ) {
                if ( preg_match( '/^\s*(?:SOURCE|\\\\\.)\s+([a-z0-9_.-]+\.sql)\s*;?\s*(?:(?:--\s|#).*)?$/i', $line, $match ) ) {
                    $pending[] = $match[1];
                } else {
                    $errors[] = "$file has an unsupported SOURCE directive: " . trim( $line );
                }
            }
        }
    }
    if ( !$errors && !row_version_manifest( $dir ) ) {
        $errors[] = "check us3_row_version_tables.tsv and the experimentRunReservation definition in us3.sql";
    }
    return $errors;
}

## The migration's steps, in the order they run.
function row_version_steps() {
    return [
        'link-keys'           => 'primary keys on the link tables, after removing identical duplicate rows',
        'solution-guid'       => 'solution.solutionGUID filled where empty, then NOT NULL and unique',
        'indexes'             => 'indexes the locking predicates use',
        'buffer-component-id' => 'bufferComponent.bufferComponentID AUTO_INCREMENT',
        'report-links'        => 'autoflowReport.aprofileID, linked from each profile\'s report IDs',
        'new-tables'          => 'autoflowReportRunState, experimentRunReservation, operationRecord and the version sequence',
        'run-reservations'    => 'a run ID reservation for each investigator\'s existing run IDs',
        'history-stages'      => 'a stages row, reporting COMPLETED, for each run in history',
        'foreign-keys'        => 'check report, run state and reservation references to existing parents',
        'enum-defaults'       => 'each NOT NULL enum without a default on a manifest table defaults to its first value',
        'columns'             => 'rowVersion, rowUpdatedAt, rowUpdatedBy and rowUpdatedVia on every manifest table',
        'counters'            => 'the version sequence and live AUTO_INCREMENT counters above existing values',
    ];
}

## Tables and columns instance_row_versions adds in place, which the schema check leaves to it.
function row_version_added_objects() {
    return [ 'autoflowReportRunState', 'experimentRunReservation', 'operationRecord', 'autoflowReport.aprofileID' ];
}

## Follow the SQL checkout for the reservation's delete rule, including the earlier restrictive schema.
function rv_reservation_rule( $sql_dir ) {
    $ddl = rv_create_statement( $sql_dir, 'us3.sql', 'TABLE', 'experimentRunReservation' );
    return preg_match( '/REFERENCES\s+people\s*\(personID\)\s+ON DELETE (CASCADE|RESTRICT)\b/i', (string) $ddl, $match )
        ? strtoupper( $match[1] ) : null;
}

## Both ends use the same column name. Keep the names and deletion rules in sync with us3.sql.
function row_version_foreign_keys( $delete_rule ) {
    return [
        [ 'autoflowReport', 'aprofileID', 'analysisprofile', 'RESTRICT' ],
        [ 'autoflowReportRunState', 'reportID', 'autoflowReport', 'RESTRICT' ],
        [ 'autoflowReportRunState', 'autoflowID', 'autoflowStages', 'RESTRICT' ],
        [ 'experimentRunReservation', 'personID', 'people', $delete_rule ],
    ];
}

function rv_missing_foreign_keys( $conn, $db, $sql_dir ) {
    $rows = rv_rows( $conn, "SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE
        FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.REFERENTIAL_CONSTRAINTS r
          ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
        WHERE k.TABLE_SCHEMA = " . rv_quote( $conn, $db ) . "
          AND k.REFERENCED_TABLE_SCHEMA = k.TABLE_SCHEMA AND k.REFERENCED_COLUMN_NAME = k.COLUMN_NAME
          AND k.ORDINAL_POSITION = 1 AND r.UPDATE_RULE = 'RESTRICT'
          AND NOT EXISTS ( SELECT 1 FROM information_schema.KEY_COLUMN_USAGE more
              WHERE more.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND more.TABLE_NAME = k.TABLE_NAME
                AND more.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND more.ORDINAL_POSITION > 1 )" );
    return array_filter( row_version_foreign_keys( rv_reservation_rule( $sql_dir ) ), function ( $key ) use ( $rows ) {
        return !in_array( $key, (array) $rows, true );
    } );
}

## Dumps can load with foreign_key_checks off. Re-enabling checks does not validate imported data.
function rv_orphan_problems( $conn, $db, $before_backfill ) {
    $problems = [];
    foreach ( row_version_foreign_keys( 'RESTRICT' ) as [ $table, $column, $parent ] ) {
        if ( $before_backfill && !in_array( $column, rv_columns( $conn, $db, $table ), true ) ) {
            continue;  // This table or column is added during the migration.
        }
        $sql = "SELECT c.$column FROM `$db`.$table c LEFT JOIN `$db`.$parent p ON p.$column = c.$column"
             . " WHERE c.$column IS NOT NULL AND p.$column IS NULL";
        if ( $before_backfill && $parent === 'autoflowStages' ) {
            $sql .= " AND NOT EXISTS ( SELECT 1 FROM `$db`.autoflowHistory h WHERE h.ID = c.autoflowID )";
        }
        $rows = rv_rows( $conn, "$sql LIMIT 1" );
        if ( $rows === null ) {
            $problems[] = mysqli_error( $conn );
        } elseif ( $rows ) {
            $problems[] = "$db.$table.$column={$rows[0][0]} has no parent in $parent; repair the reference before retrying";
        }
    }
    ## INSERT IGNORE would silently skip a reservation whose investigator is missing.
    $rows = rv_rows( $conn, "SELECT ep.personID FROM `$db`.experimentPerson ep JOIN `$db`.experiment e USING (experimentID)"
                          . " LEFT JOIN `$db`.people p ON p.personID = ep.personID WHERE p.personID IS NULL LIMIT 1" );
    if ( $rows === null ) {
        $problems[] = mysqli_error( $conn );
    } elseif ( $rows ) {
        $problems[] = "$db.experimentPerson.personID={$rows[0][0]} has no parent in people; repair before reserving run IDs";
    }
    return $problems;
}

## Link tables that get a primary key: [ table => key columns ].
function row_version_link_keys() {
    return [
        'protocolPerson'            => [ 'protocolID', 'personID' ],
        'protocolAprofile'          => [ 'protocolID', 'aprofileID' ],
        'experimentPerson'          => [ 'experimentID', 'personID' ],
        'experimentSolutionChannel' => [ 'experimentID', 'solutionID', 'channelID' ],
        'projectPerson'             => [ 'projectID', 'personID' ],
        'imagePerson'               => [ 'imageID', 'personID' ],
        'imageProject'              => [ 'imageID', 'projectID' ],
    ];
}

## Indexes added for locking: [ table => [ index name => column list ] ], named as in us3.sql.
function row_version_indexes() {
    return [
        'autoflowAnalysis'        => [ 'ndx_autoflowAnalysis_autoflowID' => 'autoflowID' ],
        'autoflowAnalysisHistory' => [ 'ndx_autoflowAnalysisHistory_autoflowID' => 'autoflowID' ],
        'pcsa_modelrecs'          => [ 'ndx_mrecs_modelID' => 'modelID' ],
        'extinctionProfile'       => [ 'ndx_component_type_ID' => 'componentType, componentID' ],
        'spectrum'                => [ 'ndx_component_type_ID' => 'componentType, componentID' ],
        'radialCalibration'       => [ 'ndx_radialCalibration_rotorCalID' => 'rotorCalID' ],
        'autoflowReportItem'      => [ 'ndx_autoflowReportItem_reportID' => 'reportID' ],
        'autoflowModelsLink'      => [ 'ndx_autoflowModelsLink_autoflowID' => 'autoflowID' ],
    ];
}

## Live tables whose copies in a history table must keep the same columns in the same order.
function row_version_history_pairs() {
    return [ 'autoflow' => 'autoflowHistory', 'autoflowAnalysis' => 'autoflowAnalysisHistory',
             'autoflowGMPReportEsign' => 'autoflowGMPReportEsignHistory' ];
}

function row_version_columns() {
    return [ 'rowVersion'    => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
             'rowUpdatedAt'  => 'TIMESTAMP NULL DEFAULT NULL',
             'rowUpdatedBy'  => 'INT NULL',
             'rowUpdatedVia' => 'VARCHAR(64) NULL' ];
}

## NOT NULL enums without a default on manifest tables: [ table => [ column => first value as an SQL literal ] ].
## Once a BEFORE INSERT trigger exists, MariaDB 10.5 and later refuse an insert that leaves one out
## in strict mode, where before it took the first value. Null when the columns can't be read.
function row_version_enums_without_default( $conn, $db, array $manifest ) {
    $tables = row_version_tables( $manifest );
    if ( !$tables ) {
        return [];
    }
    $rows = rv_rows( $conn, "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = "
                          . rv_quote( $conn, $db ) . " AND DATA_TYPE = 'enum' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL"
                          . " AND TABLE_NAME IN ( " . implode( ', ', array_map( function ( $t ) use ( $conn ) { return rv_quote( $conn, $t ); }, $tables ) ) . " )"
                          . " ORDER BY TABLE_NAME, ORDINAL_POSITION" );
    if ( $rows === null ) {
        return null;
    }
    $enums = [];
    foreach ( $rows as $r ) {
        ## COLUMN_TYPE lists the values as SQL literals, a quote inside one doubled
        if ( preg_match( "/^enum\\(('(?:[^']|'')*')/i", $r[ 2 ], $m ) ) {
            $enums[ $r[ 0 ] ][ $r[ 1 ] ] = $m[ 1 ];
        }
    }
    return $enums;
}

## The manifest's rows, or null when it can't be read.
function row_version_manifest( $sql_dir ) {
    $lines = @file( rtrim( $sql_dir, '/' ) . '/us3_row_version_tables.tsv', FILE_IGNORE_NEW_LINES );
    if ( $lines === false ) {
        return null;
    }
    $rows   = [];
    $header = null;
    foreach ( $lines as $line ) {
        if ( $line === '' || $line[ 0 ] === '#' ) {
            continue;
        }
        $cols = explode( "\t", $line );
        if ( $header === null ) {
            if ( $cols !== [ 'table', 'aggregate', 'role', 'key', 'predicate', 'options' ] ) {
                return null;
            }
            $header = $cols;
        } elseif ( count( $cols ) === count( $header ) ) {
            if ( !is_sql_identifier( $cols[0] ) ) {
                return null;
            }
            $rows[] = array_combine( $header, $cols );
        } else {
            return null;
        }
    }
    return $rows && rv_reservation_rule( $sql_dir ) !== null ? $rows : null;
}

## The manifest's tables, each once, in manifest order.
function row_version_tables( array $manifest ) {
    $tables = [];
    foreach ( $manifest as $r ) {
        $tables[ $r[ 'table' ] ] = true;
    }
    return array_keys( $tables );
}

## Rows of a query as lists, or null on error.
function rv_rows( $conn, $sql ) {
    $res = mysqli_query( $conn, $sql );
    if ( !$res ) {
        return null;
    }
    return $res === true ? [] : mysqli_fetch_all( $res, MYSQLI_NUM );
}

function rv_value( $conn, $sql ) {
    $rows = rv_rows( $conn, $sql );
    return $rows ? $rows[ 0 ][ 0 ] : null;
}

function rv_quote( $conn, $value ) {
    return "'" . mysqli_real_escape_string( $conn, (string) $value ) . "'";
}

## The steps recorded as done in $db: [ step => true ]. Empty when the marker table is missing.
function row_version_steps_done( $conn, $db ) {
    $done = [];
    foreach ( (array) rv_rows( $conn, "SELECT step FROM `$db`._dbutils_row_versions" ) as $row ) { // NOSONAR $db is validated by the caller
        $done[ $row[ 0 ] ] = true;
    }
    return $done;
}

function row_version_mark_done( $conn, $db, $step ) {
    return mysqli_query( $conn, "CREATE TABLE IF NOT EXISTS `$db`._dbutils_row_versions" // NOSONAR $db is validated by the caller
                              . " ( step VARCHAR(64) NOT NULL PRIMARY KEY, doneAt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ) ENGINE=InnoDB" )
        && mysqli_query( $conn, "INSERT IGNORE INTO `$db`._dbutils_row_versions ( step ) VALUES ( " . rv_quote( $conn, $step ) . " )" ); // NOSONAR
}

## Whether $db's link table has a primary key.
function rv_has_primary_key( $conn, $db, $table ) {
    return (int) rv_value( $conn, "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = "
                                . rv_quote( $conn, $db ) . " AND TABLE_NAME = " . rv_quote( $conn, $table )
                                . " AND CONSTRAINT_TYPE = 'PRIMARY KEY'" ) > 0;
}

function rv_columns( $conn, $db, $table ) {
    $out = [];
    foreach ( (array) rv_rows( $conn, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = "
                                    . rv_quote( $conn, $db ) . " AND TABLE_NAME = " . rv_quote( $conn, $table )
                                    . " ORDER BY ORDINAL_POSITION" ) as $row ) {
        $out[] = $row[ 0 ];
    }
    return $out;
}

## Problems that stop the migration before it changes anything, as messages; [] when it may run.
## $context: 'backup_dir' (uslims_daily_backup.php's; null skips the backup check).
## Read-only.
function row_version_preflight( $conn, $db, array $manifest, array $context ) {
    $problems = [];
    $q = function ( $v ) use ( $conn ) { return rv_quote( $conn, $v ); };

    ## The server
    $version = (string) rv_value( $conn, 'SELECT VERSION()' );
    if ( !preg_match( '/^(\d+)\.(\d+)\.(\d+)/', $version, $v ) || version_compare( "$v[1].$v[2].$v[3]", '10.3.2', '<' )
         || stripos( $version, 'mariadb' ) === false ) {
        $problems[] = "the server is $version; row versions need MariaDB 10.3.2 or later (sequences)";
    }

    ## The loading account's rights on the instance
    $grants = implode( "\n", array_map( function ( $r ) { return $r[ 0 ]; }, (array) rv_rows( $conn, 'SHOW GRANTS' ) ) );
    $all    = preg_match( '/GRANT ALL PRIVILEGES ON (\*|`' . preg_quote( str_replace( '_', '\\_', $db ), '/' ) . '`|`'
                          . preg_quote( $db, '/' ) . '`)\.\*/', $grants );
    foreach ( [ 'TRIGGER', 'CREATE', 'ALTER' ] as $priv ) {
        if ( !$all && !preg_match( "/\\b$priv\\b/", $grants ) ) {
            $problems[] = "the instance account lacks $priv on $db";
        }
    }

    ## Binary logging: creating triggers then needs log_bin_trust_function_creators or SUPER
    $vars  = rv_rows( $conn, 'SELECT @@log_bin, @@log_bin_trust_function_creators' );
    $super = (bool) preg_match( '/GRANT (ALL PRIVILEGES|.*\bSUPER\b).* ON \*\.\*/', $grants );
    if ( $vars ) {
        $blocker = procedure_load_blocker( $vars[ 0 ][ 0 ], $vars[ 0 ][ 1 ], $super );
        if ( $blocker !== '' ) {
            $problems[] = $blocker;
        }
    }

    ## Each manifest table: present, InnoDB, a row format and indexes that allow an instant column
    ## add, and no trigger of its own on the events the version triggers use
    $tables = row_version_tables( $manifest );
    $info   = [];
    foreach ( (array) rv_rows( $conn, "SELECT TABLE_NAME, ENGINE, ROW_FORMAT, DATA_LENGTH + INDEX_LENGTH FROM information_schema.TABLES"
                                    . " WHERE TABLE_SCHEMA = " . $q( $db ) ) as $row ) {
        $info[ $row[ 0 ] ] = $row;
    }
    $fulltext = [];
    foreach ( (array) rv_rows( $conn, "SELECT DISTINCT TABLE_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = "
                                    . $q( $db ) . " AND INDEX_TYPE = 'FULLTEXT'" ) as $row ) {
        $fulltext[ $row[ 0 ] ] = true;
    }
    $own_triggers = [];
    foreach ( $tables as $t ) {
        $own_triggers[ "{$t}_bi_version" ] = true;
        $own_triggers[ "{$t}_bu_version" ] = true;
    }
    foreach ( (array) rv_rows( $conn, "SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION FROM information_schema.TRIGGERS"
                                    . " WHERE TRIGGER_SCHEMA = " . $q( $db ) ) as $row ) {
        if ( !isset( $own_triggers[ $row[ 0 ] ] ) && in_array( $row[ 1 ], $tables, true )
             && $row[ 2 ] === 'BEFORE' && in_array( $row[ 3 ], [ 'INSERT', 'UPDATE' ], true ) ) {
            $problems[] = "$db.{$row[1]} already has trigger {$row[0]} ({$row[2]} {$row[3]}); remove it or merge it into the version trigger first";
        }
    }
    $new_tables = [ 'autoflowReportRunState' => true ];
    $copy_bytes = 0;
    foreach ( $tables as $t ) {
        if ( !isset( $info[ $t ] ) ) {
            if ( !isset( $new_tables[ $t ] ) ) {
                $problems[] = "$db.$t is missing; put the instance on the release's schema first";
            }
            continue;
        }
        if ( strcasecmp( (string) $info[ $t ][ 1 ], 'InnoDB' ) !== 0 ) {
            $problems[] = "$db.$t is {$info[$t][1]}, not InnoDB";
        }
        if ( strcasecmp( (string) $info[ $t ][ 2 ], 'Compressed' ) === 0 || isset( $fulltext[ $t ] ) ) {
            $copy_bytes += 2 * (int) $info[ $t ][ 3 ];
        }
    }
    if ( $copy_bytes > 0 ) {
        $datadir = (string) rv_value( $conn, 'SELECT @@datadir' );
        $free    = @disk_free_space( $datadir );
        if ( $free === false ) {
            $problems[] = "some tables need a copying ALTER ($copy_bytes bytes) and the free space in $datadir cannot be read from here";
        } elseif ( $free < $copy_bytes ) {
            $problems[] = "some tables need a copying ALTER: $copy_bytes bytes needed, $free free in $datadir";
        }
    }

    ## The rest of the release's schema: an instance off it is rebuilt with stage1 and stage2, so
    ## nothing here may change it first
    if ( !empty( $context[ 'sql_dir' ] ) && function_exists( 'release_instance_schema' ) ) {
        $schema = release_instance_schema( $context[ 'sql_dir' ] );
        $missing = $schema === null ? null
                 : instance_schema_mismatches( $conn, $db, $schema, array_merge( dispatch_tables_newer_than_schema_revs(),
                                               row_version_added_objects(), web_account_added_objects(), session_token_tables( $context[ 'sql_dir' ] ),
                                               [ 'people_audit.created_at_utc' ] ) );
        if ( $missing === null ) {
            $problems[] = "could not compare $db with the release's us3.sql";
        } elseif ( $missing ) {
            $problems[] = "$db is not on the release's schema (it lacks " . implode( ', ', array_slice( $missing, 0, 10 ) )
                        . ( count( $missing ) > 10 ? ' and more' : '' ) . "); rebuild it with dbupgrade's stage1 and stage2";
        }
    }
    foreach ( row_version_history_pairs() as $live => $history ) {
        $a = array_values( array_diff( rv_columns( $conn, $db, $live ), array_keys( row_version_columns() ) ) );
        $b = array_values( array_diff( rv_columns( $conn, $db, $history ), array_keys( row_version_columns() ) ) );
        if ( $a && $b && $a !== $b ) {
            $problems[] = "$db.$live and $db.$history do not have the same columns in the same order; their copies would fail";
        }
    }

    $problems = array_merge( $problems, rv_data_problems( $conn, $db ) );

    ## Nobody else connected to the instance. The instance account sees only its own sessions, so
    ## the caller's connection with PROCESS (process_conn) is used when there is one.
    ## Both views count: the instance account sees its own sessions, process_conn (with PROCESS) every account's
    $own    = (int) rv_value( $conn, 'SELECT CONNECTION_ID()' );
    $others = 0;
    foreach ( array_filter( [ $conn, $context[ 'process_conn' ] ?? null ] ) as $view ) {
        $others = max( $others, (int) rv_value( $view, "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = " . $q( $db )
                                                    . " AND ID <> $own AND ID <> CONNECTION_ID() AND COMMAND <> 'Daemon'" ) );
    }
    if ( (int) $others > 0 ) {
        $problems[] = "$others other session(s) are connected to $db; stop every writer first";
    }

    ## A backup taken after the last write; a resumed migration passes backup_dir null to skip it
    if ( !array_key_exists( 'backup_dir', $context ) || $context[ 'backup_dir' ] !== null ) {
        $problems = array_merge( $problems, row_version_backup_problems( $conn, $db, (string) ( $context[ 'backup_dir' ] ?? '' ) ) );
    }
    return $problems;
}

## Require a complete dump of this instance. Read in bounded chunks, including the
## compressor's end-of-stream check. A failed dump can leave a recent partial file.
function rv_complete_dump( $path, $db, &$started = null ) {
    if ( !is_file( $path ) || !is_readable( $path ) || !filesize( $path ) ) {
        return false;
    }
    $readers = [ 'sql' => [ 'cat' ], 'gz' => [ 'gzip', '-dc' ], 'xz' => [ 'xz', '-dc' ],
                 'bz2' => [ 'bzip2', '-dc' ], 'zst' => [ 'zstd', '-dc' ] ];
    $reader = $readers[ pathinfo( $path, PATHINFO_EXTENSION ) ] ?? null;
    if ( !$reader ) {
        return false;
    }
    $proc = proc_open( $reader, [ [ 'file', $path, 'r' ], [ 'pipe', 'w' ], [ 'file', '/dev/null', 'w' ] ], $pipes );
    if ( !is_resource( $proc ) ) {
        return false;
    }
    $first = $last = '';
    while ( !feof( $pipes[1] ) ) {
        $chunk = fread( $pipes[1], 65536 );
        if ( $chunk === false ) {
            break;
        }
        if ( strlen( $first ) < 65536 ) {
            $first .= $chunk;
        }
        $last = substr( $last . $chunk, -1024 );
    }
    fclose( $pipes[1] );
    $started = preg_match( '/^-- dbutils dump started ([0-9]+)\r?$/m', $first, $match ) ? (int) $match[1] : 0;
    return proc_close( $proc ) === 0
        && preg_match( '/^-- (?:Host: .*Database: |Current Database: `?)' . preg_quote( $db, '/' ) . '`?\s*$/m', $first )
        && strpos( $first, 'CREATE TABLE ' ) !== false
        && preg_match( '/^-- Dump completed on [^\r\n]+\s*\z/m', $last );
}

## The binary tool makes the directory before it even stops MariaDB. Only its
## final verification manifest establishes completion. Check the copied files
## once per invocation, including the instance, before trusting its timestamp.
function rv_binary_databases( $dir ) {
    static $checked = [];
    $path = "$dir/BACKUP_MANIFEST.txt";
    $manifest = @file_get_contents( $path );
    if ( !$manifest || !preg_match( '/^verification: per-file name\+(sha256|size) (?:content )?match PASSED at /m', $manifest, $mode )
         || !preg_match( '/^files: ([0-9]+)$/m', $manifest, $files )
         || !preg_match( '/^bytes: ([0-9]+)$/m', $manifest, $bytes )
         || ( $mode[1] === 'sha256' && !@filesize( "$dir/SHA256SUMS.txt" ) ) ) {
        return [];
    }
    $key = $dir . "\n" . $manifest;
    if ( isset( $checked[ $key ] ) ) {
        return $checked[ $key ];
    }
    $list = @fopen( "$dir/FILE_MANIFEST.txt", 'r' );
    if ( !$list ) {
        return [];
    }
    $databases = [];
    $count = $size = 0;
    try {
        while ( ( $line = fgets( $list ) ) !== false ) {
            $parts = explode( "\t", rtrim( $line, "\r\n" ) );
            if ( count( $parts ) !== 2 || !ctype_digit( $parts[1] ) || strpos( $parts[0], '../' ) !== false ) {
                return [];
            }
            $file = "$dir/{$parts[0]}";
            if ( !is_file( $file ) || !is_readable( $file ) || @filesize( $file ) !== (int) $parts[1] ) {
                return [];
            }
            $count++;
            $size += (int) $parts[1];
            if ( (int) $parts[1] > 0 && strpos( $parts[0], '/' ) !== false ) {
                $databases[ dirname( $parts[0] ) ] = true;
            }
        }
    } finally {
        fclose( $list );
    }
    if ( $count !== (int) $files[1] || $size !== (int) $bytes[1] ) {
        return [];
    }
    return $checked[ $key ] = $databases;
}

## Whether a backup of $db exists from after its last write: a uslims_daily_backup.php dump of it in
## $backup_dir, or a uslims_db_binary_backup.php directory (mariadb-binary-backup-<time>, in
## $backup_dir or the dbutils directory). The last write is the latest table change the server
## recorded. When it recorded none since it started, a dump from after the start counts, and so does
## a recent binary backup only if the local data files confirm no later changes.
function row_version_backup_problems( $conn, $db, $backup_dir ) {
    $remedy = "take one with uslims_daily_backup.php or uslims_db_binary_backup.php after stopping the writers, then rerun";
    $dumps = $binary = 0;
    $found = false;
    foreach ( array_unique( array_filter( [ $backup_dir, __DIR__ ] ) ) as $dir ) {
        $directories = glob( rtrim( $dir, '/' ) . '/mariadb-binary-backup-*', GLOB_ONLYDIR );
        foreach ( array_reverse( $directories ?: [] ) as $d ) {
            $found = true;
            $time = (int) @filemtime( "$d/BACKUP_MANIFEST.txt" );
            if ( $time > $binary && isset( rv_binary_databases( $d )[ $db ] ) ) {
                $binary = $time;
            }
        }
    }
    $candidates = [];
    if ( $backup_dir !== '' && is_dir( $backup_dir ) ) {
        foreach ( (array) glob( rtrim( $backup_dir, '/' ) . "/$db-dump-*.sql*" ) as $f ) {
            $candidates[ $f ] = (int) @filemtime( $f );
        }
    }
    arsort( $candidates );
    foreach ( $candidates as $path => $time ) {
        $found = true;
        if ( $time <= max( $binary, $dumps ) ) {
            break;
        }
        if ( rv_complete_dump( $path, $db, $started ) && $started <= time() ) {
            $dumps = max( $dumps, min( $time, $started ) );
        }
    }
    $state = rv_rows( $conn, "SELECT UNIX_TIMESTAMP( MAX( UPDATE_TIME ) ),"
                           . " UNIX_TIMESTAMP( NOW() - INTERVAL ( SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_STATUS"
                           . " WHERE VARIABLE_NAME = 'UPTIME' ) SECOND )"
                           . " FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . rv_quote( $conn, $db )
                           ## Written by the upgrade's own earlier steps, which a rerun redoes after a restore
                           . " AND TABLE_NAME NOT IN ( 'people_audit', 'dispatch_request', 'dispatch_attempt', 'dispatch_event' )"
                           . " AND TABLE_NAME NOT LIKE '\\_dbutils\\_%'" );
    $last_write = $state && $state[ 0 ][ 0 ] !== null ? (int) $state[ 0 ][ 0 ] : null;
    $started    = $state ? (int) $state[ 0 ][ 1 ] : time();

    if ( !$dumps && !$binary ) {
        if ( $found ) {
            return [ "no complete backup of $db found; check the dump start marker or the binary backup manifests and files, then $remedy" ];
        }
        return [ "no backup of $db found (dumps in " . ( $backup_dir !== '' ? $backup_dir : "db_config.php's \$backup_dir, which is not set" )
               . ", binary backups there or in " . __DIR__ . "); $remedy" ];
    }
    ## Within the same second as the last change, a backup may predate it
    if ( $last_write !== null ) {
        if ( max( $dumps, $binary ) > $last_write ) {
            return [];
        }
        return [ "the newest backup of $db (" . date( 'Y-m-d H:i:s', max( $dumps, $binary ) ) . ") is not later than its last"
               . " change (" . date( 'Y-m-d H:i:s', $last_write ) . "); $remedy" ];
    }
    if ( $dumps > $started ) {
        return [];
    }
    if ( $binary && $binary <= $started && $binary > $started - 86400 ) {
        ## A restart clears InnoDB UPDATE_TIME. Never infer freshness from age alone.
        $datadir = rv_value( $conn, 'SELECT @@datadir' );
        $files = $datadir ? glob( rtrim( $datadir, '/' ) . "/$db/*.ibd" ) : [];
        if ( !$files ) {
            return [ "cannot verify $db data file times after restart; take a fresh logical backup" ];
        }
        foreach ( $files as $file ) {
            if ( preg_match( '/^(_dbutils_|people_audit\.|dispatch_(request|attempt|event)\.)/', basename( $file ) ) ) {
                continue;
            }
            $mtime = @filemtime( $file );
            if ( !$mtime || $mtime > $binary ) {
                return [ "binary backup freshness uncertain for " . basename( $file ) . "; take a fresh logical backup" ];
            }
        }
        return [];
    }
    return [ "no backup of $db from after its last change: the server has recorded no change since it started at "
           . date( 'Y-m-d H:i:s', $started ) . ", and there is no verified backup since the last write; $remedy" ];
}

## Check every instance, including rebuilt schemas and completed migrations.
function rv_deployment_problems( $conn, $db ) {
    $problems = [];
    $vars = rv_rows( $conn, 'SELECT @@log_bin, @@binlog_format, @@global.binlog_format' );
    if ( !$vars ) {
        $problems[] = 'cannot verify binary logging settings';
    } elseif ( $vars[0][0] && ( $vars[0][1] !== 'ROW' || $vars[0][2] !== 'ROW' ) ) {
        $problems[] = 'binary logging requires binlog_format=ROW on the server and in writing sessions';
    }
    ## An identical duplicate link is not a second experiment.
    $shared = rv_rows( $conn, "SELECT ep.personID, e.runID, GROUP_CONCAT(DISTINCT e.experimentID ORDER BY e.experimentID)"
                            . " FROM `$db`.experiment e JOIN `$db`.experimentPerson ep ON ep.experimentID = e.experimentID"
                            . " GROUP BY ep.personID, e.runID HAVING COUNT(DISTINCT e.experimentID) > 1" );
    if ( $shared === null ) {
        $problems[] = 'cannot check investigator run names';
    }
    foreach ( (array) $shared as [ $person, $run, $ids ] ) {
        $problems[] = "personID=$person runID=" . json_encode( $run ) . " experimentIDs=$ids: resolve shared names before loading procedures";
    }
    return $problems;
}

function row_version_notes( $conn, $db ) {
    $notes = [];
    $unlinked = rv_value( $conn, "SELECT COUNT(*) FROM `$db`.autoflowReport WHERE aprofileID IS NULL" );
    if ( (int) $unlinked > 0 ) {
        $notes[] = "$db: $unlinked report(s) are named by no profile or by several, and stay unlinked;"
                 . " coordinated writes refuse them until an operator links them";
    }
    return $notes;
}

## The CREATE statement for $name in a us3_sql file, as CREATE ... IF NOT EXISTS; null when absent.
function rv_create_statement( $sql_dir, $file, $kind, $name ) {
    $text = @file_get_contents( rtrim( $sql_dir, '/' ) . "/$file" );
    if ( $text === false
         || !preg_match( '/CREATE\s+' . $kind . '\s+(?:IF\s+NOT\s+EXISTS\s+)?`?' . preg_quote( $name, '/' ) . '`?\b.*?;/is', $text, $m ) ) {
        return null;
    }
    return preg_replace( '/^CREATE\s+' . $kind . '\s+(?:IF\s+NOT\s+EXISTS\s+)?/i', "CREATE $kind IF NOT EXISTS ", $m[ 0 ] );
}

## Runs one step. [ ok, message ]; the message is the error, or for ok a note (may be '').
## $run_file( $file ) loads a us3_sql file into $db as the instance account: [ ok, error ].
function row_version_run_step( $conn, $db, $step, array $manifest, $sql_dir, callable $run_file ) {
    $run = function ( $sql ) use ( $conn ) {
        if ( !mysqli_query( $conn, $sql ) ) {
            throw new RuntimeException( mysqli_error( $conn ) . " in: " . substr( $sql, 0, 200 ) );
        }
    };
    try {
        ## Some statements below (a multi-table DELETE with an alias) need it as the default database
        if ( !mysqli_select_db( $conn, $db ) ) {
            throw new RuntimeException( mysqli_error( $conn ) );
        }
        switch ( $step ) {
        case 'link-keys':
            foreach ( row_version_link_keys() as $t => $key ) {
                if ( rv_has_primary_key( $conn, $db, $t ) ) {
                    continue;
                }
                $k = implode( ', ', $key );
                $dup_keys = rv_rows( $conn, "SELECT $k FROM `$db`.`$t` GROUP BY $k HAVING COUNT(*) > 1" );
                if ( $dup_keys === null ) {
                    throw new RuntimeException( mysqli_error( $conn ) );
                }
                if ( $dup_keys ) {
                    ## Every column of these rows is the same, which the preflight checked: keep one of each.
                    ## They are put back as they were, so a reference older data left dangling does not stop it.
                    $run( 'SET SESSION foreign_key_checks = 0' );
                    $run( 'START TRANSACTION' );
                    $run( "CREATE TEMPORARY TABLE `$db`.rv_keep AS SELECT DISTINCT * FROM `$db`.`$t` WHERE ( $k ) IN"
                        . " ( SELECT $k FROM `$db`.`$t` GROUP BY $k HAVING COUNT(*) > 1 )" );
                    $run( "DELETE t FROM `$db`.`$t` t JOIN `$db`.rv_keep USING ( $k )" );
                    $run( "INSERT INTO `$db`.`$t` SELECT * FROM `$db`.rv_keep" );
                    $run( "DROP TEMPORARY TABLE `$db`.rv_keep" );
                    $run( 'COMMIT' );
                    $run( 'SET SESSION foreign_key_checks = 1' );
                }
                $run( "ALTER TABLE `$db`.`$t` ADD PRIMARY KEY ( $k )" );
            }
            return [ true, '' ];

        case 'solution-guid':
            $run( "UPDATE `$db`.solution SET solutionGUID = UUID() WHERE solutionGUID IS NULL OR solutionGUID = ''" );
            $unique = (int) rv_value( $conn, "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = "
                                           . rv_quote( $conn, $db ) . " AND TABLE_NAME = 'solution' AND COLUMN_NAME = 'solutionGUID'"
                                           . " AND NON_UNIQUE = 0" );
            $run( "ALTER TABLE `$db`.solution MODIFY solutionGUID CHAR(36) NOT NULL" . ( $unique ? '' : ', ADD UNIQUE ( solutionGUID )' ) );
            return [ true, '' ];

        case 'indexes':
            foreach ( row_version_indexes() as $t => $indexes ) {
                foreach ( $indexes as $name => $cols ) {
                    $run( "ALTER TABLE `$db`.`$t` ADD INDEX IF NOT EXISTS $name ( $cols )" );
                }
            }
            return [ true, '' ];

        case 'buffer-component-id':
            ## The column type stays the same, so the foreign key from bufferLink stays valid; MariaDB
            ## still refuses to change a referenced column while foreign-key checks are on.
            $run( 'SET SESSION foreign_key_checks = 0' );
            try {
                $run( "ALTER TABLE `$db`.bufferComponent MODIFY bufferComponentID INT(11) NOT NULL AUTO_INCREMENT" );
                ## The primary key makes the old unique index on the same column redundant; us3.sql no longer has it
                $run( "ALTER TABLE `$db`.bufferComponent DROP INDEX IF EXISTS bufferComponentID" );
            } finally {
                mysqli_query( $conn, 'SET SESSION foreign_key_checks = 1' );
            }
            return [ true, '' ];

        case 'report-links':
            $run( "ALTER TABLE `$db`.autoflowReport ADD COLUMN IF NOT EXISTS aprofileID INT(11) NULL AFTER reportMaskJson,"
                . " ADD INDEX IF NOT EXISTS ndx_autoflowReport_aprofileID ( aprofileID )" );
            ## Each profile's XML lists its report IDs in report_id attributes, comma-separated.
            ## A report named by exactly one profile is linked to it; any other stays null.
            $run( "UPDATE `$db`.autoflowReport r JOIN (
                     WITH RECURSIVE ids AS (
                       SELECT aprofileID, TRIM( REPLACE( ExtractValue( xml, '//@report_id' ), ',', ' ' ) ) AS rest
                       FROM `$db`.analysisprofile
                       UNION ALL
                       SELECT aprofileID, TRIM( SUBSTRING( rest, LOCATE( ' ', CONCAT( rest, ' ' ) ) + 1 ) )
                       FROM ids WHERE rest <> ''
                     )
                     SELECT CAST( SUBSTRING_INDEX( rest, ' ', 1 ) AS UNSIGNED ) AS reportID, MIN( aprofileID ) AS aprofileID
                     FROM ids WHERE rest <> '' GROUP BY 1 HAVING COUNT( DISTINCT aprofileID ) = 1
                   ) l ON l.reportID = r.reportID
                   SET r.aprofileID = l.aprofileID
                   WHERE r.aprofileID IS NULL" );
            return [ true, '' ];

        case 'new-tables':
            foreach ( [ [ 'us3.sql', 'TABLE', 'autoflowReportRunState' ], [ 'us3.sql', 'TABLE', 'experimentRunReservation' ],
                        [ 'us3_row_versions.sql', 'TABLE', 'operationRecord' ], [ 'us3_row_versions.sql', 'SEQUENCE', 'us3_row_version_seq' ] ] as $o ) {
                $sql = rv_create_statement( $sql_dir, $o[ 0 ], $o[ 1 ], $o[ 2 ] );
                if ( $sql === null ) {
                    throw new RuntimeException( "{$o[0]} in $sql_dir does not define {$o[2]}; update the us3_sql checkout" );
                }
                $run( "USE `$db`" );
                $run( rtrim( $sql, ';' ) );
            }
            return [ true, '' ];

        case 'run-reservations':
            $run( "INSERT IGNORE INTO `$db`.experimentRunReservation ( personID, runID )"
                . " SELECT DISTINCT ep.personID, e.runID FROM `$db`.experiment e"
                . " JOIN `$db`.experimentPerson ep ON ep.experimentID = e.experimentID" );
            return [ true, '' ];

        case 'history-stages':
            $run( "INSERT INTO `$db`.autoflowStages ( autoflowID, reporting )"
                . " SELECT h.ID, 'COMPLETED' FROM `$db`.autoflowHistory h"
                . " LEFT JOIN `$db`.autoflowStages s ON s.autoflowID = h.ID WHERE s.autoflowID IS NULL" );
            return [ true, '' ];

        case 'foreign-keys':
            $problems = rv_orphan_problems( $conn, $db, false );
            if ( $problems ) {
                return [ false, implode( '; ', $problems ) ];
            }
            foreach ( rv_missing_foreign_keys( $conn, $db, $sql_dir ) as [ $table, $column, $parent, $on_delete ] ) {
                // Replace only the earlier reservation rule, leaving all report references restrictive.
                if ( $table === 'experimentRunReservation' && $on_delete === 'CASCADE' && rv_value( $conn,
                    "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
                     WHERE CONSTRAINT_SCHEMA = " . rv_quote( $conn, $db ) . "
                     AND TABLE_NAME = 'experimentRunReservation' AND CONSTRAINT_NAME = 'fk_experimentRunReservation_personID'
                     AND REFERENCED_TABLE_NAME = 'people' AND DELETE_RULE = 'RESTRICT'" ) ) {
                    // MariaDB rejects dropping and recreating the same constraint name in one ALTER.
                    // The migration resumes with the missing key if interrupted between these statements.
                    $run( "ALTER TABLE `$db`.experimentRunReservation DROP FOREIGN KEY fk_experimentRunReservation_personID" );
                }
                $run( "ALTER TABLE `$db`.$table ADD CONSTRAINT fk_{$table}_$column FOREIGN KEY ($column)"
                    . " REFERENCES `$db`.$parent ($column) ON DELETE $on_delete ON UPDATE RESTRICT" );
            }
            return [ true, '' ];

        case 'columns':
            ## In manifest order, so each live table and its history table are altered one after the other
            $copy = [];
            foreach ( row_version_tables( $manifest ) as $t ) {
                $add = [];
                foreach ( row_version_columns() as $c => $type ) {
                    $add[] = "ADD COLUMN IF NOT EXISTS $c $type";
                }
                $sql = "ALTER TABLE `$db`.`$t` " . implode( ', ', $add );
                if ( !mysqli_query( $conn, "$sql, ALGORITHM=INSTANT" ) ) { // NOSONAR $db is a validated instance name, $t a manifest table
                    ## The preflight planned for this: a row format or index that rules out an instant add
                    $run( $sql );
                    $copy[] = $t;
                }
            }
            return [ true, $copy ? 'altered with a copy: ' . implode( ', ', $copy ) : '' ];

        case 'enum-defaults':
            $enums = row_version_enums_without_default( $conn, $db, $manifest );
            if ( $enums === null ) {
                throw new RuntimeException( mysqli_error( $conn ) );
            }
            foreach ( $enums as $t => $cols ) {
                $set = [];
                foreach ( $cols as $c => $first ) {
                    $set[] = "ALTER COLUMN `$c` SET DEFAULT $first";
                }
                $run( "ALTER TABLE `$db`.`$t` " . implode( ', ', $set ) ); // NOSONAR names and literals come from information_schema
            }
            return [ true, '' ];

        case 'counters':
            list( $ok, $why ) = $run_file( 'us3_counter_reset.sql' );
            return [ $ok, $ok ? '' : $why ];
        }
    } catch ( RuntimeException $e ) {
        mysqli_query( $conn, 'ROLLBACK' );
        mysqli_query( $conn, 'SET SESSION foreign_key_checks = 1' );
        return [ false, $e->getMessage() ];
    }
    return [ false, "unknown step $step" ];
}

## Whether $db already has everything the steps add, as an instance built from this release's us3.sql does.
function row_version_schema_complete( $conn, $db, array $manifest, $sql_dir ) {
    $q = rv_quote( $conn, $db );
    if ( row_version_problems( $conn, $db, $manifest, false, $sql_dir, false ) ) {
        return false;
    }
    return (int) rv_value( $conn, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = $q AND TABLE_NAME = 'autoflowReport'"
                                . " AND COLUMN_NAME = 'aprofileID'" ) === 1
        && (int) rv_value( $conn, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = $q AND TABLE_NAME = 'bufferComponent'"
                                . " AND COLUMN_NAME = 'bufferComponentID' AND EXTRA LIKE '%auto_increment%'" ) === 1
        && (int) rv_value( $conn, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = $q AND TABLE_NAME = 'solution'"
                                . " AND COLUMN_NAME = 'solutionGUID' AND IS_NULLABLE = 'NO'" ) === 1;
}

## A read-only check cannot consume NEXT VALUE. A cached upper bound cannot
## prove the next value is safe, so a restored schema always runs the reset.
function rv_counter_problems( $conn, $db, array $manifest ) {
    $problems = [];
    $selects = [];
    foreach ( row_version_tables( $manifest ) as $table ) {
        $selects[] = "SELECT MAX(rowVersion) AS v FROM `$db`.`$table`";
    }
    $max = implode( ' UNION ALL ', $selects );
    if ( !rv_value( $conn, "SELECT next_not_cached_value > (SELECT COALESCE(MAX(v),0) FROM ($max) versions)"
                         . " FROM `$db`.us3_row_version_seq" ) ) {
        $problems[] = "$db.us3_row_version_seq must exceed restored rowVersion values";
    }
    foreach ( row_version_history_pairs() as $live => $history ) {
        $id = $live === 'autoflowAnalysis' ? 'requestID' : 'ID';
        if ( !rv_value( $conn, "SELECT AUTO_INCREMENT > (SELECT COALESCE(MAX($id),0) FROM `$db`.`$history`)"
                             . " FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . rv_quote( $conn, $db )
                             . " AND TABLE_NAME = " . rv_quote( $conn, $live ) ) ) {
            $problems[] = "$db.$live AUTO_INCREMENT must exceed $history.$id";
        }
    }
    return $problems;
}

## What $db lacks of the row-version schema once migrated and loaded, as messages; [] when complete.
## $with_triggers also checks both version triggers on every manifest table.
function row_version_problems( $conn, $db, array $manifest, $with_triggers, $sql_dir, $check_counters = true, &$repair = null ) {
    $problems = [];
    $repair = [];
    foreach ( rv_missing_foreign_keys( $conn, $db, $sql_dir ) as [ $table, $column, $parent, $on_delete ] ) {
        $repair['foreign-keys'] = true;
        $problems[] = "$db.$table.$column lacks its foreign key to $parent with ON DELETE $on_delete";
    }
    ## A restored step log alone does not prove the keys survived the restore.
    foreach ( array_keys( row_version_link_keys() ) as $table ) {
        if ( !rv_has_primary_key( $conn, $db, $table ) ) {
            $repair['link-keys'] = true;
            $problems[] = "$db.$table lacks its primary key";
        }
    }
    $schema = rv_quote( $conn, $db );
    if ( !rv_value( $conn, "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = $schema"
                  . " AND TABLE_NAME = 'solution' AND COLUMN_NAME = 'solutionGUID' AND NON_UNIQUE = 0" ) ) {
        $repair['manual'] = true;
        $problems[] = "$db.solution lacks a unique solutionGUID";
    }
    foreach ( row_version_indexes() as $table => $indexes ) {
        foreach ( array_keys( $indexes ) as $name ) {
            if ( !rv_value( $conn, "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = $schema"
                           . " AND TABLE_NAME = " . rv_quote( $conn, $table ) . " AND INDEX_NAME = " . rv_quote( $conn, $name ) ) ) {
                $repair['indexes'] = true;
                $problems[] = "$db.$table lacks index $name";
            }
        }
    }
    $want = array_keys( row_version_columns() );
    foreach ( row_version_tables( $manifest ) as $t ) {
        $cols = rv_columns( $conn, $db, $t );
        if ( !$cols ) {
            $repair['manual'] = true;
            $problems[] = "$db.$t is missing";
        } elseif ( array_slice( $cols, -4 ) !== $want ) {
            $repair['columns'] = true;
            $repair['counters'] = true;
            $problems[] = "$db.$t lacks the row-version columns as its last columns";
        }
    }
    foreach ( row_version_history_pairs() as $live => $history ) {
        if ( rv_columns( $conn, $db, $live ) !== rv_columns( $conn, $db, $history ) ) {
            $repair['manual'] = true;
            $problems[] = "$db.$live and $db.$history do not have the same columns in the same order";
        }
    }
    $enums = row_version_enums_without_default( $conn, $db, $manifest );
    if ( $enums === null ) {
        $repair['manual'] = true;
        $problems[] = "could not read the enum columns of $db";
    } elseif ( $enums ) {
        $cols = [];
        foreach ( $enums as $t => $c ) {
            foreach ( array_keys( $c ) as $name ) {
                $cols[] = "$t.$name";
            }
        }
        $repair['enum-defaults'] = true;
        $problems[] = "$db has NOT NULL enums without a default: " . implode( ', ', array_slice( $cols, 0, 10 ) )
                    . ( count( $cols ) > 10 ? ' and ' . ( count( $cols ) - 10 ) . ' more' : '' );
    }
    foreach ( [ 'operationRecord', 'autoflowReportRunState', 'experimentRunReservation' ] as $t ) {
        if ( !rv_columns( $conn, $db, $t ) ) {
            $repair['manual'] = true;
            $problems[] = "$db.$t is missing";
        }
    }
    if ( rv_value( $conn, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . rv_quote( $conn, $db )
                        . " AND TABLE_NAME = 'us3_row_version_seq' AND TABLE_TYPE = 'SEQUENCE'" ) != 1 ) {
        $repair['manual'] = true;
        $problems[] = "$db has no us3_row_version_seq sequence";
    }
    if ( $check_counters && !$problems ) {
        $problems = rv_counter_problems( $conn, $db, $manifest );
        if ( $problems ) {
            $repair['counters'] = true;
        }
    }
    if ( $with_triggers ) {
        $have = [];
        foreach ( (array) rv_rows( $conn, "SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = "
                                        . rv_quote( $conn, $db ) ) as $row ) {
            $have[ $row[ 0 ] ] = true;
        }
        $missing = [];
        foreach ( row_version_tables( $manifest ) as $t ) {
            foreach ( [ 'bi', 'bu' ] as $e ) {
                if ( !isset( $have[ "{$t}_{$e}_version" ] ) ) {
                    $missing[] = "{$t}_{$e}_version";
                }
            }
        }
        if ( $missing ) {
            $problems[] = "$db lacks version trigger(s) " . implode( ', ', array_slice( $missing, 0, 10 ) )
                        . ( count( $missing ) > 10 ? ' and ' . ( count( $missing ) - 10 ) . ' more' : '' );
        }
    }
    return $problems;
}

function row_version_data_steps() {
    return [ 'report-links', 'run-reservations', 'history-stages', 'foreign-keys' ];
}


## Shared by the in-place preflight and the stage2 rehearsal of the exported data.
function rv_data_problems( $conn, $db ) {
    $problems = rv_orphan_problems( $conn, $db, true );

    ## Data the migration cannot repair by itself
    foreach ( row_version_link_keys() as $t => $key ) {
        if ( rv_has_primary_key( $conn, $db, $t ) ) {
            continue;
        }
        $k   = implode( ', ', $key );
        $all = implode( ', ', rv_columns( $conn, $db, $t ) );
        $differ = rv_value( $conn, "SELECT COUNT(*) FROM ( SELECT $k FROM ( SELECT DISTINCT $all FROM `$db`.`$t` ) d"
                                 . " GROUP BY $k HAVING COUNT(*) > 1 ) x" ); // NOSONAR names come from this file
        if ( $differ === null ) {
            $problems[] = "could not check duplicate links in $db.$t";
        } elseif ( (int) $differ > 0 ) {
            $problems[] = "$db.$t has $differ key(s) shared by rows that differ in other columns; decide which row to keep";
        }
    }
    if ( rv_columns( $conn, $db, 'solution' ) ) {
        $dups = rv_rows( $conn, "SELECT solutionGUID, GROUP_CONCAT( solutionID ORDER BY solutionID ) FROM `$db`.solution"
                              . " WHERE solutionGUID IS NOT NULL AND solutionGUID <> '' GROUP BY solutionGUID HAVING COUNT(*) > 1 LIMIT 20" );
        if ( $dups === null ) {
            $problems[] = "could not check duplicate solution GUIDs in $db";
        }
        foreach ( (array) $dups as $d ) {
            $problems[] = "$db.solution: solutions {$d[1]} share GUID {$d[0]}; merge them or give one a new GUID";
        }
    }
    return $problems;
}
