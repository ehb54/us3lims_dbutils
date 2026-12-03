<?php

# Convert an existing 4.2.0 LIMS host to the 4.3.0 Slurm submission contract.
#
# Host configuration only. The stack code and the database schema are upgraded
# separately; the code must already be in place, since step 2 reads gridctl's
# template and step 7 installs dbutils' policy. Step 0 refuses to run otherwise.
#
# Dry run by default: every step reports what it found and what it would
# change. --apply makes the changes, backing up each file first. Safe to rerun:
# a step that is already done reports "ok" and changes nothing.

# user defines

$wwwpath = "/srv/www/htdocs";

# end user defines

$self = __FILE__;

require_once "utility.php";
require_once __DIR__ . "/migrations.php";

## Report failed connections and queries as values, not exceptions (PHP 8.1+)
mysqli_report( MYSQLI_REPORT_OFF );

## The release every stack checkout must be at before this host can be upgraded.
$required_version = "4.3.0";

$notes = <<<__EOD
usage: $self {options}

Bring this host's configuration to the release's contract (4.3.0: Slurm submission). This is
the host step of every upgrade: each step checks the host's current state and does only what is
missing, so a host several releases behind and a converted host use the same command, and the
roles run --check and then --apply --yes on every play. A host still on 4.2.0 is converted by its
first run, which also zeroes its 4.2.0 timers. For routine cluster changes, edit the deployed
global_config.php and the corresponding probe entry. Site limits and timers on a converted host
are kept, and the host's own cluster always has the Slurm launcher settings in env_script_lines.
--cluster-values, --activate, --overwrite-edited and --remove-retired stay available on any run.
They add validation, backups and probe coordination.
Without --apply nothing is changed; each step reports what it would do. Run with --check
for that dry run; with no options at all this help is printed instead.

--apply first runs that dry run itself and refuses, before changing anything, while any
[input] line is open (a value it would otherwise ask for and stop at). --check exits 3 when
an [input] is open and nothing failed, 1 when a check failed, and 0 otherwise; its last line
is "SUMMARY failures=N pending=N input=N changes=N instance_failures=N by_hand=N". The
instance_failures count the failures that concern one instance only (step 9); by_hand counts
[hand] lines, values only an operator can set, which --apply leaves as they are and which are not
pending.

Before step 0 it matches the tenant databases (db_config.php's account, which needs global
SHOW DATABASES) to the instance configs under uslims3/, and refuses, changing nothing, when a
database has no readable config, two configs name one database, or a config names a server it
cannot show is this one. A leftover docroot without a database is a note and is left alone.
README.md's "Instance discovery during upgrades" has the rules.

The last step runs dbinst's tools/check_installation.php and reports each failure it finds (an
unedited CHANGE-ME placeholder, a missing overlay) as a note; it changes nothing.

This script changes this host's configuration, plus one schema fix step 9 runs inside
each dbinstance (see below). Otherwise, the stack code and the database schema are
upgraded separately, and the code must be upgraded first. README.md's "Upgrading a host"
gives the whole procedure, in this order:

    1. Let any dispatch request settle, then stop the web server and the gridctl services ("php services.php stop", while the
       host's own 4.2.0 copy can still read its own listen-config.php), and comment out
       the LIMS cron entries.
    2. Check each checkout for local changes: "php uslims_git_info.php". Record each checkout's
       commit, branch and local changes, and db_config.php, with README.md's command, which
       writes ~us3/lims/etc/pre-upgrade-checkouts.txt, pre-upgrade-changes/ and
       pre-upgrade-db_config.php, then resolve the changes as for any release, leaving none
       staged (no stash or commit).
    3. Move dbutils only to $required_version or newer: git fetch, git checkout <release
       branch>, git pull --ff-only. Keep a copy of its README.md outside the checkout.
    4. Finish every job: "php uslims_jobs.php --busy" lists each one and what to do. This
       comes before gridctl moves, since this release's monitors do not run until --apply.
    5. Take a full backup of the whole database server.
    6. Pull common, every instance, gridctl, webinfo, newinst, us3_sql and the UltraScan
       checkouts and build: set each repository's release branch in db_config.php's
       \$repo_branches, "git fetch" and check out that branch in each, then, as
       root from a login shell ("sudo -i"), "php uslims_git_info.php --update-pull all
       --update-pull-build".
    7. Run dbupgrade's stage1_export_dbinsts.php and stage2_import_dbinsts.php: stage2 puts
       every instance on the release's schema (us3.sql), which step 9 checks.
    8. Run this as root. Step 0 refuses while any checkout is older.
    9. Finish as printed at the end, then validate.

Once the new code is in place services.php refuses a pre-upgrade config, and the listener has
to be stopped with "systemctl stop us3-listen" instead. Step 1 checks that the host is idle
and refuses rather than work around a running system.

The web server has to stay stopped until this has run, so
nothing can write to any LIMS database while this runs -- README.md's "Upgrading a host"
documents why that is what makes step 9's UTC migration and every config rewrite below
safe. Step 1 cannot tell this host's first --apply after a pull apart from a routine
re-run on an already-upgraded host, so it only notes the web server's state rather than
refusing on it; for that first run specifically, stop it.

Steps

0 : every stack checkout is at $required_version or newer (read from each repository's VERSION),
    and gridctl carries the version-2 artifacts the later steps need
1 : preflight. The host must be idle: none of listen, manage-us3-pipe, submitctl, dispatchone
    or esign running (however they were started, not only via the us3-listen unit), no jobmonitor,
    nothing from /opt/ultrascan3/bin, no unfinished job in gfac.analysis, no unsettled dispatch
    request in any instance, no cleanup claim,
    an empty local Slurm queue with no node running work, no other client running a
    statement on MariaDB, nobody else logged in (a user --allow-login names is listed, not
    refused), and the LIMS cron entries (the dispatch heartbeat check among them) commented out
2 : rewrites listen-config.php from gridctl's template, carrying the site's values
3 : deactivates clusters the Slurm code cannot submit to, or with --convert-http converts
    the national HPC ones to SSH instead, then sets the global_config.php
    settings the new code requires (queue time, tenant scope, local cluster,
    env_script_lines per cluster, single_node on one-node appliances)
4 : records the host key for each active cluster and any cluster named with
    --activate that isn't active yet (and, for the host's own cluster, authorizes
    the key) and checks ssh for us3 and the web account
5 : creates the shared circuit-breaker directory, the shared ssh-control directory
    (sticky bit so one account cannot rename another's subdirectory
    under it), elog.txt and its HMAC key (provisioned shared from the
    start so a split web/us3 account host does not depend on whichever account
    happens to touch them first), and gfac.runtime_prediction (the runtime
    advisory pilot table -- optional, pilot-scoped; a missing SQL
    file or no CREATE privilege is a note here, not a failure)
6 : removes leftover cron entries for the retired gridctl.php, gridctl_pro.php and
    gridctl_dev.php, if any (normally none)
7 : installs the Content-Security-Policy as Report-Only unless a policy is already
    configured (enforcing it is a later step), and installs the /common/{css,images,js}
    Apache alias us3lims-roles' config-lims-apache role normally provides, unless one is
    already configured -- without it, every page's CSS/images/JS 404 after a hand upgrade
8 : verifies the result, including that every active cluster passes the submission
    sizing gate rather than refusing every job
9 : creates the gfac dispatch tables (us3_sql's gfac/gfac_dispatch.sql) and adds
    gfac.analysis.HPCAnalysisRequestID, listing any row from before it; then, in each dbinstance, using the running
    config.php (or overlay) it already connects with: migrates people_audit.created_at to
    UTC if not already done (idempotent, so a host dbupgrade/stage1+stage2 already migrated
    is reported 'ok' here), creates the dispatch tables (us3_dispatch.sql), checks that it has
    every table, column and enum value us3.sql defines (FAIL otherwise: an in-place upgrade
    doesn't change the schema, so dbupgrade's stage1 and stage2 rebuild it), and then loads the
    release's stored procedures (us3_procedures.sql) when they are not this release's
10: runs dbinst's tools/check_installation.php and reports what it finds as notes

Undoing it

README.md's "Backing out a failed upgrade" gives the whole procedure: stop the services, put
db_config.php back from the copy step 2 saved and each checkout at its recorded commit with its
saved local changes (staged and not), give the files git wrote to each checkout's owner, and
build; restore the full backup taken before the upgrade, and remove the cluster work
directories of jobs submitted since; put back the files this script changed, and delete the
ones it created; move dbupgrade/export-* aside before a next attempt; then restart us3-listen.

Every file this script rewrites, appends to or removes is copied first, once per run, into one
directory per run, ~us3/lims/etc/uslims_upgrade-backup-<time>-pid<pid>, named when it is first
used and again at the end. Every file it creates is listed in that directory's created.txt,
except those item 3 lets stay. Every --apply makes that directory and keeps its full report
there as report-<time>-pid<pid>.log: software versions, each checkout's commit, every step, and how it ended. To
roll back, with the services stopped, use only the directories newer than
pre-upgrade-checkouts.txt; for each file, the oldest of them that names it decides,
except db_config.php, which the backout put back from pre-upgrade-db_config.php:

  1. a copy is the original: put global_config.php, listen-config.php, cluster_config.php,
     dbinst-base.v1.php, runtime_advisory_<family>.json, known_hosts.<account>,
     authorized_keys.<account>, the cron files, us3.crontab and lims-common-alias.conf back,
     and each config.<name> to the instance, webinfo or newinst config.php it came from, and
     ultrascan-airavata-bridge to common/class/ (--remove-retired moved it there);
  2. a created.txt entry means the host didn't have it: delete it, including step 7's
     lims-csp.conf and lims-common-alias.conf (Debian: "a2disconf" each first);
  3. the circuit-breaker, dispatch spool and ssh-control directories, elog.txt and
     elog_hmac_key, the accounts' id_ed25519 keys and ~us3/lims/etc/config/instances can all
     stay: a release before 4.3.0 doesn't use them, or appends to elog.txt.

Restoring the full backup undoes all of this in the databases. Without it, nothing else
needs undoing there, with these exceptions. Step 9's dispatch tables (the 6
gfac.dispatch_* tables, and dispatch_request, dispatch_attempt and dispatch_event in each
dbinstance) and gfac.analysis.HPCAnalysisRequestID are additive: the release before this one
ignores them, so they stay. Step 9 also reloads each dbinstance's stored procedures; going back
means loading the older release's us3_procedures.sql the same way. Step 5's gfac.runtime_prediction
(see step 5 above) is optional, pilot-scoped and empty until the pilot is turned on;
dropping it is a separate, deliberate operator step (the teardown statement is documented
in common's class/prediction/runtime_pilot_table.sql), not part of rolling back this script.
Step 5 no longer creates the retired job-count selector's tables (gfac.metascheduler_decision,
gfac.cluster_status_nudge); an existing decision table is kept as history. Dropping them, if
ever wanted, is a separate operator step, not part of rolling back this script.
Step 9 (see step 9 above) rewrites people_audit.created_at in every dbinstance it migrates,
setting a created_at_utc flag on each row it converts (and on every row dbinst's own
write_audit_row() has written UTC from the start); it also adds a marker table there
(_dbutils_people_audit_utc_migrated) recording when and from which zone, kept for history.
This is a one-time, one-direction conversion with no undo step of its own -- a pre-migration
backup of each dbinstance's own database is the way back if a conversion turns out to be
wrong for some instance. Restoring one is self-correcting rather than something to verify by
hand: the "is this row already UTC" question reads from the row's own
created_at_utc flag, not from the marker table or a boundary snapshot, so a restored row (which
carries no such flag, win or lose, since the column postdates any pre-migration backup) reads as
unconverted again on the very next run and gets converted correctly, with no dependency on
whether the marker table or boundary table happened to survive the restore too.

Nothing is written to any dbinstance before step 1 finds the host idle. Rolling back to
a release that writes local time again, then running this instance for a while before ever
retrying the upgrade, is likewise self-correcting now: a local-time row written during that
rollback window has no created_at_utc flag set (old code never sets it) and so correctly reads
as still needing conversion on the next run, regardless of its auditID or how long the rollback
window was open.

Options

--help                       : print this information and exit
--check                      : dry run: report what would change, change nothing
--status                     : --check on a running host: step 1's idle checks are reported as
                               [busy] instead of stopping the run, so an upgraded host can be
                               checked for what is still open without stopping it
--apply                      : make the changes (each changed file is backed up first)
--yes                        : no longer needed: --apply makes the changes --check lists
                               without asking. Settings with no value to propose are reported
                               as [input] and refuse --apply until given.
--accept-host-keys           : trust the host keys this script fetches, without review.
                               Only for a network you already trust: --yes does not imply it.
--convert-http               : convert the national HPC entries (submittype 'http', left over
                               from Airavata, active or not) to the SSH shape in
                               global_config.php.template. Conversion never activates an entry
                               or its cluster_config.php probe, deliberately: only --activate
                               does, once its env_script_lines are supplied and ssh to it
                               succeeds -- only the cluster can say what those are.
--remove-retired             : remove the inactive cluster entries that are left over from Airavata or
                               another scheduler, or were dropped from the --cluster-values file, and have
                               no entry in global_config.php.template, with their probes from
                               cluster_config.php, and move the Airavata bridge checkout under common
                               into the backup directory. Without it they are only listed.
--www path                   : web root (default $wwwpath)
--web-user name              : account the web code runs as (default: the PHP-FPM pool user, else apache, else www-data)
--env cluster=lines          : env_script_lines for a cluster ('' for no settings of your own; the host's own cluster still gets the Slurm launcher settings); sets or changes it; repeatable
--cluster-values file        : take cluster settings from a private JSON file (root-owned, 0600):
                               'clusters' holds the complete entry of each remote cluster and replaces
                               the whole of it in global_config.php; 'local' holds only env_script_lines,
                               maxtime, usemaxtime and tier of this host's own clusters. Never activates an
                               entry. Reports name the keys that change, never their values. An entry
                               that is not as the file last left it is not changed but reported as [input].
--overwrite-edited cluster[,cluster] : with --cluster-values, overwrite these clusters' hand edits
--local-cluster name         : cluster used for GUI requests naming 'localhost'; sets or changes it
--site-admin-email address   : who receives the site's submission-failure and outage notices
                               (\$global_site_admin_email); sets or changes it. Needed when listen-config.php
                               still has the roles' former default address, which it then also replaces there.
--single-tenant yes|no       : yes on an appliance (one institution), no on a shared host; sets or changes it.
                               'no' also downgrades a busy sinfo node from this run's own FAIL to a note,
                               since someone else's work on a shared cluster is not this upgrade's business
--allow-login user[,user]    : a login session of one of these users (by name, as who(1) lists it) does not
                               stop step 1, for a login that has to stay, such as a console autologin or a
                               monitor; step 1 still lists it, as a note. Any other user's session still fails
                               step 1. Repeatable. LIMS_ALLOW_LOGINS in the environment (comma-separated) adds
                               to it.
--runtime-advisory dir|off   : turn the runtime advisory pilot on, installing each runtime_advisory_<family>.json
                               in dir (2DSA, GA, PCSA; checked by common's own loader) to ~us3/lims/etc as
                               0640, owned by us3 and the web account's primary group, or turn it off ('off'
                               leaves the installed files). Nothing is installed, and the switch stays as it is,
                               while any artifact fails its check or gfac.runtime_prediction can't be created.
--prediction-cluster c=name  : score cluster c as the model's cluster name (prediction_cluster_name), for a
                               cluster whose own name the model does not know; repeatable
--activate cluster[,cluster] : bring a converted entry live: sets active=true in global_config.php and
                               turns on its cluster_config.php probe, together, once its env_script_lines
                               are real and ssh to it succeeds. Still 'http', already active, no usable
                               env_script_lines, or ssh failing are each reported and nothing is changed
                               for that entry. Every instance whose own cluster_config.php still hides the
                               cluster from its submission page is reported; that list is not changed.
                               --activate checks ssh before step 4 (above, in the numbered steps), which
                               records the host key (and, for the host's own cluster, authorizes the
                               key). So the first --apply --activate for a cluster records its host
                               key, and the next one activates it -- not only for a cluster converted
                               in this very run: any cluster whose host key is not recorded yet needs
                               the same two runs. For a remote cluster, authorize the account's own
                               key on the cluster by hand first; step 4 only ever records that
                               cluster's host key, never authorizes this account's key on the far end.

__EOD;

$u_argv = $argv;
array_shift( $u_argv );

## A bare invocation used to start a dry run, which reads as "it did nothing" to an
## operator expecting the upgrade. Print the help and exit non-zero instead, so a
## dry run is always asked for explicitly.
if ( !count( $u_argv ) ) {
    echo $notes;
    exit( 1 );
}

## An option's value, or a clear error. Without this a trailing "--www" would
## silently leave $wwwpath empty and look for /common/global_config.php.
function opt_value( &$argv, $opt ) {
    if ( !count( $argv ) ) {
        error_exit( "$opt needs a value" );
    }
    return array_shift( $argv );
}

$apply         = false;
$assume_yes    = false;
## Set by the roles' play, which idles /etc/crontab only: a LIMS job line in us3's crontab or /etc/cron.d doesn't stop this
## run, and one starting gridctl still does. In the environment, so a play can pass it to a script from before it.
$cron_jobs_elsewhere_ok = getenv( 'LIMS_CRON_JOBS_ELSEWHERE_OK' ) === '1';
$accept_keys   = false;
$web_user      = '';
$env_values    = [];
$local_cluster = null;
$single_tenant = null;
$site_admin_email = null;
$convert_http  = false;
$status_mode   = false;
$remove_retired = false;
$activate_want = [];
$cluster_values_file = null;
$overwrite_edited    = [];   ## --cluster-values: clusters whose hand edits it may overwrite
$advisory_source     = null;
$advisory_off        = false;
$prediction_clusters = [];

## The user names in a comma-separated list, or a clear error. who(1) lists a session by user
## name and terminal; only the name is matched, so a terminal ('tty1', 'pts/2') is refused.
function allow_login_names( $list, $source ) {
    $names = [];
    foreach ( explode( ',', (string) $list ) as $one ) {
        $one = trim( $one );
        if ( $one === '' ) {
            continue;
        }
        if ( preg_match( '#[\s/:@]#', $one ) ) {
            error_exit( "$source takes user names, as who(1) lists them, not '$one'" );
        }
        $names[] = $one;
    }
    return $names;
}

## Users whose login sessions step 1 lists as a note instead of failing on (a console autologin, a
## monitor that has to stay logged in). LIMS_ALLOW_LOGINS adds to --allow-login; the roles' play sets both.
$allow_logins = allow_login_names( (string) getenv( 'LIMS_ALLOW_LOGINS' ), 'LIMS_ALLOW_LOGINS' );

while ( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    $opt = array_shift( $u_argv );
    switch ( $opt ) {
        case "--help":
            echo $notes;
            exit;
        case "--check":
            ## The default already, but an operator has to be able to ask for it:
            ## a bare invocation prints the help rather than running anything.
            break;
        case "--status":
            $status_mode = true;
            break;
        case "--apply":
            $apply = true;
            break;
        case "--yes":
            $assume_yes = true;
            break;
        case "--accept-host-keys":
            $accept_keys = true;
            break;
        case "--convert-http":
            $convert_http = true;
            break;
        case "--remove-retired":
            $remove_retired = true;
            break;
        case "--www":
            $wwwpath = rtrim( opt_value( $u_argv, $opt ), '/' );
            if ( $wwwpath === '' ) {
                error_exit( "--www needs a path" );
            }
            break;
        case "--web-user":
            $web_user = opt_value( $u_argv, $opt );
            if ( $web_user === '' ) {
                error_exit( "--web-user needs an account name" );
            }
            break;
        case "--env":
            $pair = opt_value( $u_argv, $opt );
            if ( strpos( $pair, '=' ) === false ) {
                error_exit( "--env needs cluster=lines" );
            }
            list( $k, $v ) = explode( '=', $pair, 2 );
            if ( $k === '' ) {
                error_exit( "--env needs a cluster name before the '='" );
            }
            $env_values[ $k ] = $v;
            break;
        case "--cluster-values":
            $cluster_values_file = opt_value( $u_argv, $opt );
            if ( $cluster_values_file === '' ) {
                error_exit( "--cluster-values needs a file" );
            }
            break;
        case "--overwrite-edited":
            $names = array_filter( array_map( 'trim', explode( ',', (string) opt_value( $u_argv, $opt ) ) ), 'strlen' );
            if ( !$names ) {
                error_exit( "--overwrite-edited needs at least one cluster name" );
            }
            $overwrite_edited = array_merge( $overwrite_edited, array_values( $names ) );
            break;
        case "--local-cluster":
            $local_cluster = opt_value( $u_argv, $opt );
            if ( $local_cluster === '' ) {
                error_exit( "--local-cluster needs a cluster name" );
            }
            break;
        case "--activate":
            $names = opt_value( $u_argv, $opt );
            if ( trim( $names ) === '' ) {
                error_exit( "--activate needs at least one cluster name" );
            }
            foreach ( explode( ',', $names ) as $one ) {
                $one = trim( $one );
                if ( $one !== '' ) {
                    $activate_want[] = $one;
                }
            }
            break;
        case "--allow-login":
            $names = allow_login_names( opt_value( $u_argv, $opt ), $opt );
            if ( !$names ) {
                error_exit( "--allow-login needs at least one user name" );
            }
            $allow_logins = array_merge( $allow_logins, $names );
            break;
        case "--runtime-advisory":
            $value = rtrim( (string) opt_value( $u_argv, $opt ), '/' );
            if ( $value === '' ) {
                error_exit( "--runtime-advisory needs a directory or 'off'" );
            }
            $advisory_off    = $value === 'off';
            $advisory_source = $advisory_off ? null : $value;
            break;
        case "--prediction-cluster":
            $pair = opt_value( $u_argv, $opt );
            if ( strpos( $pair, '=' ) === false ) {
                error_exit( "--prediction-cluster needs cluster=name" );
            }
            list( $k, $v ) = explode( '=', $pair, 2 );
            if ( trim( $k ) === '' || trim( $v ) === '' ) {
                error_exit( "--prediction-cluster needs a cluster and a name, as cluster=name" );
            }
            if ( isset( $prediction_clusters[ trim( $k ) ] ) && $prediction_clusters[ trim( $k ) ] !== trim( $v ) ) {
                error_exit( "--prediction-cluster names two names for '" . trim( $k ) . "': "
                            . $prediction_clusters[ trim( $k ) ] . " and " . trim( $v ) );
            }
            $prediction_clusters[ trim( $k ) ] = trim( $v );
            break;
        case "--site-admin-email":
            $site_admin_email = trim( (string) opt_value( $u_argv, $opt ) );
            if ( !filter_var( $site_admin_email, FILTER_VALIDATE_EMAIL ) && $site_admin_email !== 'root@localhost' ) {
                error_exit( "--site-admin-email takes an email address, not '$site_admin_email'" );
            }
            break;
        case "--single-tenant":
            ## A typo must not quietly select 'no', which is the riskier value
            ## on an appliance.
            $answer = opt_value( $u_argv, $opt );
            if ( $answer !== 'yes' && $answer !== 'no' ) {
                error_exit( "--single-tenant takes 'yes' or 'no', not '$answer'" );
            }
            $single_tenant = $answer === 'yes';
            break;
        default:
            error_exit( "\nUnknown option '$opt'\n\n$notes" );
    }
}

if ( count( $u_argv ) ) {
    error_exit( $notes );
}

if ( $status_mode && $apply ) {
    error_exit( "--status only reports; it cannot be combined with --apply" );
}

if ( !is_admin() ) {
    error_exit( "you must be root to run $self" );
}

$cluster_values = [ 'clusters' => [], 'local' => [] ];
if ( $overwrite_edited && $cluster_values_file === null ) {
    error_exit( "--overwrite-edited needs --cluster-values" );
}
if ( $cluster_values_file !== null ) {
    $cluster_values = cluster_values_load( $cluster_values_file, $values_errors );
    foreach ( array_keys( $env_values ) as $name ) {
        if ( isset( $cluster_values[ 'clusters' ][ $name ] ) || isset( $cluster_values[ 'local' ][ $name ] ) ) {
            $values_errors[] = "--env $name: the file already sets its env_script_lines";
        }
    }
    foreach ( $values_errors ? [] : $overwrite_edited as $name ) {
        if ( !isset( $cluster_values[ 'clusters' ][ $name ] ) && !isset( $cluster_values[ 'local' ][ $name ] ) ) {
            $values_errors[] = "--overwrite-edited $name: the file has no such cluster";
        }
    }
    if ( $values_errors ) {
        error_exit( "$cluster_values_file was not used:\n  " . implode( "\n  ", $values_errors ) );
    }
}

## --apply first runs the same checks without --apply and refuses, before any change, while an
## [input] it cannot resolve is open. The check pass itself has USLIMS_UPGRADE_PREFLIGHT set.
if ( $apply && getenv( 'USLIMS_UPGRADE_PREFLIGHT' ) === false ) {
    echo "Checking for settings this run cannot resolve before changing anything...\n";
    $check   = capture( apply_check_command( PHP_BINARY, $self, array_slice( $argv, 1 ), interactive() ) );
    $refusal = apply_refusal( $check[ 0 ], $check[ 1 ] );
    if ( $refusal !== null ) {
        error_exit( $refusal );
    }
}

## ------------------------------------------------------------- locations

$us3_entry = posix_getpwnam( 'us3' );
if ( !$us3_entry ) {
    error_exit( "no us3 account on this host" );
}
$us3_home  = $us3_entry[ 'dir' ];
$us3bin    = "$us3_home/lims/bin";

## The web code runs as the PHP-FPM pool user when there is one (us3 on
## Ansible-built hosts), else as the web server account.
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
    error_exit( "web account '$web_user' not found; use --web-user" );
}
$web_group = posix_getgrgid( $web_entry[ 'gid' ] )[ 'name' ];

$listen_config = "$us3bin/listen-config.php";
$gridctl_dir   = is_file( "$us3bin/gridctl/listen-config.php.template" ) ? "$us3bin/gridctl" : $us3bin;
$template      = "$gridctl_dir/listen-config.php.template";
$global_config = "$wwwpath/common/global_config.php";
## The default only. remote_exec reads $global_circuit_breaker_dir first, so this
## is re-resolved from the config once that file has been read, below.
$breaker_dir   = "$us3_home/lims/etc/circuit-breaker";

$failures    = 0;
## The FAILs of step 9's per-instance work: a caller can tell one broken instance from a broken host.
$instance_failures = 0;
$changes     = 0;
$pending     = 0;
$needs_input = 0;
$by_hand     = 0;
## Incremented whenever an --apply run's confirm() or confirm_host_keys() is
## answered no (or, for the latter, cannot be asked at all): a todo that was
## reachable but not carried out, which an [input] item is not the only way
## to leave behind.
$declined    = 0;

## Backups go to a fixed, absolute location rather than wherever root happened to
## be when the script was started. The directory itself is created on first use,
## so a dry run still creates nothing.
$backup_prefix = "$us3_home/lims/etc/uslims_upgrade-backup";

## Every --apply keeps its full report, check pass included, in its backup directory, named
## report-<time>-pid<pid>.log after that directory so a copy taken elsewhere still names its run.
if ( $apply ) {
    $apply_log_path = ensure_backup_dir() . '/report-'
                    . substr( basename( $util_backup_dir ), strlen( basename( $backup_prefix ) ) + 1 ) . '.log';
    ## Created 0600, not chmod'ed after: the backup directory is world-readable.
    $old_umask = umask( 077 );
    $apply_log = @fopen( $apply_log_path, 'x' );
    umask( $old_umask );
    if ( $apply_log === false ) {
        error_exit( "could not create $apply_log_path; nothing was changed" );
    }
    ## Owned by the operator who ran sudo, so they can read it without sudo.
    $operator = getenv( 'SUDO_USER' );
    if ( $operator !== false && $operator !== '' && posix_getpwnam( $operator ) ) {
        @chown( $apply_log_path, $operator );
    }
    $util_error_log = $apply_log;
    fwrite( $apply_log, apply_log_header( $argv ) );
    if ( isset( $check ) ) {
        fwrite( $apply_log, "\n---- check pass ----\n" . $check[ 0 ] . "\n"
                            . ( $check[ 1 ] !== '' ? $check[ 1 ] . "\n" : '' ) . "---- apply ----\n" );
    }
    ob_start( function ( $buffer ) use ( $apply_log ) {
        fwrite( $apply_log, $buffer );
        return $buffer;
    }, 1 );
    register_shutdown_function( 'apply_log_close' );
}

## ------------------------------------------------------------- helpers

## When, where, how and with what software this --apply ran.
function apply_log_header( array $argv ) {
    $os = @parse_ini_file( '/etc/os-release' );
    $first_line = function ( $cmd ) {
        $out = trim( (string) shell_exec( "$cmd 2>/dev/null" ) );
        return $out === '' ? 'not found' : strtok( $out, "\n" );
    };
    return "uslims_upgrade.php --apply\n"
         . 'started:  ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n"
         . 'host:     ' . php_uname( 'n' ) . "\n"
         . 'operator: ' . ( getenv( 'SUDO_USER' ) ?: ( posix_getpwuid( posix_geteuid() )['name'] ?? '?' ) ) . "\n"
         . 'command:  ' . implode( ' ', array_map( 'escapeshellarg', $argv ) ) . "\n"
         . 'backups:  ' . $GLOBALS[ 'util_backup_dir' ] . "\n"
         . 'os:       ' . ( $os[ 'PRETTY_NAME' ] ?? php_uname( 's' ) ) . ', kernel ' . php_uname( 'r' ) . "\n"
         . 'php:      ' . PHP_VERSION . "\n"
         . 'mariadb:  ' . $first_line( 'mysql --version' ) . "\n"
         . 'apache:   ' . $first_line( '( httpd -v || apache2 -v ) | head -1' ) . "\n"
         . 'slurm:    ' . $first_line( 'sinfo --version' ) . "\n";
}

## A line for the log only, such as an answer typed at a prompt, which readline does not echo through PHP.
function apply_log_line( $line ) {
    global $apply_log;
    if ( isset( $apply_log ) && is_resource( $apply_log ) ) {
        fwrite( $apply_log, "$line\n" );
    }
}

## Flushes the output into the log and records how the run ended, including an error_exit() or a fatal error.
function apply_log_close() {
    global $apply_log, $apply_exit_code;
    while ( ob_get_level() ) {
        ob_end_flush();
    }
    if ( !is_resource( $apply_log ) ) {
        return;
    }
    $error = error_get_last();
    if ( $error && in_array( $error[ 'type' ], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ], true ) ) {
        fwrite( $apply_log, "PHP fatal error: {$error['message']} in {$error['file']}:{$error['line']}\n" );
    }
    fwrite( $apply_log, "\nended:    " . gmdate( 'Y-m-d H:i:s' ) . " UTC, exit "
                        . ( isset( $apply_exit_code ) ? $apply_exit_code : '255 (stopped before the end)' ) . "\n" );
    fclose( $apply_log );
}

function step( $title ) {
    echo "\n";
    headerline( $title );
}

## 'hand' is a value only the operator can set and this run leaves as it is. It is not pending: no
## --apply changes it, so it neither skips step 8 nor keeps the roles' preflight from passing.
## 'input' is a todo this script cannot carry out itself, because the value has to
## come from an option. It counts toward the dry run's pending total like any other
## todo, and separately toward $needs_input, which is the only thing that can still
## be outstanding after --apply: every other todo is applied on the way past.
function report( $status, $msg ) {
    global $failures, $pending, $needs_input, $by_hand;
    if ( $status === 'FAIL' ) {
        $failures++;
    } elseif ( $status === 'hand' ) {
        $by_hand++;
    } elseif ( $status === 'todo' ) {
        $pending++;
    } elseif ( $status === 'input' ) {
        $pending++;
        $needs_input++;
    }
    printf( "  [%-5s] %s\n", $status, $msg );
}

## A step 1 FAIL that only says the host is in use: under --status a running host is expected.
function report_in_use( $msg ) {
    global $status_mode;
    report( !empty( $status_mode ) ? 'busy' : 'FAIL', $msg );
}

## An [input] that --apply asks for at a terminal ($asked_on_apply) is a todo in the check pass an
## interactive --apply runs first, since that apply resolves it; anything else stays [input].
function report_input( $msg, $asked_on_apply ) {
    if ( $asked_on_apply && getenv( 'USLIMS_UPGRADE_PREFLIGHT' ) === 'interactive' ) {
        report( 'todo', "$msg; asked for during --apply" );
    } else {
        report( 'input', $msg );
    }
}

## The check pass --apply runs before changing anything: the same options without --apply, told
## whether the apply after it can ask at a terminal.
function apply_check_command( $php, $self, array $args, $interactive ) {
    ## --check, not no options: a bare --apply's check pass otherwise printed the help.
    $args = array_merge( array( '--check' ),
                         array_values( array_filter( $args, function ( $a ) { return $a !== '--apply' && $a !== '--check'; } ) ) );
    return 'USLIMS_UPGRADE_PREFLIGHT=' . ( $interactive ? 'interactive' : 'batch' ) . ' '
         . escapeshellarg( $php ) . ' ' . escapeshellarg( $self )
         . ( count( $args ) ? ' ' . implode( ' ', array_map( 'escapeshellarg', $args ) ) : '' );
}

## Null when the check pass left no [input] open, else why --apply refuses. Without this an apply
## carried out every step before the first [input] and left the host half-converted.
function apply_refusal( $output, $errors = '' ) {
    $lines = explode( "\n", (string) $output );
    ## A check pass that ended without its SUMMARY line (an error, a crash) proved nothing; its
    ## own reason (error_exit() writes to stderr: "the host is not idle", ...) is passed on.
    if ( !preg_grep( '/^SUMMARY /', $lines ) ) {
        $tail = array_slice( array_filter( array_map( 'trim', array_merge( $lines, explode( "\n", (string) $errors ) ) ),
                                           'strlen' ), -6 );
        return "--apply's check pass did not finish, so nothing was changed"
             . ( $tail ? ":\n" . implode( "\n", $tail ) : '' );
    }
    $open = preg_grep( '/^\s+\[input\]/', $lines );
    if ( !count( $open ) ) {
        return null;
    }
    return "--apply would stop at these, after changing everything before them:\n"
         . implode( "\n", $open ) . "\nDo what each one names (pass its option, or run its step first), then rerun. Nothing was changed.";
}

## The failures dbinst's tools/check_installation.php reports ("[FAIL] name   detail"), as
## "name: detail".
function installation_check_failures( $output ) {
    $failures = [];
    foreach ( explode( "\n", (string) $output ) as $line ) {
        if ( preg_match( '/^\s*\[FAIL\s*\]\s+(.+?)\s{2,}(.+?)\s*$/', $line, $m ) ) {
            $failures[] = "{$m[1]}: {$m[2]}";
        } elseif ( preg_match( '/^\s*\[FAIL\s*\]\s+(.+?)\s*$/', $line, $m ) ) {
            $failures[] = $m[ 1 ];
        }
    }
    return $failures;
}

## $clusters with 'active' as step 3 leaves it: [ name => entry ]. An --activate cluster is
## checked by --activate itself, which also turns its probe on.
function dry_run_cluster_activity( array $clusters, array $active ) {
    foreach ( $clusters as $name => $c ) {
        if ( is_array( $c ) ) {
            $clusters[ $name ][ 'active' ] = isset( $active[ $name ] );
        }
    }
    return $clusters;
}

## How much of step 8 a run checks: 'all' with --apply, or on a dry run with nothing to change
## (the host as it stands is the result); 'unchanged' otherwise, the checks no change here affects.
function verify_scope( $apply, $pending ) {
    return $apply || (int) $pending === 0 ? 'all' : 'unchanged';
}

## The fixed $admin_email the roles' main branch wrote into every listen-config.php: an address
## of one institution, not each site's own.
function roles_former_default_admin_email() {
    return 'us3-admin@biophysics.uleth.ca';
}

