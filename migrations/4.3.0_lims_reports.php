<?php
## Creates one instance's LIMS report tables (us3_sql us3_lims_reports.sql): the request record and the
## immutable report the run-compare plugin publishes. Existing tables and rows are not changed.
require_once dirname( __DIR__ ) . '/lims_reports.php';

return [
    'id'            => 'lims_reports',
    'since_version' => '4.3.0',
    'scope'         => 'instance',
    'description'   => 'Creates the LIMS report request and report tables in each instance database.',
    'run'           => function ( $conn, $db, $apply, $context ) {
        global $changes;

        $label = $context[ 'label' ];
        if ( in_array( 'us3_lims_reports.sql', $context[ 'sql_missing' ] ?? [], true ) ) {
            return;
        }
        $sql_file = $context[ 'sql_dir' ] . '/us3_lims_reports.sql';
        if ( !is_file( $sql_file ) ) {
            report( 'FAIL', "$label: $sql_file not found; update the us3_sql checkout first" );
            return;
        }
        $state = lims_reports_state( $conn, $db, $sql_file );
        if ( $state === null ) {
            report( 'FAIL', "$label ($db): could not read the LIMS report tables: " . reason( mysqli_error( $conn ) ) );
            return;
        }
        if ( $state === 'present' ) {
            report( 'ok', "$label ($db): LIMS report tables exist" );
            return;
        }
        if ( $state === 'outdated' ) {
            $problems = lims_reports_problems( $conn, $db, $sql_file ) ?: [ 'a trigger is on the wrong event' ];
            report( 'FAIL', "$label ($db): the LIMS report tables do not match this release's definition (" . implode( '; ', array_slice( $problems, 0, 5 ) )
                          . "), which an earlier draft leaves behind; nothing was changed, and they need a developer's attention" );
            return;
        }
        if ( $state === 'partial' ) {
            report( 'todo', "$label ($db): complete the LIMS report tables and their triggers" );
        } else {
            report( 'todo', "$label ($db): create the LIMS report tables" );
        }
        if ( !$apply ) {
            return;
        }
        $errors = lims_reports_ensure( $conn, $db, $sql_file );
        if ( $errors ) {
            report( 'FAIL', "$label ($db): " . implode( '; ', $errors ) );
            return;
        }
        $changes++;
        $after = lims_reports_state( $conn, $db, $sql_file );
        if ( $after !== 'present' ) {
            report( 'FAIL', "$label ($db): the LIMS report tables are '$after' after the create" );
            return;
        }
        report( 'done', "$label ($db): created the LIMS report tables" );
    },
];
