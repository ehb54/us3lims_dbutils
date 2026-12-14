<?php

require_once __DIR__ . "/charset.php";

$self = __FILE__;
mysqli_report( MYSQLI_REPORT_OFF );

$notes = <<<__EOD
usage: $self {options} {db_config_file}

The move of a host's databases to utf8mb4 with utf8mb4_unicode_ci.

Options

--help                       : print this information and exit
--report                     : list the engines, character sets and collations in use, per database (read-only)
--check                      : check each dbinstance's text before its conversion (read-only); exit 1 when
                               a unique key would collide
--convert-shared             : convert gfac, newus3, uslims3_global and us3_notice in place; a dry run unless --apply
--apply                      : with --convert-shared, make the changes
--db dbname                  : restrict --check or --convert-shared to dbname (can be specified multiple times)
--keep-text db.table.column  : leave this column's UTF-8 text stored in latin1 as it is (can be specified multiple times)

__EOD;

$u_argv = $argv;
array_shift( $u_argv );

$mode      = null;
$apply     = false;
$use_dbs   = [];
$keep_text = [];

while ( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    switch ( $arg = array_shift( $u_argv ) ) {
        case "--help":
            echo $notes;
            exit;
        case "--report":
        case "--check":
        case "--convert-shared":
            if ( $mode !== null ) {
                error_exit( "ERROR: give only one of --report, --check and --convert-shared\n$notes" );
            }
            $mode = substr( $arg, 2 );
            break;
        case "--apply":
            $apply = true;
            break;
        case "--db":
        case "--keep-text":
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            if ( $arg === "--db" ) {
                $use_dbs[] = array_shift( $u_argv );
            } else {
                $keep_text[] = array_shift( $u_argv );
            }
            break;
        default:
            error_exit( "\nUnknown option '$arg'\n\n$notes" );
    }
}

if ( $mode === null || count( $u_argv ) > 1 ) {
    echo $notes;
    exit;
}
if ( $apply && $mode !== 'convert-shared' ) {
    error_exit( "ERROR: --apply goes with --convert-shared only" );
}

$use_config_file = count( $u_argv ) ? array_shift( $u_argv ) : "db_config.php";
if ( !file_exists( $use_config_file ) ) {
    error_exit( "$use_config_file does not exist\n\nto fix:\n\ncp db_config.php.template $use_config_file\nand edit with appropriate values" );
}
file_perms_must_be( $use_config_file );
require_once $use_config_file;

open_db();
$keep_by_db = charset_keep_by_db( $keep_text );

if ( $mode === 'report' ) {
    try {
        $r = charset_server_report( $db_handle );
    } catch ( RuntimeException $e ) {
        error_exit( "ERROR: " . $e->getMessage() );
    }
    $list = function ( $counts ) {
        $parts = [];
        foreach ( $counts as $k => $n ) {
            $parts[] = "$k $n";
        }
        return $parts ? implode( ', ', $parts ) : '-';
    };
    echo "server default: {$r['server']['character_set']} {$r['server']['collation']}\n";
    foreach ( $r[ 'databases' ] as $db => $d ) {
        echo "$db (default {$d['default']})\n";
        echo "  engines (tables):          " . $list( $d[ 'engines' ] ) . "\n";
        echo "  character sets (columns):  " . $list( $d[ 'charsets' ] ) . "\n";
        echo "  collations (columns):      " . $list( $d[ 'collations' ] ) . "\n";
    }
    echo "all databases\n";
    echo "  engines (tables):          " . $list( $r[ 'totals' ][ 'engines' ] ) . "\n";
    echo "  character sets (columns):  " . $list( $r[ 'totals' ][ 'charsets' ] ) . "\n";
    echo "  collations (columns):      " . $list( $r[ 'totals' ][ 'collations' ] ) . "\n";
    exit( 0 );
}

if ( $mode === 'check' ) {
    $dbs = $use_dbs ?: existing_dbs();
    $collide = [];
    foreach ( $dbs as $db ) {
        try {
            list( , $text, $stop ) = charset_check_report( $db_handle, $db, isset( $keep_by_db[ $db ] ) ? $keep_by_db[ $db ] : [] );
        } catch ( RuntimeException $e ) {
            error_exit( "ERROR: $db: " . $e->getMessage() );
        }
        echo $text;
        if ( $stop ) {
            $collide[] = $db;
        }
    }
    if ( $collide ) {
        echo "unique keys would collide in: " . implode( ' ', $collide ) . "; the export refuses these until they are resolved\n";
        exit( 1 );
    }
    exit( 0 );
}

$shared = charset_shared_databases();
$dbs = $use_dbs ?: $shared;
if ( $bad = array_diff( $dbs, $shared ) ) {
    error_exit( "ERROR: --convert-shared converts only " . implode( ', ', $shared ) . ", not " . implode( ', ', $bad ) );
}
$present = [];
foreach ( $dbs as $db ) {
    $res = schema_query( $db_handle, "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?", $db );
    if ( $res && mysqli_num_rows( $res ) ) {
        $present[] = $db;
    } else {
        echo "$db: not on this host, skipped\n";
    }
}
## Every check first: a collision in any database stops the run before any change
$failed = false;
foreach ( $present as $db ) {
    list( $actions, $problems, $text ) = charset_convert_shared( $db_handle, $db, false, isset( $keep_by_db[ $db ] ) ? $keep_by_db[ $db ] : [] );
    echo $text;
    foreach ( $problems as $p ) {
        echo "ERROR: $p\n";
        $failed = true;
    }
    if ( !$problems ) {
        echo $actions ? "$db: " . ( $apply ? "to do" : "would do" ) . ":\n  " . implode( "\n  ", $actions ) . "\n" : "$db: already in the standard\n";
    }
}
if ( $failed ) {
    error_exit( "ERRORS (nothing was changed)" );
}
if ( !$apply ) {
    echo "dry run: nothing was changed; add --apply to convert\n";
    exit( 0 );
}
foreach ( $present as $db ) {
    list( $actions, $problems ) = charset_convert_shared( $db_handle, $db, true, isset( $keep_by_db[ $db ] ) ? $keep_by_db[ $db ] : [] );
    foreach ( $problems as $p ) {
        echo "ERROR: $p\n";
        $failed = true;
    }
    if ( !$problems && $actions ) {
        echo "$db: converted\n";
    }
}
exit( $failed ? 1 : 0 );