## global_config.php's $global_site_admin_email, which common sends submission-failure and outage
## notices to, from listen-config.php's $admin_email (the host's administrator; an instance page's
## $admin_email is that instance's contact), or from --site-admin-email ($given). Without one,
## root@localhost, as gridctl's notices fall back. The roles' former default is never copied: it
## is an [input], and once copied a note. [ status, managed line or null ].
function site_admin_email_change( array $gc, array $listen, $given = null ) {
    $site_admin = trim( (string) ( $listen[ 'admin_email' ] ?? '' ) );
    $current    = trim( (string) ( $gc[ 'global_site_admin_email' ] ?? '' ) );
    if ( $given !== null ) {
        return $current === $given ? [ 'ok', null ] : [ 'todo', '$global_site_admin_email = ' . var_export( $given, true ) . ';' ];
    }
    if ( strcasecmp( $site_admin, roles_former_default_admin_email() ) === 0 ) {
        return [ $current === '' ? 'input' : ( $current === $site_admin ? 'note' : 'ok' ), null ];
    }
    ## A set address stays (an earlier --site-admin-email or a hand edit); only an unset one, or the
    ## root@localhost fallback once listen-config.php has an address, is filled in.
    if ( $current !== '' && ( $current !== 'root@localhost' || $site_admin === '' ) ) {
        return [ 'ok', null ];
    }
    $site_admin = $site_admin === '' ? 'root@localhost' : $site_admin;
    if ( $current === $site_admin ) {
        return [ 'ok', null ];
    }
    return [ 'todo', '$global_site_admin_email = ' . var_export( $site_admin, true ) . ';' ];
}

## 1 for a FAIL, or for work an --apply left open; 3 for a dry run with an open [input], so a
## caller can refuse before pulling new code onto the host; otherwise 0.
function upgrade_exit_code( $apply, $failures, $needs_input, $declined ) {
    if ( $failures ) {
        return 1;
    }
    if ( $apply ) {
        return ( $needs_input || $declined ) ? 1 : 0;
    }
    return $needs_input ? 3 : 0;
}

## A precondition that later steps write on top of. Stop before changing
## anything else, so a half-upgraded host is not left behind.
function fatal( $msg ) {
    global $changes;
    report( 'FAIL', $msg );
    error_exit( "cannot continue: $msg\n"
                . ( $changes ? "$changes change(s) were already made; see the backup directory." : "Nothing was changed." ) );
}

## Create this run's backup directory, once, in a known absolute place. Called
## before anything that backs a file up, so utility.php's relative default
## ("backup-<timestamp>-pid<pid>" in the current directory) is never the
## one used.
function ensure_backup_dir() {
    global $util_backup_dir, $backup_prefix;
    if ( !isset( $util_backup_dir ) || !strlen( $util_backup_dir ) ) {
        backup_dir_init( $backup_prefix );
        echo "Backups for this run: $util_backup_dir\n";
    }
    return $util_backup_dir;
}

## Where backup_file() puts a copy of $path, and a place to save other originals.
function backup_path( $name ) {
    return ensure_backup_dir() . '/' . basename( $name );
}

## The $common_dir value every other on-disk default already assumes for a
## us3lims-roles-laid-out host: webinfo's and newinst's own config templates
## both hardcode '/srv/www/htdocs/common/' for exactly this reason (the
## real roles layout, not the dev Docker container's /var/www/html/common/).
## Pure so step 9's instance catch-up can be tested without a live host.
function common_dir_default( $wwwpath ) {
    return rtrim( $wwwpath, '/' ) . '/common/';
}

## Names a file this run creates in the run's created.txt, once, so a backout deletes it.
function record_created( $path ) {
    global $created_recorded;
    if ( isset( $created_recorded[ $path ] ) ) {
        return;
    }
    $created_recorded[ $path ] = true;
    file_put_contents( ensure_backup_dir() . '/created.txt', "$path\n", FILE_APPEND );
}

## A copy of a file this script appends to, taken once per file, so the append can
## be undone. write_file() already backs up what it rewrites; the ssh files are
## appended to instead, and were the one change with nothing to roll back to.
## $label rather than backup_path(): two accounts each have a known_hosts, and
## keying on the basename alone would have one overwrite the other.
function backup_append_target( $path, $label ) {
    global $append_backups;

    if ( !isset( $append_backups ) ) {
        $append_backups = [];
    }
    if ( array_key_exists( $path, $append_backups ) ) {
        return $append_backups[ $path ];
    }

    ## Absent is a restorable state too: rollback means deleting the file.
    if ( !is_file( $path ) ) {
        record_created( $path );
        return $append_backups[ $path ] = '(did not exist)';
    }

    $dest = ensure_backup_dir() . '/' . $label;

    return $append_backups[ $path ] = ( @copy( $path, $dest ) && chmod( $dest, 0600 ) ) ? $dest : '';
}

## capture() and config_vars() now live in utility.php: migrate_people_audit_utc.php
## needs config_vars() too, to read an instance's config.php without
## this script's own $gdb/$old_listen/global_config.php setup.

## $why is set to php -l's complaint when the file does not parse.
function lint_ok( $file, &$why = null ) {
    list( $out, $err, $rc ) = capture( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $file ) );
    $why = $rc === 0 ? '' : trim( $err . "\n" . $out );
    return $rc === 0;
}

## Whether there is someone at a terminal to answer a question. Without this
## check utility.php's get_yn_answer() spins forever when readline() hits EOF,
## which is what happens under cron, Ansible or any other automation.
function interactive() {
    return function_exists( 'posix_isatty' ) && @posix_isatty( STDIN );
}

## Ask a yes/no question, or stop with an explanation if nobody can answer.
function ask_yn( $question, $hint = 'rerun with --yes to accept' ) {
    if ( !interactive() ) {
        error_exit( "$question\nThere is no terminal to answer on; $hint. Nothing further was changed." );
    }
    echoline( '=' );
    while ( true ) {
        $answer = readline( "$question (y or n) : " );
        if ( $answer === false ) {
            ## EOF: readline keeps returning false, so never loop on it.
            error_exit( "input ended while waiting for an answer; nothing further was changed" );
        }
        $answer = strtolower( trim( $answer ) );
        if ( $answer === 'y' || $answer === 'n' ) {
            apply_log_line( "$question (y or n) : $answer" );
            return $answer === 'y';
        }
    }
}

## --apply carries out what --check listed without asking; only an unanswerable [input] stops it.
function confirm( $question ) {
    global $assume_yes, $apply, $declined;
    $answer = $assume_yes || $apply || ask_yn( $question );
    if ( !$answer && $apply ) {
        $declined++;
    }
    return $answer;
}

## Trusting a freshly scanned host key is not something --yes should decide: it
## would turn StrictHostKeyChecking=yes back into accept-new. Unattended runs
## report the fingerprints instead, and install nothing.
function confirm_host_keys( $question ) {
    global $accept_keys, $apply, $declined;
    if ( $accept_keys ) {
        return true;
    }
    $answer = interactive() ? ask_yn( $question, 'rerun with --accept-host-keys to trust it' ) : false;
    if ( !$answer && $apply ) {
        $declined++;
    }
    return $answer;
}

## Write a file after backing up the original. Rewriting an existing file
## truncates it in place, so it keeps its owner, group and mode: a switch to
## writing a temp file and renaming it would have to restore all three.
## $verify lints the result and restores the previous contents if it does not parse, so a
## bad rewrite never stays live: global_config.php and listen-config.php are both
## loaded by running services.
function write_file( $path, $contents, $verify = true ) {
    global $changes, $written_backups;
    $saved = null;
    $before = is_file( $path ) ? file_get_contents( $path ) : false;
    if ( is_file( $path ) ) {
        ## Once per run: a second rewrite would replace the original with the first rewrite.
        if ( !isset( $written_backups[ $path ] ) ) {
            ensure_backup_dir();
            backup_file( $path );
            $written_backups[ $path ] = true;
        }
        $saved = backup_path( $path );
    } else {
        record_created( $path );
    }
    if ( file_put_contents( $path, $contents ) === false ) {
        error_exit( "could not write $path" );
    }
    if ( $verify && !lint_ok( $path, $why ) ) {
        if ( $before !== false && file_put_contents( $path, $before ) !== false ) {
            error_exit( "the new $path does not parse (" . reason( $why ) . ")\n"
                        . "Its previous contents have been restored; the original is in $saved. Nothing further was changed." );
        }
        error_exit( "the new $path does not parse (" . reason( $why ) . ")\n"
                    . "It could NOT be restored automatically"
                    . ( $saved === null ? " (there was no original)" : "; restore it by hand from $saved" ) . "." );
    }
    $changes++;
}

## Run a command as another account, returning its exit status. $output is its
## stdout and $errors its stderr, kept apart so a caller can both read a value
## the command printed and report why it failed. ssh writes banners and warnings
## to stderr, so merging the two would corrupt a parsed result.
function run_as( $account, $cmd, &$output = null, &$errors = null ) {
    list( $out, $err, $rc ) = capture( 'su -s /bin/sh ' . escapeshellarg( $account ) . ' -c ' . escapeshellarg( $cmd ) );
    $output = trim( $out );
    $errors = trim( $err );
    return $rc;
}

## Parses 'systemctl show -p A -p B ... unit' output into an associative
## array, independent of line order or which properties were asked for.
## Deliberately NOT using --value (which prints only the bare values, one per
## line, in whatever order systemd feels like -- see the bug note below):
## the labeled 'Property=value' form this parses is the only shape systemd
## actually documents a contract for, so a caller can pick a property out by
## name and never again depend on an ordering systemd doesn't promise.
function systemctl_show_properties( $output ) {
    $props = [];
    foreach ( explode( "\n", (string) $output ) as $line ) {
        if ( preg_match( '/^([A-Za-z0-9_]+)=(.*)$/', $line, $m ) ) {
            $props[ $m[ 1 ] ] = $m[ 2 ];
        }
    }
    return $props;
}

## Classify the us3-listen systemd unit's configured account from
## systemctl's own raw output, pure so the decision is testable without a
## live systemd. $rc is systemctl show's own exit status; $loadState and
## $user are the unit's LoadState/User property values, already picked out
## by name (systemctl_show_properties() above) -- never assumed to be in any
## particular line order.
##
## $rc stays 0 and $user stays '' for a unit that was never installed at
## all (a dev/test host, or one not built by us3lims-roles, or a fresh
## host before roles has run yet) -- systemctl show still succeeds and
## reports default/empty property values rather than failing outright, so
## $loadState ('not-found' instead of 'loaded') is what actually
## distinguishes "not installed" from "installed with no User= line",
## which $user alone cannot tell apart (both read '').
##
## THE BUG this answers: --check
## reported "All checks passed" on a host whose us3-listen unit had no
## User= line at all. gridctl's services.php refuses to start as
## root, so that host could never actually start the gridctl services --
## not a style nit, a host that can never come up after a reboot.
##
## THE FOLLOW-UP BUG: an earlier fix read $loadState/$user
## positionally off 'systemctl show -p LoadState -p User --value''s two
## output lines, assuming systemd always prints them in the -p flag order.
## On systemd 239 it prints User before LoadState -- the reverse -- so
## every host on that version read $user into $loadState's slot and vice
## versa, and the check passed on every one of 12 variants tried, including
## a unit with no User= line at all: the exact case this was written to
## catch. Fixed by dropping --value for the labeled 'Property=value' form
## (systemctl_show_properties() above) and reading each property by name,
## which cannot be thrown off by any ordering systemd chooses on any
## version, past or future.
function us3_listen_unit_user_outcome( $rc, $loadState, $user ) {
    if ( $rc !== 0 ) {
        return [ 'note', "could not query the us3-listen systemd unit (systemctl exited $rc);"
                        . " skipping the User= check" ];
    }

    if ( $loadState !== 'loaded' ) {
        return [ 'note', "us3-listen.service is not installed on this host ($loadState);"
                        . " skipping the User= check" ];
    }

    if ( $user === '' || $user === 'root' ) {
        return [ 'FAIL', "the us3-listen systemd unit has no User=us3 ("
                        . ( $user === '' ? 'unset, defaults to root' : 'explicitly set to root' )
                        . "); services.php now refuses to start as root, so gridctl can never actually"
                        . " start on this host until the unit is fixed: systemctl edit us3-listen"
                        . " and add 'User=us3' under [Service], then systemctl daemon-reload" ];
    }

    if ( $user !== 'us3' ) {
        return [ 'FAIL', "the us3-listen systemd unit runs as '$user', not us3; services.php refuses"
                        . " to start as anything but us3" ];
    }

    return [ 'ok', "the us3-listen systemd unit runs as us3" ];
}

## A gridctl daemon script's basename, matched against an ExecStart=/cron/
## rc.local line.
## services.php start is the documented launcher (uslims_upgrade.php --help's
## own procedure, step 4: "Restart services") for all four daemons at once --
## an entry naming it directly (a systemd
## unit, a root @reboot cron line, rc.local) started every gridctl daemon
## exactly as much as one naming listen.php or esign.php by name, but none
## of those checks ever matched it, since it names none of the four scripts
## literally. \bstart\b distinguishes it from "services.php stop", which
## starts nothing.
function gridctl_daemon_script_pattern() {
    return '#\b(listen|manage-us3-pipe|submitctl|esign)\.php\b|\bservices\.php\b#';
}

## us3_listen_unit_user_outcome() above
## only ever checked the one unit us3lims-roles itself installs
## (us3-listen.service) -- a DIFFERENT systemd unit someone else added
## with no User= line, a root crontab's @reboot entry, or an /etc/rc.local
## line, could each just as easily start a gridctl daemon as root on the
## next reboot, with nothing here to catch any of them.
##
## Pure (no systemctl/cron/file-read calls of its own), so the decision is
## testable without a live system -- same reasoning as every other
## process/unit check in this file. Each input is already-gathered data:
## $service_units is [ unit_name => [ 'ExecStart' => ..., 'User' => ... ] ]
## for every OTHER installed .service unit (us3-listen.service itself is
## excluded by the caller, already checked above); $cron_lines is every
## line from /etc/crontab and /etc/cron.d/*, concatenated; $rc_local is
## /etc/rc.local's contents, or '' if it does not exist.
##
## $root_crontab: root's own personal crontab (`crontab -l -u root`). A
## line there runs as root unconditionally, with no user column of its own
## to read, so $cron_lines alone cannot cover it. Checked separately, every
## matching line counts, not just @reboot ones: unlike the system crontab,
## there is no OTHER user a personal crontab's line could belong to for
## this one to rule out.
## @return list<string> one message per risk found; empty when none are.
function other_root_start_risks( array $service_units, array $cron_lines, $rc_local, $root_crontab = '', $service_user = 'us3' ) {
    $pattern = gridctl_daemon_script_pattern();
    $risks   = [];
    $quoted  = preg_quote( $service_user, '#' );
    ## Handed to the service account first (runuser, su, sudo).
    $handoff = function ( $command ) use ( $quoted ) {
        return (bool) preg_match( "#\b(runuser\s+(-u|-l|--user=?)\s*$quoted|su\s+(-\s+|-l\s+)?$quoted|sudo\s+(-u|--user=?)\s*$quoted)\b#", $command );
    };
    ## Starts a daemon: names a daemon script, or calls services.php for anything but status, and
    ## is not handed to the service account first.
    $starts  = function ( $command ) use ( $pattern, $handoff ) {
        return preg_match( $pattern, $command ) && !$handoff( $command )
            && ( preg_match( '#\b(listen|manage-us3-pipe|submitctl|esign)\.php\b#', $command )
                 || preg_match( '#\bservices\.php(?!\s+status\b)#', $command ) );
    };

    ## Any Exec line (start, reload, stop) running services.php or a daemon script, as any account but
    ## the service account: every one of them runs gridctl code.
    foreach ( $service_units as $unit => $props ) {
        ## Each Exec line on its own: one handed to us3 does not cover another that is not.
        $as_root = array_filter( array_intersect_key( $props, array_flip( preg_grep( '/^Exec/', array_keys( $props ) ) ) ),
                                 function ( $line ) use ( $pattern, $handoff ) {
                                     return preg_match( $pattern, $line ) && !$handoff( $line );
                                 } );
        if ( !$as_root ) {
            continue;
        }
        $user = $props[ 'User' ] ?? '';
        if ( $user !== $service_user ) {
            $risks[] = "$unit runs gridctl with no User=$service_user ("
                     . ( $user === '' ? 'unset, defaults to root'
                       : ( $user === 'root' ? 'explicitly set to root' : "set to $user" ) ) . ')';
        }
    }

    ## /etc/crontab and /etc/cron.d/* name the user after the schedule: five time fields, or one
    ## @word (@reboot, @hourly, ...). Any schedule counts, not only @reboot.
    foreach ( $cron_lines as $line ) {
        if ( preg_match( '/^\s*(#|$)/', $line ) || preg_match( '/^\s*[A-Za-z_][A-Za-z0-9_]*\s*=/', $line ) ) {
            continue;
        }
        if ( !preg_match( '/^\s*(@\S+|(?:\S+\s+){4}\S+)\s+(\S+)\s+(.*)$/', $line, $m ) || !$starts( $m[ 3 ] ) ) {
            continue;
        }
        ## A per-user crontab line has no user column; its "user" field is then the command.
        if ( strpos( $m[ 2 ], '/' ) !== false
             || in_array( $m[ 2 ], [ 'php', 'bash', 'sh', 'nohup', 'cronic', 'cd', 'sudo', 'runuser', 'env' ], true ) ) {
            continue;
        }
        if ( $m[ 2 ] !== $service_user ) {
            $risks[] = ( preg_match( '/^[aeiou]/i', $m[ 2 ] ) ? 'an' : 'a' ) . " {$m[2]} "
                     . ( $m[ 1 ] === '@reboot' ? '@reboot ' : '' ) . "cron entry runs gridctl: " . trim( $line );
        }
    }

    foreach ( explode( "\n", (string) $root_crontab ) as $line ) {
        if ( preg_match( '/^\s*#/', $line ) || trim( $line ) === '' ) {
            continue;
        }
        if ( $starts( $line ) ) {
            $risks[] = "an entry in root's own crontab starts a gridctl daemon: " . trim( $line );
        }
    }

    ## A line continued with a backslash is one command.
    foreach ( explode( "\n", preg_replace( '/\\\\\s*\n/', ' ', (string) $rc_local ) ) as $line ) {
        if ( !preg_match( '/^\s*#/', $line ) && $starts( $line ) ) {
            $risks[] = "/etc/rc.local starts a gridctl daemon, and rc.local always runs as root";
            break;
        }
    }

    return $risks;
}

## Match leftover retired-controller entries, not an active job-processing service.
## Include commented lines so the operator cannot re-enable a removed script.
function gridctl_cron_line( $line ) {
    return (bool) preg_match( '/gridctl(_pro|_dev)?\.php/', $line );
}

## Remove stale entries if present; per-job monitoring already handles jobs.
function fix_crontab( $text ) {
    $out = [];
    foreach ( explode( "\n", $text ) as $line ) {
        if ( gridctl_cron_line( $line ) ) {
            continue;
        }
        $out[] = $line;
    }
    ## crontab(1) rejects a file whose last line has no newline. Normalize to one,
    ## whatever the source did: capture()'s array form drops it, and an /etc file
    ## may or may not have it.
    return rtrim( implode( "\n", $out ), "\n" ) . "\n";
}

## fix_crontab() removes only the gridctl cron entries, so every other line must
## survive. /etc/crontab carries
## the nightly backup ("cronic php .../uslims_daily_backup.php"), and a line lost
## here would stop the backups without saying so.
function crontab_lines_lost( $before, $after ) {
    $expected = [];
    foreach ( explode( "\n", $before ) as $line ) {
        if ( trim( $line ) !== '' && !gridctl_cron_line( $line ) ) {
            $expected[] = $line;
        }
    }
    return array_values( array_diff( $expected, explode( "\n", $after ) ) );
}

## Crontabs carrying a leftover retired-controller entry, active or commented: us3's own,
## then system files.
## Keys are 'us3' or a file path. $error is set when us3's crontab could not be
## read at all, which is not the same as there being none.
function old_controller_crontabs( &$error = null ) {
    $found = [];
    $error = '';
    list( $us3_tab, $err, $rc ) = capture( 'crontab -l -u us3' );
    if ( $rc !== 0 && !preg_match( '/no crontab for/i', $err ) ) {
        $error = $err;
    }
    ## capture() drops the final newline, and crontab rejects a file without one.
    $tabs  = [ 'us3' => $us3_tab === '' ? '' : rtrim( $us3_tab, "\n" ) . "\n" ];
    foreach ( array_merge( [ '/etc/crontab' ], glob( '/etc/cron.d/*' ) ?: [] ) as $file ) {
        $tabs[ $file ] = is_file( $file ) ? (string) @file_get_contents( $file ) : '';
    }
    foreach ( $tabs as $where => $text ) {
        foreach ( explode( "\n", $text ) as $line ) {
            if ( gridctl_cron_line( $line ) ) {
                $found[ $where ] = $text;
                break;
            }
        }
    }
    return $found;
}

## Give an account a key (if it has none) and authorize it for a local login
## account, for SSH to the host's own cluster.
function authorize_local_key( $account, $entry, $login_user ) {
    $key = $entry[ 'dir' ] . '/.ssh/id_ed25519';
    if ( !is_file( "$key.pub" ) && run_as( $account, 'mkdir -p -m 700 ~/.ssh && ssh-keygen -q -t ed25519 -N "" -f ' . escapeshellarg( $key ) ) !== 0 ) {
        return false;
    }
    $login = posix_getpwnam( $login_user );
    if ( !$login ) {
        return false;
    }
    $pub  = trim( (string) file_get_contents( "$key.pub" ) );

    ## The web account needs to run squeue/sbatch/scancel, so a forced command is
    ## not available, but nothing needs a tty, forwarding or a tunnel: remote_exec
    ## runs "ssh -n -o BatchMode=yes". Without these an unrestricted key in us3's
    ## authorized_keys is a general-purpose login for whatever runs as the web
    ## account. Spelled out rather than OpenSSH 7.2's "restrict", which an older
    ## sshd rejects outright, taking the whole key line with it.
    if ( $account !== $login_user ) {
        $pub = 'no-agent-forwarding,no-port-forwarding,no-pty,no-user-rc,no-X11-forwarding '
               . $pub;
    }

    $auth = $login[ 'dir' ] . '/.ssh/authorized_keys';
    if ( strpos( (string) @file_get_contents( $auth ), $pub ) === false ) {
        if ( backup_append_target( $auth, "authorized_keys.$login_user" ) === '' ) {
            return false;
        }
        @mkdir( dirname( $auth ), 0700, true );
        file_put_contents( $auth, "$pub\n", FILE_APPEND );
        chown( dirname( $auth ), $login_user );
        chown( $auth, $login_user );
        chmod( $auth, 0600 );
    }
    return true;
}

## A PHP string literal on one line, so each managed setting is one line.
function php_string( $value ) {
    return '"' . addcslashes( $value, "\\\"\$\n\r\t" ) . '"';
}

## A value as PHP source. Strings go through php_string() so embedded newlines stay
## readable in the managed block; everything else is var_export's own form.
function php_value( $value ) {
    return is_string( $value ) ? php_string( $value ) : var_export( $value, true );
}

## The deployed global_config.php.template's entry for one cluster, or null with a
## reason. The template is the reference shape for a national HPC cluster reached
## over SSH, and it ships with the common checkout, so it is on the host already.
function template_cluster( $name, &$why = null ) {
    static $entries = null;
    global $wwwpath;

    if ( $entries === null ) {
        $file = "$wwwpath/common/global_config.php.template";
        if ( !is_file( $file ) ) {
            $entries = [ '__why' => "no template at $file" ];
        } else {
            $vars = config_vars( $file, $read_why );
            $entries = ( $vars === null || !is_array( $vars[ 'cluster_details' ] ?? null ) )
                     ? [ '__why' => "the template could not be read: " . reason( $read_why ) ]
                     : $vars[ 'cluster_details' ];
        }
    }
    if ( isset( $entries[ '__why' ] ) ) {
        $why = $entries[ '__why' ];
        return null;
    }
    if ( !is_array( $entries[ $name ] ?? null ) ) {
        $why = "the template has no '$name' entry";
        return null;
    }
    $why = '';
    return $entries[ $name ];
}

## The inactive 'http' entries --convert-http still has to convert: not active, and not one the
## active-entry loop already deactivated and reported. Pure.
function inactive_http_entries( array $clusters, array $active, array $handled ) {
    $names = [];
    foreach ( $clusters as $name => $c ) {
        if ( is_array( $c ) && !isset( $active[ $name ] ) && !isset( $handled[ $name ] )
             && strtolower( (string) ( $c[ 'submittype' ] ?? '' ) ) === 'http' ) {
            $names[] = (string) $name;
        }
    }
    return $names;
}

## The cluster_config.php probes that are on for a cluster whose global_config.php entry is,
## or after this run will be, inactive. cluster_status.php probes whatever is on there,
## so such a probe keeps reporting a cluster nobody can submit to. Pure.
function probes_to_turn_off( array $probes, array $clusters, array $final_active ) {
    $off = [];
    foreach ( $probes as $name => $probe ) {
        if ( is_array( $probe ) && !empty( $probe[ 'active' ] )
             && is_array( $clusters[ $name ] ?? null ) && array_key_exists( 'active', $clusters[ $name ] )
             && !isset( $final_active[ $name ] ) ) {
            $off[] = (string) $name;
        }
    }
    return $off;
}

## The gfac.cluster_status rows of clusters with no active probe once this run is done. Nothing
## refreshes such a row, and dbinst logs a stale-row warning for it on every page load. Pure.
function status_rows_to_drop( array $row_clusters, array $probes_after ) {
    $drop = [];
    foreach ( $row_clusters as $name ) {
        if ( empty( $probes_after[ $name ][ 'active' ] ) ) {
            $drop[] = (string) $name;
        }
    }
    return $drop;
}

## Whether an entry reaches this host's Slurm: marked local, or its login host is one of $this_host.
function entry_reaches_this_host( array $c, array $this_host ) {
    if ( cluster_entry_is_local( $c[ 'localhost' ] ?? false ) ) {
        return true;
    }
    $login = (string) ( $c[ 'login' ] ?? ( 'us3@' . ( $c[ 'name' ] ?? '' ) ) );
    $at = strrpos( $login, '@' );
    return in_array( strtolower( $at === false ? $login : substr( $login, $at + 1 ) ), $this_host, true );
}

## The active Slurm entries, other than pools, that reach this host. Pure.
function this_host_cluster_entries( array $clusters, array $final_active, array $this_host ) {
    $here = [];
    foreach ( array_keys( $final_active ) as $name ) {
        $c = $clusters[ $name ] ?? null;
        if ( is_array( $c ) && !is_metascheduler_pool_entry( $c )
             && strtolower( (string) ( $c[ 'submittype' ] ?? 'slurm' ) ) === 'slurm'
             && entry_reaches_this_host( $c, $this_host ) ) {
            $here[ (string) $name ] = $c;
        }
    }
    return $here;
}

## Of this_host_cluster_entries(), those that go over ssh to this host for every submit and poll. Pure.
function self_ssh_cluster_entries( array $here ) {
    return array_keys( array_filter( $here, function ( $c ) {
        return !cluster_entry_is_local( $c[ 'localhost' ] ?? false );
    } ) );
}

## Group by partition, eligibility and Slurm resource requests. A stale local
## copy may have different sizing limits or a missing single_node flag.
## An unset queue uses the local default partition. Pure.
function duplicate_cluster_entries( array $here, $default_partition ) {
    $groups = [];
    $resource_keys = array_flip( [ 'sbatch_directives', 'mempercore', 'account', 'qos', 'constraint',
                                  'reservation', 'exclusive', 'sharing' ] );
    foreach ( $here as $name => $c ) {
        $queue = $c[ 'queue' ] ?? $default_partition;
        $resources = array_filter( array_intersect_key( $c, $resource_keys ), function ( $v ) {
            return !in_array( $v, [ null, false, '', [] ], true );
        } );
        ksort( $resources );
        $key = json_encode( [ $queue, cluster_entry_is_local( $c[ 'pmgonly' ] ?? false ),
                              cluster_entry_is_local( $c[ 'pmg' ] ?? false ), $resources ] );
        $groups[ $key ][] = (string) $name;
    }
    return array_values( array_filter( $groups, function ( $g ) { return count( $g ) > 1; } ) );
}

## This host's default Slurm partition, or null when sinfo does not name one.
function local_default_partition() {
    list( $out, , $rc ) = capture( 'sinfo -h -o %P' );
    foreach ( $rc === 0 ? explode( "\n", $out ) : [] as $line ) {
        if ( substr( trim( $line ), -1 ) === '*' ) {
            return substr( trim( $line ), 0, -1 );
        }
    }
    return null;
}

## The cluster_config.php each LIMS instance's submission page reads, by instance: its own, else the
## site's, else uslims3_newlims'. The first that exists is used and they are not merged. null when
## there is none. Consistent with dbinst's lib/utility.php.
function instance_cluster_lists( $wwwpath ) {
    $lists = [];
    foreach ( glob( "$wwwpath/uslims3/*/lib/utility.php" ) ?: [] as $utility ) {
        $docroot  = dirname( dirname( $utility ) );
        $instance = basename( $docroot );
        if ( in_array( $instance, [ 'uslims3_newlims', 'uslims3_data' ], true ) ) {
            continue;
        }
        $lists[ $instance ] = null;
        foreach ( [ "$docroot/cluster_config.php", "$wwwpath/uslims3/cluster_config.php",
                    "$wwwpath/uslims3/uslims3_newlims/cluster_config.php" ] as $file ) {
            if ( is_file( $file ) ) {
                $lists[ $instance ] = $file;
                break;
            }
        }
    }
    return $lists;
}

## Which of $names each cluster_config.php keeps off the submission page, by file: [ file =>
## [ 'instances' => [ ... ], 'names' => [ ... ] ] ]. $lists is instance_cluster_lists()' result and
## $configs each file's $cluster_configuration, null when it could not be read. Pure.
function clusters_hidden_by_lists( array $names, array $lists, array $configs ) {
    $hidden = [];
    foreach ( $lists as $instance => $file ) {
        if ( $file === null || !is_array( $configs[ $file ] ?? null ) ) {
            continue;
        }
        foreach ( $names as $name ) {
            if ( empty( $configs[ $file ][ $name ][ 'active' ] ) ) {
                $hidden[ $file ][ 'instances' ][ $instance ] = $instance;
                $hidden[ $file ][ 'names' ][ $name ]         = $name;
            }
        }
    }
    return $hidden;
}

## The Airavata bridge checkout older releases left under common, or null. Pure.
function airavata_bridge_checkout( $wwwpath ) {
    $dir = rtrim( $wwwpath, '/' ) . '/common/class/ultrascan-airavata-bridge';
    return is_dir( $dir ) ? $dir : null;
}

## The inactive entries left over from Airavata or another scheduler that $in_template says the
## template does not have: nothing can convert them. A site's own Slurm entry is not one, nor is an
## entry with no 'active' key, which the web code treats as active. $file_clusters is the
## --cluster-values file's entries, or null on a run without it, when every entry it wrote counts
## as still wanted. Pure.
function retired_cluster_entries( array $clusters, array $final_active, callable $in_template, $file_clusters = null ) {
    $retired = [];
    foreach ( $clusters as $name => $c ) {
        if ( !is_array( $c ) || isset( $final_active[ $name ] ) || !array_key_exists( 'active', $c ) ) {
            continue;
        }
        $leftover = !empty( $c[ 'airavata' ] ) || strtolower( (string) ( $c[ 'submittype' ] ?? 'slurm' ) ) !== 'slurm';
        $dropped  = $file_clusters !== null && !empty( $c[ 'from_cluster_values' ] ) && !isset( $file_clusters[ $name ] );
        if ( ( $leftover || $dropped ) && !$in_template( (string) $name ) ) {
            $retired[] = (string) $name;
        }
    }
    return $retired;
}

## $text with the entries $names taken out of the array literal assigned to $var (each with
## the comma that separates it from its neighbour), and every top-level "$var[ 'name' ]...;"
## statement for them removed. When a replacement is given, replace the literal
## value in place. $removed lists the names whose literal entry was found. Pure.
function remove_array_entries( $text, $var, array $names, &$removed = null, array $replacements = [] ) {
    $removed = [];
    $tokens  = token_get_all( $text );
    $count   = count( $tokens );
    $want    = array_flip( $names );
    $drop    = [];
    $replace_at = [];
    $tx      = function ( $i ) use ( $tokens ) { return is_array( $tokens[ $i ] ) ? $tokens[ $i ][ 1 ] : $tokens[ $i ]; };
    $blank   = function ( $i ) use ( $tokens ) {
        return is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][ 0 ], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true );
    };
    $next    = function ( $i ) use ( $count, $blank ) { for ( $i++; $i < $count && $blank( $i ); $i++ ); return $i; };
    $prev    = function ( $i ) use ( $blank ) { for ( $i--; $i >= 0 && $blank( $i ); $i-- ); return $i; };
    $closing = function ( $i ) use ( $count, $tx ) {
        $depth = 0;
        for ( ; $i < $count; $i++ ) {
            $t = $tx( $i );
            if ( $t === '[' || $t === '(' ) { $depth++; }
            if ( $t === ']' || $t === ')' ) { if ( --$depth === 0 ) { return $i; } }
        }
        return null;
    };
    $name_at = function ( $i ) use ( $tokens ) {
        return is_array( $tokens[ $i ] ) && $tokens[ $i ][ 0 ] === T_CONSTANT_ENCAPSED_STRING
            ? stripcslashes( substr( $tokens[ $i ][ 1 ], 1, -1 ) ) : null;
    };
    $depth = 0;
    for ( $i = 0; $i < $count; $i++ ) {
        $t = $tx( $i );
        if ( $t === '[' || $t === '(' ) { $depth++; continue; }
        if ( $t === ']' || $t === ')' ) { $depth--; continue; }
        if ( $depth !== 0 || !is_array( $tokens[ $i ] ) || $tokens[ $i ][ 0 ] !== T_VARIABLE || $t !== "\$$var" ) {
            continue;
        }
        $j = $next( $i );
        if ( $j < $count && $tx( $j ) === '=' ) {
            ## The literal itself: drop the named top-level entries.
            $open = $next( $j );
            if ( $open >= $count || !in_array( $tx( $open ), [ '[', 'array' ], true ) ) { continue; }
            if ( $tx( $open ) === 'array' ) { $open = $next( $open ); }
            $close = $closing( $open );
            if ( $close === null ) { continue; }
            $inner = 0;
            $kept  = false;   ## an earlier entry stays, so a removed one takes the comma before it
            for ( $k = $open + 1; $k < $close; $k++ ) {
                $u = $tx( $k );
                if ( $u === '[' || $u === '(' ) { $inner++; continue; }
                if ( $u === ']' || $u === ')' ) { $inner--; continue; }
                $key = $inner === 0 ? $name_at( $k ) : null;
                if ( $key === null ) { continue; }
                $arrow = $next( $k );
                if ( $arrow >= $close || !is_array( $tokens[ $arrow ] ) || $tokens[ $arrow ][ 0 ] !== T_DOUBLE_ARROW ) { continue; }
                if ( !isset( $want[ $key ] ) ) { $kept = true; continue; }
                $value = $next( $arrow );
                if ( $tx( $value ) === 'array' ) { $value = $next( $value ); }
                $end = in_array( $tx( $value ), [ '[', '(' ], true ) ? $closing( $value ) : null;
                if ( $end === null ) { $kept = true; continue; }
                if ( array_key_exists( $key, $replacements ) ) {
                    $start = $next( $arrow );
                    $replace_at[ $start ] = php_value( $replacements[ $key ] );
                    for ( $d = $start + 1; $d <= $end; $d++ ) { $drop[ $d ] = true; }
                    $removed[] = $key;
                    $kept = true;
                    $k = $end;
                    continue;
                }
                $before = $prev( $k );
                if ( $kept && $tx( $before ) === ',' ) {
                    $from = $before;
                } else {
                    $from  = $k;
                    $after = $next( $end );
                    if ( $after < $close && $tx( $after ) === ',' ) { $end = $after; }
                }
                for ( $d = $from; $d <= $end; $d++ ) { $drop[ $d ] = true; }
                $removed[] = $key;
                $k = $end;
            }
            $i = $close;
            continue;
        }
        if ( $j < $count && $tx( $j ) === '[' ) {
            ## A later "$var[ 'name' ]... = ...;" for a removed entry: a whole statement, not a read of it
            ## or the body of an if without braces.
            $key = $name_at( $next( $j ) );
            if ( $key === null || !isset( $want[ $key ] ) ) { continue; }
            $before = $prev( $i );
            $starts = $before < 0 || in_array( $tx( $before ), [ ';', '{', '}' ], true )
                      || ( is_array( $tokens[ $before ] ) && $tokens[ $before ][ 0 ] === T_OPEN_TAG );
            for ( $after = $j; $after < $count && $tx( $after ) === '['; $after = $next( $closing( $after ) ) );
            if ( !$starts || $after >= $count || $tx( $after ) !== '=' ) { continue; }
            $end = $i;
            for ( $level = 0; $end < $count; $end++ ) {
                $u = $tx( $end );
                if ( $u === '[' || $u === '(' ) { $level++; }
                if ( $u === ']' || $u === ')' ) { $level--; }
                if ( $u === ';' && $level === 0 ) { break; }
            }
            if ( $end + 1 < $count && is_array( $tokens[ $end + 1 ] ) && $tokens[ $end + 1 ][ 0 ] === T_WHITESPACE ) {
                $end++;
            }
            for ( $d = $i; $d <= $end; $d++ ) { $drop[ $d ] = true; }
            $i = $end;
        }
    }
    $out = '';
    for ( $i = 0; $i < $count; $i++ ) {
        if ( !isset( $drop[ $i ] ) ) { $out .= $replace_at[ $i ] ?? $tx( $i ); }
    }
    $removed = array_values( array_unique( $removed ) );
    return $out;
}

