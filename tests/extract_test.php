<?php
## uslims_extract.php regression test, run by tests/extract_test.sh in a test container.
## For each source schema (us3_sql release-2023-Q4, release-2026-Q3, main): build a source instance
## and a newly created main target on one server, fill the source with several people's data that
## cross-reference each other, export two chosen people plus one who already administers the target,
## import, and check the result row by row, plus every refusal and --plan.

mysqli_report( MYSQLI_REPORT_OFF );
$D   = getenv( 'EXTRACT_DIR' );
$DBU = "$D/dbutils";
$h   = mysqli_connect( '127.0.0.1', 'root', 'xpw' );
if ( !$h ) {
   echo "FAIL extract: connect\n";
   exit( 1 );
}
mysqli_query( $h, "SET NAMES binary" );
## the fixture writes rows in any order (opticalSystemSetting's legacy keys point at all six subtype tables)
mysqli_query( $h, "SET FOREIGN_KEY_CHECKS = 0" );
$fail = 0;
$last_out = '';

function ok( $m ) { echo "ok   $m\n"; }
function bad( $m ) { global $fail; echo "FAIL $m\n"; $fail = 1; }
function check( $cond, $m ) {
   global $last_out;
   $cond ? ok( $m ) : bad( $m . ( strlen( $last_out ) ? "\n----\n$last_out\n----" : "" ) );
   return $cond;
}
function q( $sql ) {
   global $h;
   $r = mysqli_query( $h, $sql );
   if ( $r === false ) {
      echo "FAIL query: $sql\n" . mysqli_error( $h ) . "\n";
      exit( 1 );
   }
   return $r;
}
function col( $sql ) {
   $out = [];
   $r = q( $sql );
   while ( $row = mysqli_fetch_row( $r ) ) {
      $out[] = $row[ 0 ];
   }
   return $out;
}
function one( $sql ) {
   $c = col( $sql );
   return count( $c ) ? $c[ 0 ] : null;
}
function e( $v ) {
   global $h;
   return mysqli_real_escape_string( $h, $v );
}
function guid() {
   $b = bin2hex( random_bytes( 16 ) );
   return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-' . substr( $b, 12, 4 ) . '-' . substr( $b, 16, 4 ) . '-' . substr( $b, 20 );
}
function sh( $cmd ) {
   exec( "$cmd 2>&1", $out, $rc );
   return [ $rc, implode( "\n", $out ) ];
}
function tool( $args ) {
   global $DBU, $last_out;
   $r = sh( "cd $DBU && php uslims_extract.php $args" );
   $last_out = $r[ 1 ];
   return $r;
}
$COLS = [];
function cols( $db, $t ) {
   global $COLS;
   if ( !isset( $COLS[ $db ][ $t ] ) ) {
      $COLS[ $db ][ $t ] = col( "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$db' AND TABLE_NAME='$t' ORDER BY ORDINAL_POSITION" );
   }
   return $COLS[ $db ][ $t ];
}
function has_table( $db, $t ) {
   return count( cols( $db, $t ) ) > 0;
}
## inserts the columns $db has; a table it lacks is skipped
function ins( $db, $t, array $row ) {
   $have = cols( $db, $t );
   if ( !count( $have ) ) {
      return false;
   }
   $c = [];
   $v = [];
   foreach ( $row as $k => $val ) {
      if ( in_array( $k, $have, true ) ) {
         $c[] = "`$k`";
         $v[] = $val === null ? 'NULL' : "'" . e( (string) $val ) . "'";
      }
   }
   q( "INSERT INTO `$db`.`$t` (" . implode( ',', $c ) . ") VALUES (" . implode( ',', $v ) . ")" );
   return true;
}
function build( $db, $sqldir ) {
   global $DBU, $COLS;
   unset( $COLS[ $db ] );
   q( "DROP DATABASE IF EXISTS `$db`" );
   q( "CREATE DATABASE `$db`" );
   list( $rc, $out ) = sh( "cd $sqldir && mysql --defaults-file=$DBU/my.cnf -u root $db < us3.sql" );
   if ( $rc ) {
      echo "FAIL build $db from $sqldir: $out\n";
      exit( 1 );
   }
}
function person( $db, $id, $email, $fname, $extra = [] ) {
   ins( $db, 'people', array_merge( [ 'personID' => $id, 'personGUID' => guid(), 'fname' => $fname, 'lname' => 'Test',
      'email' => $email, 'password' => bin2hex( random_bytes( 16 ) ), 'activated' => 1, 'userlevel' => 2, 'address' => "1 $fname Street",
      'phone' => '555', 'userNamePAM' => $email, 'gmpReviewerRole' => 'NONE', 'clusterAuthorizations' => 'c1', 'organization' => 'Org' ], $extra ) );
}
## what newinst's setup_DB adds to a new instance
function newinst( $db, $admin_email, array $supers ) {
   person( $db, 1, $admin_email, 'Admin', [ 'userlevel' => 0 ] );
   q( "UPDATE `$db`.lab SET name = '$db lab', building = 'B' WHERE labID = 1" );
   ins( $db, 'instrument', [ 'instrumentID' => 1, 'name' => "$db XLA", 'labID' => 1, 'serialNumber' => 'S1', 'opsys1' => 'UV/visible', 'opsys2' => '(not installed)', 'opsys3' => '(not installed)' ] );
   ins( $db, 'permits', [ 'permitID' => 1, 'personID' => 1, 'instrumentID' => 1 ] );
   ins( $db, 'abstractChannel', [ 'abstractChannelID' => 1, 'channelType' => 'sample', 'channelShape' => 'sector',
      'abstractChannelGUID' => 'fa703797-caff-1c44-3d0d-4f89149c0fe0', 'name' => 'UTHSCSA Abstract Channel #1', 'number' => 101 ] );
   ins( $db, 'abstractChannel', [ 'abstractChannelID' => 2, 'channelType' => 'reference', 'channelShape' => 'sector',
      'abstractChannelGUID' => 'dfb2aa83-a0c1-b724-59d4-4ddbd1e41cc2', 'name' => 'UTHSCSA Abstract Channel #2', 'number' => 102 ] );
   ins( $db, 'channel', [ 'channelID' => 1, 'abstractChannelID' => 1, 'channelGUID' => guid() ] );
   ins( $db, 'channel', [ 'channelID' => 2, 'abstractChannelID' => 2, 'channelGUID' => guid() ] );
   foreach ( $supers as $id => $email ) {
      person( $db, $id, $email, 'Super', [ 'userlevel' => 4 ] );
   }
}

## Every byte value, and text that is not ASCII.
$BLOB = '';
for ( $i = 0; $i < 256; $i++ ) {
   $BLOB .= chr( $i );
}
$BLOB = str_repeat( $BLOB, 40 );

