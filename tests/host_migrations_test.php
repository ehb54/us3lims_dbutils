<?php

## The host_web_credentials and host_operator_list migrations, and uslims_permissions.php's refusal of unusable
## PAM names. Never point it at a real server.
##
## env SRC_SOCK: a throwaway server's socket, root reachable without a password; it also listens on 3306
##     (or HM_HOST/HM_PORT/HM_USER/HM_PASS for a TCP server)
##     US3_SQL_DIR: us3_sql, for the people table

$repo = dirname( __DIR__ );
require_once "$repo/utility.php";
require_once "$repo/migrations.php";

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
function report_text() {
    global $reports;
    return implode( "\n", array_map( function ( $r ) { return "[{$r[0]}] {$r[1]}"; }, $reports ) );
}
function confirm( $question ) {
    return true;
}
function backup_append_target( $path, $label ) {
    global $backups;
    $copy = $path . '.bak';
    if ( is_file( $path ) ) {
        copy( $path, $copy );
        return $backups[ $path ] = $copy;
    }
    return $backups[ $path ] = '(did not exist)';
}
function migration( $id ) {
    foreach ( discover_migrations() as $m ) {
        if ( $m[ 'id' ] === $id ) {
            return $m;
        }
    }
    echo "no migration $id\n";
    exit( 2 );
}
function run_it( $id, $apply, $context ) {
    global $reports;
    $reports = [];
    migration( $id )[ 'run' ]( null, 'gfac', $apply, $context );
}

$work = sys_get_temp_dir() . '/hostmig-' . bin2hex( random_bytes( 4 ) );
mkdir( "$work/home/lims", 0700, true );
mkdir( "$work/www/common", 0700, true );

## ---- web credential file
$ini = "$work/home/lims/.us3lims.ini";
file_put_contents( $ini, "[gfac]\nuser = \"gfac\"\npassword = \"gfacpw\"\n[newus3]\npassword = \"newpw\"\n[globalstats]\nuser = \"stats\"\npassword = \"statspw\"\n[grants]\npassword = \"HOSTONLY\"\n[root]\npassword = \"ROOTONLY\"\n" );
chmod( $ini, 0644 );
$web = "$work/home/lims/.us3lims-web.ini";
$ctx = [ 'us3_home' => "$work/home", 'wwwpath' => "$work/www", 'web_group' => 'nogroupx' ];

run_it( 'host_web_credentials', false, $ctx );
check( !is_file( $web ) && strpos( report_text(), '[todo]' ) !== false, 'web credentials: a dry run lists the work and writes nothing', report_text() );
## A restorecon that records what it was asked to label, ahead of any real one
$bin = "$work/bin";
mkdir( $bin );
file_put_contents( "$bin/restorecon", "#!/bin/sh\necho \"$*\" >> $work/restorecon.log\n" );
chmod( "$bin/restorecon", 0755 );
$path0 = getenv( 'PATH' );
putenv( "PATH=$bin:$path0" );
run_it( 'host_web_credentials', true, $ctx );
putenv( "PATH=$path0" );
check( trim( (string) @file_get_contents( "$work/restorecon.log" ) ) === $web, 'web credentials: the new file is given its SELinux file context', (string) @file_get_contents( "$work/restorecon.log" ) );
$text = (string) @file_get_contents( $web );
check( is_file( $web ) && ( fileperms( $web ) & 0777 ) === 0640, 'web credentials: the file is made with mode 0640', sprintf( '%o', @fileperms( $web ) ) );
$parsed = parse_ini_file( $web, true );
check( isset( $parsed[ 'gfac' ][ 'password' ] ) && $parsed[ 'gfac' ][ 'password' ] === 'gfacpw'
       && isset( $parsed[ 'globalstats' ][ 'password' ] ) && $parsed[ 'globalstats' ][ 'password' ] === 'statspw', 'web credentials: gfac and globalstats are copied', $text );