## The keys a --cluster-values entry may hold and the check each value passes. 'active' and
## 'prediction_cluster_name' are the host's own and never come from the file.
function cluster_value_rules() {
    $match    = function ( $re ) { return function ( $v ) use ( $re ) { return is_string( $v ) && preg_match( $re, $v ) === 1; }; };
    $int_from = function ( $min ) { return function ( $v ) use ( $min ) { return is_int( $v ) && $v >= $min; }; };
    $word     = $match( '/^[A-Za-z0-9][A-Za-z0-9_.:-]*\z/' );
    $list     = function ( $v ) {
        return is_array( $v ) && array_keys( $v ) === array_keys( array_keys( $v ) )
               && count( array_filter( $v, 'is_string' ) ) === count( $v );
    };
    $env      = function ( $v ) {
        return is_string( $v ) && strpbrk( $v, "\r\0" ) === false;
    };
    ## The limits are common's remote_exec's, which refuses anything else.
    $overrides = function ( $v ) {
        $limits = [ 'connect_timeout_seconds' => 300, 'command_timeout_seconds' => 3600, 'copy_timeout_seconds' => 86400 ];
        return is_array( $v ) && $v && !array_filter( array_keys( $v ), function ( $key ) use ( $v, $limits ) {
            return !isset( $limits[ $key ] ) || !is_int( $v[ $key ] ) || $v[ $key ] < 1 || $v[ $key ] > $limits[ $key ];
        } );
    };
    $number   = function ( $v ) { return ( is_int( $v ) || is_float( $v ) ) && $v > 0; };
    return [
        'name'                   => $match( '/^[A-Za-z0-9][A-Za-z0-9.-]*\z/' ),
        'login'                  => $match( '/^[A-Za-z_][A-Za-z0-9._-]*@[A-Za-z0-9][A-Za-z0-9.-]*\z/' ),
        'workdir'                => function ( $v ) {
            return is_string( $v ) && preg_match( '#^/[A-Za-z0-9._/-]+\z#', $v ) && !preg_match( '#(^|/)\.\.(/|\z)#', $v );
        },
        'sshport'                => function ( $v ) { return is_int( $v ) && $v >= 1 && $v <= 65535; },
        'queue'                  => $word,
        'maxtime'                => $int_from( 0 ),
        'ppn'                    => $int_from( 1 ),
        'ppbj'                   => $int_from( 1 ),
        'maxproc'                => $int_from( 1 ),
        'env_script_lines'       => $env,
        'mpi_launcher'           => $match( '/^(mpirun|srun|ibrun)\z/' ),
        'ssh_host_key_policy'    => $match( '/^yes\z/' ),
        'sbatch_directives'      => $list,
        'account'                => $word,
        'qos'                    => $word,
        'constraint'             => $word,
        'reservation'            => $word,
        'sharing'                => $match( '/^(shared|exclusive)\z/' ),
        'tier'                   => $match( '/^(local|national)\z/' ),
        'controller'             => $word,
        'exclusive'              => 'is_bool',
        'usemaxtime'             => 'is_bool',
        'single_node'            => 'is_bool',
        'fixed_capacity'         => 'is_bool',
        'pmg'                    => 'is_bool',
        'pmgonly'                => 'is_bool',
        'wall_override'          => $int_from( 1 ),
        'mempercore'             => $int_from( 1 ),
        'procs_per_mgroup'       => $int_from( 1 ),
        'sbatch_timeout_seconds' => $int_from( 1 ),
        'cg_time_multiplier'     => $number,
        'remote_exec_overrides'  => $overrides,
    ];
}

## What is wrong with a decoded --cluster-values document; empty when it can be used. Names the
## entry and key only: the values are private and these lines reach logs. Pure.
function cluster_values_errors( $doc ) {
    if ( !is_array( $doc ) || !$doc ) {
        return [ "it is not a JSON object with 'clusters' and/or 'local'" ];
    }
    $errors   = [];
    $rules    = cluster_value_rules();
    $sections = [
        'clusters' => [ array_keys( $rules ), [ 'name', 'login', 'workdir', 'sshport', 'queue', 'maxtime', 'ppn', 'ppbj',
                                                'maxproc', 'env_script_lines' ] ],
        'local'    => [ array_keys( local_values_settings( $rules ) ), [ 'env_script_lines' ] ],
    ];
    foreach ( array_diff( array_keys( $doc ), array_keys( $sections ) ) as $other ) {
        $errors[] = "unknown section '$other'";
    }
    foreach ( $sections as $section => list( $allowed, $required ) ) {
        $entries = array_key_exists( $section, $doc ) ? $doc[ $section ] : [];
        if ( !is_array( $entries ) ) {
            $errors[] = "'$section' is not an object";
            continue;
        }
        foreach ( $entries as $name => $entry ) {
            if ( !preg_match( '/^[A-Za-z][A-Za-z0-9_.-]*\z/', (string) $name ) ) {
                $errors[] = "$section has an entry whose name is not a cluster name";
                continue;
            }
            if ( !is_array( $entry ) ) {
                $errors[] = "$section.$name is not an object";
                continue;
            }
            foreach ( array_diff( $required, array_keys( $entry ) ) as $key ) {
                $errors[] = "$section.$name has no $key";
            }
            foreach ( $entry as $key => $value ) {
                if ( !in_array( $key, $allowed, true ) ) {
                    $errors[] = "$section.$name: '$key' cannot be set here";
                } elseif ( placeholder_value( $value ) || !call_user_func( $rules[ $key ], $value ) ) {
                    $errors[] = "$section.$name: $key has a value that is not allowed";
                }
            }
            if ( !empty( $entry[ 'single_node' ] ) && is_int( $entry[ 'maxproc' ] ?? null ) && is_int( $entry[ 'ppn' ] ?? null )
                 && $entry[ 'maxproc' ] > $entry[ 'ppn' ] ) {
                $errors[] = "$section.$name is single_node with maxproc over ppn";
            }
            if ( !empty( $entry[ 'pmgonly' ] ) && empty( $entry[ 'pmg' ] ) ) {
                $errors[] = "$section.$name is pmgonly without pmg";
            }
        }
    }
    foreach ( array_intersect_key( is_array( $doc[ 'clusters' ] ?? null ) ? $doc[ 'clusters' ] : [],
                                   is_array( $doc[ 'local' ] ?? null ) ? $doc[ 'local' ] : [] ) as $name => $unused ) {
        $errors[] = "$name is in both clusters and local";
    }
    return $errors;
}

## The --cluster-values file as [ 'clusters' => ..., 'local' => ... ], with $errors saying why it
## cannot be used. $owner is the only account that may own it.
function cluster_values_load( $path, &$errors = null, $owner = 0 ) {
    $errors = [];
    $none   = [ 'clusters' => [], 'local' => [] ];
    if ( is_link( $path ) || !is_file( $path ) ) {
        $errors[] = 'it is not a regular file';
        return $none;
    }
    if ( fileowner( $path ) !== $owner || ( fileperms( $path ) & 0077 ) !== 0 ) {
        $errors[] = 'it must be owned by root and readable by root only (chmod 0600)';
        return $none;
    }
    $doc    = json_decode( (string) file_get_contents( $path ), true );
    $errors = json_last_error() !== JSON_ERROR_NONE ? [ 'it is not valid JSON: ' . json_last_error_msg() ]
                                                   : cluster_values_errors( $doc );
    return $errors ? $none : $doc + $none;
}

## A remote entry as written: the file's, plus what the host itself decides. An entry that was not
## already a Slurm one stays off, as with --convert-http. Pure.
function cluster_values_entry( array $want, $have ) {
    $have  = is_array( $have ) ? $have : [];
    $slurm = strtolower( (string) ( $have[ 'submittype' ] ?? 'slurm' ) ) === 'slurm';
    ## from_cluster_values: --remove-retired leaves it alone on a run without the file, and a later
    ## run with the file sees a hand edit by it.
    $entry = [ 'active' => $slurm && !empty( $have[ 'active' ] ),
               'from_cluster_values' => cluster_values_fingerprint( $want ) ] + $want;
    if ( isset( $have[ 'prediction_cluster_name' ] ) ) {
        $entry[ 'prediction_cluster_name' ] = $have[ 'prediction_cluster_name' ];
    }
    return $entry;
}

## What an entry's settings are recognized by, without the keys the host decides. Pure.
function cluster_values_fingerprint( array $entry ) {
    unset( $entry[ 'active' ], $entry[ 'prediction_cluster_name' ], $entry[ 'from_cluster_values' ] );
    ksort( $entry );
    return hash( 'sha256', serialize( $entry ) );
}

## The keys of a remote entry the file would change although the entry is not as the file last
## left it, so someone may have set them by hand. A missing entry, or an Airavata one, has nothing
## of the site's to lose. Pure.
function cluster_edited_keys( $have, array $want ) {
    if ( !is_array( $have ) || strtolower( (string) ( $have[ 'submittype' ] ?? 'slurm' ) ) !== 'slurm'
         || ( $have[ 'from_cluster_values' ] ?? null ) === cluster_values_fingerprint( $have ) ) {
        return [];
    }
    $host = [ 'active' => 1, 'prediction_cluster_name' => 1, 'from_cluster_values' => 1 ];
    return cluster_entry_changes( array_diff_key( $have, $host ), $want );
}

## The settings of a local entry that the file may hold. Pure.
function local_values_settings( array $entry ) {
    return array_intersect_key( $entry, [ 'env_script_lines' => 1, 'maxtime' => 1, 'usemaxtime' => 1, 'tier' => 1 ] );
}

## A local entry with the file's settings and their fingerprint. Pure.
function local_values_entry( array $have, array $want ) {
    $entry = $want + $have;
    $entry[ 'local_cluster_values' ] = cluster_values_fingerprint( local_values_settings( $entry ) );
    return $entry;
}

## As cluster_edited_keys(), for a local entry: a setting it lacks is not an edit. Pure.
function local_edited_keys( array $have, array $want ) {
    $now = local_values_settings( $have );
    if ( ( $have[ 'local_cluster_values' ] ?? null ) === cluster_values_fingerprint( $now ) ) {
        return [];
    }
    return array_keys( array_filter( $now, function ( $v, $k ) use ( $want ) {
        return array_key_exists( $k, $want ) && $want[ $k ] !== $v;
    }, ARRAY_FILTER_USE_BOTH ) );
}

## The keys whose values differ between two entries, in either direction. Pure.
function cluster_entry_changes( $have, array $want ) {
    $have    = is_array( $have ) ? $have : [];
    $changed = [];
    foreach ( array_keys( $have + $want ) as $key ) {
        if ( !array_key_exists( $key, $have ) || !array_key_exists( $key, $want )
             || !config_value_matches( $have[ $key ], $want[ $key ] ) ) {
            $changed[] = (string) $key;
        }
    }
    return $changed;
}

