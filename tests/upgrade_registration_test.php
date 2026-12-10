<?php

## Every instance-scope migration is run by uslims_upgrade.php, and the report results column is added
## before the stored procedures are loaded. Static: needs no database. Run by tests/in-container.sh.

$repo = dirname( __DIR__ );
$failures = 0;
function check( $ok, $what ) {
    global $failures;
    echo ( $ok ? "ok   " : "FAIL " ) . $what . "\n";
    if ( !$ok ) {
        $failures++;
    }
}

$upgrade = file_get_contents( "$repo/uslims_upgrade.php" );
preg_match_all( '/run_instance_migrations\(.*?\[([^\]]*)\]\s*\)/s', $upgrade, $calls );
$run = [];
foreach ( $calls[ 1 ] as $list ) {
    preg_match_all( "/'([a-z0-9_]+)'/", $list, $ids );
    $run = array_merge( $run, $ids[ 1 ] );
}
foreach ( glob( "$repo/migrations/*.php" ) as $file ) {
    $migration = require_once $file;
    if ( ( $migration[ 'scope' ] ?? '' ) === 'instance' ) {
        check( in_array( $migration[ 'id' ], $run, true ), "uslims_upgrade.php runs the instance migration {$migration['id']}" );
    }
}
$results = array_search( 'gmp_report_results', $run, true );
$procedures = array_search( 'instance_procedures', $run, true );
check( $results !== false && $procedures !== false && $results < $procedures, "autoflowGMPReport.results is added before the stored procedures are loaded" );
echo $failures ? "$failures FAILED\n" : "upgrade_registration: all passed\n";
exit( $failures ? 1 : 0 );
