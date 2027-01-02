<?php

## token_overlay_step on an overlay file: current values in any key order need nothing, a missing one is added.
## No database needed.

require_once dirname( __DIR__ ) . '/utility.php';
require_once dirname( __DIR__ ) . '/migrations.php';

$failures = 0;
$reports  = [];

function report( $status, $msg ) {
    global $reports;
    $reports[] = [ $status, $msg ];
}
function write_file( $path, $contents, $verify = true ) {
    file_put_contents( $path, $contents );
}
function check( $ok, $what ) {
    global $failures;
    echo ( $ok ? "ok   " : "FAIL " ) . $what . "\n";
    if ( !$ok ) {
        $failures++;
    }
}
function statuses() {
    global $reports;
    return array_map( function ( $r ) { return $r[ 0 ]; }, $reports );
}

$db   = 'uslims3_overlay';
$cfg  = [ 'dbusername' => 'ov_owner', 'dbpasswd' => 'owner-pw' ];
$want = token_overlay_values( $db, $cfg[ 'dbusername' ], $cfg[ 'dbpasswd' ] );
$dir  = sys_get_temp_dir() . '/token-overlay-' . bin2hex( random_bytes( 4 ) );
mkdir( $dir );
mkdir( "$dir/lib" );
$loader = "$dir/lib/dbinst_config_loader.php";
$export_types = function ( $keys ) use ( $loader ) {
    $map = var_export( array_fill_keys( $keys, 'string' ), true );
    file_put_contents( $loader, "<?php function us3_dbinst_config_overlay_optional_types() { return $map; }" );
};
$export_types( array_keys( $want ) );
check( !account_overlay_supported( $dir ), 'refuse an older loader before writing account settings' );
$export_types( array_merge( array_keys( $want ), [ 'web_dbusername', 'web_dbpasswd' ] ) );
check( account_overlay_supported( $dir ), 'accept an updated loader on the same host' );
$path = "$dir/$db.php";
$base = [ 'org_site' => 'x', 'dbusername' => 'ov_owner' ];
$write = function ( $values ) use ( $path ) {
    file_put_contents( $path, "<?php\nreturn " . var_export( [ 'schema_version' => 1, 'instance' => 'x', 'values' => $values ], true ) . ";\n" );
    chmod( $path, 0640 );
};
$context = [ 'instance_path' => $path ];

$write( array_merge( $base, array_reverse( $want, true ) ) );
$reports = [];
token_overlay_step( 'x', $db, $cfg, $context, true );
check( statuses() === [ 'ok' ], 'the same values in another key order are current, not a to-do' );

$partial = $want;
unset( $partial[ 'token_save_user' ] );
$write( array_merge( $base, $partial ) );
$reports = [];
token_overlay_step( 'x', $db, $cfg, $context, true );
check( statuses() === [ 'todo', 'done' ], 'a missing value is added' );
$after = read_overlay_contract( $path );
check( array_intersect_key( $after[ 'values' ], $want ) == $want, 'and the overlay then holds every value' );

exec( 'rm -rf ' . escapeshellarg( $dir ) );
echo $failures ? "$failures FAILED\n" : "all passed\n";
exit( $failures ? 1 : 0 );