## Apply one generated cluster assignment to the deployed PHP literal. Keep unrelated
## expressions and comments as source: a host may compute its login or work directory.
function edit_cluster_setting( $source, array $keys, $value ) {
    $tokens = [];
    $offset = 0;
    foreach ( token_get_all( $source ) as $token ) {
        $word = is_array( $token ) ? $token[ 1 ] : $token;
        if ( !is_array( $token ) || !in_array( $token[ 0 ], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
            $tokens[] = [ $word, $offset ];
        }
        $offset += strlen( $word );
    }
    $words = array_column( $tokens, 0 );
    ## Skip a whole nested expression when scanning for an array separator.
    $end_of = function ( $i ) use ( $words ) {
        $level = 0;
        for ( ; isset( $words[ $i ] ); ++$i ) {
            $word = $words[ $i ];
            if ( !$level && in_array( $word, [ ',', ']', ')', ';' ], true ) ) { break; }
            if ( in_array( $word, [ '[', '(', '{', '${' ], true ) ) { ++$level; }
            if ( in_array( $word, [ ']', ')', '}' ], true ) ) { --$level; }
        }
        return $i;
    };
    $matches_key = function ( $word, $key ) {
        return $word === var_export( $key, true ) || $word === '"' . addcslashes( $key, '"\\$' ) . '"';
    };
    $candidate = null;
    $scope = 0;
    foreach ( $words as $i => $word ) {
        if ( $word === '{' || $word === '${' ) { ++$scope; continue; }
        if ( $word === '}' ) { --$scope; continue; }
        if ( $scope !== 0 || $word !== '$cluster_details' ) { continue; }
        $previous = trim( $words[ $i - 1 ] ?? '' );
        if ( !in_array( $previous, [ '<?php', ';', '}' ], true ) ) { continue; }
        $pos = $i + 1;
        $depth = 0;
        while ( isset( $keys[ $depth ] ) && ( $words[ $pos ] ?? '' ) === '['
                && $matches_key( $words[ $pos + 1 ] ?? '', $keys[ $depth ] )
                && ( $words[ $pos + 2 ] ?? '' ) === ']' ) {
            $pos += 3;
            ++$depth;
        }
        if ( ( $words[ $pos ] ?? '' ) !== '=' ) { continue; }
        $candidate = [ $pos + 1, $depth ];
    }
    if ( $candidate === null && count( $keys ) === 1 ) {
        ## Sites can build their array entirely with individual assignments.
        $base = preg_replace( '/\?>\s*$/', '', rtrim( $source ) );
        return $base . "\n" . '$cluster_details[ ' . var_export( $keys[ 0 ], true ) . ' ] = ' . $value . ";\n";
    }
    if ( $candidate === null ) {
        throw new RuntimeException( 'no editable $cluster_details definition found' );
    }
    list( $pos, $depth ) = $candidate;
    while ( isset( $keys[ $depth ] ) ) {
        if ( strtolower( $words[ $pos ] ) === 'array' ) { ++$pos; }
        if ( !in_array( $words[ $pos ], [ '(', '[' ], true ) ) {
            throw new RuntimeException( 'computed cluster entry: apply the reported change in its source' );
        }
        $close = $words[ $pos ] === '(' ? ')' : ']';
        ++$pos;
        $key = $keys[ $depth++ ];
        $separator = '';
        while ( $words[ $pos ] !== $close ) {
            if ( $matches_key( $words[ $pos ], $key ) && ( $words[ $pos + 1 ] ?? '' ) === '=>' ) {
                $pos += 2;
                continue 2;
            }
            $pos = $end_of( $pos );
            if ( ( $words[ $pos ] ?? '' ) === ',' ) {
                ++$pos;
            } elseif ( ( $words[ $pos ] ?? '' ) === $close ) {
                $separator = ',';
            } else {
                throw new RuntimeException( 'could not locate the end of a cluster setting' );
            }
        }
        foreach ( array_reverse( array_slice( $keys, $depth ) ) as $child ) {
            $value = '[ ' . var_export( $child, true ) . ' => ' . $value . ' ]';
        }
        $addition = $separator . "\n    " . var_export( $key, true ) . ' => ' . $value . "\n";
        return substr_replace( $source, $addition, $tokens[ $pos ][ 1 ], 0 );
    }
    $last = $end_of( $pos ) - 1;
    $length = $tokens[ $last ][ 1 ] + strlen( $words[ $last ] ) - $tokens[ $pos ][ 1 ];
    return substr_replace( $source, $value, $tokens[ $pos ][ 1 ], $length );
}

## Apply cluster assignments to the source that precedes them.
function fold_cluster_settings( $text, array &$settings ) {
    foreach ( $settings as $target => $line ) {
        if ( strpos( $target, '$cluster_details[' ) !== 0 ) { continue; }
        $literal = "'(?:[^'\\\\]|\\\\.)*'";
        if ( !preg_match( '/^' . preg_quote( '$cluster_details', '/' ) . "\\[($literal)\\](?:\\[($literal)\\])?$/D", $target, $m ) ) {
            throw new RuntimeException( "edit $target in its source; only cluster and cluster/key assignments can be folded" );
        }
        $keys = [];
        foreach ( array_slice( $m, 1 ) as $key ) {
            $keys[] = strtr( substr( $key, 1, -1 ), [ "\\\\" => "\\", "\\'" => "'" ] );
        }
        $rhs = '';
        $assigned = false;
        foreach ( token_get_all( "<?php " . $line ) as $token ) {
            if ( $assigned ) { $rhs .= is_array( $token ) ? $token[1] : $token; }
            elseif ( $token === '=' ) { $assigned = true; }
        }
        try {
            $text = edit_cluster_setting( $text, $keys, trim( substr( rtrim( $rhs ), 0, -1 ) ) );
        } catch ( RuntimeException $e ) {
            throw new RuntimeException( "$target: " . $e->getMessage() );
        }
        unset( $settings[ $target ] );
    }
    return $text;
}

## Fold historical assignments at their original position. Only this run's
## requested changes may supersede later site or roles assignments.
function managed_block_text( $text, array $managed, $file = null ) {
    $begin = "## BEGIN uslims_upgrade.php settings (edit in or after this block; a line above it is overridden)";
    $end = "## END uslims_upgrade.php settings";
    $expected = preg_replace( '/\?>\s*$/', '', rtrim( $text ) ) . "\n" . implode( "\n", $managed );
    $pending = block_settings( implode( "\n", $managed ) );
    ## Any header text, so a block an earlier run wrote is still found and gets this header.
    $pattern = '/^## BEGIN uslims_upgrade\.php settings[^\r\n]*\R(.*?)^' . preg_quote( $end, '/' ) . '[^\S\r\n]*(?:\R|$)/ms';
    $settings = [];
    $suffix = '';
    if ( preg_match( $pattern, $text, $match, PREG_OFFSET_CAPTURE ) ) {
        $settings = block_settings( $match[1][0] );
        $offset = $match[0][1];
        $suffix = substr( $text, $offset + strlen( $match[0][0] ) );
        $text = fold_cluster_settings( substr( $text, 0, $offset ), $settings );
    }
    $scalars = array_filter( $pending, function ( $target ) {
        return strpos( $target, '$cluster_details[' ) !== 0;
    }, ARRAY_FILTER_USE_KEY );
    $settings = array_replace( $settings, $scalars );
    $text = rtrim( preg_replace( '/\?>\s*$/', '', rtrim( $text ) ) ) . "\n";
    if ( $settings ) {
        $text .= "\n$begin\n" . implode( "\n", $settings ) . "\n$end\n";
    }
    $result = fold_cluster_settings( $text . $suffix, $pending );
    if ( $file !== null ) {
        $problem = config_rewrite_difference( $file, $expected, $result, [], array_keys( $scalars ) );
        if ( $problem !== '' ) { throw new RuntimeException( $problem ); }
    }
    return $result;
}

## $text with each of $entries replacing everything it holds for that cluster: the literal entry
## and every later line, so no older setting shows through. Pure.
function replace_cluster_entries( $text, array $entries ) {
    $names = array_map( 'strval', array_keys( $entries ) );
    $text = remove_array_entries( $text, 'cluster_details', $names, $found, $entries );
    foreach ( array_diff( $names, $found ) as $name ) {
        $text = edit_cluster_setting( $text, [ $name ], php_value( $entries[ $name ] ) );
    }
    return $text;
}

## The variables a config file's $text defines, read from a temporary copy with __DIR__ and
## __FILE__ standing for $file, so an include beside it still resolves.
function config_text_vars( $file, $text, &$why = null ) {
    $copy = '';
    foreach ( token_get_all( $text ) as $token ) {
        $id    = is_array( $token ) ? $token[ 0 ] : null;
        $copy .= $id === T_DIR ? var_export( dirname( $file ), true )
               : ( $id === T_FILE ? var_export( $file, true ) : ( is_array( $token ) ? $token[ 1 ] : $token ) );
    }
    $tmp = tempnam( sys_get_temp_dir(), 'us3up' );
    if ( $tmp === false || file_put_contents( $tmp, $copy ) === false ) {
        $why = 'no temporary copy could be written';
        return null;
    }
    $vars = config_vars( $tmp, $why );
    @unlink( $tmp );
    return $vars;
}

## Why $new must not replace $old in $file: loaded, it has to define the same variables, with $var
## holding exactly $expected. Empty when it may.
function rewrite_problem( $file, $old, $new, $var, array $expected ) {
    return config_rewrite_difference( $file, $old, $new, [ $var => $expected ] );
}

## PHP associative settings are keyed by name. Numeric lists (module lines,
## directives and pool preference lists) retain their original order and types.
function config_value_matches( $left, $right ) {
    if ( $left === $right ) { return true; }
    if ( !is_array( $left ) || !is_array( $right ) || count( $left ) !== count( $right ) ) { return false; }
    if ( array_keys( $left ) !== array_keys( $right ) && !array_filter( array_keys( $left ), 'is_string' ) ) {
        return false;
    }
    foreach ( $left as $key => $value ) {
        if ( !array_key_exists( $key, $right ) || !config_value_matches( $value, $right[ $key ] ) ) { return false; }
    }
    return true;
}

function config_rewrite_difference( $file, $old, $new, array $expected, array $scalar_targets = [] ) {
    $before = config_text_vars( $file, $old, $why );
    $after = config_text_vars( $file, $new, $why_new );
    if ( !is_array( $before ) || !is_array( $after ) ) {
        return 'it could not be loaded: ' . reason( is_array( $before ) ? $why_new : $why );
    }
    $before = array_replace( $before, $expected );
    $differ = [];
    $repeat = null;
    foreach ( array_keys( $before + $after ) as $name ) {
        if ( array_key_exists( $name, $before ) && array_key_exists( $name, $after ) ) {
            if ( config_value_matches( $before[ $name ], $after[ $name ] ) ) { continue; }
            ## A site variable such as a timestamp changes even on two loads of the
            ## identical source. Compare only stable values for unrelated scalars.
            if ( is_scalar( $before[ $name ] ) && gettype( $before[ $name ] ) === gettype( $after[ $name ] )
                 && !array_key_exists( $name, $expected ) && !in_array( '$' . $name, $scalar_targets, true ) ) {
                if ( $repeat === null ) { $repeat = config_text_vars( $file, $old ) ?: []; }
                if ( array_key_exists( $name, $repeat ) && $before[ $name ] !== $repeat[ $name ] ) { continue; }
            }
        }
        $differ[] = "$" . $name;
    }
    return $differ ? 'it would not leave ' . implode( ', ', $differ ) . ' as intended' : '';
}

## Keep the active flag in the editable entry. Rewrite validation rejects configs
## whose probe values cannot be represented by these literal entries.
function rewrite_probe_entries( $text, array $probes, array $names ) {
    return remove_array_entries( $text, 'cluster_configuration', $names, $found,
                                 array_intersect_key( $probes, array_flip( $names ) ) );
}

## The names a cluster entry on this host may use for it.
function this_host_names( $node ) {
    $node = strtolower( $node );
    return [ 'localhost', '127.0.0.1', '::1', $node, explode( '.', $node )[ 0 ] ];
}

## Entries of a --cluster-values file that are in the wrong section for this host. Pure.
function cluster_values_misplaced( array $values, array $clusters, $host_cluster, array $this_host ) {
    $errors = [];
    foreach ( $values[ 'clusters' ] as $name => $entry ) {
        $have = $clusters[ $name ] ?? null;
        if ( is_metascheduler_pool_entry( $have ) ) {
            $errors[] = "$name is a metascheduler pool on this host, not a cluster";
        } elseif ( (string) $name === (string) $host_cluster || entry_reaches_this_host( $entry, $this_host )
             || ( is_array( $have ) && !empty( $have[ 'active' ] ) && entry_reaches_this_host( $have, $this_host ) ) ) {
            $errors[] = "$name is this host's own cluster: its env_script_lines, maxtime, usemaxtime and tier go in 'local'";
        }
    }
    foreach ( $values[ 'local' ] as $name => $entry ) {
        if ( !is_array( $clusters[ $name ] ?? null ) ) {
            $errors[] = "$name is in 'local' but has no entry in global_config.php";
        } elseif ( (string) $name !== (string) $host_cluster && !entry_reaches_this_host( $clusters[ $name ], $this_host ) ) {
            $errors[] = "$name is in 'local' but is not this host's own cluster; its complete entry goes in 'clusters'";
        }
    }
    return $errors;
}

## Whether a config value is one of the template's placeholders.
function placeholder_value( $value ) {
    if ( is_array( $value ) ) {
        return count( array_filter( $value, 'placeholder_value' ) ) > 0;
    }
    return is_string( $value ) && preg_match( '/\bTODO\b/', $value ) === 1;
}

## The template's values conversion writes over a host's entry: those that differ, except 'active',
## which conversion never sets, and a placeholder where the host has its own value. Pure.
function conversion_values( array $want, array $have ) {
    $values = [];
    foreach ( $want as $key => $value ) {
        $own = $have[ $key ] ?? null;
        if ( $key === 'active' || ( array_key_exists( $key, $have ) && $own === $value )
             || ( placeholder_value( $value ) && is_string( $own ) && trim( $own ) !== '' ) ) {
            continue;
        }
        $values[ $key ] = $value;
    }
    return $values;
}

## What still stands between a converted entry and activation. env_script_lines is
## the one the cluster alone can answer: the template carries a TODO for the clusters
## whose module names were never confirmed.
function conversion_blockers( $want, $have ) {
    $blockers = [];
    $final    = conversion_values( $want, (array) $have ) + (array) $have;
    $env      = (string) ( $final[ 'env_script_lines' ] ?? '' );
    if ( trim( $env ) === '' ) {
        $blockers[] = "env_script_lines is empty, so no modules would be loaded";
    } elseif ( placeholder_value( $env ) ) {
        $blockers[] = "env_script_lines still carries the template's TODO; ask the cluster"
                      . " for its module lines";
    }
    if ( trim( (string) ( $final[ 'login' ] ?? '' ) ) === '' ) {
        $blockers[] = "no login account";
    }
    foreach ( [ 'login', 'workdir' ] as $key ) {
        if ( placeholder_value( $final[ $key ] ?? '' ) ) {
            $blockers[] = "$key still carries the template's TODO";
        }
    }
    $blockers[] = "SSH keys and an account on the cluster stay an operator step";
    return $blockers;
}

## jobsubmit.php refuses every job on a single_node cluster whose maxproc
## exceeds ppn, or whose ppn is unusable, so that invariant still holds.
##
## 9b875a0 floored ppn/maxproc at max($cpus, 16) so GA kept 16 processes on a
## smaller appliance, as 4.2.0 did. Tested against real Slurm (20.11.9,
## cons_tres/CR_Core): that floor oversubscribes a node with fewer than 16
## CPUs. sbatch rejects --ntasks-per-node above the node's real CPU count
## outright for 2DSA/PCSA ("CPU count per node can not be satisfied"), and GA
## accepts but pends forever (PartitionConfig) -- worse than the regression
## the floor was added to avoid, since 4.2.0's 2DSA ran fine on such a node.
##
## The first fix replaced the floor with a cap: ppn/maxproc were lowered when
## above $cpus, but never raised when below it. That broke GA the other way
## on every node whose template shipped ppn/maxproc below its real CPU count
## (the stock appliance entry does, at ppn 8 / maxproc 16): GA was lowered to
## 8 processes even on a 16- or 32-CPU node, instead of using the whole node.
## ppn and maxproc are single-node whole-node counts, so a value still at the
## stock template's default (ppn 8, maxproc 16) or unset is set to $cpus,
## raising or lowering as needed. A value above $cpus is lowered. Any other
## value below $cpus is an operator's limit and is kept: capacity settings are
## never raised silently. maxproc never exceeds ppn. ppbj is not a whole-node
## count -- it caps how much of the node one big job (2DSA/PCSA) may use --
## so it keeps the cap-only rule: never raised, only ever lowered to $cpus.
##
## $cpus is the node's effective analysis CPU count (effective_node_cpus()),
## so a reserve Slurm already withholds is not subtracted again here.
##
## Pure: no reads, no writes, no reporting. $c is the cluster's current
## config (only 'ppbj'/'ppn'/'maxproc' are read); returns the three keys this
## cluster should have.
function single_node_sizing( $c, $cpus, array $template = [ 'ppn' => 8, 'maxproc' => 16 ] ) {
    $want = [];
    $want[ 'ppbj' ] = isset( $c[ 'ppbj' ] ) ? (int) $c[ 'ppbj' ] : null;

    foreach ( [ 'ppn', 'maxproc' ] as $key ) {
        $now = isset( $c[ $key ] ) ? (int) $c[ $key ] : null;
        $operator_limit = $now !== null && $now < $cpus && $now !== ( $template[ $key ] ?? null );
        $want[ $key ] = $operator_limit ? $now : $cpus;
    }
    if ( $want[ 'maxproc' ] > $want[ 'ppn' ] ) {
        $want[ 'maxproc' ] = $want[ 'ppn' ];
    }

    if ( $want[ 'ppbj' ] === null || $want[ 'ppbj' ] > $cpus ) {
        $want[ 'ppbj' ] = $cpus;
    }
    ## Still never above ppn: that part of the original invariant stands.
    if ( $want[ 'ppbj' ] > $want[ 'ppn' ] ) {
        $want[ 'ppbj' ] = $want[ 'ppn' ];
    }
    return $want;
}

## What is wrong with a single-node cluster's configured limits against its $cpus: a ppn, ppbj
## or maxproc above the node's CPUs, or a maxproc above ppn. Keyed by the setting. Pure.
function single_node_unfit_limits( $c, $cpus ) {
    $unfit = [];
    foreach ( [ 'ppn', 'ppbj', 'maxproc' ] as $key ) {
        if ( isset( $c[ $key ] ) && (int) $c[ $key ] > $cpus ) {
            $unfit[ $key ] = "$key " . (int) $c[ $key ] . " is above the node's $cpus effective CPUs";
        }
    }
    if ( !isset( $unfit[ 'maxproc' ] ) && isset( $c[ 'maxproc' ], $c[ 'ppn' ] ) && (int) $c[ 'maxproc' ] > (int) $c[ 'ppn' ] ) {
        $unfit[ 'maxproc' ] = "maxproc " . (int) $c[ 'maxproc' ] . " is above ppn " . (int) $c[ 'ppn' ];
    }
    return $unfit;
}

## A node's effective analysis CPUs from its `scontrol -o show node` fields:
## CPUEfctv where Slurm reports it (23.02 and later), otherwise CPUTot less the
## CPUs core specialization withholds (CPUSpecList, or CoreSpecCount whole
## cores). A legacy reduced count (Procs already lowered, no specialization)
## is taken as it is. Pure; null when CPUTot is missing.
function effective_node_cpus( array $f ) {
    if ( isset( $f[ 'CPUEfctv' ] ) && ctype_digit( (string) $f[ 'CPUEfctv' ] ) ) {
        return (int) $f[ 'CPUEfctv' ];
    }
    if ( !isset( $f[ 'CPUTot' ] ) || !ctype_digit( (string) $f[ 'CPUTot' ] ) ) {
        return null;
    }
    $total = (int) $f[ 'CPUTot' ];
    $list  = isset( $f[ 'CPUSpecList' ] ) ? trim( (string) $f[ 'CPUSpecList' ] ) : '';
    if ( $list !== '' && $list !== '(null)' ) {
        $spec = 0;
        foreach ( explode( ',', $list ) as $part ) {
            $range = explode( '-', $part );
            $spec += count( $range ) === 2 ? (int) $range[ 1 ] - (int) $range[ 0 ] + 1 : 1;
        }
        return max( 0, $total - $spec );
    }
    $cores   = isset( $f[ 'CoreSpecCount' ] ) ? (int) $f[ 'CoreSpecCount' ] : 0;
    $threads = isset( $f[ 'ThreadsPerCore' ] ) ? max( 1, (int) $f[ 'ThreadsPerCore' ] ) : 1;
    return max( 0, $total - $cores * $threads );
}

## Nodes of $partition ('' for every node) from `scontrol -o show node`
## output: node name => its fields. Pure.
function scontrol_partition_nodes( $text, $partition ) {
    $nodes = [];
    foreach ( explode( "\n", (string) $text ) as $line ) {
        if ( !preg_match_all( '/(\w+)=(\S*)/', $line, $m, PREG_SET_ORDER ) ) {
            continue;
        }
        $f = [];
        foreach ( $m as $kv ) {
            $f[ $kv[ 1 ] ] = $kv[ 2 ];
        }
        if ( !isset( $f[ 'NodeName' ] ) ) {
            continue;
        }
        if ( $partition !== '' && !in_array( $partition, explode( ',', $f[ 'Partitions' ] ?? '' ), true ) ) {
            continue;
        }
        $nodes[ $f[ 'NodeName' ] ] = $f;
    }
    return $nodes;
}

## env_script_lines with MPICH's Hydra launcher bound to Slurm and inherited
## launcher overrides cleared, as config-lims-mpi-runtime writes on a managed
## install. Unchanged when it already sets HYDRA_RMK. Pure.
function slurm_launcher_env_lines( $lines ) {
    if ( strpos( (string) $lines, 'HYDRA_RMK' ) !== false ) {
        return $lines;
    }
    $add = "export HYDRA_RMK=slurm HYDRA_LAUNCHER=slurm\n"
         . "unset HYDRA_LAUNCHER_EXEC HYDRA_LAUNCHER_EXTRA_ARGS HYDRA_BOOTSTRAP HYDRA_BOOTSTRAP_EXEC HYDRA_HOST_FILE";
    return trim( (string) $lines ) === '' ? $add : rtrim( (string) $lines ) . "\n" . $add;
}

## env_script_lines as written for $name: the host's own cluster also gets the Slurm launcher settings. Pure.
function cluster_env_script_lines( $name, $host_cluster, $lines ) {
    return $name === $host_cluster ? slurm_launcher_env_lines( $lines ) : $lines;
}

## The managed block's assignments keyed by their target, e.g. '$default_local_cluster'.
function block_settings( $block ) {
    $settings = [];
    $current  = '';
    $target   = '';   ## without whitespace, comments or a choice of quotes
    $assigned = false;
    foreach ( token_get_all( "<?php\n$block" ) as $token ) {
        if ( is_array( $token ) && $token[ 0 ] === T_OPEN_TAG ) {
            continue;
        }
        $text = is_array( $token ) ? $token[ 1 ] : $token;
        if ( $text === ';' ) {
            $settings[ $target ] = trim( $current ) . ';';
            $current  = '';
            $target   = '';
            $assigned = false;
        } else {
            $current .= $text;
            $assigned = $assigned || $text === '=';
            if ( !$assigned && !( is_array( $token ) && in_array( $token[ 0 ], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) ) {
                $target .= str_replace( '"', "'", $text );
            }
        }
    }
    return $settings;
}

## Replace a top-level "$name = ...;" assignment in $text with $value.
## The replacement is built in a callback: an exported value put straight into a
## preg_replace() replacement string would have its backslashes and $n
## sequences reinterpreted. $replaced says whether the assignment was found.
function substitute( $text, $name, $value, &$replaced = null ) {
    $count  = 0;
    $result = preg_replace_callback( '/^(\$' . preg_quote( $name, '/' ) . '\s*=\s*)[^;]*;/m',
        function ( $m ) use ( $value ) {
            return $m[ 1 ] . var_export( $value, true ) . ';';
        }, $text, 1, $count );
    if ( $result === null ) {
        ## A pattern failure would otherwise leave $text null and write an empty file.
        error_exit( "could not substitute \$$name: preg error " . preg_last_error() );
    }
    $replaced = $count > 0;
    return $result;
}

## "user:group mode" from a stat() array, for a report() message.
function owner_of( $stat ) {
    $pw = posix_getpwuid( $stat[ 'uid' ] );
    $gr = posix_getgrgid( $stat[ 'gid' ] );
    return ( $pw ? $pw[ 'name' ] : $stat[ 'uid' ] ) . ':' . ( $gr ? $gr[ 'name' ] : $stat[ 'gid' ] )
           . ' ' . decoct( $stat[ 'mode' ] & 07777 );
}

## Jobs that must not have their monitor taken away. In gfac.analysis anything
## past SUBMITTED/RUNNING is at or past job_cleanup()'s import, since "DATA"
## means finished and waiting for its data to be collected; a cleanup.claim
## directory is a worker inside job_cleanup() right now. 'now' and 'claims'
## block, 'stalled' is only worth reporting. An hour is the window
## cleanup_claim_acquire() itself treats as abandoned.
##
## Running processes whose "pid args" line matches $regex, as [ pid => line ].
## Returns null when the process list could not be read, which is not the same as
## nothing matching. This script's own process and its parent are never included.
## Pulled out so a test can pin down the pattern itself (which process
## names it matches, how it avoids matching an unrelated one) without
## needing a real httpd/php-fpm running -- same reasoning as every other
## pure-string-building function in this file.
function web_server_process_regex() {
    return '#^\s*(\d+)\s+(?:\S*/)?(httpd|apache2|nginx|php-fpm)(\s|:|$)#';
}

function processes( $regex ) {
    list( $out, $err, $rc ) = capture( 'ps -eo pid=,args=' );
    if ( $rc !== 0 ) {
        return null;
    }
    $mine  = [ getmypid(), posix_getppid() ];
    $found = [];
    foreach ( explode( "\n", $out ) as $line ) {
        if ( !preg_match( $regex, $line, $m ) ) {
            continue;
        }
        $pid = (int) $m[ 1 ];
        if ( in_array( $pid, $mine, true ) ) {
            continue;
        }
        $found[ $pid ] = trim( $line );
    }
    return $found;
}

## The running jobmonitors, each as [ pid, db, gfacID ]. $error is set when the
## process list could not be read, which must not read as "none running".
function jobmonitors( &$error = null ) {
    $error = '';
    ## Match the launched form only: a php binary followed by the monitor's own
    ## path, then its two arguments. 4.2.0 starts it under "nice -15", which
    ## execs php, so the process still shows php as argv[0]. A looser match would
    ## catch anything merely naming the script.
    $found = processes( '#^\s*(\d+)\s+\S*php[0-9.]*\s+\S*jobmonitor/jobmonitor\.php\s+(\S+)\s+(\S+)#' );
    if ( $found === null ) {
        $error = 'ps failed';
        return [];
    }
    $jms = [];
    foreach ( $found as $pid => $line ) {
        preg_match( '#jobmonitor/jobmonitor\.php\s+(\S+)\s+(\S+)#', $line, $m );
        $jms[ $pid ] = [ 'pid' => $pid, 'db' => $m[ 1 ], 'gfacID' => $m[ 2 ] ];
    }
    return $jms;
}

## Cleanup claims that are still live: taken within the hour, or whose owning
## process is still alive. An older claim with a dead owner was abandoned.
function cleanup_claims( $us3_home ) {
    $claims = [];
    foreach ( glob( "$us3_home/lims/etc/joblog/*/*/cleanup.claim" ) ?: [] as $claim ) {
        $owner = (int) @file_get_contents( "$claim/owner" );
        $age   = time() - (int) @filemtime( $claim );
        ## A recorded owner's liveness is authoritative
        ## when it is checkable at all: ESRCH (errno 3, "No such
        ## process") means genuinely dead, regardless of age; any other
        ## posix_kill() failure (most commonly EPERM, a different account)
        ## proves nothing either way, so the age window still decides, as
        ## it always did when there is no owner recorded to check at all.
        $owner_alive = false;
        if ( $owner ) {
            $owner_alive = @posix_kill( $owner, 0 ) || posix_get_last_error() !== 3;
        }
        if ( $owner_alive || ( !$owner && $age < 3600 ) ) {
            $claims[] = basename( dirname( $claim ) ) . ( $owner ? " (pid $owner)" : '' );
        }
    }
    return $claims;
}

## LIMS cron entries that are still live, as [ where => lines ]. Keys are 'us3'
## or a file path. An upgrade needs these commented out: left running, cron
## restarts the listener or a controller partway through.
function live_lims_crontabs() {
    $lims = lims_cron_script_regex();
    list( $us3_tab, $err, $rc ) = capture( 'crontab -l -u us3' );
    $tabs = [ 'us3' => $rc === 0 ? $us3_tab : '' ];
    ## Keyed by realpath, not the glob path, so a symlink under /etc/cron.d
    ## pointing at a file already seen (its target, or another symlink to the
    ## same target) does not report the same live entry twice under two names.
    $seen = [];
    foreach ( array_merge( [ '/etc/crontab' ], glob( '/etc/cron.d/*' ) ?: [] ) as $file ) {
        if ( !is_file( $file ) ) {
            continue;
        }
        $real = realpath( $file ) ?: $file;
        if ( isset( $seen[ $real ] ) ) {
            continue;
        }
        $seen[ $real ] = true;
        $tabs[ $file ] = (string) @file_get_contents( $file );
    }
    $live = [];
    foreach ( $tabs as $where => $text ) {
        foreach ( explode( "\n", $text ) as $line ) {
            ## A commented entry is exactly what the operator is asked to leave.
            if ( preg_match( '/^\s*#/', $line ) || trim( $line ) === '' ) {
                continue;
            }
            if ( preg_match( $lims, $line ) ) {
                $live[ $where ][] = trim( $line );
            }
        }
    }
    return $live;
}

## The live lines that stop an upgrade. The roles' play idles /etc/crontab only ($job_lines_elsewhere_ok), so
## a job line elsewhere may run on; a line that restarts the listener or a controller never may.
function lims_cron_blocking( array $live, $job_lines_elsewhere_ok ) {
    if ( !$job_lines_elsewhere_ok ) {
        return $live;
    }
    $daemons = '#(gridctl(_pro|_dev)?\.php|listen\.php|jobmonitor\.php)#';
    foreach ( $live as $where => $lines ) {
        if ( $where !== '/etc/crontab' ) {
            $live[ $where ] = array_values( preg_grep( $daemons, $lines ) );
            if ( !$live[ $where ] ) {
                unset( $live[ $where ] );
            }
        }
    }
    return $live;
}

## One line of a command's complaint, for a report() message.
function reason( $text ) {
    $text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );
    return $text === '' ? '' : ( strlen( $text ) > 200 ? substr( $text, 0, 197 ) . '...' : $text );
}

## reason() for an ssh failure: ssh names the account it tried, which stays out of the report. Pure.
function ssh_reason( $text, $login ) {
    $account = explode( '@', (string) $login )[ 0 ];
    return reason( str_replace( [ (string) $login, "$account@", " for $account" ], [ 'its login', '', ' for its login' ], (string) $text ) );
}

## ------------------------------------------------------------- 0. stack code

## Every later step assumes the new code is already deployed: step 2 carries the
## site's values into gridctl's template, and the web code has to be able to
## submit through Slurm. Checking first means a stale checkout is reported
## before anything on the host has been changed, rather than failing partway
## through.
step( "0. Stack code is $required_version or newer" );

## Each repository records its release in a VERSION file at its root. 4.2.0
## carried one too, so a missing file is an unrecognized checkout, not an old one.
function repo_version( $dir ) {
    $file = "$dir/VERSION";
    if ( !is_file( $file ) ) {
        return null;
    }
    $text = trim( (string) @file_get_contents( $file ) );
    return $text === '' ? null : $text;
}

## " (<commit>)", or " (<commit>, modified)" when tracked files differ from it: on a dev host
## every checkout's VERSION reads the same, so the commit is what identifies the code.
function repo_commit( $dir ) {
    ## --no-optional-locks: run as root, a plain status could rewrite a us3 checkout's index.
    $git    = 'git --no-optional-locks -c core.fsmonitor=false -c safe.directory=* -C ' . escapeshellarg( $dir );
    ## An instance copied into webinfo's tree would otherwise report webinfo's commit.
    $top    = trim( (string) shell_exec( "$git rev-parse --show-toplevel 2>/dev/null" ) );
    if ( $top === '' || realpath( $top ) !== realpath( $dir ) ) {
        return ' (not a git checkout)';
    }
    $commit   = trim( (string) shell_exec( "$git rev-parse --short HEAD 2>/dev/null" ) );
    $modified = trim( (string) shell_exec( "$git status --porcelain --untracked-files=no 2>/dev/null" ) ) !== '';
    return " ($commit" . ( $modified ? ', modified' : '' ) . ')';
}

## "4.3.0-dev" is the 4.3.0 contract, but version_compare() ranks a -dev suffix
## below the release, so compare the numeric part only.
function version_at_least( $version, $minimum ) {
    return version_compare( rtrim( preg_replace( '/[^0-9.].*$/', '', trim( $version ) ), '.' ),
                            $minimum, '>=' );
}

## Every checkout the upgrade reads: step 9 loads the instance tables and procedures from us3_sql.
## newinst's create_instance.php clones dbinst once per instance, so every
## instance docroot is its own checkout and is upgraded on its own.
function upgrade_stack_checkouts( $gridctl_dir, $dbutils_dir, $wwwpath, $us3_home, array $instance_dirs, array $host_dirs ) {
    $stack = [ 'gridctl' => $gridctl_dir,
               'dbutils' => $dbutils_dir,
               'us3_sql' => "$us3_home/lims/database/sql",
               'common'  => "$wwwpath/common",
               'webinfo' => "$wwwpath/uslims3" ];
    foreach ( array_merge( $host_dirs, $instance_dirs ) as $label => $dir ) {
        if ( $dir !== "$wwwpath/uslims3" ) {
            $stack[ $label ] = $dir;
        }
    }
    return $stack;
}
$inventory = lims_instance_inventory( $wwwpath, $us3_home, __DIR__ . '/db_config.php' );
foreach ( $inventory[ 'notes' ] as $note ) {
    report( 'note', $note );
}
foreach ( $inventory[ 'errors' ] as $error ) {
    report( 'FAIL', $error );
}
if ( $inventory[ 'errors' ] ) {
    error_exit( 'instance inventory is incomplete; nothing was changed' );
}
$stack = upgrade_stack_checkouts( $gridctl_dir, __DIR__, $wwwpath, $us3_home,
                                  $inventory[ 'dirs' ], $inventory[ 'host_dirs' ] );

## Each refused checkout is moved to its own repository's branch in db_config.php's $repo_branches.
function stale_checkout_remedy( array $dirs, $db_config ) {
    $repos = config_vars( $db_config )['repo_branches'] ?? [];
    $repos = is_array( $repos ) ? $repos : [];
    $cmds = '';
    $sets = '';
    $note = '';
    foreach ( array_unique( $dirs ) as $dir ) {
        $git    = 'git -c safe.directory=* -C ' . escapeshellarg( $dir );
        $repo   = basename( trim( (string) shell_exec( "$git remote get-url origin 2>/dev/null" ) ) );
        $repo   = preg_replace( '/\.git$/', '', $repo );
        $url    = "https://github.com/ehb54/$repo.git";
        $branch = trim( (string) ( $repos[ $url ] ?? '' ) );
        $now    = trim( (string) shell_exec( "$git branch --show-current 2>/dev/null" ) );
        if ( $repo === '' || $branch === '' || strpos( $branch, 'SET-' ) === 0 ) {
            $sets .= "\n  set \$repo_branches[\"$url\"] in $db_config to this release's branch ("
                   . ( $branch === '' ? 'it has none' : "it is '$branch'" ) . ", which $dir needs)";
            continue;
        }
        $owner = function_exists( 'posix_getpwuid' ) ? ( posix_getpwuid( (int) @fileowner( $dir ) )['name'] ?? 'root' ) : 'root';
        $g     = 'sudo -u ' . escapeshellarg( $owner ) . ' git -C ' . escapeshellarg( $dir );
        $b     = escapeshellarg( $branch );
        if ( $branch === $now ) {
            $cmds .= "\n    $g fetch --tags && $g pull --ff-only";
            $note .= "\n  if step 0 still refuses $dir, set \$repo_branches[\"$url\"] in $db_config to this release's branch (it is '$branch', which $dir is on)";
            continue;
        }
        $cmds .= "\n    $g fetch --tags && $g checkout $b && if $g symbolic-ref -q HEAD >/dev/null; then $g pull --ff-only; fi";
    }
    return $sets !== '' ? "\nFirst$sets\nthen rerun for the commands." : $cmds . ( $note !== '' ? "\nThen$note" : '' );
}

$stale = [];
foreach ( $stack as $label => $dir ) {
    $version = repo_version( $dir );
    $commit  = repo_commit( $dir );
    if ( $version === null ) {
        report( 'FAIL', "$label ($dir) has no readable VERSION; cannot tell which release is deployed" );
        $stale[] = $label;
    } elseif ( !version_at_least( $version, $required_version ) ) {
        report( 'FAIL', "$label ($dir) is $version$commit" );
        $stale[] = $label;
    } else {
        report( 'ok', "$label is $version$commit" );
    }
}
if ( $stale ) {
    error_exit( "php uslims_jobs.php --busy must say idle before gridctl moves, since this release's monitors"
                . " do not run until --apply. Then move " . implode( ', ', $stale ) . " to $required_version or newer, and rerun:"
                . stale_checkout_remedy( array_map( function ( $l ) use ( $stack ) { return $stack[ $l ]; }, $stale ), __DIR__ . '/db_config.php' )
                . "\nEach moves to its repository's branch in db_config.php's \$repo_branches (README.md, step 6)."
                . "\nThe code and the database schema are upgraded separately; this script only"
                . " changes this host's configuration. Nothing was changed" );
}

## A VERSION file is a claim; these are the artifacts the rest of the script needs.
## Old gridctl ships a listen-config template too, so test the contract rather than
## trust the version string: the bootstrap and helper the version-2 config relies on,
## and a template that actually declares version 2.
$missing = [];
foreach ( [ 'gridctl_bootstrap.php', 'listen_functions.php' ] as $artifact ) {
    if ( is_file( "$gridctl_dir/$artifact" ) ) {
        report( 'ok', "gridctl has $artifact" );
    } else {
        report( 'FAIL', "gridctl ($gridctl_dir) has no $artifact" );
        $missing[] = $artifact;
    }
}
$template_version = 0;
if ( !is_file( $template ) ) {
    report( 'FAIL', "no listen-config template at $template" );
    $missing[] = basename( $template );
} else {
    if ( preg_match( '/^\s*\$listen_config_version\s*=\s*(\d+)/m',
                     (string) @file_get_contents( $template ), $m ) ) {
        $template_version = (int) $m[ 1 ];
    }
    if ( $template_version >= 2 ) {
        report( 'ok', "the listen-config template is version $template_version" );
    } else {
        report( 'FAIL', "the listen-config template at $template declares version "
                        . ( $template_version ?: 'none' ) . ", not 2" );
        $missing[] = basename( $template );
    }
}
if ( $missing ) {
    error_exit( "gridctl is not the $required_version contract: " . implode( ', ', $missing )
                . ". A VERSION file alone is not enough, so check the checkout at $gridctl_dir"
                . " is the upgraded one:"
                . stale_checkout_remedy( [ $gridctl_dir ], __DIR__ . '/db_config.php' )
                . "\nNothing was changed" );
}

## Step 8's two sizing/probe checks, pulled into their own functions so they can be driven
## directly in a test against
## a constructed $cluster_details array, including a metascheduler pool
## entry, rather than only through the full script's own output. Both skip
## a pool entry via is_metascheduler_pool_entry() -- step 3's own existing
## detector (defined further up this file), not reimplemented here, so this
## and step 3's retirement carve-out can never disagree on the shape.
function sizing_gate_refusals( $final_clusters ) {
    $refused = [];
    $checked = 0;
    foreach ( $final_clusters as $name => $c ) {
        if ( !is_array( $c ) || !( $c[ 'active' ] ?? false ) || is_metascheduler_pool_entry( $c ) ) {
            continue;
        }
        $checked++;
        $ppn     = (int) ( $c[ 'ppn' ] ?? 0 );
        $maxproc = max( 0, (int) ( $c[ 'maxproc' ] ?? 0 ) );
        if ( $ppn < 1 ) {
            $refused[] = "$name has no usable tasks-per-node capacity (ppn $ppn)";
        } elseif ( !empty( $c[ 'single_node' ] ) && $maxproc > $ppn ) {
            $refused[] = "$name is single_node with maxproc $maxproc over ppn $ppn";
        }
    }
    return [ 'refused' => $refused, 'checked' => $checked ];
}

## Active clusters whose sbatch_directives or structured keys the submission code refuses.
function site_directive_refusals( $final_clusters ) {
    $refused = [];
    foreach ( $final_clusters as $name => $c ) {
        if ( !is_array( $c ) || !( $c[ 'active' ] ?? false ) || is_metascheduler_pool_entry( $c ) ) {
            continue;
        }
        $error = jobsubmit::site_directive_error( $name, $c );
        if ( $error !== '' ) {
            $refused[] = $error;
        }
    }
    return $refused;
}

function unprobed_active_clusters( $final_clusters, $probes ) {
    $unprobed = [];
    foreach ( $final_clusters as $name => $c ) {
        if ( !is_array( $c ) || !( $c[ 'active' ] ?? false ) || is_metascheduler_pool_entry( $c ) ) {
            continue;
        }
        if ( !is_array( $probes[ $name ] ?? null ) ) {
            $unprobed[] = "$name has no entry in cluster_config.php";
        } elseif ( empty( $probes[ $name ][ 'active' ] ) ) {
            $unprobed[] = "$name has an inactive status probe";
        } elseif ( trim( (string) ( $probes[ $name ][ 'status' ] ?? '' ) ) === '' ) {
            $unprobed[] = "$name has an active probe with no status command";
        }
    }
    return $unprobed;
}

## ------------------------------------------------------------- 1. preflight

## An upgrade runs on an idle host, so every check below has to agree that
## nothing is running. Handling live jobs was the earlier design; with the
## gridctl.php sweep gone and no claimless pre-upgrade monitor left to guard
## against, an idle host is the only state worth reasoning about, and it is the
## state an operator can actually confirm. Nothing is changed before all of these
## pass: a busy host is refused with every instance untouched.
step( "1. Preflight: the host must be idle" );

if ( !is_file( $listen_config ) ) {
    error_exit( "cannot read $listen_config: no such file" );
}
$old_listen = config_vars( $listen_config, $why );
if ( $old_listen === null ) {
    error_exit( "cannot read $listen_config: " . reason( $why ) );
}

$gdb = @mysqli_connect( $old_listen[ 'dbhost' ] ?? 'localhost',
                        $old_listen[ 'guser' ] ?? 'gfac',
                        $old_listen[ 'gpasswd' ] ?? '',
                        $old_listen[ 'gDB' ] ?? 'gfac' );
if ( !$gdb ) {
    error_exit( "cannot connect to the gfac database: " . mysqli_connect_error() );
}

## Each failing check adds a line here; they are all reported before the script
## stops, so one run tells the operator everything to quiet down.
$busy = [];

## -- the gridctl services. services.php start() launches listen, submitctl
## -- and esign directly, plus manage-us3-pipe as listen's own child; checking
## -- only listen.php let any of the other three still be running (confirmed:
## -- a container with just submitctl.php up passed this and the upgrade
## -- applied). The jobmonitors are checked separately below.
## (?:\S*/)? : the path prefix is optional, not just the slash alone, so a
## daemon started by hand from its own directory ("cd ~us3/lims/bin && php
## listen.php", with no path on the command line at all) still matches.
$listeners = processes( '#^\s*(\d+)\s+\S*php[0-9.]*\s+(?:\S*/)?(listen|manage-us3-pipe|submitctl|dispatchone|esign)\.php(\s|$)#' );
if ( $listeners === null ) {
    report( 'FAIL', "could not read the process list, so the host cannot be shown to be idle" );
    $busy[] = 'process list unreadable';
} elseif ( $listeners ) {
    ## services.php loads gridctl_bootstrap.php, which refuses a pre-upgrade
    ## listen-config.php. So on a host that still has the old config - which is
    ## every host reaching this point before step 2 has run - the obvious
    ## instruction does not work, and the operator has to stop the listener
    ## without it. Name the right one for the config actually on the host.
    $how = ( (int) ( $old_listen[ 'listen_config_version' ] ?? 0 ) >= 2 )
         ? "cd $us3bin && php services.php stop"
         : "systemctl stop us3-listen   (services.php cannot run yet: this host's"
           . " listen-config.php is still the pre-upgrade format, which the new"
           . " code refuses. Stopping the services before pulling the new code"
           . " avoids this entirely)";
    report_in_use( "a gridctl service is still running (pid "
                    . implode( ', ', array_keys( $listeners ) ) . "); stop it with: $how" );
    $busy[] = 'gridctl service running';
} else {
    report( 'ok', "no gridctl service (listen, manage-us3-pipe, submitctl, esign) is running" );
}

## The us3-listen unit's own account: gridctl
## refuses to start as root, so a unit with no User=us3 means this host
## can never actually bring the gridctl services up at all. Not an idle-host
## precondition (so it does not add to $busy[]) -- a mistake here is a
## standing problem on every future reboot, not something to retry once a
## current run finishes.
[ $unit_show_out, , $unit_show_rc ] = capture(
    'systemctl show -p LoadState -p User us3-listen.service' );
$unit_show_props = systemctl_show_properties( $unit_show_out );
list( $unit_status, $unit_msg ) = us3_listen_unit_user_outcome(
    $unit_show_rc, $unit_show_props[ 'LoadState' ] ?? '', $unit_show_props[ 'User' ] ?? '' );
report( $unit_status, $unit_msg );

## -- every OTHER way a gridctl daemon could start as root: a different
## systemd unit, a root @reboot cron
## entry, or /etc/rc.local. Same "not an idle-host precondition" reasoning
## as the us3-listen check just above -- a standing boot-time problem, not
## something retrying this run fixes.
[ $unit_list_out ] = capture( "systemctl list-units --type=service --all --no-legend --plain"
                             . " | awk '{print \$1}'" );
$other_service_units = [];
foreach ( explode( "\n", (string) $unit_list_out ) as $unit ) {
    $unit = trim( $unit );
    if ( $unit === '' || $unit === 'us3-listen.service' ) {
        continue;
    }
    [ $props_out ] = capture( 'systemctl show -p ExecStart -p ExecStartPre -p ExecStartPost -p ExecReload -p ExecStop -p User ' . escapeshellarg( $unit ) );
    $other_service_units[ $unit ] = systemctl_show_properties( $props_out );
}
$cron_lines = [];
foreach ( array_merge( [ '/etc/crontab' ], glob( '/etc/cron.d/*' ) ?: [] ) as $cron_file ) {
    $contents = @file_get_contents( $cron_file );
    if ( $contents !== false ) {
        $cron_lines = array_merge( $cron_lines, explode( "\n", $contents ) );
    }
}
$rc_local = (string) ( @file_get_contents( '/etc/rc.local' ) ?: '' );
list( $root_crontab_out, , $root_crontab_rc ) = capture( 'crontab -l -u root' );
$other_risks = other_root_start_risks( $other_service_units, $cron_lines, $rc_local,
                                        $root_crontab_rc === 0 ? $root_crontab_out : '' );
## Advisory: gridctl's daemons refuse to run as any account but us3 (gridctl_require_not_root()),
## so such an entry only fails at start; it is worth removing, not a reason to stop the upgrade.
if ( $other_risks ) {
    foreach ( $other_risks as $risk ) {
        report( 'note', "$risk; the daemon will refuse to run as that account" );
    }
} else {
    report( 'ok', "no other systemd unit, cron entry or rc.local runs gridctl as an account other than us3" );
}

## -- jobmonitors. One per job on the new contract, none on an idle host.
$monitors = jobmonitors( $jm_error );
if ( $jm_error !== '' ) {
    report( 'FAIL', "could not list the running jobmonitors: " . reason( $jm_error ) );
    $busy[] = 'jobmonitors unreadable';
} elseif ( $monitors ) {
    foreach ( $monitors as $pid => $jm ) {
        report_in_use( "jobmonitor pid $pid is still running for job {$jm['gfacID']} ({$jm['db']})" );
    }
    $busy[] = count( $monitors ) . ' jobmonitor(s) running';
} else {
    report( 'ok', "no jobmonitor is running" );
}

## -- analysis binaries. A job running outside Slurm's view still writes results.
$analysis = processes( '#^\s*(\d+)\s+/opt/ultrascan3/bin/#' );
if ( $analysis ) {
    report_in_use( "an UltraScan binary is running from /opt/ultrascan3/bin (pid "
                    . implode( ', ', array_keys( $analysis ) ) . ")" );
    $busy[] = 'analysis binary running';
} elseif ( $analysis !== null ) {
    report( 'ok', "nothing is running from /opt/ultrascan3/bin" );
}

## The README's own step 1 ("Stop the web
## server... so nothing can write to any LIMS database while the upgrade
## runs") is what makes the FIRST --apply after a genuine 4.2.0->4.3.0 pull
## safe: step 9's UTC migration and every config rewrite assume no web
## request can read or write anything during that one-time transition.
## --help never said so, only naming the gridctl services above, so an
## operator following --help alone for that first transition could leave
## the web server up with nothing here to catch it.
##
## Not added to $busy[], unlike the gridctl-service check above: a FAIL
## here would also stop every ROUTINE --apply on an already-transitioned,
## steady-state host (us3lims-roles calls --apply on every playbook
## run), where the web server running is normal and
## expected -- nothing left for it to unsafely race once every instance
## is already past this host's one-time transition. This script has no
## persistent "has this host's transition already happened" signal to
## gate a hard failure on (deliberately not built, since newinst-created
## instances never go through this transition at all and a flag keyed to
## the host alone cannot tell those apart from a genuinely pre-existing
## one), so this is informational, matching the
## us3-listen unit-account check just above it in spirit: tell the
## operator plainly, let them judge whether this run is that first
## transition or routine convergence.
$webservers = processes( web_server_process_regex() );
if ( $webservers === null ) {
    report( 'note', "could not read the process list, so the web server's state is unknown" );
} elseif ( $webservers ) {
    report( 'note', "a web server or php-fpm is running (pid " . implode( ', ', array_keys( $webservers ) )
                   . "). If this is this host's first --apply after pulling 4.3.0 code, stop it"
                   . " first (README: \"Upgrading a host\") -- nothing here can tell a first"
                   . " transition apart from a routine re-run, so this is a note, not a failure." );
} else {
    report( 'ok', "no web server or php-fpm (httpd, apache2, nginx) is running" );
}

## -- gfac.analysis. A finished cleanup deletes the row, so any row at all is a job still in
## -- play, including one that ended on the cluster with its results not imported, one parked at
## -- a timeout and one marked failed that no cleanup closed out.
$row = analysis_row_counts( $gdb, $old_listen[ 'gDB' ] ?? 'gfac' );
if ( $row === null ) {
    report( 'FAIL', "could not query gfac.analysis: " . mysqli_error( $gdb ) );
    $busy[] = 'gfac.analysis unreadable';
} else {
    $stranded = $row[ 'stranded' ];
    $unfinished = $row[ 'unfinished' ] - $stranded;
    if ( $stranded ) {
        $listed = array_map( function ( $r ) {
            return "id {$r['id']}: job {$r['gfacID']} in {$r['us3_db']} on {$r['cluster']}, {$r['status']}";
        }, (array) analysis_stranded_rows( $gdb, $old_listen[ 'gDB' ] ?? 'gfac' ) );
        report( 'FAIL', "$stranded job(s) in gfac.analysis ended without being closed out, or are parked at a"
                        . " timeout: " . implode( '; ', $listed ) . ( $stranded > count( $listed ) ? ' and ' . ( $stranded - count( $listed ) ) . ' more' : '' )
                        . ". " . analysis_stranded_remedy() );
        $busy[] = "$stranded job(s) not finished";
    }
    if ( $unfinished ) {
        report_in_use( "$unfinished job(s) in gfac.analysis are not in a terminal status; "
                        . ( gridctl_moved_early( $us3bin ) ? gridctl_early_move_recovery() . ". php uslims_jobs.php --busy lists each and what to do, then rerun"
                            : "php uslims_jobs.php --busy lists each and what to do, then rerun" ) );
        $busy[] = "$unfinished unfinished job(s)";
    } elseif ( !$stranded ) {
        report( 'ok', "no unfinished job in gfac.analysis" );
    }
}

## -- dispatch requests. Queued, waiting or in-submission work is the worker's to settle.
$dispatch_link = @mysqli_connect( $old_listen[ 'dbhost' ] ?? 'localhost', $old_listen[ 'user' ] ?? '', $old_listen[ 'passwd' ] ?? '' );
$dispatch_busy = dispatch_work_in_flight( $dispatch_link );
if ( $dispatch_link ) {
    mysqli_close( $dispatch_link );
}
if ( $dispatch_busy ) {
    foreach ( $dispatch_busy as $line ) {
        report_in_use( "$line; let the dispatch worker settle them or cancel them on the dispatch dashboard, then rerun."
                        . " A submission held as uncertain only settles by Resolve or Close on the dashboard, with the services running" );
    }
    $busy[] = 'dispatch work in flight';
} else {
    report( 'ok', "no unsettled dispatch request" );
}

## -- cleanup claims. A live claim means a cleanup is mid-import.
$claims = cleanup_claims( $us3_home );
if ( $claims ) {
    report_in_use( count( $claims ) . " job(s) hold a cleanup claim: " . implode( ', ', $claims ) );
    $busy[] = 'cleanup claim held';
} else {
    report( 'ok', "no job holds a cleanup claim" );
}

## -- the cluster's own queue. Only the local Slurm can be asked here: SSH to a
## -- remote cluster is not set up until step 4, so a host whose clusters are all
## -- remote is told to check them by hand rather than given a false pass.
list( $sq_out, $sq_err, $sq_rc ) = capture( 'command -v squeue' );
if ( $sq_rc !== 0 ) {
    report( 'note', "squeue is not on this host, so its clusters could not be checked here;"
                    . " confirm sinfo and squeue are idle on each cluster before continuing" );
} else {
    ## -u us3: this is asking whether US3'S queue is idle, not whether the whole
    ## Slurm installation is. Unfiltered, any other account's jobs on a shared
    ## local Slurm failed this check for work that has nothing to do with the
    ## upgrade.
    $rc = run_as( 'us3', 'squeue -h -u us3 -o %i', $q_out, $q_err );
    if ( $rc !== 0 ) {
        report( 'FAIL', "squeue failed, so us3's queue cannot be shown to be idle: "
                        . reason( $q_err !== '' ? $q_err : $q_out ) );
        $busy[] = 'squeue failed';
    } elseif ( trim( $q_out ) !== '' ) {
        $jobs = count( array_filter( explode( "\n", trim( $q_out ) ) ) );
        report_in_use( "$jobs us3 job(s) are still in the local Slurm queue" );
        $busy[] = "$jobs job(s) queued";
    } else {
        report( 'ok', "us3's local Slurm queue is empty" );
    }
    ## squeue says nothing about work already placed on a node, so ask sinfo for the
    ## node states too. allocated/mixed/completing mean a job is on the node.
    $rc = run_as( 'us3', 'sinfo -h -o "%n %T"', $si_out, $si_err );
    if ( $rc !== 0 ) {
        report( 'note', "sinfo failed, so the node states could not be checked ("
                        . reason( $si_err !== '' ? $si_err : $si_out )
                        . "); confirm sinfo is idle before continuing" );
    } else {
        $working = [];
        $degraded = [];
        foreach ( explode( "\n", trim( $si_out ) ) as $line ) {
            if ( !preg_match( '/^(\S+)\s+(\S+)/', trim( $line ), $m ) ) {
                continue;
            }
            ## Strip the state's flag suffixes: "mixed*", "idle~", "allocated$".
            $state = strtolower( rtrim( $m[ 2 ], '*~#$@+' ) );
            if ( in_array( $state, [ 'allocated', 'mixed', 'completing' ], true ) ) {
                $working[] = "{$m[1]} ($state)";
            } elseif ( !in_array( $state, [ 'idle', 'reserved' ], true ) ) {
                $degraded[] = "{$m[1]} ($state)";
            }
        }
        if ( $working ) {
            ## sinfo has no per-user filter: a node it calls busy may be running
            ## someone else's job, not us3's. On a known-shared host that is
            ## routine and not this upgrade's business; on a single-tenant
            ## appliance there is no "someone else", so it still blocks.
            ## A host that already recorded itself as shared needs no --single-tenant no on every run.
            $gc_tenant = is_file( $global_config ) ? config_vars( $global_config, $tenant_why ) : null;
            $shared    = $single_tenant === false
                      || ( $single_tenant === null && is_array( $gc_tenant )
                           && array_key_exists( 'single_tenant_deployment', $gc_tenant )
                           && !$gc_tenant[ 'single_tenant_deployment' ] );
            if ( $shared ) {
                report( 'note', count( $working ) . " node(s) running work, on a shared cluster where that"
                                . " may not be us3's: " . implode( ', ', $working ) );
            } else {
                report_in_use( count( $working ) . " node(s) still running work: "
                                . implode( ', ', $working )
                                . " (on a shared, multi-tenant host, pass --single-tenant no to"
                                . " downgrade this to a note)" );
                $busy[] = count( $working ) . ' node(s) busy';
            }
        } else {
            report( 'ok', "sinfo reports no node running work" );
        }
        ## Not a reason to refuse: a drained node runs nothing. Worth saying, because
        ## it changes what the host can do after the upgrade.
        if ( $degraded ) {
            report( 'note', "node(s) not available: " . implode( ', ', $degraded ) );
        }
    }
}

## -- other database clients. A sleeping connection is a pool, not a user; one
## -- running a statement means the system is in use.
##
## Without PROCESS (or SUPER), SHOW PROCESSLIST shows only this connection's
## own account's threads: on a roles host the web tier connects as a
## different account (us3php, not gfac), so this check would see nobody else
## and report 'ok' while blind to them. Checked here rather than assumed, so
## that is a 'note' to verify by hand instead of a silent false negative.
$has_process_priv = has_global_process_or_super_privilege( mysqli_grant_rows( $gdb ) );

$res = mysqli_query( $gdb, 'SHOW PROCESSLIST' );
if ( !$res ) {
    report( 'note', "could not list the database connections (" . reason( mysqli_error( $gdb ) )
                    . "); confirm nobody is using MariaDB" );
} else {
    $processlist_rows = [];
    while ( $row = mysqli_fetch_assoc( $res ) ) {
        $processlist_rows[] = $row;
    }
    $others = other_db_connections( $processlist_rows );
    if ( $others ) {
        report_in_use( count( $others ) . " active database connection(s): "
                        . implode( ', ', $others ) );
        $busy[] = 'database in use';
    } elseif ( !$has_process_priv ) {
        report( 'note', "no other '" . ( $old_listen[ 'guser' ] ?? 'gfac' ) . "' connection is running a"
                        . " statement, but this account has no PROCESS privilege, so a connection under"
                        . " a different account (the web tier's, for example) would not show up here;"
                        . " confirm nobody else is using MariaDB by hand" );
    } else {
        report( 'ok', "no other client is running a statement on MariaDB" );
    }
}

## Whether $grants (one string per SHOW GRANTS row for the connected
## account) includes the global-only PROCESS or SUPER privilege (or ALL
## PRIVILEGES at global scope, which implies both). Pure, no DB access, so
## it is pinned down by a real unit test (in the lims aggregator's test
## suite, not this repo) instead of only ever being exercised against
## whatever privileges the account running this script happens to have.
function has_global_process_or_super_privilege( array $grants ) {
    foreach ( $grants as $grant ) {
        $grant = (string) $grant;
        ## PROCESS and SUPER are global-only privileges in MySQL/MariaDB: they
        ## cannot be granted on a specific database. But MariaDB always
        ## expands "ALL" to "ALL PRIVILEGES" in SHOW GRANTS output, even for a
        ## database-scoped grant like "GRANT ALL ON gfac.* TO ...", so
        ## matching the word alone without checking the scope matched a grant
        ## that gives nothing outside gfac and no real PROCESS privilege.
        if ( preg_match( '/\bON\s+\*\.\*(\s|$)/i', $grant )
           && preg_match( '/\b(PROCESS|SUPER|ALL PRIVILEGES)\b/i', $grant ) ) {
            return true;
        }
    }
    return false;
}

## Reduces SHOW PROCESSLIST's rows (each an assoc array with at least
## Command/Info/User/Host) to the other connections that mean the database
## is actually in use: excludes this account's idle ('Sleep') threads,
## MariaDB's own background threads (InnoDB purge coordinator/workers, the
## shutdown handler -- Command = 'Daemon', not a client connection at all,
## and always visible to an account with PROCESS/SUPER, which is exactly the
## account this check most wants to trust), and this script's own
## SHOW PROCESSLIST call. Pure, no DB access, so the false FAIL this
## produced for any gfac account with PROCESS privilege -- MariaDB's own
## system threads always being present and always reported as "system
## user"@"" -- is pinned down by a real unit test (in the lims aggregator's test
## suite, not this repo) instead of only ever being exercised against a
## live account's actual threads.
function other_db_connections( array $rows ) {
    $others = [];
    foreach ( $rows as $row ) {
        $command = (string) ( $row[ 'Command' ] ?? '' );
        if ( strcasecmp( $command, 'Sleep' ) === 0 || strcasecmp( $command, 'Daemon' ) === 0 ) {
            continue;
        }
        if ( stripos( (string) ( $row[ 'Info' ] ?? '' ), 'PROCESSLIST' ) !== false ) {
            continue;
        }
        $others[] = ( $row[ 'User' ] ?? '' ) . '@'
                  . preg_replace( '/:\d+$/', '', (string) ( $row[ 'Host' ] ?? '' ) );
    }
    return array_unique( $others );
}

## -- other people on the host. The operator's own session is excluded, found from
## -- this process's controlling terminal, so the check cannot fail on itself.
$own_tty = function_exists( 'posix_ttyname' ) ? @posix_ttyname( STDIN ) : false;
$own_tty = is_string( $own_tty ) ? preg_replace( '#^/dev/#', '', $own_tty ) : '';
list( $who_out, $who_err, $who_rc ) = capture( 'who' );
if ( $who_rc !== 0 ) {
    report( 'note', "could not list the logged-in users ("
                    . reason( $who_err !== '' ? $who_err : $who_out )
                    . "); confirm nobody else is on this host" );
} else {
    ## Who actually invoked this: SUDO_USER under sudo (the normal invocation),
    ## else this process's own account. Used below instead of broadly trusting
    ## tmux/screen/sudo, which defeated the check entirely: "sudo php
    ## uslims_upgrade.php" is the normal invocation, so every other logged-in
    ## user's session was downgraded to a note alongside the operator's own.
    $invoking_user = getenv( 'SUDO_USER' );
    if ( $invoking_user === false || $invoking_user === '' ) {
        $invoking_user = function_exists( 'posix_getpwuid' )
                        ? (string) ( @posix_getpwuid( posix_geteuid() )[ 'name' ] ?? '' )
                        : '';
    }

    $sessions         = [];
    $allowed_sessions = [];
    foreach ( explode( "\n", trim( $who_out ) ) as $line ) {
        if ( !preg_match( '/^(\S+)\s+(\S+)/', trim( $line ), $m ) ) {
            continue;
        }
        if ( $own_tty !== '' && $m[ 2 ] === $own_tty ) {
            continue;
        }
        ## tmux and screen give each pane its own pty, and sudo with use_pty
        ## gives the elevated process a new one too, so $own_tty can be real
        ## and still not be the pty who(1) reports for this same login: the
        ## exclusion above then matches nothing. Exclude by the invoking
        ## user's name instead, not by downgrading every session once any of
        ## those tools is in use -- that kept FAIL for everyone else logged
        ## in as a different account. Not for 'root', though: run directly
        ## as root with no sudo, $invoking_user is 'root' same as anyone
        ## else logged in directly as root, and that account is commonly
        ## shared across several real admins/processes -- matching on it
        ## would wave through a second, genuinely different root login as
        ## if it were this same session, which $own_tty's own check above
        ## (keyed on the pty, not the account) does not have this problem.
        if ( $invoking_user !== '' && $invoking_user !== 'root' && $m[ 1 ] === $invoking_user ) {
            continue;
        }
        ## A user --allow-login names is still listed, but does not make the host busy.
        if ( in_array( $m[ 1 ], $allow_logins, true ) ) {
            $allowed_sessions[] = "{$m[1]} on {$m[2]}";
            continue;
        }
        $sessions[] = "{$m[1]} on {$m[2]}";
    }
    if ( $allowed_sessions ) {
        report( 'note', count( $allowed_sessions ) . " login session(s) of a user --allow-login names,"
                        . " not counted as busy: " . implode( ', ', $allowed_sessions ) );
    }
    ## Ambiguous only when NEITHER signal can tell this session apart from
    ## anyone else's: no controlling terminal (Ansible, `ssh host sudo php
    ## ...`, `</dev/null`) and no non-root invoking user identified either.
    ## The previous version downgraded to 'note' whenever $own_tty alone was
    ## empty, even when $invoking_user was known and had already correctly
    ## excluded its own session above -- silently waving every other
    ## session through as a mere note under Ansible or any other
    ## no-terminal invocation.
    $ambiguous = $own_tty === '' && ( $invoking_user === '' || $invoking_user === 'root' );
    if ( $sessions && $ambiguous ) {
        report( 'note', count( $sessions ) . " login session(s) found, and this session's"
                        . " terminal could not be identified, so one of them may be this one: "
                        . implode( ', ', $sessions ) );
    } elseif ( $sessions ) {
        report_in_use( count( $sessions ) . " other login session(s): "
                        . implode( ', ', $sessions )
                        . " (for a login that has to stay, such as a console autologin or a monitor,"
                        . " name its user with --allow-login)" );
        $busy[] = 'other users logged in';
    } else {
        report( 'ok', "nobody else is logged in"
                      . ( $allowed_sessions ? ", besides the users --allow-login names" : '' ) );
    }
}

## -- the LIMS cron entries. Left live, cron restarts the very things above
## -- partway through the upgrade.
$live_crons = lims_cron_blocking( live_lims_crontabs(), $cron_jobs_elsewhere_ok );
if ( $live_crons ) {
    foreach ( $live_crons as $where => $lines ) {
        report_in_use( "$where still has " . count( $lines ) . " active LIMS cron entr"
                        . ( count( $lines ) === 1 ? 'y' : 'ies' ) . ": " . reason( implode( ' | ', $lines ) ) );
    }
    $busy[] = 'LIMS cron entries active';
} else {
    report( 'ok', "no LIMS cron entry is active" );
}

if ( $busy && $status_mode ) {
    report( 'note', "--status: the host is running (" . implode( '; ', $busy ) . "); continuing read-only" );
} elseif ( $busy ) {
    error_exit( "the host is not idle (" . implode( '; ', $busy ) . ").\n"
                . "php uslims_jobs.php --busy lists each job and what to do."
                . " Quiet it down and rerun. Nothing was changed" );
}

## ------------------------------------------------------------- 2. listen-config.php

step( "2. listen-config.php (values only, version 2)" );

run_host_migrations( $gdb, $required_version, $apply, [
    'listen_config' => $listen_config,
    'template'      => $template,
    'old_listen'    => $old_listen,
    'wwwpath'       => $wwwpath,
], [ 'listen_config_v2' ] );

## ------------------------------------------------------------- 3. global_config.php

step( "3. global_config.php settings" );

if ( !is_file( $global_config ) ) {
    error_exit( "cannot read $global_config: no such file" );
}
$gc = config_vars( $global_config, $why );
if ( $gc === null ) {
    error_exit( "cannot read $global_config: " . reason( $why ) );
}

## The breaker directory belongs to remote_exec, which reads
## $global_circuit_breaker_dir and only falls back to us3's home. Recomputing the
## default here would create one directory and verify it while the web tier and
## the daemons used another: step 5 would report it created, step 8 (Verify)
## would report it writable, and neither statement would be about the
## directory in use. Step 8, not step 7: Verify is step 8, after the CSP
## step (7).
$configured_breaker = isset( $gc[ 'global_circuit_breaker_dir' ] )
                      ? trim( (string) $gc[ 'global_circuit_breaker_dir' ] ) : '';
if ( $configured_breaker !== '' ) {
    $breaker_dir = rtrim( $configured_breaker, '/' );
    report( 'note', "global_config.php sets the breaker directory to $breaker_dir" );
}

$original_config = file_get_contents( $global_config );
if ( $original_config === false ) { error_exit( "could not read $global_config" ); }
$gc_text = $original_config;
$config_edit_problem = false;
$managed = [];     ## PHP assignments for the managed block, in order
$handled_http = []; ## active 'http' entries step 3's first loop already reported
$clusters = is_array( $gc[ 'cluster_details' ] ?? null ) ? $gc[ 'cluster_details' ] : [];

## --cluster-values comes first, so the conversion, sizing, SSH and activation checks below see
## the entries it sets.
if ( $cluster_values_file !== null ) {
    $marked_here  = marked_local_clusters( array_filter( $clusters, function ( $c ) { return is_array( $c ) && !empty( $c[ 'active' ] ); } ) );
    $values_host  = $local_cluster ?? $gc[ 'default_local_cluster' ] ?? ( count( $marked_here ) === 1 ? $marked_here[ 0 ] : '' );
    $values_wrong = cluster_values_misplaced( $cluster_values, $clusters, $values_host, this_host_names( php_uname( 'n' ) ) );
    $directives   = rtrim( common_dir_default( $wwwpath ), '/' ) . '/class/jobsubmit.php';
    if ( is_file( $directives ) ) {
        require_once $directives;
    }
    if ( method_exists( 'jobsubmit', 'site_directive_error' ) ) {
        foreach ( $cluster_values[ 'clusters' ] as $name => $entry ) {
            if ( jobsubmit::site_directive_error( $name, $entry ) !== '' ) {
                $values_wrong[] = "$name: submission would refuse its sbatch_directives or their structured keys";
            }
        }
    }
    if ( $values_wrong ) {
        error_exit( "$cluster_values_file was not used:\n  " . implode( "\n  ", $values_wrong ) );
    }
    $replace = [];
    $held    = function ( $name, array $keys ) use ( $overwrite_edited ) {
        if ( !$keys || in_array( (string) $name, $overwrite_edited, true ) ) {
            return false;
        }
        report( 'input', "$name differs from the cluster values file in " . implode( ', ', $keys ) . " and is not as the file last"
                         . " left it, so it may be edited by hand; put the change in the file, or pass --overwrite-edited $name" );
        return true;
    };
    foreach ( $cluster_values[ 'clusters' ] as $name => $want ) {
        if ( $held( $name, cluster_edited_keys( $clusters[ $name ] ?? null, $want ) ) ) {
            continue;
        }
        $entry   = cluster_values_entry( $want, $clusters[ $name ] ?? null );
        $changed = cluster_entry_changes( $clusters[ $name ] ?? null, $entry );
        if ( !$changed ) {
            report( 'ok', "$name matches the cluster values file" );
            continue;
        }
        report( 'todo', ( isset( $clusters[ $name ] ) ? "replace cluster '$name'" : "add cluster '$name'" )
                        . " from the cluster values file (" . implode( ', ', $changed ) . "), left "
                        . ( $entry[ 'active' ] ? 'active' : 'inactive' ) );
        $replace[ $name ] = $entry;
    }
    $after = array_replace( $clusters, $replace );
    if ( $replace ) {
        try {
            $candidate = replace_cluster_entries( $gc_text, $replace );
            $problem = rewrite_problem( $global_config, $gc_text, $candidate, 'cluster_details', $after );
            if ( $problem !== '' ) { throw new RuntimeException( $problem ); }
            $gc_text = $candidate;
            $clusters = $after;
        } catch ( RuntimeException $e ) {
            report( 'input', "$global_config: " . $e->getMessage() . "; edit the listed clusters by hand" );
            $config_edit_problem = true;
        }
    }
    foreach ( $cluster_values[ 'local' ] as $name => $entry ) {
        $local_want = [ 'env_script_lines' => cluster_env_script_lines( $name, $values_host, $entry[ 'env_script_lines' ] ) ] + $entry;
        if ( $held( $name, local_edited_keys( $clusters[ $name ], $local_want ) ) ) {
            unset( $cluster_values[ 'local' ][ $name ] );   ## step 3's env_script_lines check leaves it alone too
            continue;
        }
        $mark = local_values_entry( $clusters[ $name ], $local_want )[ 'local_cluster_values' ];
        if ( ( $clusters[ $name ][ 'local_cluster_values' ] ?? null ) !== $mark ) {
            report( 'todo', "record $name's settings from the cluster values file, so a later run can see a hand edit" );
            $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'local_cluster_values\' ] = ' . php_value( $mark ) . ';';
            $clusters[ $name ][ 'local_cluster_values' ] = $mark;
        }
        foreach ( array_diff_key( $entry, [ 'env_script_lines' => 1 ] ) as $key => $value ) {
            if ( array_key_exists( $key, $clusters[ $name ] ) && $clusters[ $name ][ $key ] === $value ) {
                continue;
            }
            report( 'todo', "set $key for $name from the cluster values file" );
            $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ ' . var_export( $key, true ) . ' ] = '
                       . php_value( $value ) . ';';
            $clusters[ $name ][ $key ] = $value;
        }
        ## An active entry's are set with every other active cluster's, below.
        $lines = cluster_env_script_lines( $name, $values_host, $entry[ 'env_script_lines' ] );
        if ( empty( $clusters[ $name ][ 'active' ] ) && ( $clusters[ $name ][ 'env_script_lines' ] ?? null ) !== $lines ) {
            report( 'todo', "set env_script_lines for $name from the cluster values file" );
            $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'env_script_lines\' ] = ' . php_string( $lines ) . ';';
            $clusters[ $name ][ 'env_script_lines' ] = $lines;
        }
    }
    $gc[ 'cluster_details' ] = $clusters;
    ## The entries name accounts and paths at other sites: no other account on this host reads them.
    $gc_mode = fileperms( $global_config ) & 07777;
    if ( $gc_mode & 0027 ) {
        $web_groups = array_merge( [ $web_entry[ 'gid' ] ], array_column( array_filter( array_map( 'posix_getgrnam',
            preg_split( '/\s+/', capture( 'id -nG ' . escapeshellarg( $web_user ) )[ 0 ], -1, PREG_SPLIT_NO_EMPTY ) ) ), 'gid' ) );
        if ( fileowner( $global_config ) !== $us3_entry[ 'uid' ]
             || ( $web_user !== 'us3' && !in_array( filegroup( $global_config ), $web_groups, true ) ) ) {
            report( 'note', "$global_config is readable by other accounts; it is not owned by us3 and readable through the"
                            . " web account's group, so its mode was left as it is" );
        } else {
            report( 'todo', "make $global_config unreadable to other accounts and writable by us3 only" );
            if ( $apply && confirm( "Change the mode of $global_config?" ) ) {
                if ( chmod( $global_config, $gc_mode & ~0027 ) ) {
                    $changes++;
                    report( 'done', sprintf( "%s is %04o", $global_config, $gc_mode & ~0027 ) );
                } else {
                    report( 'FAIL', "could not change the mode of $global_config" );
                }
            }
        }
    }
}
$active   = array_filter( $clusters, function ( $c ) { return is_array( $c ) && ( $c[ 'active' ] ?? false ); } );

