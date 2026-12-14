<?php

# user defines

$us3lims      = exec( "ls -d ~us3/lims" );
$ll_base_dir  = "$us3lims/etc/joblog";
$us3bin       = "$us3lims/bin";
$getrunbdir   = getcwd() . "/getrun";

if ( !is_file( "$us3bin/listen-config.php" ) ) {
    fwrite( STDERR, "no listen-config.php at $us3bin (is the us3 account present?)\n" );
    exit( -1 );
}

include "$us3bin/listen-config.php";

if ( !isset( $class_dir ) || !strlen( $class_dir ) ) {
    fwrite( STDERR, "$us3bin/listen-config.php does not set \$class_dir; update gridctl and rerun uslims_upgrade.php\n" );
    exit( -1 );
}

require "utility.php";

$global_config_file = global_config_for_class_dir( $class_dir );

if ( !is_file( $global_config_file ) ) {
    fwrite( STDERR, "no global_config.php at $global_config_file (from \$class_dir '$class_dir')\n" );
    exit( -1 );
}

include $global_config_file;


# end user defines

# developer defines
$logging_level = 2;
# end of developer defines

$self = __FILE__;
    
$notes = <<<__EOD
usage: $self {options} {db_config_file}

information about submitted jobs

{db_config_file} defaults to db_config.php next to this script; a copy in
the current directory is not used unless named explicitly. Most other
dbutils scripts still default to the current directory's copy.

--getrun's rsync uses --ignore-missing-args (rsync 3.1.0+, EL7/EL8
default) so asking for both tar locations is harmless. Against an
older remote rsync (EL6-era), rsync fails with "unknown option" and
fetches nothing, but --getrun still reports "results in:" and rc 0.

Options

--help                     : print this information and exit

--db                 name  : select database to report (required for most options)
--reqid              id    : provide information on the specific HPCAnalysisRequestID
--gfacid             id    : provide information on the specific gfacID
--onlygfac                 : just return the gfacid for a request id
--full                     : display all field data (normally truncates multiline outputs to last line)
--queue-messages           : include queue message detail
--monitor                  : monitor the output (requires --gfacid)
--running                  : report on all running jobs (gfac.analysis & active jobmonitor.php)
--busy                     : print "idle" and exit 0, or the work in flight and exit 1 (2 when it cannot be read):
                             unfinished gfac.analysis rows, listed by id with what to do, live jobmonitors and
                             unsettled dispatch requests, as uslims_upgrade.php's idle check counts them
--restart                  : restart jobmonitors if needed (e.g. after a system reboot)
--restart-only       n     : restart n jobmonitors if needed (typically for debugging purposes)
--close-job          id    : close the gfac.analysis row with this id, for a job no monitor can finish: marks its
                             result failed, fails its autoflow stage, removes the row, then tells its submitter, or
                             the site admin. Exits 3 if nobody was told. A job still at the cluster is not cancelled.
                             A completed job is refused, since --restart imports it, unless --reqid 0, which removes
                             only the row and tells nobody. A row with no recorded request lists the requests
                             carrying its number: --reqid records the newest of them when every other one is imported,
                             unless its result is already ended or imported, and --restart's monitor then finishes the job;
                             otherwise nothing is recorded, and --reqid 0 removes only the row. Only the row's own instance
                             is read: --db naming another instance is refused
--check-log                : checks the log (requires --gfacid & exclusive of --monitor)
--getrundir                : print the remote job directory for a request (requires --reqid)
--getrun                   : collect a request's job files from the cluster into $getrunbdir/db/HPCAnalysisRequestID (requires --reqid)
--runinfo                  : display debugging info for a job collected by --getrun (requires --getrun)
--copyrun            queue : collect a request's job files and copy them to another cluster for testing, into its
                             workdir/test/<this host>/db/HPCAnalysisRequestID, this host being listen-config.php's \$host_name
                             (requires --reqid)
--maxrss                   : maximum memory used report for selected database
--get-prior-ids      n     : report n previously completed ids


__EOD;

## Report failed connections and queries as values, not exceptions (PHP 8.1+),
## matching uslims_upgrade.php and gridctl_bootstrap.php. Without this, --restart
## throws uncaught on the first dropped instance database or missing table, and
## no later row in the pass gets its monitor restarted either.
mysqli_report( MYSQLI_REPORT_OFF );

$u_argv = $argv;
array_shift( $u_argv ); # first element is program name

$db             = false;
$reqid          = false;
$gfacid         = false;
$onlygfac       = false;
$anyargs        = false;
$fullrpt        = false;
$qmesgs         = false;
$monitor        = false;
$running        = false;
$busy_check     = false;
$restart        = false;
$restart_only   = false;
$close_job      = false;
$checklog       = false;
$getrundir      = false;
$getrun         = false;
$runinfo        = false;
$copyrun        = false;
$maxrss         = false;
$getpriorids    = 0;

while( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    $anyargs = true;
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
            $db = array_shift( $u_argv );
            break;
        }
        case "--get-prior-ids": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $getpriorids = array_shift( $u_argv );
            break;
        }
        case "--reqid": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $reqid = array_shift( $u_argv );
            ## --getrun/--copyrun put this into a runuser -c shell command below.
            if ( !preg_match( '/^\d+$/', $reqid ) ) {
                error_exit( "ERROR: --reqid must be a positive integer, got '$reqid'" );
            }
            break;
        }
        case "--gfacid": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $gfacid = array_shift( $u_argv );
            break;
        }
        case "--onlygfac": {
            array_shift( $u_argv );
            $onlygfac = true;
            break;
        }
        case "--full": {
            array_shift( $u_argv );
            $fullrpt = true;
            break;
        }
        case "--queue-messages": {
            array_shift( $u_argv );
            $qmesgs = true;
            break;
        }
        case "--monitor": {
            array_shift( $u_argv );
            $monitor = true;
            break;
        }
        case "--running": {
            array_shift( $u_argv );
            $running = true;
            break;
        }
        case "--busy": {
            array_shift( $u_argv );
            $busy_check = true;
            break;
        }
        case "--close-job": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $close_job = array_shift( $u_argv );
            break;
        }
        case "--restart": {
            array_shift( $u_argv );
            $restart = true;
            break;
        }
        case "--restart-only": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $restart_only = array_shift( $u_argv );
            break;
        }
        case "--check-log": {
            array_shift( $u_argv );
            $checklog = true;
            break;
        }
        case "--getrundir": {
            array_shift( $u_argv );
            $getrundir = true;
            break;
        }
        case "--getrun": {
            array_shift( $u_argv );
            $getrun = true;
            break;
        }
        case "--runinfo": {
            array_shift( $u_argv );
            $runinfo = true;
            break;
        }
        case "--copyrun": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "ERROR: option '$arg' requires an argument\n$notes" );
            }
            $copyrun = array_shift( $u_argv );
            break;
        }
        case "--maxrss": {
            array_shift( $u_argv );
            $maxrss = true;
            break;
        }
      default:
        error_exit( "\nUnknown option '$u_argv[0]'\n\n$notes" );
    }        
}

## __DIR__, not a bare relative path: services.php changes into
## this directory before running --restart, but any other caller -- a systemd
## unit, a cron line -- that doesn't cd here first used to fail with "db_config.php
## does not exist" even though the real file is right next to this script.
$config_file = __DIR__ . "/db_config.php";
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
require $use_config_file;

if ( $busy_check ) {
    ## A login that fails is unreadable state (exit 2), as a failed query is.
    $db_handle = @mysqli_connect( $dbhost, $user, $passwd );
    if ( !$db_handle ) {
        echo "gfac.analysis could not be read: could not connect to $dbhost as $user\n";
        exit( 2 );
    }
    $analysis = analysis_row_counts( $db_handle );
    if ( $analysis !== null ) {
        $analysis[ 'rows' ] = (array) analysis_stranded_rows( $db_handle, 'gfac', 20, false );
    }
    $refused = refused_instance_names( $db_handle );
    $refused_error = $refused === null ? [ "the instance databases could not be read: " . mysqli_error( $db_handle ) ] : [];
    list( $busy_lines, $busy_notes ) = jobs_busy_report(
        $analysis,
        active_jobmonitors(),
        array_merge( dispatch_work_in_flight( $db_handle ), $refused_error ),
        count( active_dispatchers() ),
        ## Only before listen-config.php is converted: afterwards such a database is no 4.2.0 instance in flight.
        [ 'early' => gridctl_moved_early( $us3bin ), 'refused' => ( $listen_config_version ?? 0 ) < 2 ? (array) $refused : [],
          'legacy' => ( $listen_config_version ?? 0 ) < 2 ] );
    foreach ( $busy_notes as $note ) {
        echo "note: $note\n";
    }
    echo $busy_lines ? implode( "\n", $busy_lines ) . "\n" : "idle\n";
    exit( !$busy_lines ? 0 : ( preg_grep( '/could not be read/', $busy_lines ) ? 2 : 1 ) );
}

if ( $close_job !== false ) {
    $db_handle = @mysqli_connect( $dbhost, $user, $passwd );
    if ( !$db_handle ) {
        error_exit( "could not connect to $dbhost as $user" );
    }
    set_unattended_attribution( $db_handle );
    $close = jobs_close_row( $db_handle, 'gfac', (int) $close_job, $reqid === false ? null : (int) $reqid, active_jobmonitors(),
        function ( $to, $subject, $body ) {
            return mail( $to, $subject, $body );
        }, (string) ( ( $global_site_admin_email ?? '' ) ?: ( $admin_email ?? '' ) ),
        [ 'early' => gridctl_moved_early( $us3bin ),
          'legacy' => ( $listen_config_version ?? 0 ) < 2, 'db' => (string) $db ] );
    echo implode( "\n", $close[ 1 ] ) . "\n";
    exit( !$close[ 0 ] ? 1 : ( ( $close[ 2 ] ?? true ) ? 0 : 3 ) );
}

if ( !$db && !$running && !$restart && !$restart_only && !$getpriorids ) {
    error_exit( "ERROR: no database specified" );
}

if ( $reqid && $gfacid ) {
    error_exit( "ERROR: only one id option can be specified" );
}

if ( $monitor && !$gfacid ) {
    error_exit( "ERROR: --monitor requires --gfacid" );
}

if ( $checklog && !$gfacid ) {
    error_exit( "ERROR: --checklog requires --gfacid" );
}

if ( $checklog && $monitor ) {
    error_exit( "ERROR: --checklog and --monitor can not both be specified" );
}

if (
    ( $getrundir && $getrun )
    || ( $getrundir && $copyrun )
    || ( $getrun && $copyrun )
    ) {
    error_exit( "ERROR: --getrundir --getrun --copyrun are mutually exclusive" );
}

if ( $getrundir && !$reqid ) {
    error_exit( "ERROR: --getrundir requires --reqid" );
}

if ( $getrun && !$reqid ) {
    error_exit( "ERROR: --getrun requires --reqid" );
}

if ( $copyrun && !$reqid ) {
    error_exit( "ERROR: --copyrun requires --reqid" );
}

if ( $runinfo && !$getrun ) {
    error_exit( "ERROR: --runinfo requires --getrun" );
}

## The running jobmonitors, keyed "db:gfacID" to pid.
##
## Read from "pid args" rather than fixed "ps -efww" columns. The old parse took
## fields $10 and $11, which are the db and gfacID only when the command starts
## at field 8. A monitor launched as "nice -15 php ..." (how local submission
## started them before the Slurm change) shifts them, so the key became
## Every cleanup finalizing marker under the job log tree. Mirrors
## jobmonitor/cleanup.php's cleanup_job_dir(), which is per database and job.
function finalizing_markers() {
    global $ll_base_dir;

    $base = ( isset( $ll_base_dir ) && $ll_base_dir != "" )
            ? $ll_base_dir
            : ( exec( "ls -d ~us3/lims" ) . "/etc/joblog" );

    return glob( "$base/*/*/finalizing" ) ?: [];
}

## Every status-pending marker (jobmonitor/cleanup.php's
## cleanup_status_pending_begin()): results already imported, only the final
## update_autoflow_status() write failed. Distinct from finalizing_markers()
## above -- this is not evidence of a dead worker, so its close-out below
## must not assume FAILED.
function status_pending_markers() {
    global $ll_base_dir;

    $base = ( isset( $ll_base_dir ) && $ll_base_dir != "" )
            ? $ll_base_dir
            : ( exec( "ls -d ~us3/lims" ) . "/etc/joblog" );

    return glob( "$base/*/*/status-pending" ) ?: [];
}

