<?php

# utility

$STDERR = STDERR;

## Failed mysqli calls return false here, as PHP 7.4 does by default, and the code checks for that.
## PHP 8.1+ throws mysqli_sql_exception by default instead, which would skip those checks.
mysqli_report( MYSQLI_REPORT_OFF );

## This host's real IANA zone name (e.g. 'America/Chicago'), for a caller
## that read MySQL's own @@session.time_zone and got back the literal
## string 'SYSTEM' -- which means "whatever this host's OS zone is" and
## resolves differently depending on which host later evaluates it. That
## is harmless for a query that runs and completes on the same host, but
## wrong the moment the string itself is carried somewhere else to be
## interpreted later (stage1 used to record the
## literal word 'SYSTEM' in its export package, so stage2 importing to a
## different time zone applied CONVERT_TZ(..., 'SYSTEM', ...) on ITS OWN
## connection -- the importing host's zone, not the exporting host's that
## actually wrote the rows -- silently shifting by the difference between
## the two, with no error at all).
##
## /etc/localtime is the standard symlink to the real zoneinfo file on
## every Linux distribution this stack targets (both the Debian/Ubuntu and
## RHEL/EL-family dbutils has ever run on); its target's path, relative to
## zoneinfo's own root, IS the IANA name. /etc/timezone (Debian/Ubuntu
## only) is tried first since it is a plain file with nothing to resolve.
## Returns null, not a guess, when neither can be read -- a caller must
## decide for itself whether "SYSTEM, unresolved" is acceptable to still
## record (interactive, same-host use) or a hard stop (exporting to a
## package another host will read).
##
## $etc_timezone/$etc_localtime default to the real paths; a test passes
## its own fixture files/symlinks instead of touching the real host's.
## $zoneinfo_root defaults to the real tree; a test passes its own, for
## the content-comparison fallback below.
##
## Three distinct, common, valid server
## configurations all resolved to null here, forcing stage1 to hard-stop
## on every one of them --
## 1. /etc/localtime as a plain copy of the zoneinfo file, not a symlink
##    (some distributions do this instead of symlinking) -- readlink()
##    simply fails for a non-symlink, falling through to null with no
##    other attempt made.
## 2. /etc/localtime symlinked to .../zoneinfo/Etc/UTC -- a common,
##    explicit way to set UTC -- rejected because timezone_identifiers_
##    list()'s own default group (DateTimeZone::ALL) excludes the "Etc/*"
##    backward-compatibility zones entirely; DateTimeZone::ALL_WITH_BC
##    includes them.
## 3. /etc/localtime symlinked under .../zoneinfo/posix/America/Chicago
##    (the POSIX-rules variant of the same tree, identical data, a
##    distribution choice) -- the extracted name keeps its "posix/"
##    prefix, which is never in the identifiers list on its own.
function resolve_system_timezone( $etc_timezone = '/etc/timezone', $etc_localtime = '/etc/localtime',
                                   $zoneinfo_root = '/usr/share/zoneinfo' ) {
    $known = timezone_identifiers_list( DateTimeZone::ALL_WITH_BC );

    $tzFile = @file_get_contents( $etc_timezone );
    if ( $tzFile !== false ) {
        $tzFile = trim( $tzFile );
        if ( $tzFile !== '' && in_array( $tzFile, $known, true ) ) {
            return $tzFile;
        }
    }

    $link = @readlink( $etc_localtime );
    if ( $link !== false ) {
        $marker = '/zoneinfo/';
        $pos    = strrpos( $link, $marker );
        if ( $pos !== false ) {
            $name = substr( $link, $pos + strlen( $marker ) );
            if ( in_array( $name, $known, true ) ) {
                return $name;
            }
            ## "posix/America/Chicago" and "right/America/Chicago" are the
            ## same zone data under zoneinfo's two rule variants -- strip
            ## the variant directory and retry.
            foreach ( [ 'posix/', 'right/' ] as $variant_prefix ) {
                if ( strpos( $name, $variant_prefix ) === 0 ) {
                    $stripped = substr( $name, strlen( $variant_prefix ) );
                    if ( in_array( $stripped, $known, true ) ) {
                        return $stripped;
                    }
                }
            }
        }
    }

    ## /etc/localtime is a regular file (not a symlink): readlink() above
    ## returned false, and there is no path string to extract a name from
    ## at all. The only way left to identify the zone is by content: every
    ## real zoneinfo file for a given zone is byte-identical across a
    ## distribution, so an exact match against the installed tree is
    ## reliable, not a guess -- not cheap (hundreds of files), but this
    ## runs once per stage1 invocation, never in a hot path.
    if ( is_file( $etc_localtime ) && !is_link( $etc_localtime ) ) {
        $localtime_contents = @file_get_contents( $etc_localtime );
        if ( $localtime_contents !== false && $localtime_contents !== '' ) {
            foreach ( $known as $id ) {
                $candidate = "$zoneinfo_root/$id";
                if ( is_file( $candidate )
                     && @file_get_contents( $candidate ) === $localtime_contents ) {
                    return $id;
                }
            }
        }
    }

    return null;
}

## Appends a PHP statement to a config file's contents, keeping it inside
## the existing PHP block rather than landing it after a closing tag.
## A config.php ending in a
## closing tag is common (every config newinst wrote before mid-2024, plus
## dbinst's own config.php.template) -- blindly appending to EOF lands the
## new statement outside any PHP block, where it prints as literal text
## instead of ever executing, and the variable it was meant to set is never
## actually defined. Shared by every migration that appends a single
## assignment to an existing config file (migrations/4.3.0_common_dir_
## backfill.php and migrations/4.3.0_webinfo_newinst_common_dir_backfill.php),
## so the two can never diverge on this.
function php_append_statement_before_closing_tag( $contents, $statement ) {
    if ( preg_match( '/\?>\s*$/', $contents ) ) {
        return preg_replace( '/\?>\s*$/', $statement . '?>', $contents, 1 );
    }
    return $contents . $statement;
}

function write_logl( $msg, $this_level = 0 ) {
    global $logging_level;
    global $self;
    if ( $logging_level >= $this_level ) {
        echo "{$self}: $msg\n";
    }
}

function timestamp( $msg = "" ) {
    return date( "Y-m-d H:i:s " ) . $msg;
}

function write_logld( $msg, $this_level = 0 ) {
    global $logging_level;
    global $self;
    if ( $logging_level >= $this_level ) {
        echo timestamp() . "{$self}: $msg\n";
    }
}

function db_obj_result( $db_handle, $query, $expectedMultiResult = false, $emptyok = false ) {
    $result = @mysqli_query( $db_handle, $query );

    if ( !$result || ( is_object( $result ) && !$result->num_rows ) ) {
        if ( $result ) {
            # $result->free_result();
        }
        if ( $emptyok ) {
            return false;
        }
        write_logl( "db query failed : $query\ndb query error: " . mysqli_error($db_handle) . "\n" );
        if ( $result ) {
            debug_json( "query result", $result );
        }
        exit;
    }

    if ( is_object( $result ) && $result->num_rows > 1 && !$expectedMultiResult ) {
        write_logl( "WARNING: db query returned " . $result->num_rows . " rows : $query" );
    }    

    if ( $expectedMultiResult ) {
        return $result;
    } else {
        if ( is_object( $result ) ) {
            return mysqli_fetch_object( $result );
        } else {
            return $result;
        }
    }
}

function debug_json( $msg, $json, $debuglevel = 0 ) {
    global $debug;
    global $STDERR;
    if ( $debuglevel > 0 && $debug < $debuglevel ) {
        return;
    }
    fwrite( $STDERR,  "$msg\n" );
    fwrite( $STDERR, json_encode( $json, JSON_PRETTY_PRINT ) );
    fwrite( $STDERR, "\n" );
}

function echo_json( $msg, $json, $debuglevel = 0 ) {
    echo  "$msg\n";
    echo json_encode( $json, JSON_PRETTY_PRINT );
    echo "\n";
}

function run_cmd( $cmd, $die_if_exit = true, $array_result = false ) {
    global $debug;
    if ( isset( $debug ) && $debug ) {
        echo "$cmd\n";
    }
    exec( "$cmd 2>&1", $res, $res_code );
    if ( $die_if_exit && $res_code ) {
        error_exit( "shell command '$cmd' returned result:\n" . implode( "\n", $res ) . "\nand with exit status '$res_code'" );
    }
    if ( !$array_result ) {
        return implode( "\n", $res ) . "\n";
    }
    return $res;
}

## $util_error_log, when a script sets it to an open stream, gets a copy of the message.
function error_exit( $msg ) {
    global $STDERR, $util_error_log;
    ## a progress line left open on a terminal (progress.php) ends first, so the message starts a line
    if ( function_exists( 'progress_line_end' ) ) {
        progress_line_end();
    }
    fwrite( $STDERR, "$msg\nTerminating due to errors.\n" );
    if ( isset( $util_error_log ) && is_resource( $util_error_log ) ) {
        fwrite( $util_error_log, "$msg\nTerminating due to errors.\n" );
    }
    exit(-1);
}

## A name a person's PAM account may have: the same shape as the LIMS accepts (us3_pam_name_ok), and no service account.
function pam_name_usable( $name ) {
    $name = (string) $name;
    if ( !preg_match( '/^[A-Za-z0-9][A-Za-z0-9._@+|-]*$/', $name ) || strlen( $name ) > 63 ) {
        return false;
    }
    $lower = strtolower( $name );
    if ( in_array( $lower, [ 'root', 'mysql', 'mariadb.sys', 'us3php', 'gfac', 'lims3_admin', 'limsadmin', 'grants', 'superuser',
                             'new_us3user', 'us3_notice', 'public' ], true ) ) {
        return false;
    }
    return !preg_match( '/_(web|sec|user)$/', $lower ) && !is_system_user( $name );
}

## A database/table identifier cannot be bound as a prepared-statement
## placeholder the way a value can, so code that has to interpolate one
## into SQL (SHOW TABLES IN, a dbname.table prefix, ...) checks it against
## this whitelist first instead. Deliberately permissive of what a real
## MySQL identifier allows (a leading digit, for one) and restrictive only
## of what would let the interpolated text escape the identifier position
## it is placed in.
function is_sql_identifier( $value ) {
    return is_string( $value ) && preg_match( '/^[A-Za-z0-9_$]+$/', $value ) === 1;
}

## A cluster_details[...]['localhost'] flag, parsed the same way a human
## reads it, matching
## remote_exec::is_local()'s fix for the identical mistake: a bare PHP bool
## is trusted as-is, but plain `!empty()`/`!` treats the STRING 'false' as
## truthy (PHP only treats an empty string/'0' as falsy), so a config
## written as 'localhost' => 'false' -- an easy mistake, since every other
## boolean-ish setting in the template is a bare true/false, not a quoted
## one -- was silently read as local.
function cluster_entry_is_local( $localhost ) {
    return is_string( $localhost ) ? filter_var( $localhost, FILTER_VALIDATE_BOOLEAN ) : (bool) $localhost;
}

## The directory a job's script changed into before it ran: the last "cd" line, which common's
## submit_slurm.php writes after the cluster's env_script_lines, recorded in
## HPCAnalysisResult.jobfile. A remote job's is <workdir>/ultrascan/<submitting host>/<database>-<request>
## (ultrascan-tickets#1422). null for a script without one. gridctl's cleanup.php reads it the same
## way; submission accepts only letters, digits, '.', '_', '-' and '/' in it.
function job_dir_from_script( $script ) {
    if ( !preg_match_all( '#^cd ([A-Za-z0-9._/-]+)$#m', (string) $script, $m ) ) {
        return null;
    }
    return end( $m[ 1 ] );
}

## The name --copyrun files a test copy under: listen-config.php's $host_name, which uslims_domain_info.php
## checks against the instances' $org_site, lowercased. '' when it is unset, still the template's
## placeholder, or not a host name: the same rule common's submit_slurm.php applies to $org_site's host.
function test_copy_host( $host_name ) {
    $host = strtolower( trim( (string) $host_name ) );
    if ( $host === '' || strpos( $host, 'change-me' ) !== false ) {
        return '';
    }
    return preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\z/', $host ) ? $host : '';
}

## global_config.php for a listen-config $class_dir, found by name from its parent, so a $class_dir
## that no longer exists (a 4.2.0 config's common/class_local/ after common moves to 4.3.0) still
## finds it; "$class_dir/../" does not resolve through a missing directory.
function global_config_for_class_dir( $class_dir ) {
    return dirname( rtrim( (string) $class_dir, '/' ) ) . '/global_config.php';
}

## Fatal, for code with no sensible way to skip and keep going (a CLI
## option value, one explicit target). A per-instance loop over several
## dbinstances should call is_sql_identifier() itself instead and report-
## and-continue, so one malformed name does not stop every instance after it.
function sql_identifier_or_die( $value, $what = 'database name' ) {
    if ( !is_sql_identifier( $value ) ) {
        error_exit( "not a valid $what: " . var_export( $value, true ) );
    }
    return $value;
}

## Run a command, keeping its stderr separate from its stdout. Returns
## [ stdout, stderr, exit status ] so a caller can report why a command
## failed rather than only that it produced nothing.
function capture( $cmd ) {
    $errfile = tempnam( sys_get_temp_dir(), 'us3up' );
    if ( $errfile === false ) {
        error_exit( "could not create a temporary file" );
    }
    $lines = [];
    ## The subshell keeps the redirect over the whole command: "a; b 2>f" would
    ## otherwise redirect only b, letting a's stderr reach the terminal.
    exec( '( ' . $cmd . ' ) 2>' . escapeshellarg( $errfile ), $lines, $rc );
    $err = trim( (string) @file_get_contents( $errfile ) );
    @unlink( $errfile );
    return [ implode( "\n", $lines ), $err, $rc ];
}

## The account a PHP-FPM pool runs as, [ user, group ], from the first pool file that sets a user ('' for what it
## leaves unset). The roles run user us3, group apache: the process holds the pool's group, not the user's primary one.
function php_fpm_pool_account( array $pool_files ) {
    foreach ( $pool_files as $pool ) {
        $text = (string) @file_get_contents( $pool );
        if ( preg_match( '/^[ \t]*user[ \t]*=[ \t]*(\S+)/m', $text, $u ) ) {
            return [ $u[ 1 ], preg_match( '/^[ \t]*group[ \t]*=[ \t]*(\S+)/m', $text, $g ) ? $g[ 1 ] : '' ];
        }
    }
    return [ '', '' ];
}

## Variables a PHP config file defines, read in a separate process so that an
## old config's own helper functions cannot clash with utility.php's.
## $why is set to the reason when the file cannot be read.
##
## A base+overlay config (dbinst's own contract -- uslims_domain_info.php's
## base_class_dir()/instance_overlay() read it the same way) defines no
## plain variables at all: it returns an array shaped
## [ 'values' => [ 'dbname' => ..., ... ] ]. get_defined_vars() alone sees
## nothing for one, so this also captures the include's own return value
## and falls back to its 'values' when the plain-variable capture came back
## empty -- every other caller's config.php/global_config.php/etc. has no
## top-level return at all, so this fallback never triggers for them.
function config_vars( $file, &$why = null ) {
    $code = 'ob_start(); $__returned = include ' . var_export( $file, true ) . '; ob_end_clean();'
          . ' $v = array_filter( get_defined_vars(), function ( $k ) { return $k[ 0 ] !== "_" && $k !== "GLOBALS"; },'
          . ' ARRAY_FILTER_USE_KEY ); unset( $v["argv"], $v["argc"] );'
          . ' if ( empty( $v ) && is_array( $__returned ) && isset( $__returned[ "values" ] )'
          . '      && is_array( $__returned[ "values" ] ) ) { $v = $__returned[ "values" ]; }'
          . ' echo json_encode( $v, JSON_PARTIAL_OUTPUT_ON_ERROR );';
    list( $out, $err, $rc ) = capture( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) );
    $vars = json_decode( $out, true );
    if ( is_array( $vars ) ) {
        $why = '';
        return $vars;
    }
    ## Distinguish a fatal in the config, a non-zero exit and unparseable output.
    if ( $err !== '' ) {
        $why = $err;
    } elseif ( $rc !== 0 ) {
        $why = "php exited $rc with no message";
    } else {
        $why = 'the config produced no readable variables: ' . json_last_error_msg();
    }
    return null;
}