## The active clusters flagged as the host's own node.
function marked_local_clusters( array $active ) {
    return array_keys( array_filter( $active, function ( $c ) {
        return cluster_entry_is_local( $c[ 'localhost' ] ?? false );
    } ) );
}

## A metascheduler pool is recognized the one way anything in this stack
## recognizes it -- a 'clusters' list -- which is this function's copy of
## gridctl's dispatch_is_pool_entry() (dispatch_policy.php). It has no host of its own to run env_script_lines/node-sizing/SSH
## checks against, so it is set aside from $active before any of those run,
## but -- unlike the submittype-based retirement below -- it is never
## deactivated or reported as retired: a pool IS the Slurm-submittable path
## now (the dispatch worker resolves it to a real cluster before Slurm ever
## sees the submission), not something the Slurm code cannot submit to.
function is_metascheduler_pool_entry( $c ) {
    return is_array( $c ) && isset( $c[ 'clusters' ] ) && is_array( $c[ 'clusters' ] );
}
$pools = array_filter( $active, 'is_metascheduler_pool_entry' );
foreach ( $pools as $name => $c ) {
    report( 'ok', "'$name' is a metascheduler pool (fans out to " . implode( ', ', $c[ 'clusters' ] )
                 . "); left active, excluded from the per-host checks below" );
}

## The dispatch policy each pool runs under, as a dry run. A pool without its
## own 'dispatch' key gets the upgrade default: local members as round robin
## with queue admission, national members as disabled overflow. A pool that
## cannot dispatch (a national-only pool not yet confirmed, invalid tiers,
## duplicate controllers, no valid member) refuses new requests with its reason
## until the site corrects or confirms it; nothing here enables overflow.
$dispatch_policy_file = "$gridctl_dir/dispatch_policy.php";
if ( $pools && is_file( $dispatch_policy_file ) ) {
    require_once $dispatch_policy_file;
    foreach ( dispatch_policy_report( $clusters, $gc ) as $line ) {
        report( 'note', "dispatch policy: $line" );
    }
    foreach ( array_keys( $pools ) as $name ) {
        $policy = dispatch_pool_policy( $name, $clusters );
        if ( !$policy[ 'active' ] ) {
            ## The pool refuses its own requests with this reason; the rest of the host converges.
            report( 'note', "metascheduler pool '$name' cannot dispatch and refuses new requests: "
                           . implode( '; ', $policy[ 'reasons' ] )
                           . "; correct it or confirm it with a 'dispatch' key on the pool, or set it inactive" );
        }
    }
} elseif ( $pools ) {
    report( 'FAIL', "$dispatch_policy_file is missing; update gridctl before upgrading a host with metascheduler pools" );
}

## Entries the Slurm code cannot submit to, left active from an older host:
## one named for another scheduler. 'submittype' no longer exists in the
## submission code, so an active 'pbs' or 'http' entry is now treated as
## though it were Slurm. They are dropped from $active as well, so the
## checks below do not go looking for env_script_lines, nodes or SSH on a
## cluster that is being retired. A 'clusters' list is a supported pool
## shape, already filtered into $pools above, so only submittype decides
## retirement here.
$converted = [];
foreach ( $active as $name => $c ) {
    if ( isset( $pools[ $name ] ) ) {
        continue;
    }
    $retired = null;
    $is_http = isset( $c[ 'submittype' ] ) && strtolower( (string) $c[ 'submittype' ] ) === 'http';
    if ( isset( $c[ 'submittype' ] ) && strtolower( (string) $c[ 'submittype' ] ) !== 'slurm' ) {
        $retired = "its submittype is '" . $c[ 'submittype' ] . "', which the Slurm code does not implement";
    }
    if ( $retired === null ) {
        continue;
    }
    ## A national HPC entry is an Airavata leftover, not a dead cluster: the cluster
    ## is still there and still wanted, it just has to be reached over SSH now. With
    ## --convert-http it is rewritten into the template's SSH shape instead of being
    ## deactivated. It stays inactive either way, because only the cluster itself can
    ## say what its env_script_lines are, so going live is a later operator step.
    if ( $is_http && $convert_http ) {
        $want = template_cluster( $name, $tpl_why );
        if ( $want === null ) {
            report( 'todo', "deactivate cluster '$name': it is an 'http' entry and "
                            . reason( $tpl_why ) . ", so there is nothing to convert it to" );
            $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'active\' ] = false;';
            unset( $active[ $name ] );
            $handled_http[ $name ] = true;
            continue;
        }
        $changed = [];
        foreach ( conversion_values( $want, $c ) as $key => $value ) {
            $changed[] = $key;
            $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ '
                       . var_export( $key, true ) . ' ] = ' . php_value( $value ) . ';';
            ## Mirrored into this run's own $clusters (same
            ## reasoning as the inactive-entry loop below, which already
            ## does this): --activate, later in this same run, reports
            ## "already active" from $clusters, not from $managed, so an
            ## active entry converted and named in --activate together
            ## otherwise still reads as active here even though this run is
            ## about to write active = false for it below.
            $clusters[ $name ][ $key ] = $value;
        }
        ## submittype is what marks it as an Airavata entry. The submission code no
        ## longer reads it, but leaving 'http' there invites the next reader to think
        ## the entry still goes through a gateway.
        if ( ( $c[ 'submittype' ] ?? '' ) !== 'slurm' ) {
            $changed[] = 'submittype';
            $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'submittype\' ] = \'slurm\';';
            $clusters[ $name ][ 'submittype' ] = 'slurm';
        }
        if ( !empty( $c[ 'active' ] ) ) {
            $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'active\' ] = false;';
            $clusters[ $name ][ 'active' ] = false;
        }
        report( 'todo', "convert cluster '$name' to SSH ("
                        . ( $changed ? implode( ', ', $changed ) : 'already matches the template' )
                        . "), left inactive" );
        $blockers = conversion_blockers( $want, $c );
        if ( $blockers ) {
            report( 'note', "'$name' cannot be activated yet: " . implode( '; ', $blockers ) );
        }
        $converted[] = $name;
        unset( $active[ $name ] );
        continue;
    }
    report( 'todo', "deactivate cluster '$name': $retired"
                    . ( $is_http ? " (pass --convert-http to convert it to SSH instead)" : '' ) );
    $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'active\' ] = false;';
    unset( $active[ $name ] );
}

## --convert-http above only ever walked $active: an inactive 'http' entry
## could then be neither converted (not in $active, so never reached) nor
## activated later ("convert it first with --convert-http"). Every national
## HPC entry in the 4.2.0 template starts out inactive, so this covered all
## of them. Same conversion, minus the active-entry bookkeeping (there is no
## 'active' flag to turn off, and nothing here turns one on).
if ( $convert_http ) {
    foreach ( inactive_http_entries( $clusters, $active, $handled_http ) as $name ) {
        $c = $clusters[ $name ];
        $want = template_cluster( $name, $tpl_why );
        if ( $want === null ) {
            report( 'note', "inactive cluster '$name' is an 'http' entry and " . reason( $tpl_why )
                            . ", so there is nothing to convert it to" );
            continue;
        }
        $changed = [];
        foreach ( conversion_values( $want, $c ) as $key => $value ) {
            $changed[] = $key;
            $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ '
                       . var_export( $key, true ) . ' ] = ' . php_value( $value ) . ';';
            ## Mirrored into this run's own $clusters, not just queued for the
            ## managed block written at the end: --convert-http and --activate
            ## used to need separate runs, one for the file to actually carry
            ## the new value before the next step could see it. Steps below
            ## (ssh setup, --activate) read $clusters directly, so converting
            ## and activating an entry in one run needs this to be visible to
            ## them immediately, not just on the next invocation.
            $clusters[ $name ][ $key ] = $value;
        }
        if ( ( $c[ 'submittype' ] ?? '' ) !== 'slurm' ) {
            $changed[] = 'submittype';
            $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'submittype\' ] = \'slurm\';';
            $clusters[ $name ][ 'submittype' ] = 'slurm';
        }
        report( 'todo', "convert inactive cluster '$name' to SSH ("
                        . ( $changed ? implode( ', ', $changed ) : 'already matches the template' )
                        . "), left inactive" );
        $blockers = conversion_blockers( $want, $c );
        if ( $blockers ) {
            report( 'note', "'$name' cannot be activated yet: " . implode( '; ', $blockers ) );
        }
        $converted[] = $name;
    }
}

if ( $active ) {
    report( 'ok', count( $active ) . " active cluster(s) the Slurm code can use: " . implode( ', ', array_keys( $active ) ) );
} else {
    report( 'FAIL', "no active cluster is usable by the Slurm code; jobs would have nowhere to go" );
}

## A 4.2.0 timer was a time limit; 4.3.0's gridctl cancels a job whose status has not updated within
## it, so the first conversion sets any non-zero value to 0. Later values belong to the site.
foreach ( array( 'global_max_queue_time_hours', 'global_max_run_time_hours' ) as $timer ) {
    if ( !isset( $gc[ $timer ] ) || ( !array_key_exists( 'single_tenant_deployment', $gc ) && (int) $gc[ $timer ] !== 0 ) ) {
        report( 'todo', "set \$$timer = 0 (currently " . ( $gc[ $timer ] ?? 'unset' ) . "); a job is left for its submitter to cancel" );
        $managed[] = "\$$timer = 0;";
    } else {
        report( 'ok', "\$$timer keeps its configured value " . $gc[ $timer ] );
    }
}

## Site admin for common's notices
list( $site_admin_status, $site_admin_line ) = site_admin_email_change( $gc, $old_listen, $site_admin_email );
$former_admin = roles_former_default_admin_email();
if ( $site_admin_status === 'todo' ) {
    report( 'todo', $site_admin_email !== null ? "set \$global_site_admin_email to $site_admin_email (--site-admin-email)"
        : ( trim( (string) ( $old_listen[ 'admin_email' ] ?? '' ) ) === ''
            ? "set \$global_site_admin_email to root@localhost, where gridctl's notices go: listen-config.php has no \$admin_email"
            : "set \$global_site_admin_email from listen-config.php's \$admin_email" ) );
    $managed[] = $site_admin_line;
} elseif ( $site_admin_status === 'input' ) {
    report_input( "set \$global_site_admin_email (pass --site-admin-email ADDRESS): listen-config.php's \$admin_email is"
                  . " $former_admin, the roles' former default, not necessarily this site's administrator", false );
} elseif ( $site_admin_status === 'note' ) {
    report( 'note', "\$global_site_admin_email is $former_admin, the roles' former default; if this site's administrator"
                  . " is someone else, rerun with --site-admin-email ADDRESS" );
} else {
    report( 'ok', "\$global_site_admin_email is set" );
}

## listen-config.php's $admin_email, which gridctl's own notices read, follows the site admin while it
## is still the roles' former default: each tier keeps its own recipient, set here to the same address.
$listen_admin    = trim( (string) ( $old_listen[ 'admin_email' ] ?? '' ) );
$site_admin_addr = $site_admin_email !== null ? $site_admin_email : trim( (string) ( $gc[ 'global_site_admin_email' ] ?? '' ) );
if ( strcasecmp( $listen_admin, $former_admin ) === 0 && $site_admin_addr !== ''
     && strcasecmp( $site_admin_addr, $former_admin ) !== 0 ) {
    report( 'todo', "set listen-config.php's \$admin_email (gridctl's notices) to $site_admin_addr, replacing the roles' former default" );
    if ( $apply ) {
        $listen_text = substitute( (string) file_get_contents( $listen_config ), 'admin_email', $site_admin_addr, $listen_replaced );
        if ( $listen_replaced ) {
            write_file( $listen_config, $listen_text );
            report( 'done', "listen-config.php's \$admin_email is $site_admin_addr" );
        } else {
            report( 'FAIL', "listen-config.php has no \$admin_email line to set; set it to $site_admin_addr by hand" );
        }
    }
}

## Tenant scope: unset reads as single tenant; set it explicitly either way
if ( !array_key_exists( 'single_tenant_deployment', $gc ) ) {
    $value = $single_tenant;
    ## There is no safe value to assume here, so --yes cannot answer it and an
    ## unattended run reports it rather than prompting.
    if ( $value === null && $apply && interactive() ) {
        $value = ask_yn( "Is this a single-institution appliance (single tenant)?",
                         'pass --single-tenant yes|no' );
    }
    if ( $value === null ) {
        report_input( "set \$single_tenant_deployment (pass --single-tenant yes|no)", true );
    } else {
        report( 'todo', "set \$single_tenant_deployment = " . var_export( $value, true ) );
        $managed[] = '$single_tenant_deployment = ' . var_export( $value, true ) . ';';
    }
} elseif ( $single_tenant !== null && (bool) $gc[ 'single_tenant_deployment' ] !== $single_tenant ) {
    report( 'todo', "change \$single_tenant_deployment to " . var_export( $single_tenant, true ) . " (--single-tenant)" );
    $managed[] = '$single_tenant_deployment = ' . var_export( $single_tenant, true ) . ';';
} else {
    report( 'ok', "\$single_tenant_deployment is " . var_export( (bool) $gc[ 'single_tenant_deployment' ], true ) );
}

## GUI requests name the host's own cluster 'localhost'
if ( !isset( $gc[ 'default_local_cluster' ] ) || !isset( $active[ $gc[ 'default_local_cluster' ] ] ) ) {
    $marked   = marked_local_clusters( $active );
    $proposal = $local_cluster ?? ( count( $marked ) === 1 ? $marked[ 0 ] : null );
    if ( $proposal !== null && !isset( $active[ $proposal ] ) ) {
        ## Writing the rest of the block around a bad cluster name would leave
        ## global_config.php naming a cluster that does not exist.
        fatal( "--local-cluster '$proposal' is not an active cluster (candidates: "
               . implode( ', ', array_keys( $active ) ) . ")" );
    } elseif ( $proposal === null ) {
        report( 'input', "set \$default_local_cluster (pass --local-cluster; candidates: " . implode( ', ', array_keys( $active ) ) . ")" );
    } else {
        report( 'todo', "set \$default_local_cluster = '$proposal'" );
        $managed[] = '$default_local_cluster = ' . var_export( $proposal, true ) . ';';
    }
} elseif ( $local_cluster !== null && $local_cluster !== $gc[ 'default_local_cluster' ] ) {
    if ( !isset( $active[ $local_cluster ] ) ) {
        report( 'FAIL', "--local-cluster '$local_cluster' is not an active cluster" );
    } else {
        report( 'todo', "change \$default_local_cluster from '{$gc['default_local_cluster']}' to '$local_cluster' (--local-cluster)" );
        $managed[] = '$default_local_cluster = ' . var_export( $local_cluster, true ) . ';';
        $proposal  = $local_cluster;
    }
} else {
    report( 'ok', "\$default_local_cluster is '{$gc['default_local_cluster']}'" );
}
$host_cluster = $proposal ?? $gc[ 'default_local_cluster' ] ?? null;

## Every active cluster needs the env_script_lines key ('' when it needs no setup)
## -- excluding pools, which have no host of their own to set this on.
foreach ( array_diff_key( $active, $pools ) as $name => $c ) {
    $given = isset( $env_values[ $name ] ) ? str_replace( '\n', "\n", $env_values[ $name ] )
           : ( $cluster_values[ 'local' ][ $name ][ 'env_script_lines' ] ?? null );
    if ( array_key_exists( 'env_script_lines', $c ) ) {
        $lines = $given !== null ? $given : (string) $c[ 'env_script_lines' ];
        ## The host's own MPICH launches through Slurm, whoever set the lines.
        $launcher = cluster_env_script_lines( $name, $host_cluster, $lines );
        if ( $launcher !== $c[ 'env_script_lines' ] ) {
            report( 'todo', $launcher !== $lines
                ? "add the Slurm launcher settings to env_script_lines for $name, so MPICH ranks stay in the job's allocation"
                : "change env_script_lines for $name (" . ( isset( $env_values[ $name ] ) ? '--env' : 'the cluster values file' ) . ")" );
            $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'env_script_lines\' ] = ' . php_string( $launcher ) . ';';
        } else {
            report( 'ok', "$name has env_script_lines" );
        }
        continue;
    }
    $value = $given;
    if ( $value === null && $apply && interactive() ) {
        $value = readline( "env_script_lines for $name (modules/PATH setup; empty for no settings of your own; the host's own cluster still gets the Slurm launcher settings): " );
        ## At EOF readline() returns false, which must not be written as ''.
        if ( $value === false ) {
            error_exit( "input ended while waiting for $name's env_script_lines; nothing further was changed" );
        }
    }
    if ( $value === null ) {
        report_input( "$name lacks env_script_lines (pass --env $name=... or --env $name=)", true );
    } else {
        ## With the launcher settings in the same run, so one --apply converges.
        report( 'todo', "set env_script_lines for $name" );
        $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'env_script_lines\' ] = '
                   . php_string( cluster_env_script_lines( $name, $host_cluster, $value ) ) . ';';
    }
}

## The command, run as us3, that lists an entry's Slurm nodes for step 3's sizing. Asks for the
## effective analysis CPUs per node, not sinfo's configured count: with core specialization
## Slurm already withholds the reserve. The host's own cluster and any other local entry (a
## -gamc variant) query this host's Slurm: step 4 records no host key for a local entry.
function sizing_node_query( $name, array $c, $host_cluster ) {
    $query = 'scontrol -o show node';
    if ( $name === $host_cluster || cluster_entry_is_local( $c[ 'localhost' ] ?? false ) ) {
        return $query;
    }
    $login = $c[ 'login' ] ?? ( 'us3@' . ( $c[ 'name' ] ?? '' ) );
    return 'ssh -n -o BatchMode=yes -o ConnectTimeout=15 ' . escapeshellarg( $login ) . ' ' . escapeshellarg( $query );
}