## The real wall-clock time $pid started, or null when it cannot be
## determined. /proc/<pid>'s own ctime (the previous implementation here) is
## when the directory entry was last *looked up*, not when the process
## started, so it is not usable for this at all -- it was found to always
## read as "now" in practice -- not a no-op: "now" is always later than any
## past marker, so the old reused-pid check below concluded "reused" every
## time and closed out every live worker it was supposed to leave alone,
## the opposite of harmless.
## Field 22 of /proc/<pid>/stat is the process's start time in clock ticks
## since boot (the comm field can itself contain spaces/parens, so this
## counts fields from the last ')' rather than splitting on whitespace from
## the start); combined with /proc/stat's btime (boot time, seconds since
## the epoch) that converts to an absolute start time.
## USER_HZ: the unit /proc/<pid>/stat's starttime field is in. Fixed at 100 on
## stock x86_64 Linux (confirmed in the actual test container: `getconf
## CLK_TCK` => 100, and starttime/100 against /proc/uptime matches to within
## the sampling gap between the two reads) -- but read from the system
## instead of just trusting that, in case this ever runs on a target where
## it genuinely differs (ia64, mips, parisc, powerpc, s390 and sparc have
## shipped other defaults). Cached: one shell call total per process, not
## one per pid checked.
function marker_process_clk_tck() {
    static $hz = null;
    if ( $hz === null ) {
        $out = @shell_exec( 'getconf CLK_TCK 2>/dev/null' );
        $hz  = ( $out !== null && ctype_digit( trim( (string) $out ) ) && (int) trim( $out ) > 0 )
             ? (int) trim( $out ) : 100;
    }
    return $hz;
}

function marker_process_start_epoch( $pid ) {
    $stat = @file_get_contents( "/proc/$pid/stat" );
    if ( $stat !== false ) {
        $rest   = substr( $stat, (int) strrpos( $stat, ')' ) + 2 );
        $fields = preg_split( '/\s+/', trim( $rest ) );
        $sys    = @file_get_contents( '/proc/stat' );
        if ( isset( $fields[ 19 ] ) && $sys !== false && preg_match( '/^btime\s+(\d+)/m', $sys, $m ) ) {
            return (int) $m[ 1 ] + (int) ( (float) $fields[ 19 ] / marker_process_clk_tck() );
        }
    }

    ## No procfs (or unreadable): ask ps for elapsed seconds and work back to
    ## an absolute start time.
    $out = @shell_exec( 'ps -o etimes= -p ' . (int) $pid . ' 2>/dev/null' );
    if ( $out !== null && trim( $out ) !== '' ) {
        return time() - (int) trim( $out );
    }

    return null;
}

## Field 3 of /proc/<pid>/stat (right after the pid and the parenthesised
## comm field, which is skipped the same way marker_process_start_epoch()
## does so a comm containing ')' cannot throw this off). 'Z' is a zombie:
## exited but not yet reaped by its parent. Null when procfs is unavailable
## or unreadable, so the caller treats that the same as "cannot tell" the
## way it already does for a missing start time.
function marker_process_state( $pid ) {
    $stat = @file_get_contents( "/proc/$pid/stat" );
    if ( $stat === false ) {
        return null;
    }
    $rest   = substr( $stat, (int) strrpos( $stat, ')' ) + 2 );
    $fields = preg_split( '/\s+/', trim( $rest ) );
    return $fields[ 0 ] ?? null;
}

## Is a finalizing marker's own worker still alive? A marker is only evidence
## of a crash once its process is actually gone; closing out a stage while the
## worker that wrote the marker is still mid-import fails a job that was never
## unhealthy, just slow.
## $marker_started: the marker's own 'started' field (a wall-clock Unix
## timestamp), when known. A process cannot have started after the marker
## that names its pid was written, so a later start time means the pid was
## reused by something else, not that the original worker is still running.
function marker_process_alive( $pid, $marker_started = 0 ) {
    $pid = (int) $pid;
    if ( $pid <= 0 ) {
        return false;
    }

    ## A zombie's pid is still valid as far as posix_kill()/kill(2) are
    ## concerned -- it has exited but not yet been reaped by its parent,
    ## so the kernel still holds the pid. Checked before
    ## posix_kill() below, which would otherwise read it as alive.
    if ( marker_process_state( $pid ) === 'Z' ) {
        return false;
    }

    if ( function_exists( 'posix_kill' ) ) {
        if ( !@posix_kill( $pid, 0 ) ) {
            ## posix_kill() returning false does not mean "no such process":
            ## it also fails with EPERM (errno 1) when the pid exists but
            ## belongs to another account this one cannot signal, which this
            ## script running as a non-root account would otherwise misread
            ## as dead -- the opposite of the "still running" caution this
            ## check exists for.
            $alive = function_exists( 'posix_get_last_error' ) && posix_get_last_error() === 1;
            if ( !$alive ) {
                return false;
            }
        }
    } elseif ( !file_exists( "/proc/$pid" ) ) {
        return false;
    }

    if ( $marker_started > 0 ) {
        $started = marker_process_start_epoch( $pid );
        ## A few seconds of slack: writing the marker and this check are not
        ## simultaneous with the process actually starting. $started === null
        ## means it could not be determined at all (no procfs and no ps):
        ## that is not evidence of a reused pid, so it does not fail this.
        if ( $started !== null && $started > $marker_started + 5 ) {
            return false;
        }
    }

    return true;
}

## How long a marker can sit unresolved (its own row genuinely never comes
## back -- not just a timing race with the worker that is about to finish
## writing it) before --restart calls it out distinctly, instead of
## printing the exact same "leaving it for the next --restart" line forever
## with nothing to tell an operator this one is different.
## A function, not a top-level const: this script's functions are pulled
## out for unit testing by a tokenizer-based extractor (see tests/support/
## dbutils/load-uslims-jobs.php) that does not also pull out const
## declarations.
function orphan_marker_age_seconds() {
    return 86400;
}

function marker_is_orphaned( $marker ) {
    $mtime = @filemtime( $marker );
    return $mtime !== false && ( time() - $mtime ) > orphan_marker_age_seconds();
}

## Closes out one finalizing marker whose worker is confirmed gone (--restart's
## caller already checked marker_process_alive() and the gfac.analysis row).
## $info is the marker's decoded JSON: 'gfacID', 'us3_db', and 'autoflowAnalysisID'
## (0 for a non-autoflow submission). Pulled out of the --restart loop so it can
## be exercised directly instead of only through a live database.
function close_out_finalizing_marker( $db_handle, $marker, array $info ) {
    $gfacid    = $info[ 'gfacID' ];
    ## The marker's own requestID is the HPCAnalysisRequestID (see
    ## cleanup_finalizing_begin() in gridctl's jobmonitor/cleanup.php); every
    ## close-out below matches on it together with gfacID, not gfacID alone,
    ## since gfacID gets reused and a stale marker from an older, unrelated
    ## row must not touch today's row for that gfacID.
    $requestid = (int) ( $info[ 'requestID' ] ?? 0 );

    ## us3_db goes into the queries below unquoted, as a database-name
    ## prefix -- mysqli_real_escape_string()
    ## protects a value placed INSIDE quotes, which an identifier position
    ## never is, so it offered no actual protection here. Validated the
    ## same way every other identifier interpolated into SQL in this
    ## codebase is (is_sql_identifier(), utility.php); report-and-leave-the-
    ## marker, not die, matching this loop's own handling of an unreadable
    ## marker just above its caller.
    if ( !is_sql_identifier( $info[ 'us3_db' ] ) ) {
        echo "marker $marker names an invalid us3_db (" . var_export( $info[ 'us3_db' ], true )
           . "); leaving it for the next --restart\n";
        return;
    }
    $us3_db_esc  = $info[ 'us3_db' ];
    $gfacid_esc  = mysqli_real_escape_string( $db_handle, $gfacid );
    $message     = "Results handling did not finish: the worker stopped after the job"
                  . " record was removed. Check the job log for $gfacid and resubmit if"
                  . " the results are missing.";
    $message_esc = mysqli_real_escape_string( $db_handle, $message );
    $autoflow_id = (int) ( $info[ 'autoflowAnalysisID' ] ?? 0 );

    if ( $autoflow_id > 0 ) {
        ## autoflowAnalysis's key is requestID, but the value held there is the
        ## autoflowAnalysisID -- the marker's own requestID field is the
        ## HPCAnalysisRequestID instead (see common's submit_slurm::update_db()
        ## and gridctl's job_state_machine::update_autoflow_status(), which both
        ## match this same column by autoflowAnalysisID, never by
        ## HPCAnalysisRequestID). Matching on the marker's requestID here either
        ## touched no row or the wrong one. 'CANCELED' and 'ERROR' are also
        ## excluded: a user-initiated cancel, and gridctl's own terminal
        ## error status, are not something this restart-time cleanup should
        ## overwrite as a failure.
        $query = "UPDATE $us3_db_esc.autoflowAnalysis SET status='FAILED', statusMsg='$message_esc'"
               . " WHERE requestID=$autoflow_id AND currentGfacID='$gfacid_esc'"
               . " AND status NOT IN ('FAILED','COMPLETE','CANCELED','ERROR')";
        if ( mysqli_query( $db_handle, $query ) === false ) {
            echo "could not close out autoflowAnalysisID $autoflow_id for $gfacid: "
               . mysqli_error( $db_handle ) . "\n";
            return;
        }
        if ( mysqli_affected_rows( $db_handle ) > 0 ) {
            ## gridctl's own final write (job_state_machine::update_autoflow_status())
            ## updates both autoflowAnalysis and HPCAnalysisResult; this
            ## restart-time close-out does the same, by HPCAnalysisRequestID
            ## AND gfacID together. Best-effort: the autoflowAnalysis row is
            ## already closed either way, so a failure here is logged, not
            ## treated as reason to leave the marker behind.
            if ( $requestid > 0 ) {
                $hpc_query = "UPDATE $us3_db_esc.HPCAnalysisResult SET queueStatus='failed',"
                           . " lastMessage='$message_esc' WHERE HPCAnalysisRequestID=$requestid"
                           . " AND gfacID='$gfacid_esc' AND queueStatus NOT IN ('completed','failed','aborted')";
                if ( mysqli_query( $db_handle, $hpc_query ) === false ) {
                    echo "closed out autoflowAnalysisID $autoflow_id for $gfacid, but could not"
                       . " also close out its HPCAnalysisResult: " . mysqli_error( $db_handle ) . "\n";
                }
            }
            echo "closed out autoflowAnalysisID $autoflow_id for $gfacid, whose results"
               . " handling was interrupted\n";
            @unlink( $marker );
            return;
        }
        ## Nothing changed: either the row is already terminal (nothing left to
        ## fix, safe to drop the marker) or it genuinely isn't there yet (leave
        ## the marker for the next --restart to retry, rather than delete it on
        ## a row we never actually touched).
        $found = db_obj_result( $db_handle,
            "select status from $us3_db_esc.autoflowAnalysis where requestID=$autoflow_id"
          . " and currentGfacID='$gfacid_esc'", false, true );
        if ( $found !== false ) {
            echo "autoflowAnalysisID $autoflow_id for $gfacid is already"
               . " '{$found->status}'; removing its marker\n";
            @unlink( $marker );
        } elseif ( marker_is_orphaned( $marker ) ) {
            echo "no autoflowAnalysis row for autoflowAnalysisID $autoflow_id / $gfacid after more"
               . " than " . (int) ( orphan_marker_age_seconds() / 3600 ) . "h; this marker looks"
               . " orphaned, not merely early -- review it by hand: $marker\n";
        } else {
            echo "no autoflowAnalysis row yet for autoflowAnalysisID $autoflow_id / $gfacid;"
               . " leaving its marker for the next --restart\n";
        }
        return;
    }

    ## Non-autoflow submission (e.g. plain GA/DMGA/2DSA): there is no
    ## autoflowAnalysis row to close. Mark the scientist-visible queue status
    ## instead, matched by HPCAnalysisRequestID AND gfacID together -- the
    ## same two keys job_state_machine's own
    ## update_hpc_analysis_result_status() resolves by -- not gfacID alone,
    ## which an old, unrelated row can share after gfacID gets reused.
    $query = "UPDATE $us3_db_esc.HPCAnalysisResult SET queueStatus='failed', lastMessage='$message_esc'"
           . " WHERE HPCAnalysisRequestID=$requestid AND gfacID='$gfacid_esc'"
           . " AND queueStatus NOT IN ('completed','failed','aborted')";
    if ( mysqli_query( $db_handle, $query ) === false ) {
        echo "could not close out HPCAnalysisResult for $gfacid: " . mysqli_error( $db_handle ) . "\n";
        return;
    }
    echo mysqli_affected_rows( $db_handle ) > 0
       ? "closed out HPCAnalysisResult for $gfacid, whose results handling was interrupted\n"
       : "HPCAnalysisResult for $gfacid already terminal or not found; removing its marker\n";
    @unlink( $marker );
}

