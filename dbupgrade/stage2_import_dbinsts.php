<?php

$self = __FILE__;

## Report failed connections and queries as values, not exceptions (PHP
## 8.1+), matching uslims_upgrade.php/uslims_jobs.php: without this, a
## failing conversion UPDATE (migrate_people_audit_created_at_to_utc(),
## utility.php) threw uncaught on 8.2 -- after the drop loop had already
## dropped every instance (rc 255, the ones after the failure simply gone),
## instead of warning and continuing to the next instance as intended.
mysqli_report( MYSQLI_REPORT_OFF );

# user defines
$us3home         = "/home/us3";
$us3ini          = "$us3home/lims/.us3lims.ini";

# developer defines
$logging_level = 2;
# end of developer defines

# config
$limsdbpath = "/home/us3/lims/database/sql";
$htmlpath   = "/srv/www/htdocs/uslims3";
$uncompresswith = "zcat";
$compressext  = "gz";

# $debug = 1;

# end config

$cwd = getcwd();


$notes = <<<__EOD
usage: $self {options} dbhost {config_file}

1. extracts tarfile into unique directory
2. drops databases
3. recreates databases 
4. imports data

if config_file specified, it will be used instead of ../db config
my.cnf must exist in the current directory

Options

--help                 : print this information and exit
--db                   : process only this db (can be specified multiple times)
--skip-db              : leave this db exactly as it is (can be specified multiple times)

Without --db or --skip-db, every uslims3_% database on the server is processed.
Each name must be a database on the server with its dump in the package. A db
left out by --db or --skip-db is not dropped, recreated, imported, repaired or
checked, and its newus3.metadata row and grants are left alone: one not yet
upgraded stays on its old schema and character set, with its double-encoded text
unrepaired, until a later upgrade converts it. uslims_upgrade.php's step 9 fails
it if the release's us3.sql defines anything it lacks, and then loads no
procedures into it.

__EOD;

$u_argv = $argv;
array_shift( $u_argv ); # first element is program name

$use_dbs  = [];
$skip_dbs = [];

## utility.php (error_exit()) is loaded only after the config file check below, so these errors are written here.
function option_error( $msg ) {
    fwrite( STDERR, $msg );
    exit(-1);
}

while( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    switch( $arg = $u_argv[ 0 ] ) {
        case "--help": {
            echo $notes;
            exit;
        }
        case "--db":
        case "--skip-db": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                option_error( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            if ( $arg == "--db" ) {
                $use_dbs[] = array_shift( $u_argv );
            } else {
                $skip_dbs[] = array_shift( $u_argv );
            }
            break;
        }
      default:
        option_error( "\nUnknown option '$u_argv[0]'\n\n$notes" );
    }
}

if ( count( $use_dbs ) && count( $skip_dbs ) ) {
    option_error( "ERROR: --db and --skip-db cannot be combined\n" );
}
$named_dbs = array_values( array_unique( array_merge( $use_dbs, $skip_dbs ) ) );

if ( count( $u_argv ) < 1 || count( $u_argv ) > 2 ) {
    ## Without an option this prints the usage and exits 0, as it always has. With --db or --skip-db it is an
    ## error, so a script running stage2 cannot go on as if the selected instances had been imported.
    if ( count( $named_dbs ) ) {
        option_error( "ERROR: --db and --skip-db need dbhost {config_file} after them, got " . count( $u_argv ) . " argument(s)\n\n$notes" );
    }
    echo $notes;
    exit;
}

$use_dbhost = $u_argv[ 0 ];

