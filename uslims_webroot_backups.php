<?php

# user defines

$wwwpath = "/srv/www/htdocs";

# end user defines

$self = __FILE__;

require_once __DIR__ . "/utility.php";
require_once __DIR__ . "/webroot_backups.php";

$notes = <<<__EOD
usage: $self {options}

Moves the backup copies of LIMS credential files out of the web root (ultrascan-tickets#1448).

Apache's PHP handler runs only names that end in .php. A copy of a file that holds credentials
under any other name is sent as plain text to anyone who asks for it, database passwords and all:
config.php~ or #config.php# left by an editor, config.php.bak, global_config.php.orig,
listen-config.php.save, .config.php.swp, airavata-client-properties.ini.20250102, an instance's
<instance>.config.php.legacy-<time>. The files that hold credentials are config.php,
global_config.php, listen-config.php and any .ini file. The live files and the shipped .template
files are never moved, nor is a copy Apache's PHP handler runs instead of sending (read from
Apache's configuration; where that cannot be read, any name ending in .php). The scan follows links
to directories, as Apache does, and reads common/ too.

--apply moves each copy into a new directory, ~us3/lims/etc/webroot-backups-<time>-pid<pid>,
which only root can read (mode 700, every directory in it too), at the same path it had under the
web root: /srv/www/htdocs/common/global_config.php~ goes to
webroot-backups-<time>-pid<pid>/common/global_config.php~. Each copy keeps its owner, group, mode
and time; a symbolic link is moved as the link, with its owner and time. The directory's moved.txt lists what was moved. To put one back:
    mv <that directory>/<path> $wwwpath/<path>

uslims_upgrade.php step 7 fails while any copy is there, and installs the Apache rule that refuses
backup names under the web root. dbinst's tools/check_installation.php fails on them too.

Options

--help         : print this information and exit
--check        : list the copies; changes nothing
--apply        : move them (as root)
--www path     : the web root (default $wwwpath)

Exit status: 0 when the web root has no copy left, 1 otherwise (copies listed by --check, a copy
--apply could not move, or a directory the scan could not read).

__EOD;

$u_argv = $argv;
array_shift( $u_argv );

$anyargs = false;
$apply   = false;
$check   = false;

while ( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    $opt = array_shift( $u_argv );
    switch ( $opt ) {
        case "--help":
            echo $notes;
            exit;
        case "--check":
            $check   = true;
            $anyargs = true;
            break;
        case "--apply":
            $apply   = true;
            $anyargs = true;
            break;
        case "--www":
            if ( !count( $u_argv ) || rtrim( $u_argv[ 0 ], '/' ) === '' ) {
                error_exit( "--www needs a path" );
            }
            $wwwpath = rtrim( array_shift( $u_argv ), '/' );
            break;
        default:
            error_exit( "\nUnknown option '$opt'\n\n$notes" );
    }
}

if ( !$anyargs || count( $u_argv ) ) {
    echo $notes;
    exit( 1 );
}
if ( $check && $apply ) {
    error_exit( "--check and --apply cannot be combined" );
}
if ( !is_dir( $wwwpath ) ) {
    error_exit( "no web root at $wwwpath; use --www" );
}
if ( $apply && !is_admin() ) {
    error_exit( "you must be root to run $self --apply" );
}

## Lists what is under $wwwpath (and common/, and the directories links there lead to); true when the
## scan read every directory.
function list_backups( $wwwpath, $php, &$found ) {
    $found = webroot_credential_backups( $wwwpath, $errors, $php, [ "$wwwpath/common" ] );
    foreach ( $found as $path ) {
        echo "  $path\n";
    }
    foreach ( $errors as $error ) {
        echo "  could not scan: $error\n";
    }
    return !$errors;
}

## Apache's PHP handler, so that a copy PHP runs instead of sending stays: from Apache's configuration,
## or, where that cannot be read, any name ending in .php.
$php = null;
$why = "no Apache here (httpd, apache2ctl)";
foreach ( [ 'httpd', 'apache2ctl' ] as $command ) {
    list( , , $rc ) = capture( "command -v $command" );
    if ( $rc === 0 ) {
        list( $facts, $why ) = apache_read_facts( $command );
        $php = $facts === null ? null : $facts[ 'php' ];
        $why = "$command -t failed: " . strtok( $why . "\n", "\n" );
        break;
    }
}
if ( $php === null ) {
    echo "Apache's configuration could not be read ($why), so only names ending in .php count as run by PHP.\n";
}

echo "Backup copies of credential files under $wwwpath, which the web server sends as plain text:\n";
$whole = list_backups( $wwwpath, $php, $found );

if ( !$found ) {
    echo $whole ? "  none\n" : "None found, but the scan could not read everything; run as root.\n";
    exit( $whole ? 0 : 1 );
}

if ( !$apply ) {
    echo count( $found ) . " found. --apply moves them into a new directory under ~us3/lims/etc that only root can read.\n";
    exit( 1 );
}

## --apply
$us3 = posix_getpwnam( 'us3' );
if ( !$us3 ) {
    error_exit( "no us3 account on this host; nothing was moved" );
}
$us3_etc = $us3[ 'dir' ] . '/lims/etc';
if ( !is_dir( $us3_etc ) ) {
    error_exit( "$us3_etc does not exist; nothing was moved" );
}
$dest  = webroot_backups_dir_name( $us3_etc, time(), getmypid() );
$umask = umask( 077 );
if ( !@mkdir( $dest, 0700 ) || !chmod( $dest, 0700 ) ) {
    umask( $umask );
    error_exit( "could not make $dest; nothing was moved" );
}

$manifest = "# moved by $self from $wwwpath at " . date( 'c' ) . "\n"
          . "# original path\tmode\towner:group\tsize\tmodified\n";
$moved    = 0;
$failed   = 0;
echo "\nMoving them into $dest (mode 700):\n";
foreach ( $found as $path ) {
    $stat = @lstat( $path );
    $why  = webroot_backup_move( $path, $wwwpath, $dest );
    if ( $why !== null ) {
        echo "  NOT moved: $path: $why\n";
        $failed++;
        continue;
    }
    $owner = posix_getpwuid( $stat[ 'uid' ] );
    $group = posix_getgrgid( $stat[ 'gid' ] );
    $manifest .= $path . "\t" . sprintf( '%04o', $stat[ 'mode' ] & 07777 ) . "\t"
               . ( $owner ? $owner[ 'name' ] : $stat[ 'uid' ] ) . ':' . ( $group ? $group[ 'name' ] : $stat[ 'gid' ] ) . "\t"
               . $stat[ 'size' ] . "\t" . date( 'c', $stat[ 'mtime' ] ) . "\n";
    echo "  moved: $path\n";
    $moved++;
}
if ( file_put_contents( "$dest/moved.txt", $manifest ) === false ) {
    echo "Could not write $dest/moved.txt; the moved files are under $dest at their paths under $wwwpath.\n";
    $failed++;
}
umask( $umask );

echo "\n$moved moved" . ( $failed ? ", $failed NOT" : '' ) . ". They are in $dest, listed in its moved.txt.\n"
   . "To put one back: mv $dest/<path> $wwwpath/<path>\n";

echo "\nChecking again:\n";
$whole = list_backups( $wwwpath, $php, $left );
if ( !$left && $whole ) {
    echo "  none is left under $wwwpath\n";
}
exit( !$failed && !$left && $whole ? 0 : 1 );
