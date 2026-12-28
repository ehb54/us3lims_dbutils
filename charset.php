<?php
## The standard character set: utf8mb4 with utf8mb4_unicode_ci for text, utf8mb4_bin for JSON.
## Read-only checks before a conversion, the repair of UTF-8 text stored in latin1 columns, content
## fingerprints that survive a dump and reload, and the in-place conversion of the shared databases.
## Every byte test avoids REGEXP: MariaDB's regex engine gives up, silently, on long strings.

require_once __DIR__ . "/utility.php";

function charset_target_collation() {
    return 'utf8mb4_unicode_ci';
}

## The databases every LIMS host shares, converted in place rather than by dump and reload.
function charset_shared_databases() {
    return [ 'gfac', 'newus3', 'uslims3_global', 'us3_notice' ];
}

function charset_ident( $name ) {
    return '`' . str_replace( '`', '``', $name ) . '`';
}

## True when the binary expression $b holds a byte outside ASCII.
function charset_non_ascii( $b ) {
    return "CAST( CONVERT( CONVERT( $b USING latin1 ) USING ascii ) AS BINARY ) <> $b";
}

## True when the binary expression $b is valid UTF-8.
function charset_valid_utf8( $b ) {
    return "CAST( CONVERT( $b USING utf8mb4 ) AS BINARY ) = $b";
}

## A latin1 column's text as the repair leaves it: its bytes read as UTF-8 when they are, else converted.
function charset_repaired_latin1( $col ) {
    $b = "CAST( $col AS BINARY )";
    return "IF( " . charset_non_ascii( $b ) . " AND " . charset_valid_utf8( $b ) . ","
         . " CONVERT( $b USING utf8mb4 ), CONVERT( $col USING utf8mb4 ) )";
}

## Runs $fn with a utf8mb4 connection, sql_mode '' (an invalid sequence in CONVERT then warns instead of
## failing) and UTC, then restores all three.
function charset_with_session( $conn, callable $fn ) {
    $res = mysqli_query( $conn, "SELECT @@SESSION.sql_mode, @@SESSION.time_zone" );
    $old = $res ? mysqli_fetch_row( $res ) : null;
    $old_charset = mysqli_character_set_name( $conn );
    if ( !$old || !mysqli_set_charset( $conn, 'utf8mb4' ) || !mysqli_query( $conn, "SET SESSION sql_mode = '', time_zone = '+00:00'" ) ) {
        return [ null, "could not set the session: " . mysqli_error( $conn ) ];
    }
    try {
        return [ $fn(), '' ];
    } finally {
        charset_bound_query( $conn, "SET SESSION sql_mode = ?, time_zone = ?", [ $old[ 0 ], $old[ 1 ] ] );
        mysqli_set_charset( $conn, $old_charset );
    }
}

## A statement with its values bound: a query's result, true for any other statement, false on an error ($error).
function charset_bound_query( $conn, $sql, array $values, &$error = null ) {
    $error = '';
    $stmt  = mysqli_prepare( $conn, $sql );
    if ( !$stmt ) {
        $error = mysqli_error( $conn );
        return false;
    }
    if ( !mysqli_stmt_bind_param( $stmt, str_repeat( 's', count( $values ) ), ...$values ) || !mysqli_stmt_execute( $stmt ) ) {
        $error = mysqli_stmt_error( $stmt );
        return false;
    }
    $res = mysqli_stmt_get_result( $stmt );
    return $res ?: true;
}

## Lets a caller watch the long reads here (dbupgrade's stages show their progress): $fn( $db, $table, $what )
## as each of them starts ($what: text, keys, fingerprint, length, repair), then $fn() about once a second while
## a statement runs. null stops it. Unwatched, every statement runs as it always has.
function charset_watch( ?callable $fn ) {
    $GLOBALS[ 'charset_watcher' ] = $fn;
}

function charset_watching( $db, $table, $what ) {
    if ( !empty( $GLOBALS[ 'charset_watcher' ] ) ) {
        call_user_func( $GLOBALS[ 'charset_watcher' ], $db, $table, $what );
    }
}

## mysqli_query(). While a watcher is set, the same statement runs asynchronously, so that the watcher runs
## meanwhile; its result, or its error (mysqli_error()), is the same.
function charset_query( $conn, $sql ) {
    $fn = empty( $GLOBALS[ 'charset_watcher' ] ) ? null : $GLOBALS[ 'charset_watcher' ];
    if ( !$fn ) {
        return mysqli_query( $conn, $sql );
    }
    if ( !mysqli_query( $conn, $sql, MYSQLI_ASYNC ) ) {
        return false;
    }
    do {
        $read = $error = $reject = [ $conn ];
        $ready = mysqli_poll( $read, $error, $reject, 1 );
        if ( $ready === 0 && !$reject ) {
            call_user_func( $fn );
        }
    } while ( $ready === 0 && !$reject );
    return mysqli_reap_async_query( $conn );
}

function charset_rows( $conn, $sql ) {
    $res = charset_query( $conn, $sql );
    if ( !$res ) {
        throw new RuntimeException( mysqli_error( $conn ) . " in: " . substr( $sql, 0, 200 ) );
    }
    return $res === true ? [] : mysqli_fetch_all( $res, MYSQLI_ASSOC );
}

## Columns of $db's base tables: [ [ TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_SET_NAME,
## COLLATION_NAME, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_COMMENT ], ... ] in table and column order.
function charset_columns( $conn, $db ) {
    $res = schema_query( $conn, "SELECT c.TABLE_NAME, c.COLUMN_NAME, c.DATA_TYPE, c.COLUMN_TYPE, c.CHARACTER_SET_NAME,"
        . " c.COLLATION_NAME, c.IS_NULLABLE, c.COLUMN_DEFAULT, c.EXTRA, c.COLUMN_COMMENT"
        . " FROM information_schema.COLUMNS c JOIN information_schema.TABLES t USING ( TABLE_SCHEMA, TABLE_NAME )"
        . " WHERE c.TABLE_SCHEMA = ? AND t.TABLE_TYPE = 'BASE TABLE' ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION", $db );
    if ( !$res ) {
        throw new RuntimeException( "could not read the columns of $db: " . mysqli_error( $conn ) );
    }
    return mysqli_fetch_all( $res, MYSQLI_ASSOC );
}

