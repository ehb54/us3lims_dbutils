<?php
## Adds autoflowGMPReport.results, the GMP report's results as JSON (us3_sql us3.sql), to an
## instance in place. Done when the column exists. Reports already stored keep it NULL.
require_once dirname( __DIR__ ) . '/gmp_report_results.php';

return [
    'id'            => 'gmp_report_results',
    'since_version' => '4.3.0',
    'scope'         => 'instance',
    'description'   => 'Adds the results JSON column to autoflowGMPReport.',
    'run'           => function ( $conn, $db, $apply, $context ) {
        global $changes;

        $label = $context[ 'label' ];
        $state = gmp_report_results_state( $conn, $db );
        if ( $state === null ) {
            report( 'FAIL', "$label ($db): could not read autoflowGMPReport's columns: " . reason( mysqli_error( $conn ) ) );
            return;
        }
        if ( $state === 'no_table' ) {
            report( 'FAIL', "$label ($db): has no autoflowGMPReport table; it is not on this release's schema" );
            return;
        }
        if ( $state === 'present' ) {
            report( 'ok', "$label ($db): autoflowGMPReport has its results column" );
            return;
        }

        report( 'todo', "$label ($db): add autoflowGMPReport.results (JSON)" );
        if ( !$apply ) {
            return;
        }
        $error = gmp_report_results_add( $conn, $db );
        if ( $error !== null ) {
            report( 'FAIL', "$label ($db): could not add autoflowGMPReport.results: " . reason( $error ) );
            return;
        }
        $changes++;
        report( 'done', "$label ($db): added autoflowGMPReport.results" );
    },
];
