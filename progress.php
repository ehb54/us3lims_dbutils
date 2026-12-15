<?php

## Progress for a long shell command (uslims_db_binary_backup.php's copy and sha256 verify,
## ultrascan-tickets#1442): the percent done, the rate and an ETA while the command runs. On a
## terminal that is one line, rewritten in place every second; otherwise (a log or a pipe) a
## plain line every 60 seconds.
##
## run_cmd_progress() runs the command as utility.php's run_cmd() does: the same
## /bin/sh -c "<command> 2>&1", the same returned text and the same stop on a non-zero exit.
## Only the waiting differs: it reads the output as it comes and measures the progress meanwhile.

## A new progress display. $after_bytes are bytes a later pass will read, which the ETA counts
## (the verify's first pass counts the second's). $out is where it writes (STDOUT when null);
## $tty says whether that is a terminal (found out when null).
function progress_new( $label, $total_bytes, $total_files, $after_bytes = 0, $out = null, $tty = null, $log_interval = 60 ) {
    if ( $out === null ) {
        $out = STDOUT;
    }
    if ( $tty === null ) {
        $tty = progress_isatty( $out );
    }
    $now = microtime( true );
    return [
        'label'      => $label,
        'bytes'      => (int) $total_bytes,
        'files'      => (int) $total_files,
        'after'      => (int) $after_bytes,
        'out'        => $out,
        'tty'        => (bool) $tty,
        'every'      => $tty ? 1 : $log_interval,
        'start'      => $now,
        ## a terminal shows the first line at once; a log waits a whole interval
        'shown'      => $tty ? $now - 1 : $now,
        'drawn'      => 0,
        'done'       => 0,
        'done_files' => 0,
        'samples'    => [],
        'tz'         => progress_timezone(),
    ];
}

## Records how far the work is ($bytes and $files done; neither goes back) and shows the line
## when it's due.
function progress_update( array &$p, $bytes, $files, $now = null ) {
    if ( $now === null ) {
        $now = microtime( true );
    }
    $p['done']       = max( $p['done'], (int) $bytes );
    $p['done_files'] = max( $p['done_files'], (int) $files );
    $p['samples'][]  = [ $now, $p['done'] ];
    ## the rate is over the last 30 seconds: keep one sample from before that
    while ( count( $p['samples'] ) > 2 && $p['samples'][1][0] <= $now - 30 ) {
        array_shift( $p['samples'] );
    }
    if ( $now - $p['shown'] >= $p['every'] ) {
        progress_show( $p, progress_line( $p, $now ) );
        $p['shown'] = $now;
    }
}

## The last line: how long it took and the average rate. On a terminal it ends the line.
function progress_finish( array &$p, $bytes, $files, $now = null ) {
    if ( $now === null ) {
        $now = microtime( true );
    }
    $p['done']       = max( $p['done'], (int) $bytes );
    $p['done_files'] = max( $p['done_files'], (int) $files );
    $elapsed = $now - $p['start'];
    progress_show( $p, progress_fields( $p, "done in " . progress_duration( $elapsed ), $elapsed > 0 ? $p['done'] / $elapsed : 0 ) );
    if ( $p['tty'] ) {
        progress_line_end();
    }
    $p['drawn'] = 0;
}

## Ends a line drawn on a terminal, so an error that follows starts on a line of its own.
function progress_abort( array &$p ) {
    if ( $p['tty'] ) {
        progress_line_end();
    }
    $p['drawn'] = 0;
}

## Ends a line a progress display left open on a terminal, so what is written next starts on a line
## of its own: error_exit() calls it before its message. Nothing to do when no line is open.
function progress_line_end() {
    $open = progress_open_line();
    if ( $open ) {
        fwrite( $open[ 0 ], "\n" );
    }
    $GLOBALS[ 'progress_open_line' ] = null;
}