## One-node appliances: resource sizing needs single_node to keep a job on one node,
## and no more tasks per node or per job than the node has CPUs. Excluding
## pools here too -- sinfo is queried against a real host below, and a pool
## has none.
foreach ( array_diff_key( $active, $pools ) as $name => $c ) {
    if ( empty( $c[ 'single_node' ] ) && !cluster_entry_is_local( $c[ 'localhost' ] ?? false ) && empty( $c[ 'fixed_capacity' ] ) ) {
        continue;
    }
    $queue = $c[ 'queue' ] ?? '';
    $rc    = run_as( 'us3', sizing_node_query( $name, $c, $host_cluster ), $node_out, $node_err );
    $nodes = [];
    foreach ( scontrol_partition_nodes( $node_out, $queue ) as $node => $fields ) {
        $effective = effective_node_cpus( $fields );
        if ( $effective !== null ) {
            $nodes[ $node ] = $effective;
        }
    }
    if ( !$nodes ) {
        report( 'note', "$name: could not query its nodes with scontrol (exit $rc): "
                        . reason( $node_err !== '' ? $node_err : $node_out )
                        . "; check single_node, ppn, ppbj and maxproc by hand" );
        continue;
    }
    if ( count( $nodes ) > 1 ) {
        report( 'ok', "$name has " . count( $nodes ) . " nodes; single_node not needed" );
        continue;
    }
    $cpus = reset( $nodes );
    ## Sizing itself is single_node_sizing() (pure, unit-tested); see its
    ## docblock for why ppn/maxproc are set to the CPU count outright,
    ## raising or lowering, rather than only ever capped at it.
    $want = single_node_sizing( $c, $cpus );
    ## Limits this run leaves as set (an entry already single_node, or one a values file sizes) that
    ## do not fit the node are something to act on. The others are set below.
    $unfit = array_key_exists( 'single_node', $c ) || isset( $cluster_values[ 'clusters' ][ $name ] ) || !empty( $c[ 'from_cluster_values' ] )
           ? single_node_unfit_limits( $c, $cpus ) : [];
    foreach ( $unfit as $why ) {
        report( 'hand', "$name: $why; set it by hand, this run leaves it as it is" );
    }
    ## A --cluster-values entry is sized by its file, on a run without the file too.
    if ( isset( $cluster_values[ 'clusters' ][ $name ] ) || !empty( $c[ 'from_cluster_values' ] ) ) {
        $off = array_keys( array_filter( $want, function ( $v, $k ) use ( $c ) { return (int) ( $c[ $k ] ?? 0 ) !== $v; }, ARRAY_FILTER_USE_BOTH ) );
        if ( $off ) {
            report( 'note', "$name has one node with $cpus effective CPUs, which its " . implode( ', ', $off )
                            . " do not match; check the deployed cluster entry" );
        }
        continue;
    }
    if ( !array_key_exists( 'single_node', $c ) ) {
        report( 'todo', "set single_node for $name (its queue has one node)" );
        $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'single_node\' ] = true;';
    }
    foreach ( $want as $key => $value ) {
        $now = isset( $c[ $key ] ) ? (int) $c[ $key ] : null;
        if ( array_key_exists( 'single_node', $c ) && $now !== null && $value !== $now ) {
            if ( isset( $unfit[ $key ] ) ) {
                continue;
            }
            report( 'note', "$name keeps its configured $key $now; check the single-node limits against $cpus effective CPUs" );
            continue;
        }
        if ( $value === $now ) {
            if ( $key !== 'ppbj' && $now < $cpus ) {
                report( 'note', "$name keeps $key $now below its $cpus effective CPUs as an operator limit;"
                                . " raise it by hand to use the whole node" );
            }
            continue;
        }
        report( 'todo', "set $key for $name to $value (currently "
                        . ( $now === null ? 'unset' : $now )
                        . "; one node with $cpus effective CPUs, and a single_node cluster needs"
                        . " maxproc <= ppn <= the CPU count -- real Slurm rejects or pends"
                        . " any of these oversubscribed above $cpus, so ppn/maxproc are set"
                        . " to $cpus to use the whole node)" );
        $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ ' . var_export( $key, true ) . ' ] = ' . $value . ';';
    }
}

## --activate: bring a converted entry live. Checked here, not folded into the
## conversion loop above, because activation is a separate operator decision
## that can come any number of runs later, once the cluster has actually
## supplied its env_script_lines and SSH has been set up by hand (neither of
## which this script can do for a cluster that isn't in $active yet).
##
## Converting and activating used to take three separate runs even once
## env_script_lines was supplied, because this block runs before step 4
## (SSH) below it ever gets a chance to record a host key or authorize a
## local key -- its own ssh test here still fails on an entry converted
## earlier in this very run, for lack of a key, same as before. What the
## conversion loop above now fixes is that it mirrors its changes straight
## into $clusters, not just into $managed for the eventual file write: step
## 4 below used to misread a freshly-converted entry's submittype as still
## unset (not yet 'slurm' on disk) and skip setting its keys up at all this
## run. With that read fixed, step 4 sets a fresh conversion's keys up in
## the very run it was converted, so only one re-run -- to let --activate
## see that step 4's work -- is needed before activation succeeds, down
## from two.
$activated = [];
foreach ( $activate_want as $name ) {
    $c = $clusters[ $name ] ?? null;
    if ( !is_array( $c ) ) {
        report( 'FAIL', "--activate: '$name' is not a cluster entry in $global_config" );
        continue;
    }
    if ( !empty( $c[ 'active' ] ) ) {
        report( 'ok', "--activate: '$name' is already active" );
        continue;
    }
    ## A missing submittype is Slurm, not something still needing
    ## conversion: the 4.3.0 template's own entries carry no submittype key
    ## at all, and --convert-http only ever converts 'http' entries, so a
    ## host built from that template had no way to activate anything.
    if ( strtolower( (string) ( $c[ 'submittype' ] ?? 'slurm' ) ) !== 'slurm' ) {
        report( 'FAIL', "--activate: '$name' is still submittype '"
                        . ( $c[ 'submittype' ] ?? '' ) . "'; convert it first with --convert-http" );
        continue;
    }
    ## --env on this run wins over whatever is already on disk, same as the
    ## env_script_lines check active clusters get above.
    $env = isset( $env_values[ $name ] ) ? str_replace( '\n', "\n", $env_values[ $name ] )
         : (string) ( $c[ 'env_script_lines' ] ?? '' );
    if ( trim( $env ) === '' ) {
        report( 'input', "--activate: '$name' has no env_script_lines yet (pass --env $name=...)" );
        continue;
    }
    if ( placeholder_value( $env ) ) {
        report( 'input', "--activate: '$name' still carries the template's env_script_lines TODO;"
                        . " ask the cluster for its module lines (--env $name=...)" );
        continue;
    }
    $todo = array_filter( [ 'login', 'workdir' ], function ( $key ) use ( $c ) { return placeholder_value( $c[ $key ] ?? '' ); } );
    if ( $todo ) {
        report( 'input', "--activate: '$name' still carries the template's TODO for " . implode( ' and ', $todo )
                        . "; edit $global_config or set it with --cluster-values" );
        continue;
    }
    $login = $c[ 'login' ] ?? ( 'us3@' . ( $c[ 'name' ] ?? '' ) );
    $port  = (int) ( $c[ 'sshport' ] ?? 22 );
    $ssh   = "ssh -n -p $port -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=yes "
           . escapeshellarg( $login ) . " true";
    $rc    = run_as( 'us3', $ssh, $ssh_out, $ssh_err );
    if ( $rc !== 0 ) {
        ## 'input', not 'todo': this ssh failure does not get an entry in
        ## $managed and so is never actually applied under --apply, unlike a
        ## real 'todo'.
        ##
        ## Step 4's own --apply only closes this gap for the local cluster
        ## (authorize_local_key() is gated on $name === $host_cluster): for
        ## a remote one it records the host's key but cannot authorize this
        ## account's key on the far end, which needs the account's public
        ## key created if missing and added to that account's
        ## authorized_keys on the remote host by hand.
        $advice = $name === $host_cluster
            ? "step 4 below offers to set up the key under --apply, then re-run"
            : "step 4 below only records its host key; create us3's"
              . " key if missing and have it authorized for the entry's login by hand, then re-run";
        report( 'input', "--activate: '$name' does not yet ssh as us3 to its login (exit $rc): "
                        . ssh_reason( $ssh_err !== '' ? $ssh_err : $ssh_out, $login )
                        . "; $advice" );
        continue;
    }
    ## The web account's ssh is checked here too, before activation, not
    ## only us3's: a cluster could otherwise go live while the web tier
    ## (which actually stages files and runs sbatch) still could not
    ## reach it at all.
    if ( $web_user !== 'us3' ) {
        $web_rc = run_as( $web_user, $ssh, $web_ssh_out, $web_ssh_err );
        if ( $web_rc !== 0 ) {
            $web_advice = $name === $host_cluster
                ? "step 4 below offers to set up the key under --apply, then re-run"
                : "step 4 below only records its host key; create $web_user's"
                  . " key if missing and have it authorized for the entry's login by hand, then re-run";
            report( 'input', "--activate: '$name' does not yet ssh as $web_user to its login (exit $web_rc): "
                            . ssh_reason( $web_ssh_err !== '' ? $web_ssh_err : $web_ssh_out, $login )
                            . "; $web_advice" );
            continue;
        }
    }
    if ( $env !== ( $c[ 'env_script_lines' ] ?? '' ) ) {
        $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'env_script_lines\' ] = '
                   . php_string( $env ) . ';';
    }
    $managed[] = '$cluster_details[ ' . var_export( $name, true ) . ' ][ \'active\' ] = true;';
    report( 'todo', "activate '$name' (env_script_lines is real, ssh to its login succeeds for us3"
                    . ( $web_user !== 'us3' ? " and $web_user" : '' ) . "): sets active = true in"
                    . " $global_config and turns on its status probe in cluster_config.php" );
    $activated[] = $name;
}

## The runtime advisory pilot: its artifacts, its switch and each cluster's scoring name.
## The table itself is step 5's.
$advisory_classes = "$wwwpath/common/class/prediction";
$advisory_on_after = !empty( $gc[ 'global_runtime_advisory_enabled' ] );
$advisory_asked   = $advisory_source !== null || $advisory_off || $prediction_clusters;
if ( !is_file( "$advisory_classes/runtime_model.php" ) || !is_file( "$advisory_classes/runtime_cluster_map.php" ) ) {
    if ( $advisory_asked ) {
        report( 'FAIL', "--runtime-advisory/--prediction-cluster: $advisory_classes has no runtime advisory;"
                        . " move common to a release that has it" );
    }
} else {
    require_once "$advisory_classes/runtime_model.php";
    require_once "$advisory_classes/runtime_cluster_map.php";
    $advisory_enable = $advisory_off ? false : ( $advisory_source !== null ? true : null );
    $advisory_held   = false;
    if ( $advisory_source !== null ) {
        $advisory_etc   = "$us3_home/lims/etc";
        $advisory_group = posix_getgrnam( $web_group );
        $advisory_gid   = $advisory_group === false ? -1 : $advisory_group[ 'gid' ];
        $advisory_plan  = runtime_advisory_artifact_plan( $advisory_source, $advisory_etc,
            function ( $path ) { return runtime_model::load( $path ); }, $us3_entry[ 'uid' ], $advisory_gid );
        foreach ( $advisory_plan as $entry ) {
            report( $entry[ 1 ], $entry[ 2 ] );
        }
        $pilot_sql    = "$wwwpath/common/class/prediction/runtime_pilot_table.sql";
        $pilot_exists = mysqli_query( $gdb, "SHOW TABLES IN gfac LIKE 'runtime_prediction'" );
        $table_ready  = ( $pilot_exists && mysqli_num_rows( $pilot_exists ) > 0 )
                        || gfac_runtime_table_create_privileged( mysqli_grant_rows( $gdb ) );
        list( $advisory_installs, $advisory_held, $held_report ) = runtime_advisory_installs(
            $advisory_plan, $gc, $advisory_group !== false, $web_group, $table_ready, $pilot_sql );
        if ( $held_report !== null ) {
            report( $held_report[ 0 ], $held_report[ 1 ] );
        }
        if ( $advisory_installs && !( $apply && confirm( "Install the runtime advisory artifacts in $advisory_etc?" ) ) ) {
            $advisory_installs = [];
            if ( $apply ) {
                $advisory_held = true;
                report( 'note', 'the artifacts were not installed, so the runtime advisory switch is left as it is' );
            }
        }
        foreach ( $advisory_installs as $src ) {
            $dest = "$advisory_etc/" . basename( $src );
            $tmp  = "$dest.uslims_upgrade-" . getmypid();
            if ( is_link( $dest ) ) {
                report( 'FAIL', "$dest is a symlink; remove it by hand and rerun" );
                $advisory_held = true;
                continue;
            }
            if ( is_file( $dest ) ) {
                ensure_backup_dir();
                backup_file( $dest );
            } else {
                record_created( $dest );
            }
            if ( !copy( $src, $tmp ) || !chown( $tmp, $us3_entry[ 'uid' ] ) || !chgrp( $tmp, $advisory_gid )
                 || !chmod( $tmp, 0640 ) || !rename( $tmp, $dest ) ) {
                @unlink( $tmp );
                report( 'FAIL', "could not install $dest" );
                $advisory_held = true;
                continue;
            }
            $changes++;
            report( 'done', "$dest installed" );
        }
        if ( $advisory_held ) {
            $advisory_enable = null;
        }
    }
    list( $advisory_lines, $advisory_reports ) = runtime_advisory_settings( $gc, $advisory_enable, $prediction_clusters,
        function ( $identity ) { return runtime_cluster_map::code( $identity ); }, $advisory_held );
    $advisory_on_after = $advisory_enable === true
                         || ( $advisory_enable === null && !empty( $gc[ 'global_runtime_advisory_enabled' ] ) );
    foreach ( $advisory_reports as $r ) {
        report( $r[ 0 ], $r[ 1 ] );
    }
    $managed = array_merge( $managed, $advisory_lines );
}

$old_cluster_overrides = preg_match( '/^## BEGIN uslims_upgrade\.php settings[^\n]*\n(?:(?!^## END uslims_upgrade\.php settings).)*?^\$cluster_details\s*\[/ms', $gc_text );
if ( $old_cluster_overrides ) {
    report( 'todo', 'fold historical cluster assignments at their original position; keep later site settings' );
}
if ( $managed || $old_cluster_overrides ) {
    try {
        $gc_text = managed_block_text( $gc_text, $managed, $global_config );
    } catch ( RuntimeException $e ) {
        report( 'input', "$global_config: " . $e->getMessage() . "; apply the indicated changes by hand" );
        $config_edit_problem = true;
    }
}
if ( !$config_edit_problem && $gc_text !== $original_config ) {
    $effective = config_text_vars( $global_config, $gc_text );
    $previous = config_text_vars( $global_config, $original_config );
    if ( $previous === null || $effective === null || file_get_contents( $global_config ) !== $original_config ) {
        report( 'input', "$global_config changed or could not be verified; rerun with the current file" );
        $config_edit_problem = true;
    } else {
        foreach ( $effective[ 'cluster_details' ] ?? [] as $name => $entry ) {
            if ( !is_array( $entry ) ) { continue; }
            $keys = cluster_entry_changes( $previous[ 'cluster_details' ][ $name ] ?? null, $entry );
            if ( $keys ) { report( 'note', "$name changes cluster settings: " . implode( ', ', $keys ) ); }
        }
    }
}
if ( $config_edit_problem ) {
    $gc_text = $original_config;
    $activated = [];
} elseif ( $apply && $gc_text !== $original_config && confirm( "Write these settings to $global_config?" ) ) {
    write_file( $global_config, $gc_text );
    report( 'done', "$global_config updated (original in " . backup_path( $global_config ) . ")" );
}

## A newly-activated cluster's health probe, turned on together with the
## global_config.php change above rather than at conversion time: a probe that
## comes on while the entry is still inactive and unreachable tries an ssh
## login every 12 minutes to a centre with no key installed yet, which is
## exactly what intrusion detection there is tuned to notice. cluster_status.php
## also skips an entry whose 'active' is not true, so there is nothing to gain
## by turning the probe on first.
if ( $activated ) {
    $cluster_config = "$us3bin/cluster_config.php";
    if ( !is_file( $cluster_config ) ) {
        report( 'note', "no $cluster_config, so no status probe could be activated for "
                        . implode( ', ', $activated ) );
    } else {
        $cc_text   = (string) file_get_contents( $cluster_config );
        $cc_probes = config_vars( $cluster_config )[ 'cluster_configuration' ] ?? [];
        $turned    = [];
        $absent    = [];
        foreach ( $activated as $name ) {
            if ( !is_array( $cc_probes[ $name ] ?? null ) ) {
                $absent[] = $name;
            } elseif ( empty( $cc_probes[ $name ][ 'active' ] ) ) {
                $turned[] = $name;
            }
        }
        foreach ( $turned as $name ) {
            $cc_probes[ $name ][ 'active' ] = true;
        }
        $cc_new = rewrite_probe_entries( $cc_text, $cc_probes, $turned );
        if ( $absent ) {
            report( 'note', "$cluster_config has no entry for " . implode( ', ', $absent )
                            . "; add one from " . basename( $cluster_config ) . ".template"
                            . " or the cluster will never be probed" );
        }
        if ( !$turned ) {
            report( 'ok', "every cluster being activated already has its status probe on" );
        } else {
            report( 'todo', "activate the status probe for " . implode( ', ', $turned )
                            . " in $cluster_config" );
            $problem = rewrite_problem( $cluster_config, $cc_text, $cc_new, 'cluster_configuration', $cc_probes );
            if ( $problem !== '' ) {
                report( 'FAIL', "$cluster_config was left as it is: $problem. Activate the probes by hand" );
            } elseif ( $apply && confirm( "Activate those status probes in $cluster_config?" ) ) {
                write_file( $cluster_config, $cc_new );
                report( 'done', "$cluster_config updated (original in "
                                . backup_path( $cluster_config ) . ")" );
            }
        }
    }
}

## Probes and entries for clusters that are off. $active no longer holds what this run
## deactivates or converts, and $activated is what it turns on.
$final_active = $active;
foreach ( $activated as $name ) {
    $final_active[ $name ] = true;
}
## --activate turns a cluster on for the host; each instance's own list can still hide it, on purpose
## or because nobody turned it on there, so that list is only reported.
$shown = array_values( array_filter( $activate_want, function ( $name ) use ( $final_active ) {
    return isset( $final_active[ $name ] );
} ) );
if ( $shown ) {
    $instance_lists   = instance_cluster_lists( $wwwpath );
    $list_configs = [];
    foreach ( array_unique( array_filter( $instance_lists ) ) as $file ) {
        $list_configs[ $file ] = config_vars( $file, $list_why )[ 'cluster_configuration' ] ?? null;
        if ( !is_array( $list_configs[ $file ] ) ) {
            report( 'note', "could not read $file (" . reason( $list_why ) . "), so which clusters it hides was not checked" );
        }
    }
    foreach ( clusters_hidden_by_lists( $shown, $instance_lists, $list_configs ) as $file => $h ) {
        report( 'note', "the submission page of " . implode( ', ', $h[ 'instances' ] ) . " does not offer "
                        . implode( ', ', $h[ 'names' ] ) . ": $file does not have 'active' => true there" );
    }
}
$cluster_config = "$us3bin/cluster_config.php";
$probes = [];
if ( is_file( $cluster_config ) ) {
    $cc_vars = config_vars( $cluster_config, $cc_why );
    if ( !is_array( $cc_vars[ 'cluster_configuration' ] ?? null ) ) {
        report( 'note', "could not read $cluster_config (" . reason( $cc_why ) . "), so its probes were not checked" );
    } else {
        $probes = $cc_vars[ 'cluster_configuration' ];
    }
}
$here = this_host_cluster_entries( $clusters, $final_active, this_host_names( php_uname( 'n' ) ) );
foreach ( self_ssh_cluster_entries( $here ) as $name ) {
    report( 'note', "$name reaches this host's Slurm over ssh on every submit and poll;"
                    . " set 'localhost' => true on it, or remove it if another entry already covers its queue" );
}
foreach ( duplicate_cluster_entries( $here, local_default_partition() ) as $same ) {
    report( 'note', "the active entries " . implode( ', ', $same ) . " send the same jobs to the same partition"
                    . " of this host's Slurm; keep one and remove the others from $global_config" );
}
$retired = retired_cluster_entries( $clusters, $final_active, function ( $name ) {
    return template_cluster( $name ) !== null;
}, $cluster_values_file === null ? null : $cluster_values[ 'clusters' ] );
if ( template_cluster( '', $tpl_why ) === null && $tpl_why !== "the template has no '' entry" ) {
    if ( $remove_retired ) {
        report( 'input', "--remove-retired: $tpl_why, so which entries it lacks is not known" );
    }
    $retired = [];
}
if ( $retired && !$remove_retired ) {
    report( 'note', "inactive cluster entries with no template entry, left over from Airavata, another scheduler or the cluster values file: "
                    . implode( ', ', $retired ) . "; --remove-retired removes them and their probes" );
}
$removing = !$config_edit_problem && $remove_retired ? $retired : [];
$probes_off = $config_edit_problem ? [] : array_values( array_diff( probes_to_turn_off( $probes, $clusters, $final_active ), $removing ) );
if ( $probes_off ) {
    report( 'todo', "turn off the status probe in $cluster_config for " . implode( ', ', $probes_off )
                    . ": its cluster entry is inactive, so nothing can submit to it" );
} elseif ( $probes ) {
    report( 'ok', "no status probe is on for an inactive cluster" );
}
if ( $removing ) {
    report( 'todo', "remove the retired cluster entries " . implode( ', ', $removing ) . " from $global_config"
                    . ( array_intersect( $removing, array_keys( $probes ) ) ? " and their probes from $cluster_config" : '' ) );
}

## The Airavata bridge that older releases cloned under common: 4.3.0 neither carries nor uses it.
## --remove-retired moves it into this run's backup directory, where a backout finds it.
$bridge_dir = airavata_bridge_checkout( $wwwpath );
if ( $bridge_dir !== null && !$remove_retired ) {
    report( 'note', "$bridge_dir is the Airavata bridge, which 4.3.0 no longer uses; --remove-retired moves it into this run's backup directory" );
} elseif ( $bridge_dir !== null ) {
    list( $bridge_dirty, $bridge_git_err, $bridge_git_rc ) = capture( 'GIT_OPTIONAL_LOCKS=0 git -c safe.directory=* -C ' . escapeshellarg( $bridge_dir ) . ' status --porcelain' );
    if ( $bridge_git_rc !== 0 ) {
        report( 'note', "$bridge_dir: git could not read its status, so --remove-retired left it in place: " . reason( $bridge_git_err ) );
    } elseif ( trim( $bridge_dirty ) !== '' ) {
        report( 'note', "$bridge_dir has local changes, so --remove-retired left it in place" );
    } else {
        report( 'todo', "move the Airavata bridge $bridge_dir into the backup directory" );
        if ( $apply && confirm( "Move $bridge_dir into the backup directory?" ) ) {
            $bridge_to = ensure_backup_dir() . '/' . basename( $bridge_dir );
            list( , $bridge_err, $bridge_rc ) = capture( 'mv ' . escapeshellarg( $bridge_dir ) . ' ' . escapeshellarg( $bridge_to ) );
            if ( $bridge_rc === 0 ) {
                $changes++;
                report( 'done', "$bridge_dir is in $bridge_to" );
            } else {
                report( 'FAIL', "could not move $bridge_dir: " . reason( $bridge_err ) );
            }
        }
    }
}

$probe_drop   = array_values( array_intersect( $removing, array_keys( $probes ) ) );
$probes_after = array_diff_key( $probes, array_flip( $probe_drop ) );
foreach ( $probes_off as $name ) {
    $probes_after[ $name ][ 'active' ] = false;
}
$status_rows = [];
if ( $probes && ( $res = mysqli_query( $gdb, "SELECT cluster FROM cluster_status ORDER BY cluster" ) ) ) {
    foreach ( mysqli_fetch_all( $res ) as $row ) {
        $status_rows[] = $row[ 0 ];
    }
}
$rows_drop = !$config_edit_problem && $probes ? status_rows_to_drop( $status_rows, $probes_after ) : [];
if ( $rows_drop ) {
    report( 'todo', "delete the gfac.cluster_status rows of " . implode( ', ', $rows_drop )
                    . ": no probe refreshes them, and dbinst logs each as stale on every page load" );
}

## What each file becomes, checked in the check pass too, so --apply does not find out halfway.
$gc_new   = remove_array_entries( $gc_text, 'cluster_details', $removing );
$cc_text  = is_file( $cluster_config ) ? (string) file_get_contents( $cluster_config ) : '';
$cc_off   = array_values( array_diff( $probes_off, $activated ) );
$cc_new   = rewrite_probe_entries( $cc_text, $probes_after, array_merge( $probe_drop, $cc_off ) );
$gc_now   = $removing ? ( config_text_vars( $global_config, $gc_text )[ 'cluster_details' ] ?? [] ) : [];
$problems = [];
if ( $removing ) {
    $problems[ $global_config ] = rewrite_problem( $global_config, $gc_text, $gc_new, 'cluster_details',
                                                   array_diff_key( $gc_now, array_flip( $removing ) ) );
}
if ( $cc_off || $probe_drop ) {
    $problems[ $cluster_config ] = rewrite_problem( $cluster_config, $cc_text, $cc_new, 'cluster_configuration', $probes_after );
}
foreach ( array_filter( $problems ) as $file => $problem ) {
    report( 'FAIL', "$file was left as it is: $problem. Make the changes above in it by hand" );
}
if ( $apply && $removing && $problems[ $global_config ] === '' && confirm( "Remove " . implode( ', ', $removing ) . " from $global_config?" ) ) {
    write_file( $global_config, $gc_new );
    report( 'done', "$global_config: removed " . implode( ', ', $removing ) . " (original in " . backup_path( $global_config ) . ")" );
}
if ( $apply && ( $cc_off || $probe_drop ) && $problems[ $cluster_config ] === ''
     && confirm( "Update the status probes in $cluster_config?" ) ) {
    write_file( $cluster_config, $cc_new );
    report( 'done', "$cluster_config updated (original in " . backup_path( $cluster_config ) . ")" );
}
if ( !empty( $problems[ $cluster_config ] ) ) {
    $rows_drop = [];   ## their probes are still on
}
if ( $apply && $rows_drop && confirm( "Delete those gfac.cluster_status rows?" ) ) {
    $drop_rows  = mysqli_prepare( $gdb, 'DELETE FROM cluster_status WHERE cluster = ?' );
    $drop_error = $drop_rows ? '' : mysqli_error( $gdb );
    foreach ( $drop_rows ? $rows_drop : [] as $row_cluster ) {
        if ( !$drop_rows->bind_param( 's', $row_cluster ) || !$drop_rows->execute() ) {
            $drop_error = $drop_rows->error;
            break;
        }
    }
    if ( $drop_rows && $drop_error === '' ) {
        $changes++;
        report( 'done', "deleted the gfac.cluster_status rows of " . implode( ', ', $rows_drop ) );
    } else {
        report( 'note', "could not delete the gfac.cluster_status rows of " . implode( ', ', $rows_drop )
                        . ": " . reason( $drop_error ) );
    }
}

## ------------------------------------------------------------- 4. SSH

step( "4. SSH host keys and access (StrictHostKeyChecking=yes is the default)" );

## --activate names clusters not in $active yet (that is the point of
## --activate), so without this they never got here: no host key was ever
## offered for them, and --activate's own ssh test above only ever ran as
## us3, leaving a separate web account with no key or known_hosts entry of
## its own on the cluster that is about to go live for it too. Pools are
## excluded (same reasoning as the env_script_lines/single_node checks
## above): a pool has no login/host of its own for ssh to reach. A
## 'localhost' => true entry is NOT excluded wholesale -- remote_exec's
## is_local() only skips ssh for the account that actually matches the
## entry's login user (on a fresh
## build the appliance's own account reaches itself via cp/exec and never
## needs a key, but php-fpm commonly runs as a separate web account that
## does not match the login user, and that account still falls back to
## ssh for the same entry). Which accounts get skipped is decided per
## entry, per account, below -- not here.
$ssh_targets = array_diff_key( $active, $pools );
foreach ( $activate_want as $name ) {
    if ( isset( $ssh_targets[ $name ] ) || !is_array( $clusters[ $name ] ?? null ) ) {
        continue;
    }
    ## Still 'http': the --activate block below is going to refuse this one
    ## with "convert it first", so there is no point offering ssh setup for
    ## it yet, and step 3's conversion loop hasn't necessarily given it a
    ## real 'name'/'login' to test against. A missing submittype is Slurm,
    ## not 'http' -- the 4.3.0 template's entries carry no submittype key at
    ## all, so this used to skip ssh setup for every one of them too.
    if ( strtolower( (string) ( $clusters[ $name ][ 'submittype' ] ?? 'slurm' ) ) !== 'slurm' ) {
        continue;
    }
    $ssh_targets[ $name ] = $clusters[ $name ];
}

foreach ( $ssh_targets as $name => $c ) {
    $host  = $c[ 'name' ] ?? '';
    $port  = (int) ( $c[ 'sshport' ] ?? 22 );
    $login = $c[ 'login' ] ?? "us3@$host";
    if ( $host === '' ) {
        report( 'FAIL', "$name has no 'name'" );
        continue;
    }
    ## The key has to be recorded for the host ssh actually connects to, which is
    ## the login's host part and not always the cluster's 'name': the template's
    ## expanse entries are name expanse.sdsc.edu, login us3@login.expanse.sdsc.edu,
    ## and the appliance nodes are name us3iab-node0.localhost, login us3@us3iab-node0.
    ## Recording 'name' leaves StrictHostKeyChecking=yes rejecting every connection.
    $ssh_host = strpos( $login, '@' ) !== false
              ? substr( $login, strrpos( $login, '@' ) + 1 )
              : $login;
    if ( $ssh_host !== $host ) {
        report( 'note', "$name: ssh connects to $ssh_host, not the entry's name $host;"
                        . " the host key is recorded for $ssh_host" );
    }
    ## On an Ansible-built host php-fpm runs as us3, so the two accounts are one and
    ## the web-to-us3 key would be a key authorizing us3 to reach itself: no access
    ## is gained and an unnecessary key is the kind of thing nobody later dares
    ## remove. array_unique keyed on the account name, so the loop runs once there.
    $accounts = [ 'us3' => $us3_entry ];
    if ( $web_user !== 'us3' ) {
        $accounts[ $web_user ] = $web_entry;
    }
    $login_user = entry_login_user( $login );
    foreach ( $accounts as $account => $entry ) {
        ## is_local() in remote_exec.php only takes the local cp/exec path
        ## when the calling account matches the entry's login user; every
        ## other account still falls back to ssh for this same entry, so
        ## only the matching account's key setup is skipped here.
        if ( cluster_entry_is_local( $c[ 'localhost' ] ?? false ) && $account === $login_user ) {
            continue;
        }
        $known  = $entry[ 'dir' ] . "/.ssh/known_hosts";
        $lookup = $port === 22 ? $ssh_host : "[$ssh_host]:$port";
        ## Changes proposed but not yet made. They explain a failing ssh test, which
        ## is why a dry run reports one rather than a FAIL. Named apart from the
        ## global $pending counter report() increments: this used to be called
        ## $pending too, which clobbered that counter with an array the moment
        ## this line ran, corrupting every report() call afterward.
        $ssh_pending = array();
        list( $o, $ferr, $found ) = capture( 'ssh-keygen -F ' . escapeshellarg( $lookup ) . ' -f ' . escapeshellarg( $known ) );
        if ( $found !== 0 && $ferr !== '' && !preg_match( '/No such file or directory/', $ferr ) ) {
            ## An unreadable known_hosts is not the same as a missing entry.
            report( 'FAIL', "$name: could not search $known: " . reason( $ferr ) );
            continue;
        }
        if ( $found !== 0 ) {
            list( $keys, $kerr, $krc ) = capture( 'ssh-keyscan -p ' . $port . ' ' . escapeshellarg( $ssh_host ) );
            if ( trim( $keys ) === '' ) {
                report( 'FAIL', "$name: no host key could be fetched from $ssh_host:$port (exit $krc): " . reason( $kerr ) );
                continue;
            }
            ## Fingerprint the keys just fetched, rather than fetching a second
            ## time, so the operator approves exactly what gets installed.
            $keyfile = tempnam( sys_get_temp_dir(), 'us3keys' );
            if ( $keyfile === false || file_put_contents( $keyfile, $keys . "\n" ) === false ) {
                report( 'FAIL', "$name: could not stage the fetched host keys for review" );
                @unlink( $keyfile );
                continue;
            }
            list( $fp, $fperr, $fprc ) = capture( 'ssh-keygen -lf ' . escapeshellarg( $keyfile ) );
            @unlink( $keyfile );
            if ( $fprc !== 0 ) {
                report( 'FAIL', "$name: could not fingerprint $ssh_host's host keys: " . reason( $fperr ) );
                continue;
            }
            report( 'todo', "$name: record $ssh_host's host key for $account:\n            "
                            . implode( "\n            ", explode( "\n", $fp ) ) );
            $ssh_pending[ 'host key' ] = true;
            if ( $apply && confirm_host_keys( "Do these fingerprints match $ssh_host's real host keys?" ) ) {
                $dir = dirname( $known );
                if ( !is_dir( $dir ) && !@mkdir( $dir, 0700, true ) ) {
                    report( 'FAIL', "$name: could not create $dir" );
                    continue;
                }
                $saved = backup_append_target( $known, "known_hosts.$account" );
                if ( $saved === '' ) {
                    report( 'FAIL', "$name: could not back up $known, so the append was not made" );
                    continue;
                }
                if ( file_put_contents( $known, $keys . "\n", FILE_APPEND ) === false ) {
                    report( 'FAIL', "$name: could not append $ssh_host's host key to $known" );
                    continue;
                }
                $owned = chown( $dir, $account ) && chown( $known, $account )
                         && chgrp( $known, $entry[ 'gid' ] ) && chmod( $dir, 0700 ) && chmod( $known, 0600 );
                if ( $owned ) {
                    unset( $ssh_pending[ 'host key' ] );
                }
                $changes++;
                report( $owned ? 'done' : 'FAIL',
                        $owned ? "$name: $ssh_host's host key recorded for $account (previous $known in $saved)"
                               : "$name: $known was written but its owner or mode could not be set" );            }
        }
        $ssh = "ssh -n -p $port -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=yes " . escapeshellarg( $login ) . " true";
        $rc  = run_as( $account, $ssh, $ssh_out, $ssh_err );
        if ( $rc !== 0 && $name === $host_cluster ) {
            report( 'todo', "$name: authorize $account's key for its login on this host" );
            $ssh_pending[ 'authorized key' ] = true;
            if ( $apply && confirm( "Set up $account's SSH key for $name's login?" ) ) {
                if ( authorize_local_key( $account, $entry, explode( '@', $login )[ 0 ] ) ) {
                    $changes++;
                    $rc = run_as( $account, $ssh, $ssh_out, $ssh_err );
                    if ( $rc === 0 ) {
                        unset( $ssh_pending[ 'authorized key' ] );
                    }
                    report( $rc === 0 ? 'done' : 'FAIL', "$name: $account's key authorized for its login" );
                } else {
                    report( 'FAIL', "$name: could not authorize $account's key for its login" );
                }            }
        }
        if ( $rc !== 0 && $ssh_pending ) {
            ## The test cannot pass before the changes just proposed are made, so a
            ## dry run on a host that has never had the key reports the consequence
            ## of its own todos. Reported as a FAIL it made every such run exit 1,
            ## which left a genuine FAIL indistinguishable.
            report( 'todo', "$name: $account can ssh to its login once the "
                            . implode( ' and ', array_keys( $ssh_pending ) ) . " above "
                            . ( count( $ssh_pending ) > 1 ? 'are' : 'is' ) . " in place" );
        } else {
            report( $rc === 0 ? 'ok' : 'FAIL', "$name: $account can ssh to its login"
                    . ( $rc === 0 ? '' : " (exit $rc: install the account's key, including for the host itself) "
                                         . ssh_reason( $ssh_err !== '' ? $ssh_err : $ssh_out, $login ) ) );
        }
    }
}

## ------------------------------------------------------------- 5. breaker directory

step( "5. Circuit-breaker, dispatch spool, ssh-control and elog directories, the runtime-advisory pilot table,"
    . " and the retired selector's tables" );

