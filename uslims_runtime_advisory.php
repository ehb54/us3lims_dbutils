<?php
## The runtime advisory pilot on this host: its frozen models, its switch, and a report of both.

$self = basename( __FILE__ );

$notes = <<<__EOD
usage: php $self --status | --enable dir | --disable | --export dir | --remove  [options]

The runtime advisory pilot records a predicted runtime for each eligible submission in
gfac.runtime_prediction, from three frozen models, while \$global_runtime_advisory_enabled is on in
global_config.php. It never changes what is submitted. A change applies from the next submission:
nothing is restarted, and no queue has to drain.

--status        : report the switch, the installed models, the pilot table, recent records and how
                  each active cluster entry is scored. Changes nothing.
--enable dir    : check runtime_advisory_2DSA.json, runtime_advisory_GA.json and
                  runtime_advisory_PCSA.json in dir against their frozen sha256 and common's own
                  loader, install them in ~us3/lims/etc (owner us3, the web account's group, 0640)
                  and turn the switch on: the whole setup, run once. Where gfac.runtime_prediction
                  is missing or lacks a column common's record writer uses, it is first created or
                  completed from common's own SQL files (CREATE TABLE IF NOT EXISTS, ADD COLUMN IF NOT
                  EXISTS). dir must be outside the web root, owned by root or by the account that ran
                  sudo, and writable by no one else. Nothing is changed unless every check passes.
--disable       : turn the switch off. The models, the table and its records stay.
--export dir    : write the pilot's records and their jobs' outcomes for the paper's readout
                  (pearc27.readout_advisory): records.tsv (gfac.runtime_prediction), outcomes.tsv
                  (us3_db, request_id, cpu_time, CPUCount, result_completed and more, from each
                  instance's HPCAnalysisRequest and HPCAnalysisResult) and manifest.json (counts,
                  sha256 of each file, the installed models). Each instance database is named by a
                  label (instance-1, ...) whose key stays on this host, in
                  /var/lib/uslims_runtime_advisory/instance-labels.tsv; --names keeps the database
                  names instead, for a readout that excludes test databases by name or joins a
                  requests.tsv keyed by them. dir must be new or empty,
                  outside the web root; it is made 0700 and given to the account that ran sudo.
                  Changes nothing else, and needs no --apply. --since 'YYYY-MM-DD[ HH:MM:SS]' (UTC)
                  limits the records.
--remove        : take the pilot off this host: turn the switch off and remove the three models
                  (copies kept in the backup directory). The table and its records stay unless
                  --drop-table is given too: then every record is first exported into the backup
                  directory's export/ (with the instance names, as it stays on this host), and the
                  table is dropped only if that export, read back from disk, holds them all.
--apply         : make the changes (as root); without it they are only reported
--json          : print one JSON object instead of text
--hours n       : the window --status counts records over, in hours up to now, UTC (default 24)
--www path      : web root (default /srv/www/htdocs)
--db-config f   : the MariaDB root login that creates, completes, exports and drops
                  gfac.runtime_prediction and reads the instances' outcomes (default: db_config.php
                  beside this script)
--web-user name : account the web code runs as (default: the PHP-FPM pool user, else apache,
                  else www-data); the models get its primary group

Exit status: 0 nothing to change (and --status, and an --export written), 2 changes made, or pending without --apply,
1 refused or failed, 3 usage, 4 --status reported a FAIL. A failed --apply puts back the switch and the
models it changed; a table it created or completed stays, and a failed --drop-table leaves the switch
off, the models removed and the table in place.

--apply copies what it replaces into /var/lib/uslims_runtime_advisory/backup-<time>-pid<pid>/
and adds one line per change to /var/lib/uslims_runtime_advisory/history.log, which --status reads.
A cluster entry the models don't recognize records 'unsupported'; give it the identity of the
hardware it runs on with uslims_clusters.php --edit <entry> --set prediction_cluster_name=<identity>.

__EOD;

function usage( $msg ) {
    global $notes;
    fwrite( STDERR, "$msg\n\n$notes" );
    exit( 3 );
}

$action   = null;
$stage    = null;
$apply    = false;
$json     = false;
$hours    = 24;
$www      = '/srv/www/htdocs';
$web_user = '';
$db_config = __DIR__ . '/db_config.php';
$export_dir = null;
$since      = null;
$drop_table = false;
$names      = false;

## The value given after option $opt, refused when it is missing or is another option.
function opt_value( array &$args, $opt, $what ) {
    $value = array_shift( $args );
    if ( $value === null || $value === '' || $value[ 0 ] === '-' ) {
        usage( "$opt needs $what" );
    }
    return (string) $value;
}

$args = array_slice( $argv, 1 );
while ( $args ) {
    $opt = array_shift( $args );
    switch ( $opt ) {
        case '--help':
            echo $notes;
            exit( 0 );
        case '--status':
        case '--enable':
        case '--disable':
        case '--export':
        case '--remove':
            if ( $action !== null ) {
                usage( "give only one of --status, --enable, --disable, --export and --remove" );
            }
            $action = substr( $opt, 2 );
            if ( $action === 'enable' || $action === 'export' ) {
                $value = array_shift( $args );
                if ( $value === null || $value === '' || $value[ 0 ] === '-' ) {
                    usage( "--$action needs a directory" );
                }
                if ( $action === 'enable' ) {
                    $stage = $value;
                } else {
                    $export_dir = rtrim( $value, '/' );
                }
            }
            break;
        case '--since':
            $since = opt_value( $args, '--since', "a UTC date, 'YYYY-MM-DD' or 'YYYY-MM-DD HH:MM:SS'" );
            $full  = strlen( $since ) === 10 ? "$since 00:00:00" : $since;
            $when  = preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $since )
                     ? DateTime::createFromFormat( '!Y-m-d H:i:s', $full, new DateTimeZone( 'UTC' ) ) : false;
            if ( !$when || $when->format( 'Y-m-d H:i:s' ) !== $full ) {
                usage( "--since needs a real UTC date, 'YYYY-MM-DD' or 'YYYY-MM-DD HH:MM:SS'" );
            }
            break;
        case '--drop-table':
            $drop_table = true;
            break;
        case '--names':
            $names = true;
            break;
        case '--apply':
            $apply = true;
            break;
        case '--json':
            $json = true;
            break;
        case '--hours':
            $value = opt_value( $args, '--hours', 'a whole number of hours' );
            if ( !ctype_digit( $value ) || (int) $value < 1 ) {
                usage( "--hours needs a whole number of hours" );
            }
            $hours = (int) $value;
            break;
        case '--www':
            $www = rtrim( opt_value( $args, '--www', 'a directory' ), '/' );
            if ( $www === '' ) {
                usage( "--www needs a directory" );
            }
            break;
        case '--db-config':
            $db_config = opt_value( $args, '--db-config', 'a file' );
            break;
        case '--web-user':
            $web_user = opt_value( $args, '--web-user', 'an account name' );
            break;
        default:
            usage( "unknown option '$opt'" );
    }
}
if ( $action === null ) {
    usage( "give one of --status, --enable dir, --disable, --export dir and --remove" );
}
if ( ( $action === 'status' || $action === 'export' ) && $apply ) {
    usage( "--$action needs no --apply; it goes with --enable, --disable and --remove" );
}
if ( $since !== null && $action !== 'export' ) {
    usage( "--since goes with --export" );
}
if ( $names && $action !== 'export' ) {
    usage( "--names goes with --export" );
}
if ( $drop_table && $action !== 'remove' ) {
    usage( "--drop-table goes with --remove" );
}

require_once __DIR__ . '/utility.php';
require_once __DIR__ . '/runtime_advisory_lib.php';

## ------------------------------------------------------------- reporting

$reports = [];
$state   = [];

function rep( $status, $msg ) {
    global $reports, $json;
    $reports[] = [ 'status' => $status, 'message' => $msg ];
    if ( !$json ) {
        echo "[$status] $msg\n";
    }
}

function has_status( $status ) {
    global $reports;
    return in_array( $status, array_column( $reports, 'status' ), true );
}

