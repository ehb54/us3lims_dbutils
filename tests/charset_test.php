<?php

## The move to utf8mb4 (charset.php, uslims_charset.php and the dbupgrade and dbmigrate stages): the report,
## the checks before an export, the repair and the content check at import, and the in-place conversion of a
## shared database. tests/in-container.sh runs it in a throwaway container. Never point it at a real server.
##
## env SRC_SOCK: the server's socket, root reachable without a password
##     US3_SQL_DIR: us3_sql with the standard; US3_SQL_BASE_DIR: us3_sql from before it (a latin1 instance)

$repo = dirname( __DIR__ );
require_once "$repo/charset.php";
require_once "$repo/instance_import.php";
mysqli_report( MYSQLI_REPORT_OFF );

$sock     = getenv( 'SRC_SOCK' );
$sql_dir  = getenv( 'US3_SQL_DIR' );
$base_dir = getenv( 'US3_SQL_BASE_DIR' );
$failures = 0;

function check( $ok, $what, $detail = "" ) {
    global $failures;
    echo ( $ok ? "ok   " : "FAIL " ) . $what . "\n";
    if ( !$ok ) {
        $failures++;
        if ( $detail != "" ) {
            echo "       " . str_replace( "\n", "\n       ", rtrim( $detail ) ) . "\n";
        }
    }
}
function must( $h, $sql ) {
    $r = mysqli_query( $h, $sql );
    if ( !$r ) {
        echo "SETUP FAILED: " . substr( $sql, 0, 300 ) . ": " . mysqli_error( $h ) . "\n";
        exit( 2 );
    }
    return $r;
}
function value( $h, $sql ) {
    $row = mysqli_fetch_row( must( $h, $sql ) );
    return $row ? $row[ 0 ] : null;
}
function sh( $cmd ) {
    exec( "( $cmd ) 2>&1", $out, $rc );
    if ( $rc !== 0 ) {
        echo "SETUP FAILED: $cmd\n" . implode( "\n", $out ) . "\n";
        exit( 2 );
    }
}
## Output and exit status of a command.
function run( $cmd ) {
    exec( "( $cmd ) 2>&1", $out, $rc );
    return [ implode( "\n", $out ), $rc ];
}
function load( $dir, $db, $file ) {
    global $sock;
    sh( "cd " . escapeshellarg( $dir ) . " && mysql --no-defaults -S $sock -u root $db < $file" );
}
function column( $h, $db, $t, $c ) {
    return mysqli_fetch_assoc( must( $h, "SELECT CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_COMMENT"
        . " FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = '$t' AND COLUMN_NAME = '$c'" ) );
}

if ( !$sql_dir || !$base_dir || !is_file( "$sql_dir/us3.sql" ) || !is_file( "$base_dir/us3.sql" ) ) {
    echo "skipped: US3_SQL_DIR and US3_SQL_BASE_DIR must name us3_sql checkouts\n";
    exit( 0 );
}

$root = mysqli_connect( 'localhost', 'root', '', '', 0, $sock ); // NOSONAR a throwaway test server's root, as in-container.sh makes it
mysqli_set_charset( $root, 'utf8mb4' );

## Text as each client writes it to a latin1 instance: the web's UTF-8 over a latin1 connection, the desktop's latin1
$jurgen_utf8 = "X'4AC3BC7267656E'";   // Jürgen in UTF-8
$muller_l1   = "X'4DFC6C6C6572'";     // Müller in latin1
$long_utf8   = "CONCAT( REPEAT( 'a', 590 ), X'CE94472066C3A9' )";  // 600 bytes ending in UTF-8 "ΔG fé"
$emoji_utf8  = "X'636166C3A920F09F9880'";  // café 😀 in UTF-8

