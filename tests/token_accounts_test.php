<?php

## The session token accounts on a fresh instance (what stage2 does) and on one upgraded in place (the
## instance_token_accounts migration): the issuer is registered and creates a session, the consumer uses a
## token but cannot create one, and a rerun is harmless. Never point it at a real server.
##
## env US3_SQL_DIR: us3_sql with the session procedures (us3_sessions.sql)
##     TOKEN_DB_PORT, TOKEN_ROOT_PW: the throwaway server on 127.0.0.1 (defaults 3306 and no password);
##     TOKEN_SKIP_SSL=1 for a mysql client that insists on TLS, as a Homebrew one does against these servers
##     run php with -d mysqli.default_port=<port> too, as the migration connects without a port

$repo = dirname( __DIR__ );
require_once "$repo/utility.php";
require_once "$repo/migrations.php";
require_once "$repo/row_versions.php";

$sql_dir = getenv( 'US3_SQL_DIR' );
$port    = (int) ( getenv( 'TOKEN_DB_PORT' ) ?: 3306 );
$rootpw  = (string) getenv( 'TOKEN_ROOT_PW' );
$failures = 0;
$changes  = 0;
$reports  = [];

function check( $ok, $what, $detail = "" ) {
    global $failures;
    echo ( $ok ? "ok   " : "FAIL " ) . $what . "\n";
    if ( !$ok ) {
        $failures++;
        if ( $detail != "" ) {
            echo "       " . str_replace( "\n", "\n       ", rtrim( $detail ) ) . "\n";
        }
    }
}
function report( $status, $msg ) {
    global $reports;
    $reports[] = [ $status, $msg ];
}
function reason( $text ) {
    return trim( (string) $text );
}
function reports_with( $status ) {
    global $reports;
    return array_values( array_filter( $reports, function ( $r ) use ( $status ) { return $r[ 0 ] === $status; } ) );
}
function report_text() {
    global $reports;
    return implode( "\n", array_map( function ( $r ) { return "[{$r[0]}] {$r[1]}"; }, $reports ) );
}
function write_file( $path, $contents ) {
    global $changes;
    file_put_contents( $path, $contents );
    $changes++;
}
function must( $h, $sql ) {
    $r = mysqli_query( $h, $sql );
    if ( !$r ) {
        echo "SETUP FAILED: " . substr( $sql, 0, 300 ) . ": " . mysqli_error( $h ) . "\n";
        exit( 2 );
    }
    return $r;
}
function sh( $cmd ) {
    exec( "( $cmd ) 2>&1", $out, $rc );
    if ( $rc !== 0 ) {
        echo "SETUP FAILED: $cmd\n" . implode( "\n", $out ) . "\n";
        exit( 2 );
    }
}
## The error number of a statement, 0 when it ran
function errno_of( $h, $sql ) {
    try {
        $r = mysqli_query( $h, $sql );
        if ( $r instanceof mysqli_result ) {
            mysqli_free_result( $r );
        }
        while ( mysqli_more_results( $h ) && mysqli_next_result( $h ) ) {
            $x = mysqli_use_result( $h );
            if ( $x ) {
                mysqli_free_result( $x );
            }
        }
        return $r ? 0 : mysqli_errno( $h );
    } catch ( mysqli_sql_exception $e ) {
        return (int) $e->getCode();
    }
}
function status_of( $h, $sql ) {
    $r = mysqli_query( $h, $sql );
    $row = $r ? mysqli_fetch_row( $r ) : null;
    if ( $r ) {
        mysqli_free_result( $r );
        while ( mysqli_more_results( $h ) && mysqli_next_result( $h ) ) {
        }
    }
    return $row ? (int) $row[ 0 ] : null;
}

if ( !$sql_dir || !is_readable( "$sql_dir/us3_sessions.sql" ) ) {
    echo "skipped: US3_SQL_DIR must name us3_sql with us3_sessions.sql\n";
    exit( 0 );
}

$root = mysqli_connect( '127.0.0.1', 'root', $rootpw, '', $port );   // NOSONAR a throwaway test server's root
$tag  = 'tokt' . getmypid();
$GUID = '11111111-2222-4333-8444-555555555555';
$made = [ 'dbs' => [], 'users' => [] ];
register_shutdown_function( function () use ( $root, &$made, $tag ) {
    @unlink( sys_get_temp_dir() . "/$tag-home/.my.cnf" );
    @rmdir( sys_get_temp_dir() . "/$tag-home" );
    foreach ( $made[ 'dbs' ] as $d ) {
        mysqli_query( $root, "DROP DATABASE IF EXISTS `$d`" );
    }
    foreach ( $made[ 'users' ] as $u ) {
        foreach ( [ 'localhost', '%' ] as $host ) {
            mysqli_query( $root, "DROP USER IF EXISTS '$u'@'$host'" );
        }
    }
} );

