<?php
## Creates the shared access and desktop import tables in an
## instance upgraded in place, from us3_sql's us3.sql, and fills the policy baseline. The procedures that use
## them are loaded by instance_procedures. An instance rebuilt by stage2 already has them from us3.sql.
return [
    'id'            => 'instance_access_tables',
    'since_version' => '4.3.0',
    'scope'         => 'instance',
    'description'   => "Creates the shared access and desktop import tables in each instance database.",
    'run'           => function ( $conn, $db, $apply, $context ) {
        global $changes;

        $label   = $context[ 'label' ];
        $sql_dir = $context[ 'sql_dir' ];
        if ( in_array( 'us3.sql', $context[ 'sql_missing' ] ?? [], true ) ) {
            return;
        }

        $missing = [];
        foreach ( instance_shared_tables( $sql_dir ) as $table ) {
            $res = schema_query( $conn, 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', $table );
            if ( !$res || mysqli_num_rows( $res ) === 0 ) {
                $missing[] = $table;
            }
        }
        $baseline_empty = false;
        if ( !in_array( 'access_policy_baseline', $missing, true ) ) {
            $res = mysqli_query( $conn, 'SELECT COUNT(*) FROM access_policy_baseline' );
            $row = $res ? mysqli_fetch_row( $res ) : [ 1 ];
            $baseline_empty = (int) $row[ 0 ] === 0;
        }
        if ( !$missing && !$baseline_empty ) {
            report( 'ok', "$label ($db): has the shared access and desktop import tables" );
            return;
        }
        report( 'todo', "$label ($db): create the shared access and desktop import tables"
                      . ( $missing ? ': ' . implode( ', ', $missing ) : ' (fill the policy baseline)' ) );
        if ( !$apply ) {
            return;
        }

        $sql = (string) @file_get_contents( "$sql_dir/us3.sql" );
        $statements = [];
        foreach ( $missing as $table ) {
            if ( !preg_match( '/CREATE TABLE IF NOT EXISTS ' . preg_quote( $table, '/' ) . ' \(.*?\)\s*ENGINE\s*=\s*InnoDB[^;]*;/s', $sql, $m ) ) {
                report( 'FAIL', "$label ($db): the definition of $table is not in us3.sql" );
                return;
            }
            $statements[] = $m[ 0 ];
        }
        if ( $missing || $baseline_empty ) {
            if ( !preg_match( '/INSERT INTO access_policy_baseline \(.*?\) VALUES.*?;/s', $sql, $m ) ) {
                report( 'FAIL', "$label ($db): the policy baseline is not in us3.sql" );
                return;
            }
            if ( in_array( 'access_policy_baseline', $missing, true ) || $baseline_empty ) {
                $statements[] = $m[ 0 ];
            }
        }
        foreach ( $statements as $statement ) {
            if ( !mysqli_query( $conn, $statement ) ) {
                report( 'FAIL', "$label ($db): could not create the access tables: " . reason( mysqli_error( $conn ) ) );
                return;
            }
        }
        $changes++;
        report( 'done', "$label ($db): created the shared access and desktop import tables" );
    },
];
