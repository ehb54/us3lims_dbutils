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

## Whether the database $db matches $pattern as the server matches a grant's database to it:
## mysql.db keeps the database as the GRANT wrote it, so '%' and '_' are wildcards there unless
## escaped with '\'. Case-sensitive, as with lower_case_table_names=0, the Linux default.
function db_grant_pattern_matches( $pattern, $db ) {
    $re  = '';
    $len = strlen( $pattern );
    for ( $i = 0; $i < $len; $i++ ) {
        $c = $pattern[ $i ];
        if ( $c === '\\' && $i + 1 < $len ) {
            $re .= preg_quote( $pattern[ ++$i ], '/' );
        } elseif ( $c === '%' ) {
            $re .= '.*';
        } elseif ( $c === '_' ) {
            $re .= '.';
        } else {
            $re .= preg_quote( $c, '/' );
        }
    }
    return (bool) preg_match( '/^' . $re . '$/s', (string) $db );
}

## The LIMS databases $tenants each account can create routines in, which loading
## us3_procedures.sql needs, through any of its grants: $global ([ user, host ] rows of mysql.user
## with Create_routine_priv: every database), $db_grants ([ user, host, db ] rows of mysql.db with
## Create_routine_priv, the database a pattern, as a grant on `uslims3%`.* leaves it), and the
## roles granted to it ($role_grants: [ user, host, role ] rows of mysql.roles_mapping), through
## roles granted to roles too. A role is a grantee with an empty host, and is not listed itself.
## A role that is not the account's default counts as well: granting it the read is harmless.
## [ [ user, host, db ], ... ], sorted.
function routine_creators( array $global, array $db_grants, array $role_grants, array $tenants ) {
    $can = [];
    foreach ( $global as list( $user, $host ) ) {
        foreach ( $tenants as $db ) {
            $can[ "$user\0$host" ][ $db ] = true;
        }
    }
    foreach ( $db_grants as list( $user, $host, $pattern ) ) {
        foreach ( $tenants as $db ) {
            if ( db_grant_pattern_matches( $pattern, $db ) ) {
                $can[ "$user\0$host" ][ $db ] = true;
            }
        }
    }
    do {
        $changed = false;
        foreach ( $role_grants as list( $user, $host, $role ) ) {
            foreach ( array_keys( $can[ "$role\0" ] ?? [] ) as $db ) {
                if ( !isset( $can[ "$user\0$host" ][ $db ] ) ) {
                    $can[ "$user\0$host" ][ $db ] = true;
                    $changed = true;
                }
            }
        }
    } while ( $changed );
    $out = [];
    foreach ( $can as $grantee => $dbs ) {
        list( $user, $host ) = explode( "\0", $grantee, 2 );
        if ( $host === '' ) {
            continue;
        }
        foreach ( array_keys( $dbs ) as $db ) {
            $out[] = [ $user, $host, $db ];
        }
    }
    sort( $out );
    return $out;
}

## The accounts whose routines in the LIMS databases $tenants read mysql.time_zone_name, now or
## once they load them: each account that defines routines in one ($definers: [ db, definer ]
## rows of information_schema.ROUTINES), and each account that can create routines in one
## ($creators: routine_creators()' [ user, host, db ] rows), as instance_grants.php's GRANT ALL
## lets the instance's own account, which step 9 loads them with. $system_users are left out as
## creators (us3php has ALL on each instance's database but loads no procedures), not as definers.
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
