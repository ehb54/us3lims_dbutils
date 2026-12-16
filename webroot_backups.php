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
## when the web server sends it as plain text, 'executed' when Apache hands it to PHP instead (see
## webroot_php_runs(); $php and $dir as there), and '' for any other name, the live files and the shipped
## .template files included. Pure.
##
## A backup name is the file's name with anything after it (~, .bak, .orig, .save, .swp, a date, a
## number, emacs' .~1~), or an editor's autosave (#config.php#) or swap file (.config.php.swp) of one.
## dbinst's tools/check_installation.php has the same rule; keep the two in step.
function webroot_backup_kind( $name, $php = null, $dir = '' ) {
    $name       = (string) $name;
    $credential = 'config\.php|\.ini(?![a-z0-9])';

    if ( preg_match( '/^#(.+)#$/s', $name, $m ) || preg_match( '/^\.(.+)\.sw[a-p]$/is', $name, $m ) ) {
        if ( !preg_match( "/$credential/i", $m[ 1 ] ) ) {
            return '';
        }
    } elseif ( !preg_match( "/($credential)(.+)$/is", $name, $m ) ) {
        ## The live file has nothing after its name.
        return '';
    } elseif ( strcasecmp( $m[ 2 ], '.template' ) === 0 || strcasecmp( $name, 'config.php.base-overlay-candidate' ) === 0 ) {
        return '';
    }
    return webroot_php_runs( $name, $php, $dir ) ? 'executed' : 'served';
}

## Whether Apache hands a file named $name in directory $dir to PHP rather than sending it: one of the
## PHP handler sections in $php (apache_backup_facts()' 'php') matches the name and applies to $dir.
## Where Apache's configuration could not be read ($php null), only a name that ends in .php: every PHP
## handler covers those (RHEL's php.conf \.(php|phar)$, Debian's \.ph(ar|p|tml)$, an FPM pool's \.php$),
## and Apache's expressions are case-sensitive. Pure.
function webroot_php_runs( $name, $php, $dir ) {
    if ( $php === null ) {
        return (bool) preg_match( '/\.php$/', $name );
    }
    foreach ( $php as $handler ) {
        list( $regex, $dirs ) = $handler;
        if ( @preg_match( "\x01" . $regex . "\x01", $name ) === 1 && apache_dirs_cover( $dirs, $dir ) ) {
            return true;
        }
    }
    return false;
}

## The find command that lists under $root, NUL-separated, each symbolic link as l<path> and each
## candidate file as f<path>, a superset of the names webroot_backup_kind() calls backups. find tells
## files from directories by the directory entries alone, so a web root with a large data directory is
## scanned without a stat of every file in it. It skips .git directories. Pure.
function webroot_backups_find_command( $root ) {
    return 'find -H ' . escapeshellarg( $root )
         . " -type d -name .git -prune -o -type l -printf 'l%p\\0' -o -type f"
         . " \\( -iname '*config.php?*' -o -iname '*.ini?*' -o -name '#*#' -o -iname '.*.sw?' \\) -printf 'f%p\\0'";
}

## Whether $path is $dir or under it. Pure.
function webroot_path_within( $path, $dir ) {
    return $path === $dir || strpos( $path, rtrim( $dir, '/' ) . '/' ) === 0;
}

## The backup copies of credential files that the web server sends as plain text from $root, sorted, each
## at the path it is served from. Apache follows a symbolic link to a directory, so the scan does too: the
## directory it leads to is scanned as part of the web root, unless it holds the web root itself (a link
## to / or to a parent), which is reported instead. $extra are more directories to scan as served (the
## common directory), once all that the web root leads to has been. A file reached at more than one path
## is listed once, at its path under $root where it has one. $php is the PHP handler, as
## webroot_backup_kind() takes it. $errors gets what kept the scan from being whole: find's complaints (a
## directory this account cannot read) and links not followed; empty when it was whole.
function webroot_credential_backups( $root, &$errors = null, $php = null, array $extra = [] ) {
    $scan = [ 'root' => rtrim( $root, '/' ), 'top' => realpath( $root ), 'php' => $php, 'queue' => [ rtrim( $root, '/' ) ],
              'scanned' => [], 'found' => [], 'errors' => [] ];
    $later = [];
    foreach ( $extra as $dir ) {
        if ( file_exists( $dir ) ) {
            $later[] = rtrim( $dir, '/' );
        }
    }
    while ( $scan[ 'queue' ] || $later ) {
        $dir = $scan[ 'queue' ] ? array_shift( $scan[ 'queue' ] ) : array_shift( $later );
        if ( webroot_scan_wanted( $scan, $dir ) ) {
            webroot_scan_dir( $scan, $dir );
        }
    }
    $errors = $scan[ 'errors' ];
    $found  = array_map( function ( $rank ) {
        return substr( $rank, 1 );
    }, array_values( $scan[ 'found' ] ) );
    sort( $found );
    return $found;
}

