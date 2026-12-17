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
usage: $self dbhost {config_file}

1. extracts tarfile into unique directory
2. drops databases
3. recreates databases 
4. imports data

if config_file specified, it will be used instead of ../db config
my.cnf must exist in the current directory

__EOD;

if ( count( $argv ) < 2 || count( $argv ) > 3 ) {
    echo $notes;
    exit;
}

$use_dbhost = $argv[ 1 ];

$config_file = "../db_config.php";
if ( count( $argv ) == 3 ) {
    $use_config_file = $argv[ 2 ];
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

$cmd = "tar xf ../$pkgname";
echo "starting: extracting $pkgname in $workdir\n";
run_cmd( $cmd );
echo "finished: extracting $pkgname in $workdir\n";

$dbnames_used = array_fill_keys( existing_dbs(), 1 );

echoline( '=' );
echo "found " . count( $dbnames_used ) . " unique dbname records as follows\n";
echoline();
echo implode( "\n", array_keys( $dbnames_used ) );
echo "\n";
echoline( '=' );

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
$errors = preflight_instance_imports( $db_handle, "mysql --defaults-file=$cwd/my.cnf -u root", $limsdbpath, $dumps, charset_preflight_lengths( $charset_files ) );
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
        $querys = [
    "delete from $db.abstractCenterpiece"
    ,"delete from $db.abstractRotor"
    ,"delete from $db.bufferComponent"
    ,"delete from $db.editedData"
    ,"delete from $db.lab"
    ,"delete from $db.rotor"
    ,"delete from $db.rotorCalibration"
        ];
        if ( imported_policy_has_rows( $charset_files[ $db ] ) ) {
            $querys[] = "delete from $db.access_policy_baseline";
        }
        foreach ( $querys as $q ) {
    # echo "query: $q\n";
            check_db();
            $res = mysqli_query( $db_handle, $q );
            if ( !$res ) {
                error_exit( "db query failed : $q\ndb query error: " . mysqli_error($db_handle) );
            }
        }

        # The data-only dump carries rows for objects us3.sql does not define.
        check_db();
        if ( !prepare_imported_instance_schema( $db_handle, $db ) ) {
            error_exit( "could not prepare $db for import: " . mysqli_error( $db_handle ) );
        }
        ## An older dump's data may break keys this release's us3.sql has; they are put back after it.
        list( $relaxed, $why ) = row_version_import_relax( $db_handle, $db );
        if ( !$relaxed ) {
            error_exit( "could not prepare $db for import: $why" );
        }

        $cmds = [
    "$uncompresswith $sqldata | mysql --defaults-file=$cwd/my.cnf -u root --default-character-set=utf8mb4 $db"
    ,"mysql --defaults-file=$cwd/my.cnf -u root --default-character-set=utf8mb4 $db < export-$use_dbhost-$db-autoincrements.sql"
        ];
        foreach ( $cmds as $c ) {
            echo "running: $c\n";
            $res = run_cmd( $c );
            if ( trim( $res ) != '' ) {
                echo "command returns: $res\n";
            }
        }

        ## The text repair runs before the triggers exist, then the content is compared with the export's
        check_db();
        $charset_problems = charset_import_finish( $db_handle, $db, $charset_files[ $db ] );
        $charset_checked[ $db ] = true;
        if ( $charset_problems ) {
            $charset_failures[ $db ] = $charset_problems;
        }

        ## The routines and their triggers after the repair, which the GMP evidence triggers would refuse
        $c = "cd $limsdbpath && mysql --defaults-file=$cwd/my.cnf -u root $db < us3_procedures.sql";
        echo "running: $c\n";
        $res = run_cmd( $c );
        if ( trim( $res ) != '' ) {
            echo "command returns: $res\n";
        }

        ## The repairs, the counter reset and the triggers, then the routines and triggers recorded as
        ## loaded, as the instance account, which reads them as uslims_upgrade.php's check does
        check_db();
        $inst_link = @mysqli_connect( $dbhost, $dbuser, $dbpasswd, $db );
        $error = row_version_import_complete( $db_handle, $db, $limsdbpath, "mysql --defaults-file=$cwd/my.cnf -u root $db", $inst_link );
        if ( $inst_link ) {
            mysqli_close( $inst_link );
        }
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
foreach ( $dbnames_used as $db => $val ) {
    echoline();
    echo "Verifying record counts for $db\n";
    $e_reccount = "export-$use_dbhost-$db-record-counts.txt";
    $i_reccount = "import-$use_dbhost-$db-record-counts.txt";
    $cmd = "php ../../table_record_counts.php $db ../../db_config.php > $i_reccount";
    run_cmd( $cmd );
    if ( !file_exists( $i_reccount ) ) {
        echo  "ERROR: could not create '$i_reccount'\n";
    } else {
        echoline();
        $cmd = "diff $e_reccount $i_reccount";
        echo "$cmd :\n";
        echo run_cmd( $cmd, false );
    }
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
