<?php

## The account the upgrade takes the web code to run as, from the PHP-FPM pool file. No database needed.

require_once dirname( __DIR__ ) . '/utility.php';

$failures = 0;
function check( $ok, $what ) {
    global $failures;
    echo ( $ok ? "ok   " : "FAIL " ) . $what . "\n";
    $failures += $ok ? 0 : 1;
}
function pool( $text ) {
    $f = tempnam( sys_get_temp_dir(), 'pool' );
    file_put_contents( $f, $text );
    return $f;
}

$roles = pool( "[www]\n;user = nobody\nuser = us3\ngroup = apache\nlisten = /run/php-fpm/www.sock\n" );
check( php_fpm_pool_account( [ $roles ] ) === [ 'us3', 'apache' ], 'the roles pool: user us3, group apache' );

$user_only = pool( "[www]\nuser = www-data\n" );
check( php_fpm_pool_account( [ $user_only ] ) === [ 'www-data', '' ], 'a pool with no group gives none' );

$none = pool( "[www]\n;user = apache\n;group = apache\n" );
check( php_fpm_pool_account( [ $none ] ) === [ '', '' ], 'commented user and group are ignored' );
check( php_fpm_pool_account( [ $none, $roles ] ) === [ 'us3', 'apache' ], 'the first pool that sets a user decides' );
check( php_fpm_pool_account( [] ) === [ '', '' ], 'no pool file gives none' );

foreach ( [ $roles, $user_only, $none ] as $f ) {
    unlink( $f );
}
exit( $failures ? 1 : 0 );
