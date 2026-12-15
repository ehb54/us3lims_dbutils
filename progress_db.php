<?php

## Progress for dbupgrade's stage1 and stage2 (ultrascan-tickets#1445): the long phases on a large host --
## the character set check, the record counts, each instance's dump, table fingerprints, compression and
## import, the package and its extraction, the check of every dump before anything is dropped -- show the
## percent done, a rate and an ETA, with the instance's place (i/n), as progress.php shows them: on a
## terminal one line rewritten in place every second, otherwise (a log or a pipe) a plain line every 60
## seconds, and a last line with the time each took.
##
## Nothing here changes what a phase does: the commands, statements and files are the same. It only watches
## them: the size of a file, how far a process has read one (/proc/<pid>/fdinfo), the server's process list
## and its row counters, read on a second connection of its own.

require_once __DIR__ . "/progress.php";
require_once __DIR__ . "/charset.php";

## The second connection: it only reads the server's counters, process list and table sizes, while the
## stage's own connection or command is busy. null when it can't connect (the progress then moves a table
## at a time).
function progress_db_link() {
    global $dbhost, $user, $passwd;
    if ( !array_key_exists( 'progress_db_link', $GLOBALS ) ) {
        $GLOBALS[ 'progress_db_link' ] = @mysqli_connect( $dbhost, $user, $passwd ) ?: null;
    }
    return $GLOBALS[ 'progress_db_link' ];
}

## Rows the server has read so far, every session together (Handler_read_next and Handler_read_rnd_next:
## the index and table scans the checks, dumps and counts make), counted as a statement runs. On a host kept
## idle for the upgrade they are the stage's own reads. null when they can't be read.
function progress_db_rows_read() {
    $link = progress_db_link();
    $res  = $link ? mysqli_query( $link, "SELECT SUM( VARIABLE_VALUE ) FROM information_schema.GLOBAL_STATUS"
                                         . " WHERE VARIABLE_NAME IN ( 'HANDLER_READ_NEXT', 'HANDLER_READ_RND_NEXT' )" ) : false;
    $row  = $res ? mysqli_fetch_row( $res ) : null;
    return $row && $row[ 0 ] !== null ? (int) $row[ 0 ] : null;
}

## $db's tables in SHOW TABLES order, the order mysqldump and table_record_counts.php take them:
## [ name => [ 'rows' => the server's estimate, 'bytes' => data size ] ]. Empty when unreadable.
function progress_db_tables( $db ) {
    $link = progress_db_link();
    if ( !$link || !preg_match( '/^[A-Za-z0-9_$]+$/', $db ) ) {
        return [];
    }
    $sizes = [];
    $res   = mysqli_query( $link, "SELECT TABLE_NAME, TABLE_ROWS, DATA_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$db'" );
    foreach ( $res ? mysqli_fetch_all( $res ) : [] as $r ) {
        $sizes[ $r[ 0 ] ] = [ 'rows' => (int) $r[ 1 ], 'bytes' => (int) $r[ 2 ] ];
    }
    $out = [];
    $res = mysqli_query( $link, "SHOW TABLES FROM `$db`" );
    foreach ( $res ? mysqli_fetch_all( $res ) : [] as $r ) {
        $out[ $r[ 0 ] ] = isset( $sizes[ $r[ 0 ] ] ) ? $sizes[ $r[ 0 ] ] : [ 'rows' => 0, 'bytes' => 0 ];
    }
    return $out;
}

## "2/8 uslims3_demo": $db's place among $dbs
function progress_db_place( $db, array $dbs ) {
    $i = array_search( $db, array_values( $dbs ), true );
    return ( $i === false ? '?' : $i + 1 ) . "/" . count( $dbs ) . " $db";
}

## A display for a step. $unit 'bytes' shows the bytes and their rate; 'rows' the rows read per second.
## $p['at'] says where it is ("table 12/48 rawData"). A terminal's output is first set to give the script's
## own lines the open progress line's place (progress_ob_wipe()).
function progress_db_new( $label, $total, $unit, $out = null, $tty = null, $log_interval = 60 ) {
    $p = progress_new( $label, max( 1, $total ), 0, 0, $out, $tty, $log_interval );
    $p['fields'] = 'progress_db_fields';
    $p['unit']   = $unit;
    $p['at']     = '';
    $p['rows0']  = $unit === 'rows' ? progress_db_rows_read() : null;
    $p['rows']   = [];
    if ( $p['tty'] && $p['out'] === STDOUT && empty( $GLOBALS[ 'progress_db_ob' ] ) ) {
        ob_start( 'progress_ob_wipe', 1 );
        $GLOBALS[ 'progress_db_ob' ] = true;
    }
    return $p;
}