## Closes out one status-pending marker (results already imported, only the
## final status write failed -- see jobmonitor/cleanup.php's
## cleanup_status_pending_begin()). Unlike close_out_finalizing_marker() above,
## this never assumes FAILED: 'stage'/'queue_status' are the real, already-
## resolved outcome gridctl decided before the write failed, carried in the
## marker since dbutils has no access to gridctl's status vocabulary maps.
## No marker_process_alive() check -- the marker is evidence of a DB outage at
## write time, not of a dead worker, so liveness is irrelevant here.
function close_out_status_pending_marker( $db_handle, $marker, array $info ) {
    $gfacid      = $info[ 'gfacID' ];
    $requestid   = (int) ( $info[ 'requestID' ] ?? 0 );
    ## us3_db goes into the queries below unquoted, as a database-name
    ## prefix -- see close_out_finalizing_
    ## marker()'s own identical fix for why mysqli_real_escape_string()
    ## offered no real protection in this position.
    if ( !is_sql_identifier( $info[ 'us3_db' ] ) ) {
        echo "marker $marker names an invalid us3_db (" . var_export( $info[ 'us3_db' ], true )
           . "); leaving it for the next --restart\n";
        return;
    }
    $us3_db_esc  = $info[ 'us3_db' ];
    $gfacid_esc  = mysqli_real_escape_string( $db_handle, $gfacid );
    $stage       = $info[ 'stage' ] ?? null;
    $queue_status = $info[ 'queue_status' ] ?? null;
    ## $stage/$queue_status come from the marker file's own recorded
    ## content: the marker is written by this
    ## same codebase, not an external input, but it still has to pass
    ## through the SQL layer like any other value headed into a query --
    ## escaped here rather than trusted as already-safe because of where
    ## it came from.
    $stage_esc        = $stage !== null ? mysqli_real_escape_string( $db_handle, $stage ) : null;
    $queue_status_esc = $queue_status !== null ? mysqli_real_escape_string( $db_handle, $queue_status ) : null;
    $message_esc = mysqli_real_escape_string( $db_handle, (string) ( $info[ 'message' ] ?? '' ) );
    $autoflow_id = (int) ( $info[ 'autoflowAnalysisID' ] ?? 0 );

    if ( $autoflow_id > 0 && $stage !== null ) {
        ## Same keys as close_out_finalizing_marker()'s autoflow branch
        ## (requestID is the HPCAnalysisRequestID, not autoflowAnalysisID --
        ## see that function's own comment). The stage is always terminal, so
        ## it may replace another terminal stage, but like
        ## update_autoflow_status() it never replaces a cancel.
        $query = "UPDATE $us3_db_esc.autoflowAnalysis SET status='$stage_esc', statusMsg='$message_esc'"
               . " WHERE requestID=$autoflow_id AND currentGfacID='$gfacid_esc'"
               . " AND LOWER( COALESCE( status, '' ) ) <> 'canceled'";
        if ( mysqli_query( $db_handle, $query ) === false ) {
            echo "could not close out status-pending autoflowAnalysisID $autoflow_id for $gfacid: "
               . mysqli_error( $db_handle ) . "\n";
            return;
        }
        if ( mysqli_affected_rows( $db_handle ) === 0 ) {
            ## 0 affected is ambiguous: the row may not exist (leave the
            ## marker, something is genuinely wrong), or it may already carry
            ## this exact stage (a prior --restart's write landed but its
            ## marker cleanup did not; nothing left to do, safe to drop it).
            ## Same disambiguation close_out_finalizing_marker() does above.
            $found = db_obj_result( $db_handle,
                "select status from $us3_db_esc.autoflowAnalysis where requestID=$autoflow_id"
              . " and currentGfacID='$gfacid_esc'", false, true );
            if ( $found === false ) {
                if ( marker_is_orphaned( $marker ) ) {
                    echo "no autoflowAnalysis row for autoflowAnalysisID $autoflow_id / $gfacid after"
                       . " more than " . (int) ( orphan_marker_age_seconds() / 3600 ) . "h; this"
                       . " status-pending marker looks orphaned, not merely early -- review it by"
                       . " hand: $marker\n";
                } else {
                    echo "no autoflowAnalysis row for autoflowAnalysisID $autoflow_id / $gfacid;"
                       . " leaving its status-pending marker for the next --restart\n";
                }
                return;
            }
            echo "autoflowAnalysisID $autoflow_id for $gfacid is already '{$found->status}';"
               . " leaving it\n";
        }
    }

    if ( $queue_status !== null && $requestid > 0 ) {
        $hpc_query = "UPDATE $us3_db_esc.HPCAnalysisResult SET queueStatus='$queue_status_esc',"
                   . " lastMessage='$message_esc' WHERE HPCAnalysisRequestID=$requestid"
                   . " AND gfacID='$gfacid_esc'";
        if ( mysqli_query( $db_handle, $hpc_query ) === false ) {
            echo "could not close out status-pending HPCAnalysisResult for $gfacid: "
               . mysqli_error( $db_handle ) . "\n";
            return;
        }
    }

    echo "closed out status-pending write for $gfacid (stage="
       . ( $stage ?? 'n/a' ) . ", queueStatus=" . ( $queue_status ?? 'n/a' ) . ")\n";
    @unlink( $marker );
}

## The monitor command --restart runs for a row, every value quoted; $cluster null for 4.2.0's three-argument monitor.
function jobs_monitor_command( $us3bin, $db, $gfacid, $hpcreqid, $cluster = null ) {
    $args = [ "$us3bin/jobmonitor/jobmonitor.php", $db, $gfacid, $hpcreqid ];
    if ( $cluster !== null ) {
        $args[] = $cluster;
    }
    return "php " . implode( ' ', array_map( 'escapeshellarg', array_map( 'strval', $args ) ) );
}

## The request --restart hands a row's monitor, "unknown" when there is none. This release's monitor
## ($legacy false) gets only the row's own: two clusters can give out one job number. 4.2.0's monitor,
## at README step 3 before gfac.analysis has the column, takes the newest result itself.
function jobs_row_request( $db_handle, array $row, $legacy = false ) {
    if ( array_key_exists( 'HPCAnalysisRequestID', $row ) || !$legacy ) {
        return empty( $row[ 'HPCAnalysisRequestID' ] ) ? "unknown" : $row[ 'HPCAnalysisRequestID' ];
    }
    if ( !jobs_monitor_accepts_instance( (string) $row[ 'us3_db' ] ) ) {
        return "unknown";
    }
    $res = db_obj_result( $db_handle, "select HPCAnalysisRequestID from `{$row['us3_db']}`.HPCAnalysisResult where gfacID='"
        . mysqli_real_escape_string( $db_handle, $row[ 'gfacID' ] ) . "' order by HPCAnalysisResultID desc limit 1", false, true );
    return $res && !empty( $res->{ "HPCAnalysisRequestID" } ) ? $res->{ "HPCAnalysisRequestID" } : "unknown";
}

## Why --restart starts no monitor for a row, or null. A row it queued anyway made jobmonitor.php exit 255,
## which ended the whole pass, so every row after it went without a monitor.
function jobs_restart_skip_reason( array $row, $reqid, $legacy = false ) {
    if ( !jobs_monitor_accepts_instance( (string) $row[ 'us3_db' ] ) ) {
        return "no job monitor takes this instance name; php uslims_jobs.php --busy says what to do";
    }
    if ( $reqid === "unknown" ) {
        return array_key_exists( 'HPCAnalysisRequestID', $row )
            ? "no request recorded; php uslims_jobs.php --close-job {$row['id']} says what to do"
            : ( $legacy ? "orphan row {$row['id']}, no HPCAnalysisResult"
                        : "gfac.analysis has no HPCAnalysisRequestID column; as root run " . gfac_analysis_request_id_alter_command()
                          . ", then php uslims_jobs.php --close-job {$row['id']} says what to do" );
    }
    return null;
}

## Whether $db exists; true when that can't be read, so a refusal errs toward keeping the row.
function jobs_database_exists( $link, $db ) {
    $stmt = mysqli_prepare( $link, "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?" );
    $res = $stmt && mysqli_stmt_bind_param( $stmt, 's', $db ) && mysqli_stmt_execute( $stmt ) ? mysqli_stmt_get_result( $stmt ) : false;
    $row = $res ? mysqli_fetch_row( $res ) : null;
    return !$row || (int) $row[ 0 ] > 0;
}

## Whether jobmonitor.php takes this instance name.
function jobs_monitor_accepts_instance( $inst ) {
    return (bool) preg_match( '/^uslims3_[A-Za-z0-9_]*$/', $inst );
}

## No monitor is sure to import this row's results: an instance name jobmonitor.php refuses, or an Airavata
## job, whose monitor only imports while its service answers.
function jobs_monitor_cannot_import( $inst, $job ) {
    return (bool) preg_match( '/US3-A/i', $job ) || !jobs_monitor_accepts_instance( $inst );
}

## What a row that records no request needs before a monitor takes it, after the upgrade.
function jobs_row_without_request_remedy( $id, $has_column, $reused = false ) {
    if ( $has_column && $reused ) {
        return "More than one request carries row $id's job number, and --reqid records the newest only when every other one is imported, so none is recorded."
             . " Its job's results stay at the cluster, and a listed request left open or completed stays so: tell its submitter yourself.";
    }
    return $has_column
        ? "Row $id records no request, so no monitor takes it until it does: rerun this with --reqid and the request it ran"
          . " (listed below) to record it, then run php uslims_jobs.php --restart as us3; its monitor imports the results if"
          . " the job finished, or ends the request as the cluster reports it."
        : "gfac.analysis has no HPCAnalysisRequestID column, so no monitor takes row $id: as root run "
          . gfac_analysis_request_id_alter_command() . ", then rerun this.";
}

## The result carrying the job number that was created last, as 4.2.0's monitor orders them; null when none.
function jobs_newest_result( array $results ) {
    return array_reduce( $results, function ( $a, $r ) {
        return !$a || (int) $r[ 'HPCAnalysisResultID' ] > (int) $a[ 'HPCAnalysisResultID' ] ? $r : $a;
    } );
}

## --reqid's rule: the newest request carrying the job number, when every other one carrying it is imported; else null.
function jobs_recordable_request( array $results ) {
    $newest = jobs_newest_result( $results );
    if ( !$newest ) {
        return null;
    }
    foreach ( $results as $r ) {
        if ( (int) $r[ 'HPCAnalysisRequestID' ] !== (int) $newest[ 'HPCAnalysisRequestID' ] && empty( $r[ 'imported' ] ) ) {
            return null;
        }
    }
    return (int) $newest[ 'HPCAnalysisRequestID' ];
}

## A reused job number the rule records none of.
function jobs_number_reused( array $results ) {
    return count( array_unique( array_column( $results, 'HPCAnalysisRequestID' ) ) ) > 1 && jobs_recordable_request( $results ) === null;
}

## The requests that carry a job number, as --close-job lists them.
function jobs_request_candidates( array $results ) {
    return array_map( function ( $r ) {
        return "  request {$r['HPCAnalysisRequestID']}, {$r['clusterName']}, submitted {$r['submitTime']}, {$r['queueStatus']}"
             . ( empty( $r[ 'imported' ] ) ? '' : ', imported' );
    }, $results );
}

## --close-job --reqid on a row that records no request: records the operator's request when the rule allows it
## and its result is still open, so --restart's monitor finishes the job.
function jobs_record_row_request( $link, $gdb, array $row, $reqid, array $results, $legacy ) {
    $id   = (int) $row[ 'id' ];
    $inst = (string) $row[ 'us3_db' ];
    $job  = (string) $row[ 'gfacID' ];
    if ( !array_key_exists( 'HPCAnalysisRequestID', $row ) ) {
        return [ false, [ $legacy
            ? "row $id records no request, and 4.2.0's monitor finds it: run php uslims_jobs.php --restart as us3. Nothing was changed"
            : "gfac.analysis has no HPCAnalysisRequestID column, so row $id can't record request $reqid: as root run "
              . gfac_analysis_request_id_alter_command() . ", then rerun this. Nothing was changed" ] ];
    }
    $mine = array_values( array_filter( $results, function ( $r ) use ( $reqid ) {
        return (int) $r[ 'HPCAnalysisRequestID' ] === $reqid;
    } ) );
    if ( !$mine ) {
        return [ false, array_merge( [ "request $reqid in $inst carries no result for job $job, so it is not this row's. Nothing was changed. These do:" ],
                                     jobs_request_candidates( $results ) ) ];
    }
    $result = $mine[ 0 ];
    $other = mysqli_prepare( $link, "SELECT id FROM $gdb.analysis WHERE HPCAnalysisRequestID = ? AND us3_db = ? AND id <> ?" ); // NOSONAR $gdb is validated by the caller
    $taken = $other && mysqli_stmt_bind_param( $other, 'isi', $reqid, $inst, $id ) && mysqli_stmt_execute( $other )
           ? mysqli_stmt_get_result( $other ) : false;
    if ( !$taken ) {
        return [ false, [ "could not read whether another row records request $reqid: " . mysqli_error( $link ) . ". Nothing was changed" ] ];
    }
    if ( ( $owner = mysqli_fetch_row( $taken ) ) ) {
        return [ false, [ "row {$owner[0]} already records request $reqid, so it is not row $id's job. Nothing was changed."
                          . " --reqid 0 removes only row $id, importing nothing and telling nobody" ] ];
    }
    if ( in_array( $result[ 'queueStatus' ], [ 'failed', 'aborted' ], true ) ) {
        return [ false, [ "request $reqid's result for job $job is already {$result['queueStatus']}, so it is not this row's job, or it was"
                          . " ended. Nothing was changed. --reqid 0 removes only the row, telling nobody" ] ];
    }
    $stmt = mysqli_prepare( $link, "SELECT COUNT(*) FROM `$inst`.HPCAnalysisResultData WHERE HPCAnalysisResultID = ?" );
    $res = $stmt && mysqli_stmt_bind_param( $stmt, 'i', $result[ 'HPCAnalysisResultID' ] ) && mysqli_stmt_execute( $stmt )
         ? mysqli_stmt_get_result( $stmt ) : false;
    if ( !$res ) {
        return [ false, [ "could not read whether request $reqid's results are imported: " . mysqli_error( $link ) . ". Nothing was changed" ] ];
    }
    if ( (int) mysqli_fetch_row( $res )[ 0 ] > 0 ) {
        return [ false, [ "request $reqid's results for job $job are already imported, so it is not this row's job. Nothing was changed."
                          . " --reqid 0 removes only the row, telling nobody" ] ];
    }
    $recordable = jobs_recordable_request( $results );
    if ( $recordable !== $reqid ) {
        $newest = (int) jobs_newest_result( $results )[ 'HPCAnalysisRequestID' ];
        $why = $newest !== $reqid ? "request $newest carrying it is newer" : "another request carrying it is not imported";
        return [ false, array_merge( [ "request $reqid is not recorded: --reqid records only the newest request carrying job $job in $inst,"
                                     . " and only when every other one carrying it is imported, and $why. Nothing was changed. --reqid 0 removes only"
                                     . " the row, importing nothing and telling nobody; the job's results stay at the cluster. These carry job $job in $inst:" ],
                                     jobs_request_candidates( $results ) ) ];
    }
    $up = mysqli_prepare( $link, "UPDATE $gdb.analysis SET HPCAnalysisRequestID = ? WHERE id = ? AND COALESCE( HPCAnalysisRequestID, 0 ) = 0" ); // NOSONAR $gdb is validated by the caller
    if ( !$up || !mysqli_stmt_bind_param( $up, 'ii', $reqid, $id ) || !mysqli_stmt_execute( $up ) || mysqli_stmt_affected_rows( $up ) !== 1 ) {
        return [ false, [ "could not record request $reqid on row $id: " . mysqli_error( $link ) ] ];
    }
    return [ true, [ "recorded request $reqid on row $id (job $job in $inst)",
                     "now run php uslims_jobs.php --restart as us3: its monitor imports the results if the job finished at"
                     . " {$row['cluster']}, or ends the request as the cluster reports it" ], true ];
}