## Engines, character sets and collations in use, per database and for the server, read-only.
## [ 'server' => [ default_character_set, default_collation ], 'databases' => [ db => [ 'default' => collation,
##   'engines' => [ engine => tables ], 'charsets' => [ cs => columns ], 'collations' => [ coll => columns ] ] ],
##   'totals' => [ 'engines' => ..., 'charsets' => ..., 'collations' => ... ] ]
function charset_server_report( $conn ) {
    $skip = "( 'information_schema', 'mysql', 'performance_schema', 'sys' )";
    $out = [ 'server' => charset_rows( $conn, "SELECT @@character_set_server AS character_set, @@collation_server AS collation" )[ 0 ],
             'databases' => [], 'totals' => [ 'engines' => [], 'charsets' => [], 'collations' => [] ] ];
    foreach ( charset_rows( $conn, "SELECT SCHEMA_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA"
                                 . " WHERE SCHEMA_NAME NOT IN $skip ORDER BY SCHEMA_NAME" ) as $s ) {
        $out[ 'databases' ][ $s[ 'SCHEMA_NAME' ] ] = [ 'default' => $s[ 'DEFAULT_COLLATION_NAME' ], 'engines' => [],
                                                     'charsets' => [], 'collations' => [] ];
    }
    $add = function ( $db, $kind, $key, $n ) use ( &$out ) {
        if ( !isset( $out[ 'databases' ][ $db ] ) ) {
            return;
        }
        $out[ 'databases' ][ $db ][ $kind ][ $key ] = $n;
        $out[ 'totals' ][ $kind ][ $key ] = ( isset( $out[ 'totals' ][ $kind ][ $key ] ) ? $out[ 'totals' ][ $kind ][ $key ] : 0 ) + $n;
    };
    foreach ( charset_rows( $conn, "SELECT TABLE_SCHEMA, ENGINE, COUNT(*) AS n FROM information_schema.TABLES"
                                 . " WHERE TABLE_TYPE = 'BASE TABLE' AND TABLE_SCHEMA NOT IN $skip GROUP BY 1, 2 ORDER BY 1, 2" ) as $r ) {
        $add( $r[ 'TABLE_SCHEMA' ], 'engines', $r[ 'ENGINE' ], (int) $r[ 'n' ] );
    }
    foreach ( charset_rows( $conn, "SELECT c.TABLE_SCHEMA, c.CHARACTER_SET_NAME, c.COLLATION_NAME, COUNT(*) AS n"
                                 . " FROM information_schema.COLUMNS c JOIN information_schema.TABLES t USING ( TABLE_SCHEMA, TABLE_NAME )"
                                 . " WHERE t.TABLE_TYPE = 'BASE TABLE' AND c.COLLATION_NAME IS NOT NULL AND c.TABLE_SCHEMA NOT IN $skip"
                                 . " GROUP BY 1, 2, 3 ORDER BY 1, 2, 3" ) as $r ) {
        $db = $r[ 'TABLE_SCHEMA' ];
        $cs = $r[ 'CHARACTER_SET_NAME' ];
        $prev = isset( $out[ 'databases' ][ $db ][ 'charsets' ][ $cs ] ) ? $out[ 'databases' ][ $db ][ 'charsets' ][ $cs ] : 0;
        if ( isset( $out[ 'databases' ][ $db ] ) ) {
            $out[ 'databases' ][ $db ][ 'charsets' ][ $cs ] = $prev + (int) $r[ 'n' ];
            $out[ 'totals' ][ 'charsets' ][ $cs ] = ( isset( $out[ 'totals' ][ 'charsets' ][ $cs ] ) ? $out[ 'totals' ][ 'charsets' ][ $cs ] : 0 ) + (int) $r[ 'n' ];
        }
        $add( $db, 'collations', $r[ 'COLLATION_NAME' ], (int) $r[ 'n' ] );
    }
    return $out;
}

## The encoding check of $db, read-only. Per latin1 text column with bytes outside ASCII: rows of genuine
## latin1 and rows of UTF-8 stored in latin1, with samples of each; 'repair' lists the columns holding the latter.
## 'copied' lists utf8mb4 columns holding UTF-8 that was read as latin1 and copied there (left as recorded).
## [ 'columns' => [ [ table, column, high, latin1, utf8, samples => [ [ now, utf8 ], ... ], latin1_samples => [ now, ... ] ] ],
##   'repair' => [ "t.c" ],
##   'copied' => [ [ table, column, rows, samples ] ] ]; throws on a database error.
function charset_encoding_check( $conn, $db, $samples = 3 ) {
    sql_identifier_or_die( $db );
    $cols = charset_columns( $conn, $db );
    list( $out, $err ) = charset_with_session( $conn, function () use ( $conn, $db, $cols, $samples ) {
        $out = [ 'columns' => [], 'repair' => [], 'copied' => [] ];
        $d = charset_ident( $db );
        foreach ( $cols as $c ) {
            $t   = "$d." . charset_ident( $c[ 'TABLE_NAME' ] );
            $col = charset_ident( $c[ 'COLUMN_NAME' ] );
            if ( in_array( $c[ 'CHARACTER_SET_NAME' ], [ 'latin1', 'utf8mb4' ], true ) ) {
                charset_watching( $db, $c[ 'TABLE_NAME' ], 'text' );
            }
            if ( $c[ 'CHARACTER_SET_NAME' ] === 'latin1' ) {
                $b  = "CAST( $col AS BINARY )";
                $hi = charset_non_ascii( $b );
                $r  = charset_rows( $conn, "SELECT COALESCE( SUM( $hi ), 0 ) AS hi, COALESCE( SUM( $hi AND " . charset_valid_utf8( $b ) . " ), 0 ) AS dbl FROM $t" )[ 0 ];
                if ( !(int) $r[ 'hi' ] ) {
                    continue;
                }
                $entry = [ 'table' => $c[ 'TABLE_NAME' ], 'column' => $c[ 'COLUMN_NAME' ], 'high' => (int) $r[ 'hi' ],
                           'latin1' => (int) $r[ 'hi' ] - (int) $r[ 'dbl' ], 'utf8' => (int) $r[ 'dbl' ], 'samples' => [], 'latin1_samples' => [] ];
                if ( $entry[ 'utf8' ] ) {
                    $out[ 'repair' ][] = "{$c['TABLE_NAME']}.{$c['COLUMN_NAME']}";
                    foreach ( charset_rows( $conn, "SELECT LEFT( CONVERT( $col USING utf8mb4 ), 60 ) AS now, LEFT( CONVERT( $b USING utf8mb4 ), 60 ) AS utf8"
                                                 . " FROM $t WHERE $hi AND " . charset_valid_utf8( $b ) . " LIMIT " . (int) $samples ) as $s ) {
                        $entry[ 'samples' ][] = [ $s[ 'now' ], $s[ 'utf8' ] ];
                    }
                }
                ## Rows converted as latin1: real latin1 reads correctly, damaged UTF-8 does not
                if ( $entry[ 'latin1' ] ) {
                    foreach ( charset_rows( $conn, "SELECT LEFT( CONVERT( $col USING utf8mb4 ), 60 ) AS now"
                                                 . " FROM $t WHERE $hi AND NOT ( " . charset_valid_utf8( $b ) . " ) LIMIT " . (int) $samples ) as $s ) {
                        $entry[ 'latin1_samples' ][] = $s[ 'now' ];
                    }
                }
                $out[ 'columns' ][] = $entry;
            } elseif ( $c[ 'CHARACTER_SET_NAME' ] === 'utf8mb4' ) {
                $l1  = "CONVERT( $col USING latin1 )";
                $lb  = "CAST( $l1 AS BINARY )";
                $hit = "CAST( CONVERT( $l1 USING utf8mb4 ) AS BINARY ) = CAST( $col AS BINARY )"
                     . " AND " . charset_non_ascii( $lb ) . " AND " . charset_valid_utf8( $lb );
                $n = (int) charset_rows( $conn, "SELECT COUNT(*) AS n FROM $t WHERE $hit" )[ 0 ][ 'n' ];
                if ( !$n ) {
                    continue;
                }
                $entry = [ 'table' => $c[ 'TABLE_NAME' ], 'column' => $c[ 'COLUMN_NAME' ], 'rows' => $n, 'samples' => [] ];
                foreach ( charset_rows( $conn, "SELECT LEFT( $col, 60 ) AS now, LEFT( CONVERT( $lb USING utf8mb4 ), 60 ) AS utf8"
                                             . " FROM $t WHERE $hit LIMIT " . (int) $samples ) as $s ) {
                    $entry[ 'samples' ][] = [ $s[ 'now' ], $s[ 'utf8' ] ];
                }
                $out[ 'copied' ][] = $entry;
            }
        }
        return $out;
    } );
    if ( $out === null ) {
        throw new RuntimeException( $err );
    }
    return $out;
}