## A new label ($p's next database): on a terminal it is drawn at the next update, not up to a second later.
function progress_db_label( array &$p, $label ) {
    if ( $p['label'] !== $label && $p['tty'] ) {
        $p['shown'] = 0;
    }
    $p['label'] = $label;
}

## Records the rows read so far, for the rows rate.
function progress_db_rows( array &$p ) {
    if ( $p['unit'] !== 'rows' || $p['rows0'] === null ) {
        return;
    }
    $now = progress_db_rows_read();
    if ( $now === null ) {
        return;
    }
    $p['rows'][] = [ microtime( true ), $now - $p['rows0'] ];
    while ( count( $p['rows'] ) > 2 && $p['rows'][ 1 ][ 0 ] <= microtime( true ) - 30 ) {
        array_shift( $p['rows'] );
    }
}

## label, percent, the ETA (or how long it took), then the amount and its rate, then where it is
function progress_db_fields( array $p, $when, $rate ) {
    $pct    = $p['bytes'] > 0 ? min( 100, floor( 1000 * $p['done'] / $p['bytes'] ) / 10 ) : 100;
    $fields = [ sprintf( "  %s %5.1f%%", $p['label'], $pct ), $when ];
    if ( $p['unit'] === 'bytes' ) {
        $fields[] = progress_bytes_pair( $p['done'], $p['bytes'] );
        $fields[] = progress_rate_text( $rate );
    } elseif ( count( $p['rows'] ) ) {
        ## the rows the server read: over the last 30 seconds, or since the start for the last line
        $last  = end( $p['rows'] );
        $first = strpos( $when, 'done in' ) === 0 ? [ $p['start'], 0 ] : reset( $p['rows'] );
        $secs  = $last[ 0 ] - $first[ 0 ];
        if ( $secs > 0 ) {
            $fields[] = progress_db_count_text( ( $last[ 1 ] - $first[ 1 ] ) / $secs ) . " rows/s";
        }
    }
    if ( $p['at'] !== '' ) {
        $fields[] = $p['at'];
    }
    return implode( "  ", $fields );
}

## 950, 12.3k, 4.5M
function progress_db_count_text( $n ) {
    if ( $n >= 1e6 ) {
        return sprintf( "%.1fM", $n / 1e6 );
    }
    if ( $n >= 1e4 ) {
        return sprintf( "%.1fk", $n / 1e3 );
    }
    return sprintf( "%d", round( $n ) );
}

function progress_db_finish( array &$p ) {
    progress_db_rows( $p );
    if ( isset( $p['final'] ) ) {
        list( $p['label'], $p['at'] ) = $p['final'];
    }
    progress_finish( $p, $p['bytes'], 0 );
}

## ---------------------------------------------------------------- charset.php's reads

## charset_columns() of $db on the second connection; none when they can't be read (the check itself then
## reports that, as it always has).
function progress_db_columns( $db ) {
    $link = progress_db_link();
    try {
        return $link ? charset_columns( $link, $db ) : [];
    } catch ( RuntimeException $e ) {
        return [];
    }
}

