<?php

# user defines

$us3bin         = "/home/us3/lims/bin";
$listenconfig   = "$us3bin/listen-config.php";
$wwwpath        = "/srv/www/htdocs";
$configroot     = "/home/us3/lims/etc/config";

// A migrated instance's config.php is a generated shim; its values live in an overlay
function instance_overlay( $instpath, $k ) {
    global $configroot;
    $contents = @file_get_contents( $instpath );
    return ( $contents !== false && strpos( $contents, 'us3_dbinst_config_bootstrap' ) !== false )
        ? "$configroot/instances/$k.php" : null;
}

// The value a config file returns, read once per path. include_once is not
// usable here: it returns true rather than the value when something else in the
// process has already included the file.
function returned_config( $path ) {
    static $cache = [];
    if ( !array_key_exists( $path, $cache ) ) {
        $cache[ $path ] = is_readable( $path ) ? include $path : false; // NOSONAR include_once returns true, not the value, once the file is loaded
    }
    return $cache[ $path ];
}

// The newest dbinst base config. Sorted by version number: a plain sort puts
// v10 before v9.
function base_config_path() {
    global $configroot;
    $bases = glob( "$configroot/dbinst-base.v*.php" );
    if ( !$bases ) {
        return null;
    }
    usort( $bases, function ( $a, $b ) {
        $va = preg_match( '/\.v(\d+)\.php$/', $a, $m ) ? (int) $m[ 1 ] : 0;
        $vb = preg_match( '/\.v(\d+)\.php$/', $b, $m ) ? (int) $m[ 1 ] : 0;
        return $va === $vb ? strcmp( $a, $b ) : $va - $vb;
    } );
    return end( $bases );
}

function base_class_dir() {
    $path = base_config_path();
    if ( $path === null ) {
        return '';
    }
    $base = returned_config( $path );
    if ( !is_array( $base ) || !isset( $base[ 'values' ][ 'class_dir' ] ) ) {
        global $warnings;
        $warnings .= "WARNING: could not read class_dir from $path\n";
        return '';
    }
    return $base[ 'values' ][ 'class_dir' ];
}
$srvconfig      = "$wwwpath/uslims3/config.php";
$httpdconfigdir = "/etc/httpd/conf.d";

$ssl_self_dir   = "/etc/httpd/ssl";
$ssl_self_key   = "self-priv.key";
$ssl_self_cert  = "self-cert.key";
$ssl_self_csr   = "self-csr.key";
$www_uslims     = "/srv/www/htdocs/uslims3";
    
# end user defines

# developer defines

$logging_level = 2;

# end of developer defines

$self = __FILE__;
$cwd  = getcwd();

require "utility.php";
    
$notes = <<<__EOD
usage: $self {options} {remote_config_file}

list and change domain name info

Options

--help                           : print this information and exit

--change old_domain new_domain   : display last update time information
--redirect domain                : setup redirects for these domains (can be specified multiple times)

__EOD;

$u_argv = $argv;
array_shift( $u_argv ); # first element is program name

$new_domain_processing = false;
$redirects             = [];

while( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    switch( $u_argv[ 0 ] ) {
        case "--help": {
            echo $notes;
            exit;
        }
        case "--change": {
            array_shift( $u_argv );
            if ( count( $u_argv ) < 2 ) {
                echo "$self: --change option requires two domain names\n";
                exit(-1);
            }
            $new_domain_processing = true;
            $old_domain = array_shift( $u_argv );
            $new_domain = array_shift( $u_argv );
            if ( $old_domain == $new_domain ) {
                echo "$self: --change old domain can not be the same as new domain\n";
                exit(-1);
            }
            break;
        }
        case "--redirect": {
            array_shift( $u_argv );
            if ( count( $u_argv ) < 1 ) {
                echo "$self: --redirect option requires a domain name\n";
                exit(-1);
            }
            $redirects[] = array_shift( $u_argv );
            break;
        }
      default:
        error_exit( "\nUnknown option '$u_argv[0]'\n\n$notes" );
    }        
}

if ( count( $u_argv ) > 1 ) {
    echo $notes;
    exit;
}