check( strpos( $text, 'HOSTONLY' ) === false && strpos( $text, 'ROOTONLY' ) === false && !isset( $parsed[ 'grants' ] ) && !isset( $parsed[ 'root' ] ),
       'web credentials: the grants and root sections stay out of the web file', $text );
check( ( fileperms( $ini ) & 0777 ) === 0644, 'web credentials: the host file is left as it was (a documented operator step)' );
if ( function_exists( 'posix_geteuid' ) && posix_geteuid() === 0 ) {
    chown( $ini, 4242 );
    unlink( $web );
    run_it( 'host_web_credentials', true, $ctx );
    check( fileowner( $web ) === 4242, 'web credentials: the file belongs to the host file\'s owner, as the roles make it', (string) fileowner( $web ) );
}
file_put_contents( $web, "marker\n" );
run_it( 'host_web_credentials', true, $ctx );
check( file_get_contents( $web ) === "marker\n" && strpos( report_text(), '[ok]' ) !== false, 'web credentials: a rerun leaves an existing file alone', report_text() );

unlink( $web );
file_put_contents( $ini, "[newus3]\npassword = \"newpw\"\n" );
run_it( 'host_web_credentials', true, $ctx );
check( !is_file( $web ) && strpos( report_text(), '[FAIL]' ) !== false, 'web credentials: a host file with no gfac password makes nothing and says so', report_text() );

## ---- host operator list
$host = getenv( 'HM_HOST' ) ?: 'localhost';
$port = (int) ( getenv( 'HM_PORT' ) ?: 0 );
$user = getenv( 'HM_USER' ) ?: 'root';
$pass = getenv( 'HM_PASS' ) ?: '';
$sock = getenv( 'SRC_SOCK' ) ?: null;
$sql_dir = getenv( 'US3_SQL_DIR' );
mysqli_report( MYSQLI_REPORT_OFF );
$root = $port ? mysqli_connect( $host, $user, $pass, '', $port ) : mysqli_connect( $host, $user, $pass, '', 0, $sock ); // NOSONAR throwaway server
if ( !$root || !$sql_dir ) {
    echo "skipped the operator list tests: no throwaway server or US3_SQL_DIR\n";
    echo $failures ? "FAILURES\n" : "passed\n";
    exit( $failures ? 1 : 0 );
}
$mk = function ( $db, $levels ) use ( $root ) {
    mysqli_query( $root, "DROP DATABASE IF EXISTS $db" );
    mysqli_query( $root, "CREATE DATABASE $db" );
    mysqli_query( $root, "CREATE TABLE $db.people ( personID INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(63), userlevel INT )" );
    foreach ( $levels as $email => $level ) {
        mysqli_query( $root, "INSERT INTO $db.people ( email, userlevel ) VALUES ( '$email', $level )" );
    }
};
$mk( 'uslims3_hm1', [ 'Op@Example.org' => 5, 'user@example.org' => 1, 'admin@example.org' => 4 ] );
$mk( 'uslims3_hm2', [ 'op@example.org' => 5, 'second@example.org' => 5 ] );
$cfgs = [];
foreach ( [ 'uslims3_hm1', 'uslims3_hm2' ] as $d ) {
    $cfgs[ $d ] = [ 'dbhost' => $host . ( $port ? '' : '' ), 'dbusername' => $user, 'dbpasswd' => $pass, 'dbname' => $d ];
}
if ( $port ) {
    ini_set( 'mysqli.default_port', (string) $port );
}
if ( $sock ) {
    ini_set( 'mysqli.default_socket', $sock );
}
$gc = "$work/www/common/global_config.php";
file_put_contents( $gc, "<?php\n\$global_site_admin_email = 'a@example.org';\n?>\n" );
$ctx = [ 'wwwpath' => "$work/www", 'instance_configs' => $cfgs ];

run_it( 'host_operator_list', false, $ctx );
check( strpos( (string) file_get_contents( $gc ), 'host_operators' ) === false && strpos( report_text(), 'op@example.org' ) !== false,
       'operator list: a dry run names the level 5 accounts of every instance and writes nothing', report_text() );
