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
--server-default             : set the server's default character set to utf8mb4 with utf8mb4_unicode_ci; a dry run
                               unless --apply. It writes /etc/my.cnf.d/server-charset.cnf (the file us3lims-roles
                               keeps with lims_db_charset_standard: true), after checking that no option file the
                               server reads after it sets another; restarts MariaDB, waits for it and checks
                               @@character_set_server and @@collation_server. With --apply it runs as root, and
                               refuses while another client runs a statement. It refuses a symbolic link or
                               anything else but a regular file at that path. If the restart fails, the file is
                               put back as it was and MariaDB restarted again. Nothing to do when the server's
                               default is already the standard and its option files keep it so
--apply                      : with --convert-shared or --server-default, make the changes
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
        case "--server-default":
            if ( $mode !== null ) {
                error_exit( "ERROR: give only one of --report, --check, --convert-shared and --server-default\n$notes" );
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
if ( $apply && $mode !== 'convert-shared' && $mode !== 'server-default' ) {
    error_exit( "ERROR: --apply goes with --convert-shared and --server-default only" );
}
if ( $mode === 'server-default' && ( $use_dbs || $keep_text ) ) {
    error_exit( "ERROR: --db and --keep-text don't go with --server-default" );
}

$use_config_file = count( $u_argv ) ? array_shift( $u_argv ) : "db_config.php";
if ( !file_exists( $use_config_file ) ) {
    error_exit( "$use_config_file does not exist\n\nto fix:\n\ncp db_config.php.template $use_config_file\nand edit with appropriate values" );
}
file_perms_must_be( $use_config_file );
require_once $use_config_file;

open_db();
$keep_by_db = charset_keep_by_db( $keep_text );

if ( $mode === 'server-default' ) {
    exit( server_default( $db_handle, $apply ) );
}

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

## --server-default: README.md's "Upgrading a host" step 8, the server's default, by a tool rather than a hand
## edit (ultrascan-tickets#1449). Returns the exit status.
function server_default( $link, $apply ) {
    $file    = charset_server_default_file();
    $want    = charset_server_default_text();
    $roots   = mariadb_option_roots();
    $now     = server_default_values( $link );
    $before  = is_file( $file ) ? (string) file_get_contents( $file ) : null;
    $meta    = $before === null ? null : @lstat( $file );
    $res     = mysqli_query( $link, 'SELECT VERSION()' );
    $version = mariadb_major_minor( $res ? ( mysqli_fetch_row( $res )[ 0 ] ?? '' ) : '' );
    $options = mariadb_server_options( $roots, [], $version );
    $kept    = charset_server_default_settings( $options );
    echo "server default now: " . ( $now ? "{$now[0]} {$now[1]}" : "unknown (" . mysqli_error( $link ) . ")" ) . "\n";
    foreach ( $options as $o ) {
        if ( array_key_exists( $o[ 'option' ], $kept ) ) {
            echo "  {$o['file']} line {$o['line']} ([{$o['group']}]): {$o['option']} = {$o['value']}\n";
        }
    }
    $standard = [ 'utf8mb4', charset_target_collation() ];
    $files_standard = $kept[ 'character-set-server' ] !== null && $kept[ 'collation-server' ] !== null
        && strtolower( $kept[ 'character-set-server' ][ 'value' ] ) === $standard[ 0 ]
        && strtolower( $kept[ 'collation-server' ][ 'value' ] ) === $standard[ 1 ];
    if ( $now === $standard && $files_standard ) {
        echo "the server's default is already utf8mb4 with {$standard[1]}, and its option files keep it so: nothing to do\n";
        return 0;
    }
    ## Only a regular file is written, and put back if MariaDB doesn't restart (review 86-6): a symbolic link would be
    ## replaced by a file, or written through to the file it names; refused before anything is changed.
    $kind = file_exists( $file ) || is_link( $file ) ? filetype( $file ) : null;
    if ( $kind !== null && $kind !== 'file' ) {
        $what = [ 'link' => 'a symbolic link (to ' . @readlink( $file ) . ')', 'dir' => 'a directory' ][ $kind ] ?? "a $kind";
        echo "ERROR: $file is $what, not a file. This tool writes that file, and puts it back as it was if MariaDB"
           . " doesn't restart with it; it does neither to anything else. Replace it with a regular file, or remove it,"
           . " then run this again (nothing was changed)\n";
        return 1;
    }
    $problems = charset_server_default_overrides( mariadb_server_options( $roots, [ $file => $want ], $version ), $file );
    if ( $problems ) {
        foreach ( $problems as $p ) {
            echo "ERROR: $p\n";
        }
        echo "ERRORS: correct the option files named, then run this again (nothing was changed)\n";
        return 1;
    }
    echo $before === $want ? "$file already has:\n" : ( $before === null ? "to write $file:\n" : "to replace $file, which has:\n"
         . preg_replace( '/^/m', '    ', rtrim( $before ) ) . "\nwith:\n" );
    echo preg_replace( '/^/m', '    ', rtrim( $want ) ) . "\n";
    $unit = mariadb_unit();
    echo "then: systemctl restart $unit, wait for it, and check @@character_set_server and @@collation_server\n";
    if ( !$apply ) {
        echo "dry run: nothing was changed; add --apply to do it\n";
        return 0;
    }
    if ( function_exists( 'posix_geteuid' ) && posix_geteuid() !== 0 ) {
        echo "ERROR: --server-default --apply writes $file and restarts MariaDB: run it as root (nothing was changed)\n";
        return 1;
    }
    $busy = server_default_busy( $link );
    if ( $busy ) {
        echo "ERROR: another client is running a statement (" . implode( ', ', $busy ) . "); a restart would cut it off."
           . " Let it finish or stop it, then run this again (nothing was changed)\n";
        return 1;
    }
    if ( $before !== $want ) {
        if ( $before !== null ) {
            $saved = server_default_backup( $file );
            if ( $saved === null ) {
                echo "ERROR: could not save $file before replacing it (nothing was changed)\n";
                return 1;
            }
            echo "original $file saved as $saved\n";
        }
        if ( !server_default_write( $file, $want ) ) {
            echo "ERROR: could not write $file; " . server_default_put_back( $file, $before, $meta ) . "\n";
            return 1;
        }
        echo "wrote $file\n";
    }
    list( $printed, , $print_rc ) = capture( 'my_print_defaults --mysqld' );
    if ( $print_rc === 0 ) {
        $read = charset_print_defaults_values( $printed );
        if ( strtolower( (string) $read[ 'character-set-server' ] ) !== $standard[ 0 ] || strtolower( (string) $read[ 'collation-server' ] ) !== $standard[ 1 ] ) {
            echo "ERROR: MariaDB's own reading of its option files (my_print_defaults --mysqld) gives character-set-server = "
               . ( $read[ 'character-set-server' ] ?? '(none)' ) . " and collation-server = " . ( $read[ 'collation-server' ] ?? '(none)' )
               . "; " . server_default_put_back( $file, $before, $meta ) . "; MariaDB not restarted\n";
            return 1;
        }
    } else {
        echo "note: my_print_defaults is not on this host, so MariaDB's own reading of its option files was not checked\n";
    }
    $why = server_default_restart( $unit );
    if ( $why !== '' ) {
        echo "ERROR: $why\n";
        $back  = server_default_put_back( $file, $before, $meta );
        $again = server_default_restart( $unit );
        echo $back . ( $again === '' ? "; MariaDB restarted with it\n"
                                     : "; MariaDB did not come back either: $again. Check systemctl status $unit\n" );
        return 1;
    }
    $after = server_default_values( server_default_connect() );
    if ( $after !== $standard ) {
        echo "ERROR: MariaDB restarted, but its default is " . ( $after ? implode( ' ', $after ) : 'unknown' )
           . ", not utf8mb4 {$standard[1]}: something the option files don't show sets it (the unit's command line?)."
           . " $file is kept\n";
        return 1;
    }
    echo "MariaDB restarted; the server's default is now utf8mb4 with {$standard[1]}\n";
    return 0;
}

## [ @@character_set_server, @@collation_server ], or null.
function server_default_values( $link ) {
    $res = $link ? mysqli_query( $link, 'SELECT @@character_set_server, @@collation_server' ) : false;
    $row = $res ? mysqli_fetch_row( $res ) : null;
    return $row ? [ strtolower( $row[ 0 ] ), strtolower( $row[ 1 ] ) ] : null;
}

## A new connection with db_config.php's login, or false.
function server_default_connect() {
    global $dbhost, $user, $passwd;
    return @mysqli_connect( $dbhost, $user, $passwd );
}

## The other clients running a statement, as user@host. A sleeping connection is a pool, not a user.
function server_default_busy( $link ) {
    $busy = [];
    $res = mysqli_query( $link, 'SHOW PROCESSLIST' );
    while ( $res && ( $row = mysqli_fetch_assoc( $res ) ) ) {
        if ( (int) $row[ 'Id' ] === (int) mysqli_thread_id( $link ) || in_array( strtolower( (string) $row[ 'Command' ] ), [ 'sleep', 'daemon' ], true ) ) {
            continue;
        }
        $busy[] = $row[ 'User' ] . '@' . preg_replace( '/:\d+$/', '', (string) $row[ 'Host' ] );
    }
    return array_values( array_unique( $busy ) );
}

## MariaDB's systemd unit: mariadb, else mysqld, else mysql.
function mariadb_unit() {
    foreach ( [ 'mariadb', 'mysqld', 'mysql' ] as $unit ) {
        list( $out ) = capture( "systemctl show -p LoadState $unit.service" );
        if ( trim( $out ) === 'LoadState=loaded' ) {
            return $unit;
        }
    }
    return 'mariadb';
}

## A copy of $file in ~us3/lims/etc/uslims_charset-backup-<time>-pid<pid>/ (mode 700), outside the
## option file directories, so the server never reads it. Its path, or null.
function server_default_backup( $file ) {
    $us3 = function_exists( 'posix_getpwnam' ) ? posix_getpwnam( 'us3' ) : false;
    $dir = ( $us3 ? $us3[ 'dir' ] . '/lims/etc' : '/root' ) . '/uslims_charset-backup-' . date( 'Ymd-His' ) . '-pid' . getmypid();
    if ( !is_dir( $dir ) && !@mkdir( $dir, 0700, true ) ) {
        return null;
    }
    $copy = "$dir/" . basename( $file );
    return @copy( $file, $copy ) && @chmod( $copy, 0600 ) ? $copy : null;
}

## Writes $text to $file, root's, mode 644 as an option file is. Whether it did.
function server_default_write( $file, $text ) {
    if ( !is_dir( dirname( $file ) ) && !@mkdir( dirname( $file ), 0755, true ) ) {
        return false;
    }
    $tmp = "$file.uslims_charset-" . getmypid() . '.tmp';
    ## 644 whatever root's umask: the server reads its option files as mysql, as it does the rest of /etc/my.cnf.d.
    $ok  = @file_put_contents( $tmp, $text ) === strlen( $text ) && @chmod( $tmp, 0644 ) && @rename( $tmp, $file ); // NOSONAR a root-owned server option file, world-readable like its neighbours
    @unlink( $tmp );
    return $ok && file_get_contents( $file ) === $text;
}

## $file as it was before this run: $before's text with its owner, group and mode ($meta, lstat()), or no
## file when $before is null. Checked after: what it says is what $file then is (review 86-5).
function server_default_put_back( $file, $before, $meta ) {
    if ( $before === null ) {
        @unlink( $file );
        clearstatcache( true, $file );
        return file_exists( $file ) ? "ERROR: could not take $file away again; remove it" : "$file taken away again, as it was";
    }
    $tmp = "$file.uslims_charset-" . getmypid() . '.tmp';
    $ok  = @file_put_contents( $tmp, $before ) === strlen( $before ) && @chmod( $tmp, $meta[ 'mode' ] & 07777 )
        && @chown( $tmp, $meta[ 'uid' ] ) && @chgrp( $tmp, $meta[ 'gid' ] ) && @rename( $tmp, $file );
    @unlink( $tmp );
    clearstatcache( true, $file );
    $now = @lstat( $file );
    if ( !$ok || !$now || (string) @file_get_contents( $file ) !== $before || ( $now[ 'mode' ] & 07777 ) !== ( $meta[ 'mode' ] & 07777 )
         || $now[ 'uid' ] !== $meta[ 'uid' ] || $now[ 'gid' ] !== $meta[ 'gid' ] ) {
        return "ERROR: could not put $file back as it was (mode " . decoct( $meta[ 'mode' ] & 07777 ) . "); its copy is in the backup directory named above";
    }
    return "$file put back as it was (its text, owner and mode " . decoct( $meta[ 'mode' ] & 07777 ) . ")";
}

## Restarts MariaDB and waits up to two minutes for db_config.php's login to connect. '' or why not.
function server_default_restart( $unit ) {
    list( $out, $err, $rc ) = capture( "systemctl restart $unit" );
    if ( $rc !== 0 ) {
        return "systemctl restart $unit failed (exit $rc): " . trim( $err !== '' ? $err : $out );
    }
    for ( $i = 0; $i < 120; $i++ ) {
        $link = server_default_connect();
        if ( $link ) {
            mysqli_close( $link );
            return '';
        }
        sleep( 1 );
    }
    return "MariaDB did not take connections within two minutes of systemctl restart $unit";
}