## The source's people: 1 admin, 2 staff (also in the target), 3 alice, 4 bob, 5 carol, 6 dave, 7 erin, 8 kim
## (kim administers the target). alice, erin and kim are chosen.
function populate( $db ) {
   global $BLOB;
   newinst( $db, 'admin@src.test', [ 2 => 'staff@us3.test' ] );
   person( $db, 3, 'alice@lab.test', "Alice \xc3\x85ngstr\xc3\xb6m" );
   person( $db, 4, 'bob@lab.test', 'Bob' );
   person( $db, 5, 'carol@lab.test', 'Carol' );
   person( $db, 6, 'dave@lab.test', 'Dave' );
   person( $db, 7, 'erin@lab.test', 'Erin' );
   person( $db, 8, 'kim@client.test', 'Kim' );
   $g = [];
   foreach ( [ 'E10', 'E11', 'E12', 'E13', 'E14', 'E15', 'PR', 'AP', 'AR', 'M300', 'M301', 'M302', 'M303', 'H600', 'H601', 'SOL', 'B', 'A' ] as $k ) {
      $g[ $k ] = guid();
   }
   ins( $db, 'lab', [ 'labID' => 2, 'labGUID' => guid(), 'name' => 'Alice lab', 'building' => 'X' ] );
   ins( $db, 'instrument', [ 'instrumentID' => 2, 'name' => 'Optima A', 'labID' => 2, 'serialNumber' => 'OA', 'optimaHost' => '10.0.0.9',
      'opsys1' => 'UV/visible', 'opsys2' => '(not installed)', 'opsys3' => '(not installed)', 'optimaPort' => 5432, 'optimaDBname' => 'AUC_DATA_DB', 'optimaDBusername' => 'dbuser', 'optimaDBpassw' => 'secret' ] );
   ins( $db, 'permits', [ 'permitID' => 2, 'personID' => 3, 'instrumentID' => 2 ] );
   ins( $db, 'permits', [ 'permitID' => 3, 'personID' => 4, 'instrumentID' => 1 ] );
   ins( $db, 'rotor', [ 'rotorID' => 4, 'abstractRotorID' => 1, 'labID' => 2, 'rotorGUID' => guid(), 'name' => 'Alice AN50', 'serialNumber' => 'R4' ] );
   ins( $db, 'rotorCalibration', [ 'rotorCalibrationID' => 4, 'rotorID' => 4, 'rotorCalibrationGUID' => guid(), 'report' => 'cal',
      'coeff1' => '1.18423e-07', 'coeff2' => '0.123456789', 'omega2_t' => 0, 'calibrationExperimentID' => 15 ] );
   ins( $db, 'project', [ 'projectID' => 900, 'projectGUID' => guid(), 'description' => 'alice project', 'status' => 'other' ] );
   ins( $db, 'projectPerson', [ 'projectID' => 900, 'personID' => 3 ] );
   ins( $db, 'project', [ 'projectID' => 901, 'projectGUID' => guid(), 'description' => 'bob project', 'status' => 'other' ] );
   ins( $db, 'projectPerson', [ 'projectID' => 901, 'personID' => 4 ] );
   ## experiments: 10 alice, 11 bob, 12 erin, 13 kim, 14 carol (its model is alice's custom grid), 15 carol's calibration run
   foreach ( [ 10 => [ 3, 2, 2, 4, 4 ], 11 => [ 4, 1, 1, 1, 1 ], 12 => [ 7, 1, 1, 1, 1 ], 13 => [ 8, 1, 1, 1, 1 ],
               14 => [ 5, 1, 1, 1, 1 ], 15 => [ 5, 1, 1, 1, 1 ] ] as $id => $x ) {
      list( $owner, $lab, $inst, $rotor, $cal ) = $x;
      ins( $db, 'experiment', [ 'experimentID' => $id, 'projectID' => $id === 10 ? 900 : ( $id === 11 ? 901 : null ), 'runID' => "run$id",
         'labID' => $lab, 'instrumentID' => $inst, 'operatorID' => 2, 'rotorID' => $rotor, 'rotorCalibrationID' => $cal,
         'experimentGUID' => $g[ "E$id" ], 'dateBegin' => '2026-01-02 03:04:05', 'type' => 'velocity', 'label' => "exp $id", 'comment' => "caf\xc3\xa9 $id",
         'protocolGUID' => $id === 10 ? $g[ 'PR' ] : null ] );
      ins( $db, 'experimentPerson', [ 'experimentID' => $id, 'personID' => $owner ] );
   }
   ins( $db, 'cell', [ 'cellID' => 720, 'experimentID' => 10, 'abstractCenterpieceID' => 1, 'cellGUID' => guid(), 'name' => 'c1', 'holeNumber' => 1 ] );
   ins( $db, 'cell', [ 'cellID' => 721, 'experimentID' => 14, 'abstractCenterpieceID' => 1, 'cellGUID' => guid(), 'name' => 'c1', 'holeNumber' => 1 ] );
   ins( $db, 'speedstep', [ 'speedstepID' => 700, 'experimentID' => 10, 'scans' => 10, 'rotorspeed' => 50000, 'acceleration' => 400, 'avgspeed' => 49999.5, 'delayhrs' => 0, 'delaymins' => 1, 'durationhrs' => 3, 'durationmins' => 2, 'setspeed' => 50000, 'speedsdev' => 0.25, 'timefirst' => 100, 'timelast' => 9000, 'w2tfirst' => 1.5e9, 'w2tlast' => 2.5e11 ] );
   ins( $db, 'timestate', [ 'timestateID' => 710, 'experimentID' => 10, 'filename' => 'ts', 'definitions' => 'd', 'data' => $BLOB ] );
   ins( $db, 'channel', [ 'channelID' => 3, 'abstractChannelID' => 1, 'channelGUID' => guid() ] );
   ins( $db, 'channel', [ 'channelID' => 4, 'abstractChannelID' => 1, 'channelGUID' => guid() ] );
   ## solutions: alice's uses bob's buffer
   ins( $db, 'buffer', [ 'bufferID' => 810, 'bufferGUID' => $g[ 'B' ], 'description' => 'bob buffer', 'pH' => 7 ] );
   ins( $db, 'bufferPerson', [ 'bufferID' => 810, 'personID' => 4, 'private' => 0 ] );
   $bc = one( "SELECT MIN(bufferComponentID) FROM `$db`.bufferComponent" );
   ins( $db, 'bufferLink', [ 'bufferID' => 810, 'bufferComponentID' => $bc, 'concentration' => 1.5 ] );
   ins( $db, 'analyte', [ 'analyteID' => 820, 'analyteGUID' => $g[ 'A' ], 'type' => 'Protein', 'description' => 'alice protein', 'vbar' => 0.73 ] );
   ins( $db, 'analytePerson', [ 'analyteID' => 820, 'personID' => 3 ] );
   ins( $db, 'spectrum', [ 'spectrumID' => 830, 'componentID' => 820, 'componentType' => 'Analyte', 'opticsType' => 'Extinction', 'lambda' => 280, 'molarCoefficient' => 1.1 ] );
   ins( $db, 'solution', [ 'solutionID' => 800, 'solutionGUID' => $g[ 'SOL' ], 'description' => 'alice solution' ] );
   ins( $db, 'solutionPerson', [ 'solutionID' => 800, 'personID' => 3 ] );
   ins( $db, 'solutionBuffer', [ 'solutionID' => 800, 'bufferID' => 810 ] );
   ins( $db, 'solutionAnalyte', [ 'solutionID' => 800, 'analyteID' => 820, 'amount' => 1 ] );
   ins( $db, 'extinctionProfile', [ 'profileID' => 840, 'componentID' => 800, 'componentType' => 'Sample', 'valueType' => 'absorbance', 'xml' => '<x/>' ] );
   ins( $db, 'solution', [ 'solutionID' => 801, 'solutionGUID' => guid(), 'description' => 'bob solution' ] );
   ins( $db, 'solutionPerson', [ 'solutionID' => 801, 'personID' => 4 ] );
   ins( $db, 'experimentSolutionChannel', [ 'experimentID' => 10, 'solutionID' => 800, 'channelID' => 3 ] );
   ## raw and edited data; 101 names a solution that no longer exists
   foreach ( [ 100 => [ 10, 800, 3 ], 101 => [ 10, 999, 3 ], 102 => [ 11, 801, 1 ], 103 => [ 12, 800, 3 ], 104 => [ 13, 800, 1 ],
               108 => [ 14, 800, 4 ], 105 => [ 15, 800, 1 ] ] as $id => $x ) {
      ins( $db, 'rawData', [ 'rawDataID' => $id, 'rawDataGUID' => guid(), 'label' => "raw $id", 'filename' => "run.$id.auc",
         'data' => $BLOB . $id, 'experimentID' => $x[ 0 ], 'solutionID' => $x[ 1 ], 'channelID' => $x[ 2 ] ] );
   }
   ins( $db, 'opticalSystemSetting', [ 'opticalSystemSettingID' => 1, 'rawDataID' => 100, 'opticalSystemSettingGUID' => guid(), 'name' => 'abs', 'channelID' => 3 ] );
   foreach ( [ 200 => 100, 202 => 102, 203 => 103, 204 => 104, 208 => 108 ] as $id => $raw ) {
      ins( $db, 'editedData', [ 'editedDataID' => $id, 'rawDataID' => $raw, 'editGUID' => guid(), 'label' => "edit $id",
         'data' => "<edit>$id</edit>", 'filename' => "run.$id.xml" ] );
   }
   ## models: 300 alice's, 301 staff's on alice's data, 302 carol's (alice's custom grid), 303 bob's
   foreach ( [ 300 => [ 200, 3 ], 301 => [ 200, 2 ], 302 => [ 208, 5 ], 303 => [ 202, 4 ] ] as $id => $x ) {
      ins( $db, 'model', [ 'modelID' => $id, 'editedDataID' => $x[ 0 ], 'modelGUID' => $g[ "M$id" ], 'description' => "model $id",
         'xml' => "<model guid=\"{$g["M$id"]}\"/>", 'variance' => 0.000123456789 ] );
      ins( $db, 'modelPerson', [ 'modelID' => $id, 'personID' => $x[ 1 ] ] );
   }
   ## gridctl's placeholder modelID 1; the GUID names the model
   ins( $db, 'noise', [ 'noiseID' => 400, 'noiseGUID' => guid(), 'editedDataID' => 200, 'modelID' => 1, 'modelGUID' => $g[ 'M300' ], 'noiseType' => 'ti_noise', 'xml' => '<n/>' ] );
   ins( $db, 'noise', [ 'noiseID' => 401, 'noiseGUID' => guid(), 'editedDataID' => 202, 'modelID' => 303, 'modelGUID' => $g[ 'M303' ], 'noiseType' => 'ti_noise', 'xml' => '<n/>' ] );
   ins( $db, 'pcsa_modelrecs', [ 'mrecsID' => 450, 'editedDataID' => 200, 'modelID' => 300, 'mrecsGUID' => guid(), 'xml' => '<m/>' ] );
   ins( $db, 'reportDocument', [ 'reportDocumentID' => 500, 'reportDocumentGUID' => guid(), 'editedDataID' => 200, 'label' => 'doc', 'contents' => $BLOB ] );
   ins( $db, 'report', [ 'reportID' => 510, 'reportGUID' => guid(), 'experimentID' => 10, 'runID' => 'run10', 'title' => 'r', 'html' => '<p/>' ] );
   ins( $db, 'reportPerson', [ 'reportID' => 510, 'personID' => 3 ] );
   ins( $db, 'reportTriple', [ 'reportTripleID' => 520, 'reportTripleGUID' => guid(), 'reportID' => 510, 'resultID' => -1, 'triple' => '1A280' ] );
   ins( $db, 'documentLink', [ 'documentLinkID' => 530, 'reportTripleID' => 520, 'reportDocumentID' => 500 ] );
   ## analyses: 600 alice's (submitted by staff), 601 bob's
   foreach ( [ 600 => [ 10, 3, 200, 400 ], 601 => [ 11, 4, 202, 401 ] ] as $id => $x ) {
      $inv = one( "SELECT personGUID FROM `$db`.people WHERE personID = {$x[1]}" );
      $sub = one( "SELECT personGUID FROM `$db`.people WHERE personID = 2" );
      ins( $db, 'HPCAnalysisRequest', [ 'HPCAnalysisRequestID' => $id, 'HPCAnalysisRequestGUID' => $g[ "H$id" ], 'investigatorGUID' => $inv,
         'submitterGUID' => $sub, 'email' => 'x@lab.test', 'experimentID' => $x[ 0 ], 'clusterName' => 'c', 'method' => '2DSA',
         'requestXMLFile' => "<US_JobSubmit><request id=\"$id\" guid=\"{$g["H$id"]}\"/><user email=\"x\" user_id=\"A_T_$inv\"/>"
                             . "<speedstep stepID=\"700\" expID=\"{$x[0]}\"/><jobParameters><CG_model id=\"302\"/></jobParameters></US_JobSubmit>" ] );
      ins( $db, 'HPCDataset', [ 'HPCDatasetID' => $id + 10, 'HPCAnalysisRequestID' => $id, 'editedDataID' => $x[ 2 ] ] );
      ins( $db, 'HPCRequestData', [ 'HPCRequestDataID' => $id + 20, 'HPCDatasetID' => $id + 10, 'noiseID' => $x[ 3 ] ] );
      ins( $db, 'HPCAnalysisResult', [ 'HPCAnalysisResultID' => $id + 30, 'HPCAnalysisRequestID' => $id, 'queueStatus' => 'completed', 'gfacID' => "g$id" ] );
      ins( $db, '2DSA_Settings', [ '2DSA_SettingsID' => $id + 50, 'HPCAnalysisRequestID' => $id, 's_min' => 1 ] );
   }
   ins( $db, 'HPCAnalysisResultData', [ 'HPCAnalysisResultDataID' => 640, 'HPCAnalysisResultID' => 630, 'HPCAnalysisResultType' => 'model', 'resultID' => 301 ] );
   ## job_stats rows carry a stale resultID (gridctl never sets it)
   ins( $db, 'HPCAnalysisResultData', [ 'HPCAnalysisResultDataID' => 641, 'HPCAnalysisResultID' => 630, 'HPCAnalysisResultType' => 'job_stats', 'resultID' => 12345 ] );
   ## image
   ins( $db, 'image', [ 'imageID' => 950, 'imageGUID' => guid(), 'description' => 'gel', 'gelPicture' => $BLOB ] );
   ins( $db, 'imagePerson', [ 'imageID' => 950, 'personID' => 3 ] );
   ins( $db, 'imageAnalyte', [ 'imageID' => 950, 'analyteID' => 820 ] );
   ins( $db, 'image', [ 'imageID' => 951, 'imageGUID' => guid(), 'description' => 'bob gel' ] );
   ins( $db, 'imagePerson', [ 'imageID' => 951, 'personID' => 4 ] );
   ## protocol and analysis profile, with the IDs they embed
   $pxml = "<ProtocolData><protocol description=\"alice proto\" guid=\"{$g['PR']}\" projectid=\"900\" investigator=\"3: Test, Alice\">"
         . "<rotor labid=\"2\" rotid=\"4\" calid=\"4\" absid=\"1\" instid=\"2\" operid=\"2\"/>"
         . "<solutions><solution channel=\"1A\" name=\"alice solution\" id=\"800\"/></solutions>"
         . "<aprofile name=\"ap\" guid=\"{$g['AP']}\"/></protocol></ProtocolData>";
   ins( $db, 'protocol', [ 'protocolID' => 1000, 'protocolGUID' => $g[ 'PR' ], 'description' => 'alice proto', 'xml' => $pxml,
      'rotorID' => 4, 'aprofileGUID' => $g[ 'AP' ], 'optimaHost' => '' ] );
   ins( $db, 'protocolPerson', [ 'protocolID' => 1000, 'personID' => 3 ] );
   ins( $db, 'experimentProtocol', [ 'experimentID' => 10, 'protocolID' => 1000 ] );
   ins( $db, 'analysisprofile', [ 'aprofileID' => 1010, 'aprofileGUID' => $g[ 'AP' ], 'name' => 'ap',
      'xml' => "<AnalysisProfileData><channel_parms channel=\"1A\" report_id=\"1020\" report_guid=\"{$g['AR']}\"/>"
               . "<p_2dsa><channel_parms CG_modelID=\"302\" custom_grid_guid=\"{$g['M302']}\"/></p_2dsa></AnalysisProfileData>" ] );
   ins( $db, 'protocolAprofile', [ 'protocolID' => 1000, 'aprofileID' => 1010 ] );
   ins( $db, 'autoflowReport', [ 'reportID' => 1020, 'reportGUID' => $g[ 'AR' ], 'channelName' => '1A' ] );
   ins( $db, 'autoflowReportItem', [ 'reportItemID' => 1021, 'reportGUID' => $g[ 'AR' ], 'reportID' => 1020, 'type' => 's', 'method' => 'raw' ] );
   ## GMP runs: 30 alice's (dave and staff review it), 31 alice's finished one, 32 bob's
   foreach ( [ 30 => 3, 32 => 4 ] as $id => $inv ) {
      ins( $db, 'autoflow', [ 'ID' => $id, 'protName' => $id === 30 ? 'alice proto' : 'none', 'runID' => 77, 'expID' => 88, 'invID' => $inv,
         'operatorID' => 2, 'aprofileGUID' => $id === 30 ? $g[ 'AP' ] : null, 'analysisIDs' => $id === 30 ? '60' : 'NULL',
         'statusID' => $id === 30 ? 40 : null, 'gmpReviewID' => $id === 30 ? 50 : null, 'intensityID' => $id === 30 ? 70 : null,
         'failedID' => $id === 30 ? 80 : null, 'status' => 'EDITING', 'optimaName' => 'Optima A',
         'corrRadii' => 'NO', 'expAborted' => 'NO', 'gmpRun' => 'YES', 'devRecord' => 'NO', 'expType' => 'VELOCITY' ] );
   }
   ins( $db, 'autoflowHistory', [ 'ID' => 31, 'protName' => 'alice proto', 'runID' => 78, 'invID' => 3, 'operatorID' => 2,
      'analysisIDs' => 'NULL', 'status' => 'E-SIGNATURES', 'optimaName' => 'Optima A',
      'corrRadii' => 'NO', 'expAborted' => 'NO', 'gmpRun' => 'YES', 'devRecord' => 'NO', 'expType' => 'VELOCITY' ] );
   ins( $db, 'autoflowStatus', [ 'ID' => 40, 'autoflowID' => 30, 'importRI' => '{"Person":[{"ID":"6","fname":"Dave","lname":"Test","email":"dave@lab.test","level":"3"}]}' ] );
   ins( $db, 'autoflowGMPReportEsign', [ 'ID' => 50, 'autoflowID' => 30, 'autoflowName' => 'run',
      'operatorListJson' => '["2. Test, Super"]', 'reviewersListJson' => '["6. Test, Dave"]', 'approversListJson' => '["6. Test, Dave"]',
      'eSignStatusJson' => '{"to_sign":["6. Test, Dave"]}', 'createUpdateLogJson' => '{"Created by":[{"Person":"2. Test, Super"}]}', 'eSignStatusAll' => 'NO' ] );
   ins( $db, 'autoflowAnalysis', [ 'requestID' => 60, 'tripleName' => '1A280', 'filename' => 'run30', 'autoflowID' => 30, 'invID' => 3, 'currentHPCARID' => 600,
      'aprofileGUID' => $g[ 'AP' ], 'statusJson' => '{"processed":[{"2DSA":{"HPCAnalysisRequestID":"600"}}]}' ] );
   ins( $db, 'autoflowIntensity', [ 'ID' => 70, 'autoflowID' => 30, 'intensityRI' => '{}' ] );
   ins( $db, 'autoflowFailed', [ 'ID' => 80, 'autoflowID' => 30, 'failedStage' => 'x', 'failedMsg' => '{"msg":"y"}' ] );
   ins( $db, 'autoflowModelsLink', [ 'autoflowAnalysisID' => 60, 'autoflowID' => 30, 'modelsDesc' => '{"2DSA":[{"modelID":"300","editeddataID":"200"}]}' ] );
   ins( $db, 'autoflowGMPReport', [ 'ID' => 90, 'autoflowHistoryID' => 31, 'autoflowHistoryName' => 'run', 'protocolName' => 'alice proto', 'data' => $BLOB ] );
   ins( $db, 'autoflowAnalysisVelMwl', [ 'ID' => 95, 'autoflowID' => 30, 'channelDecisions' => '{"1A":{"decision":"ok","decisionByID":6,"models":{"S1":"' . $g[ 'M300' ] . '"}}}' ] );
   ## account audit, written in the server's zone (+05:00)
   ins( $db, 'people_audit', [ 'auditID' => 1, 'personID' => 3, 'user_email' => 'alice@lab.test', 'changed_by_personID' => 1, 'action' => 'UPDATE',
      'new_values' => '{"instrumentPermissions":"2"}', 'created_at' => '2026-01-01 12:00:00', 'created_at_utc' => 0 ] );
   ins( $db, 'people_audit', [ 'auditID' => 2, 'personID' => 4, 'user_email' => 'bob@lab.test', 'changed_by_personID' => 1, 'action' => 'UPDATE',
      'created_at' => '2026-01-01 12:00:00', 'created_at_utc' => 0 ] );
   ins( $db, 'referenceScan', [ 'ID' => 1, 'instrumentID' => 2, 'personID' => 3, 'type' => 'RI', 'referenceTime' => '2026-01-01', 'nWavelength' => 1, 'nPoints' => 1, 'startWavelength' => 280, 'stopWavelength' => 280, 'experimentIDs' => '10,15', 'data' => $BLOB ] );
   ins( $db, 'referenceScan', [ 'ID' => 2, 'instrumentID' => 1, 'personID' => 4, 'type' => 'RI', 'referenceTime' => '2026-01-01', 'nWavelength' => 1, 'nPoints' => 1, 'startWavelength' => 280, 'stopWavelength' => 280, 'experimentIDs' => '11', 'data' => $BLOB ] );
}

