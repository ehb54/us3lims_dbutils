<?php

$self = __FILE__;

$compresswith = "pigz --fast";
$compressext  = "gz";

include "../utility.php";
require_once "../charset.php";
require_once "../progress_db.php";

$notes = <<<__EOD
usage: $self {options} dbhost {config_file}

does importable mysql dumps of every uslims3_% database found
if config_file specified, it will be used instead of ../db config
produces multiple compressed files and a tar file
my.cnf must exist in the current directory

Options

--help                 : print this information and exit
--db                   : specify db to upgrade (can be specified multiple times)
--keep-text db.table.column : leave this column's UTF-8 text stored in latin1 as it is (can be specified multiple times)


__EOD;

$u_argv = $argv;
array_shift( $u_argv ); # first element is program name

$use_dbs             = [];
$keep_text           = [];
$debug               = 0;

while( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    switch( $arg = $u_argv[ 0 ] ) {
        case "--help": {
            echo $notes;
            exit;
        }
        case "--db": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $use_dbs[] = array_shift( $u_argv );
            break;
        }
        case "--keep-text": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $keep_text[] = array_shift( $u_argv );
            break;
        }
        case "--debug": {
            array_shift( $u_argv );
            $debug++;
            break;
        }
      default:
        error_exit( "\nUnknown option '$u_argv[0]'\n\n$notes" );
    }        
}

if ( count( $u_argv ) < 1 ) {
    echo $notes;
    exit;
}

$use_dbhost = array_shift( $u_argv );

$config_file = "../db_config.php";
if ( count( $u_argv ) ) {
    $use_config_file = array_shift( $u_argv );
} else {
    $use_config_file = $config_file;
}

if ( count( $u_argv ) ) {
    error_exit( "Incorrect command format\n$notes" );
}