## The statements charset_export_checks() makes of $db: one scan per latin1 or utf8mb4 column
## (charset_encoding_check()), then one per unique key holding text that utf8mb4_unicode_ci would compare
## otherwise (charset_collisions(); a key whose repaired values differ is read a second time, within its
## own share). [ [ db, what, table ], ... ]
function progress_db_check_plan( $db ) {
    $link = progress_db_link();
    if ( !$link ) {
        return [];
    }
    $plan = [];
    $text = [];
    foreach ( progress_db_columns( $db ) as $c ) {
        $text[ $c[ 'TABLE_NAME' ] ][ $c[ 'COLUMN_NAME' ] ] = $c[ 'COLLATION_NAME' ];
        if ( in_array( $c[ 'CHARACTER_SET_NAME' ], [ 'latin1', 'utf8mb4' ], true ) ) {
            $plan[] = [ $db, 'text', $c[ 'TABLE_NAME' ] ];
        }
    }
    $res = schema_query( $link, "SELECT TABLE_NAME, INDEX_NAME, GROUP_CONCAT( COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR '\\t' )"
                         . " FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND NON_UNIQUE = 0"
                         . " GROUP BY TABLE_NAME, INDEX_NAME ORDER BY TABLE_NAME, INDEX_NAME", $db );
    foreach ( $res ? mysqli_fetch_all( $res ) : [] as $k ) {
        if ( !isset( $text[ $k[ 0 ] ] ) ) {
            continue;
        }
        foreach ( explode( "\t", $k[ 2 ] ) as $cn ) {
            $coll = isset( $text[ $k[ 0 ] ][ $cn ] ) ? $text[ $k[ 0 ] ][ $cn ] : null;
            if ( $coll !== null && $coll !== 'utf8mb4_bin' && $coll !== charset_target_collation() ) {
                $plan[] = [ $db, 'keys', $k[ 0 ] ];
                break;
            }
        }
    }
    return $plan;
}

## The statements charset_write_record() makes of $db: a fingerprint of every table but $skip and dbutils'
## own, then the text lengths of those holding text.
function progress_db_record_plan( $db, array $skip ) {
    $link = progress_db_link();
    if ( !$link ) {
        return [];
    }
    $plan = $lengths = [];
    $skip = array_merge( $skip, dbutils_owned_tables() );
    $seen = [];
    foreach ( progress_db_columns( $db ) as $c ) {
        $t = $c[ 'TABLE_NAME' ];
        if ( in_array( $t, $skip, true ) ) {
            continue;
        }
        if ( !isset( $seen[ $t ] ) ) {
            $plan[]     = [ $db, 'fingerprint', $t ];
            $seen[ $t ] = true;
        }
        if ( $c[ 'CHARACTER_SET_NAME' ] !== null ) {
            $lengths[ $t ] = [ $db, 'length', $t ];
        }
    }
    return array_merge( $plan, array_values( $lengths ) );
}

## The statements charset_import_finish() makes of $db with its record (the export's): the repair of each
## column it lists, then a fingerprint of each table it lists.
function progress_db_import_plan( $db, $record_file ) {
    $record = @json_decode( (string) @file_get_contents( $record_file ), true );
    if ( !is_array( $record ) || !isset( $record[ 'repair' ], $record[ 'tables' ] ) ) {
        return [];
    }
    $plan = [];
    foreach ( $record[ 'repair' ] as $tc ) {
        $plan[] = [ $db, 'repair', explode( '.', $tc, 2 )[ 0 ] ];
    }
    foreach ( array_keys( $record[ 'tables' ] ) as $t ) {
        $plan[] = [ $db, 'fingerprint', (string) $t ];
    }
    return $plan;
}

## Shows a step of charset.php's reads until progress_db_sql_end(). $plan: the statements, from the
## progress_db_*_plan() functions, of the databases in $dbs ($place: their place among all the stage's,
## for the label). Each statement counts its table's data size; one that runs long moves with the rows the
## server reads against the table's estimate, up to its share.
function progress_db_sql_begin( $label, array $plan, array $place, $out = null, $tty = null, $log_interval = 60 ) {
    $sizes = [];
    $left  = [];
    $total = 0;
    foreach ( $plan as $s ) {
        list( $db, $what, $t ) = $s;
        if ( !isset( $sizes[ $db ] ) ) {
            $sizes[ $db ] = progress_db_tables( $db );
        }
        $size = isset( $sizes[ $db ][ $t ] ) ? $sizes[ $db ][ $t ] : [ 'rows' => 0, 'bytes' => 0 ];
        $w    = max( 1, $size[ 'bytes' ] );
        $left[ "$db\t$what\t$t" ][] = [ $w, $size[ 'rows' ] ];
        $total += $w;
    }
    $p = progress_db_new( $label, $total, 'rows', $out, $tty, $log_interval );
    $p['sql'] = [ 'left' => $left, 'place' => $place, 'name' => $label, 'cur' => null, 'base' => null, 'done_before' => 0 ];
    $dbs = array_values( array_unique( array_column( $plan, 0 ) ) );
    if ( count( $dbs ) === 1 ) {
        $p['label'] = "$label " . progress_db_place( $dbs[ 0 ], $place );
    } elseif ( $dbs ) {
        ## a step over several databases ends with a line for all of them
        $p['label']    = "$label " . progress_db_place( $dbs[ 0 ], $place );
        $p['final']    = [ $label, count( $dbs ) . " databases" ];
    }
    if ( count( $dbs ) === 1 ) {
        $p['final'] = [ $p['label'], count( array_unique( array_column( $plan, 2 ) ) ) . " tables" ];
    }
    $GLOBALS[ 'progress_db_step' ] = $p;
    charset_watch( 'progress_db_sql_watch' );
}