## The config tenant database $db is served with: [ 'cfg' => its variables, 'path' => the file
## read, 'source' => how an error names it ], or [ 'error' => why not ]. Its docroot is
## $wwwpath/uslims3/$db; only that directory's config.php is read. A base+overlay config.php
## (dbinst's generated shim, which loads the shared base and the overlay of the instance it names)
## is read from that overlay, as uslims_domain_info.php's instance_overlay() does; the overlay's
## own path is what step 9 of uslims_upgrade.php writes a missing setting back to. The database it
## names must be $db.
function lims_tenant_config( $wwwpath, $us3_home, $db ) {
    $file     = rtrim( $wwwpath, '/' ) . "/uslims3/$db/config.php";
    $contents = is_file( $file ) ? @file_get_contents( $file ) : false;
    if ( $contents === false ) {
        return [ 'error' => "$db: tenant database has no readable config at $file" ];
    }
    $path = $file;
    if ( strpos( $contents, 'us3_dbinst_config_bootstrap' ) !== false ) {
        ## The shim loads the overlay of the instance it names, which need not be its directory's.
        $instance = preg_match( '/^\s*\$lims_instance\s*=\s*\'([A-Za-z0-9_]+)\'\s*;/m', $contents, $m ) ? $m[ 1 ] : $db;
        $overlay  = "$us3_home/lims/etc/config/instances/$instance.php";
        if ( is_file( $overlay ) ) {
            $path = $overlay;
        }
    }
    $source = $path === $file ? $file : "$file (its overlay $path)";
    $cfg    = config_vars( $path, $why );
    if ( $cfg === null
         || !isset( $cfg[ 'dbname' ], $cfg[ 'dbhost' ], $cfg[ 'dbusername' ], $cfg[ 'dbpasswd' ] ) ) {
        return [ 'error' => "$db: could not read database settings from $source"
                          . ( $why !== null && $why !== '' ? " ($why)" : '' ) ];
    }
    if ( (string) $cfg[ 'dbname' ] !== $db ) {
        return [ 'error' => "$db: $source names database '{$cfg['dbname']}', not $db" ];
    }
    return [ 'cfg' => $cfg, 'path' => $path, 'source' => $source ];
}

function echoline( $str = "-", $count = 80, $print = true ) {
    $out = "";
    for ( $i = 0; $i < $count; ++$i ) {
       $out .= $str;
    }
    if ( $print ) {
        echo "$out\n";
    }
    return "$out\n";
}

function headerline( $msg, $str = "=", $count = 80, $print = true ) {
    $out =
        echoline( $str, $count, false )
        . "$msg\n"
        . echoline( $str, $count, false )
        ;
    if ( $print ) {
        echo $out;
    }
    return $out;
}

$warnings       = '';
$warnings_count = 0;
function flush_warnings( $msg = NULL ) {
    global $warnings;
    global $warnings_count;
    if ( strlen( $warnings ) ) {
        echo $warnings;
        $warnings_count += count( explode( "\n", trim( $warnings ) ) );
        echoline();
        $warnings = '';
        return true;
    } else {
        if ( $msg ) {
            echo "$msg\n";
        }
        return false;
    }
}

function warnings_summary( $msg = NULL ) {
    global $warnings_count;
    return $warnings_count ? "Warnings generated $warnings_count\n" : "";
}

$errors = '';
function flush_errors_exit() {
    global $errors;
    if ( strlen( $errors ) ) {
        error_exit( $errors );
    }
}

function get_yn_answer( $question, $quit_if_no = false ) {
    global $STDERR;
    echoline( '=' );
    do {
        $answer = readline( "$question (y or n) : " );
    } while ( $answer != "y" && $answer != "n" );
    if ( $quit_if_no && $answer == "n" ) {
        fwrite( $STDERR, "Terminated by user response.\n" );
        exit(-1);
    }
    return $answer == "y";
}

$util_backup_dir = "";

function backup_dir_init( $dir = "backup" ) {
    global $util_backup_dir;
    ## -pid<pid> too, not just the timestamp: two runs within
    ## the same second (ran: back-to-back --activate invocations) used to
    ## collide on one directory -- mkdir() for the second run failed
    ## silently (no @ here, but nothing checks its return either), and
    ## is_dir() right after still passed because the first run's directory
    ## was already there, so the second run's backup_file() calls silently
    ## shared it. A file both runs backed up then kept only the second run's
    ## copy, overwriting the first run's original -- exactly what a rollback
    ## later needs. Appending the pid makes the directory name unique per
    ## process regardless of timing.
    $util_backup_dir = "$dir-" . trim( run_cmd( 'date +"%Y%m%d%H%M%S"' ) ) . '-pid' . getmypid();
    if ( !mkdir( $util_backup_dir ) || !is_dir( $util_backup_dir ) ) {
        error_exit( "Could not make backup directory $util_backup_dir" );
    }
}

function backup_file( $filename ) {
    global $util_backup_dir;
    if ( !file_exists( $filename ) ) {
        error_exit( "backup_file : $filename does not exist!" );
    }
    if ( !strlen( $util_backup_dir ) ) {
        backup_dir_init();
    }
    run_cmd( "cp $filename $util_backup_dir" );
    ## Config copies hold database passwords: readable by root only.
    chmod( "$util_backup_dir/" . basename( $filename ), 0600 );
    echo "Original $filename backed up in to $util_backup_dir\n";
}

$newfile_dir = "";

function newfile_dir_init( $dir = "newfile" ) {
    global $newfile_dir;
    $newfile_dir = "$dir-" . trim( run_cmd( 'date +"%Y%m%d%H%M%S"' ) );
    mkdir( $newfile_dir );
    if ( !is_dir( $newfile_dir ) ) {
        error_exit( "Could not make newfile directory $newfile_dir" );
    }
    return $newfile_dir;
}

function newfile_file( $filename, $contents ) {
    global $newfile_dir;
    if ( !strlen( $newfile_dir ) ) {
        newfile_dir_init();
    }
    $outfile = "$newfile_dir/$filename";
    if ( false === file_put_contents( $outfile, $contents ) ) {
        error_exit( "Could not write $outfile" );
    }
    echo "CREATED: New file $outfile\n";
    return $outfile;
}

function is_admin( $must_be_root = true, $as_user = "" ) {
    $user = posix_getpwuid(posix_geteuid())['name'];
    if ( strlen( $as_user ) ) {
        return $user == $as_user;
    }
        
    if ( $user == 'root' ) {
        return true;
    }
    if ( $must_be_root ) {
        return false;
    }

    $groupInfo = posix_getgrnam('wheel');
    if ($groupInfo === false) {
        return false;
    }

    return in_array( $user, $groupInfo['members'] );
}

$db_handle = NULL;

## Whether the connection still answers. mysqli_ping() is deprecated in PHP 8.4;
## a trivial query tells the same on PHP 7.4 through 8.4, in any mysqli_report() mode.
function db_alive( $db_handle ) {
    if ( !( $db_handle instanceof mysqli ) ) {
        return false;
    }
    try {
        $res = @mysqli_query( $db_handle, "SELECT 1" );
    } catch ( mysqli_sql_exception $e ) {
        return false;
    }
    if ( $res instanceof mysqli_result ) {
        mysqli_free_result( $res );
        return true;
    }
    return false;
}

function check_db( $sleep_seconds = 30 ) {
    global $db_handle;
        
    while ( !db_alive( $db_handle ) ) {
        write_logld( "mysql server has gone away" );
        sleep( $sleep_seconds );
        write_logl( "attempting to reconnect" );
        open_db();
        if ( db_alive( $db_handle ) ) {
            write_logl( "reconnected - success" );
        }            
    }
}

function open_db() {
    global $db_handle;
    global $dbhost;
    global $user;
    global $passwd;
    $db_handle = mysqli_connect( $dbhost, $user, $passwd );
    if ( !$db_handle ) {
        write_logl( "could not connect to mysql: $dbhost, $user. exiting\n" );
        exit(-1);
    }
    set_unattended_attribution( $db_handle );
}

## Marks $link's writes to row-versioned instance tables as an unattended dbutils tool's: no person,
## and the tool as the client. Without it, a leftover @US3_ID from a procedure call would be recorded.
function set_unattended_attribution( $link ) {
    $version = trim( (string) @file_get_contents( __DIR__ . '/VERSION' ) );
    $client  = substr( 'dbutils/' . basename( $_SERVER[ 'SCRIPT_NAME' ] ?? 'dbutils', '.php' ) . ( $version !== '' ? " $version" : '' ), 0, 64 );
    return mysqli_query( $link, "SET @US3_ACTING_ID = 0, @US3_ID = NULL, @US3_CLIENT = '" // NOSONAR the one value is escaped
                              . mysqli_real_escape_string( $link, $client ) . "'" );
}    
    
## mysqldump command for the named gfac dispatch tables (uslims_daily_backup.php).
function dispatch_backup_command( $myconf, array $tables, $dumpfile, $logf ) {
    $names = implode( ' ', array_map( 'escapeshellarg', $tables ) );
    return "mysqldump --defaults-file=$myconf --single-transaction --quick -u root gfac $names > "
         . escapeshellarg( $dumpfile ) . " 2>> $logf";
}

## The same database membership used by backup/export. null is an error, not an empty host.
function lims_database_names( $link, $include_global = false, &$error = null ) {
    $error = null;
    $res = mysqli_query( $link, "SHOW DATABASES LIKE 'uslims3_%'" );
    if ( !$res ) {
        $error = 'could not list LIMS databases: ' . mysqli_error( $link );
        return null;
    }
    $names = [];
    while ( $row = mysqli_fetch_row( $res ) ) {
        if ( $row[ 0 ] !== 'uslims3_global' || $include_global ) {
            $names[] = $row[ 0 ];
        }
    }
    mysqli_free_result( $res );
    sort( $names );
    return $names;
}

## Absence is only meaningful with a complete database view. db_config.php is already
## provisioned with the host's root credentials. Do not infer absence from tenant grants.
function lims_inventory_visible( $link ) {
    $res = mysqli_query( $link, 'SHOW GRANTS' );
    if ( !$res ) {
        return false;
    }
    while ( $row = mysqli_fetch_row( $res ) ) {
        if ( preg_match( '/^GRANT (.*?) ON \*\.\* TO /', $row[ 0 ], $m )
             && preg_match( '/(?:^|, )(ALL PRIVILEGES|SHOW DATABASES)(?:,|$)/', $m[ 1 ] ) ) {
            mysqli_free_result( $res );
            return true;
        }
    }
    mysqli_free_result( $res );
    return false;
}

function lims_database_server( $link ) {
    $res = mysqli_query( $link, 'SELECT @@hostname, @@port' );
    if ( !$res ) { return null; }
    $server = mysqli_fetch_row( $res );
    mysqli_free_result( $res );
    return $server;
}

## [ host, port ] of a mysqli host string ("host" or "host:port"); port 3306 when absent.
function lims_db_endpoint( $host ) {
    $host = strtolower( trim( (string) $host ) );
    $port = 3306;
    if ( preg_match( '/^\[(.*)\](?::(\d+))?$/', $host, $m ) ) {
        $host = $m[ 1 ];
        $port = isset( $m[ 2 ] ) ? (int) $m[ 2 ] : 3306;
    } elseif ( substr_count( $host, ':' ) === 1 ) {
        list( $host, $p ) = explode( ':', $host );
        $port = (int) $p;
    }
    return [ $host, $port ];
}

function lims_db_host_is_local( $host ) {
    if ( in_array( $host, [ 'localhost', 'localhost.localdomain', '127.0.0.1', '::1' ], true ) ) {
        return true;
    }
    $self = strtolower( (string) gethostname() );
    if ( $host === $self || strpos( $self, "$host." ) === 0 ) {
        return true;
    }
    $ip = gethostbyname( $host );
    return $ip !== $host && ( strpos( $ip, '127.' ) === 0 || $ip === gethostbyname( $self ) );
}

## Same port, and the same name, the same address, or both this host: the same endpoint, no login needed.
function lims_same_db_endpoint( $a, $b ) {
    list( $ha, $pa ) = lims_db_endpoint( $a );
    list( $hb, $pb ) = lims_db_endpoint( $b );
    if ( $pa !== $pb ) {
        return false;
    }
    if ( $ha === $hb || ( lims_db_host_is_local( $ha ) && lims_db_host_is_local( $hb ) ) ) {
        return true;
    }
    $ia = gethostbyname( $ha );
    return filter_var( $ia, FILTER_VALIDATE_IP ) && $ia === gethostbyname( $hb );
}

## '' when $cfg names the inventory server $inventory_host (whose @@hostname and @@port are $server),
## else why not. A config naming another endpoint is checked with that config's own account, never
## db_config.php's, rather than treating an unreachable remote server as a deleted database.
function lims_tenant_server_problem( array $cfg, $inventory_host, $server ) {
    if ( lims_same_db_endpoint( $cfg[ 'dbhost' ], $inventory_host ) ) {
        return '';
    }
    $other = @mysqli_connect( $cfg[ 'dbhost' ], $cfg[ 'dbusername' ], $cfg[ 'dbpasswd' ] );
    $why   = $other ? '' : mysqli_connect_error();
    $same  = $other && $server !== null && lims_database_server( $other ) === $server;
    if ( $other ) {
        mysqli_close( $other );
    }
    return $same ? '' : "names database server " . $cfg[ 'dbhost' ] . ", which cannot be verified as the inventory server "
                      . $inventory_host . ( $why !== '' ? " ($why)" : ' (a different server answered)' );
}

## The host's LIMS instances, read with the existing dbutils account. No grants, prompts or writes.
## The tenants are exactly the uslims3_% databases on db_config.php's server (lims_database_names(),
## as existing_dbs() uses), with a complete database view. Each is served from $wwwpath/uslims3/<dbname>,
## whose config.php must resolve to that database on that server (lims_tenant_config()); one that
## does not is an error naming the database and the path. Nothing else under uslims3/ is read as
## a tenant. Used by uslims_upgrade.php and its migrations, migrate_people_audit_utc.php,
## uslims_git_info.php, uslims_domain_info.php, uslims_clusters.php and dbmigrate stage2.
##
## Returns, each tenant keyed by its database name:
##   'databases'    the tenant databases;
##   'configs'      [ db => config variables ] and 'paths' [ db => the file read ] and
##                  'dirs' [ db => docroot ], for each tenant whose config resolves to it;
##   'problems'     [ db => error ] and 'problem_dirs' [ docroot, ... ], for each one whose doesn't;
##   'errors'       every problem, a membership that can't be read included;
##   'host_configs' [ label => [ 'path', 'cfg' ] ]: webinfo's ('default', uslims3/config.php) and
##                  newinst's ('uslims3_newlims') own config.php, which name newus3, dbutils'
##                  registry database (uslims_dbs.php, uslims_domain_info.php, uslims_db_stash.php,
##                  ... read newus3.metadata/.people by that name), not a tenant;
##                  'host_dirs' [ label => dir ] their checkouts, newinst's also before its config exists;
##   'membership_known' whether the database list could be read.
function lims_instance_inventory( $wwwpath, $us3_home, $db_config ) {
    ## Failures are reported in the result, whatever the caller's mysqli report mode.
    $driver = new mysqli_driver();
    $report_mode = $driver->report_mode;
    mysqli_report( MYSQLI_REPORT_OFF );
    try {
        return lims_instance_inventory_read( $wwwpath, $us3_home, $db_config );
    } finally {
        mysqli_report( $report_mode );
    }
}

