<?php

## Backup copies of the LIMS files that hold credentials, inside the web root (ultrascan-tickets#1448).
## Apache's PHP handler runs only names that end in .php, so an editor's or an operator's copy of a
## config file (config.php~, global_config.php.bak, airavata-client-properties.ini.orig) is sent as
## plain text, database passwords and all. uslims_webroot_backups.php moves the copies out of the web
## root, and uslims_upgrade.php step 7 fails on them and installs lims-deny-backups.conf, the Apache
## rule that refuses backup names there.

require_once __DIR__ . "/utility.php";

## Whether a file name is a backup copy of a file that holds credentials: config.php (global_config.php,
## listen-config.php and an instance's <instance>.config.php.legacy-<time> too) or an .ini file. 'served'
## when the web server sends it as plain text, 'executed' when the name still ends in a PHP extension, so
## PHP runs it instead, and '' for any other name, the live files and the shipped .template files
## included. Pure.
##
## A backup name is the file's name with anything after it (~, .bak, .orig, .save, .swp, a date, a
## number, emacs' .~1~), or an editor's autosave (#config.php#) or swap file (.config.php.swp) of one.
## dbinst's tools/check_installation.php has the same rule; keep the two in step.
function webroot_backup_kind( $name ) {
    $name       = (string) $name;
    $credential = 'config\.php|\.ini(?![a-z0-9])';

    if ( preg_match( '/^#(.+)#$/s', $name, $m ) || preg_match( '/^\.(.+)\.sw[a-p]$/is', $name, $m ) ) {
        return preg_match( "/$credential/i", $m[ 1 ] ) ? 'served' : '';
    }
    ## The live file has nothing after its name.
    if ( !preg_match( "/($credential)(.+)$/is", $name, $m ) ) {
        return '';
    }
    if ( strcasecmp( $m[ 2 ], '.template' ) === 0 || strcasecmp( $name, 'config.php.base-overlay-candidate' ) === 0 ) {
        return '';
    }
    return preg_match( '/\.(php|phar|phtml)$/i', $name ) ? 'executed' : 'served';
}

## The find command that lists the candidates under $root, NUL-separated: a superset of the names
## webroot_backup_kind() calls backups. find tells files from directories by the directory entries
## alone, so a web root with a large data directory is scanned without a stat of every file in it. It
## follows no link to a directory, and skips .git directories. Pure.
function webroot_backups_find_command( $root ) {
    return 'find -H ' . escapeshellarg( $root )
         . ' -type d -name .git -prune -o \( -type f -o -type l \)'
         . " \\( -iname '*config.php?*' -o -iname '*.ini?*' -o -name '#*#' -o -iname '.*.sw?' \\) -print0";
}

## The backup copies of credential files under $root that the web server sends as plain text, sorted.
## $errors gets find's complaints (a directory this account cannot read); empty when the scan was whole.
function webroot_credential_backups( $root, &$errors = null ) {
    list( $out, $err, $rc ) = capture( webroot_backups_find_command( $root ) );
    $errors = [];
    if ( $rc !== 0 ) {
        $errors = array_values( array_filter( array_map( 'trim', explode( "\n", $err ) ), 'strlen' ) );
        if ( !$errors ) {
            $errors = [ "find exited with status $rc" ];
        }
    }
    $found = [];
    foreach ( explode( "\0", $out ) as $path ) {
        if ( $path !== '' && webroot_backup_kind( basename( $path ) ) === 'served' && is_file( $path ) ) {
            $found[] = $path;
        }
    }
    sort( $found );
    return $found;
}

## Where uslims_webroot_backups.php puts the copies it moves: a new directory under ~us3/lims/etc,
## named for the time and process. Pure.
function webroot_backups_dir_name( $us3_etc, $time, $pid ) {
    return rtrim( $us3_etc, '/' ) . '/webroot-backups-' . date( 'YmdHis', $time ) . "-pid$pid";
}

