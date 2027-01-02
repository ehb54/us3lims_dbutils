<?php

# user defines

$undrop_code_dir    = "undrop-for-innodb";
$c_parser           = "$undrop_code_dir/c_parser";

# end user defines

require_once "utility.php";
require_once __DIR__ . "/row_versions.php";

$self = __FILE__;
$cwd  = getcwd();

date_default_timezone_set('UTC');

$notes = <<<__EOD
usage: $self {db_config_file}

accumulates all bufferLink data from mariadb-binary-backup* and optionally inserts if needed into current

my.cnf must exist in the current directory

Options

--help                 : print this information and exit
    
--db                   : db [required]
--quiet                : minimal output
--update               : updates the db if needed


__EOD;

$u_argv = $argv;
array_shift( $u_argv ); # first element is program name

$anyargs             = false;

$db                  = "";
$quiet               = false;
$update              = false;

$debug               = 0;

while( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    $anyargs = true;
    switch( $u_argv[ 0 ] ) {
        case "--help": {
            echo $notes;
            exit;
        }
        case "--db": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $db  = array_shift( $u_argv );
            break;
        }
        case "--quiet": {
            array_shift( $u_argv );
            $quiet = true;
            break;
        }
        case "--update": {
            array_shift( $u_argv );
            $update = true;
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

$config_file = "db_config.php";
if ( count( $u_argv ) ) {
    $use_config_file = array_shift( $u_argv );
} else {
    $use_config_file = $config_file;
}

if ( !$anyargs || count( $u_argv ) ) {
    echo $notes;
    exit;
}

if ( !file_exists( $use_config_file ) ) {
    fwrite( STDERR, "$self:
$use_config_file does not exist

to fix:

cp {$config_file}.template $use_config_file
and edit with appropriate values
")
        ;
    exit(-1);
}

file_perms_must_be( $use_config_file );
require_once $use_config_file;

$myconf = "my.cnf";
if ( !file_exists( $myconf ) ) {
   error_exit( "create a file '$myconf' in the current directory with the following contents:\n"
               . "[client]\n"
               . "password=YOUR_ROOT_DB_PASSWORD\n"
               . "max_allowed_packet=256M\n"
               . "[mysqldump]\n"
               . "password=YOUR_ROOT_DB_PASSWORD\n"
               . "max_allowed_packet=256M\n"
   );
}
file_perms_must_be( $myconf );

if ( !is_dir( $undrop_code_dir ) ) {
    error_exit( "Directory $undrop_code_dir is missing, this is required" );
}

if ( !is_executable( $c_parser ) ) {
    error_exit( "$c_parser is required. Run 'git submodule update --init' and 'make c_parser' in $undrop_code_dir" );
}

open_db();

if ( !in_array( $db, existing_dbs() ) ) {
    error_exit( "The selected database '$db' is not a currently existing database." );
}

## get current DB bufferLink info

if ( !$quiet ) {
    echoline( "=" );
    echo "bufferLink recovery analysis starting for db $db\n";
    echoline();
}

$dbres = db_obj_result( $db_handle, "select * from $db.bufferLink", true, true );

$currentrecs = [];

if ( $dbres ) {
    while( $row = mysqli_fetch_array($dbres) ) {
        $orow = (object) $row;

        $bufferID          = intval  ( $orow->bufferID );
        $bufferComponentID = intval  ( $orow->bufferComponentID );
        $concentration     = $orow->concentration === null ? null : round( (float) $orow->concentration, 4 );

        if ( isset( $currentrecs[ $bufferID ] ) ) {
            if ( isset( $currentrecs[ $bufferID ][ $bufferComponentID ] ) ) {
                if ( $currentrecs[ $bufferID ][ $bufferComponentID ] != $concentration ) {
                    error_exit( "bufferID $bufferID bufferComponentID $bufferComponentID concentration mismatch $currentrecs[$bufferID][$bufferComponentID] != $concentration" );
                } else {
                    ## ok, duplicate
                }
            } else {
                ## new bufferID bufferComponentID pair
                $currentrecs[ $bufferID ][ $bufferComponentID ] = $concentration;
            }
        } else {
            ## new bufferID
            $currentrecs[ $bufferID ] = [];
            $currentrecs[ $bufferID ][ $bufferComponentID ] = $concentration;
        }
    }
}

## get list of bufferLink.ibd's

$bl_ibds = array_filter( explode( "\n", trim( `find . -name "bufferLink.ibd" | grep 'mariadb-binary-backup' | grep $db/` ) ) );

if ( !count( $bl_ibds ) ) {
    error_exit( "no bufferLink.ibd found for database $db in mariadb-binary-backup*" );
}

debug_json( "found bufferLinks:", $bl_ibds, 1 );

## could also be extracted from ../sql/us3.sql
## this structure needs to match the .ibd's binary content
### (i.e. the schema that was in place when it was created)

$bufferLink_create_contents = <<<__EOD
CREATE TABLE bufferLink (
  bufferID int(11) NOT NULL ,
  bufferComponentID int(11) NOT NULL ,
  concentration FLOAT NULL ,
__ROW_VERSION_COLUMNS__  INDEX ndx_bufferLink_bufferID (bufferID ASC) ,
  INDEX ndx_bufferLink_bufferComponentID (bufferComponentID ASC) ,
  CONSTRAINT fk_bufferLink_bufferID
    FOREIGN KEY (bufferID )
    REFERENCES buffer (bufferID )
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT fk_bufferLink_bufferComponentID
    FOREIGN KEY (bufferComponentID )
    REFERENCES bufferComponent (bufferComponentID )
    ON DELETE CASCADE
    ON UPDATE CASCADE)
ENGINE = InnoDB;

__EOD;

$addrecs = [];

## count_entries() to find all bufferID/bufferComponentID records

function count_entries( $recs ) {
    $count = 0;
    foreach ( $recs as $v ) {
        $count += count( $v );
    }
    return $count;
}


## extract each ibd found and accumulate into $addrecs


foreach ( $bl_ibds as $v ) {
    if ( !$quiet ) {
        echoline();
        echo "processing $v\n";
        echoline();
    }

    ## shorten the ibd file path to make the temporary directory
    
    $usetmp = preg_replace( '/\/bufferLink.ibd/', '', $v );
    $usetmp = preg_replace( '/^\.\/mariadb-binary-backup-/', '', $usetmp );
    $usetmp = preg_replace( '/[\/.]/', '-', $usetmp );
    newfile_dir_init( "bufferLink-recovery-tmp-$usetmp" );
    if ( !$quiet ) {
        echo "using directory $newfile_dir\n";
    }

    ## the bufferLink-create.sql is needed by the undrop code to extract data from the ibd
    
    $bufferLink_create_file = "bufferLink-create.sql";
    ## A backup from after row versions has their four columns; its .frm next to the .ibd names them
    $frm = preg_replace( '/\.ibd$/', '.frm', $v );
    $definition = @file_get_contents( $frm );
    if ( !$definition || strpos( $definition, 'concentration' ) === false ) {
        error_exit( "Cannot determine bufferLink layout from $frm" );
    }
    $row_version_columns = '';
    if ( strpos( $definition, 'rowVersion' ) !== false ) {
        foreach ( row_version_columns() as $column => $type ) {
            if ( strpos( $definition, $column ) === false ) {
                error_exit( "Incomplete row-version layout in $frm" );
            }
            $row_version_columns .= "  $column $type ,\n";
        }
    }
    $create = str_replace( "__ROW_VERSION_COLUMNS__", $row_version_columns, $bufferLink_create_contents );
    if ( !file_put_contents( "$newfile_dir/$bufferLink_create_file", $create ) ) {
        error_exit( "error creating $newfile_dir/$bufferLink_create_file" );
    }

    ## The stream scanner skips full_crc32 pages. Read the clustered index
    ## directly from a 16 KiB file-per-table backup, excluding secondary indexes.
    $root = file_get_contents( $v, false, null, 3 * 16384, 74 );
    if ( strlen( $root ) !== 74 || substr( $root, 4, 4 ) !== pack( 'N', 3 )
         || substr( $root, 24, 2 ) !== pack( 'n', 17855 ) ) {
        error_exit( "Cannot identify the bufferLink clustered index in $v" );
    }
    $index = implode( ':', unpack( 'N2', substr( $root, 66, 8 ) ) );
    $cmd = "cd $newfile_dir && ../$c_parser -6 -T $index -f " . escapeshellarg( "../$v" )
         . " -t $bufferLink_create_file -o stdout -l stderr";
    run_cmd( $cmd );
    $pagecontent = file( "$newfile_dir/stdout", FILE_IGNORE_NEW_LINES );
    $recs = preg_grep( '/\tbufferLink\t/', $pagecontent );
    $stats = file_get_contents( "$newfile_dir/stderr" );
    if ( !preg_match( '/-- STATUS (.+) STATUS END/', $stats, $match )
         || !( $summary = json_decode( $match[1], true ) ) || $summary['records_lost']
         || $summary['records_expected'] !== count( $recs ) ) {
        error_exit( "Incomplete recovery from $v. Check $newfile_dir/stderr" );
    }
    foreach ( $recs as $rec ) {

        $fields = explode( "\t", explode( "\tbufferLink\t", $rec, 2 )[1] );
        if ( count( $fields ) < 3 || !ctype_digit( $fields[0] ) || !ctype_digit( $fields[1] )
             || ( $fields[2] !== 'NULL' && !is_numeric( $fields[2] ) ) ) {
            error_exit( "Invalid bufferLink record in $v" );
        }
        $bufferID = (int) $fields[0];
        $bufferComponentID = (int) $fields[1];
        $concentration = $fields[2] === 'NULL' ? null : round( (float) $fields[2], 4 );

        # create the $addrecs data

        if ( isset( $addrecs[ $bufferID ] ) ) {
            if ( isset( $addrecs[ $bufferID ][ $bufferComponentID ] ) ) {
                ## check to see if we already had this entry with a different concentration
                if ( $addrecs[ $bufferID ][ $bufferComponentID ] != $concentration ) {
                    error_exit( "bufferID $bufferID bufferComponentID $bufferComponentID concentration mismatch $addrecs[$bufferID][$bufferComponentID] != $concentration" );
                } else {
                    ## ok, duplicate
                }
            } else {
                ## found new bufferID bufferComponentID pair
                $addrecs[ $bufferID ][ $bufferComponentID ] = $concentration;
            }
        } else {
            ## found new bufferID
            $addrecs[ $bufferID ] = [];
            $addrecs[ $bufferID ][ $bufferComponentID ] = $concentration;
        }
    }
}

debug_json( "addrecs count_entries() = " . count_entries( $addrecs ), $addrecs, 1 );

## prune addrecs (newly found from ibd) if already in currentrecs (those in the active database) and equal, die if differ

foreach ( $addrecs as $k => $v ) {
    if ( isset( $currentrecs[ $k ] ) ) {
        ## do all values match?
        if ( $addrecs[ $k ] !== $currentrecs[ $k ] ) {
            echo "WARNING: bufferID $k to restore & current mismatch:\n"
                . "to restore:" . json_encode( $addrecs[ $k ] , JSON_PRETTY_PRINT ) . "\n"
                . "current:" . json_encode( $currentrecs[ $k ] , JSON_PRETTY_PRINT ) . "\n"
                ;
                
            error_exit( "bufferID $k to restore & current don't match" );
        }
        unset( $addrecs[ $k ] );
    }
}

debug_json( "addrecs count_entries() after removal of current = " . count_entries( $addrecs ), $addrecs, 1 );

## summary info
if ( !$quiet ) {
    echoline();

    echo sprintf(
        "%d current bufferLink records exist\n"
        ."%d new records were found\n"
        , count_entries( $currentrecs )
        , count_entries( $addrecs )
        );
}

if ( !count_entries( $addrecs ) ) {
    echo "Nothing to do for $db\n";
    if ( !$quiet ) {
        echoline();
    }
    exit(0);
}

if ( !$quiet ) {
    echoline();
    $bufferIDs = array_keys( $addrecs );
    sort( $bufferIDs );
    echo "$db : New records bufferIDs : " . implode( ", " , $bufferIDs ) . "\n";
    echoline();
}

## create sql

if ( $update ) {
    echo "Updating database $db\n";
    foreach ( $addrecs as $bufferID => $v ) {
        foreach ( $v as $bufferComponentID => $concentration ) {
            $concentration = $concentration ?? 'NULL';
            $query = "insert into $db.bufferLink ( bufferID, bufferComponentID, concentration ) values ($bufferID,$bufferComponentID,$concentration);";
            $res = mysqli_query( $db_handle, $query );
            if ( !$res ) {
                error_exit( "db query failed : $query\ndb query error: " . mysqli_error($db_handle) );
            }
        }
    }
} else {
    echo "Database $db needs updating\n";
    exit( -1 );
}