function lims_instance_inventory_read( $wwwpath, $us3_home, $db_config ) {
    $result = [ 'databases' => [], 'configs' => [], 'paths' => [], 'dirs' => [], 'problems' => [],
                'problem_dirs' => [], 'errors' => [], 'host_configs' => [], 'host_dirs' => [],
                'membership_known' => false ];
    $login = config_vars( $db_config );
    if ( !isset( $login[ 'dbhost' ], $login[ 'user' ], $login[ 'passwd' ] ) ) {
        $result[ 'errors' ][] = "cannot read inventory credentials from $db_config; use the existing dbutils configuration";
        return $result;
    }
    $link = @mysqli_connect( $login[ 'dbhost' ], $login[ 'user' ], $login[ 'passwd' ] );
    if ( !$link ) {
        $result[ 'errors' ][] = "cannot connect to the inventory server " . $login[ 'dbhost' ] . " from $db_config ("
                              . mysqli_connect_error() . "); instance membership is unknown";
        return $result;
    }
    try {
        if ( !lims_inventory_visible( $link ) ) {
            $result[ 'errors' ][] = "$db_config: inventory account needs an existing complete database view (global SHOW DATABASES or ALL PRIVILEGES); instance membership is unknown";
            return $result;
        }
        $databases = lims_database_names( $link, false, $error );
        if ( $databases === null ) {
            $result[ 'errors' ][] = $error;
            return $result;
        }
        $result[ 'databases' ]        = $databases;
        $result[ 'membership_known' ] = true;
        $root   = rtrim( $wwwpath, '/' ) . '/uslims3';
        $server = lims_database_server( $link );
        foreach ( $databases as $db ) {
            $tenant = lims_tenant_config( $wwwpath, $us3_home, $db );
            if ( !isset( $tenant[ 'error' ] ) ) {
                $problem = lims_tenant_server_problem( $tenant[ 'cfg' ], $login[ 'dbhost' ], $server );
                if ( $problem !== '' ) {
                    $tenant = [ 'error' => "$db: " . $tenant[ 'source' ] . " $problem" ];
                }
            }
            if ( isset( $tenant[ 'error' ] ) ) {
                $result[ 'problems' ][ $db ] = $tenant[ 'error' ] . "; restore or correct its docroot and config";
                $result[ 'errors' ][]        = $result[ 'problems' ][ $db ];
                $result[ 'problem_dirs' ][]  = "$root/$db";
                continue;
            }
            $result[ 'configs' ][ $db ] = $tenant[ 'cfg' ];
            $result[ 'paths' ][ $db ]   = $tenant[ 'path' ];
            $result[ 'dirs' ][ $db ]    = "$root/$db";
        }
        foreach ( [ 'default' => $root, 'uslims3_newlims' => "$root/uslims3_newlims" ] as $label => $dir ) {
            $cfg = is_file( "$dir/config.php" ) ? config_vars( "$dir/config.php" ) : null;
            if ( isset( $cfg[ 'dbname' ], $cfg[ 'dbhost' ], $cfg[ 'dbusername' ], $cfg[ 'dbpasswd' ] )
                 && strcasecmp( $cfg[ 'dbname' ], 'newus3' ) === 0 ) {
                $result[ 'host_configs' ][ $label ] = [ 'path' => "$dir/config.php", 'cfg' => $cfg ];
                $result[ 'host_dirs' ][ $label ]    = $dir;
            }
        }
        ## The standard newinst checkout is a host component even before its config
        ## has been generated. Keep its version check independent of tenant membership.
        if ( is_dir( "$root/uslims3_newlims" ) && !isset( $result[ 'dirs' ][ 'uslims3_newlims' ] ) ) {
            $result[ 'host_dirs' ][ 'uslims3_newlims' ] = "$root/uslims3_newlims";
        }
        return $result;
    } finally {
        mysqli_close( $link );
    }
}

function existing_dbs( $include_global = false ) {
    global $db_handle;
    if ( $db_handle === NULL ) {
        open_db();
    }
    $names = lims_database_names( $db_handle, $include_global, $error );
    if ( $names === null ) {
        write_logl( "$error\n" );
        exit( 1 );
    }
    return $names;
}

function existing_stash_dbs() {
    global $db_handle;
    if ( $db_handle === NULL ) {
        open_db();
    }
    $res = db_obj_result( $db_handle, "show databases like 'stash_%'", true, true );
    $existing_dbs = [];
    if ( $res ) {
        while( $row = mysqli_fetch_array($res) ) {
            $this_db = (string)$row[0];
            $existing_dbs[] = $this_db;
        }
    }
    return $existing_dbs;
}

function boolstr( $val, $truestr = "True", $falsestr = "" ) {
    return $val ? $truestr : $falsestr;
}

function tempdir( $dir = NULL, $prefix = NULL ) {
    $template = "{$prefix}XXXXXX";
    if ( $dir && is_dir($dir) ) {
        $tmpdir = "--tmpdir=$dir";
    } else {
        $tmpdir = '--tmpdir=' . sys_get_temp_dir();
    }
    return exec( "mktemp -d $tmpdir $template" );
}

function file_perms_must_be( $file, $least_restrictive = "600" ) {
    $least_restrictive = octdec( $least_restrictive );
    if ( !file_exists( $file ) ) {
        error_exit( "file permissions check: file '$file' does not exist" );
    }
    $perms = fileperms( $file ) & octdec( "777" );
    $remainder = ( $perms | $least_restrictive ) - $least_restrictive;
    if ( $remainder ) {
        error_exit( sprintf( "Permissions on '$file' are too lenient, fix with:\nchmod %o $file", $least_restrictive ) );
    }
    return;
}

function get_slurm_cores( $cores = 4, $slurmconf = "/etc/slurm/slurm.conf" ) {
    if ( !file_exists( $slurmconf ) ) {
        return $cores;
    }
    $res = run_cmd( 'grep -e "^\s*NodeName\s*=\\s*localhost" ' . $slurmconf, false );
    preg_match( '/Procs=(\d+)\s/', $res, $matches );
    if ( count( $matches ) != 2 ) {
        return $cores;
    }
    
    return intval( $matches[1] * 2 );
}

/**
 * Generates a Universally Unique IDentifier, version 4.
 *
 * RFC 4122 (http://www.ietf.org/rfc/rfc4122.txt) defines a special type of Globally
 * Unique IDentifiers (GUID), as well as several methods for producing them. One
 * such method, described in section 4.4, is based on truly random or pseudo-random
 * number generators, and is therefore implementable in a language like PHP.
 *
 * We choose to produce pseudo-random numbers with the Mersenne Twister, and to always
 * limit single generated numbers to 16 bits (ie. the decimal value 65535). That is
 * because, even on 32-bit systems, PHP's RAND_MAX will often be the maximum *signed*
 * value, with only the equivalent of 31 significant bits. Producing two 16-bit random
 * numbers to make up a 32-bit one is less efficient, but guarantees that all 32 bits
 * are random.
 *
 * The algorithm for version 4 UUIDs (ie. those based on random number generators)
 * states that all 128 bits separated into the various fields (32 bits, 16 bits, 16 bits,
 * 8 bits and 8 bits, 48 bits) should be random, except : (a) the version number should
 * be the last 4 bits in the 3rd field, and (b) bits 6 and 7 of the 4th field should
 * be 01. We try to conform to that definition as efficiently as possible, generating
 * smaller values where possible, and minimizing the number of base conversions.
 *
 * @copyright   Copyright (c) CFD Labs, 2006. This function may be used freely for
 *              any purpose ; it is distributed without any form of warranty whatsoever.
 * @author      David Holmes <dholmes@cfdsoftware.net>
 *
 * @return  string  A UUID, made up of 32 hex digits and 4 hyphens.
 */

function uuid() {
   
    // The field names refer to RFC 4122 section 4.1.2

    return sprintf('%04x%04x-%04x-%03x4-%04x-%04x%04x%04x',
        mt_rand(0, 65535), mt_rand(0, 65535), // 32 bits for "time_low"
        mt_rand(0, 65535), // 16 bits for "time_mid"
        mt_rand(0, 4095),  // 12 bits before the 0100 of (version) 4 for "time_hi_and_version"
        bindec(substr_replace(sprintf('%016b', mt_rand(0, 65535)), '01', 6, 2)),
            // 8 bits, the last two of which (positions 6 and 7) are 01, for "clk_seq_hi_res"
            // (hence, the 2nd hex digit after the 3rd hyphen can only be 1, 5, 9 or d)
            // 8 bits for "clk_seq_low"
        mt_rand(0, 65535), mt_rand(0, 65535), mt_rand(0, 65535) // 48 bits for "node" 
    ); 
}

function is_locked( $php ) {
    global $lock_dir;
    if ( !isset( $lock_dir ) ) {
        error_exit( "is_locked(): \$lock_dir is not set" );
    }
    $lock_file        = "$lock_dir/" . basename( $php ) . ".lock";
    $expected_cmdline = basename( $php );
    $isstale = false;

    if ( !file_exists($lock_file) ) {
        # echo "file $lock_file does not exist\n";
        return false;
    }

    if ( is_link($lock_file) ) {
        # echo "is_link(" . $lock_file . ") true\n";
        if ( ( $link = readlink( $lock_file ) ) === FALSE ) {
            $isstale = true;
            # echo "is stale 1\n";
        }
    } else {
        $isstale = true;
        # echo "is stale 2\n";
    }
    #    echo "tryLock() 2\n";

    if ( !$isstale && is_dir( $link ) ) {
        # make sure the cmdline exists & matches expected
        $cmdline_file = $link . "/cmdline";
        echo "cmdline_file = $cmdline_file\n";
        if ( ($cmdline = file_get_contents( $cmdline_file )) === FALSE ) {
            # echo "could not get contents of $cmdline_file\n";
            $isstale = true;
            # echo "is stale 3\n";
        } else {
            # remove nulls
            $cmdline = str_replace("\0", "", $cmdline);
            if ( strpos( $cmdline, $expected_cmdline ) === false ) {
                # echo "unexpected contents of $cmdline_file\n";
                $isstale = true;
                # echo "is stale 4 \n";
            }
        }
    }
    #    echo "tryLock() 3\n";

    if (is_link($lock_file) && !is_dir($lock_file)) {
        $isstale = true;
    }
    
    return !$isstale;
}

$dt_store_array = [];

function dt_duration_minutes ( $datetime_start, $datetime_end ) {
    return ($datetime_end->getTimestamp() - $datetime_start->getTimestamp()) / 60;
}

function dt_now () {
    return new DateTime( "now" );
}

function dt_store_now( $name ) {
    global $dt_store_array;
    $dt_store_array[ $name ] = dt_now();
}

function dt_store_get( $name ) {
    global $dt_store_array;
    if ( !array_key_exists( $name, $dt_store_array ) ) {
        error_exit( "dt_store_get() : \$dt_array does not contain key '$name'" );
    }
    return $dt_store_array[ $name ];
}

function dt_store_get_printable( $name ) {
    $dt = dt_store_get( $name );
    return $dt->format( DATE_ATOM );
}

function dt_store_duration( $name_start, $name_end ) {
    return sprintf( "%.2f", dt_duration_minutes( dt_store_get( $name_start ), dt_store_get( $name_end ) ) );
}

function dhms_from_minutes( $time ) {
    $res = '';
    $days  =  floor( $time / (24 * 60) );
    $time  -= $days * 24 * 60;
    $hours =  floor( $time / 60 );
    $time  -= $hours * 60;

    if ( $days ) {
        return sprintf( "%sd %sh %.2fm", $days, $hours, $time );
    }
    if ( $hours ) {
        return sprintf( "%sh %.2fm", $hours, $time );
    }
    return sprintf( "%.2fm", $time );
}

function backup_rsync_email_headers() {
    global $backup_host;
    global $backup_user;
    global $backup_email_address;

    $headers  = 
        "From: backups $backup_host<$backup_user@$backup_host>\r\n"
        . "Reply-To: $backup_email_address\r\n"
        ;

    return $headers;
}

function backup_rsync_failure( $msg ) {
    global $backup_email_reports;
    global $backup_email_address;
    global $backup_host;
    global $backup_logs;
    global $date;
    if ( !$backup_email_reports ) {
        error_exit( $msg );
    }
    $emaillog = "$backup_logs/summary-ERRORS-$date.txt";
    file_put_contents( $emaillog, $msg );
    if ( !mail( 
               $backup_email_address
               ,"BACKUP ERRORS for $backup_host"
               ,$msg
               ,backup_rsync_email_headers()
              )
       ) {
        error_exit( $msg . "\nemail notification also failed" );
    }
    error_exit( $msg );
}
    
function backup_rsync_run_cmd( $cmd, $die_if_exit = true ) {
    global $debug;
    if ( isset( $debug ) && $debug ) {
        echo "$cmd\n";
    }
    exec( "$cmd 2>&1", $res, $res_code );
    if ( $die_if_exit && $res_code ) {
        backup_rsync_failure( "shell command '$cmd' returned result:\n" . implode( "\n", $res ) . "\nand with exit status '$res_code'" );
    }
    return implode( "\n", $res ) . "\n";
}

function debug_echo ( $s, $debuglevel = 1 ) {
    global $debug;
    if ( !$debug || $debug < $debuglevel ) {
        return;
    }
    echo "$s\n";
}
    
function fix_single_quote( $str, $rplc = "" ) {
    return str_replace( "'", $rplc, $str );
}

## $s as one word of a command printed for an operator to run: as it is when the shell reads it as
## itself, else single-quoted (escapeshellarg), so a path or name with a space or quote still works.
function shell_word( $s ) {
    $s = (string) $s;
    return preg_match( '#^[A-Za-z0-9_@%+=:,./-]+$#', $s ) ? $s : escapeshellarg( $s );
}

## squash an object
## credit https://gist.github.com/woganmay/9a98dda059246bca664c

function squash($array, $prefix = '') {
    $flat = array();
    $sep = ".";
    
    if (!is_array($array)) $array = (array)$array;
    
    foreach($array as $key => $value)
    {
        $_key = ltrim($prefix.$sep.$key, ".");
        
        if (is_array($value) || is_object($value))
        {
            // Iterate this one too
            $flat = array_merge($flat, squash($value, $_key));
        }
        else
        {
            $flat[$_key] = $value;
        }
    }

    return $flat;
}

# A 4.2.0 host's people_audit.created_at was written from the column's own
# DEFAULT CURRENT_TIMESTAMP, which is the writing connection's session time
# zone -- not necessarily UTC. 4.3.0's write_audit_row() writes
# UTC_TIMESTAMP() explicitly instead, so any dbinstance that predates that
# fix is still carrying some or all of its people_audit rows in whatever
# local zone the writing host's MySQL session used.
#
# Shared by dbupgrade/stage2_import_dbinsts.php (a 4.2.0 dbinstance
# imported wholesale onto a new host -- every row predates the fix the
# first time this runs) and uslims_upgrade.php's in-place path (the same
# dbinstance, upgraded where it already runs -- some rows may already be
# correct UTC, written by 4.3.0 itself, if the fix has already deployed
# here before this script has). Idempotent via a marker table written
# inside the dbinstance itself (not metadata, not a file) so it is correct
# either way and travels automatically with any future export/import of
# this same dbinstance.
## Tables dbutils writes directly into a dbinstance's own schema as part
## of the people_audit UTC migration, rather than anything us3.sql defines
## or any dbinstance-to-dbinstance export/import is meant to carry a
## structural diff over. Shared here so table_record_counts.php,
## uslims_db_schemas.php and uslims_table_diffs.php all agree on what to
## leave out of a record-count listing, a schema comparison, or an
## --only-extras export filter -- without this, each of those saw a
## migrated dbinstance as carrying an unexpected extra table.
function dbutils_owned_tables() {
    return [ '_dbutils_people_audit_utc_migrated', '_dbutils_people_audit_utc_boundary', ...instance_local_markers() ];
}

## These describe the destination schema and accounts. Only the UTC markers travel with the data.
function instance_local_markers() {
    return [ '_dbutils_row_versions', '_dbutils_token_accounts', '_dbutils_web_account' ];
}

function instance_export_exclusions( $db ) {
    sql_identifier_or_die( $db );
    $options = '';
    foreach ( instance_local_markers() as $marker ) {
        $options .= " --ignore-table=$db.$marker";
    }
    return $options;
}

## Per-instance dispatch tables (us3_sql us3_dispatch.sql); a schema_rev#.sql
## older than 4.3.0 lacks them, but their rows must move with the instance.
function dispatch_tables_newer_than_schema_revs() {
    return [ 'dispatch_request', 'dispatch_attempt', 'dispatch_event' ];
}

## dbmigrate exports the instance data except local markers. A table an older schema_rev#.sql lacks
## may be one the new host's us3.sql defines, and stage3 refuses, before anything is
## created, a dump with a table its us3.sql does not define.
function dbmigrate_export_command( $db, $dumpfile ) {
    sql_identifier_or_die( $db );
    ## No triggers: the importer loads them after the data and the counter reset.
    return "mysqldump --defaults-file=my.cnf -u root --default-character-set=utf8mb4 --no-create-info --complete-insert --skip-triggers"
         . instance_export_exclusions( $db ) . " " . escapeshellarg( $db ) . " > "
         . escapeshellarg( $dumpfile );
}

