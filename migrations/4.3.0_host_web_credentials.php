<?php
## Copies the [gfac] and [globalstats] sections of the host credential file into the web tier's own file.
## Making the host file private to the host account is an operator step, not done here.
return [
    'id'            => 'host_web_credentials',
    'since_version' => '4.3.0',
    'scope'         => 'host',
    'description'   => 'Creates the web credential file (.us3lims-web.ini) from the host credential file, with only the sections the web tier needs.',
    'run'           => function ( $db_handle, $db, $apply, $context ) {
        global $changes;

        $us3_home  = $context[ 'us3_home' ];
        $web_group = $context[ 'web_group' ] ?? 'apache';
        $host_ini  = "$us3_home/lims/.us3lims.ini";
        $web_ini   = "$us3_home/lims/.us3lims-web.ini";

        if ( is_file( $web_ini ) ) {
            report( 'ok', "$web_ini exists" );
            return;
        }
        if ( !is_file( $host_ini ) ) {
            report( 'ok', "no $host_ini; nothing to copy" );
            return;
        }

        $all = @parse_ini_file( $host_ini, true );
        if ( !is_array( $all ) || !isset( $all[ 'gfac' ][ 'password' ] ) ) {
            report( 'FAIL', "$host_ini has no [gfac] password, so $web_ini was not made" );
            return;
        }

        $text = '';
        foreach ( [ 'gfac', 'globalstats' ] as $section ) {
            if ( !isset( $all[ $section ] ) || !is_array( $all[ $section ] ) ) {
                continue;
            }
            $text .= "[$section]\n";
            foreach ( $all[ $section ] as $key => $value ) {
                if ( preg_match( '/[\r\n"]/', (string) $value ) ) {
                    report( 'FAIL', "$host_ini: [$section] $key has a quote or line break; $web_ini was not made" );
                    return;
                }
                $text .= "$key = \"$value\"\n";
            }
            $text .= "\n";
        }

        report( 'todo', "make $web_ini (mode 0640, group $web_group) with the sections "
                       . trim( implode( ' ', preg_grep( '/^\[/', explode( "\n", $text ) ) ) )
                       . "; then make $host_ini mode 0600 for the host account only (an operator step)" );

        if ( !$apply ) {
            return;
        }
        if ( !confirm( "Create $web_ini?" ) ) {
            return;
        }

        $saved = backup_append_target( $web_ini, 'us3lims-web.ini' );
        if ( $saved === '' ) {
            report( 'FAIL', "could not record $web_ini for rollback, so it was not made" );
            return;
        }
        $old = umask( 0137 );
        $ok  = file_put_contents( $web_ini, $text ) !== false;
        umask( $old );
        if ( !$ok ) {
            report( 'FAIL', "could not write $web_ini" );
            return;
        }
        @chmod( $web_ini, 0640 );
        @chown( $web_ini, fileowner( $host_ini ) );
        if ( function_exists( 'posix_getgrnam' ) && posix_getgrnam( $web_group ) !== false ) {
            @chgrp( $web_ini, $web_group );
        }
        ## The file made in the account's home has a label the web tier cannot read until restorecon.
        shell_exec( 'command -v restorecon >/dev/null 2>&1 && restorecon ' . escapeshellarg( $web_ini ) . ' >/dev/null 2>&1' );
        $changes++;
        report( 'done', "$web_ini made; mode of $host_ini is " . sprintf( '%04o', fileperms( $host_ini ) & 0777 )
                       . " (make it 0600 with chmod once the web tier reads the new file)" );
    },
];
