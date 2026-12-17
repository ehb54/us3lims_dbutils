<?php

## Report failed connections and queries as values, not exceptions (PHP
## 8.1+), matching uslims_jobs.php/uslims_upgrade.php/gridctl_bootstrap.php.
mysqli_report( MYSQLI_REPORT_OFF );

### users that can not be modified
$system_user_list = [
    "gfac"
    ,"new_us3user"
    ,"us3_notice"
    ,"us3php"
    ,"root"
    ]
    ;
###

$self = __FILE__;

require "utility.php";

$notes = <<<__EOD
usage: $self {options} {db_config_file}

Utility for managing PAM authentication, USERS and GRANTS
must be run with root privileges

Options

--help                        : print this information and exit

--user username               : user (can be included multiple times)
--all-users                   : all existing users
--system-users                : include system process users (by default these are excluded; can not be modified)

--list                        : list users    
--list-grants                 : show grant information with each listed user (implies --list)
--grant-host hostname         : restrict grants to the specific host (can be included multiple times)

--pam-check                   : validate PAM is active
--pam-activate                : activate PAM
--pam-disable                 : disable PAM

--user-add                    : add user(s)
--user-delete                 : delete user(s)
--add-db dbname               : add db access for the users(s), use '*' for all dbs (for sysadmins only!)
--remove-db dbname            : remove db access for the users(s)

--grant-integrity dbname      : checks grant integrity for the specified db (can be included multiple times)
--grant-integrity-fix         : fixes grant integrity for the specified dbs (requires --grant-integrity)

--gfac-grants                 : checks that each gfac account has CREATE, ALTER and INDEX on gfac, which 4.3.0's
                                uslims_upgrade.php and gridctl need (us3lims-roles grants them); exits 1 if one lacks any
--gfac-grants-fix             : grants what --gfac-grants finds missing (requires --gfac-grants)
                                neither needs PAM; an account at a host name, which MariaDB ignores, is skipped

--time-zone-grants            : checks that each account that defines, or can create, the routines of a LIMS
                                instance's database (through a global, database or database-pattern grant, or a
                                role; the instance's own account among them, as uslims_upgrade.php loads the stored
                                procedures with it) has SELECT on mysql.time_zone_name, which the routines'
                                timestamp2UTC() reads with its definer's privileges; exits 1 if one lacks it, or if
                                a routine's definer has no account or is at a host name
--time-zone-grants-fix        : grants what --time-zone-grants finds missing (requires --time-zone-grants)
                                neither needs PAM; another account at a host name, which MariaDB ignores, is skipped

--debug                       : increase debug output (can be used multiple times)


__EOD;

$u_argv = $argv;
array_shift( $u_argv ); # first element is program name

$users                = [];
$all_users            = false;
$system_users         = false;

$list                 = false;
$list_grants          = false;
$grant_host           = [];

$pam_check            = false;
$pam_activate         = false;
$pam_disable          = false;

$user_add             = false;
$user_delete          = false;
$add_db               = [];
$remove_db            = [];

$grant_integrity      = [];
$grant_integrity_fix  = false;

$gfac_grants          = false;
$gfac_grants_fix      = false;

$time_zone_grants     = false;
$time_zone_grants_fix = false;

$debug                = 0;

while( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    switch( $arg = $u_argv[ 0 ] ) {
        case "--help": {
            echo $notes;
            exit;
        }
        case "--debug": {
            array_shift( $u_argv );
            $debug++;
            break;
        }
        case "--user": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $users[] = array_shift( $u_argv );
            break;
        }
        case "--all-users": {
            array_shift( $u_argv );
            $all_users = true;
            break;
        }
        case "--system-users": {
            array_shift( $u_argv );
            $system_users = true;
            break;
        }
        case "--list": {
            array_shift( $u_argv );
            $list = true;
            break;
        }
        case "--list-grants": {
            array_shift( $u_argv );
            $list_grants = true;
            $list = true;
            break;
        }
        case "--grant-host": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $grant_host[] = array_shift( $u_argv );
            break;
        }
        case "--pam-check": {
            array_shift( $u_argv );
            $pam_check = true;
            break;
        }
        case "--pam-activate": {
            array_shift( $u_argv );
            $pam_activate = true;
            break;
        }
        case "--pam-disable": {
            array_shift( $u_argv );
            $pam_disable = true;
            break;
        }
        case "--user-add": {
            array_shift( $u_argv );
            if ( $user_add ) {
                error_exit( "ERROR: option '$arg' can only be specified once" );
            }
            $user_add = true;
            break;
        }
        case "--user-delete": {
            array_shift( $u_argv );
            if ( $user_delete ) {
                error_exit( "ERROR: option '$arg' can only be specified once" );
            }
            $user_delete = true;
            break;
        }
        case "--add-db": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $add_db[] = array_shift( $u_argv );
            break;
        }
        case "--remove-db": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $remove_db[] = array_shift( $u_argv );
            break;
        }
        case "--grant-integrity": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $grant_integrity[] = array_shift( $u_argv );
            break;
        }
        case "--grant-integrity-fix": {
            array_shift( $u_argv );
            $grant_integrity_fix = true;
            break;
        }
        case "--gfac-grants": {
            array_shift( $u_argv );
            $gfac_grants = true;
            break;
        }
        case "--gfac-grants-fix": {
            array_shift( $u_argv );
            $gfac_grants_fix = true;
            break;
        }
        case "--time-zone-grants": {
            array_shift( $u_argv );
            $time_zone_grants = true;
            break;
        }
        case "--time-zone-grants-fix": {
            array_shift( $u_argv );
            $time_zone_grants_fix = true;
            break;
        }

      default:
        error_exit( "\nUnknown option '$u_argv[0]'\n\n$notes" );
    }
}