## [ table => CHECKSUM ] of every table of $db
function checksums( $db ) {
   $out = [];
   foreach ( col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$db' ORDER BY 1" ) as $t ) {
      $r = mysqli_fetch_row( q( "CHECKSUM TABLE `$db`.`$t`" ) );
      $out[ $t ] = $r[ 1 ];
   }
   return $out;
}

## rows of $t with these keys are in both databases and equal in every column they share but $skip
function same_rows( $src, $tgt, $t, $key, array $ids, array $skip = [] ) {
   if ( !has_table( $src, $t ) ) {
      return true;
   }
   $cs = array_diff( array_intersect( cols( $src, $t ), cols( $tgt, $t ) ), $skip );
   $eq = implode( ' AND ', array_map( function ( $c ) { return "s.`$c` <=> t.`$c`"; }, $cs ) );
   $in = implode( ',', $ids );
   $joined = (int) one( "SELECT COUNT(*) FROM `$src`.`$t` s JOIN `$tgt`.`$t` t ON s.`$key` = t.`$key` WHERE s.`$key` IN ($in)" );
   $diff = col( "SELECT s.`$key` FROM `$src`.`$t` s JOIN `$tgt`.`$t` t ON s.`$key` = t.`$key` WHERE s.`$key` IN ($in) AND NOT ( $eq )" );
   $want = (int) one( "SELECT COUNT(*) FROM `$src`.`$t` WHERE `$key` IN ($in)" );
   return check( $want === count( $ids ) && $joined === $want && !count( $diff ), "$t $in arrived unchanged" . ( count( $diff ) ? " (differ: " . implode( ',', $diff ) . ")" : '' )
                                                          . ( $joined !== $want ? " ($joined of $want there)" : '' ) );
}