$config_file = "db_config.php";
if ( count( $u_argv ) == 1 ) {
    $use_config_file = $u_argv[ 0 ];
} else {
    $use_config_file = $config_file;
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

$errors = "";
if ( !isset( $server_admin ) ) {
    $errors .= "\$server_admin must be set in $use_config_file\n";
}
if ( !isset( $self_signed_certs ) ) {
    $errors .= "\$self_signed_certs must be set in $use_config_file\n";
}
if ( ( $new_domain_processing || count( $redirects ) ) && !is_admin( false, "us3" ) ) {
    $errors .= "you must run this as user us3";
}

if ( strlen( $errors ) ) {
    error_exit( $errors );
}

$db_handle = mysqli_connect( $dbhost, $user, $passwd, "" );
if ( !$db_handle ) {
    write_logl( "could not connect to mysql: $dbhost, $user exiting\n" );
    exit(-1);
}


# main

# hostname check

$hostname = trim( run_cmd( 'hostname' ) );

echoline();
echo "system hostname '$hostname'\n";
echoline();


# metadata hosts check

$uniqhosts = [];
$meta_dbs  = [];

$res = db_obj_result( $db_handle, "select dbname, dbhost, limshost, status from newus3.metadata where status='completed'", True );
while( $row = mysqli_fetch_array($res) ) {
    #    debug_json( "row", $row );
    $dbname   = $row['dbname'];
    $dbhost   = $row['dbhost'];
    $limshost = $row['limshost'];
    if ( !isset( $uniqhosts[ $dbhost ] ) ) {
        $uniqhosts[ $dbhost ] = 1;
    }
    if ( $dbhost != $limshost ) {
        $warnings .= "WARNING: dbhost/limshost mismatch in metadata: dbname '$dbname' dbhost '$dbhost' limshost '$limshost'\n";
        if ( !isset( $uniqhosts[ $limshost ] ) ) {
            $uniqhosts[ $limshost ] = 1;
        }
    }
    $meta_dbs[ $dbname ] = 1;
}

flush_warnings();

echo count( $uniqhosts ) . " unique host name(s) from completed metadata: " . implode( ' ', array_keys( $uniqhosts ) ) . "\n";
echoline();

$host_accepted = $hostname;
if ( count( $uniqhosts ) != 1 ) {
    $host_accepted = array_keys( $uniqhosts )[0];
    $warnings .= "WARNING: more than one host defined in completed metadata, assuming the first found is correct\n";
} else {
    $host_accepted = array_keys( $uniqhosts )[0];
    if ( !isset( $uniqhosts[ $hostname ] ) ) {
        $warnings .= "WARNING: metadata hostname does not match system hostname\n";
    }
}

flush_warnings();
# check dbs

$mysql_dbs = array_fill_keys( existing_dbs(), 1 );

## Each database's docroot comes from the instance inventory, not from its name.
$inventory = lims_instance_inventory( $wwwpath, dirname( $configroot, 3 ), $use_config_file );
foreach ( $inventory[ 'notes' ] as $note ) {
    echo "NOTE: $note\n";
}
foreach ( $inventory[ 'errors' ] as $error ) {
    $warnings .= "WARNING: instance inventory: $error\n";
}
$instance_label = [];
foreach ( $inventory[ 'configs' ] as $label => $cfg ) {
    $instance_label[ $cfg[ 'dbname' ] ] = $label;
}
## A single-instance root is uslims3/config.php itself, checked and updated as $srvconfig.
$single_instance = array_search( 'default', $instance_label, true );
flush_warnings();

# make sure they match
foreach ( $meta_dbs as $k => $v ) {
    if ( !isset( $mysql_dbs[ $k ] ) ) {
        $warnings .= "WARNING: db $k is present in completed metadata but does not exist as a mysql db\n";
    }
}

foreach ( $mysql_dbs as $k => $v ) {
    if ( !isset( $meta_dbs[ $k ] ) ) {
        $warnings .= "WARNING: db $k is a mysql db but not present in completed metadata\n";
    }
}

flush_warnings( "OK: All completed metadata dbs match existing mysql dbs" );

# check names in variables

## listen-config hostname check

$check_names[ "$listenconfig: \$servhost"  ] = trim( run_cmd( "grep -e '^\s*\$servhost\s*=' $listenconfig | tail -1 | awk -F\\\" '{ print \$2 }'" ) );
$check_names[ "$listenconfig: \$host_name" ] = trim( run_cmd( "grep -e '^\s*\$host_name\s*=' $listenconfig  | tail -1 | awk -F\\\" '{ print \$2 }'" ) );

## check config.php
$class_dirs = [];

$check_names[ "$srvconfig: \$org_site"     ] = trim( run_cmd( "grep -e '^\s*\$org_site\s*=' $srvconfig  | tail -1 | awk -F\\' '{ print \$2 }'" ) );
foreach ( $mysql_dbs as $db => $v ) {
    if ( $db === $single_instance ) {
        continue;
    }
    if ( !isset( $instance_label[ $db ] ) ) {
        $warnings .= "WARNING: db $db has no readable instance config under $wwwpath/uslims3; its config is not checked\n";
        continue;
    }
    $k        = $instance_label[ $db ];
    $instpath = $inventory[ 'dirs' ][ $k ] . '/config.php';
    $tmp_key  = "$instpath: \$org_site";
    if ( $overlay = instance_overlay( $instpath, $k ) ) {
        $contract = returned_config( $overlay );
        if ( !is_array( $contract ) || !isset( $contract[ 'values' ][ 'org_site' ] ) ) {
            $warnings .= "WARNING: could not read \$org_site from $overlay\n";
        }
        $check_names[ $tmp_key ] = is_array( $contract ) ? ( $contract[ 'values' ][ 'org_site' ] ?? '' ) : '';
        $class_dirs [ $tmp_key ] = base_class_dir();
    } else {
        $check_names[ $tmp_key ] = trim( run_cmd( "grep -e '^\s*\$org_site\s*=' $instpath  | tail -1 | awk -F\\' '{ print \$2 }'" ) );
        $class_dirs [ $tmp_key ] = trim( run_cmd( "grep -e '^\s*\$class_dir\s*=' $instpath  | tail -1 | awk -F\\' '{ print \$2 }'" ) );
    }
    if ( !preg_match( "/\/$k\$/", $check_names[ $tmp_key ] ) ) {
        $warnings .= "WARNING: $tmp_key does not end with the expected extension '\/$k'\n";
    }
    $check_names[ $tmp_key ] = preg_replace( "/\/$k\$/", "", $check_names[ $tmp_key ] );
}    

{
    $k = "uslims3_newlims";
    $instpath = "$wwwpath/uslims3/$k/config.php";
    $tmp_key  = "$instpath: \$org_site";
    $check_names[ $tmp_key ] = trim( run_cmd( "grep -e '^\s*\$org_site\s*=' $instpath  | tail -1 | awk -F\\' '{ print \$2 }'" ) );
    $class_dirs [ $tmp_key ] = trim( run_cmd( "grep -e '^\s*\$class_dir\s*=' $instpath  | tail -1 | awk -F\\' '{ print \$2 }'" ) );
    if ( !preg_match( "/\/$k\$/", $check_names[ $tmp_key ] ) ) {
        $warnings .= "WARNING: $tmp_key does not end with the expected extension '\/$k'\n";
    }
    $check_names[ $tmp_key ] = preg_replace( "/\/$k\$/", "", $check_names[ $tmp_key ] );
}    

## list class dirs
if ( count( array_unique( $class_dirs ) ) == 1 ) {
    echo "OK: All instance \$class_dirs match and have value " . array_shift( $class_dirs ) . "\n";
} else {
    echoline();
    foreach ( $class_dirs as $k => $v ) {
        echo "$k class dir $v\n";
    }
    echoline();
}

## validate $check_names

foreach ( $check_names as $k => $v ) {
    if ( $v != $host_accepted ) {
        $warnings .= "WARNING: $k value '$v' is not equal to our accepted host '$host_accepted'\n";
    }
}
flush_warnings( "OK: All config variables match our accepted host '$host_accepted'" );

# check httpd configs

$http_configs  = explode( "\n", trim( run_cmd( "cd $httpdconfigdir && find * -maxdepth 0 -name 'http-*conf'"  ) ) );
$https_configs = explode( "\n", trim( run_cmd( "cd $httpdconfigdir && find * -maxdepth 0 -name 'https-*conf'" ) ) );

$httpd_http_names  = [];
$httpd_https_names = [];

foreach ( $http_configs as $v ) {
    preg_match( '/^http-(.*).conf$/', $v, $matches );
    if ( count( $matches ) != 2 ) {
        $warnings .= "WARNING: $httpdconfigdir: could not find any domain name matching http-*conf\n";
    } else {
        $httpd_http_names[] = $matches[1];
    }
}

foreach ( $https_configs as $v ) {
    preg_match( '/^https-(.*).conf$/', $v, $matches );
    if ( count( $matches ) != 2 ) {
        $warnings .= "WARNING: $httpdconfigdir: could not find any domain name matching https-*conf\n";
    } else {
        $httpd_https_names[] = $matches[1];
    }
}

$httpd_domain_ok = true;
if ( $httpd_https_names != $httpd_http_names ) {
    $warnings .= "WARNING: $httpdconfigdir: inconsistent sets of names from $httpdconfigdir '" . implode( ' ', $httpd_https_names ) . "' vs '" . implode( ' ', $httpd_http_names ) . "\n";
    $httpd_domain_ok = false;
}

if ( count( $httpd_https_names ) > 1 ) {
    $warnings .= "WARNING: $httpdconfigdir: more than one domain name specified '" . implode( ' ', $httpd_https_names ) . "'\n";
    $httpd_domain_ok = false;
}

if ( count( $httpd_http_names ) == 0 ) {
    $warnings .= "WARNING: $httpdconfigdir: no httpd http config found\n";
    $httpd_domain_ok = false;
}

if ( count( $httpd_http_names ) == 0 ) {
    $warnings .= "WARNING: $httpdconfigdir: no httpd https config found\n";
    $httpd_domain_ok = false;
}

if ( $httpd_domain_ok ) {
    $httpd_name = $httpd_https_names[0];
    if ( $httpd_name != $host_accepted ) {
        $warnings .= "WARNING: $httpdconfigdir: httpd domain name '$httpd_name' does not match accepted host '$host_accepted'\n";
    }
}

$httpd_domain_ok = !flush_warnings( "OK: $httpdconfigdir: found 1 domain name matching accepted host '$host_accepted'" );
echo warnings_summary();
echoline();

if ( !$new_domain_processing ) {
    exit(0);
}

if ( $host_accepted == $new_domain ) {
    $warnings .= "NOTICE: the new domain '$new_domain' matches the accepted host '$host_accepted'\n";
}
if ( $host_accepted != $old_domain ) {
    $warnings .= "NOTICE: the old domain '$old_domain' does not match the accepted host '$host_accepted'\n";
}

flush_warnings();
get_yn_answer( "Update files not matching the new domain '$new_domain'", true );

if ( get_yn_answer( "Update metadata?" ) ) {
    echo "Updating metadata\n";
    $query = "update newus3.metadata set dbhost='$new_domain',limshost='$new_domain' where status='completed' and dbhost='$old_domain'";
    $res = mysqli_query( $db_handle, $query );
    if ( !$res ) {
        write_logl( "db query failed : $query\ndb query error: " . mysqli_error($db_handle) . "\n" );
    };
}

if ( get_yn_answer( "Update php variables?" ) ) {
    echoline();
    echo "Checking '$listenconfig'\n";
    $org_contents = $contents = file_get_contents( $listenconfig );
    if ( $contents !== false && strlen( $contents ) ) {
        $contents = preg_replace( "/^(\\s*\\\$servhost\\s*=).*;/m", "\${1} \"$new_domain\";", $contents );
        $contents = preg_replace( "/^(\\s*\\\$host_name\\s*=).*;/m", "\${1} \"$new_domain\";", $contents );
        if ( $org_contents == $contents ) {
            echo "NOTICE: $listenconfig already contains variables set to '$new_domain', not updated\n";
        } else {
            backup_file( $listenconfig );
            if ( false === file_put_contents( $listenconfig, $contents ) ) {
                error_exit( "could not write $listenconfig" );
            }
            echo "UPDATED: $listenconfig\n";
        }
    }
    echoline();
    echo "Checking '$srvconfig'\n";
    $org_contents = $contents = file_get_contents( $srvconfig );
    if ( $contents !== false && strlen( $contents ) ) {
        $contents = preg_replace( "/^(\\s*\\\$org_site\\s*=).*;/m", "\${1} '$new_domain';", $contents );
        if ( $org_contents == $contents ) {
            echo "NOTICE: $srvconfig already contains variables set to '$new_domain', not updated\n";
        } else {
            backup_file( $srvconfig );
            if ( false === file_put_contents( $srvconfig, $contents ) ) {
                error_exit( "could not write $srvconfig" );
            }
            echo "UPDATED: $srvconfig\n";
        }
    }
    foreach ( $mysql_dbs as $db => $v ) {
        if ( $db === $single_instance ) {
            continue;
        }
        if ( !isset( $instance_label[ $db ] ) ) {
            echoline();
            echo "NOTICE: db $db has no readable instance config under $wwwpath/uslims3, not updated\n";
            continue;
        }
        $k        = $instance_label[ $db ];
        $instpath = $inventory[ 'dirs' ][ $k ] . '/config.php';
        echoline();
        echo "Checking '$instpath'\n";
        if ( $overlay = instance_overlay( $instpath, $k ) ) {
            $contract = returned_config( $overlay );
            if ( !is_array( $contract ) || !isset( $contract[ 'values' ][ 'org_site' ] ) ) {
                error_exit( "could not read \$org_site from $overlay" );
            }
            if ( $contract[ 'values' ][ 'org_site' ] === "$new_domain/$k" ) {
                echo "NOTICE: $overlay already contains '$new_domain', not updated\n";
            } else {
                backup_file( $overlay );
                $contract[ 'values' ][ 'org_site' ] = "$new_domain/$k";
                $source = "<?php\n/* Generated configuration; do not edit by hand. */\n"
                        . 'return ' . var_export( $contract, true ) . ";\n";
                if ( false === file_put_contents( $overlay, $source ) ) {
                    error_exit( "could not write $overlay" );
                }
                echo "UPDATED: $overlay\n";
            }
            continue;
        }
        $org_contents = $contents = file_get_contents( $instpath );
        if ( $contents !== false && strlen( $contents ) ) {
            $contents = preg_replace( "/^(\\s*\\\$org_site\\s*=).*;/m", "\${1} '$new_domain/$k';", $contents );
            if ( $org_contents == $contents ) {
                echo "NOTICE: $instpath already contains variables set to '$new_domain', not updated\n";
            } else {
                backup_file( $instpath );
                if ( false === file_put_contents( $instpath, $contents ) ) {
                    error_exit( "could not write $instpath" );
                }
                echo "UPDATED: $instpath\n";
            }
        }
    }
    {
        $k = 'uslims3_newlims';
        $instpath = "$wwwpath/uslims3/$k/config.php";
        echoline();
        echo "Checking '$instpath'\n";
        $org_contents = $contents = file_get_contents( $instpath );
        if ( $contents !== false && strlen( $contents ) ) {
            $contents = preg_replace( "/^(\\s*\\\$org_site\\s*=).*;/m", "\${1} '$new_domain/$k';", $contents );
            if ( $org_contents == $contents ) {
                echo "NOTICE: $instpath already contains variables set to '$new_domain', not updated\n";
            } else {
                backup_file( $instpath );
                if ( false === file_put_contents( $instpath, $contents ) ) {
                    error_exit( "could not write $instpath" );
                }
                echo "UPDATED: $instpath\n";
            }
        }
    }

}

$sudocmdscp   = '';
$sudocmds     = '';
$sudocmdspost = '';

if ( get_yn_answer( "Update httpd config?" ) ) {
    foreach ( [ "http", "https" ] as $v ) {
        $httpcfbase    = "$v-$old_domain.conf";
        $httpcfbasenew = "$v-$new_domain.conf";
        $httpcf        = "$httpdconfigdir/$httpcfbase";
        $httpcfnew     = "$httpdconfigdir/$httpcfbasenew";
        echo "Checking '$httpcf'\n";
        if ( file_exists( $httpcf ) ) {
            $sudocmdscp .= "rm $httpcf\n";
        }
        if ( $v == "http" ) {
            $contents = <<<__EOD
<VirtualHost *:80>
  ServerName "$new_domain"
  Redirect "/" https://$new_domain/
</VirtualHost>

__EOD;
        } else {
            $contents = <<<__EOD
<IfModule mod_ssl.c>
  <VirtualHost *:443>
    ServerAdmin $server_admin
    DocumentRoot $www_uslims
    ServerName "$new_domain"
    ErrorLog "/var/log/httpd/$new_domain-error.log"
    CustomLog "/var/log/httpd/$new_domain-access.log" combined
    SSLEngine on                

__EOD;
            if ( $self_signed_certs ) {
                $contents .= <<<__EOD
SSLCertificateFile $ssl_self_dir/$ssl_self_cert
SSLCertificateKeyFile $ssl_self_dir/$ssl_self_key

__EOD;
                $sudocmds .=
                    "openssl genrsa -out $ssl_self_dir/$ssl_self_key 2048\n"
                    . "openssl req -new -key $ssl_self_dir/$ssl_self_key -out $ssl_self_dir/$ssl_self_csr\n"
                    . "openssl x509 -in $ssl_self_dir/$ssl_self_csr -out $ssl_self_dir/$ssl_self_cert -req -signkey $ssl_self_dir/$ssl_self_key -days 3650\n"
                    ;
            } else {
                $sudocmds .=
                    "# dnf on next line might be already done:\ndnf install certbot python3-certbot-apache\n"
                    . "certbot --apache -d $new_domain\n"
                    ;
            }
            $contents .= <<<__EOD
  </VirtualHost>
</IfModule>

__EOD;
        }
        $newfile = newfile_file( $httpcfbasenew, $contents );
        $sudocmdscp .= "cp $cwd/$newfile $httpdconfigdir\n";
        if ( $v == "http" && !$self_signed_certs ) {
            $sudocmdspost .= "cp $cwd/$newfile $httpdconfigdir\n";
        }
    }
    
    if ( count( $redirects ) ) {
        foreach ( $redirects as $v ) {
            {
                $httpcfbasenew = "http-$v.conf";
                $contents = <<<__EOD
<VirtualHost *:80>
   ServerName "$v"
   Redirect "/" https://$new_domain/
</VirtualHost>

__EOD;
                $newfile = newfile_file( $httpcfbasenew, $contents );
                $sudocmdscp     .= "cp $cwd/$newfile $httpdconfigdir\n";
                if ( !$self_signed_certs ) {
                    $sudocmdspost .= "cp $cwd/$newfile $httpdconfigdir\n";
                }
            }
            {
                $httpscfbasenew = "https-$v.conf";
                $contents = <<<__EOD
<IfModule mod_ssl.c>
  <VirtualHost *:443>
    ServerName "$v"
    Redirect "/" https://$new_domain/
  </VirtualHost>
</IfModule>

__EOD;
                $newfile = newfile_file( $httpscfbasenew, $contents );
                $sudocmdscp .= "cp $cwd/$newfile $httpdconfigdir\n";
                $sudocmds .= "certbot --apache -d $v\n";
            }
        }
    }
}

## The gridctl services pick up the rewritten listen-config.php on a restart through the us3-listen
## unit, which every LIMS host has: root's to run, listed below (ultrascan-tickets#1406). This used
## to run services.php restart itself as us3, which leaves the oneshot unit's state behind.

echoline( '=' );
$sudocmds = trim( $sudocmds );
echo "to complete domain conversion run under sudo (in this order!):\n";
echoline( '-' );
echo "unalias cp
unalias rm

hostnamectl set-hostname $new_domain

$sudocmdscp
$sudocmds

$sudocmdspost
service httpd restart
systemctl restart us3-listen
";
echoline( '-' );