$config_file = "db_config.php";
if ( count( $u_argv ) ) {
    $use_config_file = array_shift( $u_argv );
} else {
    $use_config_file = $config_file;
}

if ( count( $u_argv ) ) {
    echo $notes;
    exit;
}

if ( $all_users && count( $users ) ) {
    error_exit( "--all-users is mutually exclusive with --user\n\n$notes" );
}

if ( $list_grants && !$list ) {
    error_exit( "--list-grants requires --list\n\n$notes" );
}

if ( $list_grants && !($all_users || count( $users ) ) ) {
    error_exit( "--list-grants requires either --all-users or --user\n\n$notes" );
}

if ( count( $grant_host ) &&
     ( $user_add
       || $user_delete
       || $add_db
       || $remove_db ) ) {
    error_exit( "--grant-host is not currently supported for --user-add, --user-delete, --add-db and --remove-db\n\n$notes" );
}

if ( count( $grant_host ) && !$list_grants ) {
    error_exit( "--grant-host requires --list-grants\n\n$notes" );
}

if ( $user_add && $user_delete ) {
    error_exit( "--user-add & --user-delete are mutually exclusive\n\n$notes" );
}

if ( $grant_integrity_fix && !count( $grant_integrity ) ) {
    error_exit( "--grant-integrity-fix requires --grant-integrity\n\n$notes" );
}

if ( $grant_integrity && $system_users ) {
    error_exit( "--grant-integrity can not be run with --system-users\n\n$notes" );
}

if ( $gfac_grants_fix && !$gfac_grants ) {
    error_exit( "--gfac-grants-fix requires --gfac-grants\n\n$notes" );
}

if ( $gfac_grants
     && ( $list || $pam_check || $pam_activate || $pam_disable || $user_add || $user_delete
          || $add_db || $remove_db || $grant_integrity || $system_users || $time_zone_grants ) ) {
    error_exit( "--gfac-grants can not be combined with other actions\n\n$notes" );
}

if ( $time_zone_grants_fix && !$time_zone_grants ) {
    error_exit( "--time-zone-grants-fix requires --time-zone-grants\n\n$notes" );
}

if ( $time_zone_grants
     && ( $list || $pam_check || $pam_activate || $pam_disable || $user_add || $user_delete
          || $add_db || $remove_db || $grant_integrity || $system_users || $gfac_grants || count( $users ) || $all_users ) ) {
    error_exit( "--time-zone-grants can not be combined with other actions\n\n$notes" );
}

if ( $user_add && !count( $add_db ) ) {
    print "WARNING: no dbs specified, added users will have no access to any databases\n";
}