## Unique keys of $db that would refuse rows once its text is in $target: as the load writes the values, and
## with the columns in $repair read as the repair leaves them. Prefix keys compare their prefix. Read-only.
## [ [ table, index, when, groups => [ [ rows, values ] ], count ] ]; throws on a database error.
function charset_collisions( $conn, $db, array $repair, $target = null, $samples = 3 ) {
    sql_identifier_or_die( $db );
    $target = $target ?: charset_target_collation();
    $info = [];
    foreach ( charset_columns( $conn, $db ) as $c ) {
        $info[ $c[ 'TABLE_NAME' ] ][ $c[ 'COLUMN_NAME' ] ] = $c;
    }
    $keys = schema_query( $conn, "SELECT TABLE_NAME, INDEX_NAME, GROUP_CONCAT( COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR '\\t' ) AS cols,"
                          . " GROUP_CONCAT( COALESCE( SUB_PART, 0 ) ORDER BY SEQ_IN_INDEX SEPARATOR '\\t' ) AS parts"
                          . " FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND NON_UNIQUE = 0"
                          . " GROUP BY TABLE_NAME, INDEX_NAME ORDER BY TABLE_NAME, INDEX_NAME", $db );
    if ( !$keys ) {
        throw new RuntimeException( "could not read the keys of $db: " . mysqli_error( $conn ) );
    }
    $keys = mysqli_fetch_all( $keys, MYSQLI_ASSOC );
    list( $out, $err ) = charset_with_session( $conn, function () use ( $conn, $db, $keys, $info, $repair, $target, $samples ) {
        $out = [];
        foreach ( $keys as $k ) {
            $t = $k[ 'TABLE_NAME' ];
            if ( !isset( $info[ $t ] ) ) {
                continue;
            }
            $loaded = $repaired = $notnull = $plain = [];
            $changes = false;
            $parts = explode( "\t", $k[ 'parts' ] );
            foreach ( explode( "\t", $k[ 'cols' ] ) as $i => $cn ) {
                $c   = isset( $info[ $t ][ $cn ] ) ? $info[ $t ][ $cn ] : null;
                $col = charset_ident( $cn );
                $notnull[] = "$col IS NOT NULL";
                $plain[]   = $col;
                if ( !$c || $c[ 'COLLATION_NAME' ] === null || $c[ 'COLLATION_NAME' ] === 'utf8mb4_bin' ) {
                    $loaded[] = $repaired[] = $col;
                    continue;
                }
                $fixed   = $c[ 'CHARACTER_SET_NAME' ] === 'latin1' && in_array( "$t.$cn", $repair, true );
                $changes = $changes || $c[ 'COLLATION_NAME' ] !== $target || $fixed;
                $sub     = (int) $parts[ $i ];
                $cut     = function ( $e ) use ( $sub, $target ) { return ( $sub ? "LEFT( $e, $sub )" : $e ) . " COLLATE $target"; };
                $loaded[]   = $cut( "CONVERT( $col USING utf8mb4 )" );
                $repaired[] = $fixed ? $cut( charset_repaired_latin1( $col ) ) : $cut( "CONVERT( $col USING utf8mb4 )" );
            }
            if ( !$changes ) {
                continue;
            }
            $variants = [ 'as loaded' => $loaded ];
            if ( $repaired !== $loaded ) {
                $variants[ 'after the repair' ] = $repaired;
            }
            charset_watching( $db, $t, 'keys' );
            foreach ( $variants as $when => $exprs ) {
                $groups = charset_rows( $conn, "SELECT COUNT(*) AS n, GROUP_CONCAT( CONCAT_WS( ' | ', " . implode( ', ', array_map( function ( $p ) {
                        return "CONVERT( $p USING utf8mb4 )"; }, $plain ) ) . " ) SEPARATOR '  ~  ' ) AS vals"
                    . " FROM " . charset_ident( $db ) . "." . charset_ident( $t ) . " WHERE " . implode( ' AND ', $notnull )
                    . " GROUP BY " . implode( ', ', $exprs ) . " HAVING COUNT(*) > 1" );
                if ( $groups ) {
                    $out[] = [ 'table' => $t, 'index' => $k[ 'INDEX_NAME' ], 'when' => $when,
                               'groups' => array_map( function ( $g ) { return [ (int) $g[ 'n' ], $g[ 'vals' ] ]; },
                                                      array_slice( $groups, 0, max( 1, (int) $samples ) ) ),
                               'count' => count( $groups ) ];
                    break;
                }
            }
        }
        return $out;
    } );
    if ( $out === null ) {
        throw new RuntimeException( $err );
    }
    return $out;
}