## The note naming the tables an older schema file lacks, or '' when there are none.
function dbmigrate_extra_tables_note( $db, $schema_rev, array $extras ) {
    if ( !$extras ) {
        return '';
    }
    return "NOTE : " . count( $extras ) . " tables in $db are not in schema_rev$schema_rev.sql and are exported too;"
         . " stage3 checks them against the new host's us3.sql: " . implode( ' ', $extras ) . "\n";
}

## gfac.analysis rows: unfinished (every row, since a finished cleanup deletes its row, whatever the status
## says), of which stranded (ended on the cluster, or at a status no live job holds; a monitor still has to close
## it out). null when unreadable.
function analysis_row_counts( $gdb, $schema = 'gfac' ) {
    sql_identifier_or_die( $schema );
    $res = mysqli_query( $gdb, "SELECT COUNT(*) AS unfinished," // NOSONAR $schema is validated above
        . " SUM( " . analysis_stranded_condition() . " ) AS stranded FROM $schema.analysis" );
    $row = $res ? mysqli_fetch_assoc( $res ) : null;
    if ( !$row ) {
        return null;
    }
    return [ 'unfinished' => (int) $row[ 'unfinished' ], 'stranded' => (int) $row[ 'stranded' ] ];
}

function analysis_stranded_condition() {
    return "status IN ( 'COMPLETE', 'SUBMIT_TIMEOUT', 'RUN_TIMEOUT', 'DATA_TIMEOUT',"
         . " 'CANCELLED', 'CANCELED', 'FAILED', 'FAILED_DATA', 'ERROR' )";
}

## The stranded rows, or all rows, for a refusal to name; null when unreadable.
function analysis_stranded_rows( $gdb, $schema = 'gfac', $limit = 20, $stranded_only = true ) {
    sql_identifier_or_die( $schema );
    $res = mysqli_query( $gdb, "SELECT * FROM $schema.analysis" // NOSONAR $schema is validated above
        . ( $stranded_only ? " WHERE " . analysis_stranded_condition() : '' ) . " ORDER BY id LIMIT " . (int) $limit );
    return $res ? mysqli_fetch_all( $res, MYSQLI_ASSOC ) : null;
}

## The request column's ALTER, for an account with ALTER on gfac; needs no idle host.
function gfac_analysis_request_id_alter( $db = 'gfac' ) {
    return "ALTER TABLE `$db`.analysis ADD COLUMN HPCAnalysisRequestID int(11) DEFAULT NULL AFTER us3_db";
}

## The ALTER as an operator types it.
function gfac_analysis_request_id_alter_command() {
    return "mysql -u root -p -e '" . gfac_analysis_request_id_alter() . "'";
}

## Whether gridctl moved to this release before its jobs finished: its code is here, listen-config.php not yet converted.
function gridctl_moved_early( $us3bin ) {
    if ( !is_file( "$us3bin/gridctl_bootstrap.php" ) && !is_file( "$us3bin/gridctl/gridctl_bootstrap.php" ) ) {
        return false;
    }
    $text = @file_get_contents( "$us3bin/listen-config.php" );
    return $text !== false
        && ( !preg_match( '/^\s*\$listen_config_version\s*=\s*(\d+)/m', $text, $m ) || (int) $m[ 1 ] < 2 );
}

## How to get back the code that started unfinished jobs, on a release host or one tracking main.
function prior_code_checkout( $what = 'them' ) {
    return "check out the code that started $what in gridctl and common (the release tag, or on a host that"
         . " tracks main the commit each was on before the pull, which git reflog in each checkout lists)";
}

## Step 3's recovery after an early move, as every listing and refusal prints it.
function gridctl_early_move_recovery() {
    return "gridctl moved to the new release before these jobs finished, and it can't finish them: "
         . prior_code_checkout() . ", run php uslims_jobs.php --restart as us3,"
         . " and repeat php uslims_jobs.php --busy until it lists only jobs it says no job monitor takes. Then move both back."
         . " Close no other job before that";
}

## What becomes of a job of a refused instance name; $id is its gfac.analysis row, or null for each row.
## $early: gridctl moved early; its recovery can't finish these jobs either.
function refused_instance_job_guidance( $id = null, $early = false ) {
    return "no job monitor takes jobs of an instance with this name, in 4.2.0 or in this release, and nothing imports"
         . " their results, which stay at the cluster. As us3, php uslims_jobs.php --close-job " . ( $id === null ? '<id>' : (int) $id )
         . " --reqid 0 removes the row, importing nothing and telling nobody"
         . ( $early ? "; the recovery for gridctl's early move doesn't finish these jobs, so close them without waiting for it" : '' );
}

## Instance databases whose names this release's job monitor refuses; null when unreadable.
function refused_instance_names( $link ) {
    ## BINARY: the monitor's own match is case-sensitive.
    $res = mysqli_query( $link, "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE 'uslims3\\_%'"
        . " AND CAST( SCHEMA_NAME AS BINARY ) NOT REGEXP '^uslims3_[A-Za-z0-9_]*$' ORDER BY SCHEMA_NAME" );
    return $res ? array_column( mysqli_fetch_all( $res ), 0 ) : null;
}

## The retire, as one command run as root: the metadata row's removal, then the drop, only once a complete
## dump is in place. The dump is written beside it first, so a rerun never empties one an earlier run kept.
## The name is quoted for the shell, and given to SQL as hex and as a backquoted identifier.
function refused_instance_retire_command( $name ) {
    $part = escapeshellarg( "$name.sql.part" );
    $sql  = "DELETE FROM newus3.metadata WHERE CAST( dbname AS BINARY ) = X'" . bin2hex( $name ) . "'; DROP DATABASE `"
          . str_replace( '`', '``', $name ) . "`";
    return "mysqldump -u root -p --routines " . escapeshellarg( $name ) . " > $part && grep -q '^-- Dump completed' $part"
         . " && mv $part " . escapeshellarg( "$name.sql" )
         . " && mysql -u root -p -e " . escapeshellarg( $sql );
}

## How to retire such an instance; $dir is its directory, or null when not known.
function refused_instance_retire_steps( $name, $dir ) {
    return "retire it: as root, in a directory that keeps files, run " . refused_instance_retire_command( $name )
         . " (each mysql asks for MariaDB root's password). " . escapeshellarg( "$name.sql" ) . " is its only copy; a backup taken"
         . " after this has none, so keep it. Then move " . ( $dir === null
             ? "its directory (the one under uslims3/ whose config.php names " . escapeshellarg( $name ) . ")"
             : escapeshellarg( $dir ) ) . " out of the web root";
}

## What to do about an instance this release refuses, printed before gridctl and common move.
function refused_instance_remedy( $name, $early = false ) {
    return "instance '$name': this release can't run an instance with this name, so the upgrade can't go on"
         . ( !$early ? " (move gridctl and common only after this is clear)" : '' )
         . ". For its unfinished jobs, if any (each listed below with its id), "
         . refused_instance_job_guidance( null, $early ) . ". Then "
         . refused_instance_retire_steps( $name, null )
         . "; this release has no way to rename it. Then rerun php uslims_jobs.php --busy";
}

## What to do about stranded rows, as a refusal prints it.
function analysis_stranded_remedy() {
    return "If gridctl and common already moved, first " . prior_code_checkout( 'the jobs' ) . "."
         . " Then run php uslims_jobs.php --restart as us3 and let the"
         . " monitors finish, about 10 minutes for a completed job. A monitor can stop after moving a timed-out job on,"
         . " so repeat until the job's status stops changing. php uslims_jobs.php --busy lists each job. For a job no"
         . " monitor can finish, php uslims_jobs.php --close-job <id> as us3 marks its result failed, tells its submitter"
         . " and removes the row. Then rerun";
}

## Dispatch requests in $db that are work in flight for an idle check: queued, waiting, in
## submission, of unknown outcome, or accepted by Slurm but maybe not yet tracked in
## gfac.analysis. MONITORED is left to gfac.analysis and the jobmonitor checks, BLOCKED waits
## for a person with nothing in flight. 0 without the tables, null when unreadable.
## (The worker's own filter, dispatch_worker_busy_instances(), also needs MONITORED and
## BLOCKED requests for its housekeeping; it answers a different question.)
function dispatch_unsettled_requests( $conn, $db ) {
    sql_identifier_or_die( $db );
    $has = schema_query( $conn, "SELECT COUNT(*) FROM information_schema.TABLES"
                         . " WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'dispatch_request'", $db );
    $row = $has ? mysqli_fetch_row( $has ) : null;
    if ( !$row ) {
        return null;
    }
    if ( !(int) $row[ 0 ] ) {
        return 0;
    }
    $res = mysqli_query( $conn, "SELECT COUNT(*) FROM $db.dispatch_request WHERE state IN" // NOSONAR $db is validated above
        . " ( 'PENDING', 'ASSESSING', 'WAITING', 'STAGING', 'SUBMITTING', 'SUBMISSION_UNKNOWN', 'ACCEPTED' )" );
    $row = $res ? mysqli_fetch_row( $res ) : null;
    return $row ? (int) $row[ 0 ] : null;
}

## Unsettled dispatch work in every instance the dispatch worker serves, read as the
## worker reads it (listen-config.php's $user): [ "db: reason", ... ]; empty when settled.
function dispatch_work_in_flight( $link ) {
    if ( !$link ) {
        return [ "dispatch requests could not be read: " . mysqli_connect_error() ];
    }
    $res = mysqli_query( $link, "SELECT TABLE_SCHEMA FROM information_schema.TABLES"
        . " WHERE TABLE_NAME = 'dispatch_request' AND TABLE_SCHEMA LIKE 'uslims3\\_%' ORDER BY TABLE_SCHEMA" );
    if ( !$res ) {
        return [ "dispatch requests could not be read: " . mysqli_error( $link ) ];
    }
    $lines = [];
    foreach ( mysqli_fetch_all( $res ) as [ $db ] ) {
        $n = is_sql_identifier( $db ) ? dispatch_unsettled_requests( $link, $db ) : null;
        if ( $n === null ) {
            $lines[] = "$db: its dispatch requests could not be read";
        } elseif ( $n > 0 ) {
            $lines[] = "$db: $n dispatch request(s) not yet settled";
        }
    }
    return $lines;
}

## A us3_sql file with its SOURCE lines expanded, as the mysql client reads it; null when unreadable.
function sql_file_expanded( $dir, $file ) {
    $text = @file_get_contents( rtrim( $dir, '/' ) . '/' . $file );
    if ( $text === false ) {
        return null;
    }
    $missing = false;
    $text = preg_replace_callback( '/^\s*SOURCE\s+(\S+?)\s*;?\s*$/mi', function ( $m ) use ( $dir, &$missing ) {
        $inner = sql_file_expanded( $dir, $m[ 1 ] );
        $missing = $missing || $inner === null;
        return (string) $inner;
    }, $text );
    return $missing ? null : $text;
}

## The release's stored procedures (us3_procedures.sql and the files it loads) and its row-version
## triggers (us3_row_version_triggers.sql, when the checkout has it), as a checksum.
function release_procedures_checksum( $sql_dir ) {
    $text = sql_file_expanded( $sql_dir, 'us3_procedures.sql' );
    if ( $text === null ) {
        return null;
    }
    $triggers = release_triggers_file( $sql_dir );
    if ( $triggers !== null ) {
        $trigger_text = @file_get_contents( $triggers );
        if ( $trigger_text === false ) {
            return null;
        }
        $text .= $trigger_text;
    }
    return hash( 'sha256', $text );
}

## The us3_sql checkout's row-version triggers file, or null for a checkout from before row versions.
function release_triggers_file( $sql_dir ) {
    $file = rtrim( $sql_dir, '/' ) . '/us3_row_version_triggers.sql';
    return file_exists( $file ) ? $file : null;
}

## The marker recorded in $db when its procedures were last loaded by dbutils; '' when never.
function instance_procedures_checksum( $conn, $db ) {
    sql_identifier_or_die( $db );
    $res = schema_query( $conn, "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ?"
                         . " AND ROUTINE_NAME = '_dbutils_procedures_checksum'", $db );
    $row = $res ? mysqli_fetch_row( $res ) : null;
    if ( !$row || !(int) $row[ 0 ] ) {
        return '';
    }
    $res = mysqli_query( $conn, "SELECT `$db`._dbutils_procedures_checksum()" ); // NOSONAR $db is validated above
    $row = $res ? mysqli_fetch_row( $res ) : null;
    return $row ? (string) $row[ 0 ] : '';
}

## The routines and triggers in $db as they stand (type, name, body), the marker excluded:
## [ "TYPE name" => body ]. A trigger is keyed "TRIGGER name", with its table, timing and event.
function instance_routines( $conn, $db ) {
    $res = schema_query( $conn, "SELECT ROUTINE_TYPE, ROUTINE_NAME, ROUTINE_DEFINITION FROM information_schema.ROUTINES"
                         . " WHERE ROUTINE_SCHEMA = ? AND ROUTINE_NAME <> '_dbutils_procedures_checksum'", $db );
    $out = [];
    while ( $res && ( $row = mysqli_fetch_row( $res ) ) ) {
        $out[ "{$row[0]} {$row[1]}" ] = (string) $row[ 2 ];
    }
    $res = schema_query( $conn, "SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_STATEMENT, SQL_MODE"
                         . " FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?", $db );
    while ( $res && ( $row = mysqli_fetch_row( $res ) ) ) {
        $out[ "TRIGGER {$row[0]}" ] = "{$row[1]} {$row[2]} {$row[3]} {$row[5]}\n{$row[4]}";
    }
    ksort( $out );
    return $out;
}

## The marker for $db's procedures: the release's checksum and a fingerprint of the routines as
## loaded, so a later change to them (a rollback to older procedures) is seen as not this release's.
function instance_procedures_marker( $release_checksum, array $routines ) {
    return $release_checksum . ':' . hash( 'sha256', json_encode( $routines, JSON_INVALID_UTF8_SUBSTITUTE ) );
}

## Record in $db that its routines are the release's in $sql_dir, as load_instance_procedures()
## does, for an import that loaded us3_procedures.sql itself; false when it could not.
function record_instance_procedures_marker( $conn, $db, $sql_dir ) {
    sql_identifier_or_die( $db );
    $release = release_procedures_checksum( $sql_dir );
    if ( $release === null ) {
        return false;
    }
    $marker = instance_procedures_marker( $release, instance_routines( $conn, $db ) );
    return mysqli_query( $conn, "DROP FUNCTION IF EXISTS `$db`._dbutils_procedures_checksum" ) // NOSONAR $db is validated above
        && mysqli_query( $conn, "CREATE FUNCTION `$db`._dbutils_procedures_checksum() RETURNS VARCHAR(160)" // NOSONAR $db is validated above
                              . " DETERMINISTIC RETURN '" . mysqli_real_escape_string( $conn, $marker ) . "'" );
}

## Why loading procedures with functions would fail on this server, or '': with binary logging on
## and log_bin_trust_function_creators off, CREATE FUNCTION needs SUPER, and the file drops each
## routine before creating it.
function procedure_load_blocker( $log_bin, $trust_creators, $has_super ) {
    if ( !(int) $log_bin || (int) $trust_creators || $has_super ) {
        return '';
    }
    return "binary logging is on and log_bin_trust_function_creators is 0, so the instance account cannot"
         . " create functions; set log_bin_trust_function_creators=1 (SET GLOBAL and my.cnf), then rerun";
}

## The password of an instance's restricted web account: the first 32 hex digits of the HMAC-SHA256 of
## "us3-web:<database>" keyed with the instance account's password. Keep it the same as us3_sql's
## tools/web_runtime_account.sh, newinst's makeconfig.php and the playbooks' overlay-web-account.php.
function web_account_password( $db, $instance_password ) {
    return substr( hash_hmac( 'sha256', "us3-web:$db", (string) $instance_password ), 0, 32 );
}