$web_group_entry = posix_getgrnam( $web_group );
if ( $web_group_entry === false ) {
    error_exit( "no '$web_group' group on this host" );
}
$want_gid = $web_group_entry[ 'gid' ];
if ( is_dir( $breaker_dir ) && !is_link( $breaker_dir )
     && fileowner( $breaker_dir ) === $us3_entry[ 'uid' ] && filegroup( $breaker_dir ) === $want_gid
     && ( fileperms( $breaker_dir ) & 07777 ) === 02770 ) {
    report( 'ok', "$breaker_dir is 2770 us3:$web_group" );
} else {
    report( 'todo', "create $breaker_dir as 2770 us3:$web_group" );
    if ( $apply ) {
        if ( is_link( $breaker_dir ) ) {
            report( 'FAIL', "$breaker_dir is a symlink; remove it by hand and rerun" );
        } elseif ( !is_dir( $breaker_dir ) && !@mkdir( $breaker_dir, 02770, true ) ) {
            $last = error_get_last();
            report( 'FAIL', "could not create $breaker_dir: " . reason( is_array( $last ) ? $last[ 'message' ] : '' ) );
        } else {
            $changes++;
            ## mkdir's mode is masked by the umask, so set owner and mode explicitly.
            $set = chown( $breaker_dir, 'us3' ) && chgrp( $breaker_dir, $web_group ) && chmod( $breaker_dir, 02770 );
            report( $set ? 'done' : 'FAIL',
                    $set ? "$breaker_dir created as 2770 us3:$web_group"
                         : "$breaker_dir exists but its owner, group or mode could not be set" );
        }
    }
}

## The dispatch worker's receipt spool: a submission outcome the database could
## not record is kept here until replayed. Only us3 runs the worker, and the
## receipts are recovery evidence, so the directory is private to it.
$dispatch_spool = isset( $gc[ 'global_dispatch_spool_dir' ] ) && $gc[ 'global_dispatch_spool_dir' ] !== ''
                ? rtrim( (string) $gc[ 'global_dispatch_spool_dir' ], '/' )
                : "$us3_home/lims/etc/dispatch-spool";
if ( is_dir( $dispatch_spool ) && !is_link( $dispatch_spool )
     && fileowner( $dispatch_spool ) === $us3_entry[ 'uid' ] && ( fileperms( $dispatch_spool ) & 07777 ) === 0700 ) {
    report( 'ok', "$dispatch_spool is 0700 us3" );
} else {
    report( 'todo', "create $dispatch_spool as 0700 us3" );
    if ( $apply ) {
        if ( is_link( $dispatch_spool ) ) {
            report( 'FAIL', "$dispatch_spool is a symlink; remove it by hand and rerun" );
        } elseif ( !is_dir( $dispatch_spool ) && !@mkdir( $dispatch_spool, 0700, true ) ) {
            $last = error_get_last();
            report( 'FAIL', "could not create $dispatch_spool: " . reason( is_array( $last ) ? $last[ 'message' ] : '' ) );
        } else {
            $changes++;
            $set = chown( $dispatch_spool, 'us3' ) && chgrp( $dispatch_spool, $us3_entry[ 'gid' ] ) && chmod( $dispatch_spool, 0700 );
            report( $set ? 'done' : 'FAIL',
                    $set ? "$dispatch_spool created as 0700 us3" : "$dispatch_spool exists but its owner or mode could not be set" );
        }
    }
}

## Where submit_slurm's reused ssh/scp connection keeps its control socket,
## mirroring remote_exec::default_control_dir()'s own default.
## Sticky bit, not just 2770 like the breaker dir: unlike the breaker, every
## account also creates its OWN subdirectory under here at runtime
## (remote_exec::controlPath()), and without the sticky bit either account
## could rename or replace the other's subdirectory out from under it.
$ssh_control_dir = isset( $gc[ 'global_ssh_control_dir' ] ) && $gc[ 'global_ssh_control_dir' ] !== ''
                  ? rtrim( (string) $gc[ 'global_ssh_control_dir' ], '/' )
                  : "$us3_home/lims/etc/ssh-control";
if ( is_dir( $ssh_control_dir ) && !is_link( $ssh_control_dir )
     && fileowner( $ssh_control_dir ) === $us3_entry[ 'uid' ] && filegroup( $ssh_control_dir ) === $want_gid
     && ( fileperms( $ssh_control_dir ) & 07777 ) === 03770 ) {
    report( 'ok', "$ssh_control_dir is 3770 us3:$web_group" );
} else {
    report( 'todo', "create $ssh_control_dir as 3770 us3:$web_group" );
    if ( $apply ) {
        if ( is_link( $ssh_control_dir ) ) {
            report( 'FAIL', "$ssh_control_dir is a symlink; remove it by hand and rerun" );
        } elseif ( !is_dir( $ssh_control_dir ) && !@mkdir( $ssh_control_dir, 03770, true ) ) {
            $last = error_get_last();
            report( 'FAIL', "could not create $ssh_control_dir: " . reason( is_array( $last ) ? $last[ 'message' ] : '' ) );
        } else {
            $changes++;
            $set = chown( $ssh_control_dir, 'us3' ) && chgrp( $ssh_control_dir, $web_group )
                 && chmod( $ssh_control_dir, 03770 );
            report( $set ? 'done' : 'FAIL',
                    $set ? "$ssh_control_dir created as 3770 us3:$web_group"
                         : "$ssh_control_dir exists but its owner, group or mode could not be set" );
        }
    }
}

## elog.php's own state: elog.txt and its HMAC key, so a split
## web/us3 account host does not depend on whichever account happens to
## create them first. elog.txt is provisioned empty rather than left for
## elog() to create on first use, because elog() only narrows a *brand new*
## file to 0660 shared -- provisioning it 0660 shared from the start is what
## keeps the other account able to write it too, before its first request.
## The key, unlike the log, is generated now rather than left empty for
## elog_hmac_key()'s own first-writer-wins link() dance: an empty file
## provisioned here would otherwise trip that function's own "exists but is
## empty" warning on every single request until some account happened to
## fill it.
##
## Always $us3_home/lims/etc, not $gc['global_elog_dir']: elog.php's own
## callers (queue_setup_1/2/3.php, 2DSA_1.php) call elog() before
## global_config.php is ever loaded, so an operator-set override here would
## provision one directory while elog() itself, at actual runtime, always
## logs to this same hardcoded default regardless. Removed rather than
## wired up to load earlier: nothing else needs config.php loaded before
## elog() on those pages, and moving that load order is a much larger
## change than this setting is worth.
$elog_dir = "$us3_home/lims/etc";
## elog.txt.1 is deliberately not provisioned here: elog.php rotates by
## rename(), not by writing .1 in place, and a rename() needs write access
## to $elog_dir itself, not just to the file being provisioned -- a
## provisioned .1 does not give the web account that on a split-account
## host (0755 us3:us3 $elog_dir), so this never actually let the web
## account rotate -- there, .1 stays us3:us3 whenever us3 itself rotates,
## and apache's own rotation attempt simply fails outright (no write
## access to $elog_dir at all), so it never leaves a wrongly-owned file
## behind either. Worse on a roles host instead (a single account, not a
## split one, where PHP-FPM runs as us3 with secondary group apache):
## every rotation there leaves .1 owned us3:apache, so a provisioned 0660
## us3:<web group> .1 would never stay that way and --check would never
## converge.
## See dbinst's elog.php for the accepted limitation this leaves: the
## web account cannot rotate elog.txt on a split-account host today.
$elog_targets = [
    "$elog_dir/elog.txt"        => [ 0660, '' ],
    "$elog_dir/elog_hmac_key"   => [ 0640, null ],   ## null content: generate 32 random bytes if missing
];
foreach ( $elog_targets as $path => $spec ) {
    list( $want_mode, $empty_content ) = $spec;
    $want_mode_str = sprintf( '0%o', $want_mode );
    ## A key is never meant to be 0 bytes: elog_hmac_key()
    ## reads it with file_get_contents(), and treats empty exactly the same
    ## as missing -- an empty key already right owner/mode/group would
    ## otherwise report 'ok' and get left empty forever, with every account
    ## warning on every request and digests changing per call. elog.txt
    ## itself is legitimately empty when freshly provisioned, so this only
    ## applies when $empty_content is null (the key).
    $size_ok = $empty_content !== null || !is_file( $path ) || filesize( $path ) > 0;
    if ( $size_ok && is_file( $path ) && !is_link( $path )
         && fileowner( $path ) === $us3_entry[ 'uid' ] && filegroup( $path ) === $want_gid
         && ( fileperms( $path ) & 07777 ) === $want_mode ) {
        report( 'ok', "$path is $want_mode_str us3:$web_group" );
        continue;
    }
    report( 'todo', "create or fix $path as $want_mode_str us3:$web_group" );
    if ( !$apply ) {
        continue;
    }
    if ( is_link( $path ) ) {
        report( 'FAIL', "$path is a symlink; remove it by hand and rerun" );
        continue;
    }
    if ( !is_file( $path ) || ( $empty_content === null && filesize( $path ) === 0 ) ) {
        $content = $empty_content !== null ? $empty_content : random_bytes( 32 );
        ## umask(0077) for the window between creating the file and the
        ## chmod()/chown() below: file_put_contents()
        ## otherwise creates it under this process's own umask (commonly
        ## 0644 root:root for uslims_upgrade.php, run as root), leaving the
        ## HMAC key itself world-readable until those calls run. An
        ## unrelated account polling the directory in the meantime read it
        ## every time. Matches dbinst's own elog_hmac_key().
        $old_umask = umask( 0077 );
        $written = file_put_contents( $path, $content );
        umask( $old_umask );
        if ( $written === false ) {
            report( 'FAIL', "could not create $path" );
            continue;
        }
    }
    $changes++;
    $set = chown( $path, 'us3' ) && chgrp( $path, $web_group ) && chmod( $path, $want_mode );
    report( $set ? 'done' : 'FAIL',
            $set ? "$path is now $want_mode_str us3:$web_group"
                 : "$path exists but its owner, group or mode could not be set" );
}

## The families common's runtime advisory serves, one artifact file each.
function runtime_advisory_families() {
    return [ '2DSA', 'GA', 'PCSA' ];
}

## What installing $source_dir's artifacts into $dest_dir means, per family:
## [ family, status, message, source path to install or null ]. $load reads a
## file the way the advisory will, throwing for one it could not use. An
## installed file is ok only with the same sha256 and mode 0640 $uid:$gid.
function runtime_advisory_artifact_plan( $source_dir, $dest_dir, callable $load, $uid, $gid ) {
    if ( !is_dir( $source_dir ) ) {
        return [ [ null, 'FAIL', "--runtime-advisory: $source_dir is not a directory", null ] ];
    }
    $plan  = [];
    $found = false;
    foreach ( runtime_advisory_families() as $family ) {
        $name = "runtime_advisory_$family.json";
        $src  = "$source_dir/$name";
        $dest = "$dest_dir/$name";
        if ( !is_file( $src ) ) {
            if ( is_file( $dest ) ) {
                $plan[] = [ $family, 'note', "$dest is installed but $source_dir has no $name;"
                                           . " $family is served from the installed file until it is removed", null ];
            }
            continue;
        }
        $found = true;
        try {
            $declared = (string) $load( $src )->family();
        } catch ( Throwable $e ) {
            $plan[] = [ $family, 'FAIL', "$src is not a usable artifact: " . reason( $e->getMessage() ), null ];
            continue;
        }
        if ( $declared !== $family ) {
            $plan[] = [ $family, 'FAIL', "$src declares family $declared, not $family", null ];
            continue;
        }
        $sha = hash_file( 'sha256', $src );
        if ( is_file( $dest ) && !is_link( $dest ) && hash_file( 'sha256', $dest ) === $sha
             && fileowner( $dest ) === $uid && filegroup( $dest ) === $gid && ( fileperms( $dest ) & 07777 ) === 0640 ) {
            $plan[] = [ $family, 'ok', "$dest is installed (sha256 $sha)", null ];
        } else {
            $plan[] = [ $family, 'todo', "install $src as $dest, 0640 (sha256 $sha)", $src ];
        }
    }
    if ( !$found ) {
        return [ [ null, 'FAIL', "--runtime-advisory: $source_dir has no runtime_advisory_<family>.json for any of "
                                 . implode( ', ', runtime_advisory_families() ), null ] ];
    }
    return $plan;
}

## Which of the plan's artifacts to install: all or none, decided before any is copied.
## [ sources, held, [ status, message ] or null ]; held keeps the switch as it is.
function runtime_advisory_installs( array $plan, array $gc, $group_ok, $group, $table_ready, $pilot_sql ) {
    if ( !$group_ok ) {
        return [ [], true, [ 'FAIL', "--runtime-advisory: no '$group' group on this host, so nothing is installed" ] ];
    }
    if ( isset( $gc[ 'global_runtime_advisory_artifact' ] ) ) {
        return [ [], true, [ 'FAIL', 'global_config.php sets $global_runtime_advisory_artifact, so the advisory would not'
                                   . ' read the artifacts --runtime-advisory installs; nothing is installed. Remove that setting and rerun' ] ];
    }
    foreach ( $plan as $entry ) {
        if ( $entry[ 1 ] === 'FAIL' ) {
            return [ [], true, [ 'note', 'nothing is installed, and the runtime advisory switch is left as it is,'
                                       . ' until every artifact above passes' ] ];
        }
    }
    if ( !$table_ready ) {
        return [ [], true, [ 'FAIL', "--runtime-advisory: gfac.runtime_prediction doesn't exist and the gfac account"
                                   . " can't create it, so the advisory would record nothing; nothing is installed."
                                   . " An account with CREATE on gfac can create it (mysql gfac < $pilot_sql); then rerun" ] ];
    }
    return [ array_values( array_filter( array_column( $plan, 3 ) ) ), false, null ];
}

## A pilot table the gfac account can't fix: a note while the advisory is off, a FAIL while it is on.
function runtime_pilot_gap( $message, $advisory_on ) {
    return $advisory_on
        ? [ 'FAIL', "the runtime advisory is on and records nothing until this is fixed: $message" ]
        : [ 'note', $message ];
}

## The managed global_config.php lines for the runtime advisory, and the reports:
## [ lines, [ [ status, message ], ... ] ]. $enable is true for --runtime-advisory DIR,
## false for --runtime-advisory off and null when neither was given. $mappings is
## cluster => identity from --prediction-cluster; $code gives an identity's cluster
## code in common's runtime_cluster_map, or null. $held: --runtime-advisory DIR was given and held back.
function runtime_advisory_settings( array $gc, $enable, array $mappings, callable $code, $held = false ) {
    $lines   = [];
    $reports = [];
    $on      = !empty( $gc[ 'global_runtime_advisory_enabled' ] );

    if ( $enable === true && isset( $gc[ 'global_runtime_advisory_artifact' ] ) ) {
        $reports[] = [ 'FAIL', 'global_config.php sets $global_runtime_advisory_artifact, so the advisory would not'
                             . ' read the artifacts --runtime-advisory installs; remove that setting and rerun' ];
    } elseif ( $enable === true && !$on ) {
        $lines[]   = '$global_runtime_advisory_enabled = true;';
        $reports[] = [ 'todo', 'turn the runtime advisory on ($global_runtime_advisory_enabled = true)' ];
    } elseif ( $enable === false && $on ) {
        $lines[]   = '$global_runtime_advisory_enabled = false;';
        $reports[] = [ 'todo', 'turn the runtime advisory off ($global_runtime_advisory_enabled = false)' ];
    } elseif ( $enable !== null ) {
        $reports[] = [ 'ok', 'the runtime advisory is already ' . ( $on ? 'on' : 'off' ) ];
    } elseif ( $held ) {
        $reports[] = [ 'note', 'the runtime advisory stays ' . ( $on ? 'on' : 'off' ) ];
    } else {
        $reports[] = [ 'note', 'the runtime advisory is ' . ( $on ? 'on' : 'off' )
                             . ' on this host; --runtime-advisory DIR|off changes it' ];
    }

    $clusters = is_array( $gc[ 'cluster_details' ] ?? null ) ? $gc[ 'cluster_details' ] : [];
    foreach ( $mappings as $cluster => $identity ) {
        if ( !isset( $clusters[ $cluster ] ) ) {
            $reports[] = [ 'FAIL', "--prediction-cluster: no cluster '$cluster' in global_config.php" ];
        } elseif ( $code( $identity ) === null ) {
            $reports[] = [ 'FAIL', "--prediction-cluster: '$identity' has no code in common's runtime_cluster_map.php" ];
        } elseif ( ( $clusters[ $cluster ][ 'prediction_cluster_name' ] ?? null ) === $identity ) {
            $reports[] = [ 'ok', "'$cluster' is scored as $identity" ];
        } else {
            $lines[]   = '$cluster_details[ ' . var_export( (string) $cluster, true )
                       . " ][ 'prediction_cluster_name' ] = " . var_export( (string) $identity, true ) . ';';
            $reports[] = [ 'todo', "score '$cluster' as $identity (prediction_cluster_name)" ];
        }
    }
    return [ $lines, $reports ];
}

## Classifies the outcome of actually running gfac.runtime_prediction's
## CREATE TABLE (the runtime advisory pilot table), given facts the caller has
## already gathered -- pure, no DB access, no globals -- so the "optional,
## pilot-scoped" downgrade below (a missing-privilege error is a note, not a
## FAIL) is pinned down by a real unit test (in the lims aggregator's test
## suite, not this repo) instead of only ever being exercised against a
## live gfac account's actual privileges, the same gap
## that let single_node_sizing() above regress repeatedly. This
## step FAILed outright the first time it existed (744eef1), on every
## roles-built host, for exactly the two reasons this now downgrades to a
## note.
##
## $create_sql === '' (nothing left after stripping comments) is itself a
## real bug in the shipped file, not an optional-privilege gap, so it still
## FAILs. $create_ok/$create_errno/$create_error describe mysqli_query()'s
## result on $create_sql.
##
## Returns [$status, $message] for report().
function runtime_prediction_create_outcome( $create_sql, $create_ok, $create_errno, $create_error,
                                             $runtime_table_sql = 'common/class/prediction/runtime_pilot_table.sql',
                                             $advisory_on = false ) {
    if ( trim( (string) $create_sql ) === '' ) {
        return [ 'FAIL', "the runtime advisory pilot table's SQL file has no SQL left after"
                        . " stripping comments" ];
    }
    if ( $create_ok ) {
        return [ 'done', "gfac.runtime_prediction created" ];
    }
    if ( in_array( (int) $create_errno, [ 1142, 1044 ], true ) ) {
        ## 1142 (command denied) / 1044 (access denied to database): the gfac
        ## account lacking CREATE is an expected, optional gap for this
        ## pilot-scoped table, not an upgrade failure. An account that does
        ## have CREATE on gfac can still create it by hand with the same file.
        ## Absolute path: a relative path here fails for an
        ## operator running the suggested command from anywhere but the
        ## dbutils checkout itself.
        return runtime_pilot_gap( "gfac account lacks privilege to create the optional runtime advisory"
                        . " pilot table: " . reason( (string) $create_error )
                        . "; an account with CREATE on gfac can run it by hand:"
                        . " mysql gfac < $runtime_table_sql", $advisory_on );
    }
    return [ 'FAIL', "could not create gfac.runtime_prediction: " . reason( (string) $create_error ) ];
}


## Same classification as runtime_prediction_create_outcome(), for the
## additive ALTER an existing pilot table without the prediction_cluster
## columns needs instead of a CREATE. Without those columns every insert
## into the table fails.
function runtime_prediction_alter_outcome( $alter_sql, $alter_ok, $alter_errno, $alter_error,
                                            $runtime_table_alter_sql, $advisory_on = false ) {
    if ( trim( (string) $alter_sql ) === '' ) {
        return [ 'FAIL', "the runtime advisory pilot table's column-migration SQL file has no SQL"
                        . " left after stripping comments" ];
    }
    if ( $alter_ok ) {
        return [ 'done', "gfac.runtime_prediction.prediction_cluster[_source] and maxwall_reference_seconds columns added" ];
    }
    if ( in_array( (int) $alter_errno, [ 1142, 1044 ], true ) ) {
        return runtime_pilot_gap( "gfac account lacks privilege to add the optional runtime advisory"
                        . " pilot table's prediction_cluster and maxwall_reference_seconds columns, so every record will fail until they exist: "
                        . reason( (string) $alter_error )
                        . "; an account with ALTER on gfac can run it by hand:"
                        . " mysql gfac < $runtime_table_alter_sql", $advisory_on );
    }
    return [ 'FAIL', "could not add gfac.runtime_prediction's prediction_cluster and maxwall_reference_seconds columns: "
                    . reason( (string) $alter_error ) ];
}

## Whether $grants (one string per SHOW GRANTS row for the connected
## account) includes CREATE on gfac, directly or via ALL PRIVILEGES, at
## either schema or global scope. Pure, no DB access, so the roles-host
## false positive below (--check always claiming this table is a pending
## change, forever, on an account that --apply could never actually create
## it for either) is pinned down by a real unit test (in the lims
## aggregator's test suite, not this repo) instead of only ever being
## exercised against a live account's actual grants.
function gfac_runtime_table_create_privileged( array $grants ) {
    foreach ( $grants as $line ) {
        if ( ! preg_match( '/^GRANT\s+(.+?)\s+ON\s+(\S+)\s+TO\s/i', $line, $m ) ) {
            continue;
        }
        $privs = $m[ 1 ];
        $scope = $m[ 2 ];
        $on_gfac_or_global = (bool) preg_match( '/^(\*\.\*|`?gfac`?\.\*)$/i', $scope );
        ## CREATE as its own comma-separated item, not a prefix: SHOW GRANTS
        ## also lists "CREATE TEMPORARY TABLES", "CREATE VIEW", "CREATE
        ## ROUTINE", etc. as separate, unrelated privileges, each starting
        ## with the same word. \bCREATE\b matched those too, so an account
        ## granted only one of them (never CREATE TABLE itself) looked
        ## privileged to --check forever -- it would report a pending
        ## change --apply could never actually make either.
        if ( $on_gfac_or_global
             && ( preg_match( '/\bALL PRIVILEGES\b/i', $privs )
                || preg_match( '/(?:^|,)\s*CREATE\s*(?:,|$)/i', $privs ) ) ) {
            return true;
        }
    }
    return false;
}

## Same reasoning as gfac_runtime_table_create_privileged(), for ALTER: an
## existing gfac.runtime_prediction created before prediction_cluster/
## prediction_cluster_source existed needs its own privilege (ALTER, not
## CREATE) to pick up the columns via runtime_pilot_table_add_prediction_cluster.sql.
## A roles-built gfac account (SELECT/INSERT/UPDATE/DELETE only) has neither,
## so this stays its own check rather than reusing the CREATE one and getting
## the wrong answer for this statement.
function gfac_runtime_table_alter_privileged( array $grants ) {
    foreach ( $grants as $line ) {
        if ( ! preg_match( '/^GRANT\s+(.+?)\s+ON\s+(\S+)\s+TO\s/i', $line, $m ) ) {
            continue;
        }
        $privs = $m[ 1 ];
        $scope = $m[ 2 ];
        $on_gfac_or_global = (bool) preg_match( '/^(\*\.\*|`?gfac`?\.\*)$/i', $scope );
        ## ALTER as its own comma-separated item, not a prefix match, for the
        ## same reason as CREATE above (no "ALTER ..." multi-word privilege
        ## exists in MariaDB's grant vocabulary today, but matching exactly
        ## costs nothing and stays correct if one ever does).
        if ( $on_gfac_or_global
             && ( preg_match( '/\bALL PRIVILEGES\b/i', $privs )
                || preg_match( '/(?:^|,)\s*ALTER\s*(?:,|$)/i', $privs ) ) ) {
            return true;
        }
    }
    return false;
}

## SHOW GRANTS rows for the connected account, as plain strings. Separated
## from gfac_runtime_table_create_privileged() so that function stays pure
## and testable without a database.
function mysqli_grant_rows( $link ) {
    $grants = [];
    $result = mysqli_query( $link, 'SHOW GRANTS' );
    if ( $result ) {
        while ( $row = mysqli_fetch_row( $result ) ) {
            $grants[] = $row[ 0 ];
        }
    }
    return $grants;
}

## Purely additive and optional: $global_runtime_advisory_enabled
## gates whether anything ever reads or writes this table, and
## CREATE TABLE IF NOT EXISTS is safe to run on every upgrade whether or not
## the pilot is turned on for this host -- that is how an admin enables it
## later without a separate migration step.
$runtime_table_sql = "$wwwpath/common/class/prediction/runtime_pilot_table.sql";
if ( !is_file( $runtime_table_sql ) ) {
    ## The runtime advisory pilot is optional, not a required
    ## part of this upgrade: a common checkout that predates it, or one
    ## built without the pilot, is not an upgrade failure.
    report( 'note', "$runtime_table_sql not present; skipping the optional runtime advisory"
          . " pilot table -- not required for this upgrade" );
} else {
    ## The additive migration for a table created before prediction_cluster/
    ## prediction_cluster_source existed. Checked beside $runtime_table_sql
    ## for the same optional-checkout reason; absent, the column check below
    ## is simply skipped, same as "already exists" used to report
    ## unconditionally before this existed.
    $runtime_table_alter_sql = "$wwwpath/common/class/prediction/runtime_pilot_table_add_prediction_cluster.sql";

    $exists = mysqli_query( $gdb, "SHOW TABLES IN gfac LIKE 'runtime_prediction'" );
    if ( $exists && mysqli_num_rows( $exists ) > 0 ) {
        ## The table existing says nothing about whether it has these two
        ## columns: a table created from an older runtime_pilot_table.sql
        ## lacks them, and every insert into it then fails.
        ## All three by name, and all three required: one or two matching is the half-migrated
        ## state this ALTER exists to repair, not "done".
        $has_columns = is_file( $runtime_table_alter_sql )
            ? mysqli_query( $gdb, "SHOW COLUMNS FROM gfac.runtime_prediction WHERE Field IN"
                                . " ( 'prediction_cluster', 'prediction_cluster_source', 'maxwall_reference_seconds' )" )
            : null;

        if ( $has_columns === null ) {
            report( 'ok', "gfac.runtime_prediction already exists"
                  . " ($runtime_table_alter_sql not present; skipping the column check)" );
        } elseif ( $has_columns && mysqli_num_rows( $has_columns ) >= 3 ) {
            report( 'ok', "gfac.runtime_prediction already exists, with prediction_cluster and maxwall_reference_seconds columns" );
        } elseif ( ! $apply && ! gfac_runtime_table_alter_privileged( mysqli_grant_rows( $gdb ) ) ) {
            ## Same --check/--apply privilege-probe reasoning as the CREATE
            ## case below, for ALTER instead: a roles-built gfac account has
            ## neither, so without this, --check would report this as a
            ## pending change forever that --apply could never actually make.
            list( $status, $message ) = runtime_pilot_gap( "gfac account lacks privilege to add the optional runtime advisory"
                  . " pilot table's prediction_cluster and maxwall_reference_seconds columns, so every record will fail until they exist; an account with ALTER"
                  . " on gfac can run it by hand: mysql gfac < $runtime_table_alter_sql", $advisory_on_after );
            report( $status, $message );
        } else {
            report( 'todo', "add gfac.runtime_prediction.prediction_cluster[_source] and maxwall_reference_seconds columns"
                  . " (runtime advisory pilot): $runtime_table_alter_sql" );
            if ( $apply ) {
                $lines = explode( "\n", (string) file_get_contents( $runtime_table_alter_sql ) );
                $alter = trim( implode( "\n", array_filter( $lines,
                    function ( $line ) { return !preg_match( '/^\s*--/', $line ); } ) ) );

                $alter_ok = $alter !== '' ? mysqli_query( $gdb, $alter ) : false;
                $errno    = 0;
                $error    = '';
                if ( $alter !== '' && !$alter_ok ) {
                    $errno = mysqli_errno( $gdb );
                    $error = mysqli_error( $gdb );
                }
                if ( $alter_ok ) {
                    $changes++;
                }

                list( $status, $message ) = runtime_prediction_alter_outcome(
                    $alter, $alter_ok, $errno, $error, $runtime_table_alter_sql, $advisory_on_after );
                report( $status, $message );
            }
        }
    } elseif ( ! gfac_runtime_table_create_privileged( mysqli_grant_rows( $gdb ) ) ) {
        ## --check never runs CREATE, so without this probe a roles-built
        ## gfac account (SELECT/INSERT/UPDATE/DELETE only) reports "1
        ## change(s) would be made" on every single --check, forever.
        ## Read-only (SHOW GRANTS), so --check still never touches the
        ## database. Applies to --apply too: the probe is
        ## reliable enough for --check alone to depend on, so it is
        ## reliable enough for --apply to skip the doomed attempt on too.
        list( $status, $message ) = runtime_pilot_gap( "gfac account lacks privilege to create the optional runtime advisory"
              . " pilot table; an account with CREATE on gfac can run it by hand:"
              . " mysql gfac < $runtime_table_sql", $advisory_on_after );
        report( $status, $message );
    } else {
        report( 'todo', "create gfac.runtime_prediction (runtime advisory pilot)" );
        if ( $apply ) {
            ## The file is documentation plus one statement: strip the '--'
            ## comment lines (which include the teardown DROP TABLE, meant to
            ## be run by hand later, never by this upgrade) and run what's left.
            $lines  = explode( "\n", (string) file_get_contents( $runtime_table_sql ) );
            $create = trim( implode( "\n", array_filter( $lines,
                function ( $line ) { return !preg_match( '/^\s*--/', $line ); } ) ) );

            $create_ok = $create !== '' ? mysqli_query( $gdb, $create ) : false;
            $errno     = 0;
            $error     = '';
            if ( $create !== '' && !$create_ok ) {
                $errno = mysqli_errno( $gdb );
                $error = mysqli_error( $gdb );
            }
            if ( $create_ok ) {
                $changes++;
            }

            list( $status, $message ) = runtime_prediction_create_outcome(
                $create, $create_ok, $errno, $error, $runtime_table_sql, $advisory_on_after );
            report( $status, $message );
        }
    }
}

## -- The retired job-count selector's tables. The dispatch worker replaced
## -- pick_cluster() and its reservations, so neither table is created any
## -- more. An existing gfac.metascheduler_decision is kept as history and the
## -- dispatch daemon purges it on $global_metascheduler_decision_retention_seconds;
## -- gfac.cluster_status_nudge holds no history and is reported as removable.
foreach ( [ 'metascheduler_decision', 'cluster_status_nudge' ] as $retired_table ) {
    $exists = mysqli_query( $gdb, "SHOW TABLES IN gfac LIKE '$retired_table'" ); // NOSONAR a fixed table name
    if ( !$exists || mysqli_num_rows( $exists ) === 0 ) {
        continue;
    }
    report( 'note', $retired_table === 'metascheduler_decision'
        ? "gfac.metascheduler_decision is kept as decision history from the retired selector; it is purged on its retention setting"
        : "gfac.cluster_status_nudge is no longer used by the dispatcher; it can be dropped" );
}

## ------------------------------------------------------------- 6. crontabs

step( "6. Crontabs" );

$old_crons = old_controller_crontabs( $cron_error );
if ( $cron_error !== '' ) {
    report( 'FAIL', "could not read the us3 crontab: " . reason( $cron_error ) );
}
foreach ( $old_crons as $where => $text ) {
    $label = $where === 'us3' ? 'us3 crontab' : $where;
    report( 'todo', "$label: remove leftover gridctl.php, gridctl_pro.php or gridctl_dev.php cron entries; these scripts are no longer used" );
    if ( !$apply || !confirm( "Update the $label?" ) ) {
        continue;
    }
    if ( $where === 'us3' ) {
        ## Keep the old crontab under a name that says what it is.
        $saved = backup_path( 'us3.crontab' );
        ## Same missing trailing newline: keep the backup loadable by "crontab -".
        if ( file_put_contents( $saved, rtrim( $text, "\n" ) . "\n" ) === false ) {
            error_exit( "could not save the current us3 crontab to $saved" );
        }
        echo "Original us3 crontab backed up in to $saved\n";
        $tmp = tempnam( sys_get_temp_dir(), 'us3cron' );
        if ( $tmp === false || file_put_contents( $tmp, fix_crontab( $text ) ) === false ) {
            error_exit( "could not stage the new us3 crontab" );
        }
        list( $o, $cwerr, $rc ) = capture( 'crontab -u us3 ' . escapeshellarg( $tmp ) );
        unlink( $tmp );
        if ( $rc === 0 ) {
            $changes++;
            list( $now_tab, $rb_err, $rb_rc ) = capture( 'crontab -l -u us3' );
            $lost = $rb_rc === 0 ? crontab_lines_lost( $text, $now_tab ) : [];
            if ( $rb_rc !== 0 ) {
                report( 'FAIL', "us3 crontab was written but could not be read back: " . reason( $rb_err ) );
            } elseif ( $lost ) {
                report( 'FAIL', "us3 crontab lost " . count( $lost ) . " unrelated line(s); the original is in"
                                . " $saved: " . reason( implode( ' | ', $lost ) ) );
            } else {
                report( 'done', "us3 crontab updated, its other entries intact" );
            }
        } else {
            report( 'FAIL', "us3 crontab was not updated (exit $rc): " . reason( $cwerr . ' ' . $o )
                            . "; the original is in $saved" );
        }
    } else {
        ## A crontab is not PHP, so this write must not be lint-checked.
        write_file( $where, fix_crontab( $text ), false );
        $lost = crontab_lines_lost( $text, (string) @file_get_contents( $where ) );
        report( $lost ? 'FAIL' : 'done',
                $lost ? "$where lost " . count( $lost ) . " unrelated line(s); the original is in "
                        . backup_path( $where ) . ": " . reason( implode( ' | ', $lost ) )
                      : "$where updated, its other entries intact (original in " . backup_path( $where ) . ")" );
    }
}
if ( !$old_crons ) {
    report( 'ok', "no gridctl.php, gridctl_pro.php or gridctl_dev.php cron entries remain" );
}

## Joins a backslash-continued directive ("Header set \\\nContent-Security-
## Policy ...") onto one line, so a single-line match can see both halves.
## \r?\n, not just \n: a file with CRLF line endings (which Apache accepts)
## left the \r stuck to the end of the first half otherwise, so the join
## never matched and a continued directive already installed was reported
## as a fresh one to install. Pure, so this is testable without a real file.
function csp_join_continued_directive( $contents ) {
    return preg_replace( '/\\\\\r?\n/', ' ', (string) $contents );
}

## Does this one Apache config line actually install a Content-Security-Policy
## header (as opposed to merely mentioning the phrase)? Pure, so the
## "add/append/merge/setifempty install one too, not just set" fix and the
## "unset/comment/mention do not" exclusions are each pinned down by a real
## test instead of only ever exercised against whatever happens to be on a
## test host's live Apache config.
function csp_header_line_installs_policy( $line ) {
    ## (always|onsuccess)?: Header's own optional condition keyword. ["']? before the
    ## header name: a quoted header name ('Header set "Content-Security-
    ## Policy" ...') wasn't recognised either. The caller joins a backslash-
    ## continued directive onto one line first, so that case needs no change
    ## here.
    ## A value of frame-ancestors alone only stops framing, so it is the web hardening's, not a policy.
    return preg_match(
        '/^\s*Header\s+(always\s+|onsuccess\s+)?(set|add|append|merge|setifempty)\s+["\']?Content-Security-Policy\b/i',
        $line
    ) && !preg_match( '/Content-Security-Policy["\']?\s+"\s*frame-ancestors\b[^;"]*;?\s*"\s*$/i', $line );
}

## Does this one Apache config FILE's contents (already joined across any
## backslash-continued lines, same as csp_header_line_installs_policy()'s
## caller does) already alias at least one of /common/css, /common/images
## or /common/js? Pure, so the detection is pinned down by a real test
## instead of only ever exercised against whatever a live test host's
## Apache config happens to contain. One match is enough: a host that
## templated its own vhost (us3lims-roles' config-lims-apache role) has
## all three, from the same template, in the same file.
function common_alias_conf_installs_alias( $contents ) {
    return (bool) preg_match( '#^\s*Alias\s+/common/(css|images|js)\b#mi', (string) $contents );
}

