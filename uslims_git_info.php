<?php

require "utility.php";

# user defines

$us3home         = exec( "ls -d ~us3" );
$wwwpath         = "/srv/www/htdocs";
$usguipath       = "/opt/ultrascan3";
$rev_cache       = ".git_info_rev_cache";
$us3ini          = "$us3home/lims/.us3lims.ini";
$db_user         = "us3php";
$slurmconf       = "/etc/slurm/slurm.conf"; 
$coresparallel   = get_slurm_cores( 4, $slurmconf );

$reposearchpaths =
    [
     "$us3home/lims/bin"
     ,"$us3home/lims/database"
     ,"$us3home/us3-nodb"
     ,$usguipath
     ,$wwwpath
    ];

## regexp list of directory names to ignore
## the Airavata bridge is no longer installed; skip copies left on older deployments
$ignore_repos = [ '/undrop-for-innodb/', '/ultrascan-airavata-bridge/' ];
## additional site-specific ignores can be added via $ignore_repos_add in db_config.php

# user defines continued
$known_repos =
    [
     "$us3home/lims/database/sql" => [
         "use"      => "lims"
         ,"summary" => true
         ,"own"     => "us3:us3"
         ,"git"     => [
             "url" => "https://github.com/ehb54/us3_sql.git"
             ,"branch" => "master"
         ]
     ]
     ,"$us3home/lims/database/utils" => [
         "use" => "util"
         ,"own" => "us3:us3"
         ,"git" => [
             "url" => "https://github.com/ehb54/us3lims_dbutils.git"
             ,"branch" => "main"
         ]
     ]
     ,"$us3home/lims/bin" => [
         "use" => "lims"
         ,"own" => "us3:us3"
         ,"git" => [
             "url" => "https://github.com/ehb54/us3lims_gridctl.git"
             ,"branch" => "master"
         ]
     ]
     ,"$us3home/us3-nodb" => [
         "use"        => "mpi"
         ,"summary"   => true
         ,"own"       => "us3:us3"
         ,"buildable" => true
         ,"build_cmd" => "module swap ultrascan/mpi-build && ./make-uma build && ./make-uma install"
         ,"git" => [
             "url" => "https://github.com/ehb54/ultrascan3.git"
             ,"branch" => "master"
         ]
     ]
     ,"$wwwpath/common" => [
         "use" => "lims"
         ,"own" => "us3:apache"
         ,"git" => [
             "url" => "https://github.com/ehb54/us3lims_common.git"
             ,"branch" => "master"
         ]
     ]
     ,"$wwwpath/uslims3" => [
         "use" => "lims"
         ,"own" => "us3:apache"
         ,"git" => [
             "url" => "https://github.com/ehb54/us3lims_webinfo.git"
             ,"branch" => "master"
         ]
     ]
     ,"$wwwpath/uslims3/uslims3_newlims" => [
         "use" => "lims"
         ,"own" => "us3:apache"
         ,"git" => [
             "url" => "https://github.com/ehb54/us3lims_newinst.git"
             ,"branch" => "master"
         ]
     ]
     ,"$usguipath" => [
         "use"        => "gui"
         ,"summary"   => true
         ,"own"       => "usadmin:usadmin"
         ,"buildable" => true
         ,"build_cmd" => "module swap ultrascan/gui-build && ./makeall.sh -j__coresparallel__ && ./makesomo.sh -j__coresparallel__"
         ,"git" => [
             "url" => "https://github.com/ehb54/ultrascan3.git"
             ,"branch" => "master"
         ]
     ]
    ];

# end user defines

# developer defines

$logging_level = 2;

# end of developer defines

$self = __FILE__;
$cwd  = getcwd();

    
$known_uses = [];
foreach ( $known_repos as $v ) {
    $known_uses[ $v['use'] ] = 1;
}
$known_use_list = implode( ", ", array_keys( $known_uses ));

$notes = <<<__EOD
usage: $self {options} {db_config_file}

list all git repo info
must be run with root privileges

Options

--help                : print this information and exit
    
--clear-rev-cache     : clears the revision cache to get latest revisions
--diff-report         : shows git diff details for local changes
--quiet               : suppress some info messages
--skip-unknown        : suppress reporting of discovered Use:unknown repos
--update-branch       : update branch to default branch (when changing to a new branch might require --update-pull first)
--update-pull use     : update repos by use, currently $known_use_list or all
                        Before a tenant pull, verify people_audit.created_at_utc with the instance account.
                        For older installations run php migrate_people_audit_utc.php --apply first.
--update-pull-build   : recompile buildible repos. requires --update-pull also be specified
--cores #             : use core count instead of discoverd count for --update-pull-build if supported

--summary             : summary report for spreadsheet inclusion
--summary-keep-ref-db : keep scheam reference db when running summary report

--no-db               : do not use database even if found. primarily for testing

--checkout-in-place dir
                      : make dir, an untracked copy of one of the checkouts above (a webinfo copied into
                        place years ago, with no .git), a checkout of its repository's branch in
                        db_config.php's \$repo_branches, where it stands. A dry run unless --apply: it
                        fetches the branch into a temporary clone and lists the files the branch tracks
                        that differ from it or are missing. It refuses, changing nothing, while a path in
                        dir stands where the branch needs the other kind (a directory where it has a file,
                        a file where it has a directory): git would remove it with what is under it. With
                        --apply, it saves those that differ and config.php to
                        ~us3/lims/etc/uslims_git_info-backup-<time>-pid<pid>/, gives dir the clone's .git
                        and the branch's files, and gives what it wrote (.git, the files it replaced or
                        added, the directories it made) to dir's owner. Every other file stays as it is,
                        untracked, with its own owner and mode: config.php, and the instance directories
                        under webinfo, each its own checkout. An instance directory is known from the
                        database inventory (so not with --no-db). A failure puts dir back as it was