## The derived passwords bind each login to this database and owner. Check all
## three names on both hosts before changing the first one, including on import.
function runtime_accounts_match( $root, $db, $owner, $password ) {
    $stmt = mysqli_prepare( $root, "SELECT 1 FROM mysql.user WHERE Host IN ('localhost','%') AND (
        (User = ? AND NOT (Password <=> PASSWORD(?))) OR
        (User = ? AND NOT (Password <=> PASSWORD(?))) OR
        (User = ? AND NOT (Password <=> PASSWORD(?))) ) LIMIT 1" );
    if ( !$stmt ) {
        return false;
    }
    $web = $owner . '_web';
    $web_pw = web_account_password( $db, $password );
    $tokens = token_overlay_values( $db, $owner, $password );
    $ok = mysqli_stmt_bind_param( $stmt, 'ssssss', $web, $web_pw,
                                 $tokens['lims_token_issuer_user'], $tokens['lims_token_issuer_password'],
                                 $tokens['token_save_user'], $tokens['token_save_password'] )
          && mysqli_stmt_execute( $stmt ) && mysqli_stmt_store_result( $stmt )
          && mysqli_stmt_num_rows( $stmt ) === 0;
    mysqli_stmt_close( $stmt );
    return $ok;
}

## Keep the owner password and generated SQL out of command arguments and logs.
## Match web_runtime_account.sh, using its grant policy and deriving the key in PHP.
function web_account_statements( $sql_dir, $mysql, $db, $dbuser, $password ) {
    sql_identifier_or_die( $db );
    if ( (string) $dbuser === '' || strpbrk( $dbuser, "\r\n\0" ) !== false ) {
        return [];
    }
    $web_user = str_replace( [ '\\', "'" ], [ '\\\\', "''" ], $dbuser . '_web' );
    $tool = escapeshellarg( "$sql_dir/tools/web_runtime_grants.sh" );
    $pw = web_account_password( $db, $password );
    $statements = $grants = [];
    foreach ( [ 'localhost', '%' ] as $host ) {
        $account = "'$web_user'@'$host'";
        $statements[] = "CREATE USER IF NOT EXISTS $account IDENTIFIED BY '$pw';";
        $statements[] = "ALTER USER $account IDENTIFIED BY '$pw';";
        $statements[] = "REVOKE ALL PRIVILEGES, GRANT OPTION FROM $account;";
        list( $out, , $rc ) = capture( 'MYSQL=' . escapeshellarg( $mysql ) . " bash $tool "
                                      . escapeshellarg( $db ) . ' ' . escapeshellarg( $account ) );
        if ( $rc !== 0 || $out === '' ) {
            return [];
        }
        $grants = array_merge( $grants, explode( "\n", $out ) );
    }
    return array_merge( $statements, $grants );
}

function apply_web_account_statements( $root, $statements ) {
    foreach ( $statements as $statement ) {
        try {
            if ( !@mysqli_query( $root, $statement ) ) {
                return false;
            }
        } catch ( mysqli_sql_exception $e ) {
            return false;
        }
    }
    return !empty( $statements );
}

## Only record verified grants on the destination. Both loaders use the same checksum format.
function record_account_grants( $conn, $db, $role, $checksum ) {
    sql_identifier_or_die( $db );
    $tables = [ 'web' => '_dbutils_web_account', 'token' => '_dbutils_token_accounts' ];
    if ( !isset( $tables[$role] ) ) {
        return false;
    }
    $name = "`$db`.`{$tables[$role]}`";
    foreach ( [ "CREATE TABLE IF NOT EXISTS $name ( checksum CHAR(64) NOT NULL )", "DELETE FROM $name" ] as $sql ) {
        $stmt = mysqli_prepare( $conn, $sql );
        if ( !$stmt || !mysqli_stmt_execute( $stmt ) ) {
            return false;
        }
    }
    $stmt = mysqli_prepare( $conn, "INSERT INTO $name (checksum) VALUES (?)" );
    return $stmt && mysqli_stmt_bind_param( $stmt, 's', $checksum ) && mysqli_stmt_execute( $stmt );
}

function token_grant_checksum( $conn, $db, $user, $password ) {
    $statements = token_account_statements( $db, $user, $password, instance_routine_names( $conn, $db, 'PROCEDURE' ),
                                            instance_routine_names( $conn, $db, 'FUNCTION' ) );
    return hash( 'sha256', implode( ";\n", $statements ) );
}

## An import can target a new host or database name. Verify the credentials
## derived for that destination even when MariaDB accepted all the grants.
function restore_instance_accounts( $root, $db, $sql_dir, $mysql, $host, $user, $password ) {
    if ( !runtime_accounts_match( $root, $db, $user, $password ) ) {
        return "cannot verify runtime account ownership for $db; check for a shared owner before retrying";
    }
    $statements = web_account_statements( $sql_dir, $mysql, $db, $user, $password );
    if ( !$statements ) {
        return "cannot generate web grants; check the owner name, mysql connection and tools/web_runtime_grants.sh";
    }
    if ( !apply_web_account_statements( $root, $statements ) ) {
        return "cannot apply web grants, error " . mysqli_errno( $root );
    }
    $error = apply_token_accounts( $root, $db, $user, $password );
    if ( $error !== '' ) {
        return "session token accounts: $error";
    }
    foreach ( [ 'web' => $user . '_web' ] + token_account_names( $user ) as $role => $name ) {
        $pw = $role === 'web' ? web_account_password( $db, $password ) : token_account_password( $role, $db, $password );
        try {
            $probe = @mysqli_connect( $host, $name, $pw, $db );
        } catch ( mysqli_sql_exception $e ) {
            $probe = false;
        }
        if ( !$probe ) {
            return "cannot sign in to $db as $name";
        }
        mysqli_close( $probe );
    }
    if ( !record_account_grants( $root, $db, 'web', hash( 'sha256', implode( "\n", $statements ) ) )
         || !record_account_grants( $root, $db, 'token', token_grant_checksum( $root, $db, $user, $password ) ) ) {
        return "cannot record verified account grants for $db";
    }
    return '';
}

## The sign-in session tables (us3_sql us3_sessions.sql), added in place by instance_token_accounts.
function session_token_tables( $sql_dir ) {
    return array_keys( release_instance_schema( $sql_dir, 'us3_sessions.sql' ) ?? [] );
}

## The two database accounts of sign-in session tokens, named from the instance account's name.
function token_account_names( $dbuser ) {
    return [ 'issuer' => $dbuser . '_tokiss', 'consumer' => $dbuser . '_toksave' ];
}

## Their passwords: the first 32 hex digits of the HMAC-SHA256 of "us3-token-<role>:<database>" keyed with the
## instance account's password, so nothing stores another secret. newinst's create_instance.php derives the same.
function token_account_password( $role, $db, $instance_password ) {
    return substr( hash_hmac( 'sha256', "us3-token-$role:$db", (string) $instance_password ), 0, 32 );
}

## The overlay values that point the issuer and the save executable at their accounts.
function token_overlay_values( $db, $dbuser, $instance_password ) {
    $names = token_account_names( $dbuser );
    return [ 'lims_token_issuer_user'     => $names[ 'issuer' ],
             'lims_token_issuer_password' => token_account_password( 'issuer', $db, $instance_password ),
             'token_save_user'            => $names[ 'consumer' ],
             'token_save_password'        => token_account_password( 'consumer', $db, $instance_password ) ];
}

## Query each installed loader in a fresh process. Loaders share function names,
## and a host can serve more than one version. No account values leave the process.
function account_overlay_supported( $dir ) {
    $loader = "$dir/lib/dbinst_config_loader.php";
    if ( !is_readable( $loader ) ) {
        return false;
    }
    $code = 'require $argv[1]; echo json_encode( us3_dbinst_config_overlay_optional_types() );';
    list( $out, , $rc ) = capture( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' -- ' . escapeshellarg( $loader ) );
    $types = $rc === 0 ? json_decode( $out, true ) : null;
    foreach ( [ 'web_dbusername', 'web_dbpasswd', 'lims_token_issuer_user', 'lims_token_issuer_password',
                'token_save_user', 'token_save_password' ] as $key ) {
        if ( ( $types[$key] ?? null ) !== 'string' ) {
            return false;
        }
    }
    return true;
}

## Each migration needs the latest file, including writes made by earlier steps.
function read_overlay_contract( $path ) {
    if ( !is_string( $path ) || !is_file( $path ) || strpos( (string) file_get_contents( $path ), "'schema_version'" ) === false ) {
        return null;
    }
    ## A fresh interpreter sees changes between migrations and isolates any
    ## variables a hand-edited overlay defines, as config_vars() does.
    $code = 'ob_start(); $data = require_once $argv[1]; ob_end_clean(); echo json_encode( $data, JSON_THROW_ON_ERROR );';
    list( $out, , $rc ) = capture( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' -- ' . escapeshellarg( $path ) );
    if ( $rc !== 0 ) {
        throw new RuntimeException( "Could not load the overlay at $path" );
    }
    return json_decode( $out, true, 512, JSON_THROW_ON_ERROR );
}

## Writes an instance's overlay file (schema_version, instance and values).
function write_overlay_contract( $path, $contract ) {
    write_file( $path, "<?php\n/* Generated configuration; edit the values by hand only as CONFIGURATION.md describes. */\n"
                     . 'return ' . var_export( $contract, true ) . ";\n" );
}

## Puts those values in a base+overlay instance's overlay, mode 0640 at most; a legacy config.php gets a note.
function token_overlay_step( $label, $db, $cfg, $context, $apply ) {
    $path = $context[ 'instance_path' ] ?? null;
    $contract = read_overlay_contract( $path );
    if ( !is_array( $contract ) || !isset( $contract[ 'values' ] ) ) {
        report( 'note', "$label ($db): its configuration is not a base+overlay one; add the token account credentials to it by hand"
                      . " or migrate it with dbinst's tools/migrate_instance_config.php" );
        return;
    }
    $want = token_overlay_values( $db, $cfg[ 'dbusername' ], $cfg[ 'dbpasswd' ] );
    clearstatcache( true, $path );
    $mode = fileperms( $path );
    if ( $mode === false ) {
        report( 'FAIL', "$label ($db): cannot read overlay permissions" );
        return;
    }
    if ( array_intersect_key( $contract[ 'values' ], $want ) == $want && ( $mode & 0137 ) === 0 ) {
        report( 'ok', "$label ($db): the overlay has the token account credentials" );
        return;
    }
    report( 'todo', "$label ($db): put the token account credentials in the overlay" );
    if ( !$apply ) {
        return;
    }
    $contract[ 'values' ] = array_merge( $contract[ 'values' ], $want );
    write_overlay_contract( $path, $contract );
    $restricted = $mode & 0640;
    if ( !chmod( $path, $restricted ) ) {
        report( 'FAIL', "$label ($db): cannot restrict overlay permissions" );
        return;
    }
    ## PHP 7.4 can retain the old stat result after chmod.
    clearstatcache( true, $path );
    if ( ( fileperms( $path ) & 0777 ) !== $restricted ) {
        report( 'FAIL', "$label ($db): overlay permissions were not updated" );
        return;
    }
    report( 'done', "$label ($db): the overlay has the token account credentials" );
}

## The routines the save executable may call with a token. It cannot create a session.
function token_consumer_routines() {
    return [ 'validate_user', 'get_user_info', 'solution_save_capabilities', 'save_solution', 'save_solution_in_import',
             'delete_buffer', 'delete_analyte', 'get_experiment_info_by_runID', 'new_experiment', 'get_experiment_info',
             'delete_speedsteps', 'delete_rawData', 'delete_experiment_solutions', 'delete_cell_experiments',
             'new_cell_experiment', 'new_rawData', 'upload_aucData', 'new_experiment_solution',
             'renew_session', 'end_session', 'confirm_password', 'get_person_info' ];
}

## The functions the save executable's database layer reads an error with after a refused call.
function token_consumer_functions() {
    return [ 'last_error', 'last_errno' ];
}

## Routine names of one type ( PROCEDURE or FUNCTION ) in an instance database.
function instance_routine_names( $conn, $db, $type ) {
    $names = [];
    $stmt = mysqli_prepare( $conn, 'SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? AND ROUTINE_TYPE = ?' );
    if ( !$stmt || !mysqli_stmt_bind_param( $stmt, 'ss', $db, $type ) || !mysqli_stmt_execute( $stmt ) ) {
        return [];
    }
    $res = mysqli_stmt_get_result( $stmt );
    while ( $res && ( $row = mysqli_fetch_row( $res ) ) ) {
        $names[] = $row[ 0 ];
    }
    return $names;
}

## The statements that make the two accounts, grant them and register the issuer, each safe to run again.
## $routines: the instance's routine names; a consumer routine the release lacks is left out.
function token_account_statements( $db, $dbuser, $instance_password, array $routines, array $functions = [] ) {
    $names  = token_account_names( $dbuser );
    $out    = [];
    $q      = function ( $v ) { return str_replace( [ '\\', "'" ], [ '\\\\', "''" ], (string) $v ); };
    foreach ( [ 'issuer', 'consumer' ] as $role ) {
        $pw = token_account_password( $role, $db, $instance_password );
        foreach ( [ 'localhost', '%' ] as $host ) {
            $acct   = "'" . $q( $names[ $role ] ) . "'@'$host'";
            $out[]  = "CREATE USER IF NOT EXISTS $acct IDENTIFIED BY '$pw'";
            $out[]  = "ALTER USER $acct IDENTIFIED BY '$pw'";
            $grant  = $role === 'issuer' ? [ 'create_session_for', 'renew_session', 'end_session' ]
                                         : array_intersect( token_consumer_routines(), $routines );
            foreach ( $grant as $routine ) {
                $out[] = "GRANT EXECUTE ON PROCEDURE `$db`.`$routine` TO $acct";
            }
            if ( $role === 'consumer' ) {
                foreach ( array_intersect( token_consumer_functions(), $functions ) as $function ) {
                    $out[] = "GRANT EXECUTE ON FUNCTION `$db`.`$function` TO $acct";
                }
            }
        }
    }
    $out[] = "INSERT IGNORE INTO `$db`.authSessionIssuer ( dbUser ) VALUES ( '" . $q( $names[ 'issuer' ] ) . "' )";
    $out[] = "DELETE FROM `$db`.authSessionIssuer WHERE dbUser = '" . $q( $names[ 'consumer' ] ) . "'";
    return $out;
}

## Makes the accounts on a connection that may grant (MariaDB root). '' when done, else the failed statement
## with its password hidden and the error number: the server's message can quote the password.
function apply_token_accounts( $root, $db, $dbuser, $instance_password ) {
    if ( !runtime_accounts_match( $root, $db, $dbuser, $instance_password ) ) {
        return "cannot verify runtime account ownership for $db; check for a shared owner before retrying";
    }
    sql_identifier_or_die( $db );
    $routines  = instance_routine_names( $root, $db, 'PROCEDURE' );
    $functions = instance_routine_names( $root, $db, 'FUNCTION' );
    if ( !in_array( 'create_session_for', $routines, true ) ) {
        return "$db has no create_session_for procedure; load this release's procedures first";
    }
    foreach ( token_account_statements( $db, $dbuser, $instance_password, $routines, $functions ) as $statement ) {
        try {
            $ok = @mysqli_query( $root, $statement );
        } catch ( mysqli_sql_exception $e ) {
            $ok = false;
        }
        if ( !$ok ) {
            return preg_replace( "/IDENTIFIED BY '[^']*'/", "IDENTIFIED BY '...'", $statement ) . " failed, error " . mysqli_errno( $root );
        }
    }
    return '';
}

## The tables the web account migration adds in place, which the schema check leaves to it.
function web_account_added_objects() {
    return array_merge( access_tables(), desktop_import_tables() );
}

## A fresh schema seeds the policy baseline. Clear that seed only when the data
## dump contains its own rows. Older exports need the release defaults.
function imported_policy_has_rows( $record_file ) {
    $record = json_decode( (string) file_get_contents( $record_file ), true );
    return ( $record[ 'tables' ][ 'access_policy_baseline' ][ 'rows' ] ?? 0 ) > 0;
}

## Published files read by the desktop. Earlier releases have no importer.
function desktop_import_tables() {
    return [ 'optimaArtifact', 'optimaArtifactFile', 'optimaArtifactChunk' ];
}