run_it( 'host_operator_list', true, $ctx );
$vars = config_vars( $gc );
check( ( $vars[ 'host_operators' ] ?? null ) === [ 'op@example.org', 'second@example.org' ],
       'operator list: written once, lower case, only level 5, from both instances', var_export( $vars, true ) );
check( ( $vars[ 'global_site_admin_email' ] ?? '' ) === 'a@example.org' && substr( rtrim( (string) file_get_contents( $gc ) ), -2 ) === '?>',
       'operator list: the rest of global_config.php is kept and the file still ends in its tag' );
$before = file_get_contents( $gc );
run_it( 'host_operator_list', true, $ctx );
check( file_get_contents( $gc ) === $before, 'operator list: a rerun changes nothing', report_text() );

file_put_contents( $gc, "<?php\n\$host_operators = array( 'chosen@example.org' );\n" );
run_it( 'host_operator_list', true, $ctx );
check( strpos( (string) file_get_contents( $gc ), 'second@example.org' ) === false, 'operator list: a list the operator set is never replaced', report_text() );

file_put_contents( $gc, "<?php\n" );
$mk( 'uslims3_hm1', [ 'user@example.org' => 1 ] );
$mk( 'uslims3_hm2', [ 'admin@example.org' => 4 ] );
run_it( 'host_operator_list', true, $ctx );
check( strpos( (string) file_get_contents( $gc ), 'host_operators' ) === false && strpos( report_text(), '[todo]' ) !== false,
       'operator list: with no level 5 account nothing is written and the operator is told', report_text() );

$cfgs[ 'uslims3_hm2' ][ 'dbpasswd' ] = 'wrong-password';
if ( $pass === '' ) {
    $cfgs[ 'uslims3_hm2' ][ 'dbusername' ] = 'nobody_here';
}
$ctx[ 'instance_configs' ] = $cfgs;
$mk( 'uslims3_hm1', [ 'op@example.org' => 5 ] );
run_it( 'host_operator_list', true, $ctx );
check( strpos( (string) file_get_contents( $gc ), 'host_operators' ) === false && strpos( report_text(), '[FAIL]' ) !== false,
       'operator list: an instance that cannot be read stops the write, so the list is never partial', report_text() );

foreach ( [ 'uslims3_hm1', 'uslims3_hm2' ] as $d ) {
    mysqli_query( $root, "DROP DATABASE IF EXISTS $d" );
}

## ---- uslims_permissions.php: a name that could reach a service account is skipped
$src = (string) file_get_contents( "$repo/uslims_permissions.php" );
preg_match( '/function pam_name_usable\(.*?\n}\n/s', $src, $m );
$system_user_list = [ 'root' ];
function is_system_user( $user ) {
    global $system_user_list;
    return in_array( $user, $system_user_list ) || preg_match( '/_(sec|user)$/', $user );
}
eval( $m[ 0 ] ?? '' );
foreach ( [ 'u102', 'jane.doe@uni.edu', 'a_b-c+d|e' ] as $ok ) {
    check( function_exists( 'pam_name_usable' ) && pam_name_usable( $ok ), "permissions: '$ok' is a usable PAM name" );
}
foreach ( [ "x' OR '1'='1", "a'@'%' IDENTIFIED BY 'pw", 'us3php', 'GFAC', 'root', 'uslims3_x_web', 'foo_sec', '', ' lead', str_repeat( 'a', 64 ), "a\nb", 'a`b' ] as $bad ) {
    check( function_exists( 'pam_name_usable' ) && !pam_name_usable( $bad ), 'permissions: ' . var_export( substr( $bad, 0, 30 ), true ) . ' is refused' );
}

exec( 'rm -rf ' . escapeshellarg( $work ) );
echo $failures ? "$failures FAILURES\n" : "passed\n";
exit( $failures ? 1 : 0 );
