<?php
# progress_db.php, which dbupgrade's stage1 and stage2 use for their long phases, and the watch it
# sets on charset.php's reads. Run by tests/dbupgrade_progress_test.sh as root, against its throwaway
# server (root's password in DB_PW, the default socket), with WORK set to a scratch directory and the
# latin1 us3_sql at /us3_sql_base.
require_once "/repo/utility.php";
require_once "/repo/progress_db.php";

$work   = getenv( 'WORK' );
$dbhost = 'localhost';
$user   = 'root';
$passwd = getenv( 'DB_PW' );
$fail   = 0;
function check( $what, $ok, $detail = "" ) {
    global $fail;
    if ( $ok ) {
        echo "ok   $what\n";
        return;
    }
    ++$fail;
    echo "FAIL $what" . ( strlen( $detail ) ? ":\n       " . str_replace( "\n", "\n       ", $detail ) : "" ) . "\n";
}
function must( $h, $sql ) {
    $r = mysqli_query( $h, $sql );
    if ( !$r ) {
        echo "SETUP FAILED: " . substr( $sql, 0, 200 ) . ": " . mysqli_error( $h ) . "\n";
        exit( 2 );
    }
    return $r;
}
function sh( $cmd ) {
    exec( "( $cmd ) 2>&1", $out, $rc );
    if ( $rc !== 0 ) {
        echo "SETUP FAILED: $cmd\n" . implode( "\n", $out ) . "\n";
        exit( 2 );
    }
}
## the percents of a display's lines while it runs (not its last line)
function pcts( $text, $label ) {
    preg_match_all( '/^  ' . preg_quote( $label, '/' ) . ' +([0-9.]+)%  ETA /m', $text, $m );
    return array_map( 'floatval', $m[ 1 ] );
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
## a display to a log file, a line every $every seconds
function log_to( $file ) {
    return fopen( $file, 'w' );
}
## A pipe that passes at most $rate bytes a second: a command whose output goes through it takes at least
## its bytes / $rate seconds, however fast the machine is, so that samples one second apart see it running.
function pace( $rate ) {
    $code = '$rate = (float) $argv[ 1 ]; $start = microtime( true ); $n = 0;'
          . ' while ( ( $d = fread( STDIN, 65536 ) ) !== false && $d !== "" ) {'
          . ' fwrite( STDOUT, $d ); $n += strlen( $d );'
          . ' $ahead = $n / $rate - ( microtime( true ) - $start ); if ( $ahead > 0 ) { usleep( (int) ( $ahead * 1e6 ) ); } }';
    return "php -r " . escapeshellarg( $code ) . " " . max( 1, (int) $rate );
}
## two dumps are the same but for mysqldump's line with the date (compared on disk: a dump is larger than
## PHP's memory_limit)
function same_dump( $a, $b ) {
    $undated = function ( $f ) { return "<( sed '/^-- Dump completed on /d' " . escapeshellarg( $f ) . " )"; };
    exec( "bash -c " . escapeshellarg( "cmp -s " . $undated( $a ) . " " . $undated( $b ) ), $out, $rc );
    return $rc === 0;
}

$root = mysqli_connect( $dbhost, $user, $passwd );
if ( !$root ) {
    echo "SETUP FAILED: no connection\n";
    exit( 2 );
}
$mysql = "mysql --no-defaults -uroot -p" . escapeshellarg( $passwd );

## A latin1 instance: UTF-8 stored in latin1 (repaired), a unique key that utf8mb4_unicode_ci compares
## otherwise, 300,000 models (long enough to read that a statement's progress shows), a JSON column.
must( $root, "DROP DATABASE IF EXISTS pdb_src" );
must( $root, "CREATE DATABASE pdb_src CHARACTER SET latin1 COLLATE latin1_swedish_ci" );
sh( "cd /us3_sql_base && $mysql pdb_src < us3.sql" );
foreach ( [
    "SET FOREIGN_KEY_CHECKS = 0",
    "SET SESSION sql_mode = ''",
    "INSERT INTO pdb_src.people ( personID, personGUID, fname, lname, email, password, activated, userlevel )
     VALUES ( 2, UUID(), X'4AC3BC7267656E', X'4DFC6C6C6572', 'j@example.org', MD5( 'pw' ), 1, 2 )",
    "INSERT INTO pdb_src.project ( projectID, projectGUID, description, goals, status, lastUpdated )
     VALUES ( 1, UUID(), X'53C3A46E6765', 'plain', 'other', '2020-01-02 03:04:05' )",
    "INSERT INTO pdb_src.model ( editedDataID, modelGUID, description, xml, lastUpdated )
     SELECT 1, UUID(), CONCAT( 'model ', seq ), REPEAT( CONCAT( '<s v=\"', seq, '\"/>' ), 20 ), '2021-03-04 05:06:07'
     FROM pdb_src.seq_1_to_300000",
] as $sql ) {
    must( $root, $sql );
}
must( $root, "ANALYZE TABLE pdb_src.model" );

## 1. The plans list the statements charset.php makes, each once. So that the watcher is called within a
## statement however fast the server reads (84-1 in the review of ultrascan-tickets#1445), the watched check
## runs where each plain SELECT locks the rows it reads (SERIALIZABLE without autocommit), and another
## transaction holds a model row until a call of the watcher between results finds the check waiting there.
$checker = mysqli_connect( $dbhost, $user, $passwd );
must( $checker, "SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE" );
must( $checker, "SET SESSION autocommit = 0, innodb_lock_wait_timeout = 120" );
$hold = mysqli_connect( $dbhost, $user, $passwd );
must( $hold, "START TRANSACTION" );
must( $hold, "SELECT modelID FROM pdb_src.model WHERE modelID = 150000 FOR UPDATE" );
$seen = [];
$waits = 0;
$released = 0;
charset_watch( function ( $db = null, $table = null, $what = null ) use ( $root, $hold, &$seen, &$waits, &$released ) {
    if ( $db === null ) {
        ++$waits;
        if ( !$released
             && mysqli_fetch_row( must( $root, "SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'" ) )[ 0 ] > 0 ) {
            mysqli_rollback( $hold );
            ++$released;
        }
    } else {
        $seen[] = "$db $what $table";
    }
} );
list( $watched_repair, $watched_text, $watched_stop ) = charset_check_report( $checker, 'pdb_src' );
charset_watch( null );
mysqli_rollback( $checker );
mysqli_rollback( $hold );
check( "watched, the check waited at the held model row, and a call of the watcher found it waiting", $released === 1, "released: $released" );
$plan = array_map( function ( $s ) { return implode( ' ', $s ); }, progress_db_check_plan( 'pdb_src' ) );
$a = $seen; sort( $a ); $b = $plan; sort( $b );
check( "the check's plan is the statements charset_check_report() makes: a scan per text column, one per unique key ("
       . count( $plan ) . ")", $a === $b && count( $plan ) > 100,
       "only made: " . implode( ', ', array_diff( $a, $b ) ) . "\nonly planned: " . implode( ', ', array_diff( $b, $a ) ) );
check( "the check's plan has the key scans charset_collisions() makes", count( preg_grep( '/ keys /', $plan ) ) > 5 );
check( "watched, a statement of the check that runs a second or more is waited on, the watcher called meanwhile", $waits > 0, "waits: $waits" );
list( $repair, $text, $stop ) = charset_check_report( $root, 'pdb_src' );
check( "watched, the check's report is the same as unwatched", [ $watched_repair, $watched_text, $watched_stop ] === [ $repair, $text, $stop ],
       $watched_text . "\n---\n" . $text );
check( "the check finds the UTF-8 stored in latin1", in_array( 'people.fname', $repair, true ) && in_array( 'project.description', $repair, true ),
       implode( ', ', $repair ) );

$seen = [];
charset_watch( function ( $db = null, $table = null, $what = null ) use ( &$seen ) {
    if ( $db !== null ) {
        $seen[] = "$db $what $table";
    }
} );
$watched_record = "$work/watched.json";
charset_write_record( $root, 'pdb_src', $repair, [ 'rawData' ], $watched_record );
charset_watch( null );
$plan = array_map( function ( $s ) { return implode( ' ', $s ); }, progress_db_record_plan( 'pdb_src', [ 'rawData' ] ) );
$a = $seen; sort( $a ); $b = $plan; sort( $b );
check( "the record's plan is the statements charset_write_record() makes: a fingerprint per table, then the text lengths ("
       . count( $plan ) . ")", $a === $b && count( preg_grep( '/ length /', $plan ) ) > 10 && !preg_grep( '/ rawData$/', $plan ),
       "only made: " . implode( ', ', array_diff( $a, $b ) ) . "\nonly planned: " . implode( ', ', array_diff( $b, $a ) ) );
$record = "$work/record.json";
charset_write_record( $root, 'pdb_src', $repair, [ 'rawData' ], $record );
check( "watched, the record (repair list, fingerprints, text lengths) is the same file as unwatched", file_get_contents( $watched_record ) === file_get_contents( $record ) );

## the import side: the dump as stage1 makes it, loaded into the standard schema as stage2 loads it
must( $root, "DROP DATABASE IF EXISTS pdb_dst" );
must( $root, "CREATE DATABASE pdb_dst CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
sh( "cd /us3_sql && $mysql pdb_dst < us3.sql" );
foreach ( [ 'abstractCenterpiece', 'abstractRotor', 'bufferComponent', 'editedData', 'lab', 'rotor', 'rotorCalibration' ] as $t ) {
    must( $root, "DELETE FROM pdb_dst.$t" );
}
prepare_imported_instance_schema( $root, 'pdb_dst' );
sh( "mysqldump --no-defaults -uroot -p" . escapeshellarg( $passwd ) . " --default-character-set=utf8mb4 --no-create-info --complete-insert"
    . " --ignore-table=pdb_src.rawData pdb_src | $mysql --default-character-set=utf8mb4 pdb_dst" );
$seen = [];
charset_watch( function ( $db = null, $table = null, $what = null ) use ( &$seen ) {
    if ( $db !== null ) {
        $seen[] = "$db $what $table";
    }
} );
## the record names pdb_src's tables: the same names, in pdb_dst
$problems = charset_import_finish( $root, 'pdb_dst', $record );
charset_watch( null );
$plan = array_map( function ( $s ) { return implode( ' ', $s ); }, progress_db_import_plan( 'pdb_dst', $record ) );
$a = $seen; sort( $a ); $b = $plan; sort( $b );
check( "the import's plan is the statements charset_import_finish() makes: a repair per listed column, a fingerprint per table ("
       . count( $plan ) . ")", $a === $b && count( preg_grep( '/ repair /', $plan ) ) === count( $repair ),
       "only made: " . implode( ', ', array_diff( $a, $b ) ) . "\nonly planned: " . implode( ', ', array_diff( $b, $a ) ) );
check( "watched, the repaired import matches the export's fingerprints", $problems === [], implode( "\n", $problems ) );

## a statement that fails reports the same error watched as unwatched
charset_watch( function () {} );
try {
    charset_rows( $root, "SELECT nosuchcolumn FROM pdb_src.people" );
    $watched_error = 'no error';
} catch ( RuntimeException $e ) {
    $watched_error = $e->getMessage();
}
charset_watch( null );
try {
    charset_rows( $root, "SELECT nosuchcolumn FROM pdb_src.people" );
    $error = 'no error';
} catch ( RuntimeException $e ) {
    $error = $e->getMessage();
}
check( "watched, a statement that fails throws the same error as unwatched", $watched_error === $error && strpos( $error, 'nosuchcolumn' ) !== false,
       "watched: $watched_error\nunwatched: $error" );
$r = mysqli_query( $root, "SELECT 1" );
check( "the connection is usable after a watched statement fails", $r && mysqli_fetch_row( $r )[ 0 ] == 1 );

## 2. A step's line: within one long statement it moves with the rows the server reads. So that it does
## however fast the server reads (84-1 in the review of ultrascan-tickets#1445), the statement is held on a
## row lock a third and two thirds of the way through the 300,000 models, each until a sample has found it
## waiting there: at least two lines then fall within the statement, at two places in it.
$scan = mysqli_connect( $dbhost, $user, $passwd );
## SERIALIZABLE without autocommit: each plain SELECT locks the rows it reads, so it stops at one another
## transaction holds; its results are the same
must( $scan, "SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE" );
must( $scan, "SET SESSION autocommit = 0, innodb_lock_wait_timeout = 120" );
$holds = [];
foreach ( [ 100000, 200000 ] as $id ) {
    $h = mysqli_connect( $dbhost, $user, $passwd );
    must( $h, "START TRANSACTION" );
    must( $h, "SELECT modelID FROM pdb_src.model WHERE modelID = $id FOR UPDATE" );
    $holds[] = $h;
}
$log = "$work/sql.log";
progress_db_sql_begin( "fingerprints", progress_db_record_plan( 'pdb_src', [ 'rawData' ] ), [ 'pdb_other', 'pdb_src' ], log_to( $log ), false, 0.2 );
$released = 0;
charset_watch( function ( ...$a ) use ( $root, &$holds, &$released ) {
    progress_db_sql_watch( ...$a );
    ## a sample (no arguments) that finds the statement waiting lets it go on to the next lock
    if ( !$a && $holds
         && mysqli_fetch_row( must( $root, "SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'" ) )[ 0 ] > 0 ) {
        mysqli_rollback( array_shift( $holds ) );
        ++$released;
    }
} );
charset_write_record( $scan, 'pdb_src', $repair, [ 'rawData' ], "$work/record2.json" );
progress_db_sql_end();
mysqli_rollback( $scan );
foreach ( $holds as $h ) {
    mysqli_rollback( $h );
}
check( "the fingerprint of the models waited at both locks, and a sample found it waiting at each", $released === 2, "released: $released" );
$text = file_get_contents( $log );
preg_match_all( '/^  fingerprints 2\/2 pdb_src +([0-9.]+)%  ETA .*  model \(fingerprint\)$/m', $text, $m );
$model = array_values( array_unique( array_map( 'floatval', $m[ 1 ] ) ) );
check( "log: while one statement reads the 300,000 models, the percent moves with the rows read", count( $model ) >= 2 && rising( $model ),
       implode( ' ', $model ) . "\n" . substr( $text, 0, 3000 ) );
check( "log: the line has the place (2/2), the ETA, the rows read per second and the table", preg_match( '/^  fingerprints 2\/2 pdb_src +[0-9.]+%  ETA (\d\d:\d\d|\w{3} \d\d:\d\d) \([0-9]+[smhd]\S*\)  [0-9.]+[kM]? rows\/s  \S+ \((fingerprint|length)\)$/m', $text ) === 1,
       substr( $text, 0, 1000 ) );
$all = pcts( $text, "fingerprints 2/2 pdb_src" );
check( "log: the percent rises, staying under 100 while it runs", rising( $all ) && max( $all ) < 100, implode( ' ', $all ) );
check( "log: the last line is at 100%, with the time it took, the average rate and the tables it read",
       preg_match( '/(?:^|\n)  fingerprints 2\/2 pdb_src 100\.0%  done in [0-9]+[smhd]\S*  [0-9.]+[kM]? rows\/s  [0-9]+ tables\n$/', $text ) === 1, substr( $text, -300 ) );
check( "log: no carriage returns", strpos( $text, "\r" ) === false );

## the same step, not held: it may end before the first sample; then its last line is all it shows
$log = "$work/sql-free.log";
progress_db_sql_begin( "fingerprints", progress_db_record_plan( 'pdb_src', [ 'rawData' ] ), [ 'pdb_other', 'pdb_src' ], log_to( $log ), false, 0.2 );
charset_write_record( $root, 'pdb_src', $repair, [ 'rawData' ], "$work/record3.json" );
progress_db_sql_end();
$text = file_get_contents( $log );
$all = pcts( $text, "fingerprints 2/2 pdb_src" );
check( "log: not held, the step ends with the same last line; any line before it rises and is under 100",
       preg_match( '/(?:^|\n)  fingerprints 2\/2 pdb_src 100\.0%  done in [0-9]+[smhd]\S*  [0-9.]+[kM]? rows\/s  [0-9]+ tables\n$/', $text ) === 1
       && rising( $all ) && ( $all === [] || max( $all ) < 100 ), $text );
check( "held or not, the fingerprints are the same", file_get_contents( "$work/record2.json" ) === file_get_contents( "$work/record3.json" ) );

## a step over several databases: the line follows the database, and ends with one for all of them
must( $root, "DROP DATABASE IF EXISTS pdb_two" );
must( $root, "CREATE DATABASE pdb_two CHARACTER SET latin1" );
must( $root, "CREATE TABLE pdb_two.t ( id int PRIMARY KEY, name varchar(40) UNIQUE ) ENGINE=InnoDB" );
must( $root, "INSERT INTO pdb_two.t VALUES ( 1, 'a' ), ( 2, 'b' )" );
$log = "$work/check.log";
## a line at every update (an interval of 0), so that each statement's start writes one, however fast
progress_db_sql_begin( "character set check", array_merge( progress_db_check_plan( 'pdb_two' ), progress_db_check_plan( 'pdb_src' ) ),
                       [ 'pdb_two', 'pdb_src' ], log_to( $log ), false, 0 );
ob_start();
charset_export_checks( $root, [ 'pdb_two', 'pdb_src' ], [] );
ob_end_clean();
progress_db_sql_end();
$text = file_get_contents( $log );
check( "log: a step over two databases names the one it is on, with its place", strpos( $text, "  character set check 2/2 pdb_src " ) !== false,
       substr( $text, 0, 2000 ) );
check( "log: it ends with one line for both", preg_match( '/(?:^|\n)  character set check 100\.0%  done in \S+  ([0-9.]+[kM]? rows\/s  )?2 databases\n$/', $text ) === 1,
       substr( $text, -300 ) );

## 3. Commands: mysqldump through its tables, a file read by pigz or zcat, a package growing. First as
## fast as they go: a command may end before the first sample, and then its last line is all it shows.
$log  = "$work/dump.log";
$dump = "$work/pdb_src.sql";
$cmd  = "mysqldump --no-defaults -uroot -p" . escapeshellarg( $passwd ) . " --default-character-set=utf8mb4 --no-create-info --complete-insert"
      . " --ignore-table=pdb_src.rawData pdb_src";
$got  = progress_db_run_dump( "export 1/1 pdb_src", "$cmd > $dump", 'pdb_src', [ 'rawData' ], log_to( $log ), false, 0.2 );
check( "the dump's run returns what run_cmd() returns", $got === "\n", json_encode( $got ) );
$text = file_get_contents( $log );
$n = count( progress_db_tables( 'pdb_src' ) ) - 1;
$p = pcts( $text, "export 1/1 pdb_src" );
check( "log: the dump's last line has 100%, the bytes, the rate and all its tables; any line before it rises and is under 100",
       preg_match( "/(?:^|\\n)  export 1\\/1 pdb_src 100\\.0%  done in \\S+  [0-9.]+\\/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B\\/s  table $n\\/$n\\n$/", $text ) === 1
       && rising( $p ) && ( $p === [] || max( $p ) < 100 ), substr( $text, -300 ) );

$log = "$work/gzip.log";
sh( "cp $dump $work/big.sql" );
$got = progress_db_run_reading( "compress 1/1 pdb_src", "gzip -6 $work/big.sql", "$work/big.sql", log_to( $log ), false, 0.2 );
$text = file_get_contents( $log );
$p = pcts( $text, "compress 1/1 pdb_src" );
check( "log: compression's last line has 100% and the dump's size; any line before it rises and is under 100",
       preg_match( '/(?:^|\n)  compress 1\/1 pdb_src 100\.0%  done in \S+  ([0-9.]+)\/\1 [kMGT]?B  [0-9.]+ [MG]B\/s\n$/', $text ) === 1
       && rising( $p ) && ( $p === [] || max( $p ) < 100 ), $text );
check( "the compression ran: the dump compressed, the original gone", is_file( "$work/big.sql.gz" ) && !file_exists( "$work/big.sql" ) );

## Then paced (84-1): the dump's and the compressed dump's bytes through a pipe that passes a quarter of
## them a second, so each command takes at least 4 seconds and the samples one second apart fall within it.
$log   = "$work/dump-paced.log";
$paced = "$work/paced.sql";
$got   = progress_db_run_dump( "export 1/1 pdb_src", "$cmd | " . pace( filesize( $dump ) / 4 ) . " > $paced", 'pdb_src', [ 'rawData' ], log_to( $log ), false, 0.2 );
$text  = file_get_contents( $log );
check( "paced, the dump is the same, and its run returns what run_cmd() returns", $got === "\n" && same_dump( $paced, $dump ),
       json_encode( $got ) . " " . filesize( $paced ) . "/" . filesize( $dump ) . " B" );
check( "log: the dump's lines name the table it reads, k of the $n it dumps", preg_match( "/^  export 1\\/1 pdb_src +[0-9.]+%  ETA .*  table [0-9]+\\/$n \\S+$/m", $text ) === 1,
       substr( $text, 0, 2000 ) );
$p = pcts( $text, "export 1/1 pdb_src" );
check( "log: the dump's percent rises, with values between 0 and 100", rising( $p ) && between( $p, 0, 100 ) >= 1, implode( ' ', $p ) . "\n$text" );
check( "log: the paced dump's last line has 100%, the bytes, the rate and all its tables",
       preg_match( "/(?:^|\\n)  export 1\\/1 pdb_src 100\\.0%  done in \\S+  [0-9.]+\\/[0-9.]+ [kMGT]?B  [0-9.]+ [MG]B\\/s  table $n\\/$n\\n$/", $text ) === 1, substr( $text, -300 ) );

$log = "$work/gzip-paced.log";
$got = progress_db_run_reading( "compress 1/1 pdb_src", "gzip -6 -c $paced | " . pace( filesize( "$work/big.sql.gz" ) / 4 ) . " > $paced.gz", $paced, log_to( $log ), false, 0.2 );
$text = file_get_contents( $log );
$p = pcts( $text, "compress 1/1 pdb_src" );
check( "log: compression follows how far the compressor has read the dump", rising( $p ) && between( $p, 0, 100 ) >= 1, implode( ' ', $p ) . "\n$text" );
check( "log: the paced compression's last line has 100% and the dump's size", preg_match( '/(?:^|\n)  compress 1\/1 pdb_src 100\.0%  done in \S+  ([0-9.]+)\/\1 [kMGT]?B  [0-9.]+ [MG]B\/s\n$/', $text ) === 1, $text );
check( "paced, the compressed dump holds the dump", run_cmd( "zcat $paced.gz | cmp - $paced && echo same" ) === "same\n" );

$log = "$work/zcat.log";
$got = progress_db_run_reading( "import 1/1 pdb_src", "zcat $work/big.sql.gz | wc -c", "$work/big.sql.gz", log_to( $log ), false, 0.2 );
check( "a reading run returns the command's output, as run_cmd() does", $got === run_cmd( "zcat $work/big.sql.gz | wc -c" ), json_encode( $got ) );
$text = file_get_contents( $log );
check( "log: an import's last line is at 100% of the compressed dump", preg_match( '/(?:^|\n)  import 1\/1 pdb_src 100\.0%  done in \S+  ([0-9.]+)\/\1 [kMGT]?B  /', $text ) === 1, $text );

$log = "$work/tar.log";
$size = filesize( "$work/big.sql.gz" ) + filesize( $dump );
progress_db_run_writing( "package", "tar cf $work/pkg.tar -C $work big.sql.gz pdb_src.sql", "$work/pkg.tar", $size, log_to( $log ), false, 0.2 );
$text = file_get_contents( $log );
check( "log: the package's last line is at 100% of its files' bytes", preg_match( '/(?:^|\n)  package 100\.0%  done in \S+  ([0-9.]+)\/\1 [kMGT]?B  [0-9.]+ [MG]B\/s\n$/', $text ) === 1, $text );
check( "the package is tar's: it lists the two files", run_cmd( "tar tf $work/pkg.tar" ) === "big.sql.gz\npdb_src.sql\n" );

## a command that fails stops as run_cmd() stops: the same message, the same status
$snip = 'require "/repo/utility.php"; require "/repo/progress_db.php"; $dbhost = "localhost"; $user = "root"; $passwd = getenv( "DB_PW" ); ';
exec( "php -r " . escapeshellarg( $snip . 'run_cmd( "echo oops; exit 3" );' ) . " 2>&1", $want, $want_rc );
exec( "php -r " . escapeshellarg( $snip . 'progress_db_run_reading( "x", "echo oops; exit 3", "/etc/hostname", fopen( "php://memory", "w" ), false );' ) . " 2>&1", $got, $got_rc );
check( "a command that fails stops with run_cmd()'s message and status", $got === $want && $got_rc === $want_rc,
       implode( "\n", $got ) . " ($got_rc)\n---\n" . implode( "\n", $want ) . " ($want_rc)" );

## 4. The record counts of two databases: one display, a line per table counted, the rows read per second.
$log = "$work/counts.log";
file_put_contents( "$work/db_config.php", "<?php\n\$dbhost = 'localhost';\n\$user = 'root';\n\$passwd = '" . addslashes( $passwd ) . "';\n" );
chmod( "$work/db_config.php", 0600 );
$c = progress_db_counts_begin( "record counts", [ 'pdb_two', 'pdb_src' ], log_to( $log ), false, 0.2 );
foreach ( [ 'pdb_two', 'pdb_src' ] as $db ) {
    progress_db_counts_run( $c, "php /repo/table_record_counts.php $db $work/db_config.php > $work/$db-counts.txt", $db, "$work/$db-counts.txt" );
    check( "the record counts of $db are table_record_counts.php's", file_get_contents( "$work/$db-counts.txt" )
           === run_cmd( "php /repo/table_record_counts.php $db $work/db_config.php" ) );
}
progress_db_finish( $c );
$text = file_get_contents( $log );
check( "log: the record counts end with one line for both databases",
       preg_match( '/(?:^|\n)  record counts 100\.0%  done in \S+  ([0-9.]+[kM]? rows\/s  )?2 databases\n$/', $text ) === 1, $text );
check( "log: only one last line for the two", substr_count( $text, "done in" ) === 1, $text );

## 5. Reading the dumps (stage2's check of every dump): by how far each is read.
$log = "$work/reader.log";
sh( "gzip -c $dump > $work/one.sql.gz && cp $work/one.sql.gz $work/two.sql.gz && echo 'alter table people auto_increment = 5;' > $work/two-autoincrements.sql" );
$dumps = [ 'pdb_a' => [ "$work/one.sql.gz" ], 'pdb_b' => [ "$work/two.sql.gz", "$work/two-autoincrements.sql" ] ];
$want = [];
foreach ( $dumps as $db => $files ) {
    $want[ $db ] = dump_insert_columns( $files );
}
$on_line = progress_db_reader( "reading the dumps", $dumps, [ 'pdb_a', 'pdb_b' ], log_to( $log ), false, 0.1 );
$got = [];
foreach ( $dumps as $db => $files ) {
    $got[ $db ] = dump_insert_columns( $files, $on_line );
}
progress_db_reader_end();
check( "read with the progress, the dumps give the same tables and columns", $got === $want );
$text = file_get_contents( $log );
check( "log: the reading's last line is at 100% of the dumps' bytes, for both databases", preg_match( '/(?:^|\n)  reading the dumps 100\.0%  done in \S+  ([0-9.]+)\/\1 [kMGT]?B  [0-9.]+ [MG]B\/s  2 databases\n$/', $text ) === 1, $text );

## 6. On a terminal: the script's own lines, and an error, each start a line of their own.
file_put_contents( "$work/tty.php", '<?php
require "/repo/utility.php"; require "/repo/progress_db.php";
$p = progress_db_new( getenv( "LABEL" ) ?: "step", 100, "bytes" );
progress_update( $p, 10, 0 );
if ( getenv( "NARROW" ) ) { putenv( "COLUMNS=" . getenv( "NARROW" ) ); }
echo "a line of the script\n";
progress_update( $p, 50, 0, microtime( true ) + 2 );
if ( getenv( "FAIL" ) ) { error_exit( "the error" ); }
progress_finish( $p, 100, 0 );
echo "after\n";
' );
exec( "cd $work && COLUMNS=80 script -qec 'php tty.php' /dev/null", $out );
$t = implode( "\n", $out );
## as the terminal shows it: each line's text after its last carriage return
$shown = array_map( function ( $l ) { $l = rtrim( $l, "\r" ); $i = strrpos( $l, "\r" ); return rtrim( $i === false ? $l : substr( $l, $i + 1 ) ); }, $out );
check( "terminal: the script's line takes the open progress line's place, then the line is drawn again below it",
       count( $shown ) === 3 && $shown[ 0 ] === "a line of the script" && preg_match( '/^  step 100\.0%  done in 0s  100\/100 B  /', $shown[ 1 ] ) === 1
       && $shown[ 2 ] === "after" && preg_match( '/^\r  step  50\.0%  ETA /', $out[ 1 ] ) === 1, json_encode( $out ) );
exec( "cd $work && FAIL=1 COLUMNS=80 script -qec 'php tty.php' /dev/null", $out2 );
$shown = array_map( function ( $l ) { $l = rtrim( $l, "\r" ); $i = strrpos( $l, "\r" ); return rtrim( $i === false ? $l : substr( $l, $i + 1 ) ); }, $out2 );
check( "terminal: an error's message starts on a line of its own, after the progress line",
       count( $shown ) === 4 && preg_match( '/^  step  50\.0%  ETA /', $shown[ 1 ] ) === 1 && $shown[ 2 ] === "the error" && $shown[ 3 ] === "Terminating due to errors.",
       json_encode( $out2 ) );
## the terminal narrows from 80 to 40 columns while the line is open (as in ultrascan-tickets#1442's review,
## 81-2): the blanks that take its place, before the script's line, fit the 40
$label = str_repeat( "x", 50 );
exec( "cd $work && LABEL=$label NARROW=40 COLUMNS=80 script -qec 'php tty.php' /dev/null", $out4 );
$first = $out4[ 0 ] ?? '';
$blanks = preg_match( '/^\r  x{50} .*\r( *)\ra line of the script\r?$/', $first, $m ) ? strlen( $m[ 1 ] ) : -1;
check( "terminal: narrowed from 80 to 40 columns, the line drawn before was wider than 39, the blanks over it aren't",
       $blanks >= 0 && $blanks <= 39 && strlen( explode( "\r", $first )[ 1 ] ?? '' ) > 39, "blanks: $blanks; " . json_encode( $out4 ) );
exec( "cd $work && php tty.php 2>&1", $out3 );
check( "not a terminal: no output buffering, the lines as the script writes them",
       $out3[ 0 ] === "a line of the script" && preg_match( '/^  step 100\.0%  done in /', $out3[ 1 ] ) === 1 && $out3[ 2 ] === "after", json_encode( $out3 ) );

## 7. The parts.
check( "row counts read as 950, 12.3k, 4.5M", [ progress_db_count_text( 950 ), progress_db_count_text( 12345 ), progress_db_count_text( 4.5e6 ) ] === [ '950', '12.3k', '4.5M' ] );
check( "a database's place among the stage's", progress_db_place( 'b', [ 'a', 'b', 'c' ] ) === "2/3 b" );
$t = progress_db_tables( 'pdb_src' );
check( "the tables come in SHOW TABLES order, with the server's sizes",
       array_keys( $t ) === array_column( mysqli_fetch_all( must( $root, "SHOW TABLES FROM pdb_src" ) ), 0 ) && $t[ 'model' ][ 'rows' ] > 200000 && $t[ 'model' ][ 'bytes' ] > 10e6,
       json_encode( $t[ 'model' ] ?? null ) );
check( "the rows read grow as a table is read", ( function () use ( $root ) {
    $a = progress_db_rows_read();
    mysqli_query( $root, "SELECT COUNT(*) FROM pdb_src.model WHERE description LIKE '%9'" );
    return progress_db_rows_read() - $a >= 300000;
} )() );

foreach ( [ 'pdb_src', 'pdb_dst', 'pdb_two' ] as $db ) {
    mysqli_query( $root, "DROP DATABASE IF EXISTS $db" ); // NOSONAR the test's own fixed names
}
echo $fail ? "progress_db: FAILURES\n" : "progress_db: all passed\n";
exit( $fail ? 1 : 0 );
