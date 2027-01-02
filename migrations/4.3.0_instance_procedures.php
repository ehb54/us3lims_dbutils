<?php
## Loads the release's stored procedures (us3_sql's us3_procedures.sql) into an instance upgraded
## in place: only dbupgrade's stage2 reloaded them, so a fixed procedure (the GMP report's
## p_IPJson, for one) never reached such an instance. The procedure files' checksum and a fingerprint
## of the routines as loaded, kept in the instance as _dbutils_procedures_checksum(), say whether
## they are current; a rollback to older procedures changes the fingerprint.
##
## They are loaded with the instance's own account, which then defines them, and timestamp2UTC()
## reads mysql.time_zone_name with its definer's privileges: an account that can't read it would
## break every procedure that calls timestamp2UTC(). So they are loaded only once it can, and the
## instance's timestamp2UTC() is called, here and on a host already upgraded, to see that it runs
## (ultrascan-tickets#1447). The fix is time_zone_grants_remedy()'s command.
return [
    'id'            => 'instance_procedures',
    'since_version' => '4.3.0',
    'scope'         => 'instance',
    'description'   => "Loads the release's stored procedures into each instance database.",
    'run'           => function ( $conn, $db, $apply, $context ) {
        global $changes;

        $label = $context[ 'label' ];
        if ( in_array( 'us3_procedures.sql', $context[ 'sql_missing' ] ?? [], true ) ) {
            return;
        }
        ## An [input], not a FAIL: --apply's check pass then refuses, changing nothing, until root
        ## has run the command.
        $timestamp2utc_runs = function () use ( $conn, $db, $label ) {
            $error = instance_timestamp2utc_error( $conn, $db, $errno, $definer );
            if ( $error === '' ) {
                report( 'ok', "$label ($db): timestamp2UTC() runs" );
            } elseif ( $errno == 1142 ) {
                report_input( "$label ($db): timestamp2UTC() fails, and so does every procedure that calls it: its definer"
                            . ( $definer !== '' ? ", $definer," : '' ) . " can't read mysql.time_zone_name; "
                            . time_zone_grants_remedy(), false );
            } else {
                report( 'FAIL', "$label ($db): timestamp2UTC() fails: " . reason( $error ) );
            }
        };
        $want  = release_procedures_checksum( $context[ 'sql_dir' ] );
        if ( $want === null ) {
            report( 'FAIL', "$label: {$context['sql_dir']}/us3_procedures.sql (or a file it loads) cannot be read;"
                          . " update the us3_sql checkout first" );
            return;
        }
        $marker = instance_procedures_checksum( $conn, $db );
        if ( $marker === instance_procedures_marker( $want, instance_routines( $conn, $db ) ) ) {
            report( 'ok', "$label ($db): stored procedures are this release's" );
            $timestamp2utc_runs();
            return;
        }
        $vars = mysqli_query( $conn, "SELECT @@log_bin, @@log_bin_trust_function_creators" );
        $vars = $vars ? mysqli_fetch_row( $vars ) : [ 0, 1 ];
        $grants = mysqli_query( $conn, "SHOW GRANTS" );
        $super = false;
        while ( $grants && ( $g = mysqli_fetch_row( $grants ) ) ) {
            $super = $super || preg_match( '/GRANT (ALL PRIVILEGES|.*\bSUPER\b).* ON \*\.\*/', $g[ 0 ] );
        }
        $blocker = procedure_load_blocker( $vars[ 0 ], $vars[ 1 ], $super );
        if ( $blocker !== '' ) {
            report( 'FAIL', "$label ($db): this release's stored procedures cannot be loaded: $blocker" );
            return;
        }
        $reads = account_reads_time_zone_names( $conn, $who );
        if ( $reads === false ) {
            report_input( "$label ($db): this release's stored procedures are loaded with this instance's account, $who,"
                        . " which then defines them, and it can't read mysql.time_zone_name: timestamp2UTC() reads it,"
                        . " so every procedure that calls it would fail; " . time_zone_grants_remedy(), false );
            return;
        }
        if ( $reads !== true ) {
            report( 'FAIL', "$label ($db): could not see whether this instance's account can read mysql.time_zone_name,"
                          . " which the stored procedures need: " . reason( $reads ) );
            return;
        }
        report( 'todo', "$label ($db): load this release's stored procedures (us3_procedures.sql) and row-version"
                      . " triggers (us3_row_version_triggers.sql); local changes to them are replaced" );
        if ( !$apply ) {
            return;
        }
        $before = instance_routines( $conn, $db );
        list( $ok, $why ) = load_instance_procedures( $context[ 'cfg' ], $context[ 'sql_dir' ],
                                                      function () use ( $conn, $db, $want ) {
                                                          return instance_procedures_marker( $want, instance_routines( $conn, $db ) );
                                                      },
                                                      $context[ 'mysql_options' ] ?? '' );
        if ( !$ok ) {
            $missing = array_keys( array_diff_key( $before, instance_routines( $conn, $db ) ) );
            report( 'FAIL', "$label ($db): loading us3_procedures.sql failed"
                          . ( $missing ? "; missing now: " . implode( ', ', array_map( function ( $r ) {
                                return substr( $r, strpos( $r, ' ' ) + 1 );
                            }, $missing ) ) . "; load us3_procedures.sql by hand" : '' )
                          . ": " . reason( $why ) );
            return;
        }
        $changes++;
        report( 'done', "$label ($db): loaded this release's stored procedures"
                      . ( release_triggers_file( $context[ 'sql_dir' ] ) !== null ? ' and row-version triggers' : '' ) );
        ## Every manifest table has its columns and both triggers, live and history tables match
        $manifest = function_exists( 'row_version_manifest' ) ? row_version_manifest( $context[ 'sql_dir' ] ) : null;
        if ( $manifest !== null ) {
            $problems = row_version_problems( $conn, $db, $manifest, true, $context[ 'sql_dir' ] );
            if ( $problems ) {
                report( 'FAIL', "$label ($db): row versions incomplete after loading the triggers: " . implode( '; ', $problems ) );
            }
        }
        $timestamp2utc_runs();
    },
];