if ( !file_exists( $use_config_file ) ) {
    fwrite( STDERR, "$self:
            $use_config_file does not exist

            to fix:

            cp {$config_file}.template $use_config_file
            and edit with appropriate values
            ")
        ;
    exit(-1);
}

file_perms_must_be( $use_config_file );
require $use_config_file;

if ( !is_admin() ) {
    error_exit( "you must have administrator privileges" );
}

open_db();

## collect user info

if ( $all_users ) {
    $res = db_obj_result( $db_handle, "select distinct user from mysql.user order by user", true );

    while( $row = mysqli_fetch_array($res) ) {
        $orow = (object) $row;
        $users[] = $orow->user;
    }
}

function is_system_user( $user ) {
    global $system_user_list;
    return
        in_array( $user, $system_user_list )
        || preg_match( '/_(sec|user)$/', $user )
        ;
}

if ( !$system_users ) {
    foreach( $users as $k => $user ) {
        if ( is_system_user( $user ) ) {
            unset( $users[ $k ] );
        }
    }
}

function do_list() {
    global $users;
    global $list_grants;
    global $db_handle;
    global $grant_host;

    if ( !count( $users ) ) {
        print "no users found\n";
        exit;
    }

    $res = db_obj_result( $db_handle, "select user,host from mysql.user order by user", true );
    $fmt = " %-30s | %-30s\n";
    $len = 128;

    $user_hosts = [];
    
    while( $row = mysqli_fetch_array($res) ) {
        $orow = (object) $row;
        if ( in_array( $orow->user, $users ) ) {
            if ( !isset( $user_hosts[ $orow->user ] ) ) {
                $user_hosts[ $orow->user ] = [];
            }
            $user_hosts[ $orow->user ][] = $orow->host;
        }
    }

    echoline( "-", $len );
    print sprintf(
        $fmt
        ,"user"
        ,"hosts"
        );
    echoline( "-", $len );
        
    ksort( $user_hosts, SORT_NATURAL );

    foreach ( $user_hosts as $k => $v ) {
        sort( $v, SORT_NATURAL );
        print sprintf(
            $fmt
            ,$k
            ,implode( ", ", $v )
            );
        if ( $list_grants ) {
            echoline( "-", $len );
            $any = false;
            foreach ( $v as $host ) {
                if ( !count( $grant_host ) || in_array( $host, $grant_host ) ) {
                    $res = db_obj_result( $db_handle, "show grants for '$k'@'$host'", true, true );
                    if ( $res ) {
                        while( $row = mysqli_fetch_array($res) ) {
                            $orow = (object) $row;
                            print $row[0] . "\n";
                            $any = true;
                        }
                    }
                }
            }
            if ( !$any ) {
                print "no matching grant information found\n";
            }
            echoline( "-", $len );
        }
    }
    
    echoline( "-", $len );
}

if ( $list ) {
    do_list();
}

function check_pam( $exitonerror = true ) {
    global $db_handle;
    $res = db_obj_result( $db_handle, "show plugins", true );
    
    $pamok = false;

    if ( $res ) {
        while( $row = mysqli_fetch_array($res) ) {
            $orow = (object) $row;
            if ( $orow->Name == "pam" ) {
                $pamok = true;
                break;
            }
        }
    }

    if ( !$pamok ) {
        if ( $exitonerror ) {
            error_exit( "PAM plugin is not loaded" );
        } else {
            return false;
        }
    }

    # print "PAM plugin loaded\n";
    return true;
}

if ( $pam_activate ) {
    if ( check_pam( false ) ) {
        error_exit( "PAM is already active" );
    }
    
    {
        $f = "/etc/my.cnf.d/server_pam.cnf";

        print "checking $f\n";
        if ( file_exists( $f ) ) {
            error_exit( "$f already exists : backup or remove" );
        }

        if ( false ===
             file_put_contents( $f
                                ,"[mariadb]\n"
                                . "plugin_load_add = auth_pam\n"
             ) ) {
            error_exit( "error creating $f" );
        }
    }

    {
        $f = "/etc/pam.d/mariadb";

        print "checking $f\n";
        if ( file_exists( $f ) ) {
            error_exit( "$f already exists : backup or remove" );
        }

        if ( false ===
             file_put_contents( $f
                                ,"auth required pam_unix.so audit\n"
                                ."account required pam_unix.so audit\n"
             ) ) {
            error_exit( "error creating $f" );
        }
    }
    
    $cmds = [
        "groupadd shadow"
        ,"usermod -a -G shadow mysql"
        ,"chown root:shadow /etc/shadow"
        ,"chmod g+r /etc/shadow"
        ];

    foreach ( $cmds as $c ) {
        echo "running: $c\n";
        $res = run_cmd( $c, false );
        if ( trim( $res ) != '' ) {
            echo "command returns: $res\n";
        }
    }

    print "Restarting the db is required to activate PAM\n";
    get_yn_answer( "Restart mariadb services (make sure no processes are actively updating!)", true );
    run_cmd( "service mariadb stop" );

    # verify db stopped

    echo "Verifying db had stopped, expect a PHP Warning\n";

    $db_handle = mysqli_connect( $dbhost, $user, $passwd );
    if ( $db_handle ) {
        error_exit( "Can still connect to database, somehow it didn't stop?" );
    }

    run_cmd( "service mariadb start" );

    run_cmd( "service mariadb start" );
    # make sure db is open
    echo "verify db is running\n";
    open_db();
    echo "OK: db is running\n";
    exit();
}
        
if ( $pam_disable ) {
    error_exit(
        "Disabling PAM is not currently implemented\n\n"
        . "Steps to manually disable:\n"
        . "1. remove /etc/my.cnf.d/server_pam.cnf & /etc/pam.d/mariadb\n"
        . "2. restart the mariadb server\n"
        . "N.B. how this effects existing USERs IDENTIFIED VIA PAM has not been tested\n"
        );
}

if ( $pam_check ) {
    if ( check_pam( false ) ) {
        print "The PAM module is loaded\n";
        exit;
    } else {
        print  "The PAM module is NOT loaded\n";
        exit(-1);
    }
}

## The gfac account's privileges on gfac (gfac_grants.php, ultrascan-tickets#1406). Before
## check_pam(): a host without PAM needs them as much as one with it. SHOW GRANTS and GRANT take
## no placeholders, so the account and database names must pass is_sql_identifier() and the host
## gfac_grants_host_matchable() (localhost or IP characters only) before they are escaped and quoted.

## The hosts of the accounts named $account, from mysql.user; null if the server refuses.
function gfac_account_hosts( $account ) {
    global $db_handle;
    $stmt = mysqli_prepare( $db_handle, "SELECT host FROM mysql.user WHERE user = ? ORDER BY host" );
    if ( !$stmt || !mysqli_stmt_bind_param( $stmt, 's', $account ) || !mysqli_stmt_execute( $stmt ) ) {
        return null;
    }
    $res   = mysqli_stmt_get_result( $stmt );
    $hosts = [];
    while ( $res && $row = mysqli_fetch_row( $res ) ) {
        $hosts[] = $row[ 0 ];
    }
    return $res ? $hosts : null;
}

## 'user'@'host' for SHOW GRANTS and GRANT, from a checked account and host.
function gfac_account_spec( $account, $host ) {
    global $db_handle;
    return "'" . mysqli_real_escape_string( $db_handle, $account ) . "'@'"
        . mysqli_real_escape_string( $db_handle, $host ) . "'";
}

## The SHOW GRANTS rows for one account, as plain strings; null if the server refuses.
function gfac_grant_rows( $account, $host ) {
    global $db_handle;
    $res = mysqli_query( $db_handle, "SHOW GRANTS FOR " . gfac_account_spec( $account, $host ) ); // NOSONAR account and host are checked by do_gfac_grants() and escaped; SHOW GRANTS takes no placeholders
    if ( !$res ) {
        return null;
    }
    $rows = [];
    while ( $row = mysqli_fetch_row( $res ) ) {
        $rows[] = $row[ 0 ];
    }
    return $rows;
}

## One account: reports what it has on $db and, with $fix, grants what it lacks. True when it
## has them all at the end.
function gfac_grants_account( $account, $host, $db, $fix ) {
    global $db_handle;
    $who     = "'$account'@'$host'";
    $wanted  = gfac_grants_wanted();
    $rows    = gfac_grant_rows( $account, $host );
    if ( $rows === null ) {
        print "ERROR: $who: could not read its grants: " . mysqli_error( $db_handle ) . "\n";
        return false;
    }
    $missing = gfac_grants_missing( $rows, $db, $wanted );
    if ( !count( $missing ) ) {
        print "$who: has " . implode( ', ', $wanted ) . " on $db\n";
        return true;
    }
    if ( !$fix ) {
        print "$who: lacks " . implode( ', ', $missing ) . " on $db; --gfac-grants-fix grants them\n";
        return false;
    }
    $grant = "GRANT " . implode( ', ', $missing ) . " ON `$db`.* TO " . gfac_account_spec( $account, $host );
    if ( !mysqli_query( $db_handle, $grant ) ) { // NOSONAR the privileges are gfac_grants_wanted()'s; db, account and host are checked by do_gfac_grants() and escaped; GRANT takes no placeholders
        global $user;
        print "ERROR: $who: could not grant " . implode( ', ', $missing ) . " on $db: " . mysqli_error( $db_handle ) . "\n"
            . "       This logs in as db_config.php's \$user ('$user'), which must be MariaDB root, as the roles"
            . " write it, or an account with GRANT OPTION on $db.\n";
        return false;
    }
    $rows  = gfac_grant_rows( $account, $host );
    $still = $rows === null ? $missing : gfac_grants_missing( $rows, $db, $wanted );
    if ( count( $still ) ) {
        print "ERROR: $who: granted, but still lacks " . implode( ', ', $still ) . " on $db\n";
        return false;
    }
    print "$who: granted " . implode( ', ', $missing ) . " on $db\n";
    return true;
}

## Checks every gfac account the server can match and, with $fix, grants what it lacks.
## Returns the exit code: 0 when every such account has them, otherwise 1.
function do_gfac_grants( $fix, $account = 'gfac', $db = 'gfac' ) {
    global $db_handle;
    if ( !is_sql_identifier( $account ) || !is_sql_identifier( $db ) ) {
        print "ERROR: not a valid account or database name: '$account', '$db'\n";
        return 1;
    }
    $hosts = gfac_account_hosts( $account );
    if ( $hosts === null ) {
        print "ERROR: could not list the '$account' accounts: " . mysqli_error( $db_handle ) . "\n";
        return 1;
    }
    if ( !count( $hosts ) ) {
        print "ERROR: there is no '$account' account on this server\n";
        return 1;
    }
    $rc      = 0;
    $matched = 0;
    foreach ( $hosts as $host ) {
        if ( !gfac_grants_host_matchable( $host ) ) {
            print "'$account'@'$host': skipped; a host name, which the server ignores under skip-name-resolve\n";
            continue;
        }
        $matched++;
        if ( !gfac_grants_account( $account, $host, $db, $fix ) ) {
            $rc = 1;
        }
    }
    if ( !$matched ) {
        print "ERROR: no '$account' account is at a host the server can match\n";
        $rc = 1;
    }
    return $rc;
}

if ( $gfac_grants ) {
    require_once __DIR__ . "/gfac_grants.php";
    exit( do_gfac_grants( $gfac_grants_fix ) );
}

## The LIMS instances' routines and mysql.time_zone_name (time_zone_grants.php,
## ultrascan-tickets#1447). Before check_pam(), as --gfac-grants. The accounts come from the
## server, so SHOW GRANTS and GRANT, which take no placeholders, get only a user name that passes
## is_sql_identifier() and a host that passes gfac_grants_host_matchable(), escaped and quoted.

## What routine_creators() reads: the global grants (mysql.user) and the database grants
## (mysql.db) that let a grantee create routines, and the roles granted (mysql.roles_mapping);
## null if the server refuses one.
function time_zone_routine_grants() {
    global $db_handle;
    $out = [];
    foreach ( [ "SELECT User, Host FROM mysql.user WHERE Create_routine_priv = 'Y'",
                "SELECT User, Host, Db FROM mysql.db WHERE Create_routine_priv = 'Y'",
                "SELECT User, Host, Role FROM mysql.roles_mapping" ] as $query ) {
        $res = mysqli_query( $db_handle, $query );
        if ( !$res ) {
            return null;
        }
        $out[] = mysqli_fetch_all( $res );
    }
    return $out;
}

## Whether mysql.user has the account $user@$host, as written; null if the server refuses.
function time_zone_account_exists( $user, $host ) {
    global $db_handle;
    $stmt = mysqli_prepare( $db_handle, "SELECT COUNT(*) FROM mysql.user WHERE User = ? AND Host = ?" );
    if ( !$stmt || !mysqli_stmt_bind_param( $stmt, 'ss', $user, $host ) || !mysqli_stmt_execute( $stmt ) ) {
        return null;
    }
    $res = mysqli_stmt_get_result( $stmt );
    $row = $res ? mysqli_fetch_row( $res ) : null;
    return $row ? (int) $row[ 0 ] > 0 : null;
}

## [ [ db, definer ], ... ]: who defines the routines in the databases named like a LIMS
## instance's; null if the server refuses.
function time_zone_routine_definers() {
    global $db_handle;
    $res = mysqli_query( $db_handle, "SELECT DISTINCT ROUTINE_SCHEMA, DEFINER FROM information_schema.ROUTINES"
                                   . " WHERE ROUTINE_SCHEMA LIKE 'uslims3\\_%'" );
    return $res ? mysqli_fetch_all( $res ) : null;
}

## One account, as time_zone_grant_accounts() gives it: reports whether it can read
## mysql.time_zone_name and, with $fix, grants SELECT on it. True when it can at the end.
function time_zone_grants_account( array $a, $fix ) {
    global $db_handle;
    $who  = "'{$a['user']}'@'{$a['host']}'";
    $dbs  = implode( ', ', $a[ 'dbs' ] );
    $rows = gfac_grant_rows( $a[ 'user' ], $a[ 'host' ] );
    if ( $rows === null ) {
        if ( $a[ 'definer' ] && mysqli_errno( $db_handle ) == 1141 ) {
            print "ERROR: $who defines routines in $dbs but has no account on this server, so they fail"
                . " (error 1449) whatever is granted\n";
        } else {
            print "ERROR: $who: could not read its grants: " . mysqli_error( $db_handle ) . "\n";
        }
        return false;
    }
    if ( !time_zone_grant_missing( $rows ) ) {
        print "$who ($dbs): can read mysql.time_zone_name\n";
        return true;
    }
    if ( !$fix ) {
        print "$who ($dbs): can't read mysql.time_zone_name, so timestamp2UTC() fails in the routines it defines;"
            . " --time-zone-grants-fix grants SELECT on it\n";
        return false;
    }
    $grant = time_zone_grant_statement( gfac_account_spec( $a[ 'user' ], $a[ 'host' ] ) );
    if ( !mysqli_query( $db_handle, $grant ) ) { // NOSONAR a fixed privilege and table; user and host are checked by do_time_zone_grants() and escaped; GRANT takes no placeholders
        global $user;
        print "ERROR: $who: could not grant SELECT on mysql.time_zone_name: " . mysqli_error( $db_handle ) . "\n"
            . "       This logs in as db_config.php's \$user ('$user'), which must be MariaDB root, as the roles"
            . " write it, or an account with GRANT OPTION on mysql.time_zone_name.\n";
        return false;
    }
    $rows = gfac_grant_rows( $a[ 'user' ], $a[ 'host' ] );
    if ( $rows === null || time_zone_grant_missing( $rows ) ) {
        print "ERROR: $who: granted, but still can't read mysql.time_zone_name\n";
        return false;
    }
    print "$who ($dbs): granted SELECT on mysql.time_zone_name\n";
    return true;
}

## Checks every account that defines, or can create, routines in a LIMS instance's database and,
## with $fix, grants SELECT on mysql.time_zone_name where it is missing. Returns the exit code:
## 0 when every such account the server can match has it, otherwise 1.
function do_time_zone_grants( $fix ) {
    global $db_handle, $system_user_list;
    $tenants = lims_database_names( $db_handle, false, $error );
    if ( $tenants === null ) {
        print "ERROR: $error\n";
        return 1;
    }
    if ( !count( $tenants ) ) {
        print "no LIMS instance databases (uslims3_*) on this server; nothing to check\n";
        return 0;
    }
    $grants   = time_zone_routine_grants();
    $definers = $grants === null ? null : time_zone_routine_definers();
    if ( $definers === null ) {
        print "ERROR: could not read mysql.user, mysql.db, mysql.roles_mapping or information_schema.ROUTINES: "
            . mysqli_error( $db_handle ) . "\n";
        return 1;
    }
    $creators = routine_creators( $grants[ 0 ], $grants[ 1 ], $grants[ 2 ], $tenants );
    $accounts = time_zone_grant_accounts( $creators, $definers, $tenants, $system_user_list );
    if ( !count( $accounts ) ) {
        print "no account defines or can create routines in the " . count( $tenants )
            . " LIMS instance database(s); nothing to check\n";
        return 0;
    }
    $rc = 0;
    foreach ( $accounts as $who => $a ) {
        $dbs = implode( ', ', $a[ 'dbs' ] );
        ## A definer is checked before the host filter: its routines run as it, so one with no
        ## account, or at a host name the server ignores, makes them fail (error 1449).
        if ( $a[ 'definer' ] ) {
            $exists = time_zone_account_exists( $a[ 'user' ], $a[ 'host' ] );
            if ( $exists === null ) {
                print "ERROR: $who: could not look it up in mysql.user: " . mysqli_error( $db_handle ) . "\n";
                $rc = 1;
                continue;
            }
            if ( !$exists ) {
                print "ERROR: $who defines routines in $dbs but has no account on this server, so they fail"
                    . " (error 1449) whatever is granted\n";
                $rc = 1;
                continue;
            }
            if ( !gfac_grants_host_matchable( $a[ 'host' ] ) ) {
                print "ERROR: $who defines routines in $dbs but is at a host name, which the server ignores under"
                    . " skip-name-resolve, so they fail (error 1449) whatever is granted\n";
                $rc = 1;
                continue;
            }
        } elseif ( !gfac_grants_host_matchable( $a[ 'host' ] ) ) {
            print "$who: skipped; a host name, which the server ignores under skip-name-resolve\n";
            continue;
        }
        if ( !is_sql_identifier( $a[ 'user' ] ) ) {
            print "ERROR: $who ($dbs): skipped; this tool grants only to a user name"
                . " of letters, digits, _ and \$\n";
            $rc = 1;
            continue;
        }
        if ( !time_zone_grants_account( $a, $fix ) ) {
            $rc = 1;
        }
    }
    return $rc;
}

if ( $time_zone_grants ) {
    require_once __DIR__ . "/gfac_grants.php";
    require_once __DIR__ . "/time_zone_grants.php";
    exit( do_time_zone_grants( $time_zone_grants_fix ) );
}

## pam required functions below

check_pam();

## A name a person's PAM account may have: the same shape as the LIMS accepts (us3_pam_name_ok), and no service account.
function pam_name_usable( $name ) {
    $name = (string) $name;
    if ( !preg_match( '/^[A-Za-z0-9][A-Za-z0-9._@+|-]*$/', $name ) || strlen( $name ) > 63 ) {
        return false;
    }
    $lower = strtolower( $name );
    if ( in_array( $lower, [ 'root', 'mysql', 'mariadb.sys', 'us3php', 'gfac', 'lims3_admin', 'limsadmin', 'grants', 'superuser',
                             'new_us3user', 'us3_notice', 'public' ], true ) ) {
        return false;
    }
    return !preg_match( '/_(web|sec|user)$/', $lower ) && !is_system_user( $name );
}

function do_user_delete( $user ) {
    global $db_handle;
    return db_obj_result( $db_handle, "DROP USER '$user'" );
}
 
function do_user_add( $user ) {
    global $db_handle;
    return db_obj_result( $db_handle, "CREATE USER IF NOT EXISTS '$user'@'%' IDENTIFIED VIA PAM USING 'mariadb' REQUIRE SSL", true );
}

function do_db_add( $db, $user ) {
    global $db_handle;
    return db_obj_result( $db_handle, "GRANT USAGE,SELECT,INSERT,UPDATE,DELETE,EXECUTE ON $db.* TO '$user'@'%' IDENTIFIED VIA PAM USING 'mariadb' REQUIRE SSL", true );
}

function do_db_remove( $db, $user ) {
    global $db_handle;
    return db_obj_result( $db_handle, "REVOKE SELECT,INSERT,UPDATE,DELETE,EXECUTE ON $db.* from '$user'@'%'", true );
}

if ( $user_delete ) {
    foreach ( $users as $user ) {
        if ( is_system_user( $user ) ) {
            print "WARNING: not deleting system user '$user'\n";
        } else {
            print "Deleting user '$user'...";
            if ( do_user_delete( $user ) ) {
                print "user '$user' dropped\n";
            } else {
                print "WARNING: dropping user '$user' did not succeed\n";
            }
        }
    }
}

if ( $user_add ) {
    foreach ( $users as $user ) {
        print "Adding user '$user' ... ";
        if ( do_user_add( $user ) ) {
            print "user '$user' added\n";
        } else {
            print "WARNING: add user '$user' did not succeed\n";
        }
    }
}

if ( $add_db ) {
    foreach ( $users as $user ) {
        foreach ( $add_db as $db ) {
            print "adding access for user '$user' to db '$db'... ";
            if ( do_db_add( $db, $user ) ) {
                print "success\n";
            } else {
                print "WARNING: did not succeed\n";
            }

        }
    }
}

if ( $remove_db ) {
    foreach ( $users as $user ) {
        foreach ( $remove_db as $db ) {
            print "removing access for user '$user' to db '$db'... ";
            if ( do_db_remove( $db, $user ) ) {
                print "success\n";
            } else {
                print "WARNING: did not succeed\n";
            }

        }
    }
}

if ( $add_db || $remove_db ) {
    echoline( "=" );
    print "Grants after modifications\n";
    echoline( "=" );
    $list_grants = true;
    do_list();
}

function get_grants( $user, $host = '%' ) {
    global $db_handle;

    $res2 = db_obj_result( $db_handle, "show grants for '$user'@'$host'", true, true );

    # build grant info tables for user
    $grants                         = (object)[];

    $grants->usage                  = (object)[];
    $grants->usage->exists          = false;
    $grants->usage->pam             = false;
    $grants->usage->ssl             = false;
    $grants->usage->expected_format = false;

    $grants->dbs                    = (object)[];

    $grants->unknown_lines          = 0;

    if ( $res2 ) {
        while( $row2 = mysqli_fetch_array($res2) ) {
            foreach ( $row2 as $v ) {
                if ( preg_match( '/^GRANT USAGE/', $v ) ) {
                    $grants->usage->exists = true;
                    if ( preg_match( '/IDENTIFIED VIA PAM/', $v ) ) {
                        $grants->usage->pam = true;
                    }
                    if ( preg_match( '/IDENTIFIED VIA PAM/', $v ) ) {
                        $grants->usage->ssl = true;
                    }
                    if ( preg_match( '/REQUIRE SSL/', $v ) ) {
                        $grants->usage->ssl = true;
                    }
                    if ( strstr( $v, "USAGE ON *.* TO ", $v ) ) {
                        $grants->usage->expected_format = true;
                    }
                }
                else if ( preg_match( '/^GRANT SELECT, INSERT, UPDATE, DELETE, EXECUTE ON `([^`]+)`/', $v, $matches ) ) {
                    $grants->dbs->{$matches[1]} = (object)[];
                } else {
                    ++$grants->unknown_lines;
                }
            }
        }
    }

    return $grants;
}

function analyze_grants( $db, $grants, $authenticatePAM = false, $userlevel = 0 ) {

    $tofix         = (object)[];
    $tofix->errors = "";
    
    if ( $authenticatePAM && $userlevel >= 2 ) {
        if ( !$grants->usage->exists ) {
            $tofix->errors .= " Missing USAGE;";
            $tofix->add_usage = true;
        }
        if ( !isset( $grants->dbs->{$db} ) ) {
            $tofix->errors .= " Missing GRANTS;";
            $tofix->add_grants = true;
        }
    } else {
        if ( $grants->usage->exists
             && count( (array) $grants->dbs ) - ( isset( $grants->dbs->{$db} ) ? 1 : 0 ) <= 0
            ) {
            $tofix->errors .= " Has USAGE;";
            $tofix->remove_usage = true;
        }
        if ( isset( $grants->dbs->{$db} ) ) {
            $tofix->errors .= " Has GRANTS;";
            $tofix->remove_grants = true;
        }
    }

    if ( $grants->unknown_lines ) {
        $tofix->errors .= sprintf( " %3 unknown lines;", $grants->unknown_lines );
    }

    $tofix->errors = trim( $tofix->errors, "; " );

    return $tofix;
}

if ( count( $grant_integrity ) ) {

    $fmt = " %-25s | %-40s | %-13s | %-3s | %-30s\n";
    $len = 128;

    echoline( "-", $len );
    print sprintf(
        $fmt
        ,"db"
        ,"userNamePAM"
        ,"userlevel"
        ,"PAM"
        ,"issues"
        );
    echoline( "-", $len );

    foreach ( $grant_integrity as $db ) {

        $remaining_users = $users;

        $res = db_obj_result( $db_handle, "select * from $db.people", true );
        while( $row = mysqli_fetch_array($res) ) {
            $orow = (object) $row;
            
            ## defined users override people
            if ( count( $users ) && !in_array( $orow->userNamePAM, $users ) ) {
                continue;
            }

            $host = '%';

            ## A name that is not a PAM account name (it could reach a service account) is never grant-checked or fixed.
            if ( !pam_name_usable( $orow->userNamePAM ) ) {
                if ( (string) $orow->userNamePAM !== '' ) {
                    print sprintf( $fmt, $db, $orow->userNamePAM, $orow->userlevel, "-", "skipped: not a usable PAM account name" );
                }
                continue;
            }

            $remaining_users = array_diff( $remaining_users, [ $orow->userNamePAM ] );

            $tofix = analyze_grants(
                $db
                ,get_grants( $orow->userNamePAM, $host )
                ,$orow->authenticatePAM
                ,$orow->userlevel
                );

            print sprintf(
                $fmt
                ,$db
                ,$orow->userNamePAM
                ,$orow->userlevel
                ,$orow->authenticatePAM ? "Yes" : "No"
                ,empty( $tofix->errors ) ? "" : $tofix->errors
                );

            if ( $grant_integrity_fix ) {
                if ( isset( $tofix->remove_usage ) ) {
                    if ( !do_user_delete( $orow->userNamePAM ) ) {
                        print "ERRORS encounterd when trying to delete user '$user'\n";
                    }
                } else if ( isset( $tofix->remove_grants ) ) {
                    if ( !do_db_remove( $db, $orow->userNamePAM ) ) {
                        print "ERRORS encounterd when trying to remove user '$user' from db '$db'\n";
                    }
                }

                if ( isset( $tofix->add_usage ) ) {
                    if ( !do_user_add( $orow->userNamePAM ) ) {
                        print "ERRORS encounterd when trying to add user '$user'\n";
                    }
                }
                if ( isset( $tofix->add_grants ) ) {
                    if ( !do_db_add( $db, $orow->userNamePAM ) ) {
                        print "ERRORS encounterd when trying to add user '$user' to db '$db'\n";
                    }
                }
            }
        }
        foreach ( $remaining_users as $user ) {
            if ( !pam_name_usable( $user ) ) {
                print "not touching '$user': not a usable PAM account name\n";
                continue;
            }
            # these are not in the people table for the db
            # silently remove the grants
            $host = '%';

            $grants = get_grants( $user, $host );

            $tofix = analyze_grants(
                $db
                ,get_grants( $user, $host )
                );

            print sprintf(
                $fmt
                ,$db
                ,$user
                ,"not in people"
                ,"No"
                ,empty( $tofix->errors ) ? "" : $tofix->errors
                );

            if ( $grant_integrity_fix ) {
                if ( isset( $tofix->remove_usage ) ) {
                    if ( !do_user_delete( $user ) ) {
                        print "ERRORS encounterd when trying to delete user '$user'\n";
                    }
                } else if ( isset( $tofix->remove_grants ) ) {
                    if ( !do_db_remove( $db, $user ) ) {
                        print "ERRORS encounterd when trying to remove user '$user' from db '$db'\n";
                    }
                }

                if ( isset( $tofix->add_usage ) ) {
                    if ( !do_user_add( $user ) ) {
                        print "ERRORS encounterd when trying to add user '$user'\n";
                    }
                }
                if ( isset( $tofix->add_grants ) ) {
                    if ( !do_db_add( $db, $user ) ) {
                        print "ERRORS encounterd when trying to add user '$user' to db '$db'\n";
                    }
                }
            }
        }
    }
    echoline( "-", $len );
}        