--apply               : with --checkout-in-place, make the change

__EOD;

$u_argv = $argv;
array_shift( $u_argv ); # first element is program name

$clear_rev_cache   = false;
$diff_report       = false;
$no_db             = false;
$quiet             = false;
$skip_unknown      = false;
$update_branch     = false;
$update_pull       = false;
$update_pull_build = false;
$ansible_run       = false;
$summary           = false;
$summary_keep_ref  = '';
$checkout_in_place = null;
$apply             = false;

while( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    switch( $u_argv[ 0 ] ) {
        case "--help": {
            echo $notes;
            exit;
        }
        case "--clear-rev-cache": {
            array_shift( $u_argv );
            $clear_rev_cache = true;
            break;
        }
        case "--cores": {
            array_shift( $u_argv );
            $coresparallel = array_shift( $u_argv );
            if ( !is_numeric( $coresparallel ) || false !== strpos( $coresparallel, '.' ) || intval( $coresparallel ) < 1 ) {
                error_exit( "--cores requires an integer value argument of at least 1, '$coresparallel' given" );
            }
            break;
        }
        case "--diff-report": {
            array_shift( $u_argv );
            $diff_report = true;
            break;
        }
        case "--skip-unknown": {
            array_shift( $u_argv );
            $skip_unknown = true;
            break;
        }
        case "--no-db": {
            array_shift( $u_argv );
            $no_db = true;
            break;
        }
        case "--update-branch": {
            array_shift( $u_argv );
            $update_branch = true;
            break;
        }
        case "--update-pull": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) ) {
                error_exit( "\nOption --update-pull requires an argument\n\n$notes" );
            }
            $update_repo_use = array_shift( $u_argv );
            if ( $update_repo_use != "all" && !isset( $known_uses[ $update_repo_use ] ) ) {
                error_exit( "\nOption --update-pull invalid use '$update_repo_use'\n\n$notes" );
            }
            $update_pull = true;
            break;
        }
        case "--update-pull-build": {
            array_shift( $u_argv );
            $update_pull_build = true;
            break;
        }
        case "--quiet": {
            array_shift( $u_argv );
            $quiet = true;
            break;
        }
        case "--ansible": {
            array_shift( $u_argv );
            $ansible_run = true;
            break;
        }
        case "--summary": {
            array_shift( $u_argv );
            $summary = true;
            break;
        }
        case "--checkout-in-place": {
            array_shift( $u_argv );
            if ( !count( $u_argv ) || substr( $u_argv[ 0 ], 0, 2 ) === '--' ) {
                error_exit( "\nOption --checkout-in-place requires a directory\n\n$notes" );
            }
            $checkout_in_place = rtrim( array_shift( $u_argv ), '/' );
            break;
        }
        case "--apply": {
            array_shift( $u_argv );
            $apply = true;
            break;
        }
        case "--summary-keep-ref-db": {
            array_shift( $u_argv );
            $summary_keep_ref = "--compare-keep-ref-db";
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

if ( count( $u_argv ) ) {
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

if ( isset( $ignore_repos_add ) ) {
    if ( !is_array( $ignore_repos_add ) ) {
        error_exit( "\$ignore_repos_add is improperly defined, check $use_config_file" );
    }
    $ignore_repos = array_merge( $ignore_repos, $ignore_repos_add );
}

if ( $update_pull_build && !$update_pull ) {
    error_exit( "\nOption --update_pull_build requires --update_pull to be specified.\n\n$notes" );
}

if ( !$no_db && file_exists( $us3ini ) ) {
    # assume lims
    $dbhost = "localhost"; # always localhost
    $user   = $db_user;
    $cfgs   = parse_ini_file( $us3ini, true );
    if ( !isset( $cfgs[ $user ] ) ) {
        error_exit( "Ansible run: $user is not found" );
    }
    $passwd = $cfgs[ $user ][ 'password' ];
    echo "found database\n";
} else {
    $no_db = true;
    echo "running without database, existing dbinsts, if any, will report Use:unknown\n";
}

if ( !is_admin() ) {
    error_exit( "you must have administrator privileges" );
}

# check for repo_branches

if ( !isset( $repo_branches ) ) {
    error_exit( "\$repo_branches must now be defined in $use_config_file. Template is in db_config.php.template" );
}

if ( !is_array( $repo_branches ) ) {
    error_exit( "\$repo_branches is improperly defined, check $use_config_file. Template is in db_config.php.template" );
}

if ( $apply && $checkout_in_place === null ) {
    error_exit( "\nOption --apply goes with --checkout-in-place only\n\n$notes" );
}

# utility routines

## git in checkout $dir, as root, as uslims_git_info.php has always run it (ultrascan-tickets#1407):
## root's git setup (a proxy, credentials) is what updates use. git_update() hands back what an
## update writes. --no-optional-locks: a status or a log doesn't rewrite .git/index as root.
## -c safe.directory trusts this checkout for this call only, by its real path, instead of adding
## an entry to root's global git config on every run. git 2.35.2 and later refuse root in a
## checkout another account owns; 2.38 and later read safe.directory from -c. An older git refuses
## and says which "git config --global --add safe.directory" to run; run it and run this again.
function git_cmd( $dir, $args ) {
    return 'git --no-optional-locks -c safe.directory=' . escapeshellarg( checkout_real_path( $dir ) ) . ' -C ' . escapeshellarg( $dir ) . ' ' . $args;
}

## Checkout $dir's real path. A checkout may be reached through a symlink (/opt/ultrascan3 ->
## /home/<someone>/ultrascan3, on a host partitioned that way): git 2.43 trusts it only by its
## real path (2.52 accepts either), and find and chown -R work on the link itself, not the checkout.
function checkout_real_path( $dir ) {
    $real = realpath( $dir );
    return $real === false ? $dir : $real;
}

## chown -R of checkout $dir to $own ("us3:apache"), as $known_repos gives it, on its real path.
## A symlink inside it is changed itself, never followed (chown -R's default).
function own_checkout_cmd( $own, $dir ) {
    return 'chown -R ' . escapeshellarg( $own ) . ' ' . escapeshellarg( checkout_real_path( $dir ) );
}

## Files root owns in checkout $dir go back to the checkout's owner and group (us3 or usadmin; the
## group the checkout's directory has). A checkout inside this one (an instance under webinfo's
## uslims3/) is left to its own turn. Returns the command, or '' when the checkout is root's own.
## chown -h: a symlink is changed itself, never the file it points to, which may be outside the
## checkout. This walks the whole checkout on every update, which takes time on a large one; it
## is what lets a host an earlier version left with root-owned files recover.
function give_back_root_files_cmd( $dir ) {
    $dir   = checkout_real_path( $dir );
    $owner = function_exists( 'posix_getpwuid' ) ? posix_getpwuid( (int) @fileowner( $dir ) ) : false;
    $group = function_exists( 'posix_getgrgid' ) ? posix_getgrgid( (int) @filegroup( $dir ) ) : false;
    if ( !$owner || (int) $owner[ 'uid' ] === 0 || !$group ) {
        return '';
    }
    return 'find ' . escapeshellarg( $dir ) . " -mindepth 1 \\( -type d -exec test -e '{}/.git' \\; -prune \\)"
        . ' -o -user root -exec chown -h ' . escapeshellarg( $owner[ 'name' ] . ':' . $group[ 'name' ] ) . ' {} +';
}

## A git command that writes in checkout $dir (a branch change, a pull), as root. Then everything
## root owns there -- what git wrote, and what an earlier version left -- goes back to the
## checkout's owner, also when git fails, so the owner can still update its own checkout.
function git_update( $dir, $args ) {
    global $debug;
    $cmd = git_cmd( $dir, $args );
    if ( isset( $debug ) && $debug ) {
        echo "$cmd\n";
    }
    exec( "$cmd 2>&1", $res, $res_code );
    if ( ( $give_back = give_back_root_files_cmd( $dir ) ) !== '' ) {
        run_cmd( $give_back );
    }
    if ( $res_code ) {
        error_exit( "shell command '$cmd' returned result:\n" . implode( "\n", $res ) . "\nand with exit status '$res_code'" );
    }
    return implode( "\n", $res ) . "\n";
}

## The paths in $dir that stand where the branch's $tracked files need something else, as
## [ path => why ]: a directory (not a link to one) where the branch has a file, or a file or link
## where the branch has a directory. git reset --hard would remove each, with whatever is under it,
## so --checkout-in-place refuses while there is one (review 86-1). Reads $dir only.
function checkout_obstructions( $dir, array $tracked ) {
    $found = [];
    foreach ( $tracked as $path ) {
        $parts = explode( '/', $path );
        $prefix = '';
        foreach ( array_slice( $parts, 0, -1 ) as $part ) {
            $prefix .= ( $prefix === '' ? '' : '/' ) . $part;
            $here = "$dir/$prefix";
            if ( isset( $found[ $prefix ] ) ) {
                break;
            }
            if ( is_link( $here ) || ( file_exists( $here ) && !is_dir( $here ) ) ) {
                $found[ $prefix ] = ( is_link( $here ) ? 'a link' : 'a file' ) . ' where the branch has a directory';
                break;
            }
        }
        if ( !isset( $found[ $path ] ) && !is_link( "$dir/$path" ) && is_dir( "$dir/$path" ) ) {
            $found[ $path ] = 'a directory where the branch has a file';
        }
    }
    ksort( $found );
    return $found;
}

## --checkout-in-place (ultrascan-tickets#1449): $dir, an untracked copy of the known checkout it stands in
## for, made a checkout of its repository's branch in $repo_branches where it stands. The branch is cloned
## into a temporary directory first; its index, read against $dir, tells which tracked files differ from
## the branch or are missing. A directory or file standing where the branch needs the other kind refuses
## it, since git would remove it with what is under it. With $apply, the files that differ, and
## config.php, are saved; $dir gets the clone's .git and the branch's files (git reset --hard: an
## untracked file is never touched, so config.php and the instance directories under webinfo stay);
## only what the conversion wrote (.git, and the files and directories it replaced or added) goes to
## $dir's owner, so an untracked file keeps its own owner and mode. A failure takes the .git away
## again, removes what it added and puts the saved files back. An instance directory is known from the
## database inventory; one the inventory has a problem with is refused. Returns the exit status.
function checkout_in_place( $dir, array $known_repos, array $repo_branches, $us3home, $apply, $inventory = null, $wwwpath = '' ) {
    if ( $inventory && inventory_blocks_update( $dir, $inventory, $wwwpath ) ) {
        echo "ERROR: the instance inventory has a problem with $dir (the [inventory] lines above); resolve it first (nothing was changed)\n";
        return 1;
    }
    if ( !isset( $known_repos[ $dir ][ 'git' ][ 'url' ] ) ) {
        echo "ERROR: $dir is not one of the checkouts this tool knows:\n  " . implode( "\n  ", array_keys( $known_repos ) ) . "\n";
        if ( !$inventory && $wwwpath !== '' && strpos( $dir, rtrim( $wwwpath, '/' ) . '/uslims3/' ) === 0 ) {
            echo "An instance directory is known from the database inventory, which this run does not have"
               . " (--no-db, or no ~us3/lims/.us3lims.ini): run it without --no-db\n";
        }
        return 1;
    }
    if ( !is_dir( $dir ) ) {
        echo "ERROR: $dir is not a directory\n";
        return 1;
    }
    $top = trim( (string) shell_exec( git_cmd( $dir, 'rev-parse --show-toplevel' ) . ' 2>/dev/null' ) );
    if ( $top !== '' && realpath( $top ) === realpath( $dir ) ) {
        echo "$dir is already a git checkout: nothing to do\n";
        return 0;
    }
    if ( file_exists( "$dir/.git" ) ) {
        echo "ERROR: $dir has a .git that git does not read as a checkout; look at it first (nothing was changed)\n";
        return 1;
    }
    $url    = $known_repos[ $dir ][ 'git' ][ 'url' ];
    $branch = trim( (string) ( $repo_branches[ $url ] ?? '' ) );
    if ( $branch === '' || strpos( $branch, 'SET-' ) === 0 ) {
        echo "ERROR: set \$repo_branches[\"$url\"] in db_config.php to this release's branch first (nothing was changed)\n";
        return 1;
    }
    $tmp = tempdir( null, 'uslims_git_info-checkout-' );
    if ( $tmp === '' || !is_dir( $tmp ) ) {
        echo "ERROR: could not make a temporary directory (nothing was changed)\n";
        return 1;
    }
    $clean = function () use ( $tmp ) { exec( 'rm -rf ' . escapeshellarg( $tmp ) ); };
    $quiet = ' 2>&1';
    $git_tmp = 'git --git-dir=' . escapeshellarg( "$tmp/repo/.git" ) . ' --work-tree=' . escapeshellarg( $dir );
    exec( 'git clone -q --no-checkout -b ' . escapeshellarg( $branch ) . ' --single-branch ' . escapeshellarg( $url ) . ' '
          . escapeshellarg( "$tmp/repo" ) . $quiet, $out, $rc );
    $tracked = [];
    if ( $rc === 0 ) {
        $listed = (string) shell_exec( "$git_tmp ls-tree -r -z HEAD 2>/dev/null" );
        foreach ( explode( "\0", $listed ) as $entry ) {
            if ( preg_match( '/^\d+ (blob) [0-9a-f]+\t(.+)$/s', $entry, $m ) ) {
                $tracked[] = $m[ 2 ];
            }
        }
        $out = [];
        exec( "$git_tmp read-tree HEAD$quiet && $git_tmp status --porcelain=v1 -z --untracked-files=no$quiet", $out, $rc );
    }
    if ( $rc !== 0 || !$tracked ) {
        $clean();
        echo "ERROR: could not fetch $branch from $url: " . implode( ' ', $out ) . " (nothing was changed)\n";
        return 1;
    }
    $differ = $missing = [];
    foreach ( explode( "\0", implode( "\n", $out ) ) as $line ) {
        if ( preg_match( '/^.([MDT]) (.+)$/s', $line, $m ) ) {
            if ( $m[ 1 ] === 'D' ) {
                $missing[] = $m[ 2 ];
            } else {
                $differ[] = $m[ 2 ];
            }
        }
    }
    $commit = trim( (string) shell_exec( "$git_tmp rev-parse --short HEAD 2>/dev/null" ) );
    echo "$dir: to make it a checkout of $url, branch $branch ($commit), in place\n";
    $blocked = checkout_obstructions( $dir, $tracked );
    if ( $blocked ) {
        $clean();
        echo "ERROR: " . count( $blocked ) . " path(s) stand where the branch needs something else; git would remove each,"
           . " with whatever is under it:\n";
        foreach ( $blocked as $path => $why ) {
            echo "  $path: $why\n";
        }
        echo "Move them out of $dir (keeping what you need from them), then run this again (nothing was changed)\n";
        return 1;
    }
    echo count( $differ ) . " tracked file(s) differ from the branch" . ( $differ ? ", to be saved and replaced:\n  " . implode( "\n  ", $differ ) : '' ) . "\n";
    echo count( $missing ) . " tracked file(s) missing, to be added" . ( $missing ? ":\n  " . implode( "\n  ", $missing ) : '' ) . "\n";
    echo "every other file stays as it is, untracked" . ( is_file( "$dir/config.php" ) ? " (config.php is also saved)" : '' ) . "\n";
    if ( !$apply ) {
        $clean();
        echo "dry run: nothing was changed; add --apply to do it\n";
        return 0;
    }
    ## The directories the missing files need that aren't there yet: the conversion makes them, so they are its to hand back or remove.
    $new_dirs = [];
    foreach ( $missing as $path ) {
        for ( $d = dirname( $path ); $d !== '.' && !is_dir( "$dir/$d" ); $d = dirname( $d ) ) {
            $new_dirs[ $d ] = true;
        }
    }
    $new_dirs = array_keys( $new_dirs );
    rsort( $new_dirs );
    $backup = "$us3home/lims/etc/uslims_git_info-backup-" . date( 'Ymd-His' ) . '-pid' . getmypid();
    $saved  = array_merge( $differ, is_file( "$dir/config.php" ) ? [ 'config.php' ] : [] );
    $tar    = "$backup/" . basename( $dir ) . '.tgz';
    if ( $saved ) {
        $list = "$tmp/saved.txt";
        if ( !@mkdir( $backup, 0700, true ) || file_put_contents( $list, implode( "\0", $saved ) ) === false ) {
            $clean();
            echo "ERROR: could not make $backup (nothing was changed)\n";
            return 1;
        }
        exec( 'tar -C ' . escapeshellarg( $dir ) . ' --null -czf ' . escapeshellarg( $tar ) . ' -T ' . escapeshellarg( $list ) . $quiet, $tout, $trc );
        if ( $trc !== 0 || !@chmod( $tar, 0600 ) ) {
            $clean();
            echo "ERROR: could not save the files to $tar: " . implode( ' ', $tout ) . " (nothing was changed)\n";
            return 1;
        }
        echo "saved " . count( $saved ) . " file(s) in $tar\n";
    }
    $undo = function () use ( $dir, $tar, $saved, $missing, $new_dirs ) {
        exec( 'rm -rf ' . escapeshellarg( "$dir/.git" ) );
        foreach ( $missing as $path ) {
            @unlink( "$dir/$path" );
        }
        foreach ( $new_dirs as $d ) {
            @rmdir( "$dir/$d" );
        }
        if ( $saved ) {
            exec( 'tar -C ' . escapeshellarg( $dir ) . ' -xzpf ' . escapeshellarg( $tar ) );
        }
    };
    exec( 'cp -a ' . escapeshellarg( "$tmp/repo/.git" ) . ' ' . escapeshellarg( "$dir/.git" ) . $quiet, $cout, $crc );
    $clean();
    if ( $crc !== 0 ) {
        $undo();
        echo "ERROR: could not give $dir its .git: " . implode( ' ', $cout ) . "; $dir is as it was\n";
        return 1;
    }
    exec( git_cmd( $dir, 'reset -q --hard HEAD' ) . $quiet, $rout, $rrc );
    ## What the conversion wrote goes to the directory's owner and group, as git_update() hands back what
    ## git writes: .git, the files it replaced or added, and the directories it made. Nothing else (review 86-2).
    $owner = function_exists( 'posix_getpwuid' ) ? posix_getpwuid( (int) @fileowner( $dir ) ) : false;
    $group = function_exists( 'posix_getgrgid' ) ? posix_getgrgid( (int) @filegroup( $dir ) ) : false;
    $handed = true;
    if ( $owner && (int) $owner[ 'uid' ] !== 0 && $group ) {
        exec( 'chown -R ' . escapeshellarg( $owner[ 'name' ] . ':' . $group[ 'name' ] ) . ' ' . escapeshellarg( "$dir/.git" ) . $quiet, $hout, $hrc );
        $handed = $hrc === 0;
        foreach ( array_merge( $differ, $missing, $new_dirs ) as $path ) {
            $handed = @lchown( "$dir/$path", $owner[ 'name' ] ) && @lchgrp( "$dir/$path", $group[ 'name' ] ) && $handed;
        }
    }
    $left = trim( (string) shell_exec( git_cmd( $dir, 'status --porcelain --untracked-files=no' ) . $quiet ) );
    if ( $rrc !== 0 || $left !== '' || !$handed ) {
        $undo();
        echo "ERROR: " . ( $handed ? "git reset --hard in $dir failed: " . implode( ' ', $rout ) . $left : "what the conversion wrote could not be given to $dir's owner" )
           . "; $dir is put back as it was\n";
        return 1;
    }
    echo "$dir is a checkout of $url, branch $branch, at $commit; its files are the branch's, and what it wrote is its owner's\n";
    return 0;
}

function svn_repo( $path ) {
    global $known_repos;
    $svn_repo_use_trunk = [ "master", "main" ];
    if ( in_array( $known_repos[ $path ][ 'git' ][ 'branch' ], $svn_repo_use_trunk ) ) {
        return $known_repos[ $path ][ 'git' ][ 'url' ] . "/trunk";
    } else {
        return $known_repos[ $path ][ 'git' ][ 'url' ] . "/branches/" . $known_repos[ $path ][ 'git' ][ 'branch' ];
    }
}

$rev_info = (object)[];
function get_rev( $url ) {
    global $rev_cache;
    global $rev_info;
    global $quiet;
    global $repo_branches;

    if ( isset( $rev_info->{$url} ) ) {
        return $rev_info->{$url};
    }

    if ( file_exists( $rev_cache ) ) {
        $rev_info = json_decode( file_get_contents( $rev_cache ), false );
        if ( isset( $rev_info->{$url} ) ) {
            return $rev_info->{$url};
        }
    }

    $tdir = tempdir( NULL, $rev_cache );
    if ( !$quiet ) {
        echo "cloning repo $url into $tdir to get revision information\n";
    }
    if ( !isset( $repo_branches[ $url ] ) ) {
        error_exit( "$url not defined in \$repo_branches" );
    }
    $branch = $repo_branches[ $url ];
    run_cmd( "cd $tdir && git clone -b $branch --single-branch $url repo" );
    $hash = trim( run_cmd( "cd $tdir/repo && git log -1 --oneline .| cut -d' ' -f1" ) );
    $rev  = trim( run_cmd( "cd $tdir/repo && git log --oneline | sed -n '/$hash/,99999p' | wc -l" ) );
    run_cmd( "rm -fr $tdir/repo" );
    $rev_info->{ $url } = $rev;
    file_put_contents( $rev_cache, json_encode( $rev_info ) );
    
    return $rev_info->{ $url };
}        

# main

if ( $clear_rev_cache ) {
    if ( file_exists( $rev_cache ) ) {
        unlink( $rev_cache );
    }
} else {
    if ( !$quiet && file_exists( $rev_cache ) ) {
        echoline();
        echo "Rev# cache last updated " . `stat -c "%y" $rev_cache`;
        echoline();
    }        
}
if ( !$quiet && !file_exists( $rev_cache ) ) {
    echoline();
    echo "Rev# cache will be created by cloning each of the known repos into " . sys_get_temp_dir() . "/{$rev_cache}XXXXXX\n";
}

## --update-pull leaves alone the checkouts an inventory problem concerns; with membership
## unknown, that is every instance checkout under uslims3/.
function inventory_blocks_update( $dir, $inventory, $wwwpath ) {
    if ( !$inventory ) {
        return false;
    }
    foreach ( $inventory[ 'problem_dirs' ] as $problem ) {
        if ( $dir === $problem || strpos( $dir, "$problem/" ) === 0 ) {
            return true;
        }
    }
    return !$inventory[ 'membership_known' ] && strpos( $dir, rtrim( $wwwpath, '/' ) . '/uslims3/' ) === 0;
}

## Under uslims3/, a checkout is listed only in a tenant database's docroot or a host component's
## (newinst's): a directory no tenant database points to is not an instance, and is not listed,
## updated or reported. With membership unknown, every checkout found is listed.
function inventory_hides_checkout( $dir, $inventory, $wwwpath ) {
    $root = rtrim( $wwwpath, '/' ) . '/uslims3/';
    if ( !$inventory || !$inventory[ 'membership_known' ] || strpos( $dir, $root ) !== 0 ) {
        return false;
    }
    $top = $root . explode( '/', substr( $dir, strlen( $root ) ) )[ 0 ];
    return !in_array( $top, array_merge( array_values( $inventory[ 'dirs' ] ), $inventory[ 'problem_dirs' ],
                                         array_values( $inventory[ 'host_dirs' ] ) ), true );
}

# update known repos

if ( !$no_db ) {
    mysqli_report( MYSQLI_REPORT_OFF );
    $inventory = lims_instance_inventory( $wwwpath, $us3home, $use_config_file );
    ## Reported in every mode; --summary keeps its CSV on stdout.
    $inventory_out = $summary ? STDERR : STDOUT;
    foreach ( $inventory[ 'errors' ] as $error ) { fwrite( $inventory_out, "[inventory] $error\n" ); }
    ## A database without a usable config is still listed at its expected path, as before.
    foreach ( array_merge( $inventory[ 'dirs' ], $inventory[ 'problem_dirs' ] ) as $dir ) {
        $known_repos[ $dir ] = [
            "use" => "lims"
            ,"git" =>
            [
             "url" => "https://github.com/ehb54/us3lims_dbinst.git"
             ,"branch" => "master"
            ]
            ];
    }
}

## --checkout-in-place: after the inventory, so an instance directory is known (review 86-3), and before
## the branch check below, which needs every known repository in $repo_branches.
if ( $checkout_in_place !== null ) {
    exit( checkout_in_place( $checkout_in_place, $known_repos, $repo_branches, $us3home, $apply, $inventory ?? null, $wwwpath ) );
}

## replace branches

foreach ( $known_repos as $k => $v ) {
    if ( !isset( $known_repos[$k]["git"] ) ||
         !isset( $known_repos[$k]["git"]["url"] ) ) {
        error_exit( "\$known_repos->$k\->git is missing or is missing ->url" );
    }
    $url =  $known_repos[$k]["git"]["url"];
    if ( !isset( $repo_branches[$url] ) ) {
        error_exit( "$url from \$known_repos[$k] is not present in \$repo_branches (defined in $use_config_file)" );
    }
    $known_repos[$k]["git"]["branch"] = $repo_branches[$url];
}
    
$repodirs = [];
foreach ( $reposearchpaths as $v ) {
    $repodirs = array_merge( $repodirs, array_filter( explode( "\n", trim( run_cmd( "find $v -follow -name '*.git' 2>/dev/null | sed 's/.git\$//' | sed 's/\/\$//'" ) ) ) ) );
}

foreach ( $repodirs as $k => $v ) {
    if ( inventory_hides_checkout( $v, $inventory ?? null, $wwwpath ) ) {
        unset( $repodirs[ $k ] );
    }
    foreach ( $ignore_repos as $ignore ) {
        if ( preg_match( $ignore, $v ) ) {
            unset( $repodirs[ $k ] );
        }
    }
}
            
$repos = (object)[];

foreach ( $repodirs as $v ) {
    $repos->{ $v } = (object)[];
    $repos->{ $v }->{ 'revision' } = (object)[];
    $repos->{ $v }->{ 'revision' }->{ 'date' }   = trim( run_cmd( git_cmd( $v, "log -1 --shortstat ." ) . "|grep Date:|sed -e 's/Date:   //'" ) );
    $repos->{ $v }->{ 'revision' }->{ 'hash' }   = trim( run_cmd( git_cmd( $v, "log -1 --oneline ." ) . "| cut -d' ' -f1" ) );
    $repos->{ $v }->{ 'revision' }->{ 'number' } = trim( run_cmd( git_cmd( $v, "log --oneline" ) . " | sed -n '/" . $repos->{ $v }->{ 'revision' }->{ 'hash' } . "/,99999p' | wc -l" ) );
    $repos->{ $v }->{ 'local_changes' }          = trim( run_cmd( git_cmd( $v, "status -s" ) . " | grep '^ M' | wc -l" ) );
    $repos->{ $v }->{ 'remote' }                 = trim( run_cmd( git_cmd( $v, "remote -v" ) . " | grep '\(fetch\)' | awk '{ print \$2 }'" ) );
    if ( substr( $repos->{ $v }->{ 'remote' }, -4 ) != ".git" ) {
       error_exit( "remote for repo in $v does not end in .git\nreset with:\ncd $v && git remote set-url origin " .  $repos->{ $v }->{ 'remote' } . ".git" );
    }
    $repos->{ $v }->{ 'branch' }                 = trim( run_cmd( git_cmd( $v, "branch --show-current" ) ) );
    $repos->{ $v }->{ 'branchdiffers' }          = false;
    $repos->{ $v }->{ 'urldiffers' }             = false;
    $repos->{ $v }->{ 'revdiffers' }             = false;
    $repos->{ $v }->{ 'revision' }->{ 'remote' } = NULL;
    if ( isset( $known_repos[ $v ] ) ) {
        $repos->{ $v }->{ 'use' } = $known_repos[ $v ][ 'use' ];
        $repos->{ $v }->{ 'branchdiffers' }          = $repos->{ $v }->{ 'branch' } != $known_repos[ $v ][ 'git' ][ 'branch' ];
        $repos->{ $v }->{ 'urldiffers' }             = $repos->{ $v }->{ 'remote' } != $known_repos[ $v ][ 'git' ][ 'url' ];
        $repos->{ $v }->{ 'revision' }->{ 'remote' } = get_rev( $known_repos[ $v ][ 'git' ][ 'url' ] );
        $repos->{ $v }->{ 'revdiffers' }             = $repos->{ $v }->{ 'revision' }->{ 'remote' } != $repos->{ $v }->{ 'revision' }->{ 'number' };
    } else {
        if ( $skip_unknown ) {
            unset( $repos->{ $v } );
        } else {
            $repos->{ $v }->{ 'use' } = "unknown";
            $repos->{ $v }->{ 'revision' }->{ 'remote' } = get_rev( $repos->{ $v }->{ 'remote' } );
            $repos->{ $v }->{ 'revdiffers' }             = $repos->{ $v }->{ 'revision' }->{ 'remote' } != $repos->{ $v }->{ 'revision' }->{ 'number' };
        }
    }
}

foreach ( $known_repos as $k => $v ) {
    if ( !isset( $repos->{$k} ) ) {
        $repos->{ $k } = (object)[];
        $repos->{ $k }->{ 'revision' } = (object)[];
        $repos->{ $k }->{ 'revision' }->{ 'date' }   = "";
        $repos->{ $k }->{ 'revision' }->{ 'hash' }   = "";
        $repos->{ $k }->{ 'revision' }->{ 'number' } = "";
        $repos->{ $k }->{ 'local_changes' }          = "";
        $repos->{ $k }->{ 'remote' }                 = "missing";
        $repos->{ $k }->{ 'branch' }                 = "missing";
        $repos->{ $k }->{ 'use' }                    = $v['use'];
        $repos->{ $k }->{ 'branchdiffers' }          = false;
        $repos->{ $k }->{ 'urldiffers' }             = false;
        $repos->{ $k }->{ 'revision' }->{ 'remote' } = get_rev( $known_repos[ $k ][ 'git' ][ 'url' ] );
        $repos->{ $k }->{ 'revdiffers' }             = true;
    }
}

if ( $summary ) {
    $order = [ "lims", "mpi", "gui" ];

    $hdr = '"server","db instances","db instances with diffs","lims sql version","local changes","us mpi version","local changes","us gui_version","local changes"';
    $out = '"' . trim( run_cmd( 'hostname' ) ) . '"';

    $ver = (object)[];

    $cmd = "php uslims_db_schemas.php --compare $summary_keep_ref";
    $out .= ',' . trim( run_cmd( "php uslims_db_schemas.php --compare $summary_keep_ref" ) );

    foreach ( $known_repos as $k => $v ) {
        if ( !isset( $v[ 'summary' ] ) || !$v[ 'summary' ] ) {
            continue;
        }
        # debug_json( "$k", $v );
        $ver->{ $repos->{$k}->{"use"} } = (object)[];
        if ( isset( $repos->{$k} ) ) {
            # debug_json( "repos $k", $repos->{$k} );
            $ver->{ $repos->{$k}->{"use"} }->{"version"}      = $repos->{$k}->{"revision"}->{"number"};
            $ver->{ $repos->{$k}->{"use"} }->{"local_changes"} = $repos->{$k}->{"local_changes"} > 0 ? $repos->{$k}->{"local_changes"} : '';
        } else {
            $ver->{ $repos->{$k}->{"use"} }->{"version"}      = 'n/a';
            $ver->{ $repos->{$k}->{"use"} }->{"local_changes"} = '"n/a"';
        }            
    }

    # debug_json( "ver summary", $ver );

    foreach ( $order as $v ) {
        if ( isset( $ver->{$v} ) ) {
            # debug_json( "ver $v", $ver->{$v});
            $out .= ',' . $ver->{$v}->{"version"} . ',' . $ver->{$v}->{"local_changes"};
        }
    }

    echo "$hdr\n";
    echo "$out\n";
    
    exit(0);
}
        
## print std reports

printf( "%-60s| %-60s %1s | %-20s %1s | %-13s | %-5s %1s | %-31s| %13s |\n", 
        "Path"
        ,"Git remote url"
        ,""
        ,"Branch"
        ,""
        ,"Use"
        ,"Rev#"
        ,""
        ,"Revision date"
        ,"Local changes"
        ,""
    );
echoline( "-", 226 );
foreach ( $repos as $k => $v ) {
    if ( !$skip_unknown || $v->{'use'} != 'unknown' ) {
        printf( "%-60s| %-60s %1s | %-20s %1s | %-13s | %5d %1s | %-31s| %11d %1s |\n", 
                substr( $k, 0, 60 )
                ,substr( $v->{'remote'}, 0, 60 )
                ,boolstr( $v->{'urldiffers'}, "Δ" )
                ,$v->{'branch'}
                ,boolstr( $v->{'branchdiffers'}, "Δ" )
                ,$v->{'use'}
                ,$v->{'revision'}->{'number'}
                ,boolstr( $v->{'revdiffers'}, "Δ" )
                ,$v->{'revision'}->{'date'}
                ,$v->{'local_changes'}
                ,boolstr( $v->{'local_changes'} > 0, "Δ" )
            );
    }
}
echoline( "-", 226 );

if ( $diff_report ) {
    $diff_run = false;

    foreach ( $repos as $k => $v ) {
        if ( !$skip_unknown || $v->{'use'} != 'unknown' ) {
            if ( $v->{'local_changes'} > 0 ) {
                echoline( "=" );
                echo "git changes\nrepo: " . $v->{'remote'} . "\ndirectory: $k\n";
                echoline( "=" );
                echo run_cmd( git_cmd( $k, "diff" ) );
                $diff_run = true;
            }
        }
    }
    if ( !$diff_run ) {
        echoline( "=" );
        echo "no local changes to report\n";
    }           
    echoline( "=" );
}    

$inventory_skipped = [];
if ( $update_branch ) {
    $updated     = 0;
    $tot_differs = 0;
    foreach ( $repos as $k => $v ) {
        if ( $v->{'branchdiffers'} && $v->{'remote'} != "missing" && inventory_blocks_update( $k, $inventory ?? null, $wwwpath ) ) {
            $inventory_skipped[] = $k;
            $warnings .= "WARNING: repo in $k branch not updated because of the instance inventory problems above\n";
            continue;
        }
        if ( $v->{'branchdiffers'} ) {
            $tot_differs++;
            if ( $v->{'local_changes'} ) {
                $warnings .= "WARNING: repo in $k branch not updated, local changes exist. Clear them manually\n";
            } else {
                $newbranch = $known_repos[ $k ][ 'git' ][ 'branch' ];
                git_update( $k, "checkout " . escapeshellarg( $newbranch ) );
                echo "UPDATED: $k branch from $v->branch to $newbranch \n";
                ## As --update-pull does (ultrascan-tickets#1407).
                if ( isset( $known_repos[ $k ][ 'own' ] ) ) {
                    run_cmd( own_checkout_cmd( $known_repos[ $k ][ 'own' ], $k ) );
                }
                $updated++;
            }
        }
    }
    if ( !$tot_differs ) {
        $warnings .= "NOTICE: No branches needed updating\n";
    }

    if ( $updated != $tot_differs ) {
        if ( $updated ) {
            $warnings .= "WARNING: Only $updated of $tot_differs branches updated\n";
        } else {
            $warnings .= "WARNING: None of $tot_differs branches updated\n";
        }
    } 
    flush_warnings( "All branches updated" );
}

$notes = "";
if ( $update_pull ) {
    echo "Checking repos for update-pull $update_repo_use\n";
    $local_changes_repos = 0;
    $missing_repos       = 0;
    $repos_to_update     = [];
    foreach ( $repos as $k => $v ) {
        if ( inventory_blocks_update( $k, $inventory ?? null, $wwwpath ) ) {
            if ( $v->{ 'remote' } != "missing" ) {
                $inventory_skipped[] = $k;
            }
            continue;
        }
        if ( $v->{ 'remote' } != "missing" ) {
            if ( $update_repo_use == "all" ||
                 $v->{'use'} == $update_repo_use ) {
                if ( $v->{'local_changes'} ) {
                    $local_changes_repos++;
                } else {
                    $repos_to_update[] = $k;
                }
            }
        } else {
            $missing_repos++;
        }
    }
    if ( $local_changes_repos ) {
        error_exit( "$local_changes_repos contain local changes, please correct before continuing" );
    }

    if ( $missing_repos ) {
        $notes .= "NOTICE: $missing_repos missing repo(s) will not be updated\n";
    }
    if ( $inventory_skipped ) {
        $notes .= "NOTICE: not updated because of the instance inventory problems above: " . implode( ' ', $inventory_skipped ) . "\n";
    }

    ## Preflight every selected tenant before changing even the first checkout.
    ## Pulling pages does not run migrations. The web account cannot perform DDL.
    foreach ( $inventory['dirs'] ?? [] as $db => $dir ) {
        if ( !in_array( $dir, $repos_to_update, true ) ) {
            continue;
        }
        $cfg = $inventory['configs'][$db];
        $conn = @mysqli_connect( $cfg['dbhost'], $cfg['dbusername'], $cfg['dbpasswd'], $db );
        if ( !$conn ) {
            error_exit( "Cannot check the audit schema on $db. Check the instance connection before pulling." );
        }
        $ready = people_audit_has_utc_flag_column( $conn, $db );
        mysqli_close( $conn );
        if ( !$ready ) {
            error_exit( "Cannot verify $db.people_audit.created_at_utc. No checkout updated. Restore a missing table from the release schema and check access,"
                      . " run php migrate_people_audit_utc.php --apply with the upgrade account and verify --check before pulling." );
        }
    }
    if ( in_array( "$wwwpath/common", $repos_to_update, true ) ) {
        echo "NOTICE: Before deploying local Slurm submissions, verify sched/backfill and bf_window in scontrol show config."
           . " Allow at least 2880 minutes and cover the longest request. Review legacy maxtime=60000;"
           . " it exceeds Slurm's maximum window. Run upgrade-slurm-playbook.yml on the idle cluster first.\n";
    }

    foreach ( $repos_to_update as $k ) {
        $v = $repos->{ $k };
        echoline();
        echo "Updating: pull in $k\n";
        $branch = $repos->{$k}->{'branch'};
        git_update( $k, "pull" );
        if ( $update_pull_build &&
             isset( $known_repos[ $k ][ 'buildable' ] ) ) {
            echo "Updating: build in $k, this may take a while\n";
            echo "Using $coresparallel cores to build if supported\n";
            $logfile = newfile_file( 'build' . str_replace( '/', '_', $k ) . '.log', '' );
            $build_cmd = preg_replace( '/__coresparallel__/', $coresparallel, $known_repos[ $k ][ 'build_cmd' ] );
            $cmd = "(cd $k && $build_cmd) >> $logfile";
            run_cmd( $cmd );
            echo "Updating: build finished\n";
            $notes .= "NOTE: check output for build of $k in $logfile\n";
        }
        if ( isset( $known_repos[ $k ][ 'own' ] ) ) {
            $own = $known_repos[ $k ][ 'own' ];
            echo "Updating: permissions of $k to $own\n";
            run_cmd( own_checkout_cmd( $own, $k ) );
            echo "Updating: permissions updated\n";
        }
    }
}

if ( !empty( $inventory[ 'errors' ] ) ) {
    $notes .= "NOTICE: the instance inventory has " . count( $inventory[ 'errors' ] ) . " problem(s), listed above\n";
}

if ( strlen( $notes ) ) {
    echoline();
    echo $notes;
}

if ( !empty( $inventory_skipped ) ) {
    exit( 1 );
}