## For ob_start() while a progress line may be open on a terminal (dbupgrade's stages): the script's
## own output takes the open line's place, and the display's next update draws it again below. The
## blanks over the line fit the terminal's width now, as progress_show()'s do, so a terminal that has
## narrowed since the line was drawn doesn't wrap them.
function progress_ob_wipe( $text ) {
    $open = progress_open_line();
    if ( !$open || $text === '' ) {
        return $text;
    }
    $GLOBALS[ 'progress_open_line' ] = null;
    return "\r" . str_repeat( ' ', max( 0, min( $open[ 1 ], progress_tty_width() - 1 ) ) ) . "\r" . $text;
}

## The line left open on a terminal, [ stream, its width ], or null.
function progress_open_line() {
    return isset( $GLOBALS[ 'progress_open_line' ] ) ? $GLOBALS[ 'progress_open_line' ] : null;
}

function progress_show( array &$p, $line ) {
    if ( $p['tty'] ) {
        ## a line wider than the terminal would wrap, and \r would then redraw only its last row:
        ## cut it, and the blanks over the line before, to the width the terminal has now
        $width = progress_tty_width();
        $line  = substr( $line, 0, $width - 1 );
        $pad   = max( 0, min( $p['drawn'], $width - 1 ) - strlen( $line ) );
        fwrite( $p['out'], "\r" . $line . str_repeat( ' ', $pad ) );
        $p['drawn'] = strlen( $line );
        $GLOBALS[ 'progress_open_line' ] = [ $p['out'], strlen( $line ) + $pad ];
    } else {
        fwrite( $p['out'], "$line\n" );
    }
}

## The line while it runs. The ETA counts the bytes left in this pass and those of a later one.
function progress_line( array $p, $now ) {
    $rate = progress_rate( $p, $now );
    $left = max( 0, $p['bytes'] - $p['done'] ) + $p['after'];
    $eta  = $rate > 0
        ? "ETA " . progress_clock( $now + $left / $rate, $now, $p['tz'] ) . " (" . progress_duration( $left / $rate ) . ")"
        : "ETA --";
    return progress_fields( $p, $eta, $rate );
}

## label, percent, then the ETA (or how long it took), so a narrow terminal cuts the rest first.
## A display may give its own: $p['fields']( $p, $when, $rate ) (progress_db.php's do).
function progress_fields( array $p, $when, $rate ) {
    if ( isset( $p['fields'] ) ) {
        return call_user_func( $p['fields'], $p, $when, $rate );
    }
    $pct = $p['bytes'] > 0 ? min( 100, floor( 1000 * $p['done'] / $p['bytes'] ) / 10 ) : 100;
    return sprintf( "  %s %5.1f%%  %s  %s  %s  %d/%d files",
                    $p['label'], $pct, $when, progress_bytes_pair( $p['done'], $p['bytes'] ),
                    progress_rate_text( $rate ), $p['done_files'], $p['files'] );
}

## Bytes per second over the last 30 seconds, or since the start while that is under 5 seconds.
function progress_rate( array $p, $now ) {
    $first = reset( $p['samples'] );
    $last  = end( $p['samples'] );
    if ( $first && $last[0] - $first[0] >= 5 ) {
        return ( $last[1] - $first[1] ) / ( $last[0] - $first[0] );
    }
    $elapsed = $now - $p['start'];
    return $elapsed > 0 ? $p['done'] / $elapsed : 0;
}

## "93.7/194.4 GB": both in the total's unit (powers of 1000, as df -H and du --si count)
function progress_bytes_pair( $done, $total ) {
    foreach ( [ 'TB' => 1e12, 'GB' => 1e9, 'MB' => 1e6, 'kB' => 1e3 ] as $unit => $size ) {
        if ( $total >= $size ) {
            return sprintf( "%.1f/%.1f %s", $done / $size, $total / $size, $unit );
        }
    }
    return sprintf( "%d/%d B", $done, $total );
}

function progress_rate_text( $bytes_per_second ) {
    if ( $bytes_per_second >= 1e9 ) {
        return sprintf( "%.1f GB/s", $bytes_per_second / 1e9 );
    }
    if ( $bytes_per_second >= 1e7 ) {
        return sprintf( "%d MB/s", round( $bytes_per_second / 1e6 ) );
    }
    return sprintf( "%.1f MB/s", $bytes_per_second / 1e6 );
}