## charset.php's watcher: ( $db, $table, $what ) as a statement starts, () while one runs.
function progress_db_sql_watch( $db = null, $table = null, $what = null ) {
    $p = &$GLOBALS[ 'progress_db_step' ];
    $s = &$p['sql'];
    $rows = progress_db_rows_read();
    if ( $db !== null ) {
        ## the statement before this one is done
        if ( $s['cur'] ) {
            $p['done'] = max( $p['done'], $s['done_before'] + $s['cur'][ 0 ] );
        }
        $s['done_before'] = $p['done'];
        $s['cur'] = null;
        $key = "$db\t$what\t$table";
        ## one the plan doesn't list moves nothing (the plan follows charset.php's own choice of statements)
        if ( !empty( $s['left'][ $key ] ) ) {
            $s['cur']  = array_shift( $s['left'][ $key ] );
            $s['base'] = $rows;
            progress_db_label( $p, $s['name'] . " " . progress_db_place( $db, $s['place'] ) );
            $p['at'] = "$table ($what)";
        }
    }
    $done = $p['done'];
    if ( $s['cur'] && $rows !== null && $s['base'] !== null && $s['cur'][ 1 ] > 0 ) {
        $done = $s['done_before'] + (int) ( $s['cur'][ 0 ] * min( 1, ( $rows - $s['base'] ) / $s['cur'][ 1 ] ) );
    }
    progress_db_rows( $p );
    progress_update( $p, $done, 0 );
}

function progress_db_sql_end() {
    charset_watch( null );
    progress_db_finish( $GLOBALS[ 'progress_db_step' ] );
    unset( $GLOBALS[ 'progress_db_step' ] );
}

## ---------------------------------------------------------------- commands

## How far the processes under $pid have read $path: the furthest position any of them has it open at
## (/proc/<pid>/fdinfo), or null when none has it open.
function progress_db_file_pos( $pid, $path ) {
    $best = null;
    foreach ( progress_descendants( $pid ) as $p ) {
        foreach ( glob( "/proc/$p/fd/*" ) ?: [] as $fd ) {
            if ( @readlink( $fd ) !== $path ) {
                continue;
            }
            $info = @file_get_contents( "/proc/$p/fdinfo/" . basename( $fd ) );
            if ( $info !== false && preg_match( '/^pos:\s*(\d+)/m', $info, $m ) ) {
                $best = max( (int) $best, (int) $m[ 1 ] );
            }
        }
    }
    return $best;
}

## Runs $cmd as run_cmd() does, showing how far it has read $file (pigz compressing a dump, tar extracting
## the package, zcat for an import). Returns run_cmd()'s text.
function progress_db_run_reading( $label, $cmd, $file, $out = null, $tty = null, $log_interval = 60 ) {
    clearstatcache();
    $path  = realpath( $file );
    $total = $path === false ? 0 : (int) filesize( $path );
    $p     = progress_db_new( $label, $total, 'bytes', $out, $tty, $log_interval );
    $last  = 0;
    return run_cmd_progress( $cmd, $p, function ( $pid, $output ) use ( $path, $total, &$last ) {
        if ( !$pid ) {
            return [ $total, 0 ];
        }
        $pos = $path === false ? null : progress_db_file_pos( $pid, $path );
        if ( $pos !== null ) {
            $last = max( $last, min( $pos, $total ) );
        }
        return [ $last, 0 ];
    } );
}

## Runs $cmd as run_cmd() does, showing how far $file has grown towards $total bytes (tar writing the
## package of $total bytes of files).
function progress_db_run_writing( $label, $cmd, $file, $total, $out = null, $tty = null, $log_interval = 60 ) {
    $p = progress_db_new( $label, $total, 'bytes', $out, $tty, $log_interval );
    return run_cmd_progress( $cmd, $p, function ( $pid, $output ) use ( $file, $total ) {
        if ( !$pid ) {
            return [ $total, 0 ];
        }
        clearstatcache();
        return [ min( $total, file_exists( $file ) ? (int) filesize( $file ) : 0 ), 0 ];
    } );
}