## The check before a conversion, as text for a person, and whether it stops the conversion (a collision does).
## $keep lists "table.column" not to repair. [ $repair, $text, $stop ]
function charset_check_report( $conn, $db, array $keep = [], $samples = 3 ) {
    $enc    = charset_encoding_check( $conn, $db, $samples );
    $repair = array_values( array_diff( $enc[ 'repair' ], $keep ) );
    $coll   = charset_collisions( $conn, $db, $repair, null, $samples );
    $text   = "$db: character set check\n";
    foreach ( $enc[ 'columns' ] as $c ) {
        $text .= sprintf( "  %s.%s: %d rows outside ASCII, %d latin1, %d UTF-8 stored in latin1%s\n", $c[ 'table' ], $c[ 'column' ],
                          $c[ 'high' ], $c[ 'latin1' ], $c[ 'utf8' ],
                          !$c[ 'utf8' ] ? '' : ( in_array( "{$c['table']}.{$c['column']}", $repair, true ) ? ' (repaired)' : ' (kept as stored)' ) );
        foreach ( $c[ 'samples' ] as $s ) {
            $text .= "      now:  {$s[0]}\n      UTF-8: {$s[1]}\n";
        }
        foreach ( $c[ 'latin1_samples' ] as $s ) {
            $text .= "      latin1: $s\n";
        }
    }
    foreach ( $enc[ 'copied' ] as $c ) {
        $text .= sprintf( "  %s.%s: %d rows of UTF-8 read as latin1 and copied, kept as recorded\n", $c[ 'table' ], $c[ 'column' ], $c[ 'rows' ] );
        foreach ( $c[ 'samples' ] as $s ) {
            $text .= "      now:  {$s[0]}\n      UTF-8: {$s[1]}\n";
        }
    }
    foreach ( $coll as $k ) {
        $text .= sprintf( "  COLLISION %s key %s: %d groups of rows would be equal under %s %s; resolve them by hand\n",
                          $k[ 'table' ], $k[ 'index' ], $k[ 'count' ], charset_target_collation(), $k[ 'when' ] );
        foreach ( $k[ 'groups' ] as $g ) {
            $text .= "      {$g[0]} rows: {$g[1]}\n";
        }
    }
    if ( !$enc[ 'columns' ] && !$enc[ 'copied' ] && !$coll ) {
        $text .= "  all text is ASCII or already in place; no key collides\n";
    }
    return [ $repair, $text, (bool) $coll ];
}

## One column's value as utf8mb4 text or a hash, the same before and after a faithful conversion.
## $repaired: a latin1 column whose UTF-8 rows the conversion repairs.
function charset_value_expr( array $c, $repaired ) {
    $col = charset_ident( $c[ 'COLUMN_NAME' ] );
    if ( in_array( $c[ 'DATA_TYPE' ], [ 'blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary' ], true ) ) {
        return "COALESCE( SHA2( $col, 256 ), '-' )";
    }
    if ( $c[ 'DATA_TYPE' ] === 'bit' ) {
        return "COALESCE( CAST( $col + 0 AS CHAR ), '-' )";
    }
    if ( $c[ 'CHARACTER_SET_NAME' ] !== null ) {
        $text = $repaired && $c[ 'CHARACTER_SET_NAME' ] === 'latin1' ? charset_repaired_latin1( $col ) : "CONVERT( $col USING utf8mb4 )";
        return "COALESCE( SHA2( $text, 256 ), '-' )";
    }
    return "COALESCE( CAST( $col AS CHAR ), '-' )";
}

## Per-table content fingerprints of $db: [ table => [ 'rows' => n, 'digest' => d, 'columns' => [ ... ] ] ].
## $expected (from an earlier call) names the tables and columns to read; otherwise every base table but $skip.
## A table or column $db lacks gives 'missing'. $repair: "t.c" read as the repair leaves them.
function charset_fingerprints( $conn, $db, array $repair = [], $expected = null, array $skip = [] ) {
    sql_identifier_or_die( $db );
    $by = [];
    foreach ( charset_columns( $conn, $db ) as $c ) {
        $by[ $c[ 'TABLE_NAME' ] ][ $c[ 'COLUMN_NAME' ] ] = $c;
    }
    $plan = [];
    if ( $expected === null ) {
        foreach ( $by as $t => $cs ) {
            if ( !in_array( $t, $skip, true ) ) {
                $plan[ $t ] = array_keys( $cs );
            }
        }
    } else {
        foreach ( $expected as $t => $e ) {
            $plan[ $t ] = $e[ 'columns' ];
        }
    }
    list( $out, $err ) = charset_with_session( $conn, function () use ( $conn, $db, $by, $plan, $repair ) {
        $out = [];
        foreach ( $plan as $t => $cols ) {
            $missing = array_values( array_diff( $cols, isset( $by[ $t ] ) ? array_keys( $by[ $t ] ) : [] ) );
            if ( !isset( $by[ $t ] ) || $missing ) {
                $out[ $t ] = [ 'missing' => isset( $by[ $t ] ) ? $missing : [ $t ], 'columns' => $cols ];
                continue;
            }
            charset_watching( $db, $t, 'fingerprint' );
            $exprs = array_map( function ( $cn ) use ( $by, $t, $repair ) {
                return charset_value_expr( $by[ $t ][ $cn ], in_array( "$t.$cn", $repair, true ) );
            }, $cols );
            $row = "SHA2( CONCAT_WS( CHAR( 31 USING utf8mb4 ), " . implode( ', ', $exprs ) . " ), 256 )";
            $r = charset_rows( $conn, "SELECT COUNT(*) AS n, COALESCE( SUM( CAST( CONV( LEFT( $row, 15 ), 16, 10 ) AS UNSIGNED ) ), 0 ) AS d FROM "
                                    . charset_ident( $db ) . "." . charset_ident( $t ) )[ 0 ];
            $out[ $t ] = [ 'rows' => (int) $r[ 'n' ], 'digest' => (string) $r[ 'd' ], 'columns' => $cols ];
        }
        return $out;
    } );
    if ( $out === null ) {
        throw new RuntimeException( $err );
    }
    return $out;
}

## Tables whose content differs between two fingerprint sets, one line each; empty when all match.
function charset_fingerprint_differences( array $expected, array $actual ) {
    $lines = [];
    foreach ( $expected as $t => $e ) {
        $a = isset( $actual[ $t ] ) ? $actual[ $t ] : null;
        if ( !$a || isset( $a[ 'missing' ] ) ) {
            $lines[] = "$t: not in the new database: " . implode( ', ', $a ? $a[ 'missing' ] : [ $t ] );
        } elseif ( $a[ 'rows' ] !== $e[ 'rows' ] ) {
            $lines[] = "$t: {$e['rows']} rows exported, {$a['rows']} imported";
        } elseif ( $a[ 'digest' ] !== $e[ 'digest' ] ) {
            $lines[] = "$t: the same {$e['rows']} rows, but their content differs";
        }
    }
    return $lines;
}