## --close-job: closes one gfac.analysis row no monitor can finish, with its submitter told, or else $admin.
## [ closed, lines, told ]; told is false only when a closed job reached nobody.
## $reqid: null when not given; 0 removes only the row. A result is never chosen from a job number alone: a row
## without a recorded request needs the operator to name its own, since the number may have been reused.
## $host: 'early' when gridctl moved before its jobs finished; then only --reqid 0 closes anything.
## $host['db']: the operator's --db; a row of another instance is refused.
function jobs_close_row( $link, $gdb, $id, $reqid, array $monitors, callable $mailer, $admin = '', array $host = [] ) {
    sql_identifier_or_die( $gdb );
    $found = mysqli_query( $link, "SELECT * FROM $gdb.analysis WHERE id = " . (int) $id ); // NOSONAR $gdb is validated above
    $row = $found ? mysqli_fetch_assoc( $found ) : null;
    if ( !$row ) {
        return [ false, [ $found ? "no row $id in $gdb.analysis" : "could not read $gdb.analysis: " . mysqli_error( $link ) ] ];
    }
    $status = strtoupper( (string) $row[ 'status' ] );
    $inst = (string) $row[ 'us3_db' ];
    $job  = (string) $row[ 'gfacID' ];
    if ( ( $host[ 'db' ] ?? '' ) !== '' && $host[ 'db' ] !== $inst ) {
        return [ false, [ "row $id is job $job in $inst, not in --db {$host['db']}, and request ids mean something only within one instance."
                          . " Nothing was changed. Rerun with --db " . escapeshellarg( $inst ) . ", or without --db" ] ];
    }
    $unimportable = jobs_monitor_cannot_import( $inst, $job );
    foreach ( $monitors as $key => $pid ) {
        if ( $key === "$inst:$job" || strpos( $key, "$inst:$job@" ) === 0 ) {
            return [ false, [ $status === 'COMPLETE' && !$unimportable
                ? "jobmonitor $pid is importing job $job in $inst; let it finish, at most 6 hours"
                : "jobmonitor $pid is running for job $job in $inst; let it finish. If it never ends, kill $pid, then rerun this" ] ];
        }
    }
    $delete = function () use ( $link, $gdb, $id ) {
        return mysqli_query( $link, "DELETE FROM $gdb.analysis WHERE id = " . (int) $id ); // NOSONAR $gdb is validated above
    };
    ## Preserve results that may still exist when this release cannot monitor the instance.
    if ( $reqid !== 0 && !jobs_monitor_accepts_instance( $inst ) && jobs_database_exists( $link, $inst ) ) {
        return [ false, [ "job $job in $inst is not closed here: " . refused_instance_job_guidance( $id, !empty( $host[ 'early' ] ) ) ] ];
    }
    if ( $reqid !== 0 && !empty( $host[ 'early' ] ) ) {
        return [ false, [ "job $job in $inst is not closed here. " . gridctl_early_move_recovery() . "."
            . " --reqid 0 removes only the row, importing nothing and telling nobody" ] ];
    }
    if ( $reqid === 0 ) {
        return $delete() ? [ true, [ "removed row $id only; no result changed and nobody was told" ] ]
                         : [ false, [ "could not remove row $id: " . mysqli_error( $link ) ] ];
    }
    if ( !preg_match( '/^[\w-]+$/', $inst ) ) {
        return [ false, [ "row $id names instance '$inst', which is not a database name; rerun with --reqid 0 to remove only the row" ] ];
    }
    $stmt = mysqli_prepare( $link, "SELECT r.HPCAnalysisResultID, r.HPCAnalysisRequestID, r.queueStatus, q.email, q.clusterName, q.submitTime,"
        . " EXISTS (SELECT 1 FROM `$inst`.HPCAnalysisResultData d WHERE d.HPCAnalysisResultID = r.HPCAnalysisResultID) AS imported FROM `$inst`.HPCAnalysisResult r"
        . " JOIN `$inst`.HPCAnalysisRequest q ON q.HPCAnalysisRequestID = r.HPCAnalysisRequestID"
        . " WHERE r.gfacID = ?" );
    $res = $stmt && mysqli_stmt_bind_param( $stmt, 's', $job ) && mysqli_stmt_execute( $stmt ) ? mysqli_stmt_get_result( $stmt ) : false;
    if ( !$res ) {
        $errno = $stmt ? mysqli_stmt_errno( $stmt ) : mysqli_errno( $link );
        $error = $stmt ? mysqli_stmt_error( $stmt ) : mysqli_error( $link );
        ## Unknown database or table: the instance is gone, so there is nobody to tell.
        if ( in_array( $errno, [ 1049, 1146 ], true ) ) {
            return $delete() ? [ true, [ "removed row $id; instance '$inst' no longer exists, so nobody was told" ] ]
                             : [ false, [ "could not remove row $id: " . mysqli_error( $link ) ] ];
        }
        return [ false, [ "could not read $inst's results for job $job: $error."
                          . " Give db_config.php's account SELECT and UPDATE on $inst, then rerun" ] ];
    }
    $results = mysqli_fetch_all( $res, MYSQLI_ASSOC );
    $own = (int) ( $row[ 'HPCAnalysisRequestID' ] ?? 0 );
    $has_column = array_key_exists( 'HPCAnalysisRequestID', $row );
    ## Before the upgrade 4.2.0's monitor finds a row's request itself, only while the column isn't there.
    $legacy = !empty( $host[ 'legacy' ] ) && !$has_column;
    ## A row with no request is never failed: the operator's request is recorded, and the monitor finishes the job.
    if ( !$own && $reqid && !$unimportable ) {
        return jobs_record_row_request( $link, $gdb, $row, (int) $reqid, $results, $legacy );
    }
    $want = $reqid ?: $own;
    ## A result is marked completed before its import, so with its row still here the import has not run.
    foreach ( $unimportable ? [] : $results as $r ) {
        if ( ( !$want || (int) $r[ 'HPCAnalysisRequestID' ] === (int) $want )
             && ( $r[ 'queueStatus' ] === 'completed'
                  || ( $status === 'COMPLETE' && !in_array( $r[ 'queueStatus' ], [ 'failed', 'aborted' ], true ) ) ) ) {
            $lines = [ "job $job in $inst is reported complete or has a result marked completed, so the row is not closed here. "
                       . ( $own || $legacy ? "Run php uslims_jobs.php --restart as us3: its monitor imports them about 10 minutes"
                                             . " after it sees the job complete, at most 6 hours."
                                           : jobs_row_without_request_remedy( $id, $has_column, jobs_number_reused( $results ) ) )
                       . " --reqid 0 removes only the row, importing nothing and telling nobody" ];
            return [ false, $own || $legacy ? $lines : array_merge( $lines, jobs_request_candidates( $results ) ) ];
        }
    }
    $open = array_values( array_filter( $results, function ( $r ) use ( $unimportable ) {
        return !in_array( $r[ 'queueStatus' ], $unimportable ? [ 'failed', 'aborted' ] : [ 'completed', 'failed', 'aborted' ], true );
    } ) );
    if ( !$want ) {
        if ( !$open ) {
            return $delete() ? [ true, [ "removed row $id; job $job has no open result in $inst, so nothing else changed and nobody was told" ] ]
                             : [ false, [ "could not remove row $id: " . mysqli_error( $link ) ] ];
        }
        if ( $unimportable ) {
            $lines = [ "row $id (job $job in $inst, on {$row['cluster']}) records no request. Rerun with --reqid and the one it ran, or --reqid 0 to remove only the row if none of these is its job:" ];
            return [ false, array_merge( $lines, jobs_request_candidates( $open ) ) ];
        }
        $lines = [ "row $id (job $job in $inst, on {$row['cluster']}) records no request. "
                   . ( $legacy ? "Run php uslims_jobs.php --restart as us3: 4.2.0's monitor finds its request."
                               : jobs_row_without_request_remedy( $id, $has_column, jobs_number_reused( $results ) ) )
                   . ( !$legacy && $has_column && jobs_number_reused( $results )
                       ? " --reqid 0 removes only the row, importing nothing and telling nobody:"
                       : " --reqid 0 removes only the row if none of these is its job:" ) ];
        return [ false, array_merge( $lines, jobs_request_candidates( !$legacy && $has_column && jobs_number_reused( $results ) ? $results : $open ) ) ];
    }
    $open = array_values( array_filter( $open, function ( $o ) use ( $want ) {
        return (int) $o[ 'HPCAnalysisRequestID' ] === (int) $want;
    } ) );
    if ( !$open ) {
        if ( $reqid ) {
            return [ false, [ "request $reqid holds no open result for job $job in $inst" ] ];
        }
        return $delete() ? [ true, [ "removed row $id; request $want's result for job $job is already closed, so nothing else changed and nobody was told" ] ]
                         : [ false, [ "could not remove row $id: " . mysqli_error( $link ) ] ];
    }
    $msg = "Closed by an administrator: the job's results could not be collected ($status).";
    ## One transaction, so a failure part way leaves everything as it was and a rerun does the whole job.
    $fail = function ( $what ) use ( $link, $want, $inst ) {
        $error = mysqli_error( $link );
        mysqli_rollback( $link );
        return [ false, [ "could not close request $want in $inst, so nothing changed: $what: $error" ] ];
    };
    mysqli_begin_transaction( $link );
    $up = mysqli_prepare( $link, "UPDATE `$inst`.HPCAnalysisResult SET queueStatus = 'failed', lastMessage = ? WHERE gfacID = ? AND HPCAnalysisRequestID = ?" );
    if ( !$up || !mysqli_stmt_bind_param( $up, 'ssi', $msg, $job, $want ) || !mysqli_stmt_execute( $up ) ) {
        return $fail( 'the result' );
    }
    ## A GMP stage must stop waiting, or its run never reaches its report. An instance without the table has none.
    ## Also one a monitor marked done: this job's results are not imported, so its run must not go on.
    $staged = 0;
    $flow = mysqli_prepare( $link, "UPDATE `$inst`.autoflowAnalysis SET status = 'failed', statusMsg = ?"
        . " WHERE currentHPCARID = ? AND currentGfacID = ? AND LOWER(status) NOT IN ( 'failed', 'error', 'canceled' )" );
    if ( $flow ) {
        if ( !mysqli_stmt_bind_param( $flow, 'sis', $msg, $want, $job ) || !mysqli_stmt_execute( $flow ) ) {
            return $fail( 'its autoflow stage' );
        }
        $staged = mysqli_stmt_affected_rows( $flow );
    } elseif ( mysqli_errno( $link ) !== 1146 ) {
        return $fail( 'its autoflow stage' );
    }
    if ( !$delete() ) {
        return $fail( 'the row' );
    }
    if ( !mysqli_commit( $link ) ) {
        return $fail( 'the commit' );
    }
    $lines = [ "marked request $want in $inst failed" ];
    if ( in_array( $status, [ 'SUBMITTED', 'RUNNING', 'DATA' ], true ) ) {
        $lines[] = "job $job was $status with no monitor; cancel it at {$row['cluster']} if it is still running";
    }
    if ( $staged > 0 ) {
        $lines[] = "failed its autoflow stage";
    }
    $lines[] = "removed row $id";
    $to = (string) $open[ 0 ][ 'email' ];
    $told = $to !== '' && $mailer( $to, "US3 analysis failed: results could not be collected",
        "Your analysis (HPC request $want, job $job) in $inst was closed by an administrator. Its results could not be"
        . " collected, so they were not imported. Please resubmit it if you still need it.\n" );
    if ( $told ) {
        $lines[] = "told $to";
        return [ true, $lines, true ];
    }
    $why = $to !== '' ? "($to): the mail was refused" : "who has no address on the request";
    $lines[] = "could not tell the submitter $why";
    $told = $admin !== '' && $mailer( $admin, "US3 analysis closed: its submitter could not be told",
        "HPC request $want, job $job in $inst was closed by an administrator, and its results were not imported."
        . " Its submitter could not be told $why. Please tell them to resubmit it if they still need it.\n" );
    $lines[] = $told ? "told the site admin, $admin" : "nobody was told; tell the submitter of request $want yourself";
    return [ true, $lines, $told ];
}

