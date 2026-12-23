<?php
## Install dated calibration history on an otherwise current instance. Other missing
## tables, columns or enum values need dbupgrade's stage1 and stage2.
return [
    'id'            => 'instance_schema',
    'since_version' => '4.3.0',
    'scope'         => 'instance',
    'description'   => "Adds Optima calibration history and checks the instance against us3.sql.",
    'run'           => function ( $conn, $db, $apply, $context ) {
        global $changes;
        $label = $context[ 'label' ];
        if ( in_array( 'us3.sql', $context[ 'sql_missing' ] ?? [], true ) ) {
            return;
        }
        $schema = release_instance_schema( $context[ 'sql_dir' ] );
        if ( $schema === null ) {
            report( 'FAIL', "$label: {$context['sql_dir']}/us3.sql (or a file it loads) cannot be read; update the us3_sql checkout first" );
            return;
        }
        ## Added in place by people_audit_utc and dispatch_instance_tables.
        $skip = array_merge( dispatch_tables_newer_than_schema_revs(), [ 'people_audit.created_at_utc' ] );
        $missing = instance_schema_mismatches( $conn, $db, $schema, $skip );
        ## Only add this release's missing table. A partial table or an older
        ## schema still fails the normal check before procedures are loaded.
        if ( $missing === [ 'instrumentChromaticProfile' ] ) {
            report( 'todo', "$label ($db): create the Optima chromatic profile history table" );
            if ( !$apply ) {
                return;
            }
            $ddl = @file_get_contents( $context[ 'sql_dir' ] . '/us3_chromatic_profile.sql' );
            if ( $ddl === false || !mysqli_query( $conn, $ddl ) ) {
                $why = $ddl === false ? 'cannot read us3_chromatic_profile.sql' : reason( mysqli_error( $conn ) );
                report( 'FAIL', "$label ($db): cannot install chromatic profile history: $why" );
                return;
            }
            $changes++;
            report( 'done', "$label ($db): created the Optima chromatic profile history table" );
            $missing = instance_schema_mismatches( $conn, $db, $schema, $skip );
        }
        if ( $missing === null ) {
            report( 'FAIL', "$label ($db): could not read its columns: " . reason( mysqli_error( $conn ) ) );
            return;
        }
        if ( !$missing ) {
            report( 'ok', "$label ($db): has this release's tables, columns and enum values (us3.sql)" );
            return;
        }
        $shown = array_slice( $missing, 0, 20 );
        report( 'FAIL', "$label ($db): not on this release's schema, which requires a rebuild; it lacks "
                      . implode( ', ', $shown ) . ( count( $missing ) > count( $shown ) ? ' and ' . ( count( $missing ) - count( $shown ) ) . ' more' : '' )
                      . ". Its stored procedures are not loaded. Rebuild every instance from us3.sql with dbupgrade's"
                      . " stage1_export_dbinsts.php and stage2_import_dbinsts.php, then rerun" );
    },
];