## Runs mysqldump's $cmd for $db as run_cmd() does, showing how far it is through the tables, each by its
## data size: the table its SELECT reads (the process list), and in that table the rows the server has
## read against its estimate. $ignored: the tables it leaves out.
function progress_db_run_dump( $label, $cmd, $db, array $ignored, $out = null, $tty = null, $log_interval = 60 ) {
    $tables = array_diff_key( progress_db_tables( $db ), array_flip( $ignored ) );
    $before = [];
    $total  = 0;
    foreach ( $tables as $t => $s ) {
        $before[ $t ] = $total;
        $total += $s[ 'bytes' ];
    }
    $names = array_keys( $tables );
    $p     = progress_db_new( $label, $total, 'bytes', $out, $tty, $log_interval );
    $state = [ 'table' => null, 'base' => null ];
    return run_cmd_progress( $cmd, $p, function ( $pid, $output ) use ( &$p, $db, $tables, $before, $total, $names, &$state ) {
        if ( !$pid ) {
            $p['at'] = "table " . count( $names ) . "/" . count( $names );
            return [ $total, 0 ];
        }
        $rows = progress_db_rows_read();
        $t    = progress_db_dump_table( $db );
        if ( $t !== null && isset( $tables[ $t ] ) && $t !== $state[ 'table' ] ) {
            $state = [ 'table' => $t, 'base' => $rows ];
        }
        $t = $state[ 'table' ];
        if ( $t === null ) {
            return [ 0, 0 ];
        }
        $p['at'] = "table " . ( array_search( $t, $names, true ) + 1 ) . "/" . count( $names ) . " $t";
        $in = $rows !== null && $state[ 'base' ] !== null && $tables[ $t ][ 'rows' ] > 0
            ? min( 1, ( $rows - $state[ 'base' ] ) / $tables[ $t ][ 'rows' ] ) : 0;
        return [ $before[ $t ] + (int) ( $tables[ $t ][ 'bytes' ] * $in ), 0 ];
    } );
}

## The table mysqldump is reading from $db now (its SELECT in the process list), or null.
function progress_db_dump_table( $db ) {
    $link = progress_db_link();
    $res  = $link ? mysqli_query( $link, "SELECT INFO FROM information_schema.PROCESSLIST WHERE DB = '"
                                         . mysqli_real_escape_string( $link, $db ) . "'"
                                         . " AND INFO LIKE 'SELECT /*!40001 SQL_NO_CACHE */ %'" ) : false;
    foreach ( $res ? mysqli_fetch_all( $res ) : [] as $r ) {
        if ( preg_match( '/ FROM `((?:[^`]|``)+)`/', $r[ 0 ], $m ) ) {
            return str_replace( '``', '`', $m[ 1 ] );
        }
    }
    return null;
}

## The record counts of the databases $dbs: table_record_counts.php writes a line per table, in SHOW
## TABLES order. Each table counts by its estimated rows; the one being counted moves with the rows the
## server reads. One display for all of them: progress_db_counts_run() for each, then progress_db_finish().
function progress_db_counts_begin( $label, array $dbs, $out = null, $tty = null, $log_interval = 60 ) {
    $plan  = [];
    $total = 0;
    foreach ( $dbs as $db ) {
        $tables = array_diff_key( progress_db_tables( $db ), array_flip( dbutils_owned_tables() ) );
        $plan[ $db ] = [ 'offset' => $total, 'tables' => [] ];
        foreach ( $tables as $t => $s ) {
            $plan[ $db ][ 'tables' ][] = [ $t, max( 1, $s[ 'rows' ] ) ];
            $total += max( 1, $s[ 'rows' ] );
        }
    }
    $p = progress_db_new( $label, $total, 'rows', $out, $tty, $log_interval );
    $p['open']   = true;
    $p['counts'] = [ 'plan' => $plan, 'dbs' => $dbs, 'name' => $label ];
    $p['final']  = [ $label, count( $dbs ) . " databases" ];
    return $p;
}

