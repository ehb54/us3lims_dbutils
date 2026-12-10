<?php
## Level 5 stands for host operators only when named in $host_operators in global_config.php. With no list every
## level 5 keeps host scope (4.2 behavior) and the pages say so. This writes the list from the level 5
## accounts the instances hold today, when it is not set, so an upgraded host keeps the people it has.
return [
    'id'            => 'host_operator_list',
    'since_version' => '4.3.0',
    'scope'         => 'host',
    'description'   => 'Writes $host_operators into global_config.php, from the level 5 accounts of the instances, when it is not set.',
    'run'           => function ( $db_handle, $db, $apply, $context ) {
        global $changes;

        $global_config = $context[ 'wwwpath' ] . '/common/global_config.php';
        if ( !is_file( $global_config ) ) {
            report( 'ok', "no $global_config; \$host_operators not needed here" );
            return;
        }
        $vars = config_vars( $global_config, $why );
        if ( $vars === null ) {
            report( 'FAIL', "could not read $global_config: " . reason( $why ) );
            return;
        }
        if ( isset( $vars[ 'host_operators' ] ) ) {
            report( 'ok', "\$host_operators is set in $global_config" );
            return;
        }

        $emails = [];
        foreach ( ( $context[ 'instance_configs' ] ?? [] ) as $label => $cfg ) {
            if ( !is_sql_identifier( $cfg[ 'dbname' ] ?? '' ) ) {
                continue;
            }
            $conn = @mysqli_connect( $cfg[ 'dbhost' ], $cfg[ 'dbusername' ], $cfg[ 'dbpasswd' ], $cfg[ 'dbname' ] );
            if ( !$conn ) {
                report( 'FAIL', "$label: could not read its level 5 accounts; \$host_operators was not written" );
                return;
            }
            $result = @mysqli_query( $conn, "SELECT email FROM people WHERE userlevel = 5 AND email <> ''" );
            while ( $result && ( $row = mysqli_fetch_row( $result ) ) ) {
                $emails[ strtolower( $row[ 0 ] ) ] = true;
            }
            mysqli_close( $conn );
        }
        $emails = array_keys( $emails );
        sort( $emails );

        if ( !$emails ) {
            report( 'todo', "no level 5 account found: set \$host_operators in $global_config by hand, or every level 5 account keeps host scope" );
            return;
        }

        $line = "\n\$host_operators = " . var_export( $emails, true ) . ";\n";
        report( 'todo', "set \$host_operators in $global_config to " . implode( ', ', $emails ) . " (check the list)" );
        if ( !$apply ) {
            return;
        }
        if ( !confirm( "Add \$host_operators to $global_config?" ) ) {
            return;
        }
        $saved = backup_append_target( $global_config, 'global_config.php' );
        if ( $saved === '' ) {
            report( 'FAIL', "could not back up $global_config, so \$host_operators was not added" );
            return;
        }
        $new = php_append_statement_before_closing_tag( (string) file_get_contents( $global_config ), $line );
        if ( file_put_contents( $global_config, $new ) === false ) {
            report( 'FAIL', "could not write $global_config" );
            return;
        }
        $changes++;
        report( 'done', "\$host_operators added to $global_config (previous version in $saved)" );
    },
];