function instance_shared_tables( $sql_dir ) {
    return is_file( "$sql_dir/us3_optima_import_procs.sql" )
         ? array_merge( access_tables(), desktop_import_tables() ) : access_tables();
}

## Check the additional prerequisites of the access release before any host or import changes.
function access_checkout_problems( $dir ) {
    $errors = rv_checkout_problems( $dir );
    foreach ( [ 'tools/web_runtime_grants.sh', 'us3_sessions.sql' ] as $file ) {
        if ( !is_readable( "$dir/$file" ) || !filesize( "$dir/$file" ) ) {
            $errors[] = "$file is missing, empty or unreadable";
        }
    }
    foreach ( array_diff( [ 'authSession', 'authSessionIssuer' ], session_token_tables( $dir ) ) as $table ) {
        $errors[] = "us3_sessions.sql lacks $table";
    }
    foreach ( instance_shared_tables( $dir ) as $table ) {
        if ( !rv_create_statement( $dir, 'us3.sql', 'TABLE', $table ) ) {
            $errors[] = "us3.sql lacks $table";
        }
    }
    return $errors;
}

## The shared access tables (us3_sql us3.sql), created in place by instance_access_tables, in dependency order.
function access_tables() {
    return [ 'access_entitlement', 'access_group', 'access_group_member', 'access_policy_baseline', 'access_policy_revision',
             'access_policy_override', 'protocol_run_grant', 'run_delegation', 'component_reuse_grant', 'access_audit', 'access_accepted_run', 'access_run_import' ];
}

## Loads one us3_sql file into $db with the instance's own account. [ ok, error text ].
function load_instance_sql_file( array $cfg, $sql_dir, $file, $client_options = '' ) {
    $db = $cfg[ 'dbname' ];
    sql_identifier_or_die( $db );
    foreach ( [ 'dbhost', 'dbusername', 'dbpasswd' ] as $key ) {
        if ( strpbrk( (string) $cfg[ $key ], "\r\n" ) !== false ) {
            return [ false, "$key contains a line break; load $file into $db by hand" ];
        }
    }
    $opts = tempnam( sys_get_temp_dir(), 'dbutils-my' );
    chmod( $opts, 0600 );
    file_put_contents( $opts, "[client]\nhost=" . $cfg[ 'dbhost' ] . "\nuser=" . $cfg[ 'dbusername' ]
                            . "\npassword=\"" . addcslashes( (string) $cfg[ 'dbpasswd' ], '"\\' ) . "\"\n" );
    $mysql = 'mysql --defaults-extra-file=' . escapeshellarg( $opts ) . ( $client_options !== '' ? " $client_options" : '' )
           . ' ' . escapeshellarg( $db );
    list( $out, $err, $rc ) = capture( 'cd ' . escapeshellarg( $sql_dir ) . " && $mysql < " . escapeshellarg( $file ) );
    unlink( $opts );
    return [ $rc === 0, trim( $err . ' ' . $out ) ];
}

## Loads us3_procedures.sql, then us3_row_version_triggers.sql when the checkout has it, into $db
## with the instance's own account (it holds ALL on its database, and so is the triggers' definer),
## then records $checksum (or what the callable $checksum returns once loaded).
## $client_options: extra mysql options. [ ok, error text ].
function load_instance_procedures( array $cfg, $sql_dir, $checksum, $client_options = '' ) {
    $db = $cfg[ 'dbname' ];
    sql_identifier_or_die( $db );
    ## An option file holds one value per line.
    foreach ( [ 'dbhost', 'dbusername', 'dbpasswd' ] as $key ) {
        if ( strpbrk( (string) $cfg[ $key ], "\r\n" ) !== false ) {
            return [ false, "$key contains a line break; load us3_procedures.sql into $db by hand" ];
        }
    }
    $opts = tempnam( sys_get_temp_dir(), 'dbutils-my' );
    chmod( $opts, 0600 );
    file_put_contents( $opts, "[client]\nhost=" . $cfg[ 'dbhost' ] . "\nuser=" . $cfg[ 'dbusername' ]
                            . "\npassword=\"" . addcslashes( (string) $cfg[ 'dbpasswd' ], '"\\' ) . "\"\n" );
    $mysql = 'mysql --defaults-extra-file=' . escapeshellarg( $opts ) . ( $client_options !== '' ? " $client_options" : '' )
           . ' ' . escapeshellarg( $db );
    ## DROP PROCEDURE removes routine-level grants. Invalidate their marker first so
    ## even an interrupted reload requires the account migration to restore them.
    $invalidate = "DROP TABLE IF EXISTS _dbutils_token_accounts";
    ## Routines, then the row-version triggers, as every loader orders them
    $triggers = release_triggers_file( $sql_dir ) !== null ? " && $mysql < us3_row_version_triggers.sql" : '';
    list( $out, $err, $rc ) = capture( 'cd ' . escapeshellarg( $sql_dir ) . " && $mysql -e " . escapeshellarg( $invalidate )
                                     . " && $mysql < us3_procedures.sql$triggers" );
    if ( $rc === 0 && is_callable( $checksum ) ) {
        $checksum = $checksum();
    }
    if ( $rc === 0 ) {
        $mark = "DROP FUNCTION IF EXISTS _dbutils_procedures_checksum;\n"
              . "CREATE FUNCTION _dbutils_procedures_checksum() RETURNS VARCHAR(160) DETERMINISTIC RETURN '$checksum';\n";
        list( $out, $err, $rc ) = capture( "echo " . escapeshellarg( $mark ) . " | $mysql" );
    }
    unlink( $opts );
    return [ $rc === 0, trim( $err . ' ' . $out ) ];
}

## us3_sql's timestamp2UTC() reads mysql.time_zone_name, with its definer's privileges, to see
## whether the server's time zone tables are loaded (ultrascan-tickets#1447). These two read only.

## Whether the account $conn logged in as can read mysql.time_zone_name: true; false when the
## server refuses it (error 1142); otherwise the server's error. $who: that account, as
## CURRENT_USER() gives it, which is who defines the routines it loads.
function account_reads_time_zone_names( $conn, &$who = null ) {
    $res = mysqli_query( $conn, "SELECT CURRENT_USER()" );
    $row = $res ? mysqli_fetch_row( $res ) : null;
    $who = $row ? (string) $row[ 0 ] : '';
    if ( @mysqli_query( $conn, "SELECT COUNT(*) FROM mysql.time_zone_name" ) ) {
        return true;
    }
    return mysqli_errno( $conn ) == 1142 ? false : mysqli_error( $conn );
}

## Calls $db's timestamp2UTC() through $conn: '' when it runs, or when $db has none; otherwise the
## server's error, its number in $errno, and in $definer the function's definer (user@host) when
## $conn can see it.
function instance_timestamp2utc_error( $conn, $db, &$errno = null, &$definer = null ) {
    sql_identifier_or_die( $db );
    $errno   = 0;
    $definer = '';
    if ( @mysqli_query( $conn, "SELECT `$db`.timestamp2UTC( NOW() )" ) ) { // NOSONAR $db is validated above
        return '';
    }
    $errno = mysqli_errno( $conn );
    $error = mysqli_error( $conn );
    if ( $errno == 1305 ) {
        $errno = 0;
        return '';
    }
    $res = schema_query( $conn, "SELECT DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ?"
                         . " AND ROUTINE_TYPE = 'FUNCTION' AND ROUTINE_NAME = 'timestamp2UTC'", $db );
    $row = $res ? mysqli_fetch_row( $res ) : null;
    $definer = $row ? (string) $row[ 0 ] : '';
    return $error;
}

## Active LIMS scripts, plus retired controller names to detect leftover cron entries during an upgrade.
function lims_cron_script_regex() {
    return '#(gridctl(_pro|_dev)?\.php|cluster_status\.php|update_notice\.php|listen\.php'
         . '|jobmonitor\.php|dispatch_heartbeat_check\.php|uslims_daily_backup\.php|uslims_daily_rsync\.php'
         . '|save-jobstats\.sh)#';
}

## The LIMS program a cron line runs, or '' when it runs none. That is the command word itself (a
## script run directly) or the script an interpreter (php, sh, bash) runs, after the wrappers LIMS
## crontabs use: "cd dir;", exec, command, time, cronic, nice, nohup, env, timeout, ionice, flock,
## sudo, su, runuser and VAR=value; quotes are dropped, so sh -c '...' and su -c "..." are read
## through. A line that only names a LIMS file, such as "test -f .../dispatch_heartbeat_check.php",
## runs none, and neither does php in a mode that doesn't run the script (-l, --syntax-check, -s, -w,
## -i, -v, -m, --rf and the like) or sh/bash -n. $system:
## the line is from /etc/crontab or /etc/cron.d, which name the account after the schedule; $account
## gets it ('' otherwise). $commented: read a line commented out (by #lims-upgrade# or any leading
## #) as the invocation it would be; otherwise a commented-out line runs none. Pure.
function lims_cron_line_program( $line, $system, &$account = null, $commented = false ) {
    $account = '';
    $text = trim( (string) $line );
    if ( $commented ) {
        $text = trim( preg_replace( '/^(?:#lims-upgrade#|#\s*)+/', '', $text ) );
    } elseif ( strpos( $text, '#' ) === 0 ) {
        return '';
    }
    ## The schedule: an @keyword, or five time fields (*, numbers, ranges, steps, lists, three-letter
    ## names), so prose in a comment is not read as a line.
    $one   = '(?:\*|\d+(?:-\d+)?|[a-z]{3}(?:-[a-z]{3})?)(?:\/\d+)?';
    $field = "$one(?:,$one)*";
    if ( !preg_match( "/^(@[a-z]+|(?:$field\\s+){4}$field)\\s+(.+)\$/i", $text, $m ) ) {
        return '';
    }
    $command = $m[ 2 ];
    if ( $system ) {
        if ( !preg_match( '/^(\S+)\s+(.+)$/', $command, $m ) ) {
            return '';
        }
        $account = $m[ 1 ];
        $command = $m[ 2 ];
    }
    $program  = '#^' . substr( lims_cron_script_regex(), 1, -1 ) . '$#';
    $wrappers = [ 'exec', 'command', 'time', 'cronic', 'chronic', 'nice', 'nohup', 'env', 'timeout', 'ionice', 'flock',
                  'sudo', 'su', 'runuser' ];
    ## php options that don't run the script: lint, highlight, strip, and the information modes.
    $no_run   = [ '-l', '--syntax-check', '-s', '--syntax-highlight', '--syntax-highlighting', '-w', '--strip', '-i', '--info',
                  '-v', '--version', '-m', '--modules', '-h', '--help', '--rf', '--rc', '--re', '--rz', '--ri', '--ini' ];
    $command  = str_replace( [ '"', "'" ], ' ', $command );
    foreach ( preg_split( '/\s*(?:;|&&|\|\||\|)\s*/', $command ) as $simple ) {
        $words = preg_split( '/\s+/', trim( $simple ), -1, PREG_SPLIT_NO_EMPTY );
        $i = 0;
        $n = count( $words );
        while ( $i < $n ) {
            $base = basename( $words[ $i ] );
            if ( preg_match( '/^[A-Za-z_]\w*=/', $words[ $i ] ) ) {
                $i++;
                continue;
            }
            if ( in_array( $base, $wrappers, true ) ) {
                $i++;
                ## Its options, with the value nice -n, ionice -c, timeout -s/-k and sudo/runuser -u take
                ## (su -c and runuser -c are followed by the command itself).
                while ( $i < $n && ( $words[ $i ][ 0 ] === '-' || preg_match( '/^[A-Za-z_]\w*=/', $words[ $i ] ) ) ) {
                    $value = in_array( $words[ $i ], [ '-n', '-s', '-k', '-u', '-g', '-w', '-E', '-a' ], true )
                          || ( $words[ $i ] === '-c' && !in_array( $base, [ 'su', 'runuser' ], true ) );
                    $i += $value ? 2 : 1;
                }
                ## The duration timeout takes, the lock file flock takes, the account su takes.
                if ( in_array( $base, [ 'timeout', 'flock', 'su' ], true ) && $i < $n
                     && ( $base !== 'timeout' || preg_match( '/^\d/', $words[ $i ] ) ) ) {
                    $i++;
                    while ( $base === 'su' && $i < $n && $words[ $i ][ 0 ] === '-' ) {
                        $i++;
                    }
                }
                continue;
            }
            break;
        }
        if ( $i >= $n ) {
            continue;
        }
        $base = basename( $words[ $i ] );
        if ( preg_match( $program, $base ) ) {
            return $base;
        }
        if ( preg_match( '/^(php[\d.]*|php-cli|sh|bash)$/', $base ) ) {
            $shell = $base === 'sh' || $base === 'bash';
            $i++;
            ## Interpreter options; -d, -c and -z take a value, -f names the script. A mode that doesn't
            ## run it (php -l, sh -n) means this command runs no LIMS program.
            while ( $i < $n && $words[ $i ][ 0 ] === '-' ) {
                if ( $shell ? preg_match( '/^-[a-z]*n/', $words[ $i ] ) : in_array( $words[ $i ], $no_run, true ) ) {
                    continue 2;
                }
                $i += in_array( $words[ $i ], [ '-d', '-c', '-z' ], true ) ? 2 : 1;
            }
            if ( $i < $n && preg_match( $program, basename( $words[ $i ] ) ) ) {
                return basename( $words[ $i ] );
            }
        }
    }
    return '';
}

## Tables in $db_tables that $schema_tables lacks and an export may leave out.
function schema_extra_tables( array $db_tables, array $schema_tables ) {
    return array_values( array_diff( $db_tables, $schema_tables, dbutils_owned_tables(), dispatch_tables_newer_than_schema_revs() ) );
}

## Read counters directly. Sequence DDL in a schema dump can include ENGINE
## without a corresponding CREATE TABLE, so pairing dump lines loses counters.
function instance_auto_increments( $conn, $db ) {
    $result = schema_query( $conn, "SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES"
                           . " WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' AND AUTO_INCREMENT IS NOT NULL"
                           . " ORDER BY TABLE_NAME", $db );
    if ( !$result ) {
        return null;
    }
    $values = [];
    while ( $row = mysqli_fetch_row( $result ) ) {
        $values[$row[0]] = $row[1];
    }
    return $values;
}

## Runs $sql with $schema bound to its one ? placeholder; the result set, or false.
function schema_query( $db_handle, $sql, $schema ) {
    $stmt = mysqli_prepare( $db_handle, $sql );
    if ( !$stmt || !mysqli_stmt_bind_param( $stmt, 's', $schema ) || !mysqli_stmt_execute( $stmt ) ) {
        return false;
    }
    return mysqli_stmt_get_result( $stmt );
}

## Whether $db's people_audit was already migrated by a previous call,
## from either caller. Pulled out of migrate_people_audit_created_at_to_utc()
## so uslims_upgrade.php step 9 and migrate_people_audit_utc.php can decide
## their own 'ok' vs 'todo' reporting without duplicating this query (each
## used to run it a second time, inline, before ever calling the migration
## function at all).
## Content-driven, not marker-driven: the
## separate _dbutils_people_audit_utc_migrated table (still written by
## mark_people_audit_utc_migration_done() below, kept for history) cannot
## survive every path that can legitimately touch people_audit without
## touching it too -- a partial restore of a pre-upgrade backup into an
## already-migrated database overwrites people_audit's rows back to local
## time but, by construction, carries no marker-table data of its own to
## restore alongside them (the backup predates the marker table existing
## at all), so the marker alone kept saying "done" forever after a restore
## like that. Asking people_audit's own created_at_utc flag (set per row,
## at write time, by whichever code wrote it -- see
## ensure_people_audit_utc_flag_column() and dbinst's write_audit_row())
## whether anything is still unconverted is the one signal that travels
## with the data it describes instead of living beside it: a restore that
## reverts the rows reverts (or entirely drops, if the restored table
## predates the column) this flag right along with them.
function people_audit_utc_migration_done( $db_handle, $db ) {
    sql_identifier_or_die( $db );

    $exists = mysqli_query( $db_handle, "SHOW TABLES IN $db LIKE 'people_audit'" ); // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
    if ( !$exists || mysqli_num_rows( $exists ) === 0 ) {
        return true; # nothing to convert, ever, until the table exists
    }

    ## Read-only: --check and a busy host ask this too. Without the flag column no row has been
    ## flagged yet, so every dated row still needs converting.
    $col = schema_query( $db_handle, "SELECT COUNT(*) AS n FROM information_schema.COLUMNS"
                        . " WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'people_audit' AND COLUMN_NAME = 'created_at_utc'", $db );
    $col_row = $col ? mysqli_fetch_assoc( $col ) : null;
    if ( !$col_row ) {
        return false; # can't even see the real signal; don't claim done
    }
    $flag_clause = (int) $col_row[ 'n' ] > 0 ? " AND created_at_utc = 0" : "";

    $res = mysqli_query( $db_handle, "SELECT COUNT(*) AS n FROM $db.people_audit" // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
                        . " WHERE created_at != '0000-00-00 00:00:00'" . $flag_clause );
    $row = $res ? mysqli_fetch_assoc( $res ) : null;
    return $row ? (int) $row[ 'n' ] === 0 : false;
}