## --busy's answer: [ busy lines, notes ], with every gfac.analysis row counted, as
## uslims_upgrade.php's idle check counts them. $host: 'early' when gridctl moved before its
## jobs finished (gridctl_moved_early()), 'refused' the instance names this release refuses.
function jobs_busy_report( $analysis, array $monitors, array $dispatch_lines, $dispatchers = 0, array $host = [] ) {
    $busy  = [];
    $early = !empty( $host[ 'early' ] );
    foreach ( $host[ 'refused' ] ?? [] as $name ) {
        $busy[] = refused_instance_remedy( $name, $early );
    }
    if ( $dispatchers ) {
        $busy[] = "$dispatchers dispatchone.php running";
    }
    $notes = [];
    if ( $analysis === null ) {
        $busy[] = "gfac.analysis could not be read";
    } else {
        if ( $early && $analysis[ 'unfinished' ] ) {
            $busy[] = gridctl_early_move_recovery();
        }
        $stranded = $analysis[ 'stranded' ];
        $unfinished = $analysis[ 'unfinished' ] - $stranded;
        if ( $unfinished ) {
            $busy[] = "$unfinished unfinished job(s) in gfac.analysis"
                    . ( $monitors || $early ? '' : " and no jobmonitor; run php uslims_jobs.php --restart as us3 to resume them" );
        }
        if ( $stranded ) {
            $busy[] = "$stranded job(s) in gfac.analysis ended on the cluster or at a timeout and are not closed out yet"
                    . ( $monitors || $early ? '' : ". " . analysis_stranded_remedy() );
        }
        foreach ( $analysis[ 'rows' ] ?? [] as $r ) {
            $busy[] = "  id {$r['id']}: job {$r['gfacID']} in {$r['us3_db']} on {$r['cluster']}, {$r['status']}: "
                    . jobs_busy_row_action( $r, $monitors, $early, !empty( $host[ 'legacy' ] ) );
        }
        $more = $analysis[ 'unfinished' ] - count( $analysis[ 'rows' ] ?? [] );
        if ( isset( $analysis[ 'rows' ] ) && $more > 0 ) {
            $busy[] = "  and $more more; rerun this once these are clear";
        }
    }
    if ( $monitors ) {
        $busy[] = count( $monitors ) . " jobmonitor(s) running";
    }
    return [ array_merge( $busy, $dispatch_lines ), $notes ];
}

## What finishes one listed gfac.analysis row.
function jobs_busy_row_action( array $r, array $monitors, $early, $legacy = false ) {
    $inst = (string) $r[ 'us3_db' ];
    $job  = (string) $r[ 'gfacID' ];
    if ( !jobs_monitor_accepts_instance( $inst ) ) {
        return refused_instance_job_guidance( $r[ 'id' ], $early );
    }
    ## Keyed by this row's cluster: another cluster's job with the same number has its own monitor.
    foreach ( [ "$inst:$job@{$r['cluster']}", "$inst:$job" ] as $key ) {
        if ( isset( $monitors[ $key ] ) ) {
            return "its monitor {$monitors[ $key ]} is running and finishes it; if it mailed about a fault, fix that";
        }
    }
    if ( $early ) {
        return "the code that started it finishes it; see above";
    }
    ## --restart starts no monitor for a row without a request; 4.2.0's, before the upgrade, finds it.
    if ( ( !$legacy || array_key_exists( 'HPCAnalysisRequestID', $r ) ) && empty( $r[ 'HPCAnalysisRequestID' ] )
         && !jobs_monitor_cannot_import( $inst, $job ) ) {
        return "records no request; php uslims_jobs.php --close-job {$r['id']} says what to do";
    }
    return strtoupper( (string) $r[ 'status' ] ) === 'COMPLETE' && !jobs_monitor_cannot_import( $inst, $job )
        ? "--restart imports it"
        : "--restart resumes it; if no monitor can finish it, --close-job {$r['id']}";
}

## "php:<path>", matched no row, and the job read as unmonitored: --restart then
## started a second monitor for a job that already had one, and two monitors
## import the same results twice.
##
## The pattern also has to match the launched form rather than anything merely
## naming the script, so a grep or an editor on the file is not counted.
function active_jobmonitors() {
    $lines = [];
    exec( 'ps -eo pid=,args=', $lines );
    $active = [];
    foreach ( $lines as $line ) {
        $parsed = jobmonitor_ps_entry( $line );
        if ( $parsed !== null ) {
            $active[ $parsed[ 'key' ] ] = $parsed[ 'pid' ];
        }
    }
    return $active;
}

## Running dispatch attempts (dispatchone.php), as the upgrade's idle check counts them: [ pid => line ].
function active_dispatchers() {
    $lines = [];
    exec( 'ps -eo pid=,args=', $lines );
    $active = [];
    foreach ( $lines as $line ) {
        if ( preg_match( '#^\s*(\d+)\s+\S*php[0-9.]*\s+(?:\S*/)?dispatchone\.php(\s|$)#', $line, $m ) ) {
            $active[ $m[ 1 ] ] = trim( $line );
        }
    }
    return $active;
}

## One `ps -eo pid=,args=` line as array( pid, key ), or null when it is not a
## launched jobmonitor.php. A monitor started with its cluster is keyed
## "db:gfacID@cluster", matching its job directory; otherwise "db:gfacID".
function jobmonitor_ps_entry( $line ) {
    if ( !preg_match( '#^\s*(\d+)\s+(?:\S*nice\s+-?\d+\s+)?\S*php[0-9.]*\s+'
                      . '\S*jobmonitor/jobmonitor\.php\s+(\S+)\s+(\S+)(?:\s+\S+\s+(\S+))?#', $line, $m ) ) {
        return null;
    }
    $cluster = isset( $m[ 4 ] ) ? trim( $m[ 4 ], "'" ) : '';
    return [ 'pid' => $m[ 1 ], 'key' => $m[ 2 ] . ':' . $m[ 3 ] . ( $cluster !== '' ? '@' . $cluster : '' ) ];
}

function jm_only_report( $jm_active ) {
    $out = "";
    if ( count( $jm_active ) ) {
        foreach ( $jm_active as $k => $v ) {
            $jm_key_parts = explode( ":", $k );
            $us3_db = $jm_key_parts[0];
            $gfacid = $jm_key_parts[1];
            $out .=
                sprintf(
                    "%-20s | %-20s | %-45s | %-12s | %s\n"
                    , "*no gfac.analysis*"
                    , $us3_db
                    , $gfacid
                    , "*unknown*"
                    , $v
                )
                ;
        }
    }
    return $out;
}

if ( $getpriorids ) {
    open_db();
    if ( $db ) {
    $query =
        "SELECT r.HPCAnalysisRequestID, r.gfacID, r.queueStatus, r.endTime, a.clusterName FROM $db.HPCAnalysisResult AS r"
        . " JOIN $db.HPCAnalysisRequest AS a"
        . " ON a.HPCAnalysisRequestID = r.HPCAnalysisRequestID"
        . " ORDER BY r.endTime DESC"
        . " LIMIT $getpriorids"
        ;
    } else {
        # 1) discover schemas (single statement)
        $schema_sql =
            $schema_sql =
            "SELECT SCHEMA_NAME"
            . " FROM information_schema.SCHEMATA"
            . " WHERE SCHEMA_NAME REGEXP '^uslims3_[A-Za-z0-9_]+$'"
            . " AND SCHEMA_NAME <> 'uslims3_global'"
            ;
        
        $schemas_res = db_obj_result( $db_handle, $schema_sql, true, true );
        # debug if needed
        # if ( $schemas_res && method_exists($schemas_res, 'num_rows') ) {
        # echo "schemas found: " . $schemas_res->num_rows . "\n";
        # }
        
        if ( !$schemas_res ) {
            echo "no uslims3_% schemas (excluding uslims3_global) found\n";
            exit;
        }

        # 2) build subselects (keep each sub limited so UNION stays small)
        $subs = [];
        $per_schema_limit = max( 25, (int) $getpriorids );

        while ( $row = mysqli_fetch_array( $schemas_res ) ) {
            $schema = $row[ 'SCHEMA_NAME' ];

            # safety: only allow expected identifiers
            if ( !preg_match( '/^uslims3_\w+$/', $schema ) ) {
                continue;
            }

            $subs[] =
                "(SELECT '$schema' AS db"
                . " , r.HPCAnalysisRequestID"
                . " , r.gfacID"
                . " , r.queueStatus"
                . " , r.endTime"
                . " , a.clusterName"
                . " FROM `$schema`.HPCAnalysisResult r"
                . " JOIN `$schema`.HPCAnalysisRequest a"
                . "   ON a.HPCAnalysisRequestID = r.HPCAnalysisRequestID"
                . " ORDER BY (r.endTime IS NULL), r.endTime DESC"
                . " LIMIT $per_schema_limit)"
                ;
            
        }

        if ( empty( $subs ) ) {
            echo "no eligible schemas after validation\n";
            exit;
        }

        # 3) final single-statement UNION query (portable NULLS LAST)
        $query =
            "SELECT db, HPCAnalysisRequestID, gfacID, queueStatus, endTime, clusterName"
          . " FROM (" . implode( " UNION ALL ", $subs ) . ") x"
          . " ORDER BY (endTime IS NULL), endTime DESC"
          . " LIMIT " . (int) $getpriorids
          ;
    }

    $res = db_obj_result( $db_handle, $query, true, true );
    if ( !$res ) {
        echo "error " . mysqli_error($db_handle) . "\n";
        echo "no prior job results found for db $db\n";
        exit;
    }

    $maxclusternamelen = 30;

    $fmt = "%-{$maxclusternamelen}s | %-20s | %-6s | %-45s | %-19s | %-12s\n";
    $fmtlen = $maxclusternamelen + 3 + 20 + 3 + 6 + 3 + 45 + 3 + 19 + 3 + 12;

    echoline( "-", $fmtlen );
    echo sprintf(
        $fmt
        , 'cluster'
        , 'db'
        , 'reqid'
        , 'gfacid'
        , 'end'
        , 'status'
        );
    echoline( "-", $fmtlen );

    while( $row = mysqli_fetch_array( $res ) ) {
        $rowo = (object) $row;
        echo sprintf(
            $fmt
            , substr( $rowo->clusterName, 0, $maxclusternamelen )
            , ( isset( $rowo->db ) ? $rowo->db : $db )   # <-- use returned db for multi-schema
            , $rowo->HPCAnalysisRequestID
            , $rowo->gfacID
            , $rowo->endTime
            , $rowo->queueStatus
            );
    }
        
    echoline( "-", $fmtlen );
    exit;
}

