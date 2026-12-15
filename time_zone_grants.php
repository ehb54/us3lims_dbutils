<?php

## The privilege that lets a LIMS instance's routines run timestamp2UTC() (ultrascan-tickets#1447).
## us3_sql's timestamp2UTC() reads mysql.time_zone_name to see whether the server's time zone
## tables are loaded, and a routine runs with its definer's privileges. uslims_upgrade.php's step 9
## loads us3_procedures.sql with the instance's own account, which then defines every routine, so
## that account needs SELECT on mysql.time_zone_name, or every procedure that calls timestamp2UTC()
## fails with error 1142. instance_grants.php grants it to each instance's account;
## uslims_permissions.php --time-zone-grants checks it and --time-zone-grants-fix grants it on a
## host already set up; uslims_upgrade.php names that command where it finds it missing
## (time_zone_grants_remedy()). Pure functions, no database access, so tests can load them alone.

## What is granted: the one table, read only.
function time_zone_grant_statement( $account_spec ) {
    return "GRANT SELECT ON `mysql`.`time_zone_name` TO $account_spec";
}

## Whether no row of $grant_rows (the SHOW GRANTS rows for one account) gives SELECT on
## mysql.time_zone_name: on the table itself, on mysql.*, or on *.*, by name or through ALL
## PRIVILEGES. SELECT counts only as a whole comma-separated item: a column grant
## ("SELECT (`Name`)") is not enough for timestamp2UTC()'s COUNT(*), so it reads as missing. A
## grant through a role or a wildcard database is not seen either, and the account is granted
## directly; harmless, since the fix reads the grants back.
function time_zone_grant_missing( array $grant_rows ) {
    foreach ( $grant_rows as $line ) {
        if ( !preg_match( '/^GRANT\s+(.+?)\s+ON\s+(\S+)\s+TO\s/i', $line, $m ) ) {
            continue;
        }
        if ( !preg_match( '/^(\*\.\*|`?mysql`?\.(\*|`?time_zone_name`?))$/i', $m[ 2 ] ) ) {
            continue;
        }
        foreach ( explode( ',', $m[ 1 ] ) as $priv ) {
            $priv = strtoupper( trim( $priv ) );
            if ( $priv === 'SELECT' || $priv === 'ALL PRIVILEGES' || $priv === 'ALL' ) {
                return false;
            }
        }
    }
    return true;
}

## A routine's DEFINER (user@host, as information_schema.ROUTINES gives it) as [ user, host ];
## null when it is not one. The host follows the last '@'.
function definer_account( $definer ) {
    $at = strrpos( (string) $definer, '@' );
    if ( $at === false || $at === 0 ) {
        return null;
    }
    return [ substr( $definer, 0, $at ), substr( $definer, $at + 1 ) ];
}

## The accounts whose routines in the LIMS databases $tenants read mysql.time_zone_name, now or
## once they load them: each account that defines routines in one ($definers: [ db, definer ]
## rows of information_schema.ROUTINES), and each account with a database-level grant that lets
## it create routines in one ($creators: [ user, host, db ] rows of mysql.db with
## Create_routine_priv), as instance_grants.php's GRANT ALL gives the instance's own account.
## $system_users are left out as creators (us3php has ALL on each instance's database but loads
## no procedures), not as definers. A database name in mysql.db may escape '_' and '%'.
## [ "'user'@'host'" => [ 'user' => , 'host' => , 'dbs' => [ db, ... ], 'definer' => bool ] ],
## sorted by account.
function time_zone_grant_accounts( array $creators, array $definers, array $tenants, array $system_users ) {
    $tenants  = array_flip( $tenants );
    $accounts = [];
    $add = function ( $user, $host, $db, $definer ) use ( &$accounts ) {
        $key = "'$user'@'$host'";
        if ( !isset( $accounts[ $key ] ) ) {
            $accounts[ $key ] = [ 'user' => $user, 'host' => $host, 'dbs' => [], 'definer' => false ];
        }
        $accounts[ $key ][ 'dbs' ][ $db ] = true;
        $accounts[ $key ][ 'definer' ] = $accounts[ $key ][ 'definer' ] || $definer;
    };
    foreach ( $creators as list( $user, $host, $db ) ) {
        $db = str_replace( [ '\\_', '\\%' ], [ '_', '%' ], $db );
        if ( isset( $tenants[ $db ] ) && !in_array( $user, $system_users, true ) ) {
            $add( $user, $host, $db, false );
        }
    }
    foreach ( $definers as list( $db, $definer ) ) {
        $account = definer_account( $definer );
        if ( isset( $tenants[ $db ] ) && $account !== null ) {
            $add( $account[ 0 ], $account[ 1 ], $db, true );
        }
    }
    foreach ( $accounts as &$a ) {
        $a[ 'dbs' ] = array_keys( $a[ 'dbs' ] );
        sort( $a[ 'dbs' ] );
    }
    unset( $a );
    ksort( $accounts );
    return $accounts;
}
