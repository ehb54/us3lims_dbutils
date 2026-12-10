<?php

## The privileges the gfac account needs on the gfac database since 4.3.0. us3lims-roles'
## config-lims-database (create-grants.yml) grants them, but a host upgraded by hand needs them as
## well: CREATE for the dispatch tables and the runtime advisory pilot table, and ALTER and INDEX
## for gfac.analysis.HPCAnalysisRequestID and the tables' later additive changes.
## uslims_permissions.php --gfac-grants checks them and --gfac-grants-fix grants them; uslims_upgrade.php
## names that command where it finds them missing (gfac_grants_remedy(), ultrascan-tickets#1406).
## Pure functions, no database access, so tests/gfac_grants_test.sh can load them alone.

function gfac_grants_wanted() {
    return [ 'CREATE', 'ALTER', 'INDEX' ];
}

## Of $wanted, the privileges that no row of $grant_rows (the SHOW GRANTS rows for one account)
## gives on $db.* or *.*, by name or through ALL PRIVILEGES. A privilege matches only as a whole
## comma-separated item: SHOW GRANTS also lists CREATE TEMPORARY TABLES, CREATE VIEW and so on.
## A grant through a wildcard database (`g%`.*) or through a role is not seen, so such an account
## reads as lacking the privilege and --gfac-grants-fix grants it directly; harmless, since the fix
## reads the grants back. uslims_upgrade.php's own CREATE and ALTER checks see the same two scopes.
function gfac_grants_missing( array $grant_rows, $db = 'gfac', $wanted = null ) {
    $wanted = $wanted === null ? gfac_grants_wanted() : $wanted;
    $have   = [];
    foreach ( $grant_rows as $line ) {
        if ( !preg_match( '/^GRANT\s+(.+?)\s+ON\s+(\S+)\s+TO\s/i', $line, $m ) ) {
            continue;
        }
        if ( !preg_match( '/^(\*\.\*|`?' . preg_quote( $db, '/' ) . '`?\.\*)$/i', $m[ 2 ] ) ) {
            continue;
        }
        foreach ( explode( ',', $m[ 1 ] ) as $priv ) {
            $priv = strtoupper( trim( $priv ) );
            if ( $priv === 'ALL PRIVILEGES' || $priv === 'ALL' ) {
                return [];
            }
            $have[ $priv ] = true;
        }
    }
    return array_values( array_filter( $wanted, function ( $priv ) use ( $have ) {
        return !isset( $have[ $priv ] );
    } ) );
}

## Whether the server can match an account at $host under skip-name-resolve, which
## config-lims-database sets: localhost, an IPv4 or IPv6 address, or a pattern of them or '%'.
## It ignores an account at a host name, and MariaDB 10.11 refuses a grant to one, so none is
## made (ultrascan-tickets#1290). Only these characters pass, so the host is safe to quote in SQL.
function gfac_grants_host_matchable( $host ) {
    return $host === 'localhost'
        || (bool) preg_match( '/^[0-9.%_\/]+$/', $host )
        || ( strpos( $host, ':' ) !== false && (bool) preg_match( '/^[0-9A-Fa-f:.%_\/]+$/', $host ) );
}