if ( $running || $restart || $restart_only ) {
    $jm_active = active_jobmonitors();

    open_db();

    if ( $restart || $restart_only ) {
        ## A worker killed between deleting the gfac.analysis row and writing the
        ## final stage status leaves no row, so nothing below will restart a
        ## monitor for it and the stage sits at 'running'. cleanup leaves a marker
        ## across that span; a marker with no row means the worker died in it.
        ##
        ## THE BUG this answers: a job that
        ## crashed during results handling and a job whose results already
        ## landed but whose own final status write then failed can both
        ## leave markers for the SAME job at once -- cleanup.php never clears
        ## the original finalizing marker until the whole span, including the
        ## final write, completes. Running this loop first used to mark such
        ## a job FAILED (its gfac.analysis row is already gone by this point
        ## either way, so the guard below never catches it), with the
        ## status-pending loop below only correcting it to the real outcome
        ## a moment later in the same run -- a real, if momentary, wrong
        ## state, and a misleading "results handling was interrupted"
        ## message for a job that was not actually a failure.
        ##
        ## Status-pending runs first now (below is reordered): it already
        ## carries the real, already-resolved terminal outcome, so letting
        ## it land first means a job with both markers is never marked
        ## FAILED at all -- this loop's own guard (status NOT IN (...,
        ## 'COMPLETE', ...)) then correctly finds 0 rows to affect for it,
        ## and falls through to "already 'COMPLETE'; removing its marker"
        ## instead of writing anything.
        ##
        ## Run before the gfac.analysis select below, not after: that select
        ## returns false, not an empty result, when the table has no rows (the
        ## usual state on a quiet host after a crash), and the code that used to
        ## follow it there exited on that before ever reaching this loop.
        foreach ( status_pending_markers() as $marker ) {
            $info = json_decode( (string) @file_get_contents( $marker ), true );
            if ( !is_array( $info ) || empty( $info[ 'us3_db' ] ) || empty( $info[ 'gfacID' ] ) ) {
                echo "ignoring and removing unreadable status-pending marker $marker\n";
                @unlink( $marker );
                continue;
            }
            close_out_status_pending_marker( $db_handle, $marker, $info );
        }

        foreach ( finalizing_markers() as $marker ) {
            $info = json_decode( (string) @file_get_contents( $marker ), true );
            if ( !is_array( $info ) || empty( $info[ 'us3_db' ] ) || empty( $info[ 'gfacID' ] ) ) {
                ## Removed, not just logged: nothing
                ## about a marker this unreadable ever becomes parseable on a
                ## later run, so leaving it in place meant every --restart
                ## reported the exact same one forever, with no way to clear it.
                echo "ignoring and removing unreadable finalizing marker $marker\n";
                @unlink( $marker );
                continue;
            }
            $gfacid = $info[ 'gfacID' ];
            ## Still running is not the same as abandoned: a marker is only
            ## evidence of a crash once the process that wrote it is gone. Without
            ## this, --restart during a live import closed out a job that was
            ## simply slow, not unhealthy.
            if ( marker_process_alive( $info[ 'pid' ] ?? 0, (int) ( $info[ 'started' ] ?? 0 ) ) ) {
                echo "finalizing marker for $gfacid belongs to pid {$info['pid']}, which is"
                   . " still running; leaving it alone\n";
                continue;
            }
            $res = db_obj_result( $db_handle,
                "select count(*) as n from gfac.analysis where gfacID='"
                . mysqli_real_escape_string( $db_handle, $gfacid ) . "'"
                . ( empty( $info[ 'cluster' ] ) ? '' : " and COALESCE(NULLIF(metaschedulerClusterExecuting, ''), cluster)='"
                    . mysqli_real_escape_string( $db_handle, $info[ 'cluster' ] ) . "'" ), false, true );
            if ( $res !== false && (int) $res->{"n"} > 0 ) {
                ## The row is back, or was never deleted: the monitor restart below
                ## owns this job, so leave the marker to that run.
                continue;
            }
            close_out_finalizing_marker( $db_handle, $marker, $info );
        }
    }

    $res = db_obj_result( $db_handle, "select * from gfac.analysis order by cluster,us3_db,gfacid", true, true );

    $breakline = echoline( '-', 20 + 3 + 45 + 3 + 20 + 3 + 12 + 3 + 6 + 3 + 20, false );
    $out =
        $breakline
        . sprintf(
            "%-20s | %-20s | %-6s | %-45s | %-12s | %s\n"
            , 'cluster'
            , 'db'
            , 'reqid'
            , 'gfacid'
            , 'status'
            , 'job monitor pid'
        )
        . $breakline
        ;

    if ( !$res ) {
        if ( count( $jm_active ) ) {
            $out .=
                jm_only_report( $jm_active )
                . $breakline
                ;
            echo $out;
        } else {
            echo "no currently active jobs\n";
        }
        exit;
    }
    
    $jm_restart_db       = [];
    $jm_restart_gfacid   = [];
    $jm_restart_hpcreqid = [];
    $jm_restart_cluster  = [];
    ## Shown under plain --restart too, not only --running:
    ## $out's full table is gated on $running below, so an orphan row was
    ## skipped with no sign of it anywhere a boot-time --restart run (which
    ## never passes --running) would ever see.
    $jm_orphan_skips     = [];

    while( $row = mysqli_fetch_array($res) ) {
        $db     = $row[ 'us3_db' ];
        $gfacid = $row[ 'gfacID' ];
        ## The execution cluster and the row's own request fix this job when two
        ## clusters reuse a job number; a monitor started before that is keyed
        ## by the job number alone.
        $exec_cluster = !empty( $row[ 'metaschedulerClusterExecuting' ] ) ? $row[ 'metaschedulerClusterExecuting' ] : $row[ 'cluster' ];
        $jm_key = "$db:$gfacid@$exec_cluster";
        if ( !array_key_exists( $jm_key, $jm_active ) && array_key_exists( "$db:$gfacid", $jm_active ) ) {
            $jm_key = "$db:$gfacid";
        }

        ## A row with no HPCAnalysisResult is skipped, not fatal: services.php's start() runs this at every boot.
        $reqid = jobs_row_request( $db_handle, $row, ( $listen_config_version ?? 0 ) < 2 );

        if ( array_key_exists( $jm_key, $jm_active ) ) {
            $jm_pid = $jm_active[ $jm_key ];
            unset( $jm_active[ $jm_key ] );
        } elseif ( ( $jm_skip_why = jobs_restart_skip_reason( $row, $reqid, ( $listen_config_version ?? 0 ) < 2 ) ) !== null ) {
            $jm_pid = "skipped ($jm_skip_why)";
            $jm_orphan_skips[] = "skipped $db gfacID=$gfacid: $jm_skip_why";
        } else {
            $jm_pid                = "not running";
            $jm_restart_db      [] = $db;
            $jm_restart_gfacid  [] = $gfacid;
            $jm_restart_hpcreqid[] = $reqid;
            $jm_restart_cluster [] = $exec_cluster;
        }

        $out .=
            sprintf(
                "%-20s | %-20s | %-6s | %-45s | %-12s | %s\n"
                , $row[ 'cluster' ]
                , $db
                , $reqid
                , $gfacid
                , $row[ 'status'  ]
                , $jm_pid
            )
            ;
    }

    $out .=
        jm_only_report( $jm_active )
        . $breakline
        ;

    if ( $running ) {
        echo $out;
    } elseif ( $jm_orphan_skips ) {
        echo implode( "\n", $jm_orphan_skips ) . "\n";
    }

    if ( !$restart && !$restart_only ) {
        exit;
    }

    if ( !count( $jm_restart_db ) ) {
        echo "no gfac.analysis found that need restarting\n";
        exit;
    }

    $restarted = 0;
    foreach ( $jm_restart_db as $index => $db ) {
        $gfacid   = $jm_restart_gfacid  [ $index ];
        $hpcreqid = $jm_restart_hpcreqid[ $index ];
        ## This script itself can run as either root (an operator's manual
        ## --restart) or us3 (us3lims-roles' boot-time us3-listen.service,
        ## the only account gridctl's refuse-root-start even permits to
        ## reach this code path). A monitor launched as root instead of us3
        ## breaks it the same way a bare unconditional wrap once did when
        ## this ran as us3: common's account-match gate
        ## (remote_exec::is_local()) sends every call over ssh as root
        ## instead of locally, root has no key for the cluster, every poll
        ## fails with "No ECDSA host key", and the stuck monitor holds the
        ## job lock so a later --restart as us3 cannot replace it either.
        ## runuser_wrap_if_root() picks the right one instead of assuming
        ## root unconditionally.
        ## 4.2.0's monitor takes exactly three arguments, and still runs where an upgrade found work to finish first.
        $jm_takes_cluster = strpos( (string) @file_get_contents( "$us3bin/jobmonitor/jobmonitor.php" ), '[cluster]' ) !== false;
        $cmd = runuser_wrap_if_root( jobs_monitor_command( $us3bin, $db, $gfacid, $hpcreqid,
                                                           $jm_takes_cluster ? $jm_restart_cluster[ $index ] : null ) );
        echo "restarting: $cmd\n";
        run_cmd( $cmd );
        if ( $restart_only && ++$restarted >= $restart_only ) {
            echo "Limit of $restart_only reached\n";
            exit;
        }
    }
    exit;
}

$existing_dbs = existing_dbs();

if ( !in_array( $db, $existing_dbs ) ) {
    error_exit( "ERROR: database '$db' does not exist" );
}

if ( $maxrss ) {
    open_db();
    
    $query =
"
SELECT (HPCAnalysisResult.max_rss/1024) AS 'maxrss', HPCAnalysisRequest.analType
FROM {$db}.HPCAnalysisResult
JOIN {$db}.HPCAnalysisRequest ON HPCAnalysisResult.HPCAnalysisRequestID=HPCAnalysisRequest.HPCAnalysisRequestID
WHERE HPCAnalysisResult.max_rss > 0
ORDER BY HPCAnalysisRequest.analType, HPCAnalysisResult.max_rss
";
        
    $fmt = "%12s | %s\n";
    $fmtlen = 30;

    echoline( "-", $fmtlen );
    echo sprintf(
        $fmt
        ,"MaxRSS MB"
        ,"Analysis Type"
        );
    echoline( "-", $fmtlen );

    ## db_obj_result()'s $emptyok returns false, not a mysqli_result, when
    ## the database has no max_rss rows -- mysqli_fetch_array(false) is a
    ## TypeError on 8.1+, not an empty loop, so this must not call it on $res
    ## unconditionally.
    $res = db_obj_result( $db_handle, $query, true, true );
    while( $res && ( $row = mysqli_fetch_array($res) ) ) {
        echo sprintf(
            $fmt
            ,sprintf( "%.2f", $row['maxrss'] )
            ,$row['analType']
            );
    }
    echoline( "-", $fmtlen );
    exit;
}

if ( !$reqid && !$gfacid ) {
    # summary info for db
    $res = db_obj_result( $db_handle, "select HPCAnalysisRequestID from $db.HPCAnalysisRequest", True );
    $hpcreqs   = 0;
    $hpcress = 0;
    while( $row = mysqli_fetch_array($res) ) {
        $hpcreqid = $row['HPCAnalysisRequestID'];
        if ( $hpcreqs ) {
            if ( $hpcreqmin > $hpcreqid ) {
                $hpcreqmin = $hpcreqid;
            }
            if ( $hpcreqmax < $hpcreqid ) {
                $hpcreqmax = $hpcreqid;
            }
        } else {
            $hpcreqmin = $hpcreqid;
            $hpcreqmax = $hpcreqid;
        }
        $hpcreqs++;
    }
    

    $res = db_obj_result( $db_handle, "select HPCAnalysisResultID from $db.HPCAnalysisResult", True );
    while( $row = mysqli_fetch_array($res) ) {
        $hpcresid = $row['HPCAnalysisResultID'];
        if ( $hpcress ) {
            if ( $hpcresmin > $hpcresid ) {
                $hpcresmin = $hpcresid;
            }
            if ( $hpcresmax < $hpcresid ) {
                $hpcresmax = $hpcresid;
            }
        } else {
            $hpcresmin = $hpcresid;
            $hpcresmax = $hpcresid;
        }
        $hpcress++;
    }
    
    if ( $hpcreqs ) {
        echo "HPCAnalysisRequest count $hpcreqs id range $hpcreqmin:$hpcreqmax\n";
    } else {
        echo "HPCAnalysisRequest count $hpcreqs\n";
    }

    if ( $hpcreqs ) {
        echo "HPCAnalysisResult  count $hpcress id range $hpcresmin:$hpcresmax\n";
    } else {
        echo "HPCAnalysisResult  count $hpcress\n";
    }
    exit(0);
}

function gfacqmout( $id ) {
    global $fullrpt;
    global $db;
    global $db_handle;

    $res = db_obj_result( $db_handle, "select *  from gfac.queue_messages where analysisID=\"$id\" order by messageID", true, true );

    $out =
        echoline( '-', 80, false )
        ;

    if ( !$res ) {
        return $out . "gfac.queue_messages    [currently none]\n";
    }

    $out .= 
        "gfac.queue_messages\n"
        ;
    
    $out .= echoline( '-', 80, false );
    $fmt   = "%-9s | %-19s | %s\n";

    $out .= sprintf( $fmt
                    ,"messageID"
                    ,"time"
                    ,"message" );

    $out .= echoline( '-', 80, false );
    while( $row = mysqli_fetch_array($res) ) {
        $out .=
            sprintf(
                $fmt
                , $row[ 'messageID' ]
                , $row[ 'time' ]
                , $row[ 'message' ]
            )
            ;
    }
    return $out;
}