function absent( $src, $tgt, $t, $key, array $ids ) {
   if ( !has_table( $src, $t ) ) {
      return true;
   }
   $in = implode( ',', $ids );
   ## present in the source, so its absence in the target means it was left out
   $src_n = (int) one( "SELECT COUNT(*) FROM `$src`.`$t` WHERE `$key` IN ($in)" );
   $tgt_g = (int) one( "SELECT COUNT(*) FROM `$src`.`$t` s JOIN `$tgt`.`$t` t ON s.`$key` = t.`$key` WHERE s.`$key` IN ($in)" );
   return check( $src_n === count( $ids ) && $tgt_g === 0, "$t $in left out" );
}

## a link table's rows for these parents are the same set in both
function same_links( $src, $tgt, $t, $col, array $ids ) {
   if ( !has_table( $src, $t ) ) {
      return true;
   }
   $cs = array_intersect( cols( $src, $t ), cols( $tgt, $t ) );
   $expr = "MD5(CONCAT_WS('|'," . implode( ',', array_map( function ( $c ) { return "COALESCE(HEX(`$c`),'N')"; }, $cs ) ) . "))";
   $in = implode( ',', $ids );
   $a = col( "SELECT $expr FROM `$src`.`$t` WHERE `$col` IN ($in) ORDER BY 1" );
   $b = col( "SELECT $expr FROM `$tgt`.`$t` WHERE `$col` IN ($in) ORDER BY 1" );
   return check( $a === $b && count( $a ), "$t rows for $col $in arrived unchanged" );
}