## Repairs UTF-8 text that arrived double-encoded in $db's utf8mb4 columns $repair ("t.c"), only in rows that
## are outside ASCII and valid UTF-8 once read back as latin1. Run before the triggers are loaded; each
## ON UPDATE CURRENT_TIMESTAMP column keeps its value. [ [ "t.c" => rows ], [ problems ] ]
function charset_repair( $conn, $db, array $repair ) {
    sql_identifier_or_die( $db );
    $by = [];
    foreach ( charset_columns( $conn, $db ) as $c ) {
        $by[ $c[ 'TABLE_NAME' ] ][ $c[ 'COLUMN_NAME' ] ] = $c;
    }
    ## Foreign key checks off, as in a dump restore, so the people triggers write no audit row
    if ( !mysqli_query( $conn, "SET @charset_fk = @@SESSION.foreign_key_checks, SESSION foreign_key_checks = 0" ) ) {
        return [ [], [ mysqli_error( $conn ) ] ];
    }
    list( $out, $err ) = charset_with_session( $conn, function () use ( $conn, $db, $by, $repair ) {
        $done = $problems = [];
        foreach ( $repair as $tc ) {
            list( $t, $cn ) = explode( '.', $tc, 2 ) + [ '', '' ];
            if ( !isset( $by[ $t ][ $cn ] ) ) {
                $problems[] = "$tc: not in $db";
                continue;
            }
            if ( $by[ $t ][ $cn ][ 'CHARACTER_SET_NAME' ] !== 'utf8mb4' ) {
                $problems[] = "$tc: not utf8mb4 in $db, so not repaired";
                continue;
            }
            $col  = charset_ident( $cn );
            $l1b  = "CAST( CONVERT( $col USING latin1 ) AS BINARY )";
            $keep = '';
            foreach ( $by[ $t ] as $other ) {
                if ( stripos( $other[ 'EXTRA' ], 'on update' ) !== false ) {
                    $keep .= ", " . charset_ident( $other[ 'COLUMN_NAME' ] ) . " = " . charset_ident( $other[ 'COLUMN_NAME' ] );
                }
            }
            $sql = "UPDATE " . charset_ident( $db ) . "." . charset_ident( $t ) . " SET $col = CONVERT( $l1b USING utf8mb4 )$keep"
                 . " WHERE CAST( CONVERT( CONVERT( $col USING latin1 ) USING utf8mb4 ) AS BINARY ) = CAST( $col AS BINARY )"
                 . " AND " . charset_non_ascii( $l1b ) . " AND " . charset_valid_utf8( $l1b );
            charset_watching( $db, $t, 'repair' );
            if ( !charset_query( $conn, $sql ) ) {
                $problems[] = "$tc: " . mysqli_error( $conn );
                continue;
            }
            $done[ $tc ] = mysqli_affected_rows( $conn );
        }
        return [ $done, $problems ];
    } );
    mysqli_query( $conn, "SET SESSION foreign_key_checks = @charset_fk" );
    return $out === null ? [ [], [ $err ] ] : $out;
}

## A column definition in the standard, keeping its type, nullability, default, comment and ON UPDATE.
function charset_column_definition( $conn, array $c ) {
    $def = charset_ident( $c[ 'COLUMN_NAME' ] ) . " {$c['COLUMN_TYPE']} CHARACTER SET utf8mb4 COLLATE " . charset_target_collation()
         . ( $c[ 'IS_NULLABLE' ] === 'YES' ? ' NULL' : ' NOT NULL' );
    if ( $c[ 'COLUMN_DEFAULT' ] !== null ) {
        $def .= " DEFAULT {$c['COLUMN_DEFAULT']}";
    }
    if ( $c[ 'COLUMN_COMMENT' ] !== '' ) {
        $def .= " COMMENT '" . mysqli_real_escape_string( $conn, $c[ 'COLUMN_COMMENT' ] ) . "'";
    }
    return $def;
}

## The table in a shared database that lists the columns converted but not yet repaired, until each repair succeeds.
function charset_pending_table() {
    return 'us3_charset_repair_pending';
}