## Moves $path, a file under $root, to the same path under $dest, making each directory on the way with
## mode 700. The copy keeps its owner, group, mode and modification time; a symbolic link is moved as the
## link. Null when done, else why not, and then the file is still where it was.
function webroot_backup_move( $path, $root, $dest ) {
    $root = rtrim( $root, '/' );
    if ( strpos( $path, "$root/" ) !== 0 ) {
        return "it is not under $root";
    }
    $relative = substr( $path, strlen( $root ) + 1 );
    $target   = rtrim( $dest, '/' ) . "/$relative";
    if ( file_exists( $target ) || is_link( $target ) ) {
        return "$target already exists";
    }
    $stat = @lstat( $path );
    if ( $stat === false ) {
        return "it is gone";
    }

    $dir = rtrim( $dest, '/' );
    foreach ( array_slice( explode( '/', $relative ), 0, -1 ) as $part ) {
        $dir .= "/$part";
        if ( !is_dir( $dir ) && !( @mkdir( $dir, 0700 ) && chmod( $dir, 0700 ) ) ) {
            return "could not make $dir";
        }
    }

    if ( is_link( $path ) ) {
        $to = readlink( $path );
        if ( $to === false || !@symlink( $to, $target ) ) {
            return "could not make the link $target";
        }
        @lchown( $target, $stat[ 'uid' ] );
        @lchgrp( $target, $stat[ 'gid' ] );
        if ( !@unlink( $path ) ) {
            @unlink( $target );
            return "could not remove the link";
        }
        return null;
    }

    ## On another file system PHP's rename() copies and then removes the original. It sets the owner
    ## and mode, not the time, so all are set again here.
    if ( !@rename( $path, $target ) ) {
        $error = error_get_last();
        if ( file_exists( $path ) && file_exists( $target ) ) {
            @unlink( $target );
        }
        return "could not move it" . ( $error ? ": " . $error[ 'message' ] : '' );
    }
    @chown( $target, $stat[ 'uid' ] );
    @chgrp( $target, $stat[ 'gid' ] );
    @chmod( $target, $stat[ 'mode' ] & 07777 );
    @touch( $target, $stat[ 'mtime' ] );
    clearstatcache();
    if ( file_exists( $path ) ) {
        return "it is still there after the move (a copy is in $target)";
    }
    if ( !is_file( $target ) || filesize( $target ) !== $stat[ 'size' ] ) {
        return "the moved copy $target is not the same size; check it by hand";
    }
    return null;
}

## The Apache conf step 7 installs as lims-deny-backups.conf: refuse names ending in ~, .bak, .orig,
## .save or .swp, or starting or ending with # (editor backups, autosaves and lock files), anywhere under
## the web root, whatever the file holds. Pure.
function webroot_deny_backups_conf( $wwwpath ) {
    return "## Installed by uslims_upgrade.php (ultrascan-tickets#1448). Apache's PHP handler runs only names\n"
         . "## ending in .php, so a backup of a config file (config.php~, global_config.php.bak) would be sent as\n"
         . "## plain text, passwords and all. Refuse every backup name under the web root, whatever it holds.\n"
         . "<Directory \"" . rtrim( $wwwpath, '/' ) . "\">\n"
         . "  <FilesMatch \"(?i)(^#|#$|~$|\\.(bak|orig|save|swp)$)\">\n"
         . "    Require all denied\n"
         . "  </FilesMatch>\n"
         . "</Directory>\n";
}

## An Apache argument without its quotes. Pure.
function apache_unquote( $arg ) {
    $arg = trim( (string) $arg );
    if ( strlen( $arg ) >= 2 && ( $arg[ 0 ] === '"' || $arg[ 0 ] === "'" ) && substr( $arg, -1 ) === $arg[ 0 ] ) {
        return substr( $arg, 1, -1 );
    }
    return $arg;
}

## Whether a <FilesMatch> expression matches the backup names (editors' ~ and # files, .bak, .orig,
## .save, .swp) and no ordinary file. Pure.
function apache_regex_refuses_backups( $regex ) {
    $pattern = "\x01" . $regex . "\x01";
    foreach ( [ 'config.php~', '#config.php#', '#config.php', 'config.php#', 'config.php.bak', 'config.php.orig',
                'config.php.save', '.config.php.swp' ] as $name ) {
        if ( @preg_match( $pattern, $name ) !== 1 ) {
            return false;
        }
    }
    foreach ( [ 'config.php', 'index.php', 'style.css' ] as $name ) {
        if ( @preg_match( $pattern, $name ) !== 0 ) {
            return false;
        }
    }
    return true;
}