function latin1_instance( $db, $collide ) {
    global $root, $base_dir, $jurgen_utf8, $muller_l1, $long_utf8, $emoji_utf8;
    must( $root, "DROP DATABASE IF EXISTS $db" );
    must( $root, "CREATE DATABASE $db CHARACTER SET latin1 COLLATE latin1_swedish_ci" );
    load( $base_dir, $db, 'us3.sql' );
    load( $base_dir, $db, 'us3_procedures.sql' );
    foreach ( [
        "SET FOREIGN_KEY_CHECKS = 0",
        "SET SESSION sql_mode = ''",
        "INSERT INTO $db.people ( personID, personGUID, fname, lname, email, password, activated, userlevel, gmpReviewerRole, userNamePAM )
         VALUES ( 2, UUID(), $jurgen_utf8, $muller_l1, 'a@example.org', MD5( 'pw' ), 1, 2, 'NONE', 'jurgen' )"
        . ( $collide ? ", ( 3, UUID(), 'J', 'M', 'b@example.org', MD5( 'pw' ), 1, 1, 'NONE', X'6AFC7267656E' )" : "" ),
        "INSERT INTO $db.project ( projectID, projectGUID, description, goals, status, lastUpdated )
         VALUES ( 1, UUID(), $long_utf8, $emoji_utf8, 'other', '2020-01-02 03:04:05' ),
                ( 2, UUID(), 'plain', $muller_l1, 'other', '2020-01-02 03:04:05' )",
        "INSERT INTO $db.people_audit ( personID, user_name, action, created_at ) VALUES ( 2, CONVERT( $jurgen_utf8 USING latin1 ), 'CREATE', NOW() )",
        "INSERT INTO $db.autoflowGMPReportEsignHistory ( ID, autoflowID, autoflowName, eSignStatusJson, eSignStatusAll )
         VALUES ( 1, 40, CONCAT( 'run-', $jurgen_utf8 ), '{\"signed\": [{\"name\": \"a\"}], \"to_sign\": []}', 'YES' )",
        "INSERT INTO $db.autoflowGMPReportEsign ( ID, autoflowID, autoflowName, eSignStatusJson, eSignStatusAll )
         VALUES ( 1, 41, CONCAT( 'run-', $jurgen_utf8 ), '{\"signed\": [{\"name\": \"a\"}], \"to_sign\": []}', 'YES' )",
        "SET FOREIGN_KEY_CHECKS = 1",
        "SET SESSION sql_mode = DEFAULT",
    ] as $sql ) {
        must( $root, $sql );
    }
}

## ------------------------------------------------------------------ the report
latin1_instance( 'cs_src', true );
$r = charset_server_report( $root );
check( isset( $r[ 'databases' ][ 'cs_src' ] ) && $r[ 'databases' ][ 'cs_src' ][ 'default' ] === 'latin1_swedish_ci',
       "report: the database and its default", json_encode( $r[ 'databases' ][ 'cs_src' ] ?? null ) );
check( ( $r[ 'databases' ][ 'cs_src' ][ 'charsets' ][ 'latin1' ] ?? 0 ) > 100 && ( $r[ 'databases' ][ 'cs_src' ][ 'engines' ][ 'InnoDB' ] ?? 0 ) > 50,
       "report: latin1 columns and InnoDB tables counted" );
check( !isset( $r[ 'databases' ][ 'mysql' ] ), "report: the server's own databases left out" );

## ------------------------------------------------------------------ the checks
$enc = charset_encoding_check( $root, 'cs_src' );
sort( $enc[ 'repair' ] );
check( $enc[ 'repair' ] === [ 'autoflowGMPReportEsign.autoflowName', 'autoflowGMPReportEsignHistory.autoflowName', 'people.fname', 'project.description', 'project.goals' ],
       "check: the columns holding UTF-8 in latin1", json_encode( $enc[ 'repair' ] ) );