function scenario( $name, $sqldir ) {
   global $D, $DBU;
   $src = "uslims3_SRC_$name";
   $tgt = "uslims3_TGT_$name";
   echo "== source from us3_sql $name\n";
   build( $src, $sqldir );
   build( $tgt, "$D/sql-main" );
   populate( $src );
   newinst( $tgt, 'kim@client.test', [ 2 => 'other@us3.test', 3 => 'staff@us3.test' ] );
   $tgt_kim_pw = one( "SELECT password FROM `$tgt`.people WHERE email = 'kim@client.test'" );
   $who = "--person alice@lab.test --person ERIN@lab.test --person kim@client.test";
   sh( "rm -f $DBU/extract-*.tar; rm -rf $DBU/import-*" );

   ## refusals and --plan on export
   list( $rc, $out ) = tool( "--export --db $src --person nobody@lab.test" );
   check( $rc !== 0 && strpos( $out, 'matches 0 people' ) !== false, "export refuses an unknown email" );
   q( "ALTER TABLE `$src`.experiment ADD COLUMN fooID INT NULL" );
   list( $rc, $out ) = tool( "--export --db $src $who" );
   check( $rc !== 0 && strpos( $out, "column experiment.fooID" ) !== false, "export refuses an ID column it does not know" );
   q( "ALTER TABLE `$src`.experiment DROP COLUMN fooID" );
   q( "ALTER TABLE `$src`.lab ADD COLUMN `odd-name` INT NULL" );
   list( $rc, $out ) = tool( "--export --db $src $who --plan" );
   check( $rc !== 0 && strpos( $out, "will not put into SQL: odd-name" ) !== false, "export refuses a name that is not a plain identifier" );
   q( "ALTER TABLE `$src`.lab DROP COLUMN `odd-name`" );
   q( "UPDATE `$src`.HPCAnalysisResult SET queueStatus = 'running' WHERE HPCAnalysisResultID = 630" );
   list( $rc, $out ) = tool( "--export --db $src $who --plan" );
   check( $rc === 0 && strpos( $out, 'running: 1 (600)' ) !== false, "a result left 'running' with no job anywhere is only noted" );
   q( "INSERT INTO gfac.analysis ( gfacID, us3_db, status ) VALUES ( 'g600', '$src', 'RUNNING' )" );
   list( $rc, $out ) = tool( "--export --db $src $who" );
   check( $rc !== 0 && strpos( $out, 'gfac.analysis still holds job g600' ) !== false, "export refuses while gfac holds a chosen job" );
   q( "DELETE FROM gfac.analysis" );
   q( "UPDATE `$src`.HPCAnalysisResult SET queueStatus = 'completed' WHERE HPCAnalysisResultID = 630" );
   $before = checksums( $src );
   list( $rc, $out ) = tool( "--export --db $src $who --plan" );
   check( $rc === 0 && !count( glob( "$DBU/extract-*" ) ), "export --plan writes nothing" );
   if ( $rc ) {
      echo "$out\n";
   }
   check( strpos( $out, 'experiment 14 (run14) of carol@lab.test' ) !== false, "export --plan names other people's experiments it needs" );

   ## the export
   list( $rc, $out ) = tool( "--export --db $src $who" );
   $tars = glob( "$DBU/extract-$src-*.tar" );
   if ( !check( $rc === 0 && count( $tars ) === 1, "export writes a package" ) ) {
      echo "$out\n";
      return;
   }
   check( checksums( $src ) === $before, "export leaves the source as it was" );
   check( substr( sprintf( '%o', fileperms( $tars[ 0 ] ) ), -3 ) === '600', "the package is private (600)" );
   $tar = $tars[ 0 ];

   ## refusals and --plan on import
   $tbefore = checksums( $tgt );
   list( $rc, $out ) = tool( "--import $tar --db $tgt --plan" );
   check( $rc === 0 && checksums( $tgt ) === $tbefore && !in_array( '_dbutils_extract_staging', col( "SHOW DATABASES" ), true ),
          "import --plan changes nothing" );
   if ( $rc ) {
      echo "$out\n";
   }
   check( strpos( $out, 'people 8 is already in' ) !== false && strpos( $out, 'moves to' ) !== false, "import --plan names matches and moves" );
   q( "CREATE TRIGGER `$tgt`.lab_t BEFORE UPDATE ON `$tgt`.lab FOR EACH ROW SET NEW.room = NEW.room" );
   list( $rc, $out ) = tool( "--import $tar --db $tgt" );
   check( $rc !== 0 && strpos( $out, 'trigger lab.lab_t' ) !== false, "import refuses a target with triggers" );
   q( "DROP TRIGGER `$tgt`.lab_t" );
   q( "SET GLOBAL max_allowed_packet = 8192" );
   list( $rc, $out ) = tool( "--import $tar --db $tgt" );
   check( $rc !== 0 && strpos( $out, "more than this server's max_allowed_packet" ) !== false, "import refuses rows larger than the server's packet limit" );
   q( "SET GLOBAL max_allowed_packet = 268435456" );
   ## a package missing a row others need: the reference check rolls everything back
   $tw = "$D/tamper";
   sh( "rm -rf $tw && mkdir -p $tw && tar xf $tar -C $tw" );
   $pd = glob( "$tw/extract-*" )[ 0 ];
   sh( "gzip -dc $pd/data.sql.gz | grep -v '^INSERT INTO `lab` (.*VALUES (2,' | gzip -c > $pd/d2 && mv $pd/d2 $pd/data.sql.gz" );
   $m = json_decode( file_get_contents( "$pd/manifest.json" ), true );
   $m[ 'counts' ][ 'lab' ]--;
   file_put_contents( "$pd/manifest.json", json_encode( $m ) );
   sh( "cd $tw && tar cf tampered.tar " . basename( $pd ) );
   list( $rc, $out ) = tool( "--import $tw/tampered.tar --db $tgt" );
   check( $rc !== 0 && strpos( $out, 'would name nothing' ) !== false && strpos( $out, 'Rolled back' ) !== false,
          "import refuses a package whose references do not resolve" );
   check( checksums( $tgt ) === $tbefore, "the refused import changed nothing" );
   list( $rc, $out ) = tool( "--import $tar --db $tgt" );
   check( $rc !== 0 && strpos( $out, 'exists: an import is running or one failed' ) !== false, "import refuses while a staging database is left" );
   list( $rc ) = tool( "--drop-staging" );
   check( $rc === 0 && !in_array( '_dbutils_extract_staging', col( "SHOW DATABASES" ), true ), "--drop-staging removes it" );
   ## a manifest naming a table its data does not hold, whatever the name
   $m[ 'counts' ][ 'lab`; x' ] = 1;
   file_put_contents( "$pd/manifest.json", json_encode( $m ) );
   sh( "cd $tw && rm -f tampered.tar && tar cf tampered.tar " . basename( $pd ) );
   list( $rc, $out ) = tool( "--import $tw/tampered.tar --db $tgt --plan" );
   check( $rc !== 0 && strpos( $out, "are not the tables its data holds" ) !== false && checksums( $tgt ) === $tbefore,
          "import refuses a manifest whose tables are not the data's" );

   list( $rc, $out ) = tool( "--import $tar --db $tgt --add --plan" );
   check( $rc !== 0 && strpos( $out, 'is not in' ) !== false && checksums( $tgt ) === $tbefore,
          "--add refuses a target no import of these people filled" );

   ## the import, with root's defaults file named rather than in the current directory
   list( $rc, $out ) = tool( "--import $tar --db $tgt --mycnf /nonexistent/my.cnf" );
   check( $rc !== 0 && strpos( $out, '/nonexistent/my.cnf does not exist' ) !== false, "import names a missing --mycnf" );
   sh( "mkdir -p $D/conf && cp $DBU/my.cnf $D/conf/root.cnf && chmod 600 $D/conf/root.cnf" );
   list( $rc, $out ) = tool( "--import $tar --db $tgt --mycnf $D/conf/root.cnf" );
   if ( !check( $rc === 0, "import succeeds" ) ) {
      echo "$out\n";
      return;
   }

   ## chosen and named people
   same_rows( $src, $tgt, 'people', 'personID', [ 3, 7 ] );
   ## who comes along depends on which tables the source schema has
   $named = [ 4, 5 ];
   if ( has_table( $src, "people_audit" ) ) {
      $named[] = 1;
   }
   if ( has_table( $src, "autoflowStatus" ) || has_table( $src, "autoflowGMPReportEsign" ) || has_table( $src, "autoflowAnalysisVelMwl" ) ) {
      $named[] = 6;
   }
   foreach ( $named as $p ) {
      $r = mysqli_fetch_assoc( q( "SELECT s.personGUID = t.personGUID AS g, s.email = t.email AS e, t.password, t.activated, t.address"
                                  . " FROM `$src`.people s JOIN `$tgt`.people t USING (personID) WHERE personID = $p" ) );
      check( $r && $r[ 'g' ] && $r[ 'e' ] && $r[ 'password' ] === '' && $r[ 'activated' ] === '0' && $r[ 'address' ] === '',
             "named person $p came without login or address" );
   }
   foreach ( [ 2 => 'staff@us3.test', 8 => 'kim@client.test' ] as $p => $email ) {
      $r = mysqli_fetch_assoc( q( "SELECT t.personGUID = s.personGUID AS g, t.email FROM `$src`.people s JOIN `$tgt`.people t USING (personID) WHERE personID = $p" ) );
      check( $r && $r[ 'g' ] && $r[ 'email' ] === $email, "person $p, already in the target, now has the source's ID and GUID" );
   }
   check( one( "SELECT password FROM `$tgt`.people WHERE personID = 8" ) === $tgt_kim_pw, "the target's own login for that person is kept" );
   $other = one( "SELECT personID FROM `$tgt`.people WHERE email = 'other@us3.test'" );
   check( $other !== null && (int) $other > 8, "the target's other person moved out of the way" );
   $want = 3 + count( array_unique( array_merge( [ 2, 3, 7, 8 ], $named ) ) ) - 2;
   check( (int) one( "SELECT COUNT(*) FROM `$tgt`.people" ) === $want, "$want people in the target" );
   if ( !in_array( "userNamePAM", cols( $src, "people" ), true ) ) {
      check( one( "SELECT userNamePAM FROM `$tgt`.people WHERE personID = 3" ) === 'alice@lab.test', "userNamePAM set from email for a source that predates it" );
   }

   ## hardware: the target's own lab 1 kept, its instrument moved, its permit following both
   check( one( "SELECT name FROM `$tgt`.lab WHERE labID = 1" ) === "$tgt lab", "the target's lab 1 keeps its name" );
   same_rows( $src, $tgt, 'lab', 'labID', [ 2 ] );
   same_rows( $src, $tgt, 'instrument', 'instrumentID', [ 1, 2 ], [ 'optimaHost', 'optimaDBusername', 'optimaDBpassw' ] );
   check( one( "SELECT CONCAT( optimaHost, '/', optimaDBusername, '/', optimaDBpassw ) FROM `$tgt`.instrument WHERE instrumentID = 2" ) === '//',
          "the Optima login is blanked" );
   $tinst = one( "SELECT instrumentID FROM `$tgt`.instrument WHERE name = '$tgt XLA'" );
   check( $tinst !== null && (int) $tinst > 2, "the target's instrument moved out of the way" );
   check( one( "SELECT CONCAT( personID, '/', instrumentID ) FROM `$tgt`.permits WHERE permitID = 1" ) === "8/$tinst",
          "the target's permit follows its person and instrument" );
   same_rows( $src, $tgt, 'permits', 'permitID', [ 2 ] );
   absent( $src, $tgt, 'permits', 'permitID', [ 3 ] );
   same_rows( $src, $tgt, 'rotor', 'rotorID', [ 4 ] );
   same_rows( $src, $tgt, 'rotorCalibration', 'rotorCalibrationID', [ 4 ] );
   same_rows( $src, $tgt, 'channel', 'channelID', [ 1, 3, 4 ] );
   check( (int) one( "SELECT COUNT(*) FROM `$tgt`.channel" ) === 5, "the target's own channels moved out of the way" );

   ## data
   same_rows( $src, $tgt, 'experiment', 'experimentID', [ 10, 12, 13, 14, 15 ] );
   absent( $src, $tgt, 'experiment', 'experimentID', [ 11 ] );
   same_links( $src, $tgt, 'experimentPerson', 'experimentID', [ 10, 12, 13, 14, 15 ] );
   check( (int) one( "SELECT COUNT(*) FROM `$tgt`.experimentPerson WHERE experimentID = 11" ) === 0, "no owner rows for experiments left out" );
   same_rows( $src, $tgt, 'rawData', 'rawDataID', [ 100, 101, 103, 104, 108 ] );
   absent( $src, $tgt, 'rawData', 'rawDataID', [ 102, 105 ] );
   same_rows( $src, $tgt, 'editedData', 'editedDataID', [ 200, 203, 204, 208 ] );
   absent( $src, $tgt, 'editedData', 'editedDataID', [ 202 ] );
   same_rows( $src, $tgt, 'model', 'modelID', [ 300, 301, 302 ] );
   absent( $src, $tgt, 'model', 'modelID', [ 303 ] );
   same_links( $src, $tgt, 'modelPerson', 'modelID', [ 300, 301, 302 ] );
   same_rows( $src, $tgt, 'noise', 'noiseID', [ 400 ] );
   absent( $src, $tgt, 'noise', 'noiseID', [ 401 ] );
   same_rows( $src, $tgt, 'pcsa_modelrecs', 'mrecsID', [ 450 ] );
   same_rows( $src, $tgt, 'cell', 'cellID', [ 720 ] );
   absent( $src, $tgt, 'cell', 'cellID', [ 721 ] );
   same_rows( $src, $tgt, 'speedstep', 'speedstepID', [ 700 ] );
   same_rows( $src, $tgt, 'timestate', 'timestateID', [ 710 ] );
   same_rows( $src, $tgt, 'opticalSystemSetting', 'opticalSystemSettingID', [ 1 ] );
   same_rows( $src, $tgt, 'reportDocument', 'reportDocumentID', [ 500 ] );
   same_rows( $src, $tgt, 'report', 'reportID', [ 510 ] );
   same_rows( $src, $tgt, 'reportTriple', 'reportTripleID', [ 520 ] );
   same_rows( $src, $tgt, 'documentLink', 'documentLinkID', [ 530 ] );
   same_rows( $src, $tgt, 'HPCAnalysisRequest', 'HPCAnalysisRequestID', [ 600 ] );
   absent( $src, $tgt, 'HPCAnalysisRequest', 'HPCAnalysisRequestID', [ 601 ] );
   same_rows( $src, $tgt, 'HPCDataset', 'HPCDatasetID', [ 610 ] );
   same_rows( $src, $tgt, 'HPCRequestData', 'HPCRequestDataID', [ 620 ] );
   same_rows( $src, $tgt, 'HPCAnalysisResult', 'HPCAnalysisResultID', [ 630 ] );
   same_rows( $src, $tgt, 'HPCAnalysisResultData', 'HPCAnalysisResultDataID', [ 640, 641 ] );
   same_rows( $src, $tgt, '2DSA_Settings', '2DSA_SettingsID', [ 650 ] );
   same_rows( $src, $tgt, 'solution', 'solutionID', [ 800 ] );
   absent( $src, $tgt, 'solution', 'solutionID', [ 801 ] );
   same_rows( $src, $tgt, 'buffer', 'bufferID', [ 810 ] );
   same_links( $src, $tgt, 'bufferPerson', 'bufferID', [ 810 ] );
   same_links( $src, $tgt, 'bufferLink', 'bufferID', [ 810 ] );
   same_links( $src, $tgt, 'solutionBuffer', 'solutionID', [ 800 ] );
   same_links( $src, $tgt, 'solutionAnalyte', 'solutionID', [ 800 ] );
   same_links( $src, $tgt, 'experimentSolutionChannel', 'experimentID', [ 10 ] );
   same_rows( $src, $tgt, 'analyte', 'analyteID', [ 820 ] );
   same_rows( $src, $tgt, 'spectrum', 'spectrumID', [ 830 ] );
   same_rows( $src, $tgt, 'extinctionProfile', 'profileID', [ 840 ] );
   same_rows( $src, $tgt, 'project', 'projectID', [ 900 ] );
   absent( $src, $tgt, 'project', 'projectID', [ 901 ] );
   same_rows( $src, $tgt, 'image', 'imageID', [ 950 ] );
   absent( $src, $tgt, 'image', 'imageID', [ 951 ] );
   same_links( $src, $tgt, 'imageAnalyte', 'imageID', [ 950 ] );
   same_rows( $src, $tgt, 'protocol', 'protocolID', [ 1000 ] );
   same_links( $src, $tgt, 'protocolAprofile', 'protocolID', [ 1000 ] );
   same_rows( $src, $tgt, 'analysisprofile', 'aprofileID', [ 1010 ] );
   same_rows( $src, $tgt, 'autoflowReport', 'reportID', [ 1020 ] );
   same_rows( $src, $tgt, 'autoflowReportItem', 'reportItemID', [ 1021 ] );
   same_rows( $src, $tgt, 'autoflow', 'ID', [ 30 ] );
   absent( $src, $tgt, 'autoflow', 'ID', [ 32 ] );
   same_rows( $src, $tgt, 'autoflowHistory', 'ID', [ 31 ] );
   same_rows( $src, $tgt, 'autoflowStatus', 'ID', [ 40 ] );
   same_rows( $src, $tgt, 'autoflowGMPReportEsign', 'ID', [ 50 ] );
   same_rows( $src, $tgt, 'autoflowAnalysis', 'requestID', [ 60 ] );
   same_rows( $src, $tgt, 'autoflowIntensity', 'ID', [ 70 ] );
   same_rows( $src, $tgt, 'autoflowFailed', 'ID', [ 80 ] );
   same_rows( $src, $tgt, 'autoflowModelsLink', 'autoflowAnalysisID', [ 60 ] );
   same_rows( $src, $tgt, 'autoflowGMPReport', 'ID', [ 90 ] );
   same_rows( $src, $tgt, 'autoflowAnalysisVelMwl', 'ID', [ 95 ] );
   same_rows( $src, $tgt, 'referenceScan', 'ID', [ 1 ] );
   absent( $src, $tgt, 'referenceScan', 'ID', [ 2 ] );
   if ( has_table( $src, 'autoflow' ) && has_table( $src, 'autoflowHistory' ) ) {
      $ai = one( "SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$tgt' AND TABLE_NAME = 'autoflow'" );
      check( (int) $ai > 31, "autoflow's next ID is past autoflowHistory's" );
   }
   if ( has_table( $src, 'people_audit' ) ) {
      same_rows( $src, $tgt, 'people_audit', 'auditID', [ 1 ], [ 'created_at', 'created_at_utc' ] );
      check( one( "SELECT CONCAT( created_at, '/', created_at_utc ) FROM `$tgt`.people_audit WHERE auditID = 1" ) === '2026-01-01 07:00:00/1',
             "people_audit converted from the source's zone (+05:00) to UTC" );
      absent( $src, $tgt, 'people_audit', 'auditID', [ 2 ] );
   }

   ## a second import: the target is no longer new
   $tafter = checksums( $tgt );
   list( $rc, $out ) = tool( "--import $tar --db $tgt" );
   check( $rc !== 0 && strpos( $out, 'must be a newly created instance' ) !== false && checksums( $tgt ) === $tafter,
          "a second import is refused and changes nothing" );

   ## --add: the chosen people go on working in the source; the target has a change of its own
   q( "UPDATE `$tgt`.people SET password = 'reset-in-target' WHERE personID = 3" );
   ## 20: the first import moved the target's own person to 9, the next ID above the package
   person( $src, 20, 'frank@lab.test', 'Frank' );
   ins( $src, 'experiment', [ 'experimentID' => 16, 'runID' => 'run16', 'labID' => 2, 'instrumentID' => 2, 'operatorID' => 3, 'rotorID' => 4,
      'rotorCalibrationID' => 4, 'experimentGUID' => guid(), 'type' => 'velocity', 'dateBegin' => '2026-02-02 02:02:02', 'label' => 'exp 16' ] );
   ins( $src, 'experimentPerson', [ 'experimentID' => 16, 'personID' => 3 ] );
   ins( $src, 'solution', [ 'solutionID' => 802, 'solutionGUID' => guid(), 'description' => 'alice solution 2' ] );
   ins( $src, 'solutionPerson', [ 'solutionID' => 802, 'personID' => 3 ] );
   ins( $src, 'solutionBuffer', [ 'solutionID' => 802, 'bufferID' => 810 ] );
   ins( $src, 'rawData', [ 'rawDataID' => 109, 'rawDataGUID' => guid(), 'label' => 'raw 109', 'filename' => 'run.109.auc', 'data' => $GLOBALS[ 'BLOB' ] . 'new',
      'experimentID' => 16, 'solutionID' => 802, 'channelID' => 3 ] );
   ins( $src, 'editedData', [ 'editedDataID' => 209, 'rawDataID' => 109, 'editGUID' => guid(), 'label' => 'edit 209', 'data' => '<edit>209</edit>', 'filename' => 'run.209.xml' ] );
   $mg = guid();
   ins( $src, 'model', [ 'modelID' => 304, 'editedDataID' => 209, 'modelGUID' => $mg, 'description' => 'model 304', 'xml' => '<model/>', 'variance' => 0.5 ] );
   ins( $src, 'modelPerson', [ 'modelID' => 304, 'personID' => 20 ] );
   ins( $src, 'noise', [ 'noiseID' => 402, 'noiseGUID' => guid(), 'editedDataID' => 209, 'modelID' => 304, 'modelGUID' => $mg, 'noiseType' => 'ti_noise', 'xml' => '<n/>' ] );
   $inv = one( "SELECT personGUID FROM `$src`.people WHERE personID = 3" );
   ins( $src, 'HPCAnalysisRequest', [ 'HPCAnalysisRequestID' => 602, 'HPCAnalysisRequestGUID' => guid(), 'investigatorGUID' => $inv, 'submitterGUID' => $inv,
      'email' => 'x@lab.test', 'experimentID' => 16, 'clusterName' => 'c', 'method' => '2DSA', 'requestXMLFile' => '<US_JobSubmit/>' ] );
   ins( $src, 'HPCAnalysisResult', [ 'HPCAnalysisResultID' => 632, 'HPCAnalysisRequestID' => 602, 'queueStatus' => 'completed', 'gfacID' => 'g602' ] );
   ins( $src, 'HPCAnalysisResultData', [ 'HPCAnalysisResultDataID' => 642, 'HPCAnalysisResultID' => 632, 'HPCAnalysisResultType' => 'model', 'resultID' => 304 ] );
   sh( "rm -f $DBU/extract-*.tar" );
   list( $rc, $out ) = tool( "--export --db $src $who" );
   $tars = glob( "$DBU/extract-$src-*.tar" );
   if ( !check( $rc === 0 && count( $tars ) === 1, "a second export, with the new work" ) ) {
      return;
   }
   $tar2 = $tars[ 0 ];
   rename( $tar2, "$D/second.tar" );
   $tar2 = "$D/second.tar";
   $tnow = checksums( $tgt );
   ## a row of the target's own under an ID the package needs
   ins( $tgt, 'experiment', [ 'experimentID' => 16, 'runID' => 'mine', 'labID' => 1, 'instrumentID' => 1, 'experimentGUID' => guid(), 'type' => 'velocity',
      'dateBegin' => '2026-03-03 03:03:03' ] );
   $tmine = checksums( $tgt );
   list( $rc, $out ) = tool( "--import $tar2 --db $tgt --add" );
   check( $rc !== 0 && strpos( $out, 'experiment: 1 row(s) under the same ID differ' ) !== false && checksums( $tgt ) === $tmine,
          "--add refuses when a row of the target's own has an ID the package needs" );
   q( "DELETE FROM `$tgt`.experiment WHERE experimentID = 16" );
   ## a row changed in the source since the target got it
   $lu = one( "SELECT lastUpdated FROM `$src`.rawData WHERE rawDataID = 100" );
   q( "UPDATE `$src`.rawData SET label = 'relabelled' WHERE rawDataID = 100" );
   sh( "rm -f $DBU/extract-*.tar" );
   list( $rc, $out ) = tool( "--export --db $src $who" );
   $tar3 = glob( "$DBU/extract-$src-*.tar" )[ 0 ];
   list( $rc, $out ) = tool( "--import $tar3 --db $tgt --add" );
   check( $rc !== 0 && strpos( $out, 'rawData: 1 row(s) under the same ID differ' ) !== false && checksums( $tgt ) === $tnow,
          "--add refuses a row the source changed since" );
   q( "UPDATE `$src`.rawData SET label = 'raw 100', lastUpdated = " . ( $lu === null ? "NULL" : "'$lu'" ) . " WHERE rawDataID = 100" );
   sh( "rm -f $tar3" );
   list( $rc, $out ) = tool( "--import $tar2 --db $tgt --add --plan" );
   check( $rc === 0 && checksums( $tgt ) === $tnow && strpos( $out, 'experiment' ) !== false && preg_match( '/experiment\s+\d+ already in \S+,\s+1 new/', $out ),
          "--add --plan counts the new rows and changes nothing" );
   list( $rc, $out ) = tool( "--import $tar2 --db $tgt --add --mycnf $D/conf/root.cnf" );
   if ( !check( $rc === 0, "--add succeeds" ) ) {
      return;
   }
   same_rows( $src, $tgt, 'experiment', 'experimentID', [ 16 ] );
   same_links( $src, $tgt, 'experimentPerson', 'experimentID', [ 16 ] );
   same_rows( $src, $tgt, 'rawData', 'rawDataID', [ 109 ] );
   same_rows( $src, $tgt, 'editedData', 'editedDataID', [ 209 ] );
   same_rows( $src, $tgt, 'model', 'modelID', [ 304 ] );
   same_links( $src, $tgt, 'modelPerson', 'modelID', [ 304 ] );
   same_rows( $src, $tgt, 'noise', 'noiseID', [ 402 ] );
   same_rows( $src, $tgt, 'solution', 'solutionID', [ 802 ] );
   same_links( $src, $tgt, 'solutionBuffer', 'solutionID', [ 802 ] );
   same_rows( $src, $tgt, 'HPCAnalysisRequest', 'HPCAnalysisRequestID', [ 602 ] );
   same_rows( $src, $tgt, 'HPCAnalysisResult', 'HPCAnalysisResultID', [ 632 ] );
   same_rows( $src, $tgt, 'HPCAnalysisResultData', 'HPCAnalysisResultDataID', [ 642 ] );
   check( one( "SELECT CONCAT( password, '/', activated ) FROM `$tgt`.people WHERE personID = 20" ) === '/0', "a newly named person came without login" );
   check( one( "SELECT password FROM `$tgt`.people WHERE personID = 3" ) === 'reset-in-target', "the target's own change to a person is kept" );
   check( (int) one( "SELECT COUNT(*) FROM `$tgt`.experiment" ) === 6, "6 experiments in the target" );
   same_rows( $src, $tgt, 'rawData', 'rawDataID', [ 100, 101, 103, 104, 108 ] );
   $tadd = checksums( $tgt );
   list( $rc, $out ) = tool( "--import $tar2 --db $tgt --add" );
   check( $rc === 0 && strpos( $out, 'added 0 rows' ) !== false && checksums( $tgt ) === $tadd, "a second --add of the same package adds nothing" );
}

list( $rc, $out ) = tool( "" );
check( $rc === 0 && strpos( $out, 'usage:' ) !== false && !count( glob( "$DBU/extract-*" ) ), "no arguments: help only" );
foreach ( [ 'main', 'q3', 'old' ] as $name ) {
   scenario( $name, "$D/sql-$name" );
}
echo $fail ? "FAILURES (extract)\n" : "extract: all passed\n";
exit( $fail );