## Whether the sections around a rule ($stack, outermost first, [ tag, argument ]) let it apply to
## $web_root: none, or a <Directory> at or above it. <VirtualHost>, <IfModule> and the like are taken to
## apply. Pure.
function apache_sections_cover( array $stack, $web_root ) {
    foreach ( $stack as $section ) {
        list( $tag, $arg ) = $section;
        if ( $tag === 'directory' || $tag === 'directorymatch' ) {
            $arg = apache_unquote( $arg );
            if ( $tag === 'directorymatch' || preg_match( '/^~\s*(.+)$/', $arg, $m ) ) {
                $regex = $tag === 'directorymatch' ? $arg : apache_unquote( $m[ 1 ] );
                if ( @preg_match( "\x01" . $regex . "\x01", $web_root ) !== 1 ) {
                    return false;
                }
                continue;
            }
            $dir = rtrim( $arg, '/' );
            if ( $dir !== '' && $dir !== $web_root && strpos( $web_root . '/', $dir . '/' ) !== 0
                 && !fnmatch( $dir, $web_root, FNM_PATHNAME ) ) {
                return false;
            }
        } elseif ( in_array( $tag, [ 'location', 'locationmatch', 'files', 'filesmatch' ], true ) ) {
            return false;
        }
    }
    return true;
}

## Whether an Apache configuration file refuses the backup names under $web_root: a <FilesMatch> (or
## <Files ~>) section whose expression matches them, holding Require all denied (or 2.2's Deny from
## all), inside no <Directory> that leaves the web root out. dbinst's tools/check_installation.php reads
## Apache's files the same way, to confirm the rule is in force. Pure.
function apache_denies_backup_names( $contents, $web_root ) {
    $text  = preg_replace( '/\\\\\r?\n/', ' ', (string) $contents );
    $stack = [];
    $rule  = null;
    foreach ( preg_split( '/\r?\n/', $text ) as $line ) {
        $line = trim( $line );
        if ( $line === '' || $line[ 0 ] === '#' ) {
            continue;
        }
        if ( preg_match( '#^</\s*[\w:]+\s*>#', $line ) ) {
            $closed = array_pop( $stack );
            if ( $rule !== null && $closed !== null && in_array( $closed[ 0 ], [ 'files', 'filesmatch' ], true ) ) {
                if ( $rule[ 'denied' ] && apache_regex_refuses_backups( $rule[ 'regex' ] )
                     && apache_sections_cover( $stack, $web_root ) ) {
                    return true;
                }
                $rule = null;
            }
            continue;
        }
        if ( preg_match( '#^<\s*([\w:]+)(?:\s+(.*?))?\s*>$#', $line, $m ) ) {
            $tag     = strtolower( $m[ 1 ] );
            $arg     = $m[ 2 ] ?? '';
            $stack[] = [ $tag, $arg ];
            if ( $tag === 'filesmatch' ) {
                $rule = [ 'regex' => apache_unquote( $arg ), 'denied' => false ];
            } elseif ( $tag === 'files' && preg_match( '/^~\s*(.+)$/', trim( $arg ), $f ) ) {
                $rule = [ 'regex' => apache_unquote( $f[ 1 ] ), 'denied' => false ];
            }
            continue;
        }
        if ( $rule !== null && preg_match( '/^(Require\s+all\s+denied|Deny\s+from\s+all)\b/i', $line ) ) {
            $rule[ 'denied' ] = true;
        }
    }
    return false;
}

## The files in httpd -t -D DUMP_INCLUDES output (or apache2ctl's) that refuse the backup names under
## $web_root. Pure but for reading the files.
function apache_files_denying_backups( $dump, $web_root ) {
    $files = [];
    foreach ( explode( "\n", (string) $dump ) as $line ) {
        if ( preg_match( '#^\s*\(\S+\)\s+(/\S+)#', $line, $m )
             && apache_denies_backup_names( @file_get_contents( $m[ 1 ] ), $web_root ) ) {
            $files[] = $m[ 1 ];
        }
    }
    return array_values( array_unique( $files ) );
}

## The path in a failure of dbinst's installation check (installation_check_failures()' "name: detail")
## that names a backup copy of a credential file in the web root, else null. Pure.
function installation_check_backup_path( $failure ) {
    return preg_match( '/^no credential backups in the web root: (.+)$/s', (string) $failure, $m ) ? $m[ 1 ] : null;
}