## "45s", "6m06s", "1h05m", "2d03h"
function progress_duration( $seconds ) {
    $s = (int) round( $seconds );
    if ( $s < 60 ) {
        return "{$s}s";
    }
    if ( $s < 3600 ) {
        return sprintf( "%dm%02ds", intdiv( $s, 60 ), $s % 60 );
    }
    if ( $s < 86400 ) {
        return sprintf( "%dh%02dm", intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ) );
    }
    return sprintf( "%dd%02dh", intdiv( $s, 86400 ), intdiv( $s % 86400, 3600 ) );
}

## The clock time $t in the host's own zone: "14:37", or "Tue 02:14" when it's another day.
function progress_clock( $t, $now, DateTimeZone $tz ) {
    $when  = ( new DateTime( '@' . (int) round( $t ) ) )->setTimezone( $tz );
    $today = ( new DateTime( '@' . (int) $now ) )->setTimezone( $tz );
    return $when->format( $when->format( 'Ymd' ) === $today->format( 'Ymd' ) ? 'H:i' : 'D H:i' );
}

## The host's zone (utility.php's resolve_system_timezone()), else PHP's own. Only the ETA uses
## it: PHP's default zone, which the rest of the script's dates use, is left as it is.
function progress_timezone() {
    $name = function_exists( 'resolve_system_timezone' ) ? resolve_system_timezone() : null;
    try {
        return new DateTimeZone( $name ?: date_default_timezone_get() );
    } catch ( Exception $e ) {
        return new DateTimeZone( 'UTC' );
    }
}

function progress_isatty( $out ) {
    if ( function_exists( 'stream_isatty' ) ) {
        return @stream_isatty( $out );
    }
    return function_exists( 'posix_isatty' ) && @posix_isatty( $out );
}

## The terminal's width now (it may be resized while a phase runs), else $COLUMNS, else 80.
function progress_tty_width() {
    $cols = 0;
    if ( preg_match( '/^\d+ (\d+)$/', trim( (string) @shell_exec( '{ stty size < /dev/tty; } 2> /dev/null' ) ), $m ) ) {
        $cols = (int) $m[1];
    }
    if ( $cols < 20 ) {
        $cols = (int) getenv( 'COLUMNS' );
    }
    return $cols >= 20 ? $cols : 80;
}