function gfacanalysisout( $gfacid ) {
    global $fullrpt;
    global $qmesgs;
    global $db;
    global $db_handle;

    $res = db_obj_result( $db_handle, "select *  from gfac.analysis where gfacID=\"$gfacid\"", true, true );

    $out =
        echoline( '-', 80, false )
        ;

    if ( !$res ) {
        return $out . "gfac.analysis          [currently none]\n";
    }

    $out .= 
        "gfac.analysis\n"
        ;
    
    while( $row = mysqli_fetch_array($res) ) {

        if ( !$fullrpt ) {
            $tmp = explode( "\n", trim( $row[ 'stdout'  ] ) ); $row[ 'stdout'  ] = end( $tmp );
            $tmp = explode( "\n", trim( $row[ 'stderr'  ] ) ); $row[ 'stderr'  ] = end( $tmp );
#            $tmp = explode( "\n", trim( $row[ 'tarfile' ] ) ); $row[ 'tarfile' ] = end( $tmp );
        }

        $out .=
            echoline( '-', 80, false )
            . sprintf(
                "id                     %s\n"
                . "gfacID                 %s\n"
                . "cluster                %s\n"
                . "us3_db                 %s\n"
                . "autoflowAnalysisID     %s\n"
                . "stdout                 %s\n"
                . "stderr                 %s\n"
#                . "tarfile                %s\n"
                . "status                 %s\n"
                . "queue_msg              %s\n"
                . "time                   %s\n"
                , $row[ 'id' ]
                , $row[ 'gfacID' ]
                , $row[ 'cluster' ]
                , $row[ 'us3_db' ]
                , $row[ 'autoflowAnalysisID' ]
                , $row[ 'stdout' ]
                , $row[ 'stderr' ]
#                , $row[ 'tarfile' ]
                , $row[ 'status' ]
                , $row[ 'queue_msg' ]
                , $row[ 'time' ]
            )
            ;

        if ( $qmesgs ) {
            $out .= gfacqmout( $row[ 'id' ] );
        }
    }
    return $out;
}

function hpcreqout( $reqid ) {
    global $fullrpt;
    global $db;
    global $db_handle;

    $res = db_obj_result( $db_handle, "select *  from $db.HPCAnalysisRequest where HPCAnalysisRequestID=\"$reqid\"" );
    if ( !$fullrpt ) {
        $tmp = explode( "\n", trim( $res->{ 'requestXMLFile' } ) ); $res->{ 'requestXMLFile' } = end( $tmp );
    }
    return
        echoline( '-', 80, false )
        . "HPCAnalysisRequest\n"
        . echoline( '-', 80, false )
        . sprintf(
            "HPCAnalysisRequestID   %s\n"
            . "HPCAnalysisRequestGUID %s\n"
            . "investigatorGUID       %s\n"
            . "submitterGUID          %s\n"
            . "email                  %s\n"
            . "experimentID           %s\n"
            . "requestXMLFile         %s\n"
            . "editXMLFilename        %s\n"
            . "submitTime             %s\n"
            . "clusterName            %s\n"
            . "method                 %s\n"
            . "analType               %s\n"

            , $res->{ 'HPCAnalysisRequestID' }
            , $res->{ 'HPCAnalysisRequestGUID' }
            , $res->{ 'investigatorGUID' }
            , $res->{ 'submitterGUID' }
            , $res->{ 'email' }
            , $res->{ 'experimentID' }
            , $res->{ 'requestXMLFile' }
            , $res->{ 'editXMLFilename' }
            , $res->{ 'submitTime' }
            , $res->{ 'clusterName' }
            , $res->{ 'method' }
            , $res->{ 'analType' }
        )
        ;
}    

## Resolve runuser's real path instead of relying on PATH: with an empty
## environment (cron's default PATH, or a bare `env -i`), PATH may not
## include /usr/sbin, where runuser normally lives, and a bare "runuser"
## then fails to exec at all (rc 255). Falls back to the bare name only if
## neither candidate exists, so a host with it somewhere else still tries
## rather than failing outright on a resolution this function can't do.
function runuser_bin() {
    foreach ( array( '/usr/sbin/runuser', '/sbin/runuser' ) as $candidate ) {
        if ( is_executable( $candidate ) ) {
            return $candidate;
        }
    }

    return 'runuser';
}

## Wrap $innerCmd in `runuser -l us3 -c` only when this process is actually
## root; run it directly otherwise, since it then already IS us3 and needs
## no privilege change at all.
##
## THE BUG this replaces: every subcommand that spawns a background
## process (most visibly --restart's monitor spawn, below) unconditionally
## wrapped it in `runuser -l us3 -c ...`. runuser refuses a non-root caller
## outright ("may not be used by non-root users"), so this script failing
## as us3 (not root) meant rc 255 and the wrapped command never ran at all
## -- confirmed for real: us3lims-roles' us3-listen.service runs
## services.php start as us3, which runs uslims_jobs.php --restart, so
## after every reboot zero monitors came back for jobs that were running
## when the host went down. gridctl refuses to even start the
## daemons as root, so running this script as root to sidestep the bug
## is no longer an option either -- us3 is the only account that can ever
## reach this code path.
function runuser_wrap_if_root( $innerCmd ) {
    if ( function_exists( 'posix_geteuid' ) && posix_geteuid() === 0 ) {
        return runuser_bin() . ' -l us3 -c ' . escapeshellarg( $innerCmd );
    }

    return $innerCmd;
}

## The shell command --getrun uses to check $rundir exists on the cluster
## before attempting either rsync fetch. Pure (string building only, no
## exec), so the escaping is testable without a real connection.
##
## THE BUG this answers: this used to
## wrap unconditionally, on the stated reasoning that --getrun's own rsync
## fetches just below were unconditionally wrapped too, so this matched
## their existing behavior. That stopped being true once those fetches
## switched to runuser_wrap_if_root() (below, $cmd = runuser_wrap_if_root(
## $inner_cmd)) -- this function's comment kept citing a consistency that
## no longer existed in the code it was citing. Run as us3 directly (not
## root -- the normal way an operator runs an interactive debugging
## subcommand like --getrun), the unconditional runuser call failed
## outright ("runuser: may not be used by non-root users"), which this
## function's own caller then misread as rc !== 0, printing "does not
## exist on $login -- this job was never staged there" for a directory
## that was never actually checked at all, root or not, reachable host or
## not.
function remote_dir_check_command( $login, $rundir, $local = false ) {
    $inner_cmd = $local
               ? "test -d " . escapeshellarg( $rundir )
               : "ssh " . escapeshellarg( $login ) . " test -d " . escapeshellarg( $rundir );
    return runuser_wrap_if_root( $inner_cmd );
}

## An rsync remote-spec prefix ("user@host:") for $login, or '' for the
## local entry -- rsync treats a bare path as local on its own, so this is
## the whole difference between going over ssh and not. Shared by --getrun
## and --copyrun's own spec-building below: both always went over ssh, even for 'localhost' => true,
## failing with "Host key verification failed" on a host built without
## ssh to itself, the same entry remote_exec already skips ssh for.
function rsync_remote_prefix( $login, $local ) {
    return $local ? '' : escapeshellarg( $login ) . ':';
}

function hpcresbyreqout( $reqid, $reqisgfac = false ) {
    global $fullrpt;
    global $db;
    global $db_handle;
    $out =
        echoline( '-', 80, false )
        . "HPCAnalysisResult(s)\n"
        ;

    if ( $reqisgfac ) {
        $res = db_obj_result( $db_handle, "select *  from $db.HPCAnalysisResult where gfacID=\"$reqid\"", True );
    } else {
        $res = db_obj_result( $db_handle, "select *  from $db.HPCAnalysisResult where HPCAnalysisRequestID=\"$reqid\"", True );
    }
    while( $row = mysqli_fetch_array($res) ) {
        if ( !$fullrpt ) {
            $tmp = explode( "\n", trim( $row[ 'jobfile' ] ) ); $row[ 'jobfile' ] = end( $tmp );
            $tmp = explode( "\n", trim( $row[ 'stderr'  ] ) ); $row[ 'stderr'  ] = end( $tmp );
            $tmp = explode( "\n", trim( $row[ 'stdout'  ] ) ); $row[ 'stdout'  ] = end( $tmp );
        }
        # debug_json( "row", $row );
        $out .=
            echoline( '-', 80, false )
            . sprintf(
                "HPCAnalysisResultID    %s\n"
                . "HPCAnalysisRequestID   %s\n"
                . "startTime              %s\n"
                . "endTime                %s\n"
                . "queueStatus            %s\n"
                . "lastMessage            %s\n"
                . "updateTime             %s\n"
                . "gfacID                 %s\n"
                . "jobfile                %s\n"
                . "wallTime               %s\n"
                . "CPUTime                %s\n"
                . "CPUCount               %s\n"
                . "mgroupcount            %s\n"
                . "max_rss                %s\n"
                . "calculatedData         %s\n"
                . "stderr                 %s\n"
                . "stdout                 %s\n"
                
                , $row[ 'HPCAnalysisResultID' ]
                , $row[ 'HPCAnalysisRequestID' ]
                , $row[ 'startTime' ]
                , $row[ 'endTime' ]
                , $row[ 'queueStatus' ]
                , $row[ 'lastMessage' ]
                , $row[ 'updateTime' ]
                , $row[ 'gfacID' ]
                , $row[ 'jobfile' ]
                , $row[ 'wallTime' ]
                , $row[ 'CPUTime' ]
                , $row[ 'CPUCount' ]
                , $row[ 'mgroupcount' ]
                , $row[ 'max_rss' ]
                , $row[ 'calculatedData' ]
                , $row[ 'stderr' ]
                , $row[ 'stdout' ]
            )
            ;
        if ( !$reqisgfac ) {
            $out .= gfacanalysisout( $row[ 'gfacID' ] );
        } else {
            $out .= hpcreqout( $row[ 'HPCAnalysisRequestID' ] );
        }
    }
    return $out;
}

if ( $reqid && $onlygfac ) {
    $res = db_obj_result( $db_handle, "select *  from $db.HPCAnalysisResult where HPCAnalysisRequestID=\"$reqid\"", True );
    while( $row = mysqli_fetch_array($res) ) {
        echo $row[ 'gfacID' ] . "\n";
    }
    exit;
}

if ( $reqid && !$getrundir && !$getrun && !$copyrun ) {
    $out = "";
    $out .= hpcreqout( $reqid );
    $out .= hpcresbyreqout( $reqid );

    echo $out;

    exit(0);
}