if ( !file_exists( $use_config_file ) ) {
    fwrite( STDERR, "$self: 
$use_config_file does not exist

to fix:

cp ${config_file}.template $use_config_file
and edit with appropriate values
")
    ;
    exit(-1);
}
            
if ( count( $u_argv ) ) {
    echo $notes;
    exit;
}    
            
file_perms_must_be( $use_config_file );
require $use_config_file;

$myconf = "my.cnf";
if ( !file_exists( $myconf ) ) {
   error_exit( 
       "create a file '$myconf' in the current directory with the following contents:\n"
       . "[mysqldump]\n"
       . "password=YOUR_ROOT_DB_PASSWORD\n"
       . "max_allowed_packet=256M\n"
       );
}
file_perms_must_be( $myconf );

## A job in gfac.analysis would stay behind, with its result open, once its instance moves.
open_db();
$analysis = analysis_row_counts( $db_handle );
if ( $analysis === null ) {
    error_exit( "could not read the job-tracking database: " . mysqli_error( $db_handle ) );
}
if ( $analysis[ 'unfinished' ] ) {
    error_exit( "{$analysis['unfinished']} job(s) in the job-tracking database are not closed out; the export needs an idle host. "
                . analysis_stranded_remedy() . ". Nothing was exported" );
}

$pkgname = "export-full-$use_dbhost.tar";
if ( file_exists( $pkgname ) ) {
    error_exit( "You must move or remove '$pkgname'. Terminating\n" );
}

if ( count( $use_dbs ) ) {
    $existing_dbs = existing_dbs();
    $db_diff = array_diff( $use_dbs, $existing_dbs );
    if ( count( $db_diff ) ) {
        error_exit( "specified --db not found in database : " . implode( ' ', $db_diff ) );
    }
}

$dbnames_used = array_fill_keys( existing_dbs(), 1 );
if ( count( $use_dbs ) ) {
    $dbnames_used = array_fill_keys( $use_dbs, 1 );
}

echoline( '=' );
echo "found " . count( $dbnames_used ) . " unique dbname records as follows\n";
echoline();
echo implode( "\n", array_keys( $dbnames_used ) );
echo "\n";
echoline( '=' );

# verfiy existing metadata
echo "Checking for valid metadata\n";
foreach ( $dbnames_used as $k => $v ) {
    $query = "select * from newus3.metadata where dbname='$k'";
    db_obj_result( $db_handle, $query );
}
echo "All metadata found\n";
echoline( '=' );

## The text is read and written as utf8mb4; a unique key that would collide stops the export here.
echo "Checking every dbinstance's text before the move to " . charset_target_collation() . "\n";
$check_plan = [];
foreach ( $dbnames_used as $db => $v ) {
    $check_plan = array_merge( $check_plan, progress_db_check_plan( $db ) );
}
progress_db_sql_begin( "character set check", $check_plan, array_keys( $dbnames_used ) );
$charset_repairs = charset_export_checks( $db_handle, array_keys( $dbnames_used ), charset_keep_by_db( $keep_text ) );
progress_db_sql_end();
echoline( '=' );

# make & change to directory
newfile_dir_init( "export-$use_dbhost" );
if ( !chdir( $newfile_dir ) ) {
   error_exit( "Could not change to directory $newfile_dir" );
}

# first check if any expected outputs exist!
$errors = "";

foreach ( $dbnames_used as $db => $val ) {
    $dumpfile = "export-$use_dbhost-$db.sql";
    $cdumpfile = "$dumpfile.$compressext";
    if ( file_exists( $dumpfile ) ) {
        $errors .= "You must move or remove '$dumpfile'\n";
    }
    if ( file_exists( $cdumpfile ) ) {
        $errors .= "You must move or remove '$cdumpfile'\n";
    }
}

if ( strlen( $errors ) ) {
    error_exit( "ERRORS:\n" . $errors . "Terminating" );
}

# get record counts

$reccounts = [];
$counts = progress_db_counts_begin( "record counts", array_keys( $dbnames_used ) );
foreach ( $dbnames_used as $db => $val ) {
    $reccount = "export-$use_dbhost-$db-record-counts.txt";
    echo "starting: table record counts from $db to $reccount\n";
    $cmd = "php ../../table_record_counts.php $db ../../db_config.php > $reccount";
    progress_db_counts_run( $counts, $cmd, $db, $reccount );
    if ( !file_exists( $reccount ) ) {
        error_exit( "missing '$reccount'\n" );
    }
    echo "finished: table record counts from $db to $reccount\n";
    $reccounts[] = $reccount;
}
progress_db_finish( $counts );

# get data
echoline( '=' );
echo "exporting data\n";
echoline();

$extra_files = [];
foreach ( $dbnames_used as $db => $val ) {
    $cmd = "cd ../.. && php uslims_db_schemas.php --db-name-rev --db $db";
    run_cmd( $cmd );

    $dumpfile = "export-$use_dbhost-$db.sql";
    ## No triggers: stage2 loads them after the data and the counter reset.
    $cmd = "mysqldump --defaults-file=../my.cnf -u root --default-character-set=utf8mb4 --no-create-info --complete-insert --skip-triggers";

    $schema_file = "../../schema_rev_tmp_$db.sql";
    if ( !file_exists( $schema_file ) ) {
        error_exit( "$schema_file not found" );
    }

    $retval = trim( run_cmd( "cd ../.. && php uslims_table_diffs.php --only-extras --rev _tmp_$db $db" ) );
    if ( strlen( $retval ) ) {
        $ignore_tables = explode( "\n", $retval );
    } else {
        $ignore_tables = [];
    }
    if ( count( $ignore_tables ) ) {
        $tables_ignored       = implode( "\n", $ignore_tables ) . "\n";
        $tables_ignored_fname = "export-$use_dbhost-$db-tables-ignored.txt";
        file_put_contents( $tables_ignored_fname, $tables_ignored );
        $extra_files[] = $tables_ignored_fname;
        echo "WARNING : " . count( $ignore_tables ) . " tables ignored in $db : " . implode( ' ', $ignore_tables ) . "\n";
    }
    foreach ( $ignore_tables as $ignore_table ) {
        $cmd .= " --ignore-table=$db.$ignore_table";
    }
    $cmd .= instance_export_exclusions( $db ) . " $db > $dumpfile";
    echo "starting: exporting $db to $dumpfile\n";
    $place = progress_db_place( $db, array_keys( $dbnames_used ) );
    progress_db_run_dump( "export $place", $cmd, $db, $ignore_tables );
    if ( !file_exists( $dumpfile ) ) {
        error_exit( "Error exporting '$dumpfile' terminating" );
    }
    echo "complete: exporting $db to $dumpfile\n";
    $dumped[] = $dumpfile;

    $charsetfile = charset_package_file( $use_dbhost, $db );
    echo "starting: the repair list and table fingerprints of $db to $charsetfile\n";
    progress_db_sql_begin( "fingerprints", progress_db_record_plan( $db, $ignore_tables ), array_keys( $dbnames_used ) );
    charset_write_record( $db_handle, $db, $charset_repairs[ $db ], $ignore_tables, $charsetfile );
    progress_db_sql_end();
    $extra_files[] = $charsetfile;

    $cdumpfile = "$dumpfile.$compressext";
    echo "starting: compressing $dumpfile with $compresswith\n";
    $cmd = "$compresswith $dumpfile";
    progress_db_run_reading( "compress $place", $cmd, $dumpfile );
    if ( !file_exists( $cdumpfile ) ) {
        error_exit( "Error compressing '$cdumpfile' terminating" );
    }
    echo "completed: compressing $dumpfile with $compresswith\n";
    $cdumped[] = $cdumpfile;

    $autoincfile = "export-$use_dbhost-$db-autoincrements.sql";
    $cmd = "cd .. && php ../uslims_autoincrements.php --list --db $db --sql --sqlnodb $config_file > $newfile_dir/$autoincfile";
    echo "starting: exporting $db autoincrements to $autoincfile\n";
    run_cmd( $cmd );
    if ( !file_exists( $autoincfile ) ) {
        error_exit( "Error creating '$autoincfile' terminating" );
    }
    echo "completed: exporting $db autoincrements to $autoincfile\n";
    $extra_files[] = $autoincfile;

    # This host's own session time zone, captured now while $db_handle is
    # still the connection that actually wrote these rows -- stage2 cannot
    # ask the source host anything once this package is the only thing that
    # survives the trip, and without this it fell back to reading the
    # *importing* host's own zone instead.
    # Read, not guessed, same as migrate_people_audit_created_at_to_utc()'s
    # own default would read if it ran locally on this host right now.
    $tzfile  = "export-$use_dbhost-$db-timezone.txt";
    $tz_res  = mysqli_query( $db_handle, "SELECT @@session.time_zone AS tz" );
    $tz_row  = $tz_res ? mysqli_fetch_assoc( $tz_res ) : null;
    $from_tz = ( $tz_row && $tz_row[ 'tz' ] !== '' ) ? $tz_row[ 'tz' ] : 'SYSTEM';
    ## THE BUG this answers: recording the
    ## literal word 'SYSTEM' here meant nothing once carried into stage2's
    ## package -- it is relative to whichever host evaluates it, and
    ## stage2 evaluates it on the IMPORTING host, not this one. Resolved to
    ## this host's real zone name before it ever leaves this host; a
    ## package that cannot even say what zone it was exported from is not
    ## safe to import blind, so this is a hard stop here, not a note.
    if ( $from_tz === 'SYSTEM' ) {
        $resolved = resolve_system_timezone();
        if ( $resolved === null ) {
            ## $db is interpolated, so the message names the actual dbinstance.
            error_exit( "this host's own OS time zone could not be resolved (neither"
                      . " /etc/timezone nor /etc/localtime gave a usable zone name);"
                      . " $db's people_audit rows cannot be exported safely without it"
                      . " -- set a named zone explicitly (not 'SYSTEM') for this MySQL"
                      . " session and rerun" );
        }
        $from_tz = $resolved;
    }
    file_put_contents( $tzfile, $from_tz );
    $extra_files[] = $tzfile;
}

# package

$cmd = "tar cf ../$pkgname " . implode( ' ', $cdumped ) . ' ' . implode( ' ', $reccounts ) . ' ' . implode( ' ', $extra_files );
echo "starting: building complete package $pkgname\n";
$pkg_bytes = 0;
foreach ( array_merge( $cdumped, $reccounts, $extra_files ) as $f ) {
    $pkg_bytes += (int) filesize( $f );
}
progress_db_run_writing( "package", $cmd, "../$pkgname", $pkg_bytes );
if ( !file_exists( "../$pkgname" ) ) {
    error_exit( "Error  creating '$pkgname' terminating" );
}
echo "completed: building complete package $pkgname\n";
echoline( '=' );
echo "Now run # php stage2_import_dbinsts.php $use_dbhost\n";