## Idempotent and cheap once the column exists (ADD COLUMN IF NOT EXISTS
## is a fast metadata-only check on MariaDB 10.0.2+, well below this
## project's 10.3 target) -- called defensively from both sides that need
## the column to exist before touching it. dbinst's write_audit_row()
## cannot require this file under php-fpm (see create_instance.php's own
## identical note about the marker table) and so duplicates this exact
## statement locally; every writer here calls it too, so neither side has to
## assume the other has already run. Readers check for the column instead.
function ensure_people_audit_utc_flag_column( $db_handle, $db ) {
    sql_identifier_or_die( $db );
    return (bool) mysqli_query( $db_handle, "ALTER TABLE $db.people_audit" // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
                               . " ADD COLUMN IF NOT EXISTS created_at_utc TINYINT(1) NOT NULL DEFAULT 0" );
}

## Pulled out so stage2_import_dbinsts.php can create this table right after
## loading us3.sql into a freshly (re)created dbinstance, BEFORE importing
## that dbinstance's data dump -- see the long comment at the call site for
## why: the dump can contain a row for this table that otherwise has
## nowhere to land.
function create_people_audit_utc_migration_marker_table( $db_handle, $db ) {
    sql_identifier_or_die( $db );
    return mysqli_query( $db_handle, "CREATE TABLE IF NOT EXISTS $db._dbutils_people_audit_utc_migrated (" // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
                                    . " migrated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,"
                                    . " from_time_zone VARCHAR(64) NOT NULL,"
                                    . " system_time_zone VARCHAR(64) NULL,"
                                    . " max_audit_id INT UNSIGNED NULL )" );
}

## Writes the marker without attempting a conversion, for a dbinstance that
## currently has nothing pre-UTC to convert (no people_audit table yet, or
## one with no rows). Without this, such an instance is indistinguishable
## from one that was never checked at all, so a later run -- once rows have
## since been written here, by 4.3.0's own always-UTC write_audit_row() --
## treats them as still needing conversion and shifts already-correct UTC
## rows. $note travels in the marker's own from_time_zone column (no
## conversion actually used a time zone here, so it is not a real one).
##
## $max_audit_id records the highest people_audit.auditID this call
## actually converted or confirmed already-UTC, for later audit -- null
## when there was none (no table, or an empty one). system_time_zone
## records @@system_time_zone alongside $note's session-level value, since
## a session zone of 'SYSTEM' alone does not say which actual zone that
## resolved to on this server.
##
## @return bool whether the marker row was actually written. Every caller
##              used to ignore this (the INSERT's own result was never even
##              kept) -- one caller's $note
##              was 74 characters into a VARCHAR(64) column, which fails
##              outright under strict sql_mode, so the instance was never
##              actually marked done and kept getting re-examined on every
##              later run, silently. $note is truncated defensively here
##              too (not only fixed at that one call site), so a future
##              caller with the same mistake fails loudly via this return
##              value instead of reintroducing the identical silent miss.
## $create false inside a transaction: CREATE TABLE commits it implicitly.
function mark_people_audit_utc_migration_done( $db_handle, $db, $note, $max_audit_id = null, $create = true ) {
    sql_identifier_or_die( $db );
    if ( $create ) {
        create_people_audit_utc_migration_marker_table( $db_handle, $db );
    }

    $note_esc   = mysqli_real_escape_string( $db_handle, substr( $note, 0, 64 ) );
    $sys_res    = mysqli_query( $db_handle, "SELECT @@system_time_zone AS tz" );
    $sys_row    = $sys_res ? mysqli_fetch_assoc( $sys_res ) : null;
    $sys_tz_sql = ( $sys_row && $sys_row[ 'tz' ] !== '' )
                ? "'" . mysqli_real_escape_string( $db_handle, $sys_row[ 'tz' ] ) . "'"
                : 'NULL';
    $max_id_sql = $max_audit_id === null ? 'NULL' : (int) $max_audit_id;

    return (bool) mysqli_query( $db_handle, "INSERT INTO $db._dbutils_people_audit_utc_migrated" // NOSONAR $db is validated above by sql_identifier_or_die(); $note_esc is mysqli_real_escape_string()'d
                             . " ( from_time_zone, system_time_zone, max_audit_id )"
                             . " VALUES ( '$note_esc', $sys_tz_sql, $max_id_sql )" );
}

## The highest people_audit.auditID recorded in an instance's boundary table, or null without one.
## No step records a boundary now: the conversion reads each row's created_at_utc flag. The table
## survives on instances from earlier 4.3.0 test builds and is carried through dumps and imports.
function people_audit_utc_boundary( $db_handle, $db ) {
    sql_identifier_or_die( $db );
    $has = mysqli_query( $db_handle, "SHOW TABLES IN $db LIKE '_dbutils_people_audit_utc_boundary'" ); // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
    if ( !$has || mysqli_num_rows( $has ) === 0 ) {
        return null;
    }
    $res = mysqli_query( $db_handle, "SELECT auditID FROM $db._dbutils_people_audit_utc_boundary LIMIT 1" ); // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
    $row = $res ? mysqli_fetch_assoc( $res ) : null;
    return $row ? (int) $row[ 'auditID' ] : null;
}

## Records, once, the highest existing people_audit.auditID in the boundary table. No step
## calls it now (see people_audit_utc_boundary()).
## Pulled out so stage2_import_dbinsts.php can create this table right
## after loading us3.sql, before importing that dbinstance's data dump --
## the exact same reason create_people_audit_utc_migration_marker_table()
## was already pulled out for the marker table (see the long comment at
## stage2's own call site). Without this, a dbinstance whose export
## already had a boundary row recorded (an in-place host upgraded before
## being exported) has nowhere for that row to land: the INSERT in the
## dump fails against a table that does not exist yet, after every
## dbinstance already imported in this run has already been dropped
## (the same class of abort as the migration-marker table, reintroduced
## for this second bookkeeping table).
function create_people_audit_utc_boundary_table( $db_handle, $db ) {
    sql_identifier_or_die( $db );
    return mysqli_query( $db_handle, "CREATE TABLE IF NOT EXISTS $db._dbutils_people_audit_utc_boundary (" // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
                                    . " auditID INT UNSIGNED NOT NULL )" );
}

## @return bool true only for a real, successful INSERT -- false for the
##              two already-done early-returns (nothing to record) and for
##              a genuine INSERT failure alike, so a caller counting
##              changes (uslims_upgrade.php's run_people_audit_utc_
##              boundaries()) does not count an instance
##              whose boundary was never actually written.
function record_people_audit_utc_boundary( $db_handle, $db ) {
    sql_identifier_or_die( $db );

    if ( people_audit_utc_migration_done( $db_handle, $db ) ) {
        return false;
    }
    if ( people_audit_utc_boundary( $db_handle, $db ) !== null ) {
        return false;
    }

    $exists = mysqli_query( $db_handle, "SHOW TABLES IN $db LIKE 'people_audit'" ); // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
    $max_id = 0;
    if ( $exists && mysqli_num_rows( $exists ) > 0 ) {
        $max_res = mysqli_query( $db_handle, "SELECT COALESCE( MAX( auditID ), 0 ) AS max_id FROM $db.people_audit" ); // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
        $max_row = $max_res ? mysqli_fetch_assoc( $max_res ) : null;
        $max_id  = $max_row ? (int) $max_row[ 'max_id' ] : 0;
    }

    create_people_audit_utc_boundary_table( $db_handle, $db );
    return (bool) mysqli_query( $db_handle, "INSERT INTO $db._dbutils_people_audit_utc_boundary ( auditID )" // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
                             . " VALUES ( $max_id )" );
}

## Adds to a schema freshly loaded from us3.sql every object dbutils or the
## application adds to a running instance, so a data-only dump of that
## instance imports. Both import pipelines call it before loading data.
function prepare_imported_instance_schema( $db_handle, $db ) {
    sql_identifier_or_die( $db );
    return create_people_audit_utc_migration_marker_table( $db_handle, $db )
        && create_people_audit_utc_boundary_table( $db_handle, $db )
        && ensure_people_audit_utc_flag_column( $db_handle, $db )
        && mysqli_query( $db_handle, "CREATE TABLE IF NOT EXISTS `$db`._dbutils_row_versions" // NOSONAR $db is validated above
                                   . " ( step VARCHAR(64) NOT NULL PRIMARY KEY, doneAt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ) ENGINE=InnoDB" );
}

## The tables and columns a data-only dump writes to: [ table => [ column, ... ] ],
## read from --complete-insert INSERT lines, LOCK TABLES and "Dumping data" lines (written for an
## empty table too) and autoincrement ALTER lines.
## Reads .sql, .gz and .xz files. $on_line, when given, is called with the file's name as each line is
## read (dbupgrade stage2 shows how far the reading is).
function dump_insert_columns( array $files, ?callable $on_line = null ) {
    $readers = [ 'sql' => 'cat', 'gz' => 'gzip -dc', 'xz' => 'xz -dc' ];
    $columns = [];
    foreach ( $files as $file ) {
        $ext = pathinfo( $file, PATHINFO_EXTENSION );
        if ( !isset( $readers[ $ext ] ) || !is_readable( $file ) ) {
            error_exit( "could not read $file" );
        }
        $fh = popen( $readers[ $ext ] . ' ' . escapeshellarg( $file ), 'r' );
        while ( ( $line = fgets( $fh ) ) !== false ) {
            if ( $on_line ) {
                $on_line( $file );
            }
            if ( preg_match( '/^INSERT INTO `([^`]+)` \(([^)]*)\) VALUES/', $line, $m ) ) {
                $cols = isset( $columns[ $m[ 1 ] ] ) ? $columns[ $m[ 1 ] ] : [];
                foreach ( explode( ',', $m[ 2 ] ) as $col ) {
                    $cols[ trim( $col, " `" ) ] = true;
                }
                $columns[ $m[ 1 ] ] = $cols;
            } elseif ( ( preg_match( '/^(?:LOCK TABLES|-- Dumping data for table) `([^`]+)`/', $line, $m )
                         || preg_match( '/^alter table (?:[^ .]+\.)?([^ ]+) auto_increment/i', $line, $m ) )
                       && !isset( $columns[ $m[ 1 ] ] ) ) {
                $columns[ $m[ 1 ] ] = [];
            }
        }
        if ( pclose( $fh ) !== 0 ) {
            error_exit( "could not read $file" );
        }
    }
    return array_map( 'array_keys', $columns );
}

## Tables and columns in $insert_columns (from dump_insert_columns()) that $db lacks,
## as "table" or "table.column" strings; empty when the dump imports.
function import_schema_mismatches( $db_handle, $db, array $insert_columns ) {
    sql_identifier_or_die( $db );
    $have = [];
    $res = schema_query( $db_handle, "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS"
                         . " WHERE TABLE_SCHEMA = ?", $db );
    if ( !$res ) {
        error_exit( "could not read the columns of $db: " . mysqli_error( $db_handle ) );
    }
    while ( $row = mysqli_fetch_row( $res ) ) {
        $have[ $row[ 0 ] ][ $row[ 1 ] ] = true;
    }
    $missing = [];
    foreach ( $insert_columns as $table => $cols ) {
        if ( !isset( $have[ $table ] ) ) {
            $missing[] = $table;
            continue;
        }
        foreach ( $cols as $col ) {
            if ( !isset( $have[ $table ][ $col ] ) ) {
                $missing[] = "$table.$col";
            }
        }
    }
    return $missing;
}

## The quoted values of an enum or set column type, or null for any other type.
function schema_enum_values( $type ) {
    if ( !preg_match( '/^\s*(enum|set)\s*\((.*)\)/is', $type, $m ) ) {
        return null;
    }
    preg_match_all( "/'((?:[^'\\\\]|\\\\.|'')*)'/", $m[ 2 ], $v );
    return array_map( function ( $s ) {
        return str_replace( "''", "'", $s );
    }, $v[ 1 ] );
}

## Splits $text at commas outside parentheses and quotes, up to the parenthesis that closes it.
function schema_split_top_level( $text ) {
    $parts = [];
    $depth = 0;
    $quote = '';
    $start = 0;
    for ( $i = 0, $n = strlen( $text ); $i < $n; $i++ ) {
        $c = $text[ $i ];
        if ( $quote !== '' ) {
            if ( $c === '\\' ) {
                $i++;
            } elseif ( $c === $quote ) {
                $quote = '';
            }
        } elseif ( $c === "'" || $c === '"' || $c === '`' ) {
            $quote = $c;
        } elseif ( $c === '(' ) {
            $depth++;
        } elseif ( $c === ')' && --$depth < 0 ) {
            break;
        } elseif ( $c === ',' && $depth === 0 ) {
            $parts[] = substr( $text, $start, $i - $start );
            $start = $i + 1;
        }
    }
    $parts[] = substr( $text, $start );
    return $parts;
}

## The instance tables us3.sql and the files it SOURCEs define: [ table => [ column => enum/set values or null ] ].
## null when a file can't be read.
function release_instance_schema( $sql_dir, $file = 'us3.sql' ) {
    $text = @file_get_contents( "$sql_dir/$file" );
    if ( $text === false ) {
        return null;
    }
    $text = preg_replace( [ '#/\*.*?\*/#s', '/--[^\n]*/' ], '', $text );
    $schema = [];
    preg_match_all( '/^\s*SOURCE\s+([^\s;]+)/mi', $text, $sources );
    foreach ( $sources[ 1 ] as $source ) {
        $sub = release_instance_schema( $sql_dir, $source );
        if ( $sub === null ) {
            return null;
        }
        $schema = array_merge( $schema, $sub );
    }
    preg_match_all( '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\(/i', $text, $m, PREG_OFFSET_CAPTURE );
    foreach ( $m[ 0 ] as $k => $match ) {
        $open = $match[ 1 ] + strlen( $match[ 0 ] );
        $body = schema_split_top_level( substr( $text, $open ) );
        $columns = [];
        foreach ( $body as $item ) {
            $item = trim( $item );
            if ( preg_match( '/^(PRIMARY|KEY|INDEX|UNIQUE|CONSTRAINT|FOREIGN|FULLTEXT|SPATIAL|CHECK)\b/i', $item ) ) {
                continue;
            }
            if ( preg_match( '/^`?(\w+)`?\s+(.*)$/s', $item, $col ) ) {
                $columns[ $col[ 1 ] ] = schema_enum_values( $col[ 2 ] );
            }
        }
        $schema[ $m[ 1 ][ $k ][ 0 ] ] = $columns;
    }
    return $schema;
}

## What $db lacks of $schema (release_instance_schema()), as "table", "table.column" or "table.column value 'v'";
## null when its columns can't be read. $skip names tables or "table.column" an in-place step adds.
function instance_schema_mismatches( $conn, $db, array $schema, array $skip = [] ) {
    $res = schema_query( $conn, "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?", $db );
    if ( !$res ) {
        return null;
    }
    $have = [];
    while ( $row = mysqli_fetch_row( $res ) ) {
        $have[ strtolower( $row[ 0 ] ) ][ strtolower( $row[ 1 ] ) ] = schema_enum_values( $row[ 2 ] );
    }
    $skip = array_map( 'strtolower', $skip );
    $missing = [];
    foreach ( $schema as $table => $columns ) {
        $t = strtolower( $table );
        if ( in_array( $t, $skip, true ) ) {
            continue;
        }
        if ( !isset( $have[ $t ] ) ) {
            $missing[] = $table;
            continue;
        }
        foreach ( $columns as $column => $values ) {
            $c = strtolower( $column );
            if ( in_array( "$t.$c", $skip, true ) ) {
                continue;
            }
            if ( !array_key_exists( $c, $have[ $t ] ) ) {
                $missing[] = "$table.$column";
                continue;
            }
            foreach ( (array) $values as $value ) {
                if ( !in_array( $value, (array) $have[ $t ][ $c ], true ) ) {
                    $missing[] = "$table.$column value '$value'";
                }
            }
        }
    }
    return $missing;
}