## A scratch instance: the release's schema, procedures and triggers, an owner account and one analyst
function make_instance( $name, $drop_tokens ) {
    global $root, $sql_dir, $port, $rootpw, $made, $GUID;
    $db = "{$name}_db";
    $made[ 'dbs' ][] = $db;
    $made[ 'users' ][] = "{$name}_own";
    foreach ( [ 'tokiss', 'toksave' ] as $r ) {
        $made[ 'users' ][] = "{$name}_own_$r";
    }
    must( $root, "DROP DATABASE IF EXISTS `$db`" );
    must( $root, "CREATE DATABASE `$db`" );
    foreach ( [ 'us3.sql', 'us3_procedures.sql', 'us3_counter_reset.sql', 'us3_row_version_triggers.sql' ] as $file ) {
        sh( 'cd ' . escapeshellarg( $sql_dir ) . " && MYSQL_PWD=" . escapeshellarg( $rootpw )
            . " mysql --no-defaults -h127.0.0.1 -P$port -uroot $db < $file" );
    }
    must( $root, "CREATE USER IF NOT EXISTS '{$name}_own'@'%' IDENTIFIED BY 'owner-pw'" );
    must( $root, "GRANT ALL ON `$db`.* TO '{$name}_own'@'%'" );
    must( $root, "INSERT INTO `$db`.people ( personID, personGUID, email, password, activated, userlevel, gmpReviewerRole, userNamePAM, account_enabled )
                  VALUES ( 2, '$GUID', 'a@example.org', MD5( 'pw' ), 1, 4, 'NONE', 'a', 1 )" );
    if ( $drop_tokens ) {
        must( $root, "DROP TRIGGER IF EXISTS `$db`.people_ends_sessions_on_update" );
        must( $root, "DROP TRIGGER IF EXISTS `$db`.people_ends_sessions_on_delete" );
        must( $root, "DROP TABLE `$db`.authSession" );
        must( $root, "DROP TABLE `$db`.authSessionIssuer" );
    }
    return $db;
}

## What the two accounts can and cannot do
function check_accounts( $db, $owner, $label ) {
    global $root, $port, $GUID;
    $names = token_account_names( $owner );
    $iss_pw = token_account_password( 'issuer', $db, 'owner-pw' );
    $con_pw = token_account_password( 'consumer', $db, 'owner-pw' );
    $reg = mysqli_fetch_all( must( $root, "SELECT dbUser FROM `$db`.authSessionIssuer" ), MYSQLI_NUM );
    check( $reg === [ [ $names[ 'issuer' ] ] ], "$label: only the issuer is registered", var_export( $reg, true ) );

    $iss = @mysqli_connect( '127.0.0.1', $names[ 'issuer' ], $iss_pw, $db, $port );
    $con = @mysqli_connect( '127.0.0.1', $names[ 'consumer' ], $con_pw, $db, $port );
    check( (bool) $iss && (bool) $con, "$label: both accounts connect with the derived passwords" );
    if ( !$iss || !$con ) {
        return;
    }
    $token = bin2hex( random_bytes( 32 ) );
    check( status_of( $iss, "CALL create_session_for( '$GUID', '$token', 'oidc', 600 )" ) === 0,
           "$label: the issuer creates a session" );
    check( errno_of( $con, "CALL get_user_info( '$GUID', '$token' )" ) === 0, "$label: the consumer uses the token" );
    check( errno_of( $con, "CALL get_person_info( '$GUID', '$token', 2 )" ) === 0, "$label: the consumer reads the person's own record, as the save executable does" );
    check( errno_of( $con, "SELECT last_error()" ) === 0 && errno_of( $con, "SELECT last_errno()" ) === 0, "$label: the consumer reads the last error, as its database layer does after a refusal" );
    check( errno_of( $con, "SELECT last_debug()" ) === 1370, "$label: but no other function (1370)" );
    check( errno_of( $con, "CALL renew_session( '$GUID', '$token' )" ) === 0, "$label: the consumer renews it" );
    $other = bin2hex( random_bytes( 32 ) );
    check( errno_of( $con, "CALL create_session_for( '$GUID', '$other', 'oidc', 600 )" ) === 1370,
           "$label: the consumer cannot call create_session_for (1370)" );
    check( errno_of( $con, "CALL create_session( '$GUID', 'pw', '$other', 600 )" ) === 1370,
           "$label: nor create_session (1370)" );
    $n = mysqli_fetch_row( must( $root, "SELECT COUNT(*) FROM `$db`.authSession WHERE tokenHash = SHA2( '$other', 256 )" ) );
    check( (int) $n[ 0 ] === 0, "$label: the consumer made no session" );
    check( errno_of( $con, "SELECT 1 FROM authSession LIMIT 1" ) !== 0, "$label: the consumer has no table access" );
    check( errno_of( $con, "CALL end_session( '$GUID', '$token' )" ) === 0, "$label: the consumer ends the session" );
    mysqli_close( $iss );
    mysqli_close( $con );
}

## Fresh install: the tables came with us3.sql; stage2 applies the accounts
$fresh = make_instance( "{$tag}f", false );
$err   = apply_token_accounts( $root, $fresh, "{$tag}f_own", 'owner-pw' );
check( $err === '', 'fresh: the accounts are made', $err );
check_accounts( $fresh, "{$tag}f_own", 'fresh' );
$err = apply_token_accounts( $root, $fresh, "{$tag}f_own", 'owner-pw' );
check( $err === '', 'fresh: a rerun succeeds', $err );
check_accounts( $fresh, "{$tag}f_own", 'fresh rerun' );
check( strpos( apply_token_accounts( $root, $fresh, "{$tag}f_own", 'owner-pw' ), 'pw' ) === false, 'fresh: no error text carries a password' );

## Upgrade in place: an instance without the tables
$up   = make_instance( "{$tag}u", true );
$conn = mysqli_connect( '127.0.0.1', "{$tag}u_own", 'owner-pw', $up, $port );
$cfg  = [ 'dbhost' => '127.0.0.1', 'dbusername' => "{$tag}u_own", 'dbpasswd' => 'owner-pw', 'dbname' => $up ];
$context = [ 'label' => $up, 'cfg' => $cfg, 'sql_dir' => $sql_dir, 'sql_missing' => [] ];
putenv( 'DBPW=' . $rootpw );
if ( getenv( 'TOKEN_SKIP_SSL' ) ) {
    $home = sys_get_temp_dir() . "/$tag-home";
    @mkdir( $home );
    file_put_contents( "$home/.my.cnf", "[client]\nskip-ssl\n" );
    putenv( "HOME=$home" );
}
putenv( "MYSQL_TCP_PORT=$port" );   // the mysql client the migration runs
$migration = null;
foreach ( discover_migrations() as $m ) {
    if ( $m[ 'id' ] === 'instance_token_accounts' ) {
        $migration = $m;
    }
}
check( $migration !== null, 'the migration is discovered' );
check( in_array( 'authSession', session_token_tables(), true ), 'the tables are in-place additions' );

## The schema check leaves the missing session tables to this migration
$mismatch = instance_schema_mismatches( $conn, $up, release_instance_schema( $sql_dir ), session_token_tables() );
check( is_array( $mismatch ) && !preg_grep( '/authSession/', $mismatch ), 'the schema check ignores the session tables', var_export( $mismatch, true ) );

$reports = [];
$migration[ 'run' ]( $conn, $up, false, $context );
check( count( reports_with( 'todo' ) ) === 2, 'a dry run lists the tables and the accounts as todo', report_text() );
$gone = mysqli_query( $root, "SHOW TABLES FROM `$up` LIKE 'authSession%'" );
check( mysqli_num_rows( $gone ) === 0, 'and creates nothing' );

$reports = [];
$migration[ 'run' ]( $conn, $up, true, $context );
check( !reports_with( 'FAIL' ), 'applying reports no failure', report_text() );
check( mysqli_num_rows( mysqli_query( $root, "SHOW TABLES FROM `$up` LIKE 'authSession%'" ) ) === 2, 'the session tables exist' );
check_accounts( $up, "{$tag}u_own", 'upgrade' );

$reports = [];
$migration[ 'run' ]( $conn, $up, true, $context );
check( !reports_with( 'todo' ) && !reports_with( 'FAIL' ) && !reports_with( 'done' ), 'a rerun finds nothing to do', report_text() );

## A stale marker makes the accounts again, harmlessly
must( $conn, "UPDATE _dbutils_token_accounts SET checksum = 'stale'" );
$reports = [];
$migration[ 'run' ]( $conn, $up, true, $context );
check( count( reports_with( 'done' ) ) === 1 && !reports_with( 'FAIL' ), 'a stale marker makes them again', report_text() );
check_accounts( $up, "{$tag}u_own", 'upgrade rerun' );

## A consumer wrongly registered is removed
must( $root, "INSERT INTO `$up`.authSessionIssuer ( dbUser ) VALUES ( '{$tag}u_own_toksave' )" );
must( $conn, "UPDATE _dbutils_token_accounts SET checksum = 'stale'" );
$migration[ 'run' ]( $conn, $up, true, $context );
check_accounts( $up, "{$tag}u_own", 'unregistered consumer' );

## The overlay gets the accounts' credentials: written once, mode 0640, matching what the accounts accept, never reported
$ovdir = sys_get_temp_dir() . "/$tag-overlay";
@mkdir( $ovdir );
$overlay = "$ovdir/$up.php";
file_put_contents( $overlay, "<?php\nreturn " . var_export( [ 'schema_version' => 1, 'instance' => $up,
    'values' => [ 'dbname' => $up, 'dbusername' => "{$tag}u_own", 'dbpasswd' => 'owner-pw' ] ], true ) . ";\n" );
chmod( $overlay, 0644 );
$ctx = $context + [ 'instance_path' => $overlay ];
must( $conn, "UPDATE _dbutils_token_accounts SET checksum = 'stale'" );
$reports = [];
$migration[ 'run' ]( $conn, $up, false, $ctx );
$dry = ( include $overlay )[ 'values' ];
check( !isset( $dry[ 'token_save_password' ] ), 'a dry run leaves the overlay alone' );
$reports = [];
$migration[ 'run' ]( $conn, $up, true, $ctx );
$ov = ( include $overlay )[ 'values' ];
$want = token_overlay_values( $up, "{$tag}u_own", 'owner-pw' );
check( array_intersect_key( $ov, $want ) === $want && $ov[ 'dbpasswd' ] === 'owner-pw', 'the overlay has the four values and keeps the rest', var_export( array_keys( $ov ), true ) );
check( ( fileperms( $overlay ) & 0777 ) === 0640, 'the overlay is mode 0640', decoct( fileperms( $overlay ) & 0777 ) );
$a = @mysqli_connect( '127.0.0.1', $ov[ 'lims_token_issuer_user' ], $ov[ 'lims_token_issuer_password' ], $up, $port );
$b = @mysqli_connect( '127.0.0.1', $ov[ 'token_save_user' ], $ov[ 'token_save_password' ], $up, $port );
check( (bool) $a && (bool) $b, 'the credentials in the overlay connect to the accounts' );
check( strpos( report_text(), $want[ 'token_save_password' ] ) === false && strpos( report_text(), $want[ 'lims_token_issuer_password' ] ) === false
       && strpos( report_text(), 'owner-pw' ) === false, 'the report carries no password' );
$before = file_get_contents( $overlay );
$reports = [];
$migration[ 'run' ]( $conn, $up, true, $ctx );
check( file_get_contents( $overlay ) === $before && !reports_with( 'todo' ), 'a rerun leaves the overlay as it is', report_text() );
unlink( $overlay );
file_put_contents( "$ovdir/legacy.php", "<?php\n\$dbname = 'x';\n" );
$reports = [];
$migration[ 'run' ]( $conn, $up, true, $ctx + [ 'instance_path' => "$ovdir/legacy.php" ] );
check( !reports_with( 'FAIL' ) && strpos( report_text(), 'not a base+overlay' ) !== false, 'a legacy configuration gets a note', report_text() );
@unlink( "$ovdir/legacy.php" );
@rmdir( $ovdir );

## No root password: said, not guessed
putenv( 'DBPW' );
must( $conn, "UPDATE _dbutils_token_accounts SET checksum = 'stale'" );
$reports = [];
$migration[ 'run' ]( $conn, $up, true, $context );
check( count( reports_with( 'FAIL' ) ) === 1 && strpos( report_text(), 'DBPW' ) !== false, 'no root password in DBPW is reported', report_text() );

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