## Step 9's FAILs that concern single instances: none when every instance failed, which is the
## host's problem (a database server mismatch, a broken checkout), not one broken instance. Pure.
function instance_scoped_failures( $failed_instances, $instances, $loop_failures ) {
    return $failed_instances > 0 && $failed_instances < $instances ? (int) $loop_failures : 0;
}

## The account part of a cluster entry's login, as common's remote_exec reads it: none for a bare
## host, so no account takes the local path and every account's ssh setup is checked.
function entry_login_user( $login ) {
    $at = strpos( (string) $login, '@' );
    return $at !== false ? substr( (string) $login, 0, $at ) : '';
}

## What the /common alias step does, given the loaded files that have the alias: install ours when
## none does, remove ours once another file (us3lims-roles' https vhost) has it too, else keep.
function common_alias_action( array $files_with_alias, $own_conf ) {
    if ( !$files_with_alias ) {
        return 'install';
    }
    return in_array( $own_conf, $files_with_alias, true ) && count( $files_with_alias ) > 1 ? 'remove' : 'keep';
}

## ------------------------------------------------------------- 7. Content-Security-Policy

## The pages are written for util/csp's policy. It goes in Report-Only, which
## blocks nothing and logs each violation through /csp-report.php; enforcing it is
## a later, deliberate change once that log is quiet (util/csp/README.md).
step( "7. Apache: Content-Security-Policy (Report-Only) and the /common static-asset alias" );

$csp_policy = __DIR__ . '/util/csp/csp-report-only.conf';
if ( is_dir( '/etc/httpd/conf.d' ) ) {
    $apache = [ 'root' => '/etc/httpd', 'conf' => '/etc/httpd/conf.d/lims-csp.conf',
                'enable' => '', 'disable' => '', 'service' => 'httpd' ];
} elseif ( is_dir( '/etc/apache2/conf-available' ) ) {
    $apache = [ 'root' => '/etc/apache2', 'conf' => '/etc/apache2/conf-available/lims-csp.conf',
                'enable' => 'a2enconf -q lims-csp', 'disable' => 'a2disconf -q lims-csp', 'service' => 'apache2' ];
} else {
    $apache = null;
}

if ( $apache === null ) {
    report( 'FAIL', "no Apache configuration directory (/etc/httpd/conf.d or /etc/apache2/conf-available)" );
} elseif ( !is_file( $csp_policy ) ) {
    report( 'FAIL', "policy not found: $csp_policy (update dbutils first)" );
} else {
    ## Any existing policy, Report-Only or enforced (an Ansible install enforces), is left as is.
    ##
    ## Apache's own list of files it actually loads (httpd -t -D DUMP_INCLUDES /
    ## apache2ctl -t -D DUMP_INCLUDES), not a directory walk. A directory walk
    ## has to choose a root, and either choice is wrong: conf-enabled alone (the
    ## original fix here) misses a policy set directly in sites-enabled or
    ## apache2.conf on Debian; the whole root instead, to catch those, means
    ## recursing with -R (not -r: GNU grep's -r does not follow the symlinks
    ## conf-enabled holds, which is the bug -R alone was added to fix) --
    ## which on EL8 also follows conf.d's own logs/state symlinks straight into
    ## /var/log/httpd and /var/lib/httpd. A large log file merely mentioning the
    ## header (mod_security's audit log, a LogFormat with %{...}o) then gets
    ## read whole into PHP and silently kills the run (reproduced: a 300MB
    ## error_log, exit 255 on PHP 7.2). DUMP_INCLUDES is exactly the set Apache
    ## itself resolved and actually loads, on either distro, with none of that.
    $dump_cmd = $apache[ 'service' ] === 'apache2' ? 'apache2ctl' : 'httpd';
    ## No 2>&1: capture() already separates the streams, and merging them
    ## here buried a real "Syntax error on line..." after DUMP_INCLUDES'
    ## own (successful) stdout listing, which reason() then truncated to
    ## its first 200 characters -- showing the include list, not the error.
    list( $dump_out, $dump_err, $dump_rc ) = capture( "$dump_cmd -t -D DUMP_INCLUDES" );
    ## A non-zero exit here now FAILs outright rather than falling back to a
    ## directory walk. The walk used to run for this
    ## exact case too, on the theory that DUMP_INCLUDES might simply be
    ## unsupported -- but both target distros support it, so in practice
    ## this only ever means Apache's own config is already broken, which the
    ## walk then masked with a worse failure mode: recursing a whole config
    ## root with -R follows conf.d's own logs/state symlinks on EL8 straight
    ## into /var/log/httpd, and a large log file merely mentioning the
    ## header (mod_security's audit log, a LogFormat with %{...}o) silently
    ## kills the run reading it whole into PHP (reproduced: a 300MB
    ## error_log, exit 255 on PHP 7.2) -- while also reporting the wrong
    ## cause (the stale DUMP_INCLUDES file listing, not Apache's real error)
    ## and, on the same broken config, mod_headers reads as not loaded too,
    ## so the run rolls back claiming "Apache rejected the policy" when
    ## Apache was never configured correctly to begin with.
    if ( $dump_rc !== 0 ) {
        report( 'FAIL', "$dump_cmd -t -D DUMP_INCLUDES failed; fix Apache's configuration first: "
                       . reason( $dump_err !== '' ? $dump_err : $dump_out ) );
    } else {
        $csp_files = [];
        foreach ( explode( "\n", $dump_out ) as $line ) {
            if ( preg_match( '#^\s*\(\S+\)\s+(/\S+)#', $line, $m ) ) {
                $csp_files[] = $m[ 1 ];
            }
        }
        ## Only a line that isn't a comment and actually sends the header, not
        ## merely names it: grep alone also matched a site note, a commented-out
        ## directive, or "Header unset Content-Security-Policy" (which removes the
        ## header rather than setting one, so it is not a policy to leave alone).
        $csp_found = [];
        foreach ( $csp_files as $file ) {
            $joined = csp_join_continued_directive( @file_get_contents( $file ) );
            foreach ( explode( "\n", $joined ) as $line ) {
                if ( csp_header_line_installs_policy( $line ) ) {
                    $csp_found[] = $file;
                    break;
                }
            }
        }
        if ( $csp_found ) {
            report( 'ok', "a Content-Security-Policy is already configured (" . implode( ', ', $csp_found ) . "); left as is" );
        } else {
            report( 'todo', "install the Report-Only policy for $wwwpath as {$apache['conf']}" );
            if ( $apply && confirm( "Install the Report-Only Content-Security-Policy and reload {$apache['service']}?" ) ) {
                write_file( $apache[ 'conf' ], "## Installed by uslims_upgrade.php from util/csp/csp-report-only.conf.\n"
                            . "<Directory \"$wwwpath\">\n" . file_get_contents( $csp_policy ) . "\n</Directory>\n", false );
                if ( $apache[ 'enable' ] !== '' ) {
                    capture( $apache[ 'enable' ] );
                }
                list( $t_out, $t_err, $t_rc ) = capture( 'apachectl configtest' );
                if ( $t_rc !== 0 ) {
                    if ( $apache[ 'disable' ] !== '' ) {
                        capture( $apache[ 'disable' ] );
                    }
                    @unlink( $apache[ 'conf' ] );
                    report( 'FAIL', "Apache rejected the policy, so it was removed: " . reason( $t_err !== '' ? $t_err : $t_out ) );
                } else {
                    ## THE BUG this answers:
                    ## 'systemctl reload' only ever works on an already-
                    ## running unit -- on a stopped httpd (a fresh host
                    ## before its first start, or one deliberately down for
                    ## other maintenance) it fails every time, regardless of
                    ## whether the config itself is fine, and this used to
                    ## report that as a FAIL even though apachectl configtest
                    ## just above already confirmed the installed policy is
                    ## valid and needs nothing further once httpd does start.
                    list( , , $active_rc ) = capture( 'systemctl is-active ' . $apache[ 'service' ] );
                    if ( $active_rc !== 0 ) {
                        report( 'ok', "Report-Only policy installed; {$apache['service']} is not"
                                . " running, so it will take effect the next time it starts" );
                    } else {
                        list( $r_out, $r_err, $r_rc ) = capture( 'systemctl reload ' . $apache[ 'service' ] );
                        report( $r_rc === 0 ? 'done' : 'FAIL', "Report-Only policy installed"
                                . ( $r_rc === 0 ? "; {$apache['service']} reloaded" : "; reload {$apache['service']} by hand: " . reason( $r_err ) ) );
                    }
                }
            }
        }
        list( $mods ) = capture( 'apachectl -M' );
        if ( strpos( $mods, 'headers_module' ) === false ) {
            report( 'note', "mod_headers is not loaded, so Apache sends no CSP header; enable it" );
        }
    }
}

## THE BUG this answers. A hand upgrade
## (the procedure above) pulls dbinst's code but never touches Apache's
## own config -- only us3lims-roles' config-lims-apache role templates the
## /common/{css,images,js} Alias newinst/webinfo's shared static assets
## need. A host whose vhost predates that role, or that this script
## upgrades without the roles ever having run on it, has no such Alias at
## all: every page's CSS/images/JS 404. Installed the same idempotent,
## conf.d-snippet way step 7's CSP policy already is just above -- a
## separate file Apache includes automatically, so this never has to parse
## or rewrite whatever the host's actual vhost file looks like. $apache
## (which conf.d/conf-available directory exists) was already resolved
## above; this runs whether or not the CSP install itself needed anything
## done, including when $apache was null (no Apache config directory at
## all) or the CSP policy file was missing, each handled the same way the
## CSP block does.
if ( $apache === null ) {
    report( 'FAIL', "no Apache configuration directory (/etc/httpd/conf.d or /etc/apache2/conf-available)" );
} else {
    $common_alias_conf = dirname( $apache[ 'conf' ] ) . '/lims-common-alias.conf';
    $alias_dump_cmd     = $apache[ 'service' ] === 'apache2' ? 'apache2ctl' : 'httpd';
    list( $alias_dump_out, $alias_dump_err, $alias_dump_rc ) = capture( "$alias_dump_cmd -t -D DUMP_INCLUDES" );

    if ( $alias_dump_rc !== 0 ) {
        report( 'FAIL', "$alias_dump_cmd -t -D DUMP_INCLUDES failed; fix Apache's configuration first: "
                       . reason( $alias_dump_err !== '' ? $alias_dump_err : $alias_dump_out ) );
    } else {
        $alias_files = [];
        foreach ( explode( "\n", $alias_dump_out ) as $line ) {
            if ( preg_match( '#^\s*\(\S+\)\s+(/\S+)#', $line, $m )
                 && common_alias_conf_installs_alias( csp_join_continued_directive( @file_get_contents( $m[ 1 ] ) ) ) ) {
                $alias_files[] = $m[ 1 ];
            }
        }
        $alias_action = common_alias_action( array_values( array_unique( $alias_files ) ), $common_alias_conf );
        $alias_other  = array_values( array_diff( $alias_files, [ $common_alias_conf ] ) );
        if ( $alias_action === 'keep' ) {
            report( 'ok', "a /common static-asset alias is already configured (" . implode( ', ', $alias_files ) . "); left as is" );
        } elseif ( $alias_action === 'remove' ) {
            report( 'todo', "remove $common_alias_conf; " . implode( ', ', $alias_other ) . " already has the /common alias" );
            if ( $apply && confirm( "Remove $common_alias_conf and reload {$apache['service']}?" ) ) {
                ensure_backup_dir();
                backup_file( $common_alias_conf );
                if ( $apache[ 'disable' ] !== '' ) {
                    capture( str_replace( 'lims-csp', 'lims-common-alias', $apache[ 'disable' ] ) );
                }
                @unlink( $common_alias_conf );
                $changes++;
                list( , , $active_rc ) = capture( 'systemctl is-active ' . $apache[ 'service' ] );
                if ( $active_rc !== 0 ) {
                    report( 'done', "$common_alias_conf removed (original in " . backup_path( $common_alias_conf ) . ")" );
                } else {
                    list( $r_out, $r_err, $r_rc ) = capture( 'systemctl reload ' . $apache[ 'service' ] );
                    report( $r_rc === 0 ? 'done' : 'FAIL', "$common_alias_conf removed"
                            . ( $r_rc === 0 ? "; {$apache['service']} reloaded" : "; reload {$apache['service']} by hand: " . reason( $r_err ) ) );
                }
            }
        } else {
            $common_dir_path = rtrim( common_dir_default( $wwwpath ), '/' );
            report( 'todo', "install the /common/{css,images,js} alias for $common_dir_path as $common_alias_conf" );
            if ( $apply && confirm( "Install the /common/{css,images,js} alias and reload {$apache['service']}?" ) ) {
                $conf = "## Installed by uslims_upgrade.php: serves newinst/webinfo's shared\n"
                      . "## css/images/js the same way us3lims-roles' config-lims-apache role does.\n";
                foreach ( [ 'css', 'images', 'js' ] as $subdir ) {
                    $conf .= "Alias /common/$subdir \"$common_dir_path/$subdir\"\n"
                           . "<Directory \"$common_dir_path/$subdir\">\n"
                           . "  Options +FollowSymLinks\n  AllowOverride None\n  Require all granted\n</Directory>\n";
                }
                write_file( $common_alias_conf, $conf, false );
                if ( $apache[ 'enable' ] !== '' ) {
                    capture( str_replace( 'lims-csp', 'lims-common-alias', $apache[ 'enable' ] ) );
                }
                list( $t_out, $t_err, $t_rc ) = capture( 'apachectl configtest' );
                if ( $t_rc !== 0 ) {
                    if ( $apache[ 'disable' ] !== '' ) {
                        capture( str_replace( 'lims-csp', 'lims-common-alias', $apache[ 'disable' ] ) );
                    }
                    @unlink( $common_alias_conf );
                    report( 'FAIL', "Apache rejected the alias, so it was removed: " . reason( $t_err !== '' ? $t_err : $t_out ) );
                } else {
                    list( , , $active_rc ) = capture( 'systemctl is-active ' . $apache[ 'service' ] );
                    if ( $active_rc !== 0 ) {
                        report( 'ok', "/common alias installed; {$apache['service']} is not"
                                . " running, so it will take effect the next time it starts" );
                    } else {
                        list( $r_out, $r_err, $r_rc ) = capture( 'systemctl reload ' . $apache[ 'service' ] );
                        report( $r_rc === 0 ? 'done' : 'FAIL', "/common alias installed"
                                . ( $r_rc === 0 ? "; {$apache['service']} reloaded" : "; reload {$apache['service']} by hand: " . reason( $r_err ) ) );
                    }
                }
            }
        }
    }
}

## ------------------------------------------------------------- 8. verify

step( "8. Verify" );

## These checks describe the upgraded host. A dry run with nothing to change is that host, so
## it runs them all; with changes pending it runs those no change here affects, so --check
## reports what --apply would fail on.
$verify_all = verify_scope( $apply, $pending ) === 'all';
if ( !$verify_all ) {
    report( 'note', "the configuration checks run once the changes above are made (--apply)" );
}
if ( $verify_all ) {
    $new_listen = config_vars( $listen_config, $why );
    $version    = $new_listen[ 'listen_config_version' ] ?? 0;
    if ( !lint_ok( $listen_config, $lint_why ) ) {
        report( 'FAIL', "listen-config.php does not parse: " . reason( $lint_why ) );
    } elseif ( $new_listen === null ) {
        report( 'FAIL', "listen-config.php parses but could not be read: " . reason( $why ) );
    } else {
        report( $version >= 2 ? 'ok' : 'FAIL', "listen-config.php parses and is version 2"
                . ( $version >= 2 ? '' : " (it is version $version)" ) );
    }

    report( lint_ok( $global_config, $gc_why ) ? 'ok' : 'FAIL',
            "global_config.php parses" . ( isset( $gc_why ) && $gc_why !== '' ? ': ' . reason( $gc_why ) : '' ) );

    $probe = '$us3bin = ' . var_export( $us3bin, true ) . '; require ' . var_export( "$gridctl_dir/gridctl_bootstrap.php", true )
           . '; echo function_exists( "write_log" ) ? "ok" : "missing";';
    run_as( 'us3', escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $probe ), $probe_out, $probe_err );
    report( $probe_out === 'ok' ? 'ok' : 'FAIL', "gridctl loads its configuration as us3"
            . ( $probe_out === 'ok' ? '' : ": " . reason( $probe_err !== '' ? $probe_err : $probe_out ) ) );

    ## Nothing should still reach the old controllers after step 6.
    $left = array_keys( old_controller_crontabs() );
    report( $left ? 'FAIL' : 'ok', "no gridctl.php, gridctl_pro.php or gridctl_dev.php cron entries remain"
            . ( $left ? ': ' . implode( ', ', $left ) : '' ) );

}

    ## The gridctl probe above covers us3 reading listen-config.php; the web
    ## tier reading global_config.php is the path nothing else exercises.
    $rc = run_as( $web_user, 'test -r ' . escapeshellarg( $global_config ), $g_out, $g_err );
    $gc_stat = @stat( $global_config );
    report( $rc === 0 ? 'ok' : 'FAIL', "$web_user can read global_config.php"
            . ( $rc === 0 ? '' : ( $gc_stat ? ' (' . owner_of( $gc_stat ) . ')' : '' )
                                . ' ' . reason( $g_err !== '' ? $g_err : $g_out ) ) );

    ## No step changes these, so --check runs them with other changes pending too. A breaker
    ## directory a later step creates is judged by whether its parent can be reached.
    $breaker_probe = ( !$apply && !is_dir( $breaker_dir ) ) ? 'test -x ' . escapeshellarg( dirname( $breaker_dir ) )
                                                         : 'test -w ' . escapeshellarg( $breaker_dir );
    $rc = run_as( $web_user, $breaker_probe, $w_out, $w_err );
    if ( $rc !== 0 ) {
        ## test -w prints nothing on failure, so $w_err/$w_out are usually empty
        ## and the real cause is left unsaid. A failed stat means $web_user cannot
        ## even see the directory, which is an ancestor not being traversable
        ## (missing execute permission on it), not $breaker_dir's own mode.
        $stat_rc = run_as( $web_user, 'stat ' . escapeshellarg( is_dir( $breaker_dir ) ? $breaker_dir : dirname( $breaker_dir ) ),
                           $stat_out, $stat_err );
        $why     = $stat_rc !== 0
                 ? "an ancestor directory of $breaker_dir is not traversable for $web_user"
                   . " (missing execute permission), not just $breaker_dir itself"
                 : ( $w_err !== '' ? $w_err : $w_out );
        report( 'FAIL', "$web_user can write the breaker directory " . reason( $why ) );
    } else {
        report( 'ok', "$web_user can write the breaker directory" );
    }

    ## Where the web account is not us3, submit_slurm.php launches the jobmonitor
    ## through 'sudo -u us3 /usr/bin/php', so the submission succeeds and the job
    ## then goes unmonitored if no sudoers rule allows it.
    if ( $web_user !== 'us3' ) {
        $monitor = "$us3_home/lims/bin/jobmonitor/jobmonitor.php";
        ## -l asks whether the command is permitted without running it: starting a
        ## real monitor here would be a side effect, and a NOPASSWD rule is matched
        ## against the command, so a cheaper stand-in would not prove anything.
        $rc = run_as( $web_user, 'sudo -n -l -u us3 /usr/bin/php ' . escapeshellarg( $monitor ),
                      $s_out, $s_err );
        if ( $rc === 0 ) {
            report( 'ok', "$web_user may launch the jobmonitor as us3" );
        } else {
            report( 'FAIL', "$web_user is not permitted 'sudo -u us3 /usr/bin/php $monitor', so submissions"
                            . " would succeed and then go unmonitored; add a NOPASSWD sudoers rule for"
                            . " that command. " . reason( $s_err !== '' ? $s_err : $s_out ) );
        }
    }

    ## The sizing gate refuses a submission outright, so a cluster can pass every
    ## check above and still take no jobs. These are that gate's own conditions
    ## (web/common/class/jobsubmit.php resource_plan()), applied per active cluster
    ## and read back from the written config rather than from what step 3 proposed.
    ## A
    ## metascheduler pool entry (the same "clusters"-list shape step 3
    ## above already carves out of $active via is_metascheduler_pool_entry()
    ## -- identical to gridctl's own dispatch_is_pool_entry())
    ## lives in $cluster_details the same as every real cluster, but is
    ## never itself a schedulable target: it has no ppn and no
    ## cluster_config.php probe of its own, because the dispatch worker resolves
    ## it to a separate, ordinary active entry that already has both. Both
    ## checks below used to treat the pool entry as if it were that real
    ## cluster and fail it on both counts, so --apply exited rc 1 on any
    ## host with a pool while --check (which does not run this block)
    ## passed -- failing the roles playbook on every pool-enabled
    ## host, every run.
    $final = config_vars( $global_config, $f_why );
    if ( $final === null ) {
        report( 'FAIL', "cannot re-read global_config.php to check the sizing gate: "
                        . reason( $f_why ) );
    } else {
        $final_clusters = is_array( $final[ 'cluster_details' ] ?? null )
                        ? $final[ 'cluster_details' ] : [];
        ## A dry run with changes pending reads the file before step 3 changes it: judge each
        ## cluster by whether it stays active.
        if ( !$verify_all ) {
            $final_clusters = dry_run_cluster_activity( $final_clusters, $active );
        }
        ## The sizing gate reads values step 3 may still change.
        $sizing  = $verify_all ? sizing_gate_refusals( $final_clusters ) : [ 'refused' => [], 'checked' => 0 ];
        $refused = $sizing[ 'refused' ];
        $checked = $sizing[ 'checked' ];
        ## An active cluster with no active probe writes no cluster_status row, and the
        ## web tier treats a cluster with no row as down. So the two files have to
        ## agree, or submission is enabled on a cluster nobody can select. This is the
        ## state an operator lands in after activating a converted national HPC entry
        ## in global_config.php alone.
        $cc_file = "$us3bin/cluster_config.php";
        $cc_vars = is_file( $cc_file ) ? config_vars( $cc_file, $cc_read_why ) : null;
        if ( $cc_vars === null ) {
            report( 'note', is_file( $cc_file )
                            ? "could not read $cc_file (" . reason( $cc_read_why )
                              . "), so the probes could not be checked against the active clusters"
                            : "no $cc_file, so no cluster has a status probe" );
        } else {
            $probes   = is_array( $cc_vars[ 'cluster_configuration' ] ?? null )
                      ? $cc_vars[ 'cluster_configuration' ] : [];
            $unprobed = unprobed_active_clusters( $final_clusters, $probes );
            if ( $unprobed ) {
                report( 'FAIL', "active cluster(s) the web tier will grey out, because nothing"
                                . " writes their cluster_status row: " . implode( '; ', $unprobed ) );
            } else {
                report( 'ok', "every active cluster has an active status probe" );
            }
        }

        ## sbatch_directives the submission code refuses, checked with its own rule (common's jobsubmit).
        $jobsubmit_file = rtrim( common_dir_default( $wwwpath ), '/' ) . '/class/jobsubmit.php';
        if ( is_file( $jobsubmit_file ) ) {
            require_once $jobsubmit_file;
        }
        if ( method_exists( 'jobsubmit', 'site_directive_error' ) ) {
            $refused = array_merge( $refused, site_directive_refusals( $final_clusters ) );
        }

        if ( $refused ) {
            report( 'FAIL', "cluster(s) would refuse every job: " . implode( '; ', $refused ) );
        } elseif ( $checked === 0 && $verify_all ) {
            report( 'note', "no active cluster to check against the submission sizing gate" );
        } elseif ( !$verify_all ) {
            report( 'ok', "no active cluster's sbatch_directives are refused" );
        } else {
            report( 'ok', "all $checked active cluster(s) pass the submission sizing gate" );
        }
    }

step( "9. Per-instance catch-up (\$common_dir, people_audit UTC migration, dispatch tables)" );

## Unlike dbupgrade/stage2_import_dbinsts.php (which imports a 4.2.0
## dbinstance wholesale onto a new host), this upgrade runs against the
## dbinstance(s) already serving pages on THIS host -- so this reuses the
## same migrate_people_audit_created_at_to_utc() (utility.php), idempotent
## via a marker table inside each dbinstance, safe to run here whether or
## not stage1/stage2 already ran against it.
##
## Reuse the inventory checked before step 0, including resolved overlay paths and
## separate webinfo/newinst configs. Database-wide credentials established membership;
## each tenant's existing config supplies the credentials for its own migrations.
$instance_configs = $inventory[ 'configs' ];
$instance_paths = $inventory[ 'paths' ];
$newus3_configs = $inventory[ 'host_configs' ];

run_host_migrations( null, $required_version, $apply,
                      [ 'wwwpath' => $wwwpath, 'newus3_configs' => $newus3_configs ],
                      [ 'webinfo_newinst_common_dir_backfill' ] );

## The dbinst base and instances/ newinst needs, made as the roles make them when missing.
run_host_migrations( null, $required_version, $apply,
                      [ 'wwwpath' => $wwwpath, 'us3_home' => $us3_home, 'instance_dirs' => $inventory[ 'dirs' ],
                        'instance_configs' => $instance_configs, 'instance_paths' => $instance_paths,
                        'newus3_configs' => $newus3_configs, 'owner' => 'us3', 'web_group' => $web_group,
                        'db_config' => __DIR__ . '/db_config.php' ],
                      [ 'dbinst_base_install' ] );
run_host_migrations( null, $required_version, $apply, [ 'wwwpath' => $wwwpath, 'instance_dirs' => $inventory[ 'dirs' ], 'db_config' => __DIR__ . '/db_config.php' ],
                      [ 'dbinst_branch' ] );

## dbinst_base_common_dir_backfill: the
## shared base+overlay base file, fixed once per host -- see the sibling
## instance migration above, which defers to this one for a base+overlay
## instance instead of trying (and failing) to patch its own overlay.
run_host_migrations( null, $required_version, $apply,
                      [ 'wwwpath' => $wwwpath, 'us3_home' => $us3_home ],
                      [ 'dbinst_base_common_dir_backfill' ] );

## us3_sql's checkout: the dispatch tables' definitions.
$sql_dir = "$us3_home/lims/database/sql";
run_host_migrations( $gdb, $required_version, $apply, [ 'wwwpath' => $wwwpath, 'sql_dir' => $sql_dir ],
                     [ 'dispatch_gfac_tables', 'gfac_analysis_request_id' ] );
$dispatch_gfac_server = function_exists( 'dispatch_server_identity' ) ? dispatch_server_identity( $gdb ) : '';

if ( !$instance_configs ) {
    report( 'note', "no tenant databases on the inventory server; nothing to migrate" );
} else {
    ## The release's instance SQL is checked once: missing, it is the host's failure, not each instance's.
    $sql_missing = [];
    foreach ( [ 'us3.sql', 'us3_dispatch.sql', 'us3_procedures.sql' ] as $instance_sql ) {
        if ( !is_readable( "$sql_dir/$instance_sql" ) ) {
            report( 'FAIL', "$sql_dir/$instance_sql cannot be read; update the us3_sql checkout first" );
            $sql_missing[] = $instance_sql;
        }
    }
    $failures_before_instances = $failures;
    $failed_instances = [];
    $instance_mark    = null;
    foreach ( $instance_configs as $label => $cfg ) {
        if ( $instance_mark !== null && $failures > $instance_mark[ 1 ] ) {
            $failed_instances[] = $instance_mark[ 0 ];
        }
        $instance_mark = [ $label, $failures ];
        $context = [
            'label'         => $label,
            'cfg'           => $cfg,
            'instance_path' => $instance_paths[ $label ] ?? null,
            'wwwpath'       => $wwwpath,
            'gfac_server'   => $dispatch_gfac_server,
            'sql_dir'       => $sql_dir,
            ## Reported once above, not again for each instance.
            'sql_missing'   => $sql_missing,
        ];

        ## common_dir_backfill (migrations/4.3.0_common_dir_backfill.php)
        ## needs no live connection -- it only reads $cfg, already parsed
        ## in the inventory above -- and must run even
        ## when this instance's own connection, checked next, fails: a
        ## misconfigured dbname should not also block the config fix.
        run_instance_migrations( null, null, $required_version, $apply, $context,
                                  [ 'common_dir_backfill' ] );

        ## people_audit_utc (migrations/4.3.0_people_audit_utc.php) needs
        ## its own connection to this one instance's database, same as the
        ## inline code it replaces always opened here. Checked here, not
        ## left to migrate_people_audit_created_at_to_utc()'s own
        ## sql_identifier_or_die(): that one exits the whole script, which
        ## would skip every later instance in this loop over one malformed
        ## name -- after steps 1-8 have already applied. report()+continue
        ## instead, same as every other per-instance failure in this loop.
        if ( !is_sql_identifier( $cfg[ 'dbname' ] ) ) {
            report( 'FAIL', "$label: '{$cfg['dbname']}' is not a usable database name, so its people_audit conversion,"
                          . " dispatch tables and procedures are skipped. "
                          . "This release can't run an instance with this name, and has no way to rename it: "
                          . refused_instance_retire_steps( $cfg[ 'dbname' ], $inventory[ 'dirs' ][ $label ] ) . ". Then rerun" );
            continue;
        }

        $conn = @mysqli_connect( $cfg[ 'dbhost' ], $cfg[ 'dbusername' ], $cfg[ 'dbpasswd' ], $cfg[ 'dbname' ] );
        if ( !$conn ) {
            report( 'FAIL', "$label: could not connect to {$cfg['dbname']}@{$cfg['dbhost']} as"
                  . " {$cfg['dbusername']}: " . reason( mysqli_connect_error() ) );
            continue;
        }

        run_instance_migrations( $conn, $cfg[ 'dbname' ], $required_version, $apply, $context,
                                  [ 'people_audit_utc' ] );
        run_instance_migrations( $conn, $cfg[ 'dbname' ], $required_version, $apply, $context,
                                  [ 'dispatch_instance_tables' ] );
        ## Procedures are loaded only onto the release's schema.
        $schema_mark = $failures;
        run_instance_migrations( $conn, $cfg[ 'dbname' ], $required_version, $apply, $context,
                                  [ 'instance_schema' ] );
        if ( $failures === $schema_mark && !in_array( 'us3.sql', $sql_missing, true ) ) {
            run_instance_migrations( $conn, $cfg[ 'dbname' ], $required_version, $apply, $context,
                                      [ 'instance_procedures' ] );
        }

        mysqli_close( $conn );
    }
    if ( $instance_mark !== null && $failures > $instance_mark[ 1 ] ) {
        $failed_instances[] = $instance_mark[ 0 ];
    }
    ## Every instance failing is a host problem (a server mismatch, a broken checkout), not one broken instance.
    $instance_failures = instance_scoped_failures( count( $failed_instances ), count( $instance_configs ),
                                                   $failures - $failures_before_instances );
}

## ------------------------------------------------------------- 10. installation check

## dbinst's own checker, read-only: an unedited shipped placeholder (CHANGE-ME), a legacy config the
## template left unfilled, a missing overlay. Reported as notes: they need the operator, not this script.
step( "10. Installation check (dbinst tools/check_installation.php)" );
$installation_checker = '';
foreach ( $inventory[ 'dirs' ] as $instance_dir ) {
    $candidate = "$instance_dir/tools/check_installation.php";
    if ( is_file( $candidate ) && strpos( $candidate, '/uslims3_newlims/' ) === false && strpos( $candidate, '/uslims3_data/' ) === false ) {
        $installation_checker = $candidate;
        break;
    }
}
if ( $installation_checker === '' ) {
    report( 'note', "no instance checkout under $wwwpath/uslims3 has tools/check_installation.php" );
} else {
    list( $check_out, $check_err, ) = capture( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $installation_checker )
                                              . ' --quiet --dbinst-root=' . escapeshellarg( "$wwwpath/uslims3" ) );
    $installation_failures = installation_check_failures( $check_out );
    foreach ( $installation_failures as $failure ) {
        report( 'note', "installation check: $failure" );
    }
    if ( !$installation_failures ) {
        report( 'ok', "dbinst's installation check reports no failure" );
    }
}

echo "\n";
echoline( '=' );
if ( !$apply ) {
    echo "Dry run: nothing was changed. "
       . ( $pending ? "$pending change(s) would be made; rerun with --apply.\n" : "Nothing to change.\n" );
    if ( $by_hand ) {
        echo "$by_hand value(s) marked [hand] above are for you to set; --apply leaves them as they are.\n";
    }
} else {
    echo "$changes change(s) made.\n";
}
if ( $failures ) {
    echo "$failures check(s) FAILED.\n";
} elseif ( $apply && ( $needs_input || $declined ) ) {
    echo "All checks passed, but ";
    if ( $needs_input ) {
        echo "$needs_input setting(s) still need a value; see the [input] lines above"
           . " and rerun with the option each one names.\n";
    }
    if ( $declined ) {
        echo ( $needs_input ? "Also, " : '' ) . "$declined change(s) were declined and so were not"
           . " made; see the confirmations above and rerun to decide them again.\n";
    }
} else {
    echo "All checks passed.\n";
}
if ( $apply && $changes ) {
    global $util_backup_dir;
    if ( isset( $util_backup_dir ) && strlen( $util_backup_dir ) ) {
        echo "\nOriginals of every file changed or appended to, and created.txt listing the files"
           . " created: $util_backup_dir\n"
           . "See \"Undoing it\" in --help before rolling any of it back.\n";
    }
}
## Gated on nothing outstanding (no FAIL, no [input], no decline), not on
## $changes: a clean rerun after fixing a prior FAIL by hand often makes no
## further change this time, and never printed these instructions even
## though the host was then actually ready to finish. Still never gated on
## $changes alone either way: printing "start the services" with a check
## still failing told the operator to bring the host back up as though the
## run had finished cleanly.
if ( $apply && !$failures && !$needs_input && !$declined ) {
    ## The preflight required an idle host, so this is a start, not a restart, and
    ## it runs as us3: started as root the services would leave root-owned state.
    echo "\nFinish the upgrade in this order:\n"
       . "  1. re-enable the LIMS cron entries that were commented out for the upgrade,\n"
       . "     except any leftover gridctl.php, gridctl_pro.php or gridctl_dev.php entries\n"
       . "     removed by step 6. Those scripts are no longer used; per-job monitors already\n"
       . "     handle jobs. If the host has no dispatch heartbeat check yet (us3lims-roles\n"
       . "     adds it), add it to /etc/crontab:\n"
       . "     */5 * * * * us3 /usr/bin/php $us3bin/dispatch_heartbeat_check.php >/dev/null 2>&1\n"
       . "  2. start the services as us3:   sudo -u us3 bash -c 'cd $us3bin && php services.php start'\n"
       . "  3. refresh the cluster health table once, so no cluster shows as stale:\n"
       . "     sudo -u us3 php $gridctl_dir/cluster_status.php\n"
       . "  4. verify that only the LIMS cron entries active before the upgrade were restored,\n"
       . "     plus the dispatch heartbeat above; do not restore entries removed by step 6.\n"
       . "     This prints nothing when none of the retired scripts is back:\n"
       . "     crontab -l -u us3 2>/dev/null | grep -E 'gridctl(_pro|_dev)?\\.php' ; grep -rE 'gridctl(_pro|_dev)?\\.php' /etc/crontab /etc/cron.d 2>/dev/null\n";
}
## See upgrade_exit_code(). The summary line is for callers that read --check's outcome.
echo "SUMMARY failures=$failures pending=$pending input=$needs_input changes=$changes instance_failures=$instance_failures by_hand=$by_hand\n";
$apply_exit_code = upgrade_exit_code( $apply, $failures, $needs_input, $declined );
if ( $apply ) {
    echo "Report of this run: $apply_log_path\n";
}
exit( $apply_exit_code );