## Runs $cmd (table_record_counts.php for $db into $file) as run_cmd() does, within $p.
function progress_db_counts_run( array &$p, $cmd, $db, $file ) {
    $plan        = $p['counts']['plan'][ $db ];
    progress_db_label( $p, $p['counts']['name'] . " " . progress_db_place( $db, $p['counts']['dbs'] ) );
    $tables      = $plan[ 'tables' ];
    $state       = [ 'k' => -1, 'base' => null ];
    return run_cmd_progress( $cmd, $p, function ( $pid, $output ) use ( &$p, $plan, $tables, $file, &$state ) {
        $n   = count( $tables );
        $sum = function ( $k ) use ( $tables ) {
            return array_sum( array_column( array_slice( $tables, 0, $k ), 1 ) );
        };
        if ( !$pid ) {
            $p['at'] = "table $n/$n";
            return [ $plan[ 'offset' ] + $sum( $n ), 0 ];
        }
        clearstatcache();
        $k    = min( $n, file_exists( $file ) ? substr_count( (string) file_get_contents( $file ), "\n" ) : 0 );
        $rows = progress_db_rows_read();
        if ( $k !== $state[ 'k' ] ) {
            $state = [ 'k' => $k, 'base' => $rows ];
        }
        $done = $sum( $k );
        if ( $k < $n ) {
            $p['at'] = "table " . ( $k + 1 ) . "/$n " . $tables[ $k ][ 0 ];
            if ( $rows !== null && $state[ 'base' ] !== null ) {
                $done += (int) ( $tables[ $k ][ 1 ] * min( 1, ( $rows - $state[ 'base' ] ) / $tables[ $k ][ 1 ] ) );
            }
        }
        progress_db_rows( $p );
        return [ $plan[ 'offset' ] + $done, 0 ];
    } );
}

## For preflight_instance_imports() (dump_insert_columns()): how far the reading of the dumps $files has
## got, by how far the process reading each has read it. Ends with progress_db_reader_end().
function progress_db_reader( $label, array $files, array $place, $out = null, $tty = null, $log_interval = 60 ) {
    clearstatcache();
    $offsets = [];
    $total   = 0;
    foreach ( $files as $db => $list ) {
        foreach ( $list as $f ) {
            $offsets[ $f ] = [ $total, $db, realpath( $f ) ];
            $total += is_file( $f ) ? (int) filesize( $f ) : 0;
        }
    }
    $p = progress_db_new( $label, $total, 'bytes', $out, $tty, $log_interval );
    $p['final'] = [ $label, count( $files ) . " databases" ];
    $GLOBALS[ 'progress_db_reader' ] = [ 'p' => $p, 'offsets' => $offsets, 'next' => 0, 'name' => $label, 'place' => $place, 'file' => null ];
    return 'progress_db_reader_line';
}

## dump_insert_columns()'s call as it reads each line of $file: measures at most once a second, and at
## once when a file starts. null: every dump is read.
function progress_db_reader_line( $file ) {
    if ( $file === null ) {
        progress_db_reader_end();
        return;
    }
    if ( !isset( $GLOBALS[ 'progress_db_reader' ] ) ) {
        return;
    }
    $r = &$GLOBALS[ 'progress_db_reader' ];
    if ( !isset( $r[ 'offsets' ][ $file ] ) ) {
        return;
    }
    list( $offset, $db, $path ) = $r[ 'offsets' ][ $file ];
    if ( $file !== $r[ 'file' ] ) {
        $r[ 'file' ] = $file;
        $r[ 'next' ] = 0;
        progress_db_label( $r[ 'p' ], $r[ 'name' ] . " " . progress_db_place( $db, $r[ 'place' ] ) );
    }
    if ( microtime( true ) < $r[ 'next' ] ) {
        return;
    }
    $began = microtime( true );
    $pos   = $path === false ? null : progress_db_file_pos( getmypid(), $path );
    progress_update( $r[ 'p' ], $offset + (int) $pos, 0 );
    $r[ 'next' ] = microtime( true ) + max( 1, 4 * ( microtime( true ) - $began ) );
}

function progress_db_reader_end() {
    if ( isset( $GLOBALS[ 'progress_db_reader' ] ) ) {
        progress_db_finish( $GLOBALS[ 'progress_db_reader' ][ 'p' ] );
        unset( $GLOBALS[ 'progress_db_reader' ] );
    }
}