if ( $getrundir || $getrun || $copyrun ) {
    ## get full info
    global $db;
    global $db_handle;

    $res = db_obj_result( $db_handle, "select *  from $db.HPCAnalysisRequest where HPCAnalysisRequestID=\"$reqid\"" );

    $cluster = $res->{ 'clusterName' };
    $method  = $res->{ 'method' };

    ## we don't have the queue name :( look it up

    $queue   = false;
    $login   = false;
    $workdir = false;
    $local   = false;

    foreach ( $cluster_details as $k => $v ) {
        if (
            $v['name'] == $cluster &&
            isset( $v['workdir'] )
            ) {
            $queue   = $k;
            ## Same fallback as remote_exec::login(): an entry with no explicit
            ## 'login' still has an ssh identity, just the default one.
            $login   = $v['login'] ?? ( 'us3@' . $v['name'] );
            $workdir = $v['workdir'];
            ## 'localhost' => true means
            ## this cluster is reached without ssh everywhere else in this
            ## stack (remote_exec, uslims_upgrade.php
            ## step 4) -- --getrun/--copyrun never read it at all, so they
            ## always went over ssh even for the local entry, failing with
            ## "Host key verification failed" on a host built without ssh
            ## to itself. cluster_entry_is_local(), not !empty() --
            ## !empty() reads the string 'false' as local.
            $local   = cluster_entry_is_local( $v[ 'localhost' ] ?? false );
            break;
        }
    }

    if ( !$queue ) {
        error_exit( "could not find any queue with workdir defined in $global_config_file for cluster $cluster" );
    }

    $padreqid = str_pad( $reqid, 5, '0', STR_PAD_LEFT );

    ## Matches dbinst's lib/file_writer.php, which names these from the
    ## instance's own $job['database']['host'], not a literal "localhost".
    $inputfile = "hpcinput-$dbhost-$db-$padreqid.tar";

    ## submit_slurm's direct-ssh layout: one directory per request, not the
    ## Airavata PROCESS_*/ directory this used to glob for. The job's script names
    ## it (a remote job's is <workdir>/ultrascan/<submitting host>/<database>-<request>,
    ## ultrascan-tickets#1422); a request whose script names none is in the layout
    ## before that, <workdir>/<database>-<request>.
    ## A query that fails is not a request without a script: falling back would name the old layout's
    ## directory for a job that ran elsewhere. $db is one of existing_dbs(), checked above.
    $reqno  = (int) $reqid;
    $stmt   = @mysqli_prepare( $db_handle, "SELECT jobfile FROM `$db`.HPCAnalysisResult WHERE HPCAnalysisRequestID = ?"
                                           . " ORDER BY HPCAnalysisResultID DESC LIMIT 1" );
    $jobres = $stmt && mysqli_stmt_bind_param( $stmt, 'i', $reqno ) && mysqli_stmt_execute( $stmt )
            ? mysqli_stmt_get_result( $stmt ) : false;
    if ( !$jobres ) {
        error_exit( "could not read request $reqid's job script from $db.HPCAnalysisResult: "
                    . ( $stmt ? mysqli_stmt_error( $stmt ) : mysqli_error( $db_handle ) ) );
    }
    $jobrow = mysqli_fetch_object( $jobres );
    $rundir = job_dir_from_script( $jobrow ? $jobrow->{ 'jobfile' } : '' )
              ?? rtrim( $workdir, '/' ) . '/' . $db . sprintf( "-%06d", $reqid );

    echoline();
    echo "$login:$rundir\n";
    if ( $getrundir ) {
        exit(0);
    }

    ## mkdir

    $tdir = "$getrunbdir/$db/$reqid";

    if ( !is_dir( $tdir ) ) {
        mkdir( $tdir, 0777, true );
        if ( !is_dir( $tdir ) ) {
            error_exit( "Could not make directory $tdir" );
        }
    }

    ## make sure directory is owned by us3
    $cmd = "chown -R us3:us3 " . escapeshellarg( $getrunbdir );
    run_cmd( $cmd );

    ## get info

    ## submit_slurm.php's own layout (class/submit_slurm.php:253-254,267): the
    ## Airavata-era names (job_*.slurm, Ultrascan.stdout/stderr) are gone.
    ## The request XML is never one of them: submit_slurm::stage_files()
    ## only ever scp's the input tar and us3.slurm to the run directory (see
    ## common's class/submit_slurm.php:131), so it is not requested here --
    ## asking rsync for a file that can never exist used to end every
    ## --getrun with exit code 23 (partial transfer).
    ##
    ## us_mpi_analysis changes into the run directory's output/ and
    ## archives into that directory (us_mpi_analysis.cpp:340, :2515-2516),
    ## so output/analysis-results.tar is where it actually is; the bare
    ## top-level name is asked for too in case a layout ever puts it there,
    ## same order gridctl's own fetch tries them in (jobmonitor/cleanup.php's
    ## $tar_candidates). Asking for both is harmless either way.
    ## These all sit directly in $rundir once a job has been staged, so
    ## --ignore-missing-args below cleanly covers every one that simply
    ## isn't there yet -- but $rundir itself only exists from staging
    ## onward, not from submission: a job whose submission failed before
    ## scp ever ran (or a stale/bad --reqid) has no $rundir at all.
    $getfiles = [
        "us3.slurm"
        ,$inputfile
        ,"stdout"
        ,"stderr"
        ,"analysis-results.tar"
        ];

    ## Checked before either rsync call below: --ignore-missing-args only
    ## covers a missing FILE inside an existing directory (see output/'s own
    ## comment further down, which hits the same gap for its one file) -- a
    ## missing $rundir itself still has rsync print its own "change_dir ...
    ## failed" once per brace-expanded file above (five lines), at rc 0,
    ## which reads as noise instead of the one simple fact it stands for.
    exec( remote_dir_check_command( $login, $rundir, $local ) . " 2>&1", $remoteDirCheckOutput, $remoteDirCheckStatus );

    ## 255 is ssh's own transport-failure exit code, not test -d's: a host
    ## that could not be reached at all reads very differently from one
    ## that answered and genuinely has no such directory, but both used to
    ## print the same "never staged" line.
    if ( $remoteDirCheckStatus === 255 ) {
        echo "could not reach $login to check $rundir: " . implode( "\n", $remoteDirCheckOutput ) . "\n";
        echoline();
    } elseif ( $remoteDirCheckStatus !== 0 ) {
        echo "$rundir does not exist on $login -- this job was never staged there\n";
        echoline();
    } else {

    ## $login and $rundir are quoted; the resulting runuser -c argument is
    ## quoted as a whole too, instead of the previous hand-rolled double
    ## quotes, which broke if any of these values (ultimately config- and
    ## instance-derived) ever contained one. The curly-brace file list stays
    ## bare: it is bash's own brace expansion, not something escapeshellarg()
    ## can be applied to without disabling it.
    $remote_spec = rsync_remote_prefix( $login, $local ) . escapeshellarg( $rundir )
                 . '/{' . implode( ",", $getfiles ) . '}';
    ## --ignore-missing-args: the top-level analysis-results.tar is the one
    ## that is never actually there (see above) -- without this, rsync
    ## exits 23 (partial transfer) on every single finished job even though
    ## the file that mattered, output/analysis-results.tar, arrived just
    ## fine.
    $inner_cmd   = "rsync -avz --ignore-missing-args $remote_spec " . escapeshellarg( $tdir );
    $cmd         = runuser_wrap_if_root( $inner_cmd );

    echoline();
    echo "$cmd\n";
    echoline();

    echo run_cmd( $cmd, false );

    ## output/analysis-results.tar lives one level down, in the directory
    ## us_mpi_analysis changes into and creates only once the job actually
    ## starts producing output (us_mpi_analysis.cpp:340, :2515-2516). Until
    ## then, output/ itself does not exist on the remote host, and
    ## --ignore-missing-args does not cover that case the way it covers a
    ## missing file in an existing directory: rsync still reports the
    ## source as failed (code 23) because it cannot even resolve the
    ## containing directory, not just the file. Fetched as its own rsync
    ## call so that expected, routine noise for an unfinished job never
    ## reaches the output above; a real transfer problem for a job that has
    ## reached this stage would still show up as a missing file below.
    $output_spec = rsync_remote_prefix( $login, $local )
                 . escapeshellarg( "$rundir/output/analysis-results.tar" );
    $output_cmd  = "rsync -avz --ignore-missing-args $output_spec " . escapeshellarg( $tdir );
    run_cmd( runuser_wrap_if_root( $output_cmd ), false );
    }

    echo "results in:\n$tdir\n";
    echoline();
    echo run_cmd( "cd " . escapeshellarg( $tdir ) . " && ls -ltr" );
    echoline();
    echo "results in:\n$tdir\n";

    if ( $runinfo ) {
        if ( file_exists( "$tdir/us3.slurm" ) ) {
            echoline();
            echo run_cmd( "grep 'SBATCH' " . escapeshellarg( "$tdir/us3.slurm" ) );
        }
        ## The request XML was never fetched above (it is never staged to
        ## the run directory in the first place), so there is nothing here
        ## to grep it from.
        echoline();
        ## A job that hasn't started yet (or produced no stderr) has no
        ## file here; run_cmd()'s default die_if_exit would otherwise kill
        ## this whole script on tail's exit 1, losing everything printed
        ## above it.
        if ( file_exists( "$tdir/stderr" ) ) {
            echo run_cmd( "cd " . escapeshellarg( $tdir ) . " && tail -25 stderr" );
        } else {
            echo "no stderr file yet\n";
        }
    }

    if ( !$copyrun ) {
        exit(0);
    }

    ## get target info

    if ( !isset( $cluster_details[ $copyrun ] ) ) {
        error_exit( "could not find queue $copyrun in $global_config_file" );
    }

    if ( !isset( $cluster_details[ $copyrun ]['login'] ) ) {
        error_exit( "$global_config_file \$cluster_details['$copyrun'] does not have 'login' set" );
    }
    if ( !isset( $cluster_details[ $copyrun ]['workdir'] ) ) {
        error_exit( "$global_config_file \$cluster_details['$copyrun'] does not have 'workdir' set" );
    }

    ## This host's name keeps two LIMS hosts' copies of the same database and request apart in a work
    ## area they share (ultrascan-tickets#1422).
    $dhost = test_copy_host( $host_name ?? '' );
    if ( $dhost === '' ) {
        error_exit( "$us3bin/listen-config.php's \$host_name ('" . ( $host_name ?? '' ) . "') is not this host's name; --copyrun"
                    . " names its test copy by it, so another LIMS host's copy of $db request $reqid does not replace it" );
    }
    $dworkdir = $cluster_details[ $copyrun ]['workdir'] . "/test/$dhost/$db/$reqid";
    $dlogin   = $cluster_details[ $copyrun ]['login'];
    ## Same reasoning as $local above,
    ## for the --copyrun destination cluster.
    $dlocal   = cluster_entry_is_local( $cluster_details[ $copyrun ][ 'localhost' ] ?? false );

    ## mkdir workdir/../test/db/reqid
    ## $dlogin/$dworkdir quoted: both are config-derived
    ## (cluster_details' login/workdir), the same risk category $login/
    ## $rundir already were above.
    $inner_cmd = ( $dlocal ? '' : "ssh " . escapeshellarg( $dlogin ) . " " )
               . "mkdir -p " . escapeshellarg( $dworkdir );
    $cmd = runuser_wrap_if_root( $inner_cmd );
    echoline();
    echo "$cmd\n";
    echoline();
    echo run_cmd( $cmd, false );

    ## rsync to workdir/../test/db/reqid
    $inner_cmd = "rsync -avz " . escapeshellarg( "$tdir/" ) . "* "
               . rsync_remote_prefix( $dlogin, $dlocal ) . escapeshellarg( $dworkdir );
    $cmd = runuser_wrap_if_root( $inner_cmd );
    echoline();
    echo "$cmd\n";
    echoline();
    echo run_cmd( $cmd, false );
    echoline();
    echo "results now in:\n$dlogin:$dworkdir\n";

    exit(0);
}

if ( $gfacid ) {
    $out = "";
    $out .= gfacanalysisout( $gfacid );
    $out .= hpcresbyreqout( $gfacid, true );

    echo $out;

    $lock_dirs = job_log_dirs( $ll_base_dir, $db, $gfacid );
    $logfiles  = array_map( function( $d ) { return "$d/log.txt"; }, $lock_dirs );
    echoline();
    foreach ( $logfiles as $logfile ) {
        echo "logfile                $logfile\n";
    }
    if ( !$logfiles ) {
        echo "logfile                none under $ll_base_dir/$db for $gfacid or $gfacid@<cluster>\n";
    }

    if ( $checklog ) {
        if ( !$logfiles ) {
            error_exit( "can not check, no log for job $gfacid\n" );
        }
        foreach ( $logfiles as $logfile ) {
            check_log( $logfile );
        }
        exit(0);
    }

    if ( $monitor ) {
        if ( !$logfiles ) {
            error_exit( "can not monitor, no log for job $gfacid\n" );
        }

        $live = array_values( array_filter( $logfiles, function( $f ) {
            return file_exists( dirname( $f ) . "/jobmonitor.php.lock" );
        } ) );
        if ( !$live ) {
            foreach ( $logfiles as $logfile ) {
                echoline();
                echo "jobmonitor.php is not running for this job\n";
                echo "logfile contents of $logfile:\n";
                echoline();
                readfile( $logfile );
            }
            echoline();
            exit(0);
        }
        $tail = "tail -f " . implode( " ", array_map( 'escapeshellarg', $live ) );
        echo "output of              $tail\n";
        echo "*** use control-C to quit ***\n";
        echoline();
        passthru( $tail );
    }
    exit(0);
}

## A job's log directories that exist: 4.2.0's "<gfacID>" and 4.3.0's "<gfacID>@<cluster>" (gridctl job_key()).
function job_log_dirs( $base, $db, $gfacid ) {
    $dirs = is_dir( "$base/$db/$gfacid" ) ? [ "$base/$db/$gfacid" ] : [];
    foreach ( glob( "$base/$db/" . glob_escape( $gfacid ) . "@*", GLOB_ONLYDIR ) ?: [] as $d ) {
        $dirs[] = $d;
    }
    return $dirs;
}

function glob_escape( $s ) {
    return preg_replace( '/([*?\[\]\\\\])/', '\\\\$1', $s );
}

## check log functions

function log_str_date( $l ) {
    $date = substr( $l, 0, 19 );
    return $date;
}

function log_date( $l ) {
    return date_create_from_format('Y-m-d H:i:s', log_str_date( $l ) );
}

function check_log( $fname ) {
    $find = [ "terminated", "error", "exit" ];
    $findmsg = "\t" . implode( "\n\t", $find ) . "\n";
    $max_duration = 1;
    $notes = "checks logs for lines matching:\n$findmsg\nand time gaps greater than $max_duration\n";
    
    if ( !file_exists( $fname ) ) {
        error_exit( "file $fname does not exist" );
    }
    $ls = explode( "\n", file_get_contents( $fname ) );

    $lc = count( $ls );
    echo "log file opened with $lc lines\n";

    $out = [];
    
    # check for keywords

    foreach ( $find as $v ) {
        $found = preg_grep( "/$v/i", $ls );
        if ( count( $found ) ) {
            foreach ( $found as $vf ) {
                $out[] = $vf;
            }
        }
    }

    # check for time gaps

    $start = true;

    foreach ( $ls as $l ) {
        if ( $start ) {
            $start = false;
            $sdate = log_date( $l );
            $sline = $l;
            continue;
        }
        if ( ! ( $edate = log_date( $l ) ) ) {
            $edate = $sdate;
        }
        if ( dt_duration_minutes( $sdate, $edate ) > $max_duration ) {
            $out[] = $sline;
            $out[] = sprintf( "%s->%s : time gap of %d minutes", log_str_date( $sline), log_str_date( $l ), dt_duration_minutes( $sdate, $edate ) );
            $out[] = $l;
        }
        $sdate = $edate;
        $sline = $l;
    }

    sort( $out );
    echo implode( "\n", $out ) . "\n";
}