## Ends the run: 'status', 'problems' (a --status that reported a FAIL), 'unchanged', 'pending',
## 'changed', 'refused' or 'failed'.
function finish( $result ) {
    global $json, $reports, $state, $action, $apply;
    $codes = [ 'status' => 0, 'problems' => 4, 'unchanged' => 0, 'pending' => 2, 'changed' => 2, 'refused' => 1, 'failed' => 1 ];
    if ( $json ) {
        echo json_encode( [ 'action' => $action, 'apply' => $apply, 'result' => $result,
                            'reports' => $reports, 'state' => $state ],
                          JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
    } else {
        echo "result: $result\n";
    }
    exit( $codes[ $result ] );
}

function refuse( $msg ) {
    rep( 'FAIL', $msg );
    finish( 'refused' );
}

## ------------------------------------------------------------- helpers

## The variables config $text defines when it is $file, read from a private temporary copy with
## __DIR__ and __FILE__ standing for $file's, so nothing is written beside a live config.
function text_vars( $file, $text, &$why = null ) {
    $copy = '';
    foreach ( token_get_all( $text ) as $token ) {
        $id    = is_array( $token ) ? $token[ 0 ] : null;
        $copy .= $id === T_DIR ? var_export( dirname( $file ), true )
               : ( $id === T_FILE ? var_export( $file, true ) : ( is_array( $token ) ? $token[ 1 ] : $token ) );
    }
    $tmp = tempnam( sys_get_temp_dir(), 'uslims_runtime_advisory-' );
    if ( $tmp === false || file_put_contents( $tmp, $copy ) === false ) {
        $why = 'no private temporary copy could be written';
        return null;
    }
    $vars = config_vars( $tmp, $why );
    @unlink( $tmp );
    return $vars;
}

## global_config.php's $text with the switch set to $on, checked to read that way and to leave every
## other setting as $vars_now has it, or null with $why. Edits the last top-level assignment, and adds
## a final one when that one doesn't decide the value.
function switch_candidate( $file, $text, $on, array $vars_now, &$how = null, &$why = null ) {
    $again    = text_vars( $file, $text );
    $unstable = $again === null ? [] : ra_unstable_names( $vars_now, $again );
    $why      = '';
    foreach ( [ false, true ] as $append ) {
        $new = ra_switch_text( $text, $on, $append, $how, $problem );
        if ( $new === null ) {
            $why = $problem;
            return null;
        }
        $vars = text_vars( $file, $new, $problem );
        if ( $vars === null ) {
            $why = "the edited file could not be read: " . trim( $problem );
            continue;
        }
        $differ = ra_other_differences( $vars_now, $vars, $unstable );
        if ( $differ ) {
            $why = "the edit would also change " . implode( ', ', $differ );
            continue;
        }
        if ( ra_switch_on( $vars ) === $on ) {
            return $new;
        }
        $why = "a later statement still sets the switch " . ( $on ? 'off' : 'on' );
    }
    return null;
}

## Replace config $real with $new by a rename, keeping its owner, group, mode and SELinux label, only
## while it still holds $expected, then read it back. false with $why when it was not replaced, or when
## it does not read back with the switch $want_on (it is then replaced already: the caller restores).
function publish_config( $real, $expected, $new, $want_on, &$why = null, &$written = null ) {
    $written = false;
    $dir = dirname( $real );
    clearstatcache( true, $real );
    $st  = stat( $real );
    $tmp = @tempnam( $dir, '.uslims_runtime_advisory-' );
    if ( $tmp === false || realpath( dirname( $tmp ) ) !== $dir ) {
        if ( $tmp !== false ) {
            @unlink( $tmp );
        }
        $why = "no temporary file could be made in $dir";
        return false;
    }
    chmod( $tmp, 0600 );
    if ( file_put_contents( $tmp, $new ) !== strlen( $new ) ) {
        @unlink( $tmp );
        $why = "could not write $tmp";
        return false;
    }
    if ( !chown( $tmp, $st[ 'uid' ] ) || !chgrp( $tmp, $st[ 'gid' ] ) || !chmod( $tmp, $st[ 'mode' ] & 07777 ) ) {
        @unlink( $tmp );
        $why = "could not give the new file $real's owner, group and mode";
        return false;
    }
    if ( is_executable( '/usr/sbin/selinuxenabled' ) && capture( '/usr/sbin/selinuxenabled' )[ 2 ] === 0 ) {
        list( , $err, $rc ) = capture( 'chcon --reference=' . escapeshellarg( $real ) . ' ' . escapeshellarg( $tmp ) );
        if ( $rc !== 0 ) {
            @unlink( $tmp );
            $why = "could not give the new file $real's SELinux label: $err";
            return false;
        }
    }
    if ( @file_get_contents( $real ) !== $expected ) {
        @unlink( $tmp );
        $why = "$real changed while this ran; nothing was written to it. Rerun";
        return false;
    }
    if ( !rename( $tmp, $real ) ) {
        @unlink( $tmp );
        $why = "could not rename the new file onto $real";
        return false;
    }
    $written = true;
    $vars = config_vars( $real, $read_why );
    if ( $vars === null ) {
        $why = "$real could not be read back: " . trim( $read_why );
        return false;
    }
    if ( ra_switch_on( $vars ) !== $want_on ) {
        $why = "$real reads back with the switch " . ( $want_on ? 'off' : 'on' );
        return false;
    }
    return true;
}

## Install $bytes as $dest by a rename, owned by $uid:$gid, mode 0640, checked against $pin. '' or why not.
function install_model( $bytes, $dest, $uid, $gid, $pin ) {
    $dir = dirname( $dest );
    $tmp = @tempnam( $dir, '.uslims_runtime_advisory-' );
    if ( $tmp === false || realpath( dirname( $tmp ) ) !== realpath( $dir ) ) {
        if ( $tmp !== false ) {
            @unlink( $tmp );
        }
        return "no temporary file could be made in $dir";
    }
    chmod( $tmp, 0600 );
    if ( file_put_contents( $tmp, $bytes ) !== strlen( $bytes ) || hash_file( 'sha256', $tmp ) !== $pin ) {
        @unlink( $tmp );
        return "could not write $tmp";
    }
    if ( !chown( $tmp, $uid ) || !chgrp( $tmp, $gid ) || !chmod( $tmp, 0640 ) || !rename( $tmp, $dest ) ) {
        @unlink( $tmp );
        return "could not install $dest";
    }
    return '';
}

## A model loaded from bytes with common's loader, or null.
function model_from_bytes( $bytes ) {
    $tmp = tempnam( sys_get_temp_dir(), 'uslims_runtime_advisory-' );
    if ( $tmp === false || file_put_contents( $tmp, $bytes ) === false ) {
        return null;
    }
    try {
        $model = runtime_model::load( $tmp );
    } catch ( Throwable $e ) {
        $model = null;
    }
    @unlink( $tmp );
    return $model;
}

## The gfac connection listen-config.php names, or null with $why. $db is set to its database.
function gfac_link( $listen, &$db = null, &$why = null ) {
    $cfg = is_file( $listen ) ? config_vars( $listen, $read_why ) : null;
    if ( $cfg === null ) {
        $why = is_file( $listen ) ? "$listen could not be read: " . trim( $read_why ) : "$listen does not exist";
        return null;
    }
    $db   = $cfg[ 'gDB' ] ?? 'gfac';
    if ( !ra_sql_name( $db ) ) {
        $why = "$listen names the job-tracking database '$db', which is not a plain database name";
        return null;
    }
    $link = @mysqli_connect( $cfg[ 'dbhost' ] ?? 'localhost', $cfg[ 'guser' ] ?? 'gfac', $cfg[ 'gpasswd' ] ?? '', $db );
    if ( !$link ) {
        $why = "cannot connect to the $db database: " . mysqli_connect_error();
        return null;
    }
    $why = '';
    return $link;
}

## query_rows() with $values bound to the statement's ? placeholders, as strings; null with $error.
function bound_rows( $link, $sql, array $values, &$error = null ) {
    $stmt = mysqli_prepare( $link, $sql );
    if ( !$stmt || !mysqli_stmt_bind_param( $stmt, str_repeat( 's', count( $values ) ), ...$values )
         || !mysqli_stmt_execute( $stmt ) || !( $result = mysqli_stmt_get_result( $stmt ) ) ) {
        $error = $stmt ? mysqli_stmt_error( $stmt ) : mysqli_error( $link );
        return null;
    }
    return mysqli_fetch_all( $result );
}

## The gfac database listen-config.php names, refused when the file can't be read or the name isn't plain.
function gfac_db_name( $listen ) {
    $cfg = is_file( $listen ) ? config_vars( $listen, $why ) : null;
    if ( $cfg === null ) {
        refuse( is_file( $listen ) ? "$listen could not be read: " . trim( $why ) : "$listen does not exist" );
    }
    $gdb = $cfg[ 'gDB' ] ?? 'gfac';
    if ( !ra_sql_name( $gdb ) ) {
        refuse( "$listen names the job-tracking database '$gdb', which is not a plain database name" );
    }
    return $gdb;
}

function query_rows( $link, $sql ) {
    $result = mysqli_query( $link, $sql );
    if ( !$result ) {
        return null;
    }
    $rows = [];
    while ( $row = mysqli_fetch_row( $result ) ) {
        $rows[] = $row;
    }
    return $rows;
}

## gfac.runtime_prediction as the gfac account sees it: [ 'exists', 'columns', 'insert', 'select' ],
## or null with $why when it can't be asked.
function table_facts( $link, $db, &$why = null ) {
    $tables = query_rows( $link, "SHOW TABLES LIKE 'runtime_prediction'" );
    if ( $tables === null ) {
        $why = mysqli_error( $link );
        return null;
    }
    $columns = [];
    if ( $tables ) {
        $rows = query_rows( $link, "SHOW COLUMNS FROM runtime_prediction" );
        if ( $rows === null ) {
            $why = mysqli_error( $link );
            return null;
        }
        $columns = array_column( $rows, 0 );
    }
    $grants = array_column( query_rows( $link, 'SHOW GRANTS' ) ?: [], 0 );
    return [ 'exists' => (bool) $tables, 'columns' => $columns,
             'insert' => ra_grants_allow( $grants, 'INSERT', $db ), 'select' => ra_grants_allow( $grants, 'SELECT', $db ) ];
}

## The MariaDB root login of dbutils' db_config.php ($dbhost, $user, $passwd), or null with $why.
function root_link( $db_config, &$why = null ) {
    $cfg = is_file( $db_config ) ? config_vars( $db_config, $read_why ) : null;
    if ( $cfg === null ) {
        $why = is_file( $db_config ) ? "$db_config could not be read: " . trim( $read_why ) : "$db_config does not exist";
        return null;
    }
    $link = @mysqli_connect( $cfg[ 'dbhost' ] ?? 'localhost', $cfg[ 'user' ] ?? 'root', $cfg[ 'passwd' ] ?? '' );
    if ( !$link ) {
        $why = "cannot log in with $db_config: " . mysqli_connect_error();
        return null;
    }
    return $link;
}

## The one statement of a common SQL file, its '--' comment lines (the teardown DROP among them) left out.
function sql_statement( $file ) {
    $lines = explode( "\n", (string) @file_get_contents( $file ) );
    return trim( implode( "\n", array_filter( $lines, function ( $line ) { return !preg_match( '/^\s*--/', $line ); } ) ) );
}

## The columns common's migration file adds.
function migration_columns( $file ) {
    preg_match_all( '/ADD\s+COLUMN\s+IF\s+NOT\s+EXISTS\s+`?(\w+)`?/i', (string) @file_get_contents( $file ), $m );
    return $m[ 1 ];
}

function report_coverage( array $rows ) {
    global $state;
    $state[ 'coverage' ] = [];
    foreach ( $rows as $row ) {
        list( $alias, $identity, $source, $code, $families ) = $row;
        $state[ 'coverage' ][] = [ 'entry' => $alias, 'identity' => $identity, 'source' => $source,
                                   'code' => $code, 'families' => $families ];
        $scored = implode( ', ', array_map( function ( $f ) use ( $families ) { return "$f {$families[$f]}"; },
                                            array_keys( $families ) ) );
        if ( $code === null ) {
            rep( 'note', "$alias is scored as '$identity', which has no cluster code: its jobs record unsupported."
                         . " If it runs on hardware the models know, set prediction_cluster_name"
                         . " (uslims_clusters.php --edit $alias --set prediction_cluster_name=<identity>)" );
        } elseif ( in_array( 'no', $families, true ) || in_array( 'no model', $families, true ) ) {
            rep( 'note', "$alias is scored as '$identity' (code " . (int) $code . ", $source): $scored;"
                         . " the others record unsupported" );
        } else {
            rep( 'ok', "$alias is scored as '$identity' (code " . (int) $code . ", $source): $scored" );
        }
    }
}

## Make $dir for an export (new, or empty and safe), outside the web root $www, 0700, owned by $owner.
## '' or why not.
function export_dir_problem( $dir, $www, array $owners, $owner ) {
    if ( file_exists( $dir ) || is_link( $dir ) ) {
        $problem = ra_staging_problem( $dir, $www, $owners );
        if ( $problem !== '' ) {
            return $problem;
        }
        if ( count( scandir( $dir ) ) > 2 ) {
            return "$dir is not empty";
        }
    } else {
        $parent = realpath( dirname( $dir ) );
        $wreal  = realpath( $www );
        if ( $parent === false ) {
            return dirname( $dir ) . " does not exist";
        }
        if ( $wreal !== false && strpos( $parent . '/', rtrim( $wreal, '/' ) . '/' ) === 0 ) {
            return "$dir is inside the web root $www";
        }
        if ( !@mkdir( $dir, 0700 ) ) {
            return "could not make $dir";
        }
    }
    chmod( $dir, 0700 );
    @chown( $dir, $owner );
    return '';
}

## Writes $text to $fh, true only when all of it was written.
function write_all( $fh, $text ) {
    return @fwrite( $fh, $text ) === strlen( $text );
}

## The data rows of the TSV file $file as it is on disk (its lines, less the header), or -1.
function tsv_rows_on_disk( $file ) {
    $fh = @fopen( $file, 'r' );
    if ( $fh === false ) {
        return -1;
    }
    $lines = 0;
    while ( !feof( $fh ) ) {
        $chunk = fread( $fh, 1 << 20 );
        if ( $chunk === false ) {
            fclose( $fh );
            return -1;
        }
        $lines += substr_count( $chunk, "\n" );
    }
    fclose( $fh );
    return $lines - 1;
}

## Writes records.tsv, outcomes.tsv and manifest.json into $dir from $db.$table and the instances'
## outcomes with root's $root login, owned by $owner. With $labels (instance name => label) each
## instance is named by its label. Each file is read back from disk and must hold every row written.
## The manifest, or null with $why.
function export_pilot( $root, $db, $dir, $since, $owner, array $about, &$why = null, $table = 'runtime_prediction', $labels = null ) {
    if ( !ra_sql_name( $db ) || !ra_sql_name( $table ) ) {
        $why = "$db.$table is not a plain database and table name";
        return null;
    }
    $name_of = function ( $us3_db ) use ( $labels ) {
        return $labels === null ? $us3_db : ( $labels[ $us3_db ] ?? null );
    };
    $files = [ 'records' => "$dir/records.tsv", 'outcomes' => "$dir/outcomes.tsv" ];
    $out   = fopen( $files[ 'records' ], 'x' );
    if ( $out === false ) {
        $why = "could not write {$files['records']}";
        return null;
    }
    chmod( $files[ 'records' ], 0600 );
    $where  = $since === null ? '' : ' WHERE decided_at >= ?';
    $stmt   = mysqli_prepare( $root, "SELECT * FROM `$db`.`$table`$where ORDER BY id" ); // NOSONAR names checked by ra_sql_name
    $result = $stmt && ( $since === null || mysqli_stmt_bind_param( $stmt, 's', $since ) ) && mysqli_stmt_execute( $stmt )
              ? mysqli_stmt_get_result( $stmt ) : false;
    if ( !$result ) {
        fclose( $out );
        $why = "could not read $db.runtime_prediction: " . ( $stmt ? mysqli_stmt_error( $stmt ) : mysqli_error( $root ) );
        return null;
    }
    $ok        = write_all( $out, ra_tsv_line( array_column( mysqli_fetch_fields( $result ), 'name' ) ) );
    $records   = 0;
    $keys      = [];
    $by_status = [];
    while ( $ok && ( $row = mysqli_fetch_assoc( $result ) ) ) {
        $keys[ $row[ 'us3_db' ] ][ (int) $row[ 'request_id' ] ] = true;
        $row[ 'us3_db' ] = $name_of( $row[ 'us3_db' ] );
        if ( $row[ 'us3_db' ] === null ) {
            mysqli_free_result( $result );
            fclose( $out );
            $why = "a record of an instance with no label appeared while exporting; run the export again";
            return null;
        }
        $ok = write_all( $out, ra_tsv_line( array_values( $row ) ) );
        $records++;
        $by_status[ $row[ 'status' ] ] = ( $by_status[ $row[ 'status' ] ] ?? 0 ) + 1;
    }
    mysqli_free_result( $result );
    $ok = fclose( $out ) && $ok;
    if ( !$ok || tsv_rows_on_disk( $files[ 'records' ] ) !== $records ) {
        $why = "{$files['records']} was not written in full (is the file system full?)";
        return null;
    }

    $out = fopen( $files[ 'outcomes' ], 'x' );
    if ( $out === false ) {
        $why = "could not write {$files['outcomes']}";
        return null;
    }
    chmod( $files[ 'outcomes' ], 0600 );
    $ok = write_all( $out, ra_tsv_line( array_keys( ra_outcome_row( '', 0, null, null, [] ) ) ) );
    $outcomes = 0;
    $missing_dbs = [];
    $no_request  = 0;
    ksort( $keys );
    foreach ( $keys as $us3_db => $ids ) {
        $exists = ra_sql_name( $us3_db ) ? bound_rows( $root, "SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?", [ $us3_db ], $error ) : [];
        if ( $exists === null ) {
            fclose( $out );
            $why = "could not look for the instance database " . $name_of( $us3_db ) . ": $error";
            return null;
        }
        if ( !$exists ) {
            $missing_dbs[] = $name_of( $us3_db );
            continue;
        }
        $ids = array_keys( $ids );
        sort( $ids );
        foreach ( array_chunk( $ids, 500 ) as $chunk ) {
            $sql  = "SELECT r.HPCAnalysisRequestID AS request_id, r.method, UNIX_TIMESTAMP(r.submitTime) AS submit_epoch,"
              . " s.HPCAnalysisResultID AS result_id, s.CPUTime, s.CPUCount, s.queueStatus,"
              . " IFNULL(s.lastMessage, '') LIKE '%FAILED%' AS failed,"
              . " UNIX_TIMESTAMP(s.startTime) AS start_epoch, UNIX_TIMESTAMP(s.endTime) AS end_epoch"
              . " FROM `$us3_db`.HPCAnalysisRequest r"
              . " LEFT JOIN `$us3_db`.HPCAnalysisResult s ON s.HPCAnalysisRequestID = r.HPCAnalysisRequestID"
              . " WHERE r.HPCAnalysisRequestID IN (" . implode( ',', $chunk ) . ")"
              . " ORDER BY r.HPCAnalysisRequestID, s.HPCAnalysisResultID";
            $rows = mysqli_query( $root, $sql ); // NOSONAR names checked by ra_sql_name and the ids are ints
            if ( !$rows ) {
                fclose( $out );
                $why = "could not read the outcomes in " . $name_of( $us3_db ) . ": " . mysqli_error( $root );
                return null;
            }
            $requests = [];
            while ( $r = mysqli_fetch_assoc( $rows ) ) {
                $id = (int) $r[ 'request_id' ];
                $requests[ $id ] = $requests[ $id ] ?? [ 'method' => $r[ 'method' ], 'submit_epoch' => $r[ 'submit_epoch' ], 'results' => [] ];
                if ( $r[ 'result_id' ] !== null ) {
                    $requests[ $id ][ 'results' ][] = [ 'CPUTime' => $r[ 'CPUTime' ], 'CPUCount' => $r[ 'CPUCount' ],
                        'queueStatus' => $r[ 'queueStatus' ], 'failed' => (bool) $r[ 'failed' ],
                        'start_epoch' => $r[ 'start_epoch' ], 'end_epoch' => $r[ 'end_epoch' ] ];
                }
            }
            mysqli_free_result( $rows );
            $no_request += count( $chunk ) - count( $requests );
            foreach ( $requests as $id => $q ) {
                $ok = $ok && write_all( $out, ra_tsv_line( array_values( ra_outcome_row( $name_of( $us3_db ), $id, $q[ 'method' ], $q[ 'submit_epoch' ], $q[ 'results' ] ) ) ) );
                $outcomes++;
            }
        }
    }
    $ok = fclose( $out ) && $ok;
    if ( !$ok || tsv_rows_on_disk( $files[ 'outcomes' ] ) !== $outcomes ) {
        $why = "{$files['outcomes']} was not written in full (is the file system full?)";
        return null;
    }

    $zone = query_rows( $root, "SELECT @@system_time_zone, @@time_zone" );
    $found = array_values( array_diff( array_map( $name_of, array_keys( $keys ) ), $missing_dbs ) );
    $manifest = $about + [
        'exported_at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
        'since_utc'         => $since,
        'instances'         => $labels === null ? 'database names' : 'labels; the key is on the host in /var/lib/uslims_runtime_advisory/instance-labels.tsv',
        'records'           => [ 'file' => 'records.tsv', 'rows' => $records, 'by_status' => $by_status,
                                 'sha256' => hash_file( 'sha256', $files[ 'records' ] ) ],
        'outcomes'          => [ 'file' => 'outcomes.tsv', 'rows' => $outcomes,
                                 'sha256' => hash_file( 'sha256', $files[ 'outcomes' ] ),
                                 'databases' => $found,
                                 'databases_not_found' => $missing_dbs, 'requests_not_found' => $no_request,
                                 'epochs' => 'UNIX_TIMESTAMP() of the stored times, read in the server time zone '
                                             . ( $zone ? implode( ' / ', $zone[ 0 ] ) : 'unknown' ) ],
        'decided_at'        => 'UTC',
    ];
    $text = json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
    if ( file_put_contents( "$dir/manifest.json", $text ) !== strlen( $text ) ) {
        $why = "could not write $dir/manifest.json in full";
        return null;
    }
    chmod( "$dir/manifest.json", 0600 );
    foreach ( [ $files[ 'records' ], $files[ 'outcomes' ], "$dir/manifest.json" ] as $file ) {
        @chown( $file, $owner );
    }
    return $manifest;
}

## What the export's manifest says about this host.
function export_about() {
    global $etc, $state;
    $models = [];
    foreach ( ra_families() as $family ) {
        $path = "$etc/" . ra_file_name( $family );
        $models[ $family ] = is_file( $path ) ? hash_file( 'sha256', $path ) : null;
    }
    return [ 'host' => php_uname( 'n' ), 'tool' => 'uslims_runtime_advisory.php', 'switch_on' => $state[ 'switch' ][ 'on' ],
             'installed_models' => $models ];
}

## Flushes $file to disk.
function fsync_file( $file ) {
    $fh = @fopen( $file, 'r+' );
    $ok = $fh !== false && fflush( $fh ) && ( !function_exists( 'fsync' ) || fsync( $fh ) );
    if ( $fh !== false ) {
        fclose( $fh );
    }
    return $ok;
}

## Makes root's state directory if needed and takes its lock, or refuses.
function open_state( $state_dir ) {
    if ( posix_geteuid() !== 0 ) {
        refuse( "this must run as root, to use $state_dir" );
    }
    if ( !is_dir( $state_dir ) && !is_link( $state_dir ) ) {
        @mkdir( $state_dir, 0755 );
    }
    clearstatcache();
    $sd = is_link( $state_dir ) || !is_dir( $state_dir ) ? null : stat( $state_dir );
    if ( $sd === null || $sd[ 'uid' ] !== 0 || ( $sd[ 'mode' ] & 0022 ) ) {
        refuse( "$state_dir must be a directory of root's that no one else can write; nothing was changed" );
    }
    $lock = @fopen( "$state_dir/lock", 'c' );
    if ( $lock === false || !flock( $lock, LOCK_EX | LOCK_NB ) ) {
        refuse( "another uslims_runtime_advisory.php run holds $state_dir/lock" );
    }
    return $lock;
}

## The export's label for each instance database of $gdb's records, from the key in $state_dir, which
## keeps every label already given; new instances are added to it. Null with $why.
function instance_labels( $root, $gdb, $state_dir, &$why = null ) {
    $file  = "$state_dir/instance-labels.tsv";
    $names = query_rows( $root, "SELECT DISTINCT BINARY us3_db FROM `$gdb`.runtime_prediction" ); // NOSONAR names checked by ra_sql_name
    if ( $names === null ) {
        $why = "could not read the instances of $gdb.runtime_prediction: " . mysqli_error( $root );
        return null;
    }
    $text = file_exists( $file ) ? @file_get_contents( $file ) : '';
    $have = $text === '' ? [] : ( $text === false ? null : ra_labels_parse( $text ) );
    if ( $have === null || ( $text === '' && file_exists( $file ) ) ) {
        $why = "$file can't be read or is not a label key this tool wrote; labels must not change, so restore it from a backup";
        return null;
    }
    $labels = ra_assign_labels( $have, array_column( $names, 0 ) );
    if ( $labels !== $have ) {
        $text = ra_labels_text( $labels );
        $tmp  = "$file.tmp-" . getmypid();
        $mask = umask( 077 );
        $ok   = @file_put_contents( $tmp, $text ) === strlen( $text ) && fsync_file( $tmp );
        umask( $mask );
        if ( !$ok || !rename( $tmp, $file ) ) {
            @unlink( $tmp );
            $why = "could not write $file";
            return null;
        }
    }
    return $labels;
}

## ------------------------------------------------------------- the host

$euid = posix_geteuid();
## Who may own the staged models: root, the account running this, and the account that ran sudo.
$stage_owners = array_values( array_unique( array_merge( [ 0, $euid ],
                    ctype_digit( (string) getenv( 'SUDO_UID' ) ) ? [ (int) getenv( 'SUDO_UID' ) ] : [] ) ) );
if ( $apply && $euid !== 0 ) {
    refuse( "--apply must run as root" );
}
$us3 = posix_getpwnam( 'us3' );
if ( !$us3 ) {
    refuse( "no us3 account on this host" );
}
$etc       = $us3[ 'dir' ] . '/lims/etc';
$listen    = $us3[ 'dir' ] . '/lims/bin/listen-config.php';
## Root's own record of each run: the lock, the history, the backups and the export's instance labels.
## us3 is trusted (it owns this tool's checkout, which root runs); keeping these out of ~us3/lims/etc
## keeps them out of us3's working files, so a mistake there can't change a backup or the history.
$state_dir = '/var/lib/uslims_runtime_advisory';
$history   = "$state_dir/history.log";
$class_dir = "$www/common/class";
$gc_file   = "$www/common/global_config.php";

## The web code runs as the PHP-FPM pool user when there is one, else as the web server account
## (as uslims_upgrade.php decides it).
if ( $web_user === '' ) {
    foreach ( array_merge( glob( '/etc/php-fpm.d/*.conf' ) ?: [], glob( '/etc/php/*/fpm/pool.d/*.conf' ) ?: [] ) as $pool ) {
        if ( preg_match( '/^\s*user\s*=\s*(\S+)/m', (string) @file_get_contents( $pool ), $m ) ) {
            $web_user = $m[ 1 ];
            break;
        }
    }
}
if ( $web_user === '' ) {
    $web_user = posix_getpwnam( 'apache' ) ? 'apache' : 'www-data';
}
$web_entry = posix_getpwnam( $web_user );
if ( !$web_entry ) {
    refuse( "web account '$web_user' not found; use --web-user" );
}
$web_gid   = $web_entry[ 'gid' ];
$web_group = posix_getgrgid( $web_gid )[ 'name' ] ?? (string) $web_gid;

if ( !is_file( $gc_file ) ) {
    refuse( "$gc_file does not exist" );
}
$gc_real = realpath( $gc_file );
$gc_text = (string) file_get_contents( $gc_real );
$gc_vars = config_vars( $gc_real, $why );
if ( $gc_vars === null ) {
    refuse( "$gc_file could not be read: " . trim( $why ) );
}
$on_now    = ra_switch_on( $gc_vars );
$overrides = ra_overriding_files( ra_instance_config_files( $www ) );

$state[ 'switch' ]    = [ 'file' => $gc_real, 'on' => $on_now, 'also_named_in' => $overrides,
                          'last_change' => ra_last_history( $history ), 'last_switch' => ra_last_history( $history, true ) ];
$state[ 'artifact_setting' ] = isset( $gc_vars[ 'global_runtime_advisory_artifact' ] );

$common_problem = ra_common_problem( $class_dir );
if ( $common_problem === '' ) {
    require_once "$class_dir/prediction/runtime_model.php";
    require_once "$class_dir/prediction/runtime_record.php";
    require_once "$class_dir/prediction/runtime_cluster_map.php";
}
$load_family = function ( $path ) {
    return runtime_model::load( $path )->family();
};
$code_of = function ( $identity ) {
    return runtime_cluster_map::code( $identity );
};

## ------------------------------------------------------------- --status

if ( $action === 'status' ) {
    rep( 'note', "the switch is " . ( $on_now ? 'on' : 'off' ) . " in $gc_real" );
    rep( 'note', $state[ 'switch' ][ 'last_switch' ] === null
                 ? "no switch change is recorded in $history; a change made by hand or by an older"
                   . " uslims_upgrade.php --runtime-advisory is not recorded there"
                 : "the switch last changed: " . $state[ 'switch' ][ 'last_switch' ] );
    if ( $state[ 'switch' ][ 'last_change' ] !== null && $state[ 'switch' ][ 'last_change' ] !== $state[ 'switch' ][ 'last_switch' ] ) {
        rep( 'note', "last run recorded: " . $state[ 'switch' ][ 'last_change' ] );
    }
    foreach ( $overrides as $file ) {
        rep( 'FAIL', "$file names an advisory setting, and dbinst loads it after global_config.php, so it can"
                     . " override the switch for its instances" );
    }
    if ( $state[ 'artifact_setting' ] ) {
        rep( 'note', 'global_config.php sets $global_runtime_advisory_artifact, so the advisory reads the files it'
                     . ' names, not the installed ones below' );
    }
    if ( $common_problem !== '' ) {
        rep( 'FAIL', $common_problem );
    }

    $models = [];
    $state[ 'models' ] = [];
    $pins = ra_pins();
    foreach ( ra_families() as $family ) {
        $dest  = "$etc/" . ra_file_name( $family );
        $s     = ra_installed_state( $dest, $family, $us3[ 'uid' ], $web_gid, $sha );
        $model = null;
        if ( $common_problem === '' && $s !== 'absent' && $s !== 'link' ) {
            try {
                $model = runtime_model::load( $dest );
            } catch ( Throwable $e ) {
                $model = null;
            }
        }
        $models[ $family ] = $model !== null && $model->family() === $family ? $model : null;
        $state[ 'models' ][ $family ] = [ 'path' => $dest, 'state' => $s, 'sha256' => $sha, 'frozen' => $sha === $pins[ $family ] ];
        if ( $s === 'absent' ) {
            rep( $on_now ? 'FAIL' : 'note', "$dest is not installed" . ( $on_now ? ": every $family submission records artifact_error" : '' ) );
        } elseif ( $s === 'link' ) {
            rep( 'FAIL', "$dest is a symbolic link" );
        } elseif ( $s === 'differs' ) {
            rep( 'FAIL', "$dest has sha256 $sha, which is not the frozen $family model" );
        } else {
            rep( $s === 'ok' ? 'ok' : 'note', "$dest is the frozen $family model (sha256 $sha)"
                 . ( $s === 'ok' ? '' : ", but not owned us3:$web_group with mode 0640" ) );
        }
    }

    $link = gfac_link( $listen, $db, $why );
    $state[ 'table' ]   = null;
    $state[ 'records' ] = [ 'hours' => $hours, 'by_status' => null ];
    if ( $link === null ) {
        rep( 'note', "the pilot table and records are unknown: $why" );
    } else {
        $facts = table_facts( $link, $db, $why );
        if ( $facts === null ) {
            rep( 'note', "the pilot table is unknown: $why" );
        } else {
            $missing = $facts[ 'exists' ] && $common_problem === '' ? ra_missing_columns( ra_required_columns(), $facts[ 'columns' ] ) : [];
            $state[ 'table' ] = [ 'exists' => $facts[ 'exists' ], 'missing_columns' => $missing,
                                  'insert' => $facts[ 'insert' ], 'select' => $facts[ 'select' ] ];
            if ( !$facts[ 'exists' ] ) {
                rep( $on_now ? 'FAIL' : 'note', "$db.runtime_prediction does not exist" );
            } elseif ( $missing ) {
                rep( $on_now ? 'FAIL' : 'note', "$db.runtime_prediction lacks " . implode( ', ', $missing )
                                               . ", so every record fails" );
            } else {
                rep( 'ok', "$db.runtime_prediction has every column the record writer uses" );
            }
            if ( $facts[ 'exists' ] && !$facts[ 'insert' ] ) {
                rep( $on_now ? 'FAIL' : 'note', "the job-tracking database account may not insert into $db.runtime_prediction" );
            }
            if ( $facts[ 'exists' ] ) {
                $rows = query_rows( $link, "SELECT status, COUNT(*) FROM runtime_prediction"
                                         . " WHERE decided_at >= UTC_TIMESTAMP() - INTERVAL $hours HOUR GROUP BY status ORDER BY status" );
                $last = query_rows( $link, "SELECT MAX(decided_at), COUNT(*) FROM runtime_prediction" );
                if ( $rows === null || $last === null ) {
                    rep( 'note', "the records could not be counted: " . mysqli_error( $link ) );
                } else {
                    $counts = [];
                    foreach ( $rows as $row ) {
                        $counts[ $row[ 0 ] ] = (int) $row[ 1 ];
                    }
                    $state[ 'records' ][ 'by_status' ] = $counts;
                    $state[ 'records' ][ 'total' ]     = (int) $last[ 0 ][ 1 ];
                    $state[ 'records' ][ 'latest' ]    = $last[ 0 ][ 0 ];
                    rep( 'note', "records in the last $hours h (UTC): " . ( $counts
                         ? implode( ', ', array_map( function ( $k ) use ( $counts ) { return "$k {$counts[$k]}"; }, array_keys( $counts ) ) )
                         : 'none' ) . "; " . (int) $last[ 0 ][ 1 ] . " in all, the latest at "
                         . ( $last[ 0 ][ 0 ] ?? 'none' ) . " UTC" );
                }
            }
        }
    }

    if ( $common_problem === '' ) {
        report_coverage( ra_coverage( (array) ( $gc_vars[ 'cluster_details' ] ?? [] ), $code_of,
            function ( $family, $code ) use ( $models ) {
                return $models[ $family ] === null ? null : $models[ $family ]->knows_cluster_code( $code );
            } ) );
    }
    finish( has_status( 'FAIL' ) ? 'problems' : 'status' );
}

## ------------------------------------------------------------- --export

if ( $action === 'export' ) {
    $owner = ctype_digit( (string) getenv( 'SUDO_UID' ) ) ? (int) getenv( 'SUDO_UID' ) : $euid;
    $root  = root_link( $db_config, $why );
    if ( $root === null ) {
        refuse( "the records can't be read: $why (--db-config names MariaDB root's login)" );
    }
    $gdb = gfac_db_name( $listen );
    if ( !query_rows( $root, "SHOW TABLES IN `$gdb` LIKE 'runtime_prediction'" ) ) { // NOSONAR names checked by ra_sql_name
        refuse( "$gdb.runtime_prediction does not exist: there is nothing to export" );
    }
    $problem = export_dir_problem( $export_dir, $www, $stage_owners, $owner );
    if ( $problem !== '' ) {
        refuse( $problem );
    }
    $lock   = open_state( $state_dir );
    $labels = $names ? null : instance_labels( $root, $gdb, $state_dir, $why );
    if ( !$names && $labels === null ) {
        refuse( $why );
    }
    $manifest = export_pilot( $root, $gdb, $export_dir, $since, $owner, export_about(), $why, 'runtime_prediction', $labels );
    if ( $manifest === null ) {
        refuse( "$why; the files written so far are in $export_dir" );
    }
    $state[ 'export' ] = $manifest + [ 'dir' => $export_dir ];
    rep( 'done', "$export_dir/records.tsv: {$manifest['records']['rows']} records" . ( $since === null ? '' : " decided at or after $since UTC" ) );
    rep( 'done', "$export_dir/outcomes.tsv: {$manifest['outcomes']['rows']} requests"
                 . ( $manifest[ 'outcomes' ][ 'requests_not_found' ] ? ", {$manifest['outcomes']['requests_not_found']} not found" : '' )
                 . ( $manifest[ 'outcomes' ][ 'databases_not_found' ] ? "; no database " . implode( ', ', $manifest[ 'outcomes' ][ 'databases_not_found' ] ) : '' ) );
    rep( 'note', "$export_dir/manifest.json has each file's sha256 and the installed models'; the files are 0600, keep them private" );
    rep( 'note', $names ? "instances are named by their database names (--names)"
                        : "instances are named by labels; the key is $state_dir/instance-labels.tsv, which stays on this host" );
    finish( 'unchanged' );
}

## ------------------------------------------------------------- --remove

if ( $action === 'remove' ) {
    foreach ( $overrides as $file ) {
        rep( 'note', "$file also names an advisory setting and is loaded after global_config.php;"
                     . " remove it there too" );
    }
    $new = null;
    if ( $on_now ) {
        $new = switch_candidate( $gc_real, $gc_text, false, $gc_vars, $how, $why );
        if ( $new === null ) {
            refuse( "$gc_real can't be changed to turn the advisory off: $why; set \$global_runtime_advisory_enabled = false by hand" );
        }
        rep( 'todo', "turn the runtime advisory off in $gc_real ($how \$global_runtime_advisory_enabled = false)" );
    } else {
        rep( 'ok', "the runtime advisory is off in $gc_real" );
    }
    $removals = [];
    foreach ( ra_families() as $family ) {
        $path = "$etc/" . ra_file_name( $family );
        if ( is_link( $path ) || file_exists( $path ) ) {
            if ( !is_link( $path ) && !is_file( $path ) ) {
                refuse( "$path is not a file; remove it by hand" );
            }
            $removals[ $family ] = $path;
            rep( 'todo', "remove $path (a copy is kept in the backup directory)" );
        }
    }
    $drop = false;
    $root = null;
    $gdb  = gfac_db_name( $listen );
    if ( $drop_table ) {
        if ( $overrides ) {
            refuse( "an instance cluster_config.php names an advisory setting, so its instances may still record;"
                    . " remove the setting there before --drop-table" );
        }
        $root = root_link( $db_config, $why );
        if ( $root === null ) {
            refuse( "the table can't be exported and dropped: $why (--db-config names MariaDB root's login)" );
        }
        $there = bound_rows( $root, "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'runtime_prediction'", [ $gdb ] );
        $count = $there ? query_rows( $root, "SELECT COUNT(*) FROM `$gdb`.runtime_prediction" ) : null; // NOSONAR names checked by ra_sql_name
        if ( $there === null || ( $there && $count === null ) ) {
            refuse( "$gdb.runtime_prediction can't be checked: " . mysqli_error( $root ) );
        } elseif ( !$there ) {
            rep( 'ok', "$gdb.runtime_prediction does not exist" );
        } else {
            $drop = true;
            rep( 'todo', "export all {$count[0][0]} records of $gdb.runtime_prediction into the backup directory, then drop the table" );
        }
    } else {
        rep( 'note', "$gdb.runtime_prediction and its records stay; --export dir copies them out, and --remove --drop-table drops"
                     . " the table after exporting every record" );
    }
    $plan = [ 'switch' => $new, 'models' => [], 'table' => null, 'remove' => $removals, 'drop' => $drop ];
}

## ------------------------------------------------------------- --disable

if ( $action === 'disable' ) {
    foreach ( $overrides as $file ) {
        rep( 'note', "$file also names an advisory setting and is loaded after global_config.php;"
                     . " check that it doesn't turn the advisory on for its instances" );
    }
    if ( !$on_now ) {
        rep( 'ok', "the runtime advisory is already off in $gc_real" );
        finish( 'unchanged' );
    }
    $new = switch_candidate( $gc_real, $gc_text, false, $gc_vars, $how, $why );
    if ( $new === null ) {
        refuse( "$gc_real can't be changed to turn the advisory off: $why; set \$global_runtime_advisory_enabled = false by hand" );
    }
    rep( 'todo', "turn the runtime advisory off in $gc_real ($how \$global_runtime_advisory_enabled = false)" );
    $plan = [ 'switch' => $new, 'models' => [], 'table' => null, 'remove' => [], 'drop' => false ];
}

## ------------------------------------------------------------- --enable

if ( $action === 'enable' ) {
    if ( $common_problem !== '' ) {
        refuse( $common_problem );
    }
    if ( $state[ 'artifact_setting' ] ) {
        rep( 'FAIL', 'global_config.php sets $global_runtime_advisory_artifact, so the advisory would not read the'
                     . ' installed models; remove that setting first' );
    }
    foreach ( $overrides as $file ) {
        rep( 'FAIL', "$file names an advisory setting, and dbinst loads it after global_config.php, so it can"
                     . " override the switch for its instances; remove the setting there first" );
    }
    if ( !is_dir( $etc ) ) {
        rep( 'FAIL', "$etc does not exist" );
    }
    ## common reads the models from its ARTIFACT_DIR, not from us3's home.
    if ( preg_match( "/const\\s+ARTIFACT_DIR\\s*=\\s*'([^']+)'/", (string) @file_get_contents( "$class_dir/prediction/runtime_advisory.php" ), $m )
         && realpath( $m[ 1 ] ) !== realpath( $etc ) ) {
        rep( 'FAIL', "common reads the models from {$m[1]}, not $etc, us3's; this tool installs only where both agree" );
    }

    ## The staged models: read once, checked against the frozen sha256 and common's loader.
    $problem = ra_staging_problem( $stage, $www, $stage_owners );
    $staged  = [];
    if ( $problem !== '' ) {
        rep( 'FAIL', "$problem; stage the models in a directory of your own or root's, outside the web root, that only its owner can write" );
    } else {
        foreach ( ra_families() as $family ) {
            $bytes = ra_read_staged( $stage, $family, $stage_owners, $why );
            if ( $bytes === null ) {
                rep( 'FAIL', $why );
                continue;
            }
            $bad = ra_model_problem( $bytes, $family, $load_family );
            if ( $bad !== '' ) {
                rep( 'FAIL', "$stage/" . ra_file_name( $family ) . ": $bad" );
                continue;
            }
            $staged[ $family ] = $bytes;
            rep( 'ok', "$stage/" . ra_file_name( $family ) . " is the frozen $family model" );
        }
    }

    ## The installed models: only a missing or identical file is installed over while the switch is on.
    $model_plan = [];
    $state[ 'models' ] = [];
    foreach ( ra_families() as $family ) {
        $dest = "$etc/" . ra_file_name( $family );
        $s    = ra_installed_state( $dest, $family, $us3[ 'uid' ], $web_gid, $sha );
        $state[ 'models' ][ $family ] = [ 'path' => $dest, 'state' => $s, 'sha256' => $sha ];
        if ( $s === 'ok' ) {
            rep( 'ok', "$dest is installed" );
        } elseif ( $s === 'link' ) {
            rep( 'FAIL', "$dest is a symbolic link; remove it by hand" );
        } elseif ( $s === 'differs' && $on_now ) {
            rep( 'FAIL', "$dest has sha256 $sha, not the frozen model's, and the advisory is on;"
                         . " run --disable --apply first, so it is never replaced while in use" );
        } elseif ( isset( $staged[ $family ] ) ) {
            $what = [ 'absent' => 'install', 'perms' => "rewrite with owner us3:$web_group and mode 0640", 'differs' => 'replace' ][ $s ];
            rep( 'todo', "$what $dest" . ( $s === 'differs' ? " (sha256 $sha)" : '' ) );
            $model_plan[ $family ] = [ 'dest' => $dest, 'state' => $s ];
        }
    }

    ## The pilot table, as the account that writes the records sees it. A missing table or missing
    ## columns are made here, with root's login, from common's own SQL files.
    $table_sql  = "$class_dir/prediction/runtime_pilot_table.sql";
    $alter_sql  = "$class_dir/prediction/runtime_pilot_table_add_prediction_cluster.sql";
    $table_plan = null;
    $link = gfac_link( $listen, $db, $why );
    $facts = $link === null ? null : table_facts( $link, $db, $why );
    if ( $facts === null ) {
        rep( 'FAIL', "the pilot table can't be checked: $why" );
    } else {
        $missing = $facts[ 'exists' ] ? ra_missing_columns( ra_required_columns(), $facts[ 'columns' ] ) : [];
        if ( $facts[ 'exists' ] && !$missing ) {
            rep( 'ok', "$db.runtime_prediction has every column the record writer uses" );
        } elseif ( $missing && array_diff( $missing, migration_columns( $alter_sql ) ) ) {
            rep( 'FAIL', "$db.runtime_prediction lacks " . implode( ', ', $missing ) . ", which $alter_sql does not add;"
                         . " the table is from another release of common" );
        } else {
            $table_plan = $facts[ 'exists' ] ? 'alter' : 'create';
            if ( root_link( $db_config, $root_why ) === null ) {
                rep( 'FAIL', "$db.runtime_prediction " . ( $facts[ 'exists' ] ? 'lacks ' . implode( ', ', $missing ) : 'does not exist' )
                             . ", and it can't be made: $root_why (--db-config names MariaDB root's login)" );
            } else {
                rep( 'todo', $facts[ 'exists' ] ? "add " . implode( ', ', $missing ) . " to $db.runtime_prediction ($alter_sql)"
                                                : "create $db.runtime_prediction ($table_sql)" );
            }
        }
        if ( !$facts[ 'insert' ] ) {
            rep( 'FAIL', "the job-tracking database account may not insert into $db.runtime_prediction" );
        }
    }

    ## The switch.
    $new = null;
    if ( $on_now ) {
        rep( 'ok', "the runtime advisory is already on in $gc_real" );
    } else {
        $new = switch_candidate( $gc_real, $gc_text, true, $gc_vars, $how, $why );
        if ( $new === null ) {
            rep( 'FAIL', "$gc_real can't be changed to turn the advisory on: $why" );
        } else {
            rep( 'todo', "turn the runtime advisory on in $gc_real ($how \$global_runtime_advisory_enabled = true)" );
        }
    }

    if ( count( $staged ) === count( ra_families() ) ) {
        $models = [];
        foreach ( $staged as $family => $bytes ) {
            $models[ $family ] = model_from_bytes( $bytes );
        }
        report_coverage( ra_coverage( (array) ( $gc_vars[ 'cluster_details' ] ?? [] ), $code_of,
            function ( $family, $code ) use ( $models ) {
                return $models[ $family ] === null ? null : $models[ $family ]->knows_cluster_code( $code );
            } ) );
    }

    if ( has_status( 'FAIL' ) ) {
        rep( 'note', 'nothing was changed' );
        finish( 'refused' );
    }
    $plan = [ 'switch' => $new, 'models' => $model_plan, 'table' => $table_plan, 'remove' => [], 'drop' => false ];
}

## ------------------------------------------------------------- apply

if ( !$plan[ 'switch' ] && !$plan[ 'models' ] && !$plan[ 'table' ] && !$plan[ 'remove' ] && !$plan[ 'drop' ] ) {
    finish( 'unchanged' );
}
if ( !$apply ) {
    rep( 'note', 'dry run: nothing was changed; add --apply to make the changes above' );
    finish( 'pending' );
}

$lock = open_state( $state_dir );
if ( (string) @file_get_contents( $gc_real ) !== $gc_text ) {
    refuse( "$gc_real changed while this ran; nothing was changed. Rerun" );
}

$backup = "$state_dir/backup-" . gmdate( 'Ymd\THis\Z' ) . '-pid' . getmypid();
if ( !@mkdir( $backup, 0700 ) ) {
    refuse( "could not make $backup; nothing was changed" );
}
$state[ 'backup' ] = $backup;
if ( !copy( $gc_real, "$backup/global_config.php" ) || !chmod( "$backup/global_config.php", 0600 ) ) {
    refuse( "could not back up $gc_real into $backup; nothing was changed" );
}

## What has been changed, newest last, so a failure can put it back.
$undo       = [];
$table_done = null;
$switched   = false;
function put_back( array $undo ) {
    global $gc_real;
    $left = [];
    foreach ( array_reverse( $undo ) as $u ) {
        if ( $u[ 'kind' ] === 'created' ) {
            $ok = @unlink( $u[ 'path' ] );
        } elseif ( $u[ 'kind' ] === 'replaced' ) {
            $tmp = @tempnam( dirname( $u[ 'path' ] ), '.uslims_runtime_advisory-' );
            $ok  = $tmp !== false && copy( $u[ 'copy' ], $tmp ) && chown( $tmp, $u[ 'stat' ][ 'uid' ] )
                   && chgrp( $tmp, $u[ 'stat' ][ 'gid' ] ) && chmod( $tmp, $u[ 'stat' ][ 'mode' ] & 07777 )
                   && rename( $tmp, $u[ 'path' ] );
            if ( !$ok && $tmp !== false ) {
                @unlink( $tmp );
            }
        } else {
            $ok = publish_config( $gc_real, $u[ 'now' ], $u[ 'was' ], $u[ 'was_on' ] );
        }
        if ( !$ok ) {
            $left[] = $u[ 'path' ] . ( isset( $u[ 'copy' ] ) ? " (its original is {$u['copy']})" : '' );
        }
    }
    return $left;
}

function fail_and_put_back( $msg ) {
    global $undo, $backup, $table_done, $db;
    $left = put_back( $undo );
    rep( 'FAIL', $msg );
    rep( $left ? 'FAIL' : 'note', $left ? "could NOT put back: " . implode( ', ', $left ) . "; restore from $backup by hand"
                                         : "the switch and the models this run changed were put back" );
    if ( $table_done !== null ) {
        rep( 'note', "$db.runtime_prediction, which this run {$table_done}, stays; it records nothing while the switch is off" );
    }
    file_put_contents( "$backup/run.log", json_encode( $GLOBALS[ 'reports' ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
    finish( 'failed' );
}

## Turn the switch to what the action wants, or fail and put back.
function apply_switch() {
    global $plan, $action, $gc_real, $gc_text, $on_now, $undo, $backup, $switched;
    if ( $plan[ 'switch' ] === null ) {
        return;
    }
    $want_on = $action === 'enable';
    $ok = publish_config( $gc_real, $gc_text, $plan[ 'switch' ], $want_on, $why, $written );
    if ( $written ) {
        $undo[] = [ 'kind' => 'switch', 'path' => $gc_real, 'now' => $plan[ 'switch' ], 'was' => $gc_text, 'was_on' => $on_now ];
    }
    if ( !$ok ) {
        fail_and_put_back( $why );
    }
    $switched = true;
    rep( 'done', "the runtime advisory is " . ( $want_on ? 'on' : 'off' ) . " in $gc_real (read back in a new process;"
                 . " original in $backup/global_config.php)" );
}

## Off first: nothing is removed while the advisory could use it.
if ( $action !== 'enable' ) {
    apply_switch();
}

## The table first: CREATE TABLE IF NOT EXISTS and ADD COLUMN IF NOT EXISTS change nothing that is
## there, so a later failure leaves only an unused table behind, and is not put back.
if ( $plan[ 'table' ] !== null ) {
    $root = root_link( $db_config, $why );
    $sql  = sql_statement( $plan[ 'table' ] === 'create' ? $table_sql : $alter_sql );
    if ( $root === null || !mysqli_select_db( $root, $db ) || $sql === '' || !mysqli_query( $root, $sql ) ) {
        refuse( "could not " . $plan[ 'table' ] . " $db.runtime_prediction: "
                . ( $root === null ? $why : ( $sql === '' ? 'its SQL file holds no statement' : mysqli_error( $root ) ) )
                . "; nothing else was changed" );
    }
    $facts = table_facts( $link, $db, $why );
    $missing = $facts === null ? [ '(unknown)' ] : ( $facts[ 'exists' ] ? ra_missing_columns( ra_required_columns(), $facts[ 'columns' ] ) : [ '(the table)' ] );
    if ( $missing ) {
        refuse( "$db.runtime_prediction still lacks " . implode( ', ', $missing ) . "; nothing else was changed" );
    }
    $table_done = $plan[ 'table' ] === 'create' ? 'created' : 'completed';
    rep( 'done', "$db.runtime_prediction $table_done" );
}

$pins = ra_pins();
foreach ( $plan[ 'models' ] as $family => $m ) {
    $dest = $m[ 'dest' ];
    if ( $m[ 'state' ] !== 'absent' ) {
        clearstatcache( true, $dest );
        $before = lstat( $dest );
        $copy   = "$backup/" . ra_file_name( $family );
        if ( !copy( $dest, $copy ) || !chmod( $copy, 0600 ) ) {
            fail_and_put_back( "could not back up $dest" );
        }
    }
    $undo[] = $m[ 'state' ] === 'absent' ? [ 'kind' => 'created', 'path' => $dest ]
                                         : [ 'kind' => 'replaced', 'path' => $dest, 'copy' => $copy, 'stat' => $before ];
    $why = install_model( $staged[ $family ], $dest, $us3[ 'uid' ], $web_gid, $pins[ $family ] );
    if ( $why !== '' ) {
        fail_and_put_back( $why );
    }
    rep( 'done', $m[ 'state' ] === 'perms' ? "$dest rewritten with owner us3:$web_group, mode 0640"
                                           : "$dest installed (sha256 {$pins[$family]})" );
}
foreach ( ra_families() as $family ) {
    if ( $action === 'enable' && ra_installed_state( "$etc/" . ra_file_name( $family ), $family, $us3[ 'uid' ], $web_gid ) !== 'ok' ) {
        fail_and_put_back( "$etc/" . ra_file_name( $family ) . " is not the frozen model with owner us3:$web_group and mode 0640 after installing" );
    }
}

if ( $action === 'enable' ) {
    apply_switch();
}

## --remove: the models go, each copied first; then, with --drop-table, every record is exported and
## the table dropped. The drop is last, and is not put back: the export is its copy.
foreach ( $plan[ 'remove' ] as $family => $path ) {
    clearstatcache( true, $path );
    $before = lstat( $path );
    $copy   = "$backup/" . ra_file_name( $family );
    if ( !is_link( $path ) ) {
        if ( !copy( $path, $copy ) || !chmod( $copy, 0600 ) ) {
            fail_and_put_back( "could not back up $path" );
        }
        $undo[] = [ 'kind' => 'replaced', 'path' => $path, 'copy' => $copy, 'stat' => $before ];
    }
    $was_link = is_link( $path );
    if ( !unlink( $path ) ) {
        fail_and_put_back( "could not remove $path" );
    }
    rep( 'done', "$path removed" . ( $was_link ? ' (a symbolic link)' : " (copy in $copy)" ) );
}
$who = ( posix_getpwuid( $euid )[ 'name' ] ?? $euid ) . ( getenv( 'SUDO_USER' ) ? ' (sudo ' . getenv( 'SUDO_USER' ) . ')' : '' );
$shas = [];
foreach ( ra_families() as $family ) {
    $path = "$etc/" . ra_file_name( $family );
    $shas[ $family ] = is_file( $path ) ? hash_file( 'sha256', $path ) : null;
}
$want_on = $action === 'enable';
$line = ra_history_line( time(), str_replace( ' ', '_', $who ), $action, $want_on ? 'on' : 'off', $shas, $switched );
$new_log = !file_exists( $history );
if ( file_put_contents( $history, "$line\n", FILE_APPEND | LOCK_EX ) === false ) {
    rep( 'note', "the change is made, but could not be added to $history" );
} elseif ( $new_log ) {
    chmod( $history, 0600 );
}
$state[ 'switch' ][ 'on' ] = $want_on;

## --drop-table, once the rest is done and logged: the table is renamed aside, so nothing can write
## to it, then exported, counted against the export, and dropped. A failure here leaves the removal
## done and the records in place.
if ( $plan[ 'drop' ] ) {
    $aside = 'runtime_prediction_removed_' . gmdate( 'Ymd_His' );
    $edir  = "$backup/export";
    $why   = '';
    $aside_made = mysqli_query( $root, "RENAME TABLE `$gdb`.runtime_prediction TO `$gdb`.`$aside`" ); // NOSONAR names checked by ra_sql_name
    if ( !$aside_made ) {
        $why = "could not rename $gdb.runtime_prediction aside: " . mysqli_error( $root );
    } elseif ( !@mkdir( $edir, 0700 ) ) {
        $why = "could not make $edir";
    } else {
        $manifest = export_pilot( $root, $gdb, $edir, null, $euid, export_about(), $why, $aside );
        $count    = $manifest === null ? null : query_rows( $root, "SELECT COUNT(*) FROM `$gdb`.`$aside`" ); // NOSONAR names checked by ra_sql_name
        if ( $manifest === null ) {
            $why = "the records could not be exported: $why";
        } elseif ( $count === null || (int) $count[ 0 ][ 0 ] !== $manifest[ 'records' ][ 'rows' ] ) {
            $why = "the export holds {$manifest['records']['rows']} records but the table "
                 . ( $count === null ? "can't be counted" : "holds {$count[0][0]}" );
        } elseif ( hash_file( 'sha256', "$edir/records.tsv" ) !== $manifest[ 'records' ][ 'sha256' ] ) {
            $why = "$edir/records.tsv changed after it was written";
        } elseif ( !mysqli_query( $root, "DROP TABLE `$gdb`.`$aside`" ) ) { // NOSONAR names checked by ra_sql_name
            $why = "could not drop it: " . mysqli_error( $root );
        }
    }
    if ( $why !== '' ) {
        $back = !$aside_made || bound_rows( $root, "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?", [ $gdb, $aside ] )
                && mysqli_query( $root, "RENAME TABLE `$gdb`.`$aside` TO `$gdb`.runtime_prediction" ); // NOSONAR names checked by ra_sql_name
        rep( 'FAIL', "$why; the table was not dropped" . ( $back ? '' : " and is $gdb.$aside" )
                     . ". The switch is off and the models are removed" );
        file_put_contents( "$backup/run.log", "$line\n" . json_encode( $reports, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
        finish( 'failed' );
    }
    rep( 'done', "all {$manifest['records']['rows']} records exported to $edir" );
    rep( 'done', "$gdb.runtime_prediction dropped" );
    file_put_contents( $history, ra_history_line( time(), str_replace( ' ', '_', $who ), 'drop-table', 'off', $shas ) . " table=dropped\n", FILE_APPEND | LOCK_EX );
}
file_put_contents( "$backup/run.log", "$line\n" . json_encode( $reports, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
rep( 'note', "log: $history; backups: $backup" );
finish( 'changed' );
