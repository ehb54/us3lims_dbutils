<?php
## Keep registry credentials separate from the general web configuration.
## Making the host file private to the host account is an operator step, not done here.
return [
    'id'            => 'host_web_credentials',
    'since_version' => '4.3.0',
    'scope'         => 'host',
    'description'   => 'Creates separate web and newinst credential files from the host credentials.',
    'run'           => function ( $db_handle, $db, $apply, $context ) {
        global $changes;

        $us3_home  = $context[ 'us3_home' ];
        $web_group = $context[ 'web_group' ] ?? 'apache';
        $host_ini  = "$us3_home/lims/.us3lims.ini";
        if ( !is_file( $host_ini ) ) {
            report( 'ok', "no $host_ini; nothing to copy" );
            return;
        }

        $all = @parse_ini_file( $host_ini, true );
        if ( !is_array( $all ) || !isset( $all[ 'gfac' ][ 'password' ] ) ) {
            report( 'FAIL', "$host_ini has no [gfac] password, so credentials were not provisioned" );
            return;
        }

        $targets = [ 'us3lims-web.ini' => [ 'gfac', 'globalstats' ] ];
        if ( isset( $all['newus3']['password'] ) ) {
            $targets['us3lims-newinst.ini'] = [ 'newus3' ];
        }
        foreach ( $targets as $name => $wanted ) {
            $web_ini = "$us3_home/lims/.$name";
            if ( is_file( $web_ini ) ) {
                report( 'ok', "$web_ini exists" );
                continue;
            }
            $text = '';
            foreach ( $wanted as $section ) {
                if ( !isset( $all[$section] ) ) {
                    continue;
                }
                $text .= "[$section]\n";
                $values = $section === 'newus3' ? [ 'password' => $all[$section]['password'] ] : $all[$section];
                foreach ( $values as $key => $value ) {
                    if ( preg_match( '/[\r\n"]/', (string) $value ) ) {
                        report( 'FAIL', "$host_ini: invalid value in [$section], cannot make $web_ini" );
                        return;
                    }
                    $text .= "$key = \"$value\"\n";
                }
                $text .= "\n";
            }
            report( 'todo', "make $web_ini (mode 0640, group $web_group)" );
            if ( !$apply || !confirm( "Create $web_ini?" ) ) {
                continue;
            }
            if ( backup_append_target( $web_ini, $name ) === '' ) {
                report( 'FAIL', "could not record $web_ini for rollback" );
                return;
            }
            $old = umask( 0077 );
            $file = @fopen( $web_ini, 'xb' );
            umask( $old );
            if ( !$file ) {
                report( 'FAIL', "could not create $web_ini" );
                return;
            }
            $ok = fwrite( $file, $text ) === strlen( $text );
            $ok = fclose( $file ) && $ok;
            if ( !$ok || !chgrp( $web_ini, $web_group ) || !chown( $web_ini, fileowner( $host_ini ) )
                 || !chmod( $web_ini, 0640 ) ) {
                unlink( $web_ini );
                report( 'FAIL', "could not write or set permissions on $web_ini" );
                return;
            }
            shell_exec( 'command -v restorecon >/dev/null 2>&1 && restorecon ' . escapeshellarg( $web_ini ) . ' >/dev/null 2>&1' );
            $changes++;
            report( 'done', "$web_ini made; verify web access before making $host_ini mode 0600" );
        }
    },
];