## Converts the shared database $db in place to the standard: the check first (a collision stops it), then
## the database default, each table's text columns with their types kept, and the repair of UTF-8 stored in
## latin1. JSON (utf8mb4_bin) columns are left alone. A dry run ($apply false) changes nothing.
## [ actions (lines), problems (lines), check text ]
function charset_convert_shared( $conn, $db, $apply, array $keep = [] ) {
    sql_identifier_or_die( $db );
    $target = charset_target_collation();
    try {
        list( $repair, $text, $stop ) = charset_check_report( $conn, $db, $keep );
        $cols = charset_columns( $conn, $db );
    } catch ( RuntimeException $e ) {
        return [ [], [ $e->getMessage() ], '' ];
    }
    if ( $stop ) {
        return [ [], [ "$db: unique keys would collide; resolve them first" ], $text ];
    }
    $res = schema_query( $conn, "SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?", $db );
    $schema = $res ? mysqli_fetch_row( $res ) : null;
    ## Columns an earlier run converted but did not repair: still listed, so they are repaired now
    $pending = $resume = [];
    $pending_sql = "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?";
    $pres = charset_bound_query( $conn, $pending_sql, [ $db, charset_pending_table() ] );
    if ( $pres && (int) mysqli_fetch_row( $pres )[ 0 ] > 0 ) {
        $pend = mysqli_query( $conn, "SELECT tc FROM " . charset_ident( $db ) . "." . charset_ident( charset_pending_table() ) ); // NOSONAR $db is checked by sql_identifier_or_die() and quoted by charset_ident()
        if ( !$pend ) {
            return [ [], [ "$db: " . mysqli_error( $conn ) ], $text ];
        }
        $pending = array_column( mysqli_fetch_all( $pend ), 0 );
        foreach ( $cols as $c ) {
            $tc = "{$c['TABLE_NAME']}.{$c['COLUMN_NAME']}";
            if ( in_array( $tc, $pending, true ) && $c[ 'CHARACTER_SET_NAME' ] === 'utf8mb4' && !in_array( $tc, $keep, true ) ) {
                $resume[] = $tc;
            }
        }
    }
    $cols = array_values( array_filter( $cols, function ( $c ) { return $c[ 'TABLE_NAME' ] !== charset_pending_table(); } ) );
    $alters = [];
    if ( !$schema || $schema[ 1 ] !== $target ) {
        $alters[] = [ "database $db default to $target", "ALTER DATABASE " . charset_ident( $db ) . " CHARACTER SET utf8mb4 COLLATE $target" ];
    }
    $tables = [];
    foreach ( $cols as $c ) {
        $tables[ $c[ 'TABLE_NAME' ] ][] = $c;
    }
    $tres = schema_query( $conn, "SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'", $db );
    $tcoll = $tres ? array_column( mysqli_fetch_all( $tres ), 1, 0 ) : [];
    foreach ( $tables as $t => $cs ) {
        $mods = [];
        foreach ( $cs as $c ) {
            if ( $c[ 'COLLATION_NAME' ] !== null && $c[ 'COLLATION_NAME' ] !== $target && $c[ 'COLLATION_NAME' ] !== 'utf8mb4_bin' ) {
                $mods[] = "MODIFY " . charset_column_definition( $conn, $c );
            }
        }
        $fix = array_values( array_filter( $repair, function ( $tc ) use ( $t ) { return strpos( $tc, "$t." ) === 0; } ) );
        if ( $mods || ( isset( $tcoll[ $t ] ) && $tcoll[ $t ] !== $target ) ) {
            $alters[] = [ "$db.$t: " . count( $mods ) . " text column(s) to $target",
                          "ALTER TABLE " . charset_ident( $db ) . "." . charset_ident( $t ) . " DEFAULT CHARSET=utf8mb4 COLLATE=$target"
                          . ( $mods ? ", " . implode( ', ', $mods ) : '' ), $fix ];
        }
    }
    $actions = [];
    foreach ( $resume as $tc ) {
        $actions[] = "$db.$tc: repair UTF-8 stored in latin1, left by an earlier run";
    }
    foreach ( $alters as $a ) {
        $actions[] = $a[ 0 ];
        foreach ( isset( $a[ 2 ] ) ? $a[ 2 ] : [] as $tc ) {
            $actions[] = "$db.$tc: repair UTF-8 stored in latin1";
        }
    }
    if ( !$apply ) {
        return [ $actions, [], $text ];
    }
    $ptable = charset_ident( $db ) . "." . charset_ident( charset_pending_table() );
    $repair_listed = function ( array $tcs ) use ( $conn, $db, $ptable ) {
        list( , $rp ) = charset_repair( $conn, $db, $tcs );
        if ( $rp ) {
            return $rp;
        }
        foreach ( $tcs as $tc ) {
            if ( !charset_bound_query( $conn, "DELETE FROM $ptable WHERE tc = ?", [ $tc ], $error ) ) { // NOSONAR $ptable is checked and quoted; the value is bound
                return [ "$db.$tc: $error" ];
            }
        }
        return [];
    };
    if ( $resume || array_filter( $alters, function ( $a ) { return !empty( $a[ 2 ] ); } ) ) {
        if ( !mysqli_query( $conn, "CREATE TABLE IF NOT EXISTS $ptable ( tc VARCHAR(200) NOT NULL PRIMARY KEY )" // NOSONAR $ptable is checked and quoted
                                 . " ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=$target" ) ) {
            return [ $actions, [ "$db: " . mysqli_error( $conn ) ], $text ];
        }
    }
    if ( $resume && ( $rp = $repair_listed( $resume ) ) ) {
        return [ $actions, $rp, $text ];
    }
    ## Each table's columns are listed before its ALTER and taken off only once repaired, so a rerun finishes them
    foreach ( $alters as $a ) {
        foreach ( isset( $a[ 2 ] ) ? $a[ 2 ] : [] as $tc ) {
            if ( !charset_bound_query( $conn, "INSERT IGNORE INTO $ptable VALUES ( ? )", [ $tc ], $error ) ) { // NOSONAR $ptable is checked and quoted; the value is bound
                return [ $actions, [ "$db.$tc: $error" ], $text ];
            }
        }
        if ( !mysqli_query( $conn, $a[ 1 ] ) ) {
            return [ $actions, [ "{$a[0]}: " . mysqli_error( $conn ) ], $text ];
        }
        if ( !empty( $a[ 2 ] ) && ( $rp = $repair_listed( $a[ 2 ] ) ) ) {
            return [ $actions, $rp, $text ];
        }
    }
    $left = charset_bound_query( $conn, $pending_sql, [ $db, charset_pending_table() ] );
    if ( $left && (int) mysqli_fetch_row( $left )[ 0 ] > 0 ) {
        $n = mysqli_query( $conn, "SELECT COUNT(*) FROM $ptable" ); // NOSONAR $ptable is checked and quoted
        if ( $n && (int) mysqli_fetch_row( $n )[ 0 ] === 0 && !mysqli_query( $conn, "DROP TABLE $ptable" ) ) { // NOSONAR $ptable is checked and quoted
            return [ $actions, [ "$db: " . mysqli_error( $conn ) ], $text ];
        }
    }
    return [ $actions, [], $text ];
}

## Why the pages, which use the server's default character set, must not serve yet; empty when they may.
function charset_serving_problems( $conn, array $instances ) {
    $server   = charset_rows( $conn, "SELECT @@character_set_server AS cs" )[ 0 ][ 'cs' ];
    $shared   = charset_shared_databases();
    $defaults = [];
    foreach ( array_merge( $instances, $shared ) as $db ) {
        $res = schema_query( $conn, "SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?", $db );
        if ( !$res ) {
            throw new RuntimeException( "could not read the default character set of $db: " . mysqli_error( $conn ) );
        }
        if ( $row = mysqli_fetch_row( $res ) ) {
            $defaults[ $db ] = $row[ 0 ];
        }
    }
    $converted = array_keys( array_filter( $defaults, function ( $cs ) { return $cs === 'utf8mb4'; } ) );
    $problems  = [];
    if ( $converted && $server !== 'utf8mb4' ) {
        $problems[] = "the server's default character set is $server, but " . implode( ', ', $converted )
                    . ( count( $converted ) === 1 ? ' has' : ' have' ) . " utf8mb4 as default: the pages name no character set,"
                    . " so they would read and write that text as $server";
    }
    $instances_done = array_values( array_intersect( $converted, $instances ) );
    $shared_left    = array_values( array_diff( array_intersect( array_keys( $defaults ), $shared ), $converted ) );
    if ( $instances_done && $shared_left ) {
        $problems[] = implode( ', ', $instances_done ) . ( count( $instances_done ) === 1 ? ' is' : ' are' ) . " converted to utf8mb4, but "
                    . implode( ', ', $shared_left ) . ( count( $shared_left ) === 1 ? ' is' : ' are' ) . " not";
    }
    return $problems;
}

## The package file carrying an instance's repair list and fingerprints from the export to the import.
function charset_package_file( $host, $db ) {
    return "export-$host-$db-charset.json";
}

## The checks of every instance before an export: prints each report and stops, before anything is
## written, when a unique key would collide. [ db => repair list ]
function charset_export_checks( $conn, array $dbs, array $keep_by_db ) {
    $repairs = [];
    $stop    = [];
    foreach ( $dbs as $db ) {
        try {
            list( $repairs[ $db ], $text, $collides ) = charset_check_report( $conn, $db, isset( $keep_by_db[ $db ] ) ? $keep_by_db[ $db ] : [] );
        } catch ( RuntimeException $e ) {
            error_exit( "ERROR: the character set check of $db failed: " . $e->getMessage() . "\nNothing was exported" );
        }
        echo $text;
        if ( $collides ) {
            $stop[] = $db;
        }
    }
    if ( $stop ) {
        error_exit( "ERRORS (nothing was exported):\nunique keys in " . implode( ' ', $stop ) . " would refuse rows under "
                    . charset_target_collation() . "; change one of each colliding value, then rerun" );
    }
    return $repairs;
}

