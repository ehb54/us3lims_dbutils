<?php

$self = __FILE__;

$notes = <<<__EOD
usage: $self {options} {db_config_file}

Copies the data of chosen people from one LIMS instance database into a newly created one,
on this host or another, also from an older us3_sql schema. The export writes a package
(a tar holding the rows and a manifest); the import loads one.

Export, on the host of the source instance:
--export               : write a package to the current directory
--db dbname            : the source instance database
--person email         : a person whose data goes (repeat for more)
--keep-optima-login    : keep instruments' Optima host and login (blanked by default)
--plan                 : say what would be exported; write nothing

Import, on the host of the target instance (made by newinst and not yet used):
--import package.tar   : load the package
--db dbname            : the target instance database
--plan                 : say what would change; change nothing
--mycnf file           : the root defaults file for the mysql client (default: my.cnf here)
--add                  : into a target an earlier import of the same people filled: add the
                         rows it lacks, with their IDs; rows it has must be the same (people,
                         lab 1 and seed rows keep the target's content); nothing moves
--drop-staging         : only remove the staging database a failed import left, and exit

--help                 : print this information and exit
--debug                : more output

The chosen people's data: their experiments with everything recorded for them (raw and
edited data, models, noise, reports, HPC analyses including those others ran), their
projects, solutions, buffers, analytes, models, protocols, reports, images, GMP runs,
permits, reference scans and account audit trail, plus every row those need (labs,
instruments, rotors, calibrations, other people's records named in them). People who are
named but not chosen come without a password, address or login.

Every row keeps its ID. The import moves the rows a newly created instance already has
out of the way, taking a person already there by email and seed rows by GUID or ID, and
refuses a target holding anything else. An import needs root's defaults file for the
mysql client: my.cnf in the current directory, or --mycnf; it and db_config.php must name
the same server.

__EOD;

require "utility.php";
require_once "extract_lib.php";

## a row is held whole while it is written (a multi-wavelength raw data blob can be large)
ini_set( 'memory_limit', '2G' );

$u_argv = $argv;
array_shift( $u_argv );

$anyargs    = false;
$export     = false;
$import     = '';
$db         = '';
$persons    = [];
$plan_only  = false;
$keep_optima = false;
$drop_staging = false;
$add        = false;
$mycnf      = '';
$debug      = 0;

while ( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
   $anyargs = true;
   switch ( $arg = $u_argv[ 0 ] ) {
      case "--help": {
         echo $notes;
         exit;
      }
      case "--export": {
         array_shift( $u_argv );
         $export = true;
         break;
      }
      case "--import":
      case "--db":
      case "--mycnf":
      case "--person": {
         array_shift( $u_argv );
         if ( !count( $u_argv ) ) {
            error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
         }
         $val = array_shift( $u_argv );
         if ( $arg === "--person" ) {
            $persons[] = $val;
         } elseif ( $arg === "--mycnf" ) {
            $mycnf = $val;
         } elseif ( $arg === "--db" ) {
            if ( strlen( $db ) ) {
               error_exit( "ERROR: option '$arg' can only be specified once" );
            }
            $db = $val;
         } else {
            if ( strlen( $import ) ) {
               error_exit( "ERROR: option '$arg' can only be specified once" );
            }
            $import = $val;
         }
         break;
      }
      case "--plan": {
         array_shift( $u_argv );
         $plan_only = true;
         break;
      }
      case "--add": {
         array_shift( $u_argv );
         $add = true;
         break;
      }
      case "--keep-optima-login": {
         array_shift( $u_argv );
         $keep_optima = true;
         break;
      }
      case "--drop-staging": {
         array_shift( $u_argv );
         $drop_staging = true;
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

if ( !$anyargs || count( $u_argv ) > 1 ) {
   echo $notes;
   exit;
}

if ( ( $export ? 1 : 0 ) + ( strlen( $import ) ? 1 : 0 ) + ( $drop_staging ? 1 : 0 ) !== 1 ) {
   error_exit( "ERROR: give exactly one of --export, --import or --drop-staging\n$notes" );
}
if ( !$drop_staging && !strlen( $db ) ) {
   error_exit( "ERROR: --db is required" );
}
if ( $export && !count( $persons ) ) {
   error_exit( "ERROR: --export needs at least one --person" );
}
if ( !$export && ( count( $persons ) || $keep_optima ) ) {
   error_exit( "ERROR: --person and --keep-optima-login are export options" );
}
if ( ( strlen( $mycnf ) || $add ) && !strlen( $import ) ) {
   error_exit( "ERROR: --mycnf and --add are import options" );
}

$config_file = "db_config.php";
$use_config_file = count( $u_argv ) ? array_shift( $u_argv ) : $config_file;
if ( !file_exists( $use_config_file ) ) {
   error_exit( "$self: $use_config_file does not exist\n\nto fix:\n\ncp {$config_file}.template $use_config_file\nand edit with appropriate values" );
}
file_perms_must_be( $use_config_file );
require $use_config_file;

open_db();
$h = $db_handle;

if ( $drop_staging ) {
   extract_q( $h, "DROP DATABASE IF EXISTS `" . EXTRACT_STAGING_DB . "`" );
   echo "removed " . EXTRACT_STAGING_DB . " if it was there\n";
   exit;
}

sql_identifier_or_die( $db );
if ( !in_array( $db, existing_dbs(), true ) ) {
   error_exit( "$db is not an instance database on this server" );
}

$map = extract_map();

if ( $export ) {
   extract_export( $h, $db, $persons, $map, $plan_only, $keep_optima );
} else {
   extract_import( $h, $db, $import, $map, $plan_only, strlen( $mycnf ) ? $mycnf : "my.cnf", $add );
}
exit;

## ---------------------------------------------------------------- export

function extract_export( $h, $db, array $persons, array $map, $plan_only, $keep_optima ) {
   ## the zone this server's DATETIME values were written in (people_audit), as stage1 records it
   $tz = extract_col( $h, "SELECT @@session.time_zone" )[ 0 ];
   if ( $tz === 'SYSTEM' ) {
      $tz = resolve_system_timezone();
      if ( $tz === null ) {
         error_exit( "this host's time zone could not be resolved; people_audit times could not be converted on import" );
      }
   }
   $server = extract_col( $h, "SELECT VERSION()" )[ 0 ];

   ## one consistent snapshot for the selection and every row written; plain reads take no locks
   extract_q( $h, "SET NAMES binary" );
   extract_q( $h, "SET time_zone = '+00:00'" );
   extract_q( $h, "SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ" );
   extract_q( $h, "START TRANSACTION WITH CONSISTENT SNAPSHOT" );

   $columns = extract_columns( $h, $db );
   $gaps = extract_map_gaps( $map, $columns );
   if ( count( $gaps ) ) {
      error_exit( "$db has what this tool does not know, so it cannot say what belongs to whom:\n  "
                  . implode( "\n  ", $gaps ) . "\nNothing was exported" );
   }

   $seeds = [];
   $errors = '';
   foreach ( $persons as $email ) {
      $ids = extract_col( $h, "SELECT personID FROM `$db`.people WHERE LOWER(email) = LOWER('" . mysqli_real_escape_string( $h, $email ) . "')" );
      if ( count( $ids ) !== 1 ) {
         $errors .= "--person $email matches " . count( $ids ) . " people in $db\n";
      } else {
         $seeds[ $ids[ 0 ] ] = $email;
      }
   }
   if ( strlen( $errors ) ) {
      error_exit( $errors . "Nothing was exported" );
   }

   $sel = extract_select( $h, $db, $map, $columns, array_keys( $seeds ) );
   $S = $sel[ 'S' ];

   $stale = extract_busy_check( $h, $db, $S, $columns );

   ## what goes, per table
   headerline( "Export of $db" );
   $counts = [];
   foreach ( $map as $t => $spec ) {
      if ( !empty( $spec[ 'never' ] ) || !isset( $columns[ $t ] ) ) {
         continue;
      }
      list( $selcol, $settable ) = extract_selector( $map, $t );
      $ids = isset( $S[ $settable ] ) ? array_keys( $S[ $settable ] ) : [];
      if ( !count( $ids ) ) {
         continue;
      }
      if ( !empty( $spec[ 'key' ] ) ) {
         $own = count( array_filter( $S[ $t ] ) );
         $counts[ $t ] = count( $ids );
         printf( "%-32s %7d rows (%d needed by them)\n", $t, count( $ids ), count( $ids ) - $own );
      } else {
         $n = 0;
         foreach ( array_chunk( $ids, EXTRACT_CHUNK ) as $chunk ) {
            $n += (int) extract_col( $h, "SELECT COUNT(*) FROM `$db`.`$t` WHERE `$selcol` IN (" . extract_quote_list( $h, $chunk ) . ")" )[ 0 ];
         }
         if ( $n ) {
            $counts[ $t ] = $n;
            printf( "%-32s %7d rows\n", $t, $n );
         }
      }
   }
   $people = extract_people_rows( $h, $db, array_keys( $S[ 'people' ] ) );
   echoline();
   echo "Chosen:\n";
   foreach ( $seeds as $id => $email ) {
      echo "  $id {$people[ $id ]['fname']} {$people[ $id ]['lname']} <{$people[ $id ]['email']}>\n";
   }
   $named = array_diff( array_keys( $S[ 'people' ] ), array_keys( $seeds ) );
   if ( count( $named ) ) {
      echo "Named in their data, coming without login:\n";
      foreach ( $named as $id ) {
         echo "  $id {$people[ $id ]['fname']} {$people[ $id ]['lname']} <{$people[ $id ]['email']}>\n";
      }
   }
   $foreign = extract_foreign_experiments( $h, $db, $S );
   if ( count( $foreign ) ) {
      echo "Other people's experiments their data needs (the experiment row, and only the data rows named):\n";
      foreach ( $foreign as $line ) {
         echo "  $line\n";
      }
   }
   if ( count( $stale ) ) {
      $by = [];
      foreach ( $stale as $id => $st ) {
         $by[ $st ][] = $id;
      }
      echo "Analyses whose result still says queued or running, with no job in gfac or the dispatch ledger (copied as they are):\n";
      foreach ( $by as $st => $ids ) {
         echo "  $st: " . count( $ids ) . " (" . implode( ',', array_slice( $ids, 0, 10 ) ) . ( count( $ids ) > 10 ? ',...' : '' ) . ")\n";
      }
   }
   if ( count( $sel[ 'dangling' ] ) ) {
      echo "References that already name nothing in $db (left as they are):\n";
      foreach ( $sel[ 'dangling' ] as $ref => $vals ) {
         echo "  $ref: " . count( $vals ) . " value(s)\n";
      }
   }
   echoline();
   if ( $plan_only ) {
      extract_q( $h, "ROLLBACK" );
      echo "--plan: nothing written\n";
      return;
   }

   umask( 077 );
   $name = "extract-$db-" . gmdate( 'Ymd-His' );
   if ( file_exists( $name ) || file_exists( "$name.tar" ) ) {
      error_exit( "$name exists; move it away first" );
   }
   if ( !mkdir( $name, 0700 ) ) {
      error_exit( "could not make $name" );
   }
   $out = popen( "gzip -c > " . escapeshellarg( "$name/data.sql.gz" ), 'w' );
   if ( !$out ) {
      error_exit( "could not write $name/data.sql.gz" );
   }
   fwrite( $out, extract_sql_header() );
   $written = [];
   $maxlen = 0;
   foreach ( $map as $t => $spec ) {
      if ( !isset( $counts[ $t ] ) ) {
         continue;
      }
      list( $selcol, $settable ) = extract_selector( $map, $t );
      $fix = null;
      if ( $t === 'people' ) {
         $fix = function ( &$row ) use ( $seeds ) {
            if ( !isset( $seeds[ $row[ 'personID' ] ] ) ) {
               extract_person_without_login( $row );
            }
         };
      } elseif ( $t === 'instrument' && !$keep_optima ) {
         $fix = function ( &$row ) {
            foreach ( [ 'optimaHost', 'optimaDBusername', 'optimaDBpassw' ] as $c ) {
               if ( array_key_exists( $c, $row ) && $row[ $c ] !== null ) {
                  $row[ $c ] = '';
               }
            }
         };
      }
      $written[ $t ] = extract_write_table( $h, $db, $t, $selcol, array_keys( $S[ $settable ] ), $columns[ $t ], $out, $fix, $maxlen );
      if ( $written[ $t ] !== $counts[ $t ] ) {
         error_exit( "$t: wrote {$written[$t]} rows, selected {$counts[$t]}" );
      }
   }
   if ( pclose( $out ) !== 0 ) {
      error_exit( "compressing $name/data.sql.gz failed" );
   }
   extract_q( $h, "COMMIT" );

   $schema = [];
   foreach ( $written as $t => $n ) {
      foreach ( $columns[ $t ] as $c => $info ) {
         $schema[ $t ][ $c ] = $info[ 'ctype' ];
      }
   }
   $dangling = [];
   foreach ( $sel[ 'dangling' ] as $ref => $vals ) {
      $dangling[ $ref ] = array_map( 'strval', array_keys( $vals ) );
   }
   $manifest = [
      'format'      => EXTRACT_FORMAT,
      'tool'        => extract_tool_version(),
      'created_utc' => gmdate( 'Y-m-d\TH:i:s\Z' ),
      'source'      => [ 'db' => $db, 'server' => $server, 'time_zone' => $tz ],
      'chosen'      => array_map( 'strval', array_keys( $seeds ) ),
      'named'       => array_map( 'strval', array_values( $named ) ),
      'keep_optima_login' => $keep_optima,
      'counts'      => $written,
      'max_statement' => $maxlen,
      'dangling'    => (object) $dangling,
      'schema'      => $schema,
   ];
   if ( file_put_contents( "$name/manifest.json", json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" ) === false ) {
      error_exit( "could not write $name/manifest.json" );
   }
   run_cmd( "tar cf " . escapeshellarg( "$name.tar" ) . " " . escapeshellarg( $name ) );
   run_cmd( "rm -r " . escapeshellarg( $name ) );
   echo "wrote $name.tar (" . array_sum( $written ) . " rows); it holds password hashes: keep it private\n";
}

## A person named in the chosen data but not chosen: who they are, nothing to log in with.
function extract_person_without_login( &$row ) {
   $blank = [ 'address', 'city', 'state', 'zip', 'country', 'phone', 'username', 'password', 'clusterAuthorizations' ];
   foreach ( $blank as $c ) {
      if ( array_key_exists( $c, $row ) && $row[ $c ] !== null ) {
         $row[ $c ] = '';
      }
   }
   foreach ( [ 'activated', 'account_enabled', 'userlevel', 'advancelevel', 'authenticatePAM' ] as $c ) {
      if ( array_key_exists( $c, $row ) && $row[ $c ] !== null ) {
         $row[ $c ] = '0';
      }
   }
}

function extract_people_rows( $h, $db, array $ids ) {
   $out = [];
   foreach ( array_chunk( $ids, EXTRACT_CHUNK ) as $chunk ) {
      $res = extract_q( $h, "SELECT personID, fname, lname, email FROM `$db`.people WHERE personID IN (" . extract_quote_list( $h, $chunk ) . ")" );
      while ( $row = mysqli_fetch_assoc( $res ) ) {
         $out[ $row[ 'personID' ] ] = $row;
      }
   }
   return $out;
}

## Experiments included only because the chosen data needs them, with their owners.
function extract_foreign_experiments( $h, $db, array $S ) {
   $out = [];
   $ids = isset( $S[ 'experiment' ] ) ? array_keys( array_filter( $S[ 'experiment' ], function ( $own ) { return !$own; } ) ) : [];
   foreach ( array_chunk( $ids, EXTRACT_CHUNK ) as $chunk ) {
      $res = extract_q( $h, "SELECT e.experimentID, e.runID, GROUP_CONCAT( p.email ) FROM `$db`.experiment e"
                            . " LEFT JOIN `$db`.experimentPerson ep ON ep.experimentID = e.experimentID"
                            . " LEFT JOIN `$db`.people p ON p.personID = ep.personID"
                            . " WHERE e.experimentID IN (" . extract_quote_list( $h, $chunk ) . ") GROUP BY e.experimentID, e.runID" );
      while ( $row = mysqli_fetch_row( $res ) ) {
         $out[] = "experiment {$row[0]} ({$row[1]}) of " . ( $row[ 2 ] === null ? 'nobody' : $row[ 2 ] );
      }
   }
   ## editedData 1 is the "unassigned" placeholder every instance has, not anyone's data
   foreach ( [ 'rawData' => 'experimentID', 'editedData' => 'rawDataID' ] as $t => $parent ) {
      $ids = isset( $S[ $t ] ) ? array_keys( array_filter( $S[ $t ], function ( $own ) { return !$own; } ) ) : [];
      $n = 0;
      foreach ( array_chunk( $ids, EXTRACT_CHUNK ) as $chunk ) {
         $n += (int) extract_col( $h, "SELECT COUNT(*) FROM `$db`.`$t` WHERE `$parent` > 0 AND `$t" . "ID` IN (" . extract_quote_list( $h, $chunk ) . ")" )[ 0 ];
      }
      if ( $n ) {
         $out[] = "$n $t row(s) of such experiments (named by their models, noise or analyses)";
      }
   }
   return $out;
}

## Refuses while an analysis of the chosen data is in flight: its rows would change after the
## copy, and the scheduler would write to the source. In flight is what the upgrade's idle check
## counts (uslims_jobs.php --busy): a gfac.analysis row, an unsettled dispatch request. A result
## that still says queued or running with neither is a job that ended without being closed; it
## is returned as a note and copied as it is.
function extract_busy_check( $h, $db, array $S, array $columns ) {
   $busy = [];
   $stale = [];
   $req = isset( $S[ 'HPCAnalysisRequest' ] ) ? array_keys( $S[ 'HPCAnalysisRequest' ] ) : [];
   $afa = isset( $S[ 'autoflowAnalysis' ] ) ? array_keys( $S[ 'autoflowAnalysis' ] ) : [];
   $gfacids = [];
   foreach ( array_chunk( $req, EXTRACT_CHUNK ) as $chunk ) {
      $res = extract_q( $h, "SELECT HPCAnalysisRequestID, queueStatus, gfacID FROM `$db`.HPCAnalysisResult WHERE HPCAnalysisRequestID IN ("
                            . extract_quote_list( $h, $chunk ) . ")" );
      while ( $row = mysqli_fetch_row( $res ) ) {
         if ( in_array( $row[ 1 ], [ 'queued', 'running' ], true ) ) {
            $stale[ $row[ 0 ] ] = $row[ 1 ];
         }
         if ( $row[ 2 ] !== null && $row[ 2 ] !== '' ) {
            $gfacids[] = $row[ 2 ];
         }
      }
   }
   $gfac_cols = extract_columns( $h, 'gfac' );
   if ( isset( $gfac_cols[ 'analysis' ] ) ) {
      $udb = "us3_db = '" . mysqli_real_escape_string( $h, $db ) . "'";
      foreach ( array_chunk( $gfacids, EXTRACT_CHUNK ) as $chunk ) {
         foreach ( extract_col( $h, "SELECT gfacID FROM gfac.analysis WHERE $udb AND gfacID IN (" . extract_quote_list( $h, $chunk ) . ")" ) as $g ) {
            $busy[] = "gfac.analysis still holds job $g";
         }
      }
      foreach ( [ 'HPCAnalysisRequestID' => $req, 'autoflowAnalysisID' => $afa ] as $c => $ids ) {
         if ( !isset( $gfac_cols[ 'analysis' ][ $c ] ) ) {
            continue;
         }
         foreach ( array_chunk( $ids, EXTRACT_CHUNK ) as $chunk ) {
            foreach ( extract_col( $h, "SELECT id FROM gfac.analysis WHERE $udb AND `$c` IN (" . extract_quote_list( $h, $chunk ) . ")" ) as $g ) {
               $busy[] = "gfac.analysis row $g is a job for $c in the chosen data";
            }
         }
      }
   }
   if ( isset( $columns[ 'dispatch_request' ] ) ) {
      foreach ( [ 'HPCAnalysisRequestID' => $req, 'autoflowAnalysisID' => $afa ] as $c => $ids ) {
         foreach ( array_chunk( $ids, EXTRACT_CHUNK ) as $chunk ) {
            foreach ( extract_col( $h, "SELECT dispatchRequestID FROM `$db`.dispatch_request WHERE `$c` IN (" . extract_quote_list( $h, $chunk ) . ")"
                                       . " AND state NOT IN ('CLOSED','FAILED','EXPIRED','CANCELLED')" ) as $d ) {
               $busy[] = "dispatch_request $d is not settled";
            }
         }
      }
   }
   if ( count( $busy ) ) {
      error_exit( "analyses of the chosen data are in flight:\n  " . implode( "\n  ", array_unique( $busy ) )
                  . "\nNothing was exported; rerun when they are done" );
   }
   return $stale;
}

function extract_tool_version() {
   $v = @file_get_contents( __DIR__ . "/VERSION" );
   $c = trim( (string) @shell_exec( "git -C " . escapeshellarg( __DIR__ ) . " rev-parse --short HEAD 2>/dev/null" ) );
   return trim( (string) $v ) . ( strlen( $c ) ? " ($c)" : "" );
}

## ---------------------------------------------------------------- import

function extract_import( $h, $target, $package, array $map, $plan_only, $myconf, $add ) {
   $staging = EXTRACT_STAGING_DB;
   if ( !file_exists( $myconf ) ) {
      error_exit( "$myconf does not exist: give root's defaults file with --mycnf, or create my.cnf in the current directory with:\n"
                  . "[client]\npassword=YOUR_ROOT_DB_PASSWORD\nmax_allowed_packet=256M" );
   }
   file_perms_must_be( $myconf );
   if ( !is_readable( $package ) ) {
      error_exit( "cannot read $package" );
   }
   if ( in_array( $staging, extract_col( $h, "SHOW DATABASES" ), true ) ) {
      error_exit( "$staging exists: an import is running or one failed. If none is running, look at it, then remove it with --drop-staging" );
   }

   umask( 077 );
   $work = "import-$target-" . gmdate( 'Ymd-His' ) . "-" . getmypid();
   if ( file_exists( $work ) || !mkdir( $work, 0700 ) ) {
      error_exit( "could not make $work" );
   }
   run_cmd( "tar xf " . escapeshellarg( $package ) . " -C " . escapeshellarg( $work ) );
   $dirs = glob( "$work/extract-*", GLOB_ONLYDIR );
   if ( count( $dirs ) !== 1 || !file_exists( "$dirs[0]/manifest.json" ) || !file_exists( "$dirs[0]/data.sql.gz" ) ) {
      error_exit( "$package is not an extract package" );
   }
   $manifest = json_decode( file_get_contents( "$dirs[0]/manifest.json" ), true );
   $data = "$dirs[0]/data.sql.gz";
   if ( !is_array( $manifest ) || !isset( $manifest[ 'format' ] ) || $manifest[ 'format' ] !== EXTRACT_FORMAT ) {
      error_exit( "$package: unknown package format" );
   }
   headerline( ( $add ? "Added import" : "Import" ) . " of {$manifest['source']['db']} ({$manifest['created_utc']}, "
               . array_sum( $manifest[ 'counts' ] ) . " rows) into $target" );

   ## the target: a newly created instance this tool understands, without triggers
   $tcols = extract_columns( $h, $target );
   $errors = [];
   foreach ( extract_map_gaps( $map, $tcols ) as $g ) {
      $errors[] = "$target has $g, which this tool does not know";
   }
   foreach ( $add ? [] : extract_target_not_fresh( $h, $target, $map ) as $t => $why ) {
      $errors[] = "$target.$t: $why; the target must be a newly created instance (or, after an import of the same people, use --add)";
   }
   foreach ( extract_col( $h, "SELECT CONCAT( EVENT_OBJECT_TABLE, '.', TRIGGER_NAME ) FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = '"
                              . mysqli_real_escape_string( $h, $target ) . "'" ) as $tr ) {
      $errors[] = "$target has trigger $tr; this tool does not import into tables with triggers";
   }
   ## every table and column the package writes is in the target (an older source's are a subset)
   $pcols = dump_insert_columns( [ $data ] );
   ## the manifest counts exactly the tables the data holds, each a plain identifier, before any goes into SQL
   $counted = array_keys( $manifest[ 'counts' ] );
   $bad_names = array_filter( $counted, function ( $t ) { return !is_sql_identifier( $t ); } );
   if ( count( $bad_names ) || array_diff( $counted, array_keys( $pcols ) ) || array_diff( array_keys( $pcols ), $counted ) ) {
      error_exit( "$package: the manifest's tables (" . implode( ', ', $counted ) . ") are not the tables its data holds ("
                  . implode( ', ', array_keys( $pcols ) ) . "); nothing was changed" );
   }
   foreach ( import_schema_mismatches( $h, $target, $pcols ) as $miss ) {
      $errors[] = "$target lacks $miss, which the package holds";
   }
   ## the longest row must fit the server's packet limit (and the mysql client's, in my.cnf)
   $packet = (int) extract_col( $h, "SELECT @@global.max_allowed_packet" )[ 0 ];
   if ( isset( $manifest[ 'max_statement' ] ) && (int) $manifest[ 'max_statement' ] + 1024 > $packet ) {
      $errors[] = "the package's longest row is {$manifest['max_statement']} bytes, more than this server's max_allowed_packet"
                  . " ($packet); raise it (and max_allowed_packet in $myconf) first";
   }
   if ( count( $errors ) ) {
      error_exit( implode( "\n", $errors ) . "\nNothing was changed" );
   }

   ## staging: the target's tables, the package's rows
   extract_q( $h, "CREATE DATABASE `$staging`" );
   $stables = array_keys( $pcols );
   foreach ( $stables as $t ) {
      extract_q( $h, "CREATE TABLE `$staging`.`$t` LIKE `$target`.`$t`" );
   }
   ## a source older than userNamePAM (us3_sql 2024-05-29) gives every person '' there (#1189)
   $pam_from_email = isset( $pcols[ 'people' ] ) && isset( $tcols[ 'people' ][ 'userNamePAM' ] ) && !in_array( 'userNamePAM', $pcols[ 'people' ], true );
   if ( $pam_from_email ) {
      extract_q( $h, "ALTER TABLE `$staging`.people MODIFY userNamePAM {$tcols['people']['userNamePAM']['ctype']} NULL" );
   }
   echo "loading the package into $staging\n";
   run_cmd( "bash -o pipefail -c " . escapeshellarg( "gzip -dc " . escapeshellarg( $data ) . " | mysql --defaults-file=" . escapeshellarg( $myconf ) . " -u root $staging" ) );
   if ( $pam_from_email ) {
      $n = extract_q( $h, "UPDATE `$staging`.people SET userNamePAM = email WHERE userNamePAM IS NULL" ) ? mysqli_affected_rows( $h ) : 0;
      echo "NOTICE: the source predates people.userNamePAM; set from email for $n person(s)\n";
   }
   foreach ( $manifest[ 'counts' ] as $t => $n ) {
      $have = (int) extract_col( $h, "SELECT COUNT(*) FROM `$staging`.`$t`" )[ 0 ];
      if ( $have !== (int) $n ) {
         error_exit( "$t: the package says $n rows, $have loaded into $staging. If db_config.php and $myconf name different servers,"
                     . " the rows went to the other one. $staging is left for a look (--drop-staging removes it)" );
      }
   }
   ## the release's data migrations: people_audit times to UTC, from the source's zone
   if ( isset( $pcols[ 'people_audit' ] ) && isset( $tcols[ 'people_audit' ][ 'created_at_utc' ] ) ) {
      if ( !migrate_people_audit_created_at_to_utc( $h, $staging, $manifest[ 'source' ][ 'time_zone' ] ) ) {
         error_exit( "people_audit could not be converted to UTC; $staging is left for a look (--drop-staging removes it)" );
      }
   }

   if ( $add ) {
      $plan = extract_add_plan( $h, $target, $staging, $map, $stables, $tcols, $manifest[ 'chosen' ] );
      extract_print_add_plan( $target, $plan, $stables );
   } else {
      $plan = extract_key_plan( $h, $target, $staging, $map, $stables );
      extract_print_plan( $target, $map, $plan, $stables, $manifest );
   }
   if ( count( $plan[ 'errors' ] ) ) {
      extract_q( $h, "DROP DATABASE `$staging`" );
      error_exit( implode( "\n", $plan[ 'errors' ] ) . "\nNothing was changed" );
   }
   if ( $plan_only ) {
      extract_q( $h, "DROP DATABASE `$staging`" );
      echo "--plan: nothing changed\n";
      run_cmd( "rm -r " . escapeshellarg( $work ) );
      return;
   }

   ## one transaction: moves, rows, checks
   extract_q( $h, "SET FOREIGN_KEY_CHECKS = 0" );
   extract_q( $h, "SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO,NO_ENGINE_SUBSTITUTION'" );
   global $extract_in_transaction;
   extract_q( $h, "START TRANSACTION" );
   $extract_in_transaction = true;
   $before = [];
   foreach ( $stables as $t ) {
      $before[ $t ] = (int) extract_col( $h, "SELECT COUNT(*) FROM `$target`.`$t`" )[ 0 ];
   }
   if ( !$add ) {
      extract_apply_moves( $h, $target, $map, $plan, $tcols );
   }
   $inserted = [];
   foreach ( $stables as $t ) {
      $cols = '`' . implode( '`,`', array_keys( $tcols[ $t ] ) ) . '`';
      $key = isset( $map[ $t ][ 'key' ] ) ? $map[ $t ][ 'key' ] : null;
      if ( $add ) {
         extract_q( $h, extract_add_insert_sql( $target, $staging, $t, $key, array_keys( $tcols[ $t ] ) ) );
      } else {
         $where = '';
         if ( $key && !empty( $plan[ 'match' ][ $t ] ) ) {
            $where = " WHERE `$key` NOT IN (" . extract_quote_list( $h, array_keys( $plan[ 'match' ][ $t ] ) ) . ")";
         }
         extract_q( $h, "INSERT INTO `$target`.`$t` ($cols) SELECT $cols FROM `$staging`.`$t`$where" );
      }
      $inserted[ $t ] = mysqli_affected_rows( $h );
      $after = (int) extract_col( $h, "SELECT COUNT(*) FROM `$target`.`$t`" )[ 0 ];
      if ( $add ) {
         $expect = $before[ $t ] + $plan[ 'new' ][ $t ];
      } else {
         $expect = $before[ $t ] + (int) $manifest[ 'counts' ][ $t ] - ( isset( $plan[ 'match' ][ $t ] ) ? count( $plan[ 'match' ][ $t ] ) : 0 );
      }
      if ( $after !== $expect || $inserted[ $t ] !== $after - $before[ $t ] ) {
         extract_q( $h, "ROLLBACK" );
         error_exit( "$t: $after rows after the import, expected $expect; rolled back, nothing changed; $staging is left for a look" );
      }
   }
   ## every reference resolves, except those that named nothing in the source already
   $allowed = isset( $manifest[ 'dangling' ] ) ? $manifest[ 'dangling' ] : [];
   $bad = [];
   foreach ( extract_unresolved( $h, $target, $map, $tcols ) as $ref => $vals ) {
      $ok = isset( $allowed[ $ref ] ) ? array_flip( $allowed[ $ref ] ) : [];
      $extra = array_diff_key( $vals, $ok );
      if ( count( $extra ) ) {
         $bad[] = "$ref: " . implode( ',', array_slice( array_keys( $extra ), 0, 20 ) );
      }
   }
   if ( count( $bad ) ) {
      extract_q( $h, "ROLLBACK" );
      error_exit( "references in $target that would name nothing:\n  " . implode( "\n  ", $bad )
                  . "\nRolled back, nothing changed; $staging is left for a look" );
   }
   $extract_in_transaction = false;
   extract_q( $h, "COMMIT" );
   extract_q( $h, "SET FOREIGN_KEY_CHECKS = 1" );

   ## autoflow and its history (and the other pairs) draw IDs from one space
   foreach ( [ [ 'autoflow', 'autoflowHistory' ], [ 'autoflowAnalysis', 'autoflowAnalysisHistory' ],
               [ 'autoflowGMPReportEsign', 'autoflowGMPReportEsignHistory' ] ] as $pair ) {
      if ( !isset( $tcols[ $pair[ 0 ] ] ) || !isset( $tcols[ $pair[ 1 ] ] ) ) {
         continue;
      }
      $k = $map[ $pair[ 0 ] ][ 'key' ];
      $next = 1 + max( (int) extract_col( $h, "SELECT COALESCE( MAX(`$k`), 0 ) FROM `$target`.`{$pair[0]}`" )[ 0 ],
                       (int) extract_col( $h, "SELECT COALESCE( MAX(`$k`), 0 ) FROM `$target`.`{$pair[1]}`" )[ 0 ] );
      extract_q( $h, "ALTER TABLE `$target`.`{$pair[0]}` AUTO_INCREMENT = $next" );
   }
   extract_q( $h, "DROP DATABASE `$staging`" );

   echoline();
   echo ( $add ? "added " : "imported " ) . array_sum( $inserted ) . " rows into $target\n";
   $pam = extract_col( $h, "SELECT userNamePAM FROM `$target`.people WHERE authenticatePAM = 1 AND personID IN ("
                           . extract_quote_list( $h, $manifest[ 'chosen' ] ) . ")" );
   if ( count( $pam ) ) {
      echo "These people log in with PAM; give them the new database:\n";
      foreach ( $pam as $u ) {
         echo "  php uslims_permissions.php --user " . escapeshellarg( $u ) . " --add-db $target\n";
      }
   }
   run_cmd( "rm -r " . escapeshellarg( $work ) );
}

function extract_print_add_plan( $target, array $plan, array $stables ) {
   echoline();
   foreach ( $stables as $t ) {
      printf( "%-32s %7d already in $target, %7d new\n", $t, $plan[ 'existing' ][ $t ], $plan[ 'new' ][ $t ] );
   }
   echoline();
   echo "new rows in all: " . array_sum( $plan[ 'new' ] ) . "\n";
}

function extract_print_plan( $target, array $map, array $plan, array $stables, array $manifest ) {
   echoline();
   foreach ( $plan[ 'match' ] as $t => $pairs ) {
      foreach ( $pairs as $iid => $tid ) {
         $how = $map[ $t ][ 'match' ] === 'email' ? 'same email' : ( $map[ $t ][ 'match' ] === 'guid' ? 'same GUID' : 'same fixed ID' );
         echo "$t $iid is already in $target" . ( (string) $iid !== (string) $tid ? " as $tid" : "" ) . " ($how); the target's row is kept"
            . ( (string) $iid !== (string) $tid ? " and becomes $iid" : "" ) . "\n";
      }
   }
   foreach ( $plan[ 'move' ] as $t => $moves ) {
      foreach ( $moves as $old => $new ) {
         if ( !isset( $plan[ 'match' ][ $t ] ) || !in_array( (string) $old, array_map( 'strval', $plan[ 'match' ][ $t ] ), true ) ) {
            echo "$target.$t $old moves to $new to make room\n";
         }
      }
   }
   echoline();
   foreach ( $stables as $t ) {
      $n = (int) $manifest[ 'counts' ][ $t ] - ( isset( $plan[ 'match' ][ $t ] ) ? count( $plan[ 'match' ][ $t ] ) : 0 );
      printf( "%-32s %7d new rows\n", $t, $n );
   }
   echoline();
   echo count( $manifest[ 'chosen' ] ) . " chosen people come with their logins; " . count( $manifest[ 'named' ] ) . " named people without\n";
}