## Checks each dump against a scratch schema built the way the import builds
## an instance (us3.sql, then prepare_imported_instance_schema()), before
## anything is dropped. $dumps is [ dbname => [ dump file, autoincrement file ] ];
## $mysql is the mysql command line, without a database name.
## $scratch_check, when given, is called with ( $db_handle, scratch database ) and returns more error lines.
## $on_line, when given, goes to dump_insert_columns(), and is called with null once every dump is read.
## @return string one line per instance that would not import; empty when all fit
function preflight_instance_imports( $db_handle, $mysql, $limsdbpath, array $dumps, ?callable $scratch_check = null,
                                     ?callable $on_line = null ) {
    ## Every dump is read first: an unreadable one stops here, before the scratch schema exists.
    $columns = [];
    foreach ( $dumps as $db => $files ) {
        $columns[ $db ] = dump_insert_columns( $files, $on_line );
    }
    if ( $on_line ) {
        $on_line( null );
    }
    $scratch = "_dbutils_import_preflight";
    if ( !mysqli_query( $db_handle, "DROP DATABASE IF EXISTS $scratch" )
         || !mysqli_query( $db_handle, "CREATE DATABASE $scratch" ) ) {
        error_exit( "could not create $scratch: " . mysqli_error( $db_handle ) );
    }
    run_cmd( "cd $limsdbpath && $mysql $scratch < us3.sql" );
    if ( !prepare_imported_instance_schema( $db_handle, $scratch ) ) {
        error_exit( "could not prepare $scratch: " . mysqli_error( $db_handle ) );
    }
    $errors = "";
    foreach ( $dumps as $db => $files ) {
        $missing = import_schema_mismatches( $db_handle, $scratch, $columns[ $db ] );
        if ( count( $missing ) ) {
            $errors .= "$db: not in the imported schema: " . implode( ', ', $missing ) . "\n";
        }
    }
    if ( $scratch_check ) {
        $errors .= $scratch_check( $db_handle, $scratch );
    }
    mysqli_query( $db_handle, "DROP DATABASE IF EXISTS $scratch" );
    return $errors;
}

## dbutils_boundary_known_instances_path()/_load()/_save() used to live
## here: a host-level file tracking every dbinstance name step 0 had ever
## drawn a boundary for, so a name missing from it was presumed created
## after the host's first-ever step-0 run.
## Removed: that signal was "is this instance absent
## from every step-0 run before this one", which breaks in both directions
## -- a genuinely pre-existing instance unreachable on every earlier run (a
## stale password, a restored backup) looked exactly like a brand-new one,
## and every instance on a host's first-ever --apply went through the
## boundary path unconditionally, even one created fresh under already-
## current code moments earlier. uslims_upgrade.php now asks
## instance_is_new_under_required_version() instead, which reads the
## instance's own VERSION file directly -- the real answer to "has this
## instance ever run older code", with no dependence on this host's
## step-0 run history at all.

## $writer_tz: the zone the row's own writer actually ran in, when the
## caller knows it and it differs from $db_handle's own session zone --
## stage2 (importing a dbinstance exported from a different host) is the
## one caller that can supply this, read from the export package's own
## per-db timezone file (see dbupgrade/stage1_export_dbinsts.php). null
## (every other caller: uslims_upgrade.php step 9, the standalone script,
## and stage2 itself when the export package predates this field) keeps the
## original behavior of reading $db_handle's own session.time_zone.
##
## @return bool true for a real conversion, or a legitimate no-op already
##              marked done (no people_audit table, or no row with
##              created_at_utc still 0 -- every case a caller should treat
##              as success); false only for a genuine skip that converted
##              nothing and marked nothing, rolled back as one unit (zone
##              tables not loaded, an unresolvable zone identifier, the
##              marker table or flag column could not be created, or the
##              UPDATE itself failed) -- a caller used to have no way to
##              tell this apart from success, so uslims_upgrade.php step 9
##              reported "1 change(s) made" right next to its own WARNING
##              about the same skip.
function migrate_people_audit_created_at_to_utc( $db_handle, $db, $writer_tz = null ) {
    sql_identifier_or_die( $db );

    $exists = mysqli_query( $db_handle, "SHOW TABLES IN $db LIKE 'people_audit'" ); // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
    if ( !$exists || mysqli_num_rows( $exists ) === 0 ) {
        # Predates the audit feature entirely; nothing to migrate, but mark
        # it anyway -- if people_audit is added later, every row written
        # from then on is already UTC (4.3.0's write_audit_row()), so there
        # is still nothing a future run should ever convert here.
        echo "$db has no people_audit table; nothing to migrate to UTC\n";
        mark_people_audit_utc_migration_done( $db_handle, $db, 'n/a (no people_audit table)' );
        return true;
    }

    # Content-driven, not timing-driven:
    # people_audit_utc_migration_done() now answers from the data itself
    # (created_at_utc per row), not from a side marker a restore can leave
    # stale, so it is safe to trust here on every call, not just the first.
    if ( people_audit_utc_migration_done( $db_handle, $db ) ) {
        echo "$db.people_audit has no rows still needing UTC conversion; marking done\n";
        mark_people_audit_utc_migration_done( $db_handle, $db, 'n/a (nothing pending)' );
        return true;
    }

    # $writer_tz, when supplied, is the writer's own real zone (see the
    # function-level comment above) and takes priority over $db_handle's
    # session zone -- for stage2, that session zone is only ever the
    # *importing* host's own zone, not necessarily the host that actually
    # wrote the rows. Every other caller
    # (uslims_upgrade.php step 9, the standalone script, and stage2 itself
    # against an export package made before this parameter existed) has no
    # $writer_tz and keeps the original behavior: $db_handle's own session
    # time zone, not a value this function guesses or hardcodes. 'SYSTEM'
    # (the common default) defers to the OS's own tz rules via CONVERT_TZ,
    # so DST in the historical data is still handled correctly without
    # needing mysql.time_zone_* loaded. A row written during the repeated
    # hour when clocks fall back is ambiguous; which occurrence it resolves
    # to depends on the zone and the conversion path (README, dbupgrade).
    if ( $writer_tz !== null && $writer_tz !== '' ) {
        $from_tz = $writer_tz;
    } else {
        $tz_res  = mysqli_query( $db_handle, "SELECT @@session.time_zone AS tz" );
        $tz_row  = $tz_res ? mysqli_fetch_assoc( $tz_res ) : null;
        $from_tz = ( $tz_row && $tz_row[ 'tz' ] !== '' ) ? $tz_row[ 'tz' ] : 'SYSTEM';
    }

    # A named zone (e.g. 'America/Chicago') used to need mysql.time_zone_name
    # loaded (mysql_tzinfo_to_sql) to resolve via CONVERT_TZ(); 'SYSTEM' and a
    # numeric offset (e.g. '+05:00', a valid session.time_zone value on its
    # own, never a named zone) still do not and still convert via CONVERT_TZ
    # below unchanged. The
    # named-zone case used to just warn and skip when the tables were not
    # loaded -- true of every host us3lims-roles builds, so stage1+stage2's
    # named zone (dbupgrade/stage1_export_dbinsts.php's resolve_system_
    # timezone(), always a PHP-recognized IANA identifier, by construction)
    # converted 0 rows there every time. PHP's own tzdata (timezone_
    # identifiers_list(), the same list resolve_system_timezone() validated
    # this zone against) already knows this zone with no dependency on
    # MariaDB's copy at all, so a named zone converts per row in PHP
    # instead, never touching mysql.time_zone_name.
    $is_named_zone = $from_tz !== 'SYSTEM' && !preg_match( '/^[+-]\d{2}:\d{2}$/', $from_tz );

    # Selection is by created_at_utc, not by
    # auditID position -- a row this flag marks 1 (already written in UTC,
    # whenever that happened) is left alone regardless of where it falls
    # relative to any boundary snapshot; a row marked 0 is converted
    # regardless of how it got that way (an original pre-upgrade row, or
    # one a restore put back). See people_audit_utc_migration_done()'s own
    # comment for why this, and not the boundary, is the signal that
    # survives a partial restore.
    $flag_clause = " AND created_at_utc = 0";

    $from_tz_esc = mysqli_real_escape_string( $db_handle, $from_tz );
    echo "Migrating $db.people_audit.created_at from '$from_tz' to UTC (rows not yet flagged created_at_utc)\n";

    # Created (or confirmed) here, before the conversion below, not after:
    # mark_people_audit_utc_migration_done() creates this same table again
    # at the end, but its own result was never checked there either, and an
    # instance user lacking CREATE converted every row and then silently
    # never recorded it -- indistinguishable from a run that never happened
    # at all, so the next run shifted the now-already-UTC rows again.
    # Checked up front instead: if the marker table cannot be created, the
    # conversion is skipped entirely rather than left unrecorded. Low risk
    # in practice (newinst/stage2 grant this account ALL), but a real gap.
    # ensure_people_audit_utc_flag_column() is equally load-bearing here now
    # (the UPDATEs below set it), so a failure there skips the same way.
    if ( !create_people_audit_utc_migration_marker_table( $db_handle, $db )
         || !ensure_people_audit_utc_flag_column( $db_handle, $db ) ) {
        echo "WARNING: $db.people_audit: could not create or confirm the UTC migration"
           . " marker table or flag column (" . mysqli_error( $db_handle ) . "); skipping the"
           . " conversion rather than convert rows this account cannot then mark as done --"
           . " grant CREATE and rerun.\n";
        return false;
    }

    # One transaction for the conversion and its marker row, with no DDL inside it (DDL commits
    # implicitly); the marker table and flag column were created above.
    mysqli_begin_transaction( $db_handle );
    $ok = true;

    if ( $is_named_zone ) {
        # Per-row, in PHP: DateTimeZone already knows this zone (resolve_
        # system_timezone() only ever hands this function a value from
        # timezone_identifiers_list(), the same list DateTimeZone itself
        # uses), so this needs no MariaDB zone tables at all. DST is
        # handled per row (each row's own local instant resolves its own
        # offset); the repeated fall-back hour stays ambiguous, and which
        # occurrence it resolves to can differ from CONVERT_TZ's (README).
        #
        # new DateTimeZone() is caught non-fatally: an unrecognized zone in
        # a stage2 import package would otherwise abort after stage2 has
        # already recreated every dbinstance, losing every later instance.
        try {
            $zone = new DateTimeZone( $from_tz );
        } catch ( Throwable $e ) {
            echo "WARNING: $db.people_audit: '$from_tz' is not a resolvable time zone ("
               . $e->getMessage() . "); skipping the conversion -- this dbinstance's data is"
               . " otherwise fully imported.\n";
            mysqli_rollback( $db_handle );
            return false;
        }
        $select_res = mysqli_query( $db_handle, // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
            "SELECT auditID, created_at FROM $db.people_audit"
          . " WHERE created_at != '0000-00-00 00:00:00'" . $flag_clause );
        $rows = [];
        while ( $select_res && ( $row = mysqli_fetch_assoc( $select_res ) ) ) {
            $rows[] = $row;
        }
        $unresolved = 0;
        $utc = new DateTimeZone( 'UTC' );
        foreach ( $rows as $row ) {
            try {
                $local = new DateTime( $row[ 'created_at' ], $zone );
            } catch ( Exception $e ) {
                ## A value CONVERT_TZ() would also have refused (not a real
                ## calendar instant) -- left untouched, same as that path.
                $unresolved++;
                continue;
            }
            $local->setTimezone( $utc );
            $converted = $local->format( 'Y-m-d H:i:s' );
            $update = mysqli_query( $db_handle, // NOSONAR $db is validated above by sql_identifier_or_die(); $converted is a formatted DateTime, not user input
                "UPDATE $db.people_audit SET created_at = '"
                . mysqli_real_escape_string( $db_handle, $converted ) . "', created_at_utc = 1 WHERE auditID = "
                . (int) $row[ 'auditID' ] );
            if ( !$update ) {
                echo "WARNING: $db.people_audit: could not convert created_at to UTC for"
                   . " auditID {$row['auditID']} (" . mysqli_error( $db_handle ) . "); this"
                   . " dbinstance's data is otherwise fully imported -- convert this row by hand.\n";
                $ok = false;
                break;
            }
        }
    } else {
        # 'SYSTEM' and a numeric offset: CONVERT_TZ() resolves both with no
        # MariaDB zone tables loaded, confirmed directly (MariaDB 10.3, no
        # zone tables, STRICT_ALL_TABLES): assigning its NULL to this NOT
        # NULL column raises ERROR 1048 and leaves that row untouched --
        # the WHERE clause below excludes any such row up front instead of
        # letting the UPDATE attempt it at all.
        $cmd = "UPDATE $db.people_audit"
             . " SET created_at = CONVERT_TZ( created_at, '$from_tz_esc', '+00:00' ), created_at_utc = 1"
             . " WHERE created_at != '0000-00-00 00:00:00'"
             . "   AND CONVERT_TZ( created_at, '$from_tz_esc', '+00:00' ) IS NOT NULL"
             . $flag_clause;
        $res = mysqli_query( $db_handle, $cmd );
        if ( !$res ) {
            # Not error_exit(): stage2's caller has already dropped and
            # recreated this (and every other) dbinstance by the time this
            # runs, so aborting the whole import here would leave every
            # dbinstance after this one in the list missing entirely, over a
            # problem confined to one table in one of them. uslims_upgrade.php
            # does not touch other dbinstances at all, so the same non-fatal
            # return is simply the right call there too.
            echo "WARNING: $db.people_audit: could not convert created_at to UTC ("
               . mysqli_error( $db_handle ) . "); this dbinstance's data is otherwise fully"
               . " imported -- convert people_audit by hand once the time zone is resolvable.\n";
            $ok = false;
        } else {
            # Rows excluded above (zero dates, and any CONVERT_TZ() genuinely
            # cannot resolve) are untouched, not corrupted -- still worth a
            # warning so an operator knows to look.
            $unresolved_res = mysqli_query( $db_handle, // NOSONAR $db is validated above by sql_identifier_or_die(); $from_tz_esc is mysqli_real_escape_string()'d
                "SELECT COUNT(*) AS n FROM $db.people_audit WHERE created_at != '0000-00-00 00:00:00'"
              . "   AND CONVERT_TZ( created_at, '$from_tz_esc', '+00:00' ) IS NULL"
              . $flag_clause );
            $unresolved_row = $unresolved_res ? mysqli_fetch_assoc( $unresolved_res ) : null;
            $unresolved = $unresolved_row ? (int) $unresolved_row[ 'n' ] : 0;
        }
    }

    if ( !$ok ) {
        mysqli_rollback( $db_handle );
        return false;
    }

    if ( $unresolved > 0 ) {
        echo "WARNING: $db.people_audit: $unresolved row(s) could not be resolved to UTC from"
           . " '$from_tz' and were left unchanged -- verify by hand.\n";
    }

    $max_res = mysqli_query( $db_handle, "SELECT MAX( auditID ) AS max_id FROM $db.people_audit" ); // NOSONAR $db is validated above by sql_identifier_or_die(), not an untrusted value
    $max_row = $max_res ? mysqli_fetch_assoc( $max_res ) : null;
    $max_audit_id = ( $max_row && $max_row[ 'max_id' ] !== null ) ? (int) $max_row[ 'max_id' ] : null;

    # The marker travels with the dbinstance, so a later run skips it.
    if ( !mark_people_audit_utc_migration_done( $db_handle, $db, $from_tz, $max_audit_id, false ) ) {
        echo "WARNING: $db.people_audit: could not record the UTC migration ("
           . mysqli_error( $db_handle ) . "); rolled back, nothing converted.\n";
        mysqli_rollback( $db_handle );
        return false;
    }
    mysqli_commit( $db_handle );
    return true;
}
