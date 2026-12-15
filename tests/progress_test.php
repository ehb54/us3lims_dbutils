<?php
# progress.php, which uslims_db_binary_backup.php uses for its copy and sha256 verify. Run by
# tests/binary_backup_progress_test.sh as root, with WORK set to an empty scratch directory.
require_once "/repo/utility.php";
require_once "/repo/progress.php";

$work = getenv( 'WORK' );
$fail = 0;
$n    = 0;
function check( $what, $ok, $detail = "" ) {
    global $fail, $n;
    ++$n;
    if ( $ok ) {
        echo "ok   $what\n";
        return;
    }
    ++$fail;
    echo "FAIL $what" . ( strlen( $detail ) ? ":\n       " . str_replace( "\n", "\n       ", $detail ) : "" ) . "\n";
}
function show( $s ) {
    return json_encode( $s, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
}
function rising( array $a ) {
    for ( $i = 1; $i < count( $a ); ++$i ) {
        if ( $a[ $i ] < $a[ $i - 1 ] ) {
            return false;
        }
    }
    return true;
}
function between( array $a, $lo, $hi ) {
    return count( array_filter( $a, function ( $x ) use ( $lo, $hi ) { return $x > $lo && $x < $hi; } ) );
}
function lines_of( $file ) {
    return array_values( array_filter( explode( "\n", file_get_contents( $file ) ), 'strlen' ) );
}
## the percents of $label's lines while it runs (not the last line)
function pcts( array $lines, $label ) {
    $out = [];
    foreach ( $lines as $l ) {
        if ( preg_match( '/^  ' . preg_quote( $label, '/' ) . ' +([0-9.]+)%  ETA /', $l, $m ) ) {
            $out[] = (float) $m[1];
        }
    }
    return $out;
}
$no_measure = function ( $pid, $output ) { return [ 0, 0 ]; };
$verify_pipeline = function ( $tree ) {
    return "cd $tree && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum";
};

# 1. run_cmd_progress() returns run_cmd()'s text byte for byte: the verify's pipeline over names
#    that end in each whitespace exec() strips, or that sha256sum escapes, and other output shapes.
$odd = "$work/odd";
mkdir( "$odd/sub", 0755, true );
$names = [ "empty", "a b", "trail ", "tab\t", "cr\r", "vt\x0B", "ff\x0C", "back\\slash", "new\nline", "latin1-\xe9", "sub/x" ];
foreach ( $names as $i => $name ) {
    file_put_contents( "$odd/$name", str_repeat( "x", 1000 * $i ) );
}
symlink( "$odd/a b", "$odd/link-to-file" );
symlink( "$odd/sub", "$odd/link-to-dir" );
$log = "$work/quiet.log";
foreach ( [ "the verify's pipeline over odd names" => $verify_pipeline( $odd ),
            "no output"                           => "true",
            "output without a last newline"       => "printf x",
            "blank lines and trailing spaces"     => "printf '\\n\\na  \\n\\n'",
            "a last line of blanks, no newline"   => "printf 'a\\n   '",
            "trailing blanks, no last newline"    => "printf 'a \\nb\\t'",
            "blanks and their newline in two reads" => "{ printf 'a  '; sleep 1; printf '\\nb \\n'; }",
            "output on stderr too"                => "{ echo out; echo err >&2; echo out2; }" ] as $what => $cmd ) {
    $want = run_cmd( $cmd );
    $p    = progress_new( "t", 1, 1, 0, fopen( $log, "w" ), false );
    $got  = run_cmd_progress( $cmd, $p, $no_measure );
    check( "run_cmd_progress() returns what run_cmd() does: $what", $got === $want, "got  " . show( $got ) . "\nwant " . show( $want ) );
}

# 2. A non-zero exit stops it as run_cmd() stops: the same message on stderr, the same status.
$snippet = 'require "/repo/utility.php"; require "/repo/progress.php"; $c = "echo oops; ls /nonexistent; exit 3"; ';
exec( "php -r " . escapeshellarg( $snippet . 'run_cmd( $c );' ) . " 2>&1 >/dev/null", $want_err, $want_rc );
exec( "php -r " . escapeshellarg( $snippet . '$p = progress_new( "t", 1, 1, 0, fopen( "php://memory", "w" ), false ); run_cmd_progress( $c, $p, function () { return [ 0, 0 ]; } );' ) . " 2>&1 >/dev/null", $got_err, $got_rc );
check( "a failing command stops with run_cmd()'s message and status",
       $got_err === $want_err && $got_rc === $want_rc && $want_rc !== 0,
       "got  rc $got_rc " . show( $got_err ) . "\nwant rc $want_rc " . show( $want_err ) );

# 3. With $debug set it echoes the command first, as run_cmd() does.
ob_start();
$debug = 1;
run_cmd( "true" );
$p = progress_new( "t", 1, 1, 0, fopen( $log, "w" ), false );
run_cmd_progress( "true", $p, $no_measure );
$debug = 0;
$echoed = ob_get_clean();
check( "with \$debug set, the command is echoed first, as run_cmd() echoes it", $echoed === "true\ntrue\n", show( $echoed ) );

# 4. The plan of a sha256 pass: the running byte totals in the pipeline's order, and the places
#    of the files of at least 0.01% of the total (here every file but the empty one).
$plan   = progress_hash_plan( $odd );
$order  = explode( "\0", rtrim( shell_exec( "cd $odd && find . -type f -print0 | LC_ALL=C sort -z" ), "\0" ) );
$want_b = [ 0 ];
$want_i = [];
foreach ( $order as $i => $name ) {
    $want_b[] = end( $want_b ) + filesize( "$odd/$name" );
    if ( filesize( "$odd/$name" ) > 0 ) {
        $want_i[ $name ] = $i;
    }
}
check( "progress_hash_plan()'s running totals follow LC_ALL=C sort -z's order", $plan['before'] === $want_b,
       show( $plan['before'] ) . "\n" . show( $want_b ) );
check( "progress_hash_plan() places the files of at least 0.01% of the total", $plan['index'] === $want_i,
       show( $plan['index'] ) . "\n" . show( $want_i ) );
$many = "$work/many";
mkdir( $many );
for ( $i = 0; $i < 20000; ++$i ) {
    touch( sprintf( "%s/f%05d", $many, $i ) );
}
file_put_contents( "$many/big", str_repeat( "x", 100000 ) );
file_put_contents( "$many/f00007", str_repeat( "x", 9 ) );
file_put_contents( "$many/f00008", str_repeat( "x", 10 ) );
$p20k = progress_hash_plan( $many );
check( "with 20,001 files, only those of at least 0.01% of the total have a place: " . show( $p20k['index'] ),
       $p20k['files'] === 20001 && $p20k['bytes'] === 100019 && $p20k['index'] === [ "./big" => 0, "./f00008" => 9 ] );
$find_bytes = (int) trim( shell_exec( "find $odd -type f -printf '%s\\n' | awk '{ s += \$1 } END { print s + 0 }'" ) );
check( "progress_hash_plan() totals the files' bytes", $plan['bytes'] === $find_bytes && $plan['files'] === count( $names ),
       "$plan[bytes] bytes, $plan[files] files; find: $find_bytes bytes, " . count( $names ) . " files" );
check( "progress_tree_size() counts regular files, not symlinks, as find -type f does",
       progress_tree_size( $odd ) === [ $find_bytes, count( $names ) ], show( progress_tree_size( $odd ) ) );
file_put_contents( "$odd/sub/x", "more", FILE_APPEND );
check( "progress_tree_size() sees a file grow between two looks (no stale stat)",
       progress_tree_size( $odd ) === [ $find_bytes + 4, count( $names ) ], show( progress_tree_size( $odd ) ) );
check( "after the last line of the pass, the measure is the whole tree",
       progress_hash_measure( $plan, 0, run_cmd( $verify_pipeline( $odd ) ) ) === [ $plan['bytes'], $plan['files'] ] );

# 5. A log (not a terminal): a plain line each interval, the percent rising, an ETA, then the last line.
$slow = "$work/slow";
mkdir( $slow );
$log  = "$work/log-mode.log";
$p    = progress_new( "slow", 4000000, 1, 0, fopen( $log, "w" ), false, 1 );
run_cmd_progress( "for i in 1 2 3 4; do head -c 1000000 /dev/zero >> $slow/f; sleep 1; done", $p,
                  function ( $pid, $output ) use ( $slow ) { return progress_tree_size( $slow ); } );
$text  = file_get_contents( $log );
$lines = lines_of( $log );
$mid   = pcts( $lines, "slow" );
check( "log mode: no carriage returns", strpos( $text, "\r" ) === false, show( $text ) );
check( "log mode: a line every second while it runs, the percent rising", between( $mid, 0, 100 ) >= 2 && rising( $mid ), $text );
check( "log mode: the lines have an ETA, the bytes, the rate and the files",
       count( $mid ) && count( preg_grep( '/^  slow +[0-9.]+%  ETA ([A-Z][a-z]{2} )?\d\d:\d\d \(\d+[smhd]\S*\)  [0-9.]+\/4\.0 MB  [0-9.]+ [MG]B\/s  [01]\/1 files$/', $lines ) ) === count( $mid ),
       $text );
check( "log mode: the last line is 100% and how long it took",
       (bool) preg_match( '/^  slow 100\.0%  done in \ds  4\.0\/4\.0 MB  [0-9.]+ MB\/s  1\/1 files$/', end( $lines ) ), $text );

# 6. A terminal: one line rewritten in place (\r), never wider than the terminal, ended by \n.
foreach ( [ 80, 40 ] as $cols ) {
    putenv( "COLUMNS=$cols" );
    @unlink( "$slow/f" );
    $log = "$work/tty-$cols.log";
    $p   = progress_new( "slow", 4000000, 1, 0, fopen( $log, "w" ), true );
    run_cmd_progress( "for i in 1 2 3; do head -c 1000000 /dev/zero >> $slow/f; sleep 1; done; head -c 1000000 /dev/zero >> $slow/f", $p,
                      function ( $pid, $output ) use ( $slow ) { return progress_tree_size( $slow ); } );
    $text  = file_get_contents( $log );
    $draws = explode( "\r", substr( $text, 1 ) );
    $last  = end( $draws );
    check( "terminal ($cols columns): it starts at once and redraws in place, with one newline, at the end",
           $text[0] === "\r" && count( $draws ) >= 4 && substr_count( $text, "\n" ) === 1 && substr( $text, -1 ) === "\n", show( $text ) );
    check( "terminal ($cols columns): no line is wider than " . ( $cols - 1 ),
           max( array_map( function ( $d ) { return strlen( rtrim( $d, "\n" ) ); }, $draws ) ) <= $cols - 1, show( $draws ) );
    check( "terminal ($cols columns): the last line is 100% and how long it took, padded over the line before",
           (bool) preg_match( '/^  slow 100\.0%  done in/', $last ), show( $last ) );
}
putenv( "COLUMNS" );

# 6b. The terminal narrows while a phase runs (ultrascan-tickets#1442 review, 81-2): the next
#     draw is cut to the new width, and so are the blanks over the line before.
putenv( "COLUMNS=80" );
$log = "$work/tty-narrows.log";
$p   = progress_new( "narrows", 194.4e9, 3323, 0, fopen( $log, "w" ), true );
$p['start'] = 1000.0;
$p['shown'] = 0.0;
progress_update( $p, 50e9, 1000, 1010.0 );
putenv( "COLUMNS=40" );
progress_update( $p, 60e9, 1200, 1012.0 );
putenv( "COLUMNS" );
$draws = explode( "\r", substr( file_get_contents( $log ), 1 ) );
check( "a terminal that narrows from 80 to 40 columns: the draw before is wider than 39, the next one, blanks and all, isn't",
       count( $draws ) === 2 && strlen( $draws[0] ) > 39 && strlen( $draws[0] ) <= 79 && strlen( $draws[1] ) <= 39, show( $draws ) );

# 7. The sha256 measure sees inside a file: a stand-in sha256sum reads it slowly through fd 3 (its
#    read position shows in /proc/<pid>/fdinfo/3, as the real one's does) and then prints the real
#    line. The printed lines alone would stay at the small first file until the big one is done.
$big = "$work/big";
mkdir( $big );
file_put_contents( "$big/a.txt", "0123456789" );
file_put_contents( "$big/big.bin", random_bytes( 4 * 1024 * 1024 ) );
mkdir( "$work/slowbin" );
file_put_contents( "$work/slowbin/sha256sum", <<<'SH'
#!/bin/bash
# A slow sha256sum for tests/progress_test.php: reads each file through fd 3, 256 KiB every
# quarter second, then prints the real sha256sum line.
for f in "$@"; do
    size=$(stat -c %s "$f")
    exec 3< "$f"
    while [ "$(awk '/^pos:/ { print $2 }' /proc/$$/fdinfo/3)" -lt "$size" ]; do
        dd bs=262144 count=1 status=none <&3 > /dev/null
        sleep 0.25
    done
    exec 3<&-
    /usr/bin/sha256sum "$f"
done
SH
);
chmod( "$work/slowbin/sha256sum", 0700 );   # root runs it, through xargs
$want = run_cmd( $verify_pipeline( $big ) );
$path = getenv( 'PATH' );
putenv( "PATH=$work/slowbin:$path" );
$plan = progress_hash_plan( $big );
$log  = "$work/hash.log";
$p    = progress_new( "1/2 datadir", $plan['bytes'], $plan['files'], $plan['bytes'], fopen( $log, "w" ), false, 1 );
$got  = run_cmd_progress( $verify_pipeline( $big ), $p,
                          function ( $pid, $output ) use ( $plan ) { return progress_hash_measure( $plan, $pid, $output ); } );
putenv( "PATH=$path" );
$lines = lines_of( $log );
$mid   = pcts( $lines, "1/2 datadir" );
check( "with the stand-in sha256sum, the pass still returns the real lines", $got === $want, show( $got ) . "\n" . show( $want ) );
check( "the sha256 measure moves inside the file sha256sum has open (/proc fdinfo)",
       between( $mid, 1, 99 ) >= 2 && rising( $mid ), file_get_contents( $log ) );
check( "the pass's last line is 100% and how long it took",
       (bool) preg_match( '/^  1\/2 datadir 100\.0%  done in \d+s  4\.2\/4\.2 MB  [0-9.]+ MB\/s  2\/2 files$/', end( $lines ) ), file_get_contents( $log ) );

# 8. The fields.
$p = progress_new( "copy", 10000, 3323, 0, fopen( "php://memory", "w" ), false );
$p['start'] = 1000.0;
$p['done']  = 9996;
check( "the percent is never rounded up to 100", strpos( progress_fields( $p, "x", 0 ), "  copy  99.9%  x  " ) === 0, progress_fields( $p, "x", 0 ) );
$p = progress_new( "t", 100, 1, 100, fopen( "php://memory", "w" ), false );
$p['start'] = 1000.0;
$p['shown'] = 2000.0;
progress_update( $p, 50, 0, 1005.0 );
check( "the ETA is the bytes left in this pass and the next, at the rate: 150 bytes at 10/s",
       (bool) preg_match( '/  ETA \S+ \(15s\)  /', progress_line( $p, 1005.0 ) ), progress_line( $p, 1005.0 ) );
check( "no ETA before there is a rate", (bool) preg_match( '/  ETA --  /', progress_line( progress_new( "t", 100, 1, 0, fopen( "php://memory", "w" ), false ), microtime( true ) ) ) );
foreach ( [ [ 0, "0s" ], [ 59, "59s" ], [ 60, "1m00s" ], [ 366, "6m06s" ], [ 3900, "1h05m" ], [ 183600, "2d03h" ] ] as $c ) {
    check( "progress_duration( $c[0] ) is $c[1]", progress_duration( $c[0] ) === $c[1], progress_duration( $c[0] ) );
}
foreach ( [ [ 93.7e9, 194.4e9, "93.7/194.4 GB" ], [ 2.1e12, 2.5e12, "2.1/2.5 TB" ], [ 500, 999, "500/999 B" ], [ 0, 1e6, "0.0/1.0 MB" ] ] as $c ) {
    check( "progress_bytes_pair( $c[0], $c[1] ) is $c[2]", progress_bytes_pair( $c[0], $c[1] ) === $c[2], progress_bytes_pair( $c[0], $c[1] ) );
}
foreach ( [ [ 305e6, "305 MB/s" ], [ 2.5e6, "2.5 MB/s" ], [ 1.2e9, "1.2 GB/s" ] ] as $c ) {
    check( "progress_rate_text( $c[0] ) is $c[1]", progress_rate_text( $c[0] ) === $c[1], progress_rate_text( $c[0] ) );
}
$tz = new DateTimeZone( "UTC" );
check( "the ETA's clock is the time of day, and the day too when it's another day",
       progress_clock( 1765720620, 1765720000, $tz ) === "13:57" && progress_clock( 1765720620 + 86400, 1765720000, $tz ) === "Mon 13:57",
       progress_clock( 1765720620, 1765720000, $tz ) . " / " . progress_clock( 1765720620 + 86400, 1765720000, $tz ) );

echo "progress_test: $n checks, $fail failed\n";
exit( $fail ? 1 : 0 );
