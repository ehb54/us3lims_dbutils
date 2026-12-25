<?php
## Gives an instance upgraded in place its sign-in session tables (us3_sessions.sql), the issuer account
## ('<dbuser>_tokiss', which may create a session and is registered in authSessionIssuer) and the consumer
## account ('<dbuser>_toksave', which may use a token but not create one). Passwords are derived from the
## instance account's, as the web account's are. Creating the accounts needs MariaDB root's password, read
## from DBPW as for the web account. An instance rebuilt by stage2 gets the same there. The overlay gets the
## issuer's and the save account's credentials, which the pages and the save executable read.
return [
    'id'            => 'instance_token_accounts',
    'since_version' => '4.3.0',
    'scope'         => 'instance',
    'description'   => "Makes each instance's session token tables, issuer and consumer accounts and issuer registration.",
    'run'           => function ( $conn, $db, $apply, $context ) {
        global $changes;

        $label   = $context[ 'label' ];
        $cfg     = $context[ 'cfg' ];
        $sql_dir = $context[ 'sql_dir' ];

        if ( in_array( 'us3.sql', $context[ 'sql_missing' ] ?? [], true ) ) {
            return;
        }
        if ( !is_readable( "$sql_dir/us3_sessions.sql" ) ) {
            report( 'FAIL', "$label ($db): $sql_dir/us3_sessions.sql is missing; update the us3_sql checkout first" );
            return;
        }

        ## 1. The tables and triggers, from the release's own file (safe to load again)
        $missing = [];
        foreach ( session_token_tables() as $table ) {
            $res = schema_query( $conn, 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', $table );
            if ( !$res || mysqli_num_rows( $res ) === 0 ) {
                $missing[] = $table;
            }
        }
        if ( !$missing ) {
            report( 'ok', "$label ($db): has the session token tables" );
        } else {
            report( 'todo', "$label ($db): create the session token tables: " . implode( ', ', $missing ) );
            if ( $apply ) {
                list( $ok, $err ) = load_instance_sql_file( $cfg, $sql_dir, 'us3_sessions.sql' );
                if ( !$ok ) {
                    report( 'FAIL', "$label ($db): could not create the session token tables: " . reason( $err ) );
                    return;
                }
                $changes++;
                report( 'done', "$label ($db): created the session token tables" );
            }
        }

        ## 2. The accounts, current when the marker matches the statements and both accounts connect
        $names   = token_account_names( $cfg[ 'dbusername' ] );
        $routines  = instance_routine_names( $conn, $db, 'PROCEDURE' );
        $functions = instance_routine_names( $conn, $db, 'FUNCTION' );
        $want   = hash( 'sha256', implode( ";\n", token_account_statements( $db, $cfg[ 'dbusername' ], $cfg[ 'dbpasswd' ], $routines, $functions ) ) );
        $marker = '';
        $res    = @mysqli_query( $conn, 'SELECT checksum FROM _dbutils_token_accounts LIMIT 1' );
        if ( $res && ( $row = mysqli_fetch_row( $res ) ) ) {
            $marker = (string) $row[ 0 ];
        }
        $usable = true;
        foreach ( [ 'issuer', 'consumer' ] as $role ) {
            $probe = @mysqli_connect( $cfg[ 'dbhost' ], $names[ $role ], token_account_password( $role, $db, $cfg[ 'dbpasswd' ] ), $db );
            $usable = $usable && (bool) $probe;
            if ( $probe ) {
                mysqli_close( $probe );
            }
        }
        if ( $marker === $want && $usable && !$missing ) {
            report( 'ok', "$label ($db): the token accounts {$names['issuer']} and {$names['consumer']} have this release's grants" );
            token_overlay_step( $label, $db, $cfg, $context, $apply );
            return;
        }
        report( 'todo', "$label ($db): make the token accounts {$names['issuer']} and {$names['consumer']}, grant them"
                      . " and register the issuer (needs MariaDB root's password in DBPW)" );
        if ( !$apply ) {
            return;
        }
        $root_pw = getenv( 'DBPW' );
        if ( $root_pw === false ) {
            report( 'FAIL', "$label ($db): the token accounts need MariaDB root's password; set it without echoing it"
                          . " (read -rsp 'MariaDB root password: ' DBPW; export DBPW), rerun, then unset DBPW" );
            return;
        }
        $root = @mysqli_connect( $cfg[ 'dbhost' ], 'root', $root_pw );
        if ( !$root ) {
            report( 'FAIL', "$label ($db): could not connect as root to make the token accounts: " . reason( mysqli_connect_error() ) );
            return;
        }
        $err = apply_token_accounts( $root, $db, $cfg[ 'dbusername' ], $cfg[ 'dbpasswd' ] );
        mysqli_close( $root );
        if ( $err !== '' ) {
            report( 'FAIL', "$label ($db): could not make the token accounts: $err" );
            return;
        }
        mysqli_query( $conn, 'CREATE TABLE IF NOT EXISTS _dbutils_token_accounts ( checksum CHAR(64) NOT NULL )' );
        mysqli_query( $conn, 'DELETE FROM _dbutils_token_accounts' );
        $stmt = mysqli_prepare( $conn, 'INSERT INTO _dbutils_token_accounts ( checksum ) VALUES ( ? )' );
        if ( !$stmt || !mysqli_stmt_bind_param( $stmt, 's', $want ) || !mysqli_stmt_execute( $stmt ) ) {
            report( 'FAIL', "$label ($db): could not record the account migration checksum" );
            return;
        }
        $changes++;
        report( 'done', "$label ($db): made the token accounts {$names['issuer']} and {$names['consumer']}" );
        token_overlay_step( $label, $db, $cfg, $context, true );
    },
];