## Writes $file for $db: its repair list and the fingerprints of every table but $skip, as the import should find them.
function charset_write_record( $conn, $db, array $repair, array $skip, $file ) {
    try {
        $prints = charset_fingerprints( $conn, $db, $repair, null, array_merge( $skip, dbutils_owned_tables() ) );
    } catch ( RuntimeException $e ) {
        error_exit( "ERROR: could not fingerprint $db: " . $e->getMessage() );
    }
    try {
        $lengths = charset_loaded_lengths( $conn, $db, array_keys( $prints ) );
    } catch ( RuntimeException $e ) {
        error_exit( "ERROR: could not measure the text of $db: " . $e->getMessage() );
    }
    $json = json_encode( [ 'target' => charset_target_collation(), 'repair' => $repair, 'tables' => $prints, 'lengths' => $lengths ],
                         JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    if ( $json === false || file_put_contents( $file, $json ) === false ) {
        error_exit( "ERROR: could not write $file" );
    }
}

## The longest value of each text column of $tables as the load writes it (utf8mb4, before any repair):
## [ "t.c" => [ characters, bytes ] ], columns holding only empty or NULL values left out.
function charset_loaded_lengths( $conn, $db, array $tables ) {
    $by = [];
    foreach ( charset_columns( $conn, $db ) as $c ) {
        if ( $c[ 'CHARACTER_SET_NAME' ] !== null && in_array( $c[ 'TABLE_NAME' ], $tables, true ) ) {
            $by[ $c[ 'TABLE_NAME' ] ][] = $c[ 'COLUMN_NAME' ];
        }
    }
    list( $out, $err ) = charset_with_session( $conn, function () use ( $conn, $db, $by ) {
        $out = [];
        foreach ( $by as $t => $cols ) {
            charset_watching( $db, $t, 'length' );
            $sel = [];
            foreach ( $cols as $i => $cn ) {
                $v = "CONVERT( " . charset_ident( $cn ) . " USING utf8mb4 )";
                $sel[] = "COALESCE( MAX( CHAR_LENGTH( $v ) ), 0 ) AS c$i, COALESCE( MAX( OCTET_LENGTH( $v ) ), 0 ) AS o$i";
            }
            $r = charset_rows( $conn, "SELECT " . implode( ', ', $sel ) . " FROM " . charset_ident( $db ) . "." . charset_ident( $t ) )[ 0 ];
            foreach ( $cols as $i => $cn ) {
                if ( (int) $r[ "o$i" ] > 0 ) {
                    $out[ "$t.$cn" ] = [ (int) $r[ "c$i" ], (int) $r[ "o$i" ] ];
                }
            }
        }
        return $out;
    } );
    if ( $out === null ) {
        throw new RuntimeException( $err );
    }
    return $out;
}

## The import preflight's check that every value, as loaded, fits its column in the new schema: loaded with
## the dump's relaxed SQL mode, a longer one would be cut short without an error. $records: [ db => record file ].
function charset_preflight_lengths( array $records ) {
    return function ( $conn, $scratch ) use ( $records ) {
        $limits = schema_query( $conn, "SELECT CONCAT( TABLE_NAME, '.', COLUMN_NAME ), CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH"
                                . " FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND CHARACTER_SET_NAME IS NOT NULL"
                                . " AND DATA_TYPE NOT IN ( 'enum', 'set' )", $scratch );
        $max = [];
        foreach ( $limits ? mysqli_fetch_all( $limits ) : [] as $l ) {
            $max[ $l[ 0 ] ] = [ (int) $l[ 1 ], (int) $l[ 2 ] ];
        }
        $errors = '';
        foreach ( $records as $db => $file ) {
            $record = json_decode( (string) @file_get_contents( $file ), true );
            if ( !is_array( $record ) || !isset( $record[ 'lengths' ] ) ) {
                $errors .= "$db: $file has no text lengths; " . charset_export_again() . "\n";
                continue;
            }
            foreach ( $record[ 'lengths' ] as $tc => $len ) {
                if ( !isset( $max[ $tc ] ) ) {
                    continue;
                }
                if ( $len[ 1 ] > $max[ $tc ][ 1 ] ) {
                    $errors .= "$db: $tc holds {$len[1]} bytes as loaded, more than the {$max[$tc][1]} its new column takes\n";
                } elseif ( $len[ 0 ] > $max[ $tc ][ 0 ] ) {
                    $errors .= "$db: $tc holds {$len[0]} characters as loaded, more than the {$max[$tc][0]} its new column takes\n";
                }
            }
        }
        return $errors;
    };
}

## What to do with a package an older release's dbutils exported, which writes no repair list.
function charset_export_again() {
    return "it was exported by an older release's dbutils. Export it again with this release's dbutils:"
         . " on a host still on an older release, from a separate checkout of this release (README.md, dbmigrate)";
}

## The repair-list files a package must carry, missing ones as error lines ('' when all are there).
function charset_records_missing( array $files ) {
    $errors = '';
    foreach ( $files as $db => $file ) {
        $record = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
        if ( !is_array( $record ) || !isset( $record[ 'repair' ], $record[ 'tables' ] ) ) {
            $errors .= "$db: the package has no readable $file; " . charset_export_again() . "\n";
        }
    }
    return $errors;
}

## The import side, after the data is loaded and before the counter reset and the triggers: the repair, then
## the fingerprints compared with the export's. Lines describing each problem; empty when the content matches.
function charset_import_finish( $conn, $db, $record_file ) {
    $record = @json_decode( (string) @file_get_contents( $record_file ), true );
    if ( !is_array( $record ) || !isset( $record[ 'repair' ], $record[ 'tables' ] ) ) {
        return [ "$record_file is missing or unreadable" ];
    }
    list( $done, $problems ) = charset_repair( $conn, $db, $record[ 'repair' ] );
    foreach ( $done as $tc => $n ) {
        echo "repaired $db.$tc: $n rows\n";
    }
    try {
        $actual = charset_fingerprints( $conn, $db, [], $record[ 'tables' ] );
    } catch ( RuntimeException $e ) {
        return array_merge( $problems, [ $e->getMessage() ] );
    }
    return array_merge( $problems, charset_fingerprint_differences( $record[ 'tables' ], $actual ) );
}

## --keep-text db.table.column options as [ db => [ "table.column" ] ].
function charset_keep_by_db( array $specs ) {
    $out = [];
    foreach ( $specs as $s ) {
        $p = explode( '.', $s, 3 );
        if ( count( $p ) !== 3 ) {
            error_exit( "--keep-text needs db.table.column, not '$s'" );
        }
        $out[ $p[ 0 ] ][] = "{$p[1]}.{$p[2]}";
    }
    return $out;
}

## ------------------------------------------------------------------ the server's default (uslims_charset.php --server-default)

## The drop-in that sets the server's default, and its text: the file README.md's "Upgrading a host" step 8
## had the operator write by hand, the same one us3lims-roles keeps with lims_db_charset_standard: true.
function charset_server_default_file() {
    return '/etc/my.cnf.d/server-charset.cnf';
}
function charset_server_default_text() {
    return "[mysqld]\ncharacter-set-server = utf8mb4\ncollation-server     = " . charset_target_collation() . "\n";
}

## The option files MariaDB's server reads, starting from $roots, as
## [ file, group, option, value, line ] per option the server reads, in the order it reads them:
## !include files and each !includedir's *.cnf, sorted by name, where the line stands. $text gives a
## file's text in place of what is on disk ($text[ path ] === null: the file is not there), so a change
## can be judged before it is written. Option names are read as the server does: '_' as '-', a 'loose-'
## prefix dropped. The groups are the server's: [mysqld], [server], [mariadb], [mariadbd],
## [client-server], [galera], and a version's own ([mariadb-10.11]) only for $version, the server's
## major.minor (every version's when null). Pure but for reading the files and directories.
function mariadb_server_options( array $roots, array $text = [], $version = null ) {
    $versioned = $version === null ? '[0-9.]+' : preg_quote( (string) $version, '/' );
    $groups = '/^(mysqld|server|mariadb|mariadbd|client-server|galera|(?:mysqld|mariadb|mariadbd)-' . $versioned . ')$/';
    $out  = [];
    $seen = [];
    $read = function ( $file ) use ( &$read, &$out, &$seen, $text, $groups ) {
        if ( isset( $seen[ $file ] ) ) {
            return;
        }
        $seen[ $file ] = true;
        $body = array_key_exists( $file, $text ) ? $text[ $file ] : ( is_file( $file ) ? @file_get_contents( $file ) : null );
        if ( $body === null || $body === false ) {
            return;
        }
        $group = '';
        foreach ( preg_split( '/\r?\n/', (string) $body ) as $n => $line ) {
            $line = trim( $line );
            if ( preg_match( '/^!include\s+(\S.*)$/', $line, $m ) ) {
                $read( trim( $m[ 1 ] ) );
            } elseif ( preg_match( '/^!includedir\s+(\S.*)$/', $line, $m ) ) {
                $dir   = rtrim( trim( $m[ 1 ] ), '/' );
                $names = is_dir( $dir ) ? ( @scandir( $dir ) ?: [] ) : [];
                foreach ( array_keys( $text ) as $path ) {
                    if ( dirname( $path ) === $dir && $text[ $path ] !== null ) {
                        $names[] = basename( $path );
                    }
                }
                $names = array_unique( $names );
                sort( $names, SORT_STRING );
                foreach ( $names as $name ) {
                    if ( substr( $name, -4 ) === '.cnf' ) {
                        $read( "$dir/$name" );
                    }
                }
            } elseif ( preg_match( '/^\[\s*([^\]]+?)\s*\]/', $line, $m ) ) {
                $group = strtolower( $m[ 1 ] );
            } elseif ( $line !== '' && $line[ 0 ] !== '#' && $line[ 0 ] !== ';'
                       && preg_match( $groups, $group )
                       && preg_match( '/^([A-Za-z0-9_-]+)\s*(?:=\s*(.*?))?\s*$/', $line, $m ) ) {
                $option = preg_replace( '/^loose-/', '', str_replace( '_', '-', strtolower( $m[ 1 ] ) ) );
                $value  = trim( (string) ( $m[ 2 ] ?? '' ), "\"' \t" );
                $out[] = [ 'file' => $file, 'group' => $group, 'option' => $option, 'value' => $value, 'line' => $n + 1 ];
            }
        }
    };
    foreach ( $roots as $root ) {
        $read( $root );
    }
    return $out;
}

## The major.minor of a server's VERSION() ("10.11.6-MariaDB-log" -> "10.11"), or null. Pure.
function mariadb_major_minor( $version ) {
    return preg_match( '/^(\d+\.\d+)/', (string) $version, $m ) ? $m[ 1 ] : null;
}

## The option files a server on this host reads first: /etc/my.cnf (EL) and /etc/mysql/my.cnf (Debian).
function mariadb_option_roots() {
    return [ '/etc/my.cnf', '/etc/mysql/my.cnf' ];
}

## Of mariadb_server_options() $options, the last setting of each of the server's default character set
## and collation, as the server takes them: [ 'character-set-server' => setting or null, 'collation-server' => ... ]. Pure.
function charset_server_default_settings( array $options ) {
    $last = [ 'character-set-server' => null, 'collation-server' => null ];
    foreach ( $options as $o ) {
        if ( array_key_exists( $o[ 'option' ], $last ) ) {
            $last[ $o[ 'option' ] ] = $o;
        }
    }
    return $last;
}

## Why $options, read with the drop-in $dropin in place, would not give the server utf8mb4 with the
## standard collation as its default: the drop-in not read at all, or a setting read after it that
## differs, by file and line. Empty when the server would take the standard. Pure.
function charset_server_default_overrides( array $options, $dropin ) {
    if ( !in_array( $dropin, array_column( $options, 'file' ), true ) ) {
        return [ "the server does not read $dropin: no option file has an !includedir of " . dirname( $dropin ) ];
    }
    $problems = [];
    foreach ( charset_server_default_settings( $options ) as $option => $o ) {
        $want = $option === 'character-set-server' ? 'utf8mb4' : charset_target_collation();
        if ( $o !== null && strtolower( $o[ 'value' ] ) !== $want ) {
            $problems[] = "{$o['file']} line {$o['line']} ([{$o['group']}]) sets $option = {$o['value']}, and the server reads it after $dropin";
        }
    }
    return $problems;
}

## The last --character-set-server and --collation-server in "my_print_defaults --mysqld" $output, as MariaDB
## itself reads its option files: [ option => value or null ]. Pure.
function charset_print_defaults_values( $output ) {
    $last = [ 'character-set-server' => null, 'collation-server' => null ];
    foreach ( preg_split( '/\r?\n/', (string) $output ) as $line ) {
        if ( preg_match( '/^--(?:loose-)?([A-Za-z_-]+)=(.*)$/', trim( $line ), $m ) ) {
            $option = str_replace( '_', '-', strtolower( $m[ 1 ] ) );
            if ( array_key_exists( $option, $last ) ) {
                $last[ $option ] = trim( $m[ 2 ] );
            }
        }
    }
    return $last;
}