$config_file = "../db_config.php";
if ( count( $u_argv ) == 2 ) {
    $use_config_file = $u_argv[ 1 ];
} else {
    $use_config_file = $config_file;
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
            
require "../utility.php";
require_once "../instance_grants.php";
require_once "../row_versions.php";
require_once "../charset.php";
require_once "../progress_db.php";
$charset_failures = [];
$charset_checked  = [];
$row_version_failures = [];
file_perms_must_be( $use_config_file );
require $use_config_file;

# migrate_people_audit_created_at_to_utc() now lives in ../utility.php: both
# this import pipeline and uslims_upgrade.php's in-place path call the same
# tested function instead of each carrying its own copy.

# main

$myconf = "my.cnf";
if ( !file_exists( $myconf ) ) {
    error_exit( 
        "create a file '$myconf' in the current directory with the following contents:\n"
        . "[client]\n"
        . "password=YOUR_ROOT_DB_PASSWORD\n"
        . "max_allowed_packet=256M\n"
        );
}
file_perms_must_be( $myconf );

$pkgname = "export-full-$use_dbhost.tar";
if ( !file_exists( $pkgname ) ) {
    error_exit( "Package file '$pkgname' not found. Terminating\n" );
}

# parse ini for us3php 
if ( file_exists( $us3ini ) ) {
    # assume lims
    $us3php = "us3php";
    $cfgs   = parse_ini_file( $us3ini, true );
    if ( !isset( $cfgs[ $us3php ] ) ) {
        error_exit( "user $us3php not found in $us3ini" );
    }
    if ( !isset( $cfgs[ 'gfac' ] ) ) {
        error_exit( "user gfac not found in $us3ini" );
    }
    $us3phppw = $cfgs[ $us3php ][ 'password' ];
    $gfacpw   = $cfgs[ 'gfac' ][ 'password' ];
} else {
    error_exit( "file $us3ini not found" );
}

$workdir = newfile_dir_init( "import-$use_dbhost" );

if ( !chdir( $workdir ) ) {
    error_exit( "could not change to directory $workdir" );
}

$db_handle = mysqli_connect( $dbhost, $user, $passwd, "" );
if ( !$db_handle ) {
    write_logl( "could not connect to mysql: $dbhost, $user exiting\n" );
    exit(-1);
}

## Before the package is extracted: a name given to --db or --skip-db must be on this server.
if ( count( $named_dbs ) ) {
    $not_found = array_diff( $named_dbs, existing_dbs() );
    if ( count( $not_found ) ) {
        error_exit( "ERROR: not a uslims3_% database on this server: " . implode( ' ', $not_found ) . "\nNothing was changed. Terminating" );
    }
}

$cmd = "tar xf ../$pkgname";
echo "starting: extracting $pkgname in $workdir\n";
progress_db_run_reading( "extract", $cmd, "../$pkgname" );
echo "finished: extracting $pkgname in $workdir\n";

$dbnames_used = array_fill_keys( existing_dbs(), 1 );

## --db or --skip-db: each name must have its dump in the package too. The dbs left out are never touched below.
$dbnames_skipped = [];
if ( count( $named_dbs ) ) {
    $not_packaged = [];
    foreach ( $named_dbs as $db ) {
        if ( !file_exists( "export-$use_dbhost-$db.sql.$compressext" ) ) {
            $not_packaged[] = $db;
        }
    }
    if ( count( $not_packaged ) ) {
        error_exit( "ERROR: no dump in $pkgname for: " . implode( ' ', $not_packaged ) . "\nNothing was changed. Terminating" );
    }
    $selected = count( $use_dbs )
        ? array_intersect_key( $dbnames_used, array_flip( $use_dbs ) )
        : array_diff_key( $dbnames_used, array_flip( $skip_dbs ) );
    $dbnames_skipped = array_keys( array_diff_key( $dbnames_used, $selected ) );
    $dbnames_used    = $selected;
    if ( !count( $dbnames_used ) ) {
        error_exit( "ERROR: every database is skipped, so there is nothing to do\nNothing was changed. Terminating" );
    }
}

echoline( '=' );
echo "found " . count( $dbnames_used ) . " unique dbname records as follows\n";
echoline();
echo implode( "\n", array_keys( $dbnames_used ) );
echo "\n";
echoline( '=' );
if ( count( $dbnames_skipped ) ) {
    echo "skipping " . count( $dbnames_skipped ) . ", left exactly as they are (not dropped, rebuilt, imported or checked):\n";
    echoline();
    echo implode( "\n", $dbnames_skipped );
    echo "\n";
    echoline( '=' );
}

# first check if any expected outputs exist!
$errors = "";

foreach ( $dbnames_used as $db => $val ) {
    $dumpfile = "export-$use_dbhost-$db.sql";
    $cdumpfile = "$dumpfile.$compressext";
    if ( !file_exists( $cdumpfile ) ) {
        $errors .= "Missing file in tar package '$cdumpfile'\n";
    }
    $autoincfile = "export-$use_dbhost-$db-autoincrements.sql";
    if ( !file_exists( $autoincfile ) ) {
        $errors .= "Missing file in tar package '$autoincfile'\n";
    }
}

$charset_files = [];
foreach ( $dbnames_used as $db => $val ) {
    $charset_files[ $db ] = charset_package_file( $use_dbhost, $db );
}
$errors .= charset_records_missing( $charset_files );

echo "All expected files in $pkgname extracted\n";

if ( strlen( $errors ) ) {
    error_exit( "ERRORS:\n" . $errors . "Terminating" );
}

# verfiy existing metadata
echo "Checking for valid metadata\n";
foreach ( $dbnames_used as $db => $v ) {
    $query = "select * from newus3.metadata where dbname='$db'";
    check_db();
    db_obj_result( $db_handle, $query );
}
echo "All metadata found\n";
echoline( '=' );

# A dump that does not fit this host's schema would fail its import after the drop below.
echo "Checking every dump against this host's us3.sql\n";
$dumps = [];
foreach ( $dbnames_used as $db => $v ) {
    $dumps[ $db ] = [ "export-$use_dbhost-$db.sql.$compressext", "export-$use_dbhost-$db-autoincrements.sql" ];
}
$errors = preflight_instance_imports( $db_handle, "mysql --defaults-file=$cwd/my.cnf -u root", $limsdbpath, $dumps, charset_preflight_lengths( $charset_files ),
                                      progress_db_reader( "reading the dumps", $dumps, array_keys( $dbnames_used ) ) );
progress_db_reader_end();
if ( strlen( $errors ) ) {
    error_exit( "ERRORS (nothing was dropped):\n" . $errors . "Terminating" );
}
echo "All dumps fit\n";
echoline( '=' );

## Grants before the drop: a grant that fails stops the run here, with every dbinstance still
## in place. They outlast the drop and apply to the recreated databases (instance_grants.php).
echo "Applying every dbinstance's grants\n";
$metas = [];
foreach ( $dbnames_used as $db => $v ) {
    check_db();
    $metas[ $db ] = db_obj_result( $db_handle, "select * from newus3.metadata where dbname='$db'" );
}
check_db();
$errors = apply_instance_grants( $db_handle, $metas, $us3phppw, $gfacpw );
if ( strlen( $errors ) ) {
    error_exit( "ERRORS (nothing was dropped):\n" . $errors . "Terminating" );
}
echo "All grants applied\n";
echoline( '=' );

get_yn_answer( "Have you made a binary backup using uslims_db_binary_backup.php?", true );
get_yn_answer( "Are you really sure the binary backup is good?", true );

## ---> VERIFY dbs in metadata, also in stage1 !

if ( get_yn_answer( "drop existing dbinstance from the database (THIS CAN NOT BE UNDONE!)?" ) ) {
    # checked on database rename to backup old, but was reported dangerous!
    foreach ( $dbnames_used as $db => $v ) {
        echoline();
        echo "Dropping dbinstance: $db\n";
        $query = "drop database $db";
        check_db();
        db_obj_result( $db_handle, $query );
    }
}

# make sure the db's don't already exist!
$existing_dbs = array_fill_keys( existing_dbs(), 1 );

$errors = "";
foreach ( $dbnames_used as $db => $val ) {
    if ( array_key_exists( $db, $existing_dbs ) ) {
        $errors .= "$db already exists in database\n";
    }
}
if ( strlen( $errors ) ) {
    error_exit( "ERRORS:\n" . $errors . "Terminating" );
}

# create dbinstances

$cfgs   = parse_ini_file( $us3ini, true );



if ( get_yn_answer( "create dbinstances?" ) ) {
    foreach ( $dbnames_used as $db => $val ) {
        echoline();
        echo "Creating dbinstance: $db\n";
        $sqldata = "export-$use_dbhost-$db.sql.$compressext";
        if ( !file_exists( $sqldata ) ) {
            error_exit( "File '$sqldata' missing." );
        }
# get metadata
        $query = "select * from newus3.metadata where dbname='$db'";
        check_db();
        $res = db_obj_result( $db_handle, $query );
        $dbuser      = $res->{ 'dbuser' };
        $dbpasswd    = $res->{ 'dbpasswd' };
        $secure_user = $res->{ 'secure_user' };
        $secure_pw   = $res->{ 'secure_pw' };
        $querys = [
    "CREATE database $db CHARACTER SET utf8mb4 COLLATE " . charset_target_collation(),
        ];
        foreach ( $querys as $q ) {
            # echo "query: $q\n";
            check_db();
            $res = mysqli_query( $db_handle, $q );
            if ( !$res ) {
                error_exit( "db query failed : $q\ndb query error: " . mysqli_error($db_handle) );
            }
        }
        $cmds = [
    "cd $limsdbpath && mysql --defaults-file=$cwd/my.cnf -u root $db < us3.sql"
        ];
        foreach ( $cmds as $c ) {
            echo "running: $c\n";
            $res = run_cmd( $c );
            if ( trim( $res ) != '' ) {
                echo "command returns: $res\n";
            }
        }
        ## the grants were applied before the drop
        check_db();
        list( $relaxed, $why ) = prepare_instance_data_load( $db_handle, $db, $charset_files[ $db ] );
        if ( !$relaxed ) {
            error_exit( "could not prepare $db for import: $why" );
        }

        $cmds = [
    "$uncompresswith $sqldata | mysql --defaults-file=$cwd/my.cnf -u root --default-character-set=utf8mb4 $db"
    ,"mysql --defaults-file=$cwd/my.cnf -u root --default-character-set=utf8mb4 $db < export-$use_dbhost-$db-autoincrements.sql"
        ];
        $place = progress_db_place( $db, array_keys( $dbnames_used ) );
        foreach ( $cmds as $i => $c ) {
            echo "running: $c\n";
            ## the dump's import shows how far zcat has read the compressed dump
            $res = $i === 0 ? progress_db_run_reading( "import $place", $c, $sqldata ) : run_cmd( $c );
            if ( trim( $res ) != '' ) {
                echo "command returns: $res\n";
            }
        }

        ## The text repair runs before the triggers exist, then the content is compared with the export's
        check_db();
        progress_db_sql_begin( "content check", progress_db_import_plan( $db, $charset_files[ $db ] ), array_keys( $dbnames_used ) );
        $charset_problems = charset_import_finish( $db_handle, $db, $charset_files[ $db ] );
        progress_db_sql_end();
        $charset_checked[ $db ] = true;
        if ( $charset_problems ) {
            $charset_failures[ $db ] = $charset_problems;
        }

        $error = finish_instance_data_load( $db, $limsdbpath, "mysql --defaults-file=$cwd/my.cnf -u root $db",
                                            $dbhost, $dbuser, $dbpasswd );
        ## The old database is already gone, so the import carries on with this instance's
        ## remaining steps and the other instances, and lists what is left at the end
        if ( $error !== '' ) {
            echo "ERROR: $db: $error\n";
            $row_version_failures[ $db ] = $error;
        }

        ## The restricted web account's grants went with the dropped database; give them back, as the
        ## procedures' callers (the pages) use that account. uslims_upgrade.php points the overlay at it.
        $web_tool = "$limsdbpath/tools/web_runtime_account.sh";
        if ( is_executable( $web_tool ) ) {
            $web_cmd = "set -o pipefail; US3_WEB_ACCOUNT_KEY=" . escapeshellarg( (string) $dbpasswd )
                     . " MYSQL=" . escapeshellarg( "mysql --defaults-file=$cwd/my.cnf -u root" )
                     . " bash " . escapeshellarg( $web_tool ) . " " . escapeshellarg( $db ) . " " . escapeshellarg( (string) $dbuser )
                     . " - | mysql --defaults-file=$cwd/my.cnf -u root";
            echo "granting the web account on $db\n";
            $res = run_cmd( "bash -c " . escapeshellarg( $web_cmd ) );
            if ( trim( $res ) != '' ) {
                echo "command returns: $res\n";
            }
        }

        ## The token accounts and the issuer's registration went with the dropped database; make them again.
        check_db();
        $token_error = apply_token_accounts( $db_handle, $db, (string) $dbuser, (string) $dbpasswd );
        if ( $token_error !== '' ) {
            echo "ERROR: $db: the session token accounts: $token_error\n";
        }

        # The writer's own zone, captured at export time (stage1), not
        # this (the importing) host's.
        # Missing for a package made before this file existed: null falls
        # back to migrate_people_audit_created_at_to_utc()'s original
        # behavior (this host's own session zone), same as every other
        # caller.
        $tzfile = "export-$use_dbhost-$db-timezone.txt";
        $writer_tz = file_exists( $tzfile ) ? trim( file_get_contents( $tzfile ) ) : null;

        check_db();
        migrate_people_audit_created_at_to_utc( $db_handle, $db, $writer_tz );
    }
}

# verify table record counts

echoline();
echo "Verifying record counts\n";
$counts = progress_db_counts_begin( "record counts", array_keys( $dbnames_used ) );
foreach ( $dbnames_used as $db => $val ) {
    echoline();
    echo "Verifying record counts for $db\n";
    $e_reccount = "export-$use_dbhost-$db-record-counts.txt";
    $i_reccount = "import-$use_dbhost-$db-record-counts.txt";
    $cmd = "php ../../table_record_counts.php $db ../../db_config.php > $i_reccount";
    progress_db_counts_run( $counts, $cmd, $db, $i_reccount );
    if ( !file_exists( $i_reccount ) ) {
        echo  "ERROR: could not create '$i_reccount'\n";
    } else {
        echoline();
        $cmd = "diff $e_reccount $i_reccount";
        echo "$cmd :\n";
        echo run_cmd( $cmd, false );
    }
}
progress_db_finish( $counts );
foreach ( $dbnames_skipped as $db ) {
    echoline();
    echo "$db: skipped, left as it was; no record counts to verify\n";
}

echoline();
echo "Verifying table contents\n";
foreach ( $dbnames_used as $db => $val ) {
    if ( empty( $charset_checked[ $db ] ) ) {
        echo "$db: not imported in this run\n";
    } elseif ( empty( $charset_failures[ $db ] ) ) {
        echo "$db: every table's content matches the export\n";
    } else {
        echo "ERROR: $db: " . count( $charset_failures[ $db ] ) . " table(s) differ from the export:\n  "
           . implode( "\n  ", $charset_failures[ $db ] ) . "\n";
    }
}
foreach ( $dbnames_skipped as $db ) {
    echo "$db: skipped, left as it was\n";
}
if ( count( $dbnames_skipped ) ) {
    echoline( '=' );
    echo "Left untouched this run: " . implode( ' ', $dbnames_skipped ) . "\n"
       . "Any of these not yet upgraded is still on its old schema and character set, with its\n"
       . "double-encoded text unrepaired, until a later upgrade converts it.\n";
}

if ( !empty( $row_version_failures ) ) {
    echoline();
    echo "Row versions are not complete in " . count( $row_version_failures ) . " instance(s); fix each as named,"
       . " then run uslims_upgrade.php, whose step 9 finishes them:\n";
    foreach ( $row_version_failures as $db => $error ) {
        echo "  $db: $error\n";
    }
    exit( 1 );
}
if ( !empty( $charset_failures ) ) {
    exit( 1 );
}