$by = [];
foreach ( $enc[ 'columns' ] as $c ) {
    $by[ "{$c['table']}.{$c['column']}" ] = $c;
}
check( ( $by[ 'project.description' ][ 'utf8' ] ?? 0 ) === 1, "check: a 600-byte value is found (no REGEXP)" );
check( ( $by[ 'people.lname' ][ 'latin1' ] ?? 0 ) === 1 && ( $by[ 'people.lname' ][ 'utf8' ] ?? -1 ) === 0, "check: genuine latin1 is not listed for repair" );
check( ( $by[ 'people.fname' ][ 'samples' ][ 0 ][ 1 ] ?? '' ) === 'Jürgen', "check: a sample reads as UTF-8", json_encode( $by[ 'people.fname' ] ?? null ) );
check( ( $by[ 'people.lname' ][ 'latin1_samples' ] ?? null ) === [ 'Müller' ] && ( $by[ 'project.goals' ][ 'latin1_samples' ] ?? null ) === [ 'Müller' ]
       && ( $by[ 'people.fname' ][ 'latin1_samples' ] ?? null ) === [],
       "check: samples of the rows converted as latin1, in a repaired column too", json_encode( [ $by[ 'people.lname' ] ?? null, $by[ 'project.goals' ] ?? null ] ) );
check( count( $enc[ 'copied' ] ) === 1 && $enc[ 'copied' ][ 0 ][ 'table' ] === 'people_audit' && $enc[ 'copied' ][ 0 ][ 'column' ] === 'user_name',
       "check: copied text in a utf8mb4 column is reported", json_encode( $enc[ 'copied' ] ) );
$coll = charset_collisions( $root, 'cs_src', $enc[ 'repair' ] );
check( count( $coll ) === 1 && $coll[ 0 ][ 'table' ] === 'people' && $coll[ 0 ][ 'index' ] === 'userNamePAM',
       "check: jurgen and jürgen collide under utf8mb4_unicode_ci", json_encode( $coll ) );
check( value( $root, "SELECT @@SESSION.sql_mode" ) === value( $root, "SELECT @@GLOBAL.sql_mode" )
       && value( $root, "SELECT @@SESSION.time_zone" ) === value( $root, "SELECT @@GLOBAL.time_zone" ), "check: the session's sql_mode and time zone are restored" );

## The export stops on a collision before it writes anything
$probe = "require '$repo/charset.php'; \$h = mysqli_connect( 'localhost', 'root', '', '', 0, '$sock' );"
       . " charset_export_checks( \$h, [ 'cs_src' ], [] ); echo 'went on';";
list( $out, $rc ) = run( "php -r " . escapeshellarg( $probe ) );
check( $rc !== 0 && strpos( $out, 'nothing was exported' ) !== false && strpos( $out, 'went on' ) === false,
       "export: a collision stops it", $out );

## The tool
$cfg = '/var/tmp/cs_db_config.php';
file_put_contents( $cfg, "<?php\n\$dbhost = 'localhost';\n\$user = 'root';\n\$passwd = '';\n" );
chmod( $cfg, 0600 );
$tool = "php -d mysqli.default_socket=$sock $repo/uslims_charset.php";
list( $out, $rc ) = run( "$tool --report $cfg" );
check( $rc === 0 && preg_match( '/^cs_src \(default latin1_swedish_ci\)$/m', $out ) && strpos( $out, 'engines (tables):' ) !== false,
       "uslims_charset.php --report", $out );
list( $out, $rc ) = run( "$tool --check --db cs_src $cfg" );
check( $rc === 1 && strpos( $out, 'COLLISION people key userNamePAM' ) !== false && strpos( $out, 'UTF-8: Jürgen' ) !== false,
       "uslims_charset.php --check: exit 1 on a collision, with samples", $out );
check( strpos( $out, "people.lname: 1 rows outside ASCII, 1 latin1, 0 UTF-8 stored in latin1\n      latin1: Müller\n" ) !== false
       && strpos( $out, "      UTF-8: café 😀\n      latin1: Müller\n" ) !== false,
       "uslims_charset.php --check: samples of the rows converted as latin1", $out );
list( $out, $rc ) = run( "$tool --check --db cs_src --keep-text cs_src.people.fname $cfg" );
check( strpos( $out, 'people.fname: 1 rows outside ASCII, 0 latin1, 1 UTF-8 stored in latin1 (kept as stored)' ) !== false,
       "uslims_charset.php --check --keep-text: the column is kept", $out );