## Runs $cmd as run_cmd() does -- /bin/sh -c "$cmd 2>&1", echoed first when $debug is set,
## stopping through error_exit() with run_cmd()'s message when it exits non-zero -- and returns
## the same text. Meanwhile, every second, $measure( $pid, $output_so_far ) returns
## [ bytes, files ] done, which updates $progress; $pid is the shell's. At the end,
## $measure( 0, $output ) gives the last line.
##
## run_cmd()'s text is exec()'s: each line with its trailing whitespace removed (isspace():
## space, \t, \v, \f, \r), joined by newlines, with a newline after the last line. Each block of
## complete lines is made so as it arrives, so the output is held once, never also split into
## an array of lines (the verify's output is a line per file of the datadir).
function run_cmd_progress( $cmd, array &$progress, callable $measure ) {
    global $debug;
    if ( isset( $debug ) && $debug ) {
        echo "$cmd\n";
    }
    $pipes = [];
    ## only stdout is a pipe: stdin and stderr are this process's, as exec() leaves them
    $proc = proc_open( "$cmd 2>&1", [ 1 => [ 'pipe', 'w' ] ], $pipes );
    if ( !is_resource( $proc ) ) {
        error_exit( "shell command '$cmd' could not be started" );
    }
    ## proc_get_status() reaps a process that has already ended, and proc_close() then has no
    ## exit status to give (before PHP 8.3), so keep the one this call reports
    $status = proc_get_status( $proc );
    $pid    = $status['running'] ? $status['pid'] : 0;
    $code   = $status['running'] ? null : $status['exitcode'];
    stream_set_blocking( $pipes[1], false );
    $text = '';   # the complete lines so far, as exec() leaves them
    $tail = '';   # the line still without its newline
    $next = microtime( true );
    while ( !feof( $pipes[1] ) ) {
        $wait   = max( 0, $next - microtime( true ) );
        $read   = [ $pipes[1] ];
        $write  = null;
        $except = null;
        ## a signal (a terminal resize) interrupts the select: just go round again
        if ( @stream_select( $read, $write, $except, (int) $wait, (int) ( fmod( $wait, 1 ) * 1000000 ) ) ) {
            $chunk = fread( $pipes[1], 65536 );
            if ( $chunk === false ) {
                ## a read error, not just no data yet: proc_close() below still waits for the command
                break;
            }
            $tail .= $chunk;
            $cut   = strrpos( $tail, "\n" );
            if ( $cut !== false ) {
                $text .= progress_exec_block( substr( $tail, 0, $cut + 1 ) );
                $tail  = (string) substr( $tail, $cut + 1 );
            }
        }
        if ( microtime( true ) >= $next ) {
            $began = microtime( true );
            list( $bytes, $files ) = $measure( $pid, $text );
            progress_update( $progress, $bytes, $files );
            ## a measure that takes long (a copy of very many files) runs less often, so as not to
            ## slow the command it measures
            $next = microtime( true ) + max( 1, 4 * ( microtime( true ) - $began ) );
        }
    }
    fclose( $pipes[1] );
    $closed = proc_close( $proc );
    if ( $code === null ) {
        $code = $closed;
    }
    ## a last line without a newline gets one, as does no output at all
    if ( $tail !== '' || $text === '' ) {
        $text .= rtrim( $tail, " \t\r\x0B\x0C" ) . "\n";
    }
    if ( $code ) {
        progress_abort( $progress );
        error_exit( "shell command '$cmd' returned result:\n" . substr( $text, 0, -1 ) . "\nand with exit status '$code'" );
    }
    list( $bytes, $files ) = $measure( 0, $text );
    ## a display that spans more than this command ($progress['open']) goes on; its caller finishes it
    if ( empty( $progress['open'] ) ) {
        progress_finish( $progress, $bytes, $files );
    } else {
        progress_update( $progress, $bytes, $files );
    }
    return $text;
}

## A block of complete lines (it ends in a newline) as exec() leaves them: each line's trailing
## whitespace removed. A block with none to remove, the usual case, is returned as it is.
function progress_exec_block( $block ) {
    foreach ( [ " \n", "\t\n", "\r\n", "\x0B\n", "\x0C\n" ] as $ws ) {
        if ( strpos( $block, $ws ) !== false ) {
            $out = '';
            for ( $at = 0; ( $end = strpos( $block, "\n", $at ) ) !== false; $at = $end + 1 ) {
                $out .= rtrim( substr( $block, $at, $end - $at ), " \t\r\x0B\x0C" ) . "\n";
            }
            return $out;
        }
    }
    return $block;
}

## The copy's progress: the bytes and the count of the regular files under $dir so far. Like
## find -type f, it neither counts nor follows symlinks.
function progress_tree_size( $dir ) {
    ## PHP keeps the last file's stat: without this, the file being copied when it is the last
    ## one seen would keep the size it had at the first look
    clearstatcache();
    $bytes = 0;
    $files = 0;
    try {
        $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
        foreach ( $it as $f ) {
            if ( !$f->isLink() && $f->isFile() ) {
                ++$files;
                $bytes += $f->getSize();
            }
        }
    } catch ( Exception $e ) {
        ## a directory that can't be read yet: count what was seen, as the progress never goes back
    }
    return [ $bytes, $files ];
}

