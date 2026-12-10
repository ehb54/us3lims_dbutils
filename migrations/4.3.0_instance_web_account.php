<?php
## Gives an instance upgraded in place what its account administration needs: the account_session table, the
## restricted web account ('<dbuser>_web', granted by us3_sql's tools/web_runtime_account.sh), and the
## overlay's web_dbusername and web_dbpasswd, which make the pages connect as that account. dbusername and
## dbpasswd stay the instance owner's, which these tools use. Creating the account needs MariaDB root's
## password, read from DBPW as for the gfac steps. An instance rebuilt by stage2 gets the same here.
return [
    'id'            => 'instance_web_account',
    'since_version' => '4.3.0',
    'scope'         => 'instance',
    'description'   => "Makes each instance's restricted web account, its sign-in table and its overlay entries.",
    'run'           => function ( $conn, $db, $apply, $context ) {
        global $changes;

        $label   = $context[ 'label' ];
        $cfg     = $context[ 'cfg' ];
        $sql_dir = $context[ 'sql_dir' ];
        $tool    = "$sql_dir/tools/web_runtime_account.sh";

        if ( in_array( 'us3.sql', $context[ 'sql_missing' ] ?? [], true ) ) {
            return;
        }
        if ( !is_executable( $tool ) ) {
            report( 'FAIL', "$label ($db): $tool is missing; update the us3_sql checkout first" );
            return;
        }
        foreach ( [ 'dbhost', 'dbusername', 'dbpasswd' ] as $key ) {
            if ( strpbrk( (string) $cfg[ $key ], "\r\n" ) !== false ) {
                report( 'FAIL', "$label ($db): $key contains a line break; make its web account by hand" );
                return;
            }
        }

        ## 1. The sign-in table, from us3.sql's own definition
        $present = mysqli_query( $conn, "SHOW TABLES LIKE 'account_session'" );
        if ( $present && mysqli_num_rows( $present ) > 0 ) {
            report( 'ok', "$label ($db): has the account_session table" );
        } else {
            report( 'todo', "$label ($db): create the account_session table (sign-in tokens for account changes)" );
            if ( $apply ) {
                $sql = (string) @file_get_contents( "$sql_dir/us3.sql" );
                if ( !preg_match( '/CREATE TABLE IF NOT EXISTS account_session \(.*?\)\s*ENGINE\s*=\s*InnoDB[^;]*;/s', $sql, $m )
                     || !mysqli_query( $conn, $m[ 0 ] ) ) {
                    report( 'FAIL', "$label ($db): could not create account_session: "
                                  . reason( isset( $m[ 0 ] ) ? mysqli_error( $conn ) : 'its definition is not in us3.sql' ) );
                    return;
                }
                $changes++;
                report( 'done', "$label ($db): created the account_session table" );
            }
        }

        ## 2. The web account and its grants, current when its marker matches what the tool would grant now
        $web_user = $cfg[ 'dbusername' ] . '_web';
        $web_pw   = web_account_password( $db, $cfg[ 'dbpasswd' ] );
        $opts     = tempnam( sys_get_temp_dir(), 'dbutils-my' );
        chmod( $opts, 0600 );
        file_put_contents( $opts, "[client]\nhost=" . $cfg[ 'dbhost' ] . "\nuser=" . $cfg[ 'dbusername' ]
                                . "\npassword=\"" . addcslashes( (string) $cfg[ 'dbpasswd' ], '"\\' ) . "\"\n" );
        ## The tool splits MYSQL on spaces, so the option file's path carries no quoting
        $env = 'US3_WEB_ACCOUNT_KEY=' . escapeshellarg( (string) $cfg[ 'dbpasswd' ] )
             . ' MYSQL=' . escapeshellarg( 'mysql --defaults-extra-file=' . $opts );
        list( $statements, $err, $rc ) = capture( "$env bash " . escapeshellarg( $tool ) . ' ' . escapeshellarg( $db )
                                                  . ' ' . escapeshellarg( $cfg[ 'dbusername' ] ) . ' -' );
        unlink( $opts );
        if ( $rc !== 0 ) {
            report( 'FAIL', "$label ($db): could not work out the web account's grants: " . reason( $err ) );
            return;
        }
        $want   = hash( 'sha256', $statements );
        $marker = '';
        $res    = @mysqli_query( $conn, 'SELECT checksum FROM _dbutils_web_account LIMIT 1' );
        if ( $res && ( $row = mysqli_fetch_row( $res ) ) ) {
            $marker = (string) $row[ 0 ];
        }
        $probe  = @mysqli_connect( $cfg[ 'dbhost' ], $web_user, $web_pw, $db );
        $usable = (bool) $probe;
        if ( $probe ) {
            mysqli_close( $probe );
        }
        if ( $marker === $want && $usable ) {
            report( 'ok', "$label ($db): the web account $web_user has this release's grants" );
        } else {
            report( 'todo', "$label ($db): make the web account $web_user and grant it this release's privileges"
                          . " (needs MariaDB root's password in DBPW)" );
            if ( !$apply ) {
                return;
            }
            $root_pw = getenv( 'DBPW' );
            if ( $root_pw === false ) {
                report( 'FAIL', "$label ($db): the web account $web_user needs MariaDB root's password; set it without echoing it"
                              . " (read -rsp 'MariaDB root password: ' DBPW; export DBPW), rerun, then unset DBPW" );
                return;
            }
            $root_opts = tempnam( sys_get_temp_dir(), 'dbutils-my' );
            chmod( $root_opts, 0600 );
            file_put_contents( $root_opts, "[client]\nhost=" . $cfg[ 'dbhost' ] . "\nuser=root\npassword=\""
                                         . addcslashes( $root_pw, '"\\' ) . "\"\n" );
            $mysql = 'mysql --defaults-extra-file=' . $root_opts;
            list( $out, $err, $rc ) = capture( "bash -c " . escapeshellarg(
                'set -o pipefail; US3_WEB_ACCOUNT_KEY=' . escapeshellarg( (string) $cfg[ 'dbpasswd' ] )
              . ' MYSQL=' . escapeshellarg( $mysql ) . ' bash ' . escapeshellarg( $tool ) . ' ' . escapeshellarg( $db )
              . ' ' . escapeshellarg( $cfg[ 'dbusername' ] ) . " - | $mysql" ) );
            unlink( $root_opts );
            if ( $rc !== 0 ) {
                report( 'FAIL', "$label ($db): could not make the web account $web_user: " . reason( trim( $err . ' ' . $out ) ) );
                return;
            }
            mysqli_query( $conn, 'CREATE TABLE IF NOT EXISTS _dbutils_web_account ( checksum CHAR(64) NOT NULL )' );
            mysqli_query( $conn, 'DELETE FROM _dbutils_web_account' );
            mysqli_query( $conn, "INSERT INTO _dbutils_web_account ( checksum ) VALUES ( '$want' )" );
            $changes++;
            report( 'done', "$label ($db): made the web account $web_user with this release's grants" );
        }

        ## 3. The overlay entries, once the account exists: legacy config.php files cannot carry them
        $path = $context[ 'instance_path' ] ?? null;
        $contract = null;
        if ( is_string( $path ) && is_file( $path ) && strpos( (string) file_get_contents( $path ), "'schema_version'" ) !== false ) {
            $contract = ( function ( $file ) { return include $file; } )( $path );
        }
        if ( !is_array( $contract ) || !isset( $contract[ 'values' ] ) ) {
            report( 'note', "$label ($db): its configuration is not a base+overlay one, so the pages keep connecting as"
                          . " {$cfg['dbusername']}; migrate it with dbinst's tools/migrate_instance_config.php to use the web account" );
            return;
        }
        $values = $contract[ 'values' ];
        if ( ( $values[ 'web_dbusername' ] ?? null ) === $web_user && ( $values[ 'web_dbpasswd' ] ?? null ) === $web_pw ) {
            report( 'ok', "$label ($db): the overlay makes the pages connect as $web_user" );
            return;
        }
        report( 'todo', "$label ($db): point the overlay's web_dbusername and web_dbpasswd at $web_user" );
        if ( !$apply ) {
            return;
        }
        $contract[ 'values' ][ 'web_dbusername' ] = $web_user;
        $contract[ 'values' ][ 'web_dbpasswd' ]   = $web_pw;
        $source = "<?php\n"
                . "/* Generated configuration; do not edit by hand (that means replacing this\n"
                . " * file wholesale -- adding or changing one of the three allowlisted keys\n"
                . " * in 'values' below is a normal, supported edit; see CONFIGURATION.md,\n"
                . " * \"Turning PAM or GMP on for one instance\"). */\n"
                . 'return ' . var_export( $contract, true ) . ";\n";
        write_file( $path, $source );
        report( 'done', "$label ($db): the pages now connect as $web_user" );
    },
];