## ------------------------------------------------------------------ export and import, as the stages run them
latin1_instance( 'cs_src', false );
$enc     = charset_encoding_check( $root, 'cs_src' );
$repairs = charset_export_checks( $root, [ 'cs_src' ], [] );
check( count( $repairs[ 'cs_src' ] ) === 5, "export: no collision, five columns to repair" );
$record = '/var/tmp/cs-record.json';
@unlink( $record );
charset_write_record( $root, 'cs_src', $repairs[ 'cs_src' ], [], $record );
$saved = json_decode( file_get_contents( $record ), true );
check( isset( $saved[ 'tables' ][ 'people' ][ 'digest' ] ) && !isset( $saved[ 'tables' ][ '_dbutils_row_versions' ] ),
       "export: the record holds each table's fingerprint" );
file_put_contents( '/var/tmp/cs_my.cnf', "[client]\nsocket=$sock\n[mysqldump]\nsocket=$sock\n" );
$dump = '/var/tmp/cs_src.sql';
$cmd  = dbmigrate_export_command( 'cs_src', $dump );
check( strpos( $cmd, '--default-character-set=utf8mb4' ) !== false, "export: dbmigrate's dump is utf8mb4" );
sh( "cd /var/tmp && cp cs_my.cnf my.cnf && " . $cmd );

## A record the package lacks stops the import before the drop
$missing = charset_records_missing( [ 'cs_dst' => '/var/tmp/none.json' ] );
check( $missing !== '' && charset_records_missing( [ 'cs_dst' => $record ] ) === '',
       "import: a package without the record is refused" );
check( strpos( $missing, "older release's dbutils" ) !== false && strpos( $missing, "Export it again with this release's dbutils" ) !== false
       && strpos( $missing, 'separate checkout of this release' ) !== false,
       "import: the refusal says to export with this release's dbutils, from a separate checkout on an older host", $missing );

## The stages' order: us3.sql, the data, then (after the repair) us3_procedures.sql; $procedures_first is the old order.
function import_instance( $db, $dump, $procedures_first = false ) {
    global $root, $sql_dir, $sock;
    must( $root, "DROP DATABASE IF EXISTS $db" );
    must( $root, "CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE " . charset_target_collation() );
    load( $sql_dir, $db, 'us3.sql' );
    if ( $procedures_first ) {
        load( $sql_dir, $db, 'us3_procedures.sql' );
    }
    foreach ( [ 'abstractCenterpiece', 'abstractRotor', 'bufferComponent', 'editedData', 'lab', 'rotor', 'rotorCalibration' ] as $t ) {
        must( $root, "DELETE FROM $db.$t" );
    }
    prepare_imported_instance_schema( $root, $db );
    row_version_import_relax( $root, $db );
    sh( "mysql --no-defaults -S $sock -u root --default-character-set=utf8mb4 $db < $dump" );
}
import_instance( 'cs_dst', $dump );
check( value( $root, "SELECT fname FROM cs_dst.people WHERE personID = 2" ) === 'JÃ¼rgen', "import: before the repair the text is double-encoded" );
ob_start();
$problems = charset_import_finish( $root, 'cs_dst', $record );
$said = ob_get_clean();
check( $problems === [], "import: every table's content matches the export", implode( "\n", $problems ) );
check( strpos( $said, 'repaired cs_dst.people.fname: 1 rows' ) !== false, "import: the repair is reported", $said );
check( value( $root, "SELECT fname FROM cs_dst.people WHERE personID = 2" ) === 'Jürgen', "import: UTF-8 stored in latin1 repaired" );
check( value( $root, "SELECT lname FROM cs_dst.people WHERE personID = 2" ) === 'Müller', "import: genuine latin1 converted" );
check( value( $root, "SELECT goals FROM cs_dst.project WHERE projectID = 1" ) === 'café 😀', "import: four-byte UTF-8 repaired" );
check( value( $root, "SELECT goals FROM cs_dst.project WHERE projectID = 2" ) === 'Müller', "import: genuine latin1 in a repaired column kept" );
check( value( $root, "SELECT RIGHT( description, 5 ) FROM cs_dst.project WHERE projectID = 1" ) === 'ΔG fé', "import: the 600-byte value repaired" );
check( value( $root, "SELECT COUNT(*) FROM cs_dst.project WHERE lastUpdated = '2020-01-02 03:04:05'" ) == 2, "import: ON UPDATE timestamps kept" );
check( value( $root, "SELECT COUNT(*) FROM cs_dst.people_audit" ) == 1, "import: the repair adds no audit row" );
check( value( $root, "SELECT user_name FROM cs_dst.people_audit" ) === 'JÃ¼rgen', "import: copied text kept as recorded" );
check( value( $root, "SELECT autoflowName FROM cs_dst.autoflowGMPReportEsignHistory" ) === 'run-Jürgen'
       && value( $root, "SELECT autoflowName FROM cs_dst.autoflowGMPReportEsign" ) === 'run-Jürgen',
       "import: signed e-signature records repaired" );