## What a sha256 pass over $tree reads, in the order it reads it: the pipeline's own
## find . -type f -print0 | LC_ALL=C sort -z. 'before'[i] is the bytes of the files before file
## i, and 'before'[n] the total. 'index' maps "./path" to its place i only for files of at least
## 0.01% of the total: there can be at most 10,000 of them, however many files the tree has, and
## a smaller file can't move the percent shown (0.1% steps) by itself; the printed lines count
## it once it is done.
function progress_hash_plan( $tree ) {
    clearstatcache();
    $root   = realpath( $tree );
    $names  = (string) shell_exec( "cd " . escapeshellarg( $root ) . " && find . -type f -print0 | LC_ALL=C sort -z" );
    $before = [ 0 ];
    $sum    = 0;
    for ( $at = 0; ( $end = strpos( $names, "\0", $at ) ) !== false; $at = $end + 1 ) {
        $size = @filesize( "$root/" . substr( $names, $at, $end - $at ) );
        $sum += $size === false ? 0 : $size;
        $before[] = $sum;
    }
    $min   = max( 1, intdiv( $sum, 10000 ) );
    $index = [];
    for ( $i = 0, $at = 0; ( $end = strpos( $names, "\0", $at ) ) !== false; ++$i, $at = $end + 1 ) {
        if ( $before[ $i + 1 ] - $before[ $i ] >= $min ) {
            $index[ substr( $names, $at, $end - $at ) ] = $i;
        }
    }
    return [ 'root' => $root, 'index' => $index, 'before' => $before, 'bytes' => $sum, 'files' => count( $before ) - 1 ];
}

## How far a sha256 pass over $plan's tree is: the files before the one sha256sum has open, plus
## its read position in that one (/proc/<pid>/fdinfo). sha256sum prints its lines in blocks (its
## output is a pipe), so a printed line says a file is done, but late: the lines are only a floor.
## $pid is the shell running the pass; 0 once it has ended.
function progress_hash_measure( array $plan, $pid, $output ) {
    $k     = min( $plan['files'], substr_count( $output, "\n" ) );
    $bytes = $plan['before'][ $k ];
    $files = $k;
    if ( !$pid ) {
        return [ $bytes, $files ];
    }
    $prefix = rtrim( $plan['root'], '/' ) . '/';
    foreach ( progress_descendants( $pid ) as $p ) {
        foreach ( glob( "/proc/$p/fd/*" ) ?: [] as $fd ) {
            $target = @readlink( $fd );
            if ( $target === false || strncmp( $target, $prefix, strlen( $prefix ) ) !== 0 ) {
                continue;
            }
            $name = './' . substr( $target, strlen( $prefix ) );
            if ( !isset( $plan['index'][ $name ] ) ) {
                continue;
            }
            $i    = $plan['index'][ $name ];
            $info = @file_get_contents( "/proc/$p/fdinfo/" . basename( $fd ) );
            $size = $plan['before'][ $i + 1 ] - $plan['before'][ $i ];
            $pos  = $info !== false && preg_match( '/^pos:\s*(\d+)/m', $info, $m ) ? min( (int) $m[1], $size ) : 0;
            if ( $plan['before'][ $i ] + $pos > $bytes ) {
                $bytes = $plan['before'][ $i ] + $pos;
                $files = $i;
            }
        }
    }
    return [ $bytes, $files ];
}

## $pid and every process under it, from /proc/<pid>/stat's parent pids.
function progress_descendants( $pid ) {
    $children = [];
    foreach ( glob( '/proc/[0-9]*/stat' ) ?: [] as $stat ) {
        $s = @file_get_contents( $stat );
        ## the command name, in parentheses, may hold spaces and parentheses itself
        $r = $s === false ? false : strrpos( $s, ')' );
        if ( $r === false ) {
            continue;
        }
        $f = explode( ' ', substr( $s, $r + 2 ), 3 );
        if ( count( $f ) >= 2 ) {
            $children[ (int) $f[1] ][] = (int) substr( $stat, strlen( '/proc/' ) );
        }
    }
    $all  = [];
    $todo = [ (int) $pid ];
    while ( $todo ) {
        $p     = array_pop( $todo );
        $all[] = $p;
        if ( isset( $children[ $p ] ) ) {
            foreach ( $children[ $p ] as $c ) {
                $todo[] = $c;
            }
        }
    }
    return $all;
}