## Whether webroot_credential_backups() scans $dir: not when it is in a directory already scanned, nor when
## it holds the web root (an error then), nor past 100 directories (an error too).
function webroot_scan_wanted( array &$scan, $dir ) {
    $real = realpath( $dir );
    if ( $real === false ) {
        $scan[ 'errors' ][] = "$dir could not be resolved";
        return false;
    }
    foreach ( $scan[ 'scanned' ] as $done ) {
        if ( webroot_path_within( $real, $done ) ) {
            return false;
        }
    }
    if ( $scan[ 'top' ] !== false && $real !== $scan[ 'top' ] && webroot_path_within( $scan[ 'top' ], $real ) ) {
        $scan[ 'errors' ][] = "$dir leads to $real, which holds the web root; not scanned";
        return false;
    }
    if ( count( $scan[ 'scanned' ] ) >= 100 ) {
        $scan[ 'errors' ][] = "more than 100 linked directories; $dir not scanned";
        return false;
    }
    $scan[ 'scanned' ][] = $real;
    return true;
}

## webroot_credential_backups() for one directory: its copies into 'found', keyed by the real directory and
## the name, its links to directories onto 'queue'.
function webroot_scan_dir( array &$scan, $dir ) {
    list( $out, $err, $rc ) = capture( webroot_backups_find_command( $dir ) );
    if ( $rc !== 0 ) {
        $lines = array_values( array_filter( array_map( 'trim', explode( "\n", $err ) ), 'strlen' ) );
        $scan[ 'errors' ] = array_merge( $scan[ 'errors' ], $lines ? $lines : [ "find exited with status $rc" ] );
    }
    foreach ( explode( "\0", $out ) as $entry ) {
        $path = substr( $entry, 1 );
        if ( $entry === '' ) {
            continue;
        }
        if ( $entry[ 0 ] === 'l' && is_dir( $path ) ) {
            $scan[ 'queue' ][] = $path;
            continue;
        }
        if ( webroot_backup_kind( basename( $path ), $scan[ 'php' ], dirname( $path ) ) !== 'served' || !is_file( $path ) ) {
            continue;
        }
        ## Named by its path under the web root where it has one, so that every scan names it alike
        $key  = realpath( dirname( $path ) ) . '/' . basename( $path );
        $rank = ( webroot_path_within( $path, $scan[ 'root' ] ) ? '0' : '1' ) . $path;
        if ( !isset( $scan[ 'found' ][ $key ] ) || strcmp( $rank, $scan[ 'found' ][ $key ] ) < 0 ) {
            $scan[ 'found' ][ $key ] = $rank;
        }
    }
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
        ## PHP has no lutimes(); GNU touch -h sets the link's own time.
        capture( 'touch -h -d @' . (int) $stat[ 'mtime' ] . ' -- ' . escapeshellarg( $target ) );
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

## The expression of the general backup rule: names ending in ~, .bak, .orig, .save or .swp, or starting
## or ending with # (editor backups, autosaves and lock files), in any case, whatever the file holds. The
## only rule that counts as covering the web root (apache_regex_is_general()). dbinst's
## tools/check_installation.php knows the same one; keep the two in step. Pure.
function webroot_deny_backups_regex() {
    return '(?i)(^#|#$|~$|\.(bak|orig|save|swp)$)';
}

## The Apache conf step 7 installs as lims-deny-backups.conf: refuse every name the general backup rule
## matches, anywhere under the web root. Pure.
function webroot_deny_backups_conf( $wwwpath ) {
    return "## Installed by uslims_upgrade.php (ultrascan-tickets#1448). Apache's PHP handler runs only names\n"
         . "## ending in .php, so a backup of a config file (config.php~, global_config.php.bak) would be sent as\n"
         . "## plain text, passwords and all. Refuse every backup name under the web root, whatever it holds.\n"
         . "<Directory \"" . rtrim( $wwwpath, '/' ) . "\">\n"
         . "  <FilesMatch \"" . webroot_deny_backups_regex() . "\">\n"
         . "    Require all denied\n"
         . "  </FilesMatch>\n"
         . "</Directory>\n";
}

## ------------------------------------------------------------------ Apache's configuration

## An Apache argument without its quotes. Pure.
function apache_unquote( $arg ) {
    $arg = trim( (string) $arg );
    if ( strlen( $arg ) >= 2 && ( $arg[ 0 ] === '"' || $arg[ 0 ] === "'" ) && substr( $arg, -1 ) === $arg[ 0 ] ) {
        return substr( $arg, 1, -1 );
    }
    return $arg;
}

## Whether a <FilesMatch> expression is the general backup rule, webroot_deny_backups_regex(). No probe of
## names can show that another expression covers every backup name: one limited to config.php's names
## passes any probe built on config.php and leaves airavata-client-properties.ini.bak served. So any other
## expression is coverage that cannot be established, and does not count. Pure.
function apache_regex_is_general( $regex ) {
    return $regex === webroot_deny_backups_regex();
}

## Whether a <FilesMatch> expression looks like a backup rule: it refuses config.php~ and no ordinary
## file. Such a rule that is not the general one is named, as not counting (apache_deny_limits()). Pure.
function apache_regex_names_backups( $regex ) {
    $pattern = "\x01" . $regex . "\x01";
    if ( @preg_match( $pattern, 'config.php~' ) !== 1 ) {
        return false;
    }
    foreach ( [ 'config.php', 'index.php', 'style.css' ] as $name ) {
        if ( @preg_match( $pattern, $name ) !== 0 ) {
            return false;
        }
    }
    return true;
}

## The files Apache reads, from httpd -t -D DUMP_INCLUDES (or apache2ctl's): [ path, line, children ]
## each, in its order, where line is the line of the including file that read it and children are the
## indexes of the files it includes. The first is the main configuration file. Pure.
function apache_include_tree( $dump ) {
    $nodes  = [];
    $parent = [];   ## [ depth, index ] of each file the next ones may be included from
    foreach ( explode( "\n", (string) $dump ) as $line ) {
        if ( !preg_match( '#^( *)\((\*|\d+)\) (/.*?)\s*$#', $line, $m ) ) {
            continue;
        }
        $depth = strlen( $m[ 1 ] );
        while ( $parent && end( $parent )[ 0 ] >= $depth ) {
            array_pop( $parent );
        }
        $index   = count( $nodes );
        $nodes[] = [ 'path' => $m[ 3 ], 'line' => $m[ 2 ] === '*' ? 0 : (int) $m[ 2 ], 'children' => [] ];
        if ( $parent ) {
            $nodes[ end( $parent )[ 1 ] ][ 'children' ][] = $index;
        } elseif ( $index > 0 ) {
            $nodes[ 0 ][ 'children' ][] = $index;
        }
        $parent[] = [ $depth, $index ];
    }
    return $nodes;
}

## The <FilesMatch> and <Files ~> sections in the files Apache reads, read in its order through the
## include tree, so that a file included inside a <VirtualHost> is read as part of it. Each: the file,
## its expression, the directives directly inside it, whether another section is nested in it, and the
## sections around it, outermost first, each [ tag in lower case, argument, tag as written ]. $unread
## gets the files that could not be read; what they include is read as inside an unknown section. Pure
## but for reading the files.
function apache_files_sections( $includes_dump, &$unread = null ) {
    $unread   = [];
    $sections = [];
    $nodes    = apache_include_tree( $includes_dump );
    if ( $nodes ) {
        apache_read_sections( $nodes, 0, [], $sections, $unread );
    }
    return $sections;
}

## apache_files_sections() for file $index of the tree, inside the sections $stack. Pure but for reading
## the file.
function apache_read_sections( array $nodes, $index, array $stack, array &$sections, array &$unread ) {
    $node     = $nodes[ $index ];
    $contents = @file_get_contents( $node[ 'path' ] );
    if ( $contents === false ) {
        $unread[] = $node[ 'path' ];
        $stack[]  = [ 'unread', $node[ 'path' ], '' ];
        foreach ( $node[ 'children' ] as $child ) {
            apache_read_sections( $nodes, $child, $stack, $sections, $unread );
        }
        return;
    }
    $children = [];
    foreach ( $node[ 'children' ] as $child ) {
        $children[ $nodes[ $child ][ 'line' ] ][] = $child;
    }
    foreach ( apache_logical_lines( $contents ) as $logical ) {
        list( $first, $last, $line ) = $logical;
        apache_read_line( $line, $node[ 'path' ], $stack, $sections );
        ## What an Include on this line read, inside the sections open here
        for ( $at = $first; $at <= $last; $at++ ) {
            foreach ( $children[ $at ] ?? [] as $child ) {
                apache_read_sections( $nodes, $child, $stack, $sections, $unread );
            }
            unset( $children[ $at ] );
        }
    }
    ## An include the file's lines did not place
    foreach ( $children as $list ) {
        foreach ( $list as $child ) {
            apache_read_sections( $nodes, $child, $stack, $sections, $unread );
        }
    }
}

## A configuration file's directives: [ first line, last line, text ] each, a line ending in \ going on in
## the next (Apache numbers a directive by its last line), without comments and blank lines. Pure.
function apache_logical_lines( $contents ) {
    $lines   = preg_split( '/\r?\n/', (string) $contents );
    $count   = count( $lines );
    $logical = [];
    $k       = 0;
    while ( $k < $count ) {
        $first = $k + 1;
        $line  = $lines[ $k ];
        $k++;
        while ( substr( $line, -1 ) === '\\' && $k < $count ) {
            $line = substr( $line, 0, -1 ) . ' ' . $lines[ $k ];
            $k++;
        }
        $line = trim( $line );
        if ( $line !== '' && $line[ 0 ] !== '#' ) {
            $logical[] = [ $first, $k, $line ];
        }
    }
    return $logical;
}

## One directive of file $path for apache_read_sections(): a section opened or closed on $stack, a
## <FilesMatch> or <Files ~> added to $sections, or a directive added to the one it is directly in. Pure.
function apache_read_line( $line, $path, array &$stack, array &$sections ) {
    $open = end( $stack );
    $in   = ( $open !== false && isset( $open[ 3 ] ) ) ? $open[ 3 ] : null;
    if ( preg_match( '#^</\s*[\w:]+\s*>#', $line ) ) {
        array_pop( $stack );
        return;
    }
    if ( !preg_match( '#^<\s*([\w:]+)(?:\s+(.*?))?\s*>$#', $line, $m ) ) {
        if ( $in !== null ) {
            $sections[ $in ][ 'directives' ][] = $line;
        }
        return;
    }
    if ( $in !== null ) {
        $sections[ $in ][ 'nested' ] = true;
    }
    $tag   = strtolower( $m[ 1 ] );
    $arg   = $m[ 2 ] ?? '';
    $entry = [ $tag, $arg, $m[ 1 ] ];
    $regex = null;
    if ( $tag === 'filesmatch' ) {
        $regex = apache_unquote( $arg );
    } elseif ( $tag === 'files' && preg_match( '/^~\s*(.+)$/', trim( $arg ), $f ) ) {
        $regex = apache_unquote( $f[ 1 ] );
    }
    if ( $regex !== null ) {
        $entry[ 3 ]  = count( $sections );
        $sections[] = [ 'file' => $path, 'regex' => $regex, 'directives' => [], 'nested' => false, 'stack' => $stack ];
    }
    $stack[] = $entry;
}

## The modules httpd -t -D DUMP_MODULES lists as loaded (rewrite_module, ...). Pure.
function apache_loaded_modules( $dump ) {
    preg_match_all( '/^\s*(\w+_module)\s+\((?:static|shared)\)/m', (string) $dump, $m );
    return $m[ 1 ];
}

## Whether <IfModule $arg> holds: the module, by its name (ssl_module) or its source file's (mod_ssl.c),
## is loaded, or with ! is not. Pure.
function apache_ifmodule_holds( $arg, array $modules ) {
    $name = apache_unquote( $arg );
    $not  = substr( $name, 0, 1 ) === '!';
    $name = ltrim( $not ? substr( $name, 1 ) : $name );
    if ( preg_match( '/^mod_(\w+)\.c$/', $name, $m ) ) {
        $name = $m[ 1 ] . '_module';
    } elseif ( preg_match( '/^(prefork|worker|event)\.c$/', $name, $m ) ) {
        $name = 'mpm_' . $m[ 1 ] . '_module';
    } elseif ( $name === 'core.c' ) {
        $name = 'core_module';
    } elseif ( $name === 'http_core.c' ) {
        $name = 'http_module';
    }
    return in_array( $name, $modules, true ) !== $not;
}

## Where the sections around a rule ($stack, as apache_files_sections() gives it) let it apply: [ the
## <Directory> and <DirectoryMatch> sections among them, as [ tag, argument ], which apache_dirs_cover()
## checks for a given directory; why it does not apply to every request for a file there, '' when it
## does ]. Besides those, only an <IfModule> that holds leaves a rule in force for every request: a
## <VirtualHost> confines it to that virtual host, <If>, <Location> and the like to some requests, and
## <IfDefine> and <IfVersion> depend on how Apache is started. $modules null: <IfModule> is not known.
## Pure.
function apache_scope( array $stack, $modules ) {
    $dirs = [];
    foreach ( $stack as $section ) {
        list( $tag, $arg, $written ) = $section;
        if ( $tag === 'directory' || $tag === 'directorymatch' ) {
            $dirs[] = [ $tag, $arg ];
        } elseif ( $tag === 'unread' ) {
            return [ $dirs, "included from $arg, which could not be read" ];
        } elseif ( $tag !== 'ifmodule' || $modules === null || !apache_ifmodule_holds( $arg, $modules ) ) {
            return [ $dirs, "inside <$written" . ( $arg === '' ? '' : " $arg" ) . ">" ];
        }
    }
    return [ $dirs, '' ];
}

## Whether <Directory> and <DirectoryMatch> sections ($dirs, as apache_scope() gives them) all apply to
## the files in directory $dir; with $tree, in every directory under it too. A <Directory> applies at and
## below its path; a regular expression is tried on the directory's path (and, for $tree, on one below
## it). Pure.
function apache_dirs_cover( array $dirs, $dir, $tree = false ) {
    $dir = rtrim( $dir, '/' );
    foreach ( $dirs as $section ) {
        list( $tag, $arg ) = $section;
        $arg = apache_unquote( $arg );
        if ( $tag === 'directorymatch' || preg_match( '/^~\s*(.+)$/', $arg, $m ) ) {
            $regex = $tag === 'directorymatch' ? $arg : apache_unquote( $m[ 1 ] );
            foreach ( $tree ? [ "$dir/", "$dir/a/b/" ] : [ "$dir/" ] as $path ) {
                if ( @preg_match( "\x01" . $regex . "\x01", $path ) !== 1 ) {
                    return false;
                }
            }
            continue;
        }
        $at = rtrim( $arg, '/' );
        if ( $at === '' ) {
            continue;
        }
        for ( $path = $dir; $path !== $at && !fnmatch( $at, $path, FNM_PATHNAME ); $path = dirname( $path ) ) {
            if ( $path === '/' || $path === '.' || $path === '' ) {
                return false;
            }
        }
    }
    return true;
}

## What Apache's configuration does with backup names and with PHP, from the sections
## apache_files_sections() read and the loaded modules ($modules null when not known):
##   'deny' [ file, dirs, why, general ] for each rule that refuses backup names: Require all denied (or
##          2.2's Deny from all) and nothing that lets another request in, directly in a <FilesMatch> (or
##          <Files ~>) whose expression looks like a backup rule; dirs and why as apache_scope() gives them,
##          general whether the expression is the general rule
##   'php'  [ expression, dirs ] for each section that hands the files it matches to PHP (SetHandler
##          application/x-httpd-php, or an FPM pool's proxy:...fcgi://) in every request there; a handler
##          set with AddHandler or AddType is not read, so it never makes a copy count as run by PHP
## Pure.
function apache_backup_facts( array $sections, $modules ) {
    $facts = [ 'deny' => [], 'php' => [] ];
    foreach ( $sections as $section ) {
        if ( $section[ 'nested' ] ) {
            continue;
        }
        list( $dirs, $why ) = apache_scope( $section[ 'stack' ], $modules );
        $denied   = false;
        $let_in   = false;
        $handlers = [];
        foreach ( $section[ 'directives' ] as $line ) {
            if ( preg_match( '/^(Require\s+all\s+denied|Deny\s+from\s+all)\s*$/i', $line ) ) {
                $denied = true;
            } elseif ( preg_match( '/^(Require|Allow|Satisfy)\b/i', $line ) ) {
                $let_in = true;
            } elseif ( preg_match( '/^SetHandler\s+(.+)$/i', $line, $m ) ) {
                $handlers[] = apache_unquote( $m[ 1 ] );
            }
        }
        if ( $denied && !$let_in && apache_regex_names_backups( $section[ 'regex' ] ) ) {
            $facts[ 'deny' ][] = [ $section[ 'file' ], $dirs, $why, apache_regex_is_general( $section[ 'regex' ] ) ];
        }
        $handler = end( $handlers );
        if ( $why === '' && $handler !== false
             && preg_match( '#^(application/x-httpd-php|proxy:.*fcgi://.*)$#i', $handler ) ) {
            $facts[ 'php' ][] = [ $section[ 'regex' ], $dirs ];
        }
    }
    return $facts;
}

## The files with the general rule for every request for a file under $web_root. Pure.
function apache_denying_files( array $facts, $web_root ) {
    $files = [];
    foreach ( $facts[ 'deny' ] as $rule ) {
        if ( $rule[ 3 ] && $rule[ 2 ] === '' && apache_dirs_cover( $rule[ 1 ], $web_root, true ) ) {
            $files[] = $rule[ 0 ];
        }
    }
    return array_values( array_unique( $files ) );
}

## For each other rule that refuses backup names, why it does not count for $web_root: "<file> refuses
## them only inside <VirtualHost *:443>", or that its expression is not the general one. Pure.
function apache_deny_limits( array $facts, $web_root ) {
    $limits = [];
    foreach ( $facts[ 'deny' ] as $rule ) {
        list( $file, $dirs, $why, $general ) = $rule;
        if ( !$general ) {
            $limits[] = "$file refuses only the names its own expression matches, so it does not count; only "
                      . webroot_deny_backups_regex() . " does";
        } elseif ( $why !== '' ) {
            $limits[] = "$file refuses them only $why";
        } elseif ( !apache_dirs_cover( $dirs, $web_root, true ) ) {
            $limits[] = "$file refuses them only in directories that leave part of $web_root out";
        }
    }
    return array_values( array_unique( $limits ) );
}

## Apache's configuration, read with $command (httpd or apache2ctl): [ apache_backup_facts() with
## 'unread' (files that could not be read) added, or null when it could not be read; why not ].
function apache_read_facts( $command ) {
    list( $includes, $err, $rc ) = capture( "$command -t -D DUMP_INCLUDES" );
    if ( $rc !== 0 ) {
        return [ null, trim( $err !== '' ? $err : $includes ) ];
    }
    list( $modules, , $rc ) = capture( "$command -t -D DUMP_MODULES" );
    $sections = apache_files_sections( $includes, $unread );
    $facts    = apache_backup_facts( $sections, $rc === 0 ? apache_loaded_modules( $modules ) : null );
    $facts[ 'unread' ] = $unread;
    return [ $facts, '' ];
}

## Why Apache, as $command reads its configuration now, does not apply the general rule in $conf to every
## request for a file under $web_root: '' when it does, through $conf or a link to it (Debian's
## conf-enabled). For step 7, after it installs lims-deny-backups.conf.
function apache_conf_in_force( $command, $conf, $web_root ) {
    list( $facts, $why ) = apache_read_facts( $command );
    if ( $facts === null ) {
        return "Apache's configuration could not be read: " . strtok( $why . "\n", "\n" );
    }
    $want   = realpath( $conf );
    $reason = "Apache does not load it";
    foreach ( $facts[ 'deny' ] as $rule ) {
        list( $file, $dirs, $why, $general ) = $rule;
        if ( $want === false || realpath( $file ) !== $want ) {
            continue;
        }
        if ( $general && $why === '' && apache_dirs_cover( $dirs, $web_root, true ) ) {
            return '';
        }
        $reason = $why !== '' ? "Apache reads it only $why" : "its rule does not cover every directory under $web_root";
    }
    return $reason;
}

## The path in a failure of dbinst's installation check (installation_check_failures()' "name: detail")
## that names a backup copy of a credential file in the web root, else null. Pure.
function installation_check_backup_path( $failure ) {
    return preg_match( '/^no credential backups in the web root: (.+)$/s', (string) $failure, $m ) ? $m[ 1 ] : null;
}