load( $sql_dir, 'cs_dst', 'us3_procedures.sql' );
$error = row_version_import_complete( $root, 'cs_dst', $sql_dir, "mysql --no-defaults -S $sock -u root cs_dst", $root );
check( $error === '', "import: row_version_import_complete after the repair", $error );
check( value( $root, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'cs_dst' AND CHARACTER_SET_NAME = 'latin1'" ) == 0,
       "import: no latin1 column left" );

## With the routines loaded first, the evidence triggers refuse the repair of a signed record
import_instance( 'cs_old_order', $dump, true );
ob_start();
$problems = charset_import_finish( $root, 'cs_old_order', $record );
ob_end_clean();
check( count( $problems ) > 0 && strpos( implode( "\n", $problems ), 'evidence' ) !== false,
       "import: the old order (routines before the repair) is refused by the evidence triggers", implode( "\n", $problems ) );

## A row changed in the load is reported per table, alongside the counts
import_instance( 'cs_bad', $dump );
must( $root, "UPDATE cs_bad.project SET notes = 'changed' WHERE projectID = 2" );
must( $root, "DELETE FROM cs_bad.people_audit" );
ob_start();
$problems = charset_import_finish( $root, 'cs_bad', $record );
ob_end_clean();
sort( $problems );
check( count( $problems ) === 2 && strpos( $problems[ 0 ], 'people_audit: 1 rows exported, 0 imported' ) === 0
       && strpos( $problems[ 1 ], 'project: the same 2 rows, but their content differs' ) === 0,
       "import: a changed and a missing row are reported per table", implode( "\n", $problems ) );

## ------------------------------------------------------------------ the stages
$src = function ( $f ) use ( $repo ) { return file_get_contents( "$repo/$f" ); };
$before = function ( $text, $a, $b ) { $i = strpos( $text, $a ); $j = strpos( $text, $b ); return $i !== false && $j !== false && $i < $j; };
foreach ( [ 'dbupgrade/stage2_import_dbinsts.php', 'dbmigrate/stage3_import_databases.php' ] as $f ) {
    $t = $src( $f );
    $finish = $src( 'instance_import.php' );
    check( $before( $t, 'charset_records_missing', 'preflight_instance_imports' )
           && $before( $t, '-u root --default-character-set=utf8mb4 $db"', 'charset_import_finish' )
           && $before( $t, 'charset_import_finish', 'finish_instance_data_load(' )
           && $before( $finish, 'function finish_instance_data_load(', ' < us3_procedures.sql' )
           && $before( $finish, ' < us3_procedures.sql', 'row_version_import_complete( $db_handle' )
           && strpos( $t, 'charset_preflight_lengths( $charset_files )' ) !== false
           && strpos( $t, 'CHARACTER SET utf8mb4 COLLATE " . charset_target_collation()' ) !== false,
           "$f: record and lengths checked before anything is dropped, repair after the utf8mb4 load and before the routines and triggers" );
}
foreach ( [ 'dbupgrade/stage1_export_dbinsts.php' => 'table_record_counts', 'dbmigrate/stage2_export_databases.php' => 'table_record_counts' ] as $f => $first ) {
    $t = $src( $f );
    check( $before( $t, 'charset_export_checks', $first ) && strpos( $t, 'charset_write_record' ) !== false,
           "$f: the checks run before anything is written, the record goes in the package" );
}
check( strpos( $src( 'dbupgrade/stage1_export_dbinsts.php' ), 'mysqldump --defaults-file=../my.cnf -u root --default-character-set=utf8mb4' ) !== false,
       "dbupgrade stage1: the dump is utf8mb4" );

## ------------------------------------------------------------------ text that grows past its column
## A double-encoded TEXT value doubles as loaded; a 40000-byte one no longer fits until the repair
latin1_instance( 'cs_len', false );
must( $root, "UPDATE cs_len.project SET notes = REPEAT( X'C3BC', 20000 ) WHERE projectID = 2" );
$repairs = charset_export_checks( $root, [ 'cs_len' ], [] );
$len_record = '/var/tmp/cs-len-record.json';
charset_write_record( $root, 'cs_len', $repairs[ 'cs_len' ], [], $len_record );
sh( "cd /var/tmp && " . dbmigrate_export_command( 'cs_len', '/var/tmp/cs_len.sql' ) );
$mysql = "mysql --no-defaults -S $sock -u root";
$lengths = function ( $records ) { return function_exists( 'charset_preflight_lengths' ) ? charset_preflight_lengths( $records ) : null; };
$errors = preflight_instance_imports( $root, $mysql, $sql_dir, [ 'cs_len' => [ '/var/tmp/cs_len.sql' ] ],
                                      $lengths( [ 'cs_len' => $len_record ] ) );
check( strpos( $errors, 'cs_len: project.notes holds 80000 bytes' ) !== false, "preflight: a value that would be cut is refused", $errors );
$errors = preflight_instance_imports( $root, $mysql, $sql_dir, [ 'cs_src' => [ $dump ] ], $lengths( [ 'cs_src' => $record ] ) );
check( $errors === '', "preflight: values that fit pass", $errors );

## ------------------------------------------------------------------ the digest does not depend on scan order
must( $root, "DROP DATABASE IF EXISTS cs_order" );
must( $root, "CREATE DATABASE cs_order" );
must( $root, "CREATE TABLE cs_order.a ( id INT PRIMARY KEY, v VARCHAR(20) ) ENGINE=InnoDB" );
must( $root, "CREATE TABLE cs_order.b ( id INT PRIMARY KEY, v VARCHAR(20) ) ENGINE=MyISAM" );
$values = [];
for ( $i = 1; $i <= 3000; $i++ ) {
    $values[] = "( $i, 'v$i' )";
}
must( $root, "INSERT INTO cs_order.a VALUES " . implode( ',', $values ) );
must( $root, "INSERT INTO cs_order.b VALUES " . implode( ',', array_reverse( $values ) ) );
$fp = charset_fingerprints( $root, 'cs_order' );
check( ctype_digit( $fp[ 'a' ][ 'digest' ] ) && $fp[ 'a' ][ 'digest' ] === $fp[ 'b' ][ 'digest' ],
       "fingerprint: an exact digest, the same in either scan order", $fp[ 'a' ][ 'digest' ] . ' vs ' . $fp[ 'b' ][ 'digest' ] );

## ------------------------------------------------------------------ keys that collide only as loaded, and prefix keys
must( $root, "DROP DATABASE IF EXISTS cs_keys" );
must( $root, "CREATE DATABASE cs_keys CHARACTER SET latin1 COLLATE latin1_swedish_ci" );
must( $root, "CREATE TABLE cs_keys.k1 ( id INT PRIMARY KEY, v VARCHAR(20), UNIQUE KEY v ( v ) ) ENGINE=InnoDB" );
must( $root, "CREATE TABLE cs_keys.k2 ( id INT PRIMARY KEY, v VARCHAR(20), UNIQUE KEY v ( v(2) ) ) ENGINE=InnoDB" );
## k1: UTF-8 "ı" loads as "Ä±", equal to "A±" under unicode_ci, though "ı" is not; k2: "äb" and "ab" share a prefix
must( $root, "INSERT INTO cs_keys.k1 VALUES ( 1, X'C4B1' ), ( 2, X'41B1' )" );
must( $root, "INSERT INTO cs_keys.k2 VALUES ( 1, X'E46231' ), ( 2, 'ab2' )" );
$coll = charset_collisions( $root, 'cs_keys', [ 'k1.v' ] );
check( count( $coll ) === 2 && $coll[ 0 ][ 'table' ] === 'k1' && $coll[ 1 ][ 'table' ] === 'k2',
       "check: a collision of the values as loaded, and of a prefix key, are found", json_encode( $coll ) );

## ------------------------------------------------------------------ a shared database in place
function shared_db( $collide ) {
    global $root, $jurgen_utf8, $muller_l1;
    must( $root, "DROP DATABASE IF EXISTS newus3" );
    must( $root, "CREATE DATABASE newus3 CHARACTER SET latin1" );
    must( $root, "CREATE TABLE newus3.t ( id INT PRIMARY KEY, name VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'it''s a name',"
               . " kind ENUM('a','b') NULL DEFAULT 'a', doc LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,"
               . " changed TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY name ( name ) ) ENGINE=MyISAM DEFAULT CHARSET=latin1" );
    must( $root, "INSERT INTO newus3.t VALUES ( 1, $jurgen_utf8, 'b', '{\"k\": \"v\"}', '2020-01-02 03:04:05' ),"
               . " ( 2, $muller_l1, 'a', NULL, '2020-01-02 03:04:05' )" . ( $collide ? ", ( 3, 'jurgen', 'a', NULL, '2020-01-02 03:04:05' )" : "" ) );
}
shared_db( true );
list( $out, $rc ) = run( "$tool --convert-shared --db newus3 --apply $cfg" );
check( $rc !== 0 && strpos( $out, 'nothing was changed' ) !== false && column( $root, 'newus3', 't', 'name' )[ 'CHARACTER_SET_NAME' ] === 'latin1',
       "shared: a collision stops the conversion before any change", $out );
list( $out, $rc ) = run( "$tool --convert-shared --db gfac_other $cfg" );
check( $rc !== 0 && strpos( $out, 'converts only' ) !== false, "shared: only the shared databases", $out );
shared_db( false );
list( $out, $rc ) = run( "$tool --convert-shared --db newus3 $cfg" );
check( $rc === 0 && strpos( $out, 'dry run' ) !== false && strpos( $out, 'newus3.t: 2 text column(s)' ) !== false
       && strpos( $out, 'newus3.t.name: repair' ) !== false && column( $root, 'newus3', 't', 'name' )[ 'CHARACTER_SET_NAME' ] === 'latin1',
       "shared: a dry run by default, changing nothing", $out );
$name_before = column( $root, 'newus3', 't', 'name' );
list( $out, $rc ) = run( "$tool --convert-shared --db newus3 --apply $cfg" );
check( $rc === 0 && strpos( $out, 'newus3: converted' ) !== false, "shared: --apply converts", $out );
$name = column( $root, 'newus3', 't', 'name' );
check( $name[ 'COLLATION_NAME' ] === 'utf8mb4_unicode_ci' && $name[ 'IS_NULLABLE' ] === 'NO' && $name[ 'COLUMN_DEFAULT' ] === $name_before[ 'COLUMN_DEFAULT' ]
       && $name[ 'COLUMN_COMMENT' ] === "it's a name", "shared: a column keeps its type, default and comment", json_encode( $name ) );
check( column( $root, 'newus3', 't', 'kind' )[ 'COLLATION_NAME' ] === 'utf8mb4_unicode_ci' && column( $root, 'newus3', 't', 'kind' )[ 'COLUMN_DEFAULT' ] === "'a'",
       "shared: an enum converted with its default" );
check( column( $root, 'newus3', 't', 'doc' )[ 'COLLATION_NAME' ] === 'utf8mb4_bin', "shared: a JSON column keeps utf8mb4_bin" );
check( value( $root, "SELECT GROUP_CONCAT( name ORDER BY id ) FROM newus3.t" ) === 'Jürgen,Müller', "shared: UTF-8 stored in latin1 repaired, latin1 converted" );
check( value( $root, "SELECT COUNT(*) FROM newus3.t WHERE changed = '2020-01-02 03:04:05'" ) == 2, "shared: ON UPDATE timestamps kept" );
check( value( $root, "SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'newus3'" ) === 'utf8mb4_unicode_ci'
       && value( $root, "SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'newus3' AND TABLE_NAME = 't'" ) === 'utf8mb4_unicode_ci',
       "shared: the database and table defaults" );
list( $out, $rc ) = run( "$tool --convert-shared --db newus3 --apply $cfg" );
check( $rc === 0 && strpos( $out, 'newus3: already in the standard' ) !== false
       && value( $root, "SELECT GROUP_CONCAT( name ORDER BY id ) FROM newus3.t" ) === 'Jürgen,Müller', "shared: a second run changes nothing", $out );

## A failed ALTER partway leaves every table converted before it repaired
must( $root, "DROP DATABASE IF EXISTS us3_notice" );
must( $root, "CREATE DATABASE us3_notice CHARACTER SET latin1" );
must( $root, "CREATE TABLE us3_notice.a ( id INT PRIMARY KEY, name VARCHAR(40) ) ENGINE=InnoDB DEFAULT CHARSET=latin1" );
must( $root, "CREATE TABLE us3_notice.b ( id INT PRIMARY KEY, v VARCHAR(255), UNIQUE KEY v ( v ) ) ENGINE=InnoDB ROW_FORMAT=COMPACT DEFAULT CHARSET=latin1" );
must( $root, "INSERT INTO us3_notice.a VALUES ( 1, $jurgen_utf8 )" );
list( $out, $rc ) = run( "$tool --convert-shared --db us3_notice --apply $cfg" );
check( $rc !== 0 && value( $root, "SELECT name FROM us3_notice.a" ) === 'Jürgen' && column( $root, 'us3_notice', 'b', 'v' )[ 'CHARACTER_SET_NAME' ] === 'latin1',
       "shared: a failure partway leaves the converted tables repaired", $out . "\n" . value( $root, "SELECT name FROM us3_notice.a" ) );

## A repair that fails after its table's ALTER is finished by a rerun
must( $root, "DROP DATABASE IF EXISTS us3_notice" );
must( $root, "CREATE DATABASE us3_notice CHARACTER SET latin1" );
must( $root, "CREATE TABLE us3_notice.a ( id INT PRIMARY KEY, name VARCHAR(40) ) ENGINE=InnoDB DEFAULT CHARSET=latin1" );
must( $root, "INSERT INTO us3_notice.a VALUES ( 1, $jurgen_utf8 )" );
must( $root, "CREATE TRIGGER us3_notice.a_bu BEFORE UPDATE ON us3_notice.a FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'" );
list( $out1, $rc1 ) = run( "$tool --convert-shared --db us3_notice --apply $cfg" );
must( $root, "DROP TRIGGER us3_notice.a_bu" );
list( $out2, $rc2 ) = run( "$tool --convert-shared --db us3_notice $cfg" );
list( $out3, $rc3 ) = run( "$tool --convert-shared --db us3_notice --apply $cfg" );
check( $rc1 !== 0 && column( $root, 'us3_notice', 'a', 'name' )[ 'CHARACTER_SET_NAME' ] === 'utf8mb4'
       && strpos( $out2, 'us3_notice.a.name: repair' ) !== false
       && $rc3 === 0 && value( $root, "SELECT name FROM us3_notice.a" ) === 'Jürgen'
       && value( $root, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'us3_notice'" ) == 1,
       "shared: a repair that failed after its conversion is finished by a rerun",
       "$out1\n$out2\n$out3\n" . value( $root, "SELECT name FROM us3_notice.a" ) );

foreach ( [ 'cs_src', 'cs_dst', 'cs_bad', 'cs_old_order', 'cs_len', 'cs_order', 'cs_keys', 'newus3', 'us3_notice' ] as $db ) {
    must( $root, "DROP DATABASE IF EXISTS $db" );
}
echo $failures ? "$failures FAILED\n" : "all passed\n";
exit( $failures ? 1 : 0 );
