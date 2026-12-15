<?php
## Table map, selection, package writer and importer for uslims_extract.php.
## Requires utility.php.
##
## The extract keeps every source row's integer ID. Those IDs are stored in many places no
## foreign key names (implicit columns, protocol and analysis-profile XML, autoflow and GMP
## e-sign JSON, HPC request XML), so renumbering incoming rows would need every one of them
## rewritten. Instead the import moves the few rows a newly created target instance already
## holds out of the way, and refuses a target that holds more than that.

define( 'EXTRACT_FORMAT', 1 );
define( 'EXTRACT_STAGING_DB', '_dbutils_extract_staging' );
define( 'EXTRACT_CHUNK', 500 );

## The table map. Per table:
##   key      integer primary key the extract selects rows by
##   sel      [ column, table ]: a table without such a key; its rows are those whose column
##            holds an included row of that table (an owner link comes with its object)
##   guid     the table's GUID column
##   match    how the import finds the same row already in the target: 'guid', 'email'
##            (people) or 'key' (fixed IDs that are the same in every instance)
##   own      rules that make a row part of the chosen data:
##            [ 'where' => column, 'parent' => table, 'pcol' => parent column (default key),
##              'via' => link table, 'pick' => link column ]; only the parent's chosen rows count
##   with     rows that always come with an included parent (status follows the parent):
##            [ 'where' => column, 'parent' => table, 'type' => [ column, value ] ]
##   refs     column => [ [ 'to' => 'table|table', 'by' => column, 'none' => [ values ],
##            'when' => [ column, value ] ], ... ]: rows this one needs (they come as dependencies)
##   embedded column => parser: IDs inside text (see extract_parse_*)
##   ignore   columns that look like IDs but are not references to this database
##   never    rows of this table are never exported
## Every column whose name ends in ID, GUID or IDs must be named somewhere in its table's entry;
## the export refuses a source with an unknown table or such a column (a newer schema).
function extract_map() {
   $person = [ [ 'to' => 'people' ] ];
   $hpcreq = [ 'where' => 'HPCAnalysisRequestID', 'parent' => 'HPCAnalysisRequest' ];
   $af     = [ [ 'where' => 'autoflowID', 'parent' => 'autoflow' ],
               [ 'where' => 'autoflowID', 'parent' => 'autoflowHistory' ] ];
   $afref  = [ [ 'to' => 'autoflow|autoflowHistory' ] ];
   $oss    = [ 'key' => null, 'with' => [ [ 'where' => 'opticalSystemSettingID', 'parent' => 'opticalSystemSetting' ] ] ];
   $status_cols = [ 'importRI', 'importIP', 'editRI', 'editIP', 'GMPreport', 'stopOptima', 'skipOptima',
                    'createdGMPrun', 'analysisABDE', 'analysisVelMwl' ];
   $esign_cols  = [ 'operatorListJson', 'reviewersListJson', 'approversListJson', 'smeListJson',
                    'eSignStatusJson', 'createUpdateLogJson' ];

   $m = [];

   ## people, their audit trail and permits
   $m[ 'people' ] = [ 'key' => 'personID', 'guid' => 'personGUID', 'match' => 'email' ];
   $m[ 'people_audit' ] = [ 'key' => 'auditID',
      'own'      => [ [ 'where' => 'personID', 'parent' => 'people' ] ],
      'refs'     => [ 'personID' => $person, 'changed_by_personID' => $person ],
      'embedded' => [ 'old_values' => 'extract_parse_audit_values', 'new_values' => 'extract_parse_audit_values' ] ];
   $m[ 'permits' ] = [ 'key' => 'permitID',
      'own'  => [ [ 'where' => 'personID', 'parent' => 'people' ] ],
      'refs' => [ 'personID' => $person, 'collaboratorID' => $person,
                  'instrumentID' => [ [ 'to' => 'instrument', 'none' => [ 0 ] ] ] ] ];
   $m[ 'personal_access_tokens' ] = [ 'key' => 'id', 'never' => true, 'ignore' => [ 'tokenable_id' ] ];

   ## projects
   $m[ 'project' ] = [ 'key' => 'projectID', 'guid' => 'projectGUID', 'match' => 'guid',
      'own' => [ [ 'via' => 'projectPerson', 'pick' => 'projectID', 'where' => 'personID', 'parent' => 'people' ] ] ];
   $m[ 'projectPerson' ] = [ 'sel' => [ 'projectID', 'project' ], 'refs' => [ 'personID' => $person ] ];

   ## hardware
   $m[ 'lab' ] = [ 'key' => 'labID', 'guid' => 'labGUID', 'match' => 'guid' ];
   $m[ 'instrument' ] = [ 'key' => 'instrumentID',
      'refs' => [ 'labID' => [ [ 'to' => 'lab' ] ],
                  'radialCalID' => [ [ 'to' => 'radialCalibration', 'none' => [ 0 ] ] ] ] ];
   $m[ 'abstractRotor' ] = [ 'key' => 'abstractRotorID', 'guid' => 'abstractRotorGUID', 'match' => 'key' ];
   $m[ 'rotor' ] = [ 'key' => 'rotorID', 'guid' => 'rotorGUID', 'match' => 'guid',
      'refs' => [ 'abstractRotorID' => [ [ 'to' => 'abstractRotor' ] ], 'labID' => [ [ 'to' => 'lab' ] ] ] ];
   $m[ 'rotorCalibration' ] = [ 'key' => 'rotorCalibrationID', 'guid' => 'rotorCalibrationGUID', 'match' => 'guid',
      'refs' => [ 'rotorID' => [ [ 'to' => 'rotor' ] ],
                  'calibrationExperimentID' => [ [ 'to' => 'experiment', 'none' => [ 0, -1 ] ] ] ] ];
   $m[ 'radialCalibration' ] = [ 'key' => 'radialCalID', 'guid' => 'radialCalGUID', 'match' => 'guid',
      'refs' => [ 'rotorCalID' => [ [ 'to' => 'rotorCalibration', 'none' => [ 0 ] ] ] ] ];
   $m[ 'abstractCenterpiece' ] = [ 'key' => 'abstractCenterpieceID', 'guid' => 'abstractCenterpieceGUID', 'match' => 'key' ];
   $m[ 'abstractChannel' ] = [ 'key' => 'abstractChannelID', 'guid' => 'abstractChannelGUID', 'match' => 'guid' ];
   $m[ 'channel' ] = [ 'key' => 'channelID', 'guid' => 'channelGUID', 'match' => 'guid',
      'refs' => [ 'abstractChannelID' => [ [ 'to' => 'abstractChannel' ] ] ] ];

   ## experiments and their data
   $m[ 'experiment' ] = [ 'key' => 'experimentID', 'guid' => 'experimentGUID', 'match' => 'guid',
      'own'    => [ [ 'via' => 'experimentPerson', 'pick' => 'experimentID', 'where' => 'personID', 'parent' => 'people' ] ],
      'refs'   => [ 'projectID' => [ [ 'to' => 'project', 'none' => [ 0 ] ] ],
                    'labID' => [ [ 'to' => 'lab', 'none' => [ 0 ] ] ],
                    'instrumentID' => [ [ 'to' => 'instrument', 'none' => [ 0 ] ] ],
                    'operatorID' => [ [ 'to' => 'people', 'none' => [ 0 ] ] ],
                    'rotorID' => [ [ 'to' => 'rotor', 'none' => [ 0 ] ] ],
                    'rotorCalibrationID' => [ [ 'to' => 'rotorCalibration', 'none' => [ 0 ] ] ],
                    ## centrifugeProtocol holds the protocol's GUID (new_experiment's parameter order)
                    'protocolGUID' => [ [ 'to' => 'protocol', 'by' => 'protocolGUID' ] ],
                    'centrifugeProtocol' => [ [ 'to' => 'protocol', 'by' => 'protocolGUID' ] ] ],
      'ignore' => [ 'runID' ] ];
   $m[ 'experimentPerson' ] = [ 'sel' => [ 'experimentID', 'experiment' ], 'refs' => [ 'personID' => $person ] ];
   $m[ 'experimentSolutionChannel' ] = [ 'sel' => [ 'experimentID', 'experiment' ],
      'refs' => [ 'solutionID' => [ [ 'to' => 'solution' ] ], 'channelID' => [ [ 'to' => 'channel' ] ] ] ];
   $m[ 'experimentProtocol' ] = [ 'sel' => [ 'experimentID', 'experiment' ], 'refs' => [ 'protocolID' => [ [ 'to' => 'protocol' ] ] ] ];
   $m[ 'cell' ] = [ 'key' => 'cellID', 'guid' => 'cellGUID', 'match' => 'guid',
      'own'  => [ [ 'where' => 'experimentID', 'parent' => 'experiment' ] ],
      'refs' => [ 'abstractCenterpieceID' => [ [ 'to' => 'abstractCenterpiece', 'none' => [ 0 ] ] ],
                  'experimentID' => [ [ 'to' => 'experiment' ] ] ] ];
   $m[ 'speedstep' ] = [ 'key' => 'speedstepID', 'with' => [ [ 'where' => 'experimentID', 'parent' => 'experiment' ] ],
      'refs' => [ 'experimentID' => [ [ 'to' => 'experiment' ] ] ] ];
   $m[ 'timestate' ] = [ 'key' => 'timestateID', 'own' => [ [ 'where' => 'experimentID', 'parent' => 'experiment' ] ],
      'refs' => [ 'experimentID' => [ [ 'to' => 'experiment' ] ] ] ];
   $m[ 'rawData' ] = [ 'key' => 'rawDataID', 'guid' => 'rawDataGUID', 'match' => 'guid',
      'own'  => [ [ 'where' => 'experimentID', 'parent' => 'experiment' ] ],
      'refs' => [ 'experimentID' => [ [ 'to' => 'experiment' ] ],
                  'solutionID' => [ [ 'to' => 'solution', 'none' => [ 0 ] ] ],
                  'channelID' => [ [ 'to' => 'channel', 'none' => [ 0 ] ] ] ] ];
   $m[ 'opticalSystemSetting' ] = [ 'key' => 'opticalSystemSettingID', 'guid' => 'opticalSystemSettingGUID', 'match' => 'guid',
      'with' => [ [ 'where' => 'rawDataID', 'parent' => 'rawData' ] ],
      'refs' => [ 'rawDataID' => [ [ 'to' => 'rawData', 'none' => [ 0 ] ] ], 'channelID' => [ [ 'to' => 'channel', 'none' => [ 0 ] ] ] ] ];
   foreach ( [ 'avivFluorescence', 'beckmanRadialAbsorbance', 'beckmanWavelengthAbsorbance', 'beckmanInterference',
               'multiWavelengthSystem', 'otherOpticalSystem' ] as $t ) {
      $m[ $t ] = $oss;
      $m[ $t ][ 'key' ] = $t . 'ID';
   }
   $m[ 'editedData' ] = [ 'key' => 'editedDataID', 'guid' => 'editGUID', 'match' => 'guid',
      'own'  => [ [ 'where' => 'rawDataID', 'parent' => 'rawData' ] ],
      'refs' => [ 'rawDataID' => [ [ 'to' => 'rawData', 'none' => [ 0 ] ] ] ] ];
   $m[ 'model' ] = [ 'key' => 'modelID', 'guid' => 'modelGUID', 'match' => 'guid',
      'own'  => [ [ 'where' => 'editedDataID', 'parent' => 'editedData' ],
                  [ 'via' => 'modelPerson', 'pick' => 'modelID', 'where' => 'personID', 'parent' => 'people' ] ],
      'refs' => [ 'editedDataID' => [ [ 'to' => 'editedData', 'none' => [ 0 ] ] ] ] ];
   $m[ 'modelPerson' ] = [ 'sel' => [ 'modelID', 'model' ], 'refs' => [ 'personID' => $person ] ];
   $m[ 'noise' ] = [ 'key' => 'noiseID', 'guid' => 'noiseGUID', 'match' => 'guid',
      'own'  => [ [ 'where' => 'editedDataID', 'parent' => 'editedData' ] ],
      ## modelID 0 is "no model"; gridctl writes 1 first and then the real one, so the GUID decides
      'refs' => [ 'editedDataID' => [ [ 'to' => 'editedData', 'none' => [ 0 ] ] ],
                  'modelGUID' => [ [ 'to' => 'model', 'by' => 'modelGUID' ] ] ],
      'ignore' => [ 'modelID' ] ];
   $m[ 'pcsa_modelrecs' ] = [ 'key' => 'mrecsID', 'guid' => 'mrecsGUID', 'match' => 'guid',
      'own'  => [ [ 'where' => 'editedDataID', 'parent' => 'editedData' ] ],
      'refs' => [ 'editedDataID' => [ [ 'to' => 'editedData', 'none' => [ 0 ] ] ],
                  'modelID' => [ [ 'to' => 'model', 'none' => [ 0 ] ] ] ] ];
   $m[ 'reportDocument' ] = [ 'key' => 'reportDocumentID', 'guid' => 'reportDocumentGUID', 'match' => 'guid',
      'own'  => [ [ 'where' => 'editedDataID', 'parent' => 'editedData' ] ],
      'refs' => [ 'editedDataID' => [ [ 'to' => 'editedData', 'none' => [ 0 ] ] ] ] ];
   $m[ 'report' ] = [ 'key' => 'reportID', 'guid' => 'reportGUID', 'match' => 'guid',
      'own'    => [ [ 'where' => 'experimentID', 'parent' => 'experiment' ],
                    [ 'via' => 'reportPerson', 'pick' => 'reportID', 'where' => 'personID', 'parent' => 'people' ] ],
      'refs'   => [ 'experimentID' => [ [ 'to' => 'experiment', 'none' => [ 0 ] ] ] ],
      'ignore' => [ 'runID' ] ];
   $m[ 'reportPerson' ] = [ 'sel' => [ 'reportID', 'report' ], 'refs' => [ 'personID' => $person ] ];
   $m[ 'reportTriple' ] = [ 'key' => 'reportTripleID', 'guid' => 'reportTripleGUID', 'match' => 'guid',
      'with'   => [ [ 'where' => 'reportID', 'parent' => 'report' ] ],
      ## always -1 (desktop us_report.cpp)
      'ignore' => [ 'resultID' ] ];
   $m[ 'documentLink' ] = [ 'key' => 'documentLinkID',
      'with' => [ [ 'where' => 'reportTripleID', 'parent' => 'reportTriple' ] ],
      'refs' => [ 'reportDocumentID' => [ [ 'to' => 'reportDocument' ] ] ] ];

   ## solutions, buffers, analytes
   $m[ 'solution' ] = [ 'key' => 'solutionID', 'guid' => 'solutionGUID', 'match' => 'guid',
      'own' => [ [ 'via' => 'solutionPerson', 'pick' => 'solutionID', 'where' => 'personID', 'parent' => 'people' ] ] ];
   $m[ 'solutionPerson' ] = [ 'sel' => [ 'solutionID', 'solution' ], 'refs' => [ 'personID' => $person ] ];
   $m[ 'solutionBuffer' ] = [ 'sel' => [ 'solutionID', 'solution' ], 'refs' => [ 'bufferID' => [ [ 'to' => 'buffer' ] ] ] ];
   $m[ 'solutionAnalyte' ] = [ 'sel' => [ 'solutionID', 'solution' ], 'refs' => [ 'analyteID' => [ [ 'to' => 'analyte' ] ] ] ];
   $m[ 'buffer' ] = [ 'key' => 'bufferID', 'guid' => 'bufferGUID', 'match' => 'guid',
      'own' => [ [ 'via' => 'bufferPerson', 'pick' => 'bufferID', 'where' => 'personID', 'parent' => 'people' ] ] ];
   $m[ 'bufferPerson' ] = [ 'sel' => [ 'bufferID', 'buffer' ], 'refs' => [ 'personID' => $person ] ];
   $m[ 'bufferComponent' ] = [ 'key' => 'bufferComponentID', 'match' => 'key' ];
   $m[ 'bufferLink' ] = [ 'sel' => [ 'bufferID', 'buffer' ], 'refs' => [ 'bufferComponentID' => [ [ 'to' => 'bufferComponent' ] ] ] ];
   $m[ 'analyte' ] = [ 'key' => 'analyteID', 'guid' => 'analyteGUID', 'match' => 'guid',
      'own' => [ [ 'via' => 'analytePerson', 'pick' => 'analyteID', 'where' => 'personID', 'parent' => 'people' ] ] ];
   $m[ 'analytePerson' ] = [ 'sel' => [ 'analyteID', 'analyte' ], 'refs' => [ 'personID' => $person ] ];
   $m[ 'spectrum' ] = [ 'key' => 'spectrumID',
      'with' => [ [ 'where' => 'componentID', 'parent' => 'buffer', 'type' => [ 'componentType', 'Buffer' ] ],
                  [ 'where' => 'componentID', 'parent' => 'analyte', 'type' => [ 'componentType', 'Analyte' ] ] ] ];
   $m[ 'extinctionProfile' ] = [ 'key' => 'profileID',
      'with' => [ [ 'where' => 'componentID', 'parent' => 'buffer', 'type' => [ 'componentType', 'Buffer' ] ],
                  [ 'where' => 'componentID', 'parent' => 'analyte', 'type' => [ 'componentType', 'Analyte' ] ],
                  [ 'where' => 'componentID', 'parent' => 'solution', 'type' => [ 'componentType', 'Sample' ] ] ] ];

   ## images
   $m[ 'image' ] = [ 'key' => 'imageID', 'guid' => 'imageGUID', 'match' => 'guid',
      'own' => [ [ 'via' => 'imagePerson', 'pick' => 'imageID', 'where' => 'personID', 'parent' => 'people' ] ] ];
   $m[ 'imagePerson' ] = [ 'sel' => [ 'imageID', 'image' ], 'refs' => [ 'personID' => $person ] ];
   $m[ 'imageProject' ] = [ 'sel' => [ 'imageID', 'image' ], 'refs' => [ 'projectID' => [ [ 'to' => 'project' ] ] ] ];
   $m[ 'imageBuffer' ] = [ 'sel' => [ 'imageID', 'image' ], 'refs' => [ 'bufferID' => [ [ 'to' => 'buffer' ] ] ] ];
   $m[ 'imageAnalyte' ] = [ 'sel' => [ 'imageID', 'image' ], 'refs' => [ 'analyteID' => [ [ 'to' => 'analyte' ] ] ] ];
   $m[ 'imageSolution' ] = [ 'sel' => [ 'imageID', 'image' ], 'refs' => [ 'solutionID' => [ [ 'to' => 'solution' ] ] ] ];

   ## protocols and analysis profiles
   $m[ 'protocol' ] = [ 'key' => 'protocolID', 'guid' => 'protocolGUID', 'match' => 'guid',
      'own'      => [ [ 'via' => 'protocolPerson', 'pick' => 'protocolID', 'where' => 'personID', 'parent' => 'people' ] ],
      'refs'     => [ 'rotorID' => [ [ 'to' => 'rotor', 'none' => [ 0, -1 ] ] ],
                      'aprofileGUID' => [ [ 'to' => 'analysisprofile', 'by' => 'aprofileGUID' ] ] ],
      'embedded' => [ 'xml' => 'extract_parse_protocol_xml' ] ];
   $m[ 'protocolPerson' ] = [ 'sel' => [ 'protocolID', 'protocol' ], 'refs' => [ 'personID' => $person ] ];
   $m[ 'protocolAprofile' ] = [ 'sel' => [ 'protocolID', 'protocol' ], 'refs' => [ 'aprofileID' => [ [ 'to' => 'analysisprofile' ] ] ] ];
   $m[ 'analysisprofile' ] = [ 'key' => 'aprofileID', 'guid' => 'aprofileGUID', 'match' => 'guid',
      'embedded' => [ 'xml' => 'extract_parse_aprofile_xml' ] ];

   ## HPC analyses
   $m[ 'HPCAnalysisRequest' ] = [ 'key' => 'HPCAnalysisRequestID', 'guid' => 'HPCAnalysisRequestGUID', 'match' => 'guid',
      'own'      => [ [ 'where' => 'experimentID', 'parent' => 'experiment' ],
                      [ 'where' => 'investigatorGUID', 'parent' => 'people', 'pcol' => 'personGUID' ] ],
      'refs'     => [ 'experimentID' => [ [ 'to' => 'experiment', 'none' => [ 0 ] ] ],
                      'investigatorGUID' => [ [ 'to' => 'people', 'by' => 'personGUID' ] ],
                      'submitterGUID' => [ [ 'to' => 'people', 'by' => 'personGUID' ] ] ],
      'embedded' => [ 'requestXMLFile' => 'extract_parse_request_xml' ] ];
   $m[ 'HPCDataset' ] = [ 'key' => 'HPCDatasetID', 'with' => [ $hpcreq ],
      'refs' => [ 'editedDataID' => [ [ 'to' => 'editedData', 'none' => [ 0 ] ] ] ] ];
   $m[ 'HPCRequestData' ] = [ 'key' => 'HPCRequestDataID', 'with' => [ [ 'where' => 'HPCDatasetID', 'parent' => 'HPCDataset' ] ],
      'refs' => [ 'noiseID' => [ [ 'to' => 'noise', 'none' => [ 0 ] ] ] ] ];
   $m[ 'HPCAnalysisResult' ] = [ 'key' => 'HPCAnalysisResultID', 'with' => [ $hpcreq ], 'ignore' => [ 'gfacID' ] ];
   $m[ 'HPCAnalysisResultData' ] = [ 'key' => 'HPCAnalysisResultDataID',
      'with' => [ [ 'where' => 'HPCAnalysisResultID', 'parent' => 'HPCAnalysisResult' ] ],
      ## resultID names a model, noise or mrecs row by type; for job_stats it is not an ID
      'refs' => [ 'resultID' => [ [ 'to' => 'model', 'when' => [ 'HPCAnalysisResultType', 'model' ], 'none' => [ 0 ] ],
                                  [ 'to' => 'noise', 'when' => [ 'HPCAnalysisResultType', 'noise' ], 'none' => [ 0 ] ],
                                  [ 'to' => 'pcsa_modelrecs', 'when' => [ 'HPCAnalysisResultType', 'mrecs' ], 'none' => [ 0 ] ] ] ] ];
   foreach ( [ '2DSA_Settings', '2DSA_CG_Settings', '2DSA_MW_Settings', 'GA_Settings', 'GA_MW_Settings', 'GA_SC_Settings',
               'DMGA_Settings', 'PCSA_Settings' ] as $t ) {
      $m[ $t ] = [ 'key' => $t . 'ID', 'with' => [ $hpcreq ] ];
   }
   $m[ '2DSA_CG_Settings' ][ 'refs' ] = [ 'CG_modelID' => [ [ 'to' => 'model', 'none' => [ 0 ] ] ] ];
   $m[ 'DMGA_Settings' ][ 'refs' ]    = [ 'DC_modelID' => [ [ 'to' => 'model', 'none' => [ 0 ] ] ] ];
   $m[ 'HPCSoluteData' ] = [ 'key' => 'HPCSoluteDataID', 'with' => [ [ 'where' => 'GA_SettingsID', 'parent' => 'GA_Settings' ] ] ];

   ## GMP autoflow. autoflowHistory is the autoflow row moved, with the same ID, so a child's
   ## autoflowID names either table; likewise autoflowAnalysis and autoflowAnalysisHistory.
   ## autoflow.expID and runID are the Optima's own IDs.
   foreach ( [ 'autoflow', 'autoflowHistory' ] as $t ) {
      $m[ $t ] = [ 'key' => 'ID',
         'own'      => [ [ 'where' => 'invID', 'parent' => 'people' ] ],
         'refs'     => [ 'invID' => $person, 'operatorID' => [ [ 'to' => 'people', 'none' => [ 0 ] ] ],
                         'intensityID' => [ [ 'to' => 'autoflowIntensity', 'none' => [ 0 ] ] ],
                         'statusID' => [ [ 'to' => 'autoflowStatus', 'none' => [ 0 ] ] ],
                         'failedID' => [ [ 'to' => 'autoflowFailed', 'none' => [ 0 ] ] ],
                         'gmpReviewID' => [ [ 'to' => 'autoflowGMPReportEsign|autoflowGMPReportEsignHistory', 'none' => [ 0 ] ] ],
                         'aprofileGUID' => [ [ 'to' => 'analysisprofile', 'by' => 'aprofileGUID' ] ],
                         'protName' => [ [ 'to' => 'protocol', 'by' => 'description' ] ] ],
         'embedded' => [ 'analysisIDs' => 'extract_parse_analysis_ids' ],
         'ignore'   => [ 'expID', 'runID' ] ];
   }
   foreach ( [ 'autoflowFailed', 'autoflowIntensity', 'autoflowAnalysisABDE', 'autoflowAnalysisVelMwl' ] as $t ) {
      $m[ $t ] = [ 'key' => 'ID', 'with' => $af, 'refs' => [ 'autoflowID' => $afref ] ];
   }
   $m[ 'autoflowStatus' ] = [ 'key' => 'ID', 'with' => $af, 'refs' => [ 'autoflowID' => $afref ], 'embedded' => [] ];
   foreach ( $status_cols as $c ) {
      $m[ 'autoflowStatus' ][ 'embedded' ][ $c ] = 'extract_parse_status_json';
   }
   $m[ 'autoflowAnalysisVelMwl' ][ 'embedded' ] = [ 'channelDecisions' => 'extract_parse_channel_decisions' ];
   foreach ( [ 'autoflowStages', 'autoflowAnalysisABDEStages', 'autoflowAnalysisVelMwlStages' ] as $t ) {
      $m[ $t ] = [ 'key' => 'autoflowID', 'with' => $af ];
   }
   foreach ( [ 'autoflowGMPReportEsign', 'autoflowGMPReportEsignHistory' ] as $t ) {
      $m[ $t ] = [ 'key' => 'ID', 'with' => $af, 'refs' => [ 'autoflowID' => $afref ], 'embedded' => [] ];
      foreach ( $esign_cols as $c ) {
         $m[ $t ][ 'embedded' ][ $c ] = 'extract_parse_esign_json';
      }
   }
   $m[ 'autoflowGMPReport' ] = [ 'key' => 'ID',
      'with' => [ [ 'where' => 'autoflowHistoryID', 'parent' => 'autoflowHistory' ] ],
      'refs' => [ 'autoflowHistoryID' => [ [ 'to' => 'autoflowHistory' ] ] ] ];
   foreach ( [ 'autoflowAnalysis', 'autoflowAnalysisHistory' ] as $t ) {
      $m[ $t ] = [ 'key' => 'requestID', 'with' => $af,
         'refs'     => [ 'autoflowID' => $afref, 'invID' => $person,
                         'currentHPCARID' => [ [ 'to' => 'HPCAnalysisRequest', 'none' => [ 0 ] ] ],
                         'aprofileGUID' => [ [ 'to' => 'analysisprofile', 'by' => 'aprofileGUID' ] ] ],
         'embedded' => [ 'statusJson' => 'extract_parse_status_hpc' ],
         'ignore'   => [ 'currentGfacID' ] ];
   }
   $m[ 'autoflowAnalysisStages' ] = [ 'key' => 'requestID',
      'with' => [ [ 'where' => 'requestID', 'parent' => 'autoflowAnalysis' ],
                  [ 'where' => 'requestID', 'parent' => 'autoflowAnalysisHistory' ] ] ];
   $m[ 'autoflowModelsLink' ] = [ 'key' => 'autoflowAnalysisID', 'with' => $af,
      'refs'     => [ 'autoflowID' => $afref,
                      'autoflowAnalysisID' => [ [ 'to' => 'autoflowAnalysis|autoflowAnalysisHistory' ] ] ],
      'embedded' => [ 'modelsDesc' => 'extract_parse_models_desc' ] ];
   ## named by the analysis profile's report_id list
   $m[ 'autoflowReport' ] = [ 'key' => 'reportID', 'guid' => 'reportGUID', 'match' => 'guid' ];
   $m[ 'autoflowReportItem' ] = [ 'key' => 'reportItemID', 'with' => [ [ 'where' => 'reportID', 'parent' => 'autoflowReport' ] ],
      'refs' => [ 'reportGUID' => [ [ 'to' => 'autoflowReport', 'by' => 'reportGUID' ] ] ] ];

   $m[ 'referenceScan' ] = [ 'key' => 'ID',
      'own'      => [ [ 'where' => 'personID', 'parent' => 'people' ] ],
      'refs'     => [ 'instrumentID' => [ [ 'to' => 'instrument', 'none' => [ 0 ] ] ], 'personID' => $person ],
      'embedded' => [ 'experimentIDs' => 'extract_parse_id_list_experiment' ] ];

   ## The dispatch ledger is the scheduler's bookkeeping, keyed by the source database's name;
   ## the export refuses while a chosen request is not settled there, and copies none of it.
   $m[ 'dispatch_request' ] = [ 'key' => 'dispatchRequestID', 'never' => true,
      'ignore' => [ 'HPCAnalysisRequestID', 'autoflowAnalysisID', 'submitterID', 'investigatorID' ] ];
   $m[ 'dispatch_attempt' ] = [ 'key' => 'attemptID', 'never' => true, 'ignore' => [ 'dispatchRequestID', 'schedulerJobID' ] ];
   $m[ 'dispatch_event' ] = [ 'key' => 'eventID', 'never' => true, 'ignore' => [ 'dispatchRequestID' ] ];

   return $m;
}

## Rows of these tables may already be in a newly created instance (us3.sql's seed rows and
## what newinst's setup adds); every other table must be empty in an import target.
function extract_fresh_target_tables() {
   return [ 'people', 'lab', 'instrument', 'permits', 'abstractChannel', 'channel', 'abstractRotor',
            'abstractCenterpiece', 'bufferComponent', 'rotor', 'rotorCalibration', 'editedData' ];
}

## ---------------------------------------------------------------- embedded references
## Each parser returns [ [ table(s), 'id'|'guid'|'desc', value ], ... ].

function extract_attr( $tag, $name ) {
   if ( preg_match( '/\s' . preg_quote( $name, '/' ) . '\s*=\s*"([^"]*)"/', $tag, $mm ) ) {
      return html_entity_decode( $mm[ 1 ], ENT_QUOTES | ENT_XML1 );
   }
   return null;
}

function extract_pos_id( $v ) {
   return ( $v !== null && preg_match( '/^\s*(\d+)\s*$/', $v, $mm ) && (int) $mm[ 1 ] > 0 ) ? (int) $mm[ 1 ] : null;
}

function extract_is_guid( $v ) {
   return is_string( $v ) && preg_match( '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', trim( $v ) );
}

function extract_parse_protocol_xml( $text ) {
   $out = [];
   if ( preg_match( '/<protocol\b[^>]*>/', $text, $mm ) ) {
      if ( ( $id = extract_pos_id( extract_attr( $mm[ 0 ], 'projectid' ) ) ) !== null ) {
         $out[] = [ 'project', 'id', $id ];
      }
      ## "personID: Lname, Fname"
      $inv = extract_attr( $mm[ 0 ], 'investigator' );
      if ( $inv !== null && preg_match( '/^\s*(\d+)\s*:/', $inv, $im ) && (int) $im[ 1 ] > 0 ) {
         $out[] = [ 'people', 'id', (int) $im[ 1 ] ];
      }
   }
   if ( preg_match( '/<rotor\b[^>]*>/', $text, $mm ) ) {
      foreach ( [ 'labid' => 'lab', 'rotid' => 'rotor', 'calid' => 'rotorCalibration', 'absid' => 'abstractRotor',
                  'instid' => 'instrument', 'operid' => 'people' ] as $a => $t ) {
         if ( ( $id = extract_pos_id( extract_attr( $mm[ 0 ], $a ) ) ) !== null ) {
            $out[] = [ $t, 'id', $id ];
         }
      }
   }
   ## a solution's id is its solutionID in database mode, its GUID in disk mode
   if ( preg_match_all( '/<solution\b[^>]*>/', $text, $all ) ) {
      foreach ( $all[ 0 ] as $tag ) {
         $v = extract_attr( $tag, 'id' );
         if ( ( $id = extract_pos_id( $v ) ) !== null ) {
            $out[] = [ 'solution', 'id', $id ];
         } elseif ( extract_is_guid( $v ) ) {
            $out[] = [ 'solution', 'guid', trim( $v ) ];
         }
      }
   }
   if ( preg_match( '/<aprofile\b[^>]*>/', $text, $mm ) && extract_is_guid( $g = extract_attr( $mm[ 0 ], 'guid' ) ) ) {
      $out[] = [ 'analysisprofile', 'guid', trim( $g ) ];
   }
   return $out;
}

function extract_parse_aprofile_xml( $text ) {
   $out = [];
   if ( preg_match_all( '/\sreport_id\s*=\s*"([^"]*)"/', $text, $all ) ) {
      foreach ( $all[ 1 ] as $list ) {
         foreach ( explode( ',', $list ) as $v ) {
            if ( ( $id = extract_pos_id( $v ) ) !== null ) {
               $out[] = [ 'autoflowReport', 'id', $id ];
            }
         }
      }
   }
   if ( preg_match_all( '/\sreport_guid\s*=\s*"([^"]*)"/', $text, $all ) ) {
      foreach ( $all[ 1 ] as $list ) {
         foreach ( explode( ',', $list ) as $v ) {
            if ( extract_is_guid( $v ) ) {
               $out[] = [ 'autoflowReport', 'guid', trim( $v ) ];
            }
         }
      }
   }
   if ( preg_match_all( '/\sCG_modelID\s*=\s*"([^"]*)"/', $text, $all ) ) {
      foreach ( $all[ 1 ] as $v ) {
         if ( ( $id = extract_pos_id( $v ) ) !== null ) {
            $out[] = [ 'model', 'id', $id ];
         }
      }
   }
   if ( preg_match_all( '/\scustom_grid_guid\s*=\s*"([^"]*)"/', $text, $all ) ) {
      foreach ( $all[ 1 ] as $v ) {
         if ( extract_is_guid( $v ) ) {
            $out[] = [ 'model', 'guid', trim( $v ) ];
         }
      }
   }
   return $out;
}

function extract_parse_request_xml( $text ) {
   $out = [];
   if ( preg_match_all( '/<speedstep\b[^>]*>/', $text, $all ) ) {
      foreach ( $all[ 0 ] as $tag ) {
         if ( ( $id = extract_pos_id( extract_attr( $tag, 'stepID' ) ) ) !== null ) {
            $out[] = [ 'speedstep', 'id', $id ];
         }
         if ( ( $id = extract_pos_id( extract_attr( $tag, 'expID' ) ) ) !== null ) {
            $out[] = [ 'experiment', 'id', $id ];
         }
      }
   }
   if ( preg_match_all( '/<(?:CG|DC)_model\b[^>]*>/', $text, $all ) ) {
      foreach ( $all[ 0 ] as $tag ) {
         if ( ( $id = extract_pos_id( extract_attr( $tag, 'id' ) ) ) !== null ) {
            $out[] = [ 'model', 'id', $id ];
         }
      }
   }
   ## user_id is fname_lname_personGUID
   if ( preg_match( '/<user\b[^>]*>/', $text, $mm )
        && preg_match( '/([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})\s*$/',
                       (string) extract_attr( $mm[ 0 ], 'user_id' ), $gm ) ) {
      $out[] = [ 'people', 'guid', $gm[ 1 ] ];
   }
   return $out;
}

function extract_parse_id_list( $text, $tables ) {
   $out = [];
   foreach ( preg_split( '/[\s,]+/', (string) $text ) as $v ) {
      if ( ( $id = extract_pos_id( $v ) ) !== null ) {
         $out[] = [ $tables, 'id', $id ];
      }
   }
   return $out;
}

function extract_parse_analysis_ids( $text ) {
   return extract_parse_id_list( $text, 'autoflowAnalysis|autoflowAnalysisHistory' );
}

function extract_parse_id_list_experiment( $text ) {
   return extract_parse_id_list( $text, 'experiment' );
}

## autoflowStatus: {"Person":[{"ID":"<personID>",...}],...}
function extract_parse_status_json( $text ) {
   $out = [];
   if ( preg_match_all( '/"ID"\s*:\s*"?\s*(\d+)/', (string) $text, $all ) ) {
      foreach ( $all[ 1 ] as $v ) {
         if ( (int) $v > 0 ) {
            $out[] = [ 'people', 'id', (int) $v ];
         }
      }
   }
   return $out;
}

## e-sign lists, status and log: strings "personID. Lname, Fname"
function extract_parse_esign_json( $text ) {
   $out = [];
   if ( preg_match_all( '/"\s*(\d+)\.\s/', (string) $text, $all ) ) {
      foreach ( $all[ 1 ] as $v ) {
         if ( (int) $v > 0 ) {
            $out[] = [ 'people', 'id', (int) $v ];
         }
      }
   }
   return $out;
}

function extract_parse_status_hpc( $text ) {
   $out = [];
   if ( preg_match_all( '/"HPCAnalysisRequestID"\s*:\s*"?\s*(\d+)/', (string) $text, $all ) ) {
      foreach ( $all[ 1 ] as $v ) {
         if ( (int) $v > 0 ) {
            $out[] = [ 'HPCAnalysisRequest', 'id', (int) $v ];
         }
      }
   }
   return $out;
}

function extract_parse_models_desc( $text ) {
   $out = [];
   foreach ( [ 'modelID' => 'model', 'editeddataID' => 'editedData' ] as $k => $t ) {
      if ( preg_match_all( '/"' . $k . '"\s*:\s*"?\s*(\d+)/', (string) $text, $all ) ) {
         foreach ( $all[ 1 ] as $v ) {
            if ( (int) $v > 0 ) {
               $out[] = [ $t, 'id', (int) $v ];
            }
         }
      }
   }
   if ( preg_match_all( '/"modelGUID"\s*:\s*"([^"]+)"/', (string) $text, $all ) ) {
      foreach ( $all[ 1 ] as $v ) {
         if ( extract_is_guid( $v ) ) {
            $out[] = [ 'model', 'guid', trim( $v ) ];
         }
      }
   }
   return $out;
}

function extract_parse_channel_decisions( $text ) {
   $out = [];
   if ( preg_match_all( '/"decisionByID"\s*:\s*"?\s*(\d+)/', (string) $text, $all ) ) {
      foreach ( $all[ 1 ] as $v ) {
         if ( (int) $v > 0 ) {
            $out[] = [ 'people', 'id', (int) $v ];
         }
      }
   }
   if ( preg_match_all( '/"models"\s*:\s*\{([^}]*)\}/', (string) $text, $all ) ) {
      foreach ( $all[ 1 ] as $block ) {
         if ( preg_match_all( '/"([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})"/', $block, $gs ) ) {
            foreach ( $gs[ 1 ] as $g ) {
               $out[] = [ 'model', 'guid', $g ];
            }
         }
      }
   }
   return $out;
}

## people_audit old/new values: "instrumentPermissions":"1:3:7"
function extract_parse_audit_values( $text ) {
   $out = [];
   if ( preg_match_all( '/"instrumentPermissions"\s*:\s*"([^"]*)"/', (string) $text, $all ) ) {
      foreach ( $all[ 1 ] as $list ) {
         foreach ( explode( ':', $list ) as $v ) {
            if ( ( $id = extract_pos_id( $v ) ) !== null ) {
               $out[] = [ 'instrument', 'id', $id ];
            }
         }
      }
   }
   return $out;
}

## ---------------------------------------------------------------- database helpers

function extract_q( $h, $sql ) {
   global $extract_in_transaction;
   $res = mysqli_query( $h, $sql );
   if ( $res === false ) {
      $msg = "query failed: " . substr( $sql, 0, 2000 ) . "\n" . mysqli_error( $h );
      if ( !empty( $extract_in_transaction ) ) {
         mysqli_query( $h, "ROLLBACK" );
         $msg .= "\nRolled back, nothing changed; " . EXTRACT_STAGING_DB . " is left for a look (--drop-staging removes it)";
      }
      error_exit( $msg );
   }
   return $res;
}

## The first column of every row.
function extract_col( $h, $sql ) {
   $res = extract_q( $h, $sql );
   $out = [];
   while ( $row = mysqli_fetch_row( $res ) ) {
      $out[] = $row[ 0 ];
   }
   mysqli_free_result( $res );
   return $out;
}

function extract_quote_list( $h, array $vals ) {
   $q = [];
   foreach ( $vals as $v ) {
      $q[] = "'" . mysqli_real_escape_string( $h, (string) $v ) . "'";
   }
   return implode( ',', $q );
}

## Table and column names go into SQL as identifiers; one that is not a plain identifier stops the tool.
function extract_identifiers_or_die( $db, array $names ) {
   $bad = array_filter( $names, function ( $n ) { return !is_sql_identifier( $n ); } );
   if ( count( $bad ) ) {
      error_exit( "$db has table or column names this tool will not put into SQL: " . implode( ', ', array_unique( $bad ) ) );
   }
}

function extract_tables( $h, $db ) {
   $tables = extract_col( $h, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='"
                              . mysqli_real_escape_string( $h, $db ) . "' AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME" );
   extract_identifiers_or_die( $db, $tables );
   return $tables;
}

## [ table => [ column => [ 'type' => DATA_TYPE, 'ctype' => COLUMN_TYPE ] ] ], columns in table order.
function extract_columns( $h, $db ) {
   $res = extract_q( $h, "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE FROM information_schema.COLUMNS"
                         . " WHERE TABLE_SCHEMA='" . mysqli_real_escape_string( $h, $db ) . "' ORDER BY TABLE_NAME, ORDINAL_POSITION" );
   $out = [];
   $names = [];
   while ( $row = mysqli_fetch_row( $res ) ) {
      $out[ $row[ 0 ] ][ $row[ 1 ] ] = [ 'type' => strtolower( $row[ 2 ] ), 'ctype' => $row[ 3 ] ];
      $names[] = $row[ 0 ];
      $names[] = $row[ 1 ];
   }
   mysqli_free_result( $res );
   extract_identifiers_or_die( $db, $names );
   return $out;
}

## Columns named in a table's map entry.
function extract_covered_columns( array $spec ) {
   $c = [];
   foreach ( [ 'key', 'guid' ] as $k ) {
      if ( !empty( $spec[ $k ] ) ) {
         $c[ $spec[ $k ] ] = true;
      }
   }
   if ( isset( $spec[ 'sel' ] ) ) {
      $c[ $spec[ 'sel' ][ 0 ] ] = true;
   }
   foreach ( [ 'own', 'with' ] as $k ) {
      foreach ( isset( $spec[ $k ] ) ? $spec[ $k ] : [] as $r ) {
         if ( !isset( $r[ 'via' ] ) ) {
            $c[ $r[ 'where' ] ] = true;
         }
      }
   }
   foreach ( [ 'refs', 'embedded' ] as $k ) {
      foreach ( isset( $spec[ $k ] ) ? $spec[ $k ] : [] as $col => $unused ) {
         $c[ $col ] = true;
      }
   }
   foreach ( isset( $spec[ 'ignore' ] ) ? $spec[ 'ignore' ] : [] as $col ) {
      $c[ $col ] = true;
   }
   return $c;
}

## Reasons the map cannot describe $db: tables it does not know, ID or GUID columns it does
## not account for. Empty when the extract understands every table.
function extract_map_gaps( array $map, array $columns ) {
   $gaps = [];
   foreach ( $columns as $t => $cols ) {
      if ( in_array( $t, dbutils_owned_tables(), true ) ) {
         continue;
      }
      if ( !isset( $map[ $t ] ) ) {
         $gaps[] = "table $t";
         continue;
      }
      $covered = extract_covered_columns( $map[ $t ] );
      foreach ( $cols as $c => $unused ) {
         if ( preg_match( '/(ID|GUID|IDs)$/', $c ) && !isset( $covered[ $c ] ) ) {
            $gaps[] = "column $t.$c";
         }
      }
   }
   return $gaps;
}

## The column of $map[ $t ] used to select its rows, and the table whose included IDs it holds.
function extract_selector( array $map, $t ) {
   if ( !empty( $map[ $t ][ 'key' ] ) ) {
      return [ $map[ $t ][ 'key' ], $t ];
   }
   return $map[ $t ][ 'sel' ];
}

## ---------------------------------------------------------------- selection

## The rows the chosen people's data consists of.
## $seeds: personIDs. Returns [ 'S' => [ table => [ id => own(bool) ] ], 'dangling' => [ ref => [ value => true ] ] ].
function extract_select( $h, $db, array $map, array $columns, array $seeds ) {
   $S = [];
   $D = [];
   $dangling = [];
   $add = function ( $t, $id, $own ) use ( &$S, &$D ) {
      $id = (string) $id;
      if ( !isset( $S[ $t ][ $id ] ) ) {
         $S[ $t ][ $id ] = $own;
         $D[ $t ][ $id ] = $own;
      } elseif ( $own && !$S[ $t ][ $id ] ) {
         $S[ $t ][ $id ] = true;
         $D[ $t ][ $id ] = true;
      }
   };
   foreach ( $seeds as $p ) {
      $add( 'people', $p, true );
   }
   $has = function ( $t, $c = null ) use ( $columns ) {
      return isset( $columns[ $t ] ) && ( $c === null || isset( $columns[ $t ][ $c ] ) );
   };
   ## resolves values of a reference to included rows, recording the ones that do not resolve
   $resolve = function ( $refname, $to, $by, array $vals ) use ( $h, $db, $map, $has, $add, &$dangling ) {
      if ( !count( $vals ) ) {
         return;
      }
      $found = [];
      foreach ( explode( '|', $to ) as $tt ) {
         if ( !$has( $tt ) ) {
            continue;
         }
         $key = $map[ $tt ][ 'key' ];
         $bycol = $by === null ? $key : $by;
         if ( !$has( $tt, $bycol ) ) {
            continue;
         }
         foreach ( array_chunk( $vals, EXTRACT_CHUNK ) as $chunk ) {
            $res = extract_q( $h, "SELECT `$key`, `$bycol` FROM `$db`.`$tt` WHERE `$bycol` IN (" . extract_quote_list( $h, $chunk ) . ")" );
            while ( $row = mysqli_fetch_row( $res ) ) {
               $add( $tt, $row[ 0 ], false );
               $found[ strtolower( (string) $row[ 1 ] ) ] = true;
            }
            mysqli_free_result( $res );
         }
      }
      foreach ( $vals as $v ) {
         if ( !isset( $found[ strtolower( (string) $v ) ] ) ) {
            $dangling[ $refname ][ (string) $v ] = true;
         }
      }
   };

   while ( count( $D ) ) {
      $cur = $D;
      $D = [];
      foreach ( $map as $t => $spec ) {
         if ( !empty( $spec[ 'never' ] ) || !$has( $t ) ) {
            continue;
         }
         $key = isset( $spec[ 'key' ] ) ? $spec[ 'key' ] : null;
         ## rules that make rows of $t part of the chosen data
         foreach ( isset( $spec[ 'own' ] ) ? $spec[ 'own' ] : [] as $r ) {
            $p = $r[ 'parent' ];
            if ( empty( $cur[ $p ] ) ) {
               continue;
            }
            $pids = array_keys( array_filter( $cur[ $p ] ) );
            if ( !count( $pids ) ) {
               continue;
            }
            $vals = $pids;
            if ( isset( $r[ 'pcol' ] ) ) {
               $vals = [];
               $pkey = $map[ $p ][ 'key' ];
               foreach ( array_chunk( $pids, EXTRACT_CHUNK ) as $chunk ) {
                  $vals = array_merge( $vals, extract_col( $h, "SELECT `{$r['pcol']}` FROM `$db`.`$p` WHERE `$pkey` IN ("
                                                             . extract_quote_list( $h, $chunk ) . ")" ) );
               }
            }
            $from = isset( $r[ 'via' ] ) ? $r[ 'via' ] : $t;
            $pick = isset( $r[ 'via' ] ) ? $r[ 'pick' ] : $key;
            if ( !$has( $from, $r[ 'where' ] ) || !$has( $from, $pick ) ) {
               continue;
            }
            foreach ( array_chunk( $vals, EXTRACT_CHUNK ) as $chunk ) {
               foreach ( extract_col( $h, "SELECT DISTINCT `$pick` FROM `$db`.`$from` WHERE `{$r['where']}` IN ("
                                          . extract_quote_list( $h, $chunk ) . ")" ) as $id ) {
                  if ( $id !== null ) {
                     $add( $t, $id, true );
                  }
               }
            }
         }
         ## rows that come with an included parent
         foreach ( isset( $spec[ 'with' ] ) ? $spec[ 'with' ] : [] as $r ) {
            $p = $r[ 'parent' ];
            if ( empty( $cur[ $p ] ) || !$has( $t, $r[ 'where' ] ) ) {
               continue;
            }
            $type = '';
            if ( isset( $r[ 'type' ] ) ) {
               if ( !$has( $t, $r[ 'type' ][ 0 ] ) ) {
                  continue;
               }
               $type = " AND `{$r['type'][0]}` = '" . mysqli_real_escape_string( $h, $r[ 'type' ][ 1 ] ) . "'";
            }
            foreach ( array_chunk( array_keys( $cur[ $p ] ), EXTRACT_CHUNK ) as $chunk ) {
               $res = extract_q( $h, "SELECT `$key`, `{$r['where']}` FROM `$db`.`$t` WHERE `{$r['where']}` IN ("
                                     . extract_quote_list( $h, $chunk ) . ")$type" );
               while ( $row = mysqli_fetch_row( $res ) ) {
                  $add( $t, $row[ 0 ], $cur[ $p ][ (string) $row[ 1 ] ] );
               }
               mysqli_free_result( $res );
            }
         }
         ## what the newly included rows of $t need
         list( $selcol, $settable ) = extract_selector( $map, $t );
         if ( empty( $cur[ $settable ] ) ) {
            continue;
         }
         $ids = array_keys( $cur[ $settable ] );
         foreach ( isset( $spec[ 'refs' ] ) ? $spec[ 'refs' ] : [] as $col => $rules ) {
            if ( !$has( $t, $col ) ) {
               continue;
            }
            foreach ( $rules as $r ) {
               $when = '';
               if ( isset( $r[ 'when' ] ) ) {
                  if ( !$has( $t, $r[ 'when' ][ 0 ] ) ) {
                     continue;
                  }
                  $when = " AND `{$r['when'][0]}` = '" . mysqli_real_escape_string( $h, $r[ 'when' ][ 1 ] ) . "'";
               }
               $vals = [];
               foreach ( array_chunk( $ids, EXTRACT_CHUNK ) as $chunk ) {
                  $vals = array_merge( $vals, extract_col( $h, "SELECT DISTINCT `$col` FROM `$db`.`$t` WHERE `$selcol` IN ("
                                                             . extract_quote_list( $h, $chunk ) . ")$when" ) );
               }
               $vals = extract_ref_values( $vals, $r );
               $resolve( "$t.$col>" . $r[ 'to' ], $r[ 'to' ], isset( $r[ 'by' ] ) ? $r[ 'by' ] : null, $vals );
            }
         }
         foreach ( isset( $spec[ 'embedded' ] ) ? $spec[ 'embedded' ] : [] as $col => $parser ) {
            if ( !$has( $t, $col ) ) {
               continue;
            }
            $refs = [];
            foreach ( array_chunk( $ids, EXTRACT_CHUNK ) as $chunk ) {
               $res = extract_q( $h, "SELECT `$col` FROM `$db`.`$t` WHERE `$selcol` IN (" . extract_quote_list( $h, $chunk ) . ")" );
               while ( $row = mysqli_fetch_row( $res ) ) {
                  if ( $row[ 0 ] !== null ) {
                     foreach ( $parser( $row[ 0 ] ) as $ref ) {
                        $refs[ $ref[ 0 ] . '|' . $ref[ 1 ] ][ (string) $ref[ 2 ] ] = true;
                     }
                  }
               }
               mysqli_free_result( $res );
            }
            foreach ( $refs as $k => $vals ) {
               $parts = explode( '|', $k );
               $kind  = array_pop( $parts );
               $to    = implode( '|', $parts );
               $by    = null;
               if ( $kind === 'guid' ) {
                  $by = $map[ $parts[ 0 ] ][ 'guid' ];
               }
               $resolve( "embedded:$t.$col>$to:$kind", $to, $by, array_keys( $vals ) );
            }
         }
      }
   }
   foreach ( $dangling as $k => $v ) {
      ksort( $dangling[ $k ] );
   }
   return [ 'S' => $S, 'dangling' => $dangling ];
}

## The distinct values of a reference column that name a row: no NULL, '', or "none" value.
function extract_ref_values( array $vals, array $rule ) {
   $none = isset( $rule[ 'none' ] ) ? array_map( 'strval', $rule[ 'none' ] ) : [];
   $out = [];
   foreach ( $vals as $v ) {
      if ( $v === null || $v === '' || in_array( (string) $v, $none, true ) ) {
         continue;
      }
      $out[ (string) $v ] = true;
   }
   return array_keys( $out );
}

## ---------------------------------------------------------------- package writer

## SQL literal for one value. Strings are escaped as bytes: the package is loaded with SET NAMES
## binary, so every column gets exactly the bytes it had, whatever its character set.
function extract_literal( $h, $v, $type ) {
   if ( $v === null ) {
      return 'NULL';
   }
   if ( in_array( $type, [ 'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double', 'year' ], true ) ) {
      if ( !preg_match( '/^-?[0-9.eE+-]+$/', $v ) ) {
         error_exit( "unexpected numeric value '$v'" );
      }
      return $v;
   }
   return "'" . mysqli_real_escape_string( $h, $v ) . "'";
}

## Streams the included rows of $t to $out, one INSERT per line in mysqldump's --complete-insert
## shape, value by value so a large blob is held once. $fix( &$row ) may change a row first.
## $maxlen grows to the longest statement written. Returns the number of rows.
function extract_write_table( $h, $db, $t, $selcol, array $ids, array $cols, $out, $fix, &$maxlen ) {
   if ( !count( $ids ) ) {
      return 0;
   }
   $names = array_keys( $cols );
   $exprs = [];
   foreach ( $cols as $c => $info ) {
      ## FLOAT prints with 6 digits; as DOUBLE it keeps every bit
      $exprs[] = $info[ 'type' ] === 'float' ? "`$c` + 0e0 AS `$c`" : "`$c`";
   }
   $head = "INSERT INTO `$t` (`" . implode( '`,`', $names ) . "`) VALUES (";
   extract_fwrite( $out, "--\n-- Dumping data for table `$t`\n--\n" );
   $n = 0;
   foreach ( array_chunk( $ids, EXTRACT_CHUNK ) as $chunk ) {
      ## identifiers: $db checked by the caller, the rest from the map or extract_columns(), which
      ## refuses any name that is not a plain identifier; values: escaped by extract_quote_list()
      $res = mysqli_query( $h, "SELECT " . implode( ',', $exprs ) . " FROM `$db`.`$t` WHERE `$selcol` IN (" // NOSONAR see above
                               . extract_quote_list( $h, $chunk ) . ")", MYSQLI_USE_RESULT );
      if ( $res === false ) {
         error_exit( "reading $db.$t failed: " . mysqli_error( $h ) );
      }
      while ( $row = mysqli_fetch_assoc( $res ) ) {
         if ( $fix !== null ) {
            $fix( $row );
         }
         $len = strlen( $head ) + 3;
         extract_fwrite( $out, $head );
         $sep = '';
         foreach ( $cols as $c => $info ) {
            $lit = extract_literal( $h, $row[ $c ], $info[ 'type' ] );
            $row[ $c ] = null;
            $len += strlen( $sep ) + strlen( $lit );
            extract_fwrite( $out, $sep . $lit );
            $lit = null;
            $sep = ',';
         }
         extract_fwrite( $out, ");\n" );
         $maxlen = max( $maxlen, $len );
         $n++;
      }
      if ( mysqli_errno( $h ) ) {
         error_exit( "reading $db.$t failed: " . mysqli_error( $h ) );
      }
      mysqli_free_result( $res );
   }
   return $n;
}

function extract_fwrite( $out, $s ) {
   if ( fwrite( $out, $s ) !== strlen( $s ) ) {
      error_exit( "writing the package failed" );
   }
}

function extract_sql_header() {
   return "-- uslims_extract.php package data, format " . EXTRACT_FORMAT . "\n"
      . "SET NAMES binary;\n"
      . "SET time_zone = '+00:00';\n"
      . "SET FOREIGN_KEY_CHECKS = 0;\n"
      . "SET sql_mode = 'STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO,NO_ENGINE_SUBSTITUTION';\n";
}

## ---------------------------------------------------------------- import

## Tables of $db holding rows a newly created instance does not have: [ table => count ].
function extract_target_not_fresh( $h, $db, array $map ) {
   $fresh = extract_fresh_target_tables();
   $out = [];
   foreach ( extract_tables( $h, $db ) as $t ) {
      if ( in_array( $t, dbutils_owned_tables(), true ) ) {
         continue;
      }
      if ( !isset( $map[ $t ] ) ) {
         $out[ $t ] = 'not known to this tool';
         continue;
      }
      $where = $t === 'editedData' ? " WHERE editedDataID <> 1" : "";
      if ( in_array( $t, $fresh, true ) && $t !== 'editedData' ) {
         continue;
      }
      $n = (int) extract_col( $h, "SELECT COUNT(*) FROM `$db`.`$t`$where" )[ 0 ];
      if ( $n ) {
         $out[ $t ] = "$n rows";
      }
   }
   return $out;
}

## [ table => [ column, ... ] ] for every column holding a reference to $to's key: declared
## references, owner links, selections and with-rules. Used to follow a target row that moves.
function extract_key_references( array $map, $to ) {
   $out = [];
   foreach ( $map as $t => $spec ) {
      foreach ( isset( $spec[ 'refs' ] ) ? $spec[ 'refs' ] : [] as $col => $rules ) {
         foreach ( $rules as $r ) {
            if ( in_array( $to, explode( '|', $r[ 'to' ] ), true ) && !isset( $r[ 'by' ] ) ) {
               $out[ $t ][ $col ] = true;
            }
         }
      }
      if ( isset( $spec[ 'sel' ] ) && $spec[ 'sel' ][ 1 ] === $to ) {
         $out[ $t ][ $spec[ 'sel' ][ 0 ] ] = true;
      }
      foreach ( [ 'own', 'with' ] as $k ) {
         foreach ( isset( $spec[ $k ] ) ? $spec[ $k ] : [] as $r ) {
            if ( $r[ 'parent' ] !== $to || isset( $r[ 'pcol' ] ) ) {
               continue;
            }
            if ( isset( $r[ 'via' ] ) ) {
               $out[ $r[ 'via' ] ][ $r[ 'where' ] ] = true;
            } elseif ( !isset( $r[ 'type' ] ) ) {
               $out[ $t ][ $r[ 'where' ] ] = true;
            }
         }
      }
   }
   ## the owner links name people by personID
   if ( $to === 'people' ) {
      foreach ( $map as $t => $spec ) {
         if ( isset( $spec[ 'sel' ] ) && isset( $spec[ 'refs' ][ 'personID' ] ) ) {
            $out[ $t ][ 'personID' ] = true;
         }
      }
   }
   return array_map( 'array_keys', $out );
}

## The key plan: which target rows are the same as incoming ones, and which target rows move.
## Returns [ 'match' => [ table => [ incoming id => target id ] ],
##           'move'  => [ table => [ target id => new id ] ], 'guid' => [ person id => incoming GUID ],
##           'notes' => [ ... ], 'errors' => [ ... ] ].
function extract_key_plan( $h, $target, $staging, array $map, array $staging_tables ) {
   $plan = [ 'match' => [], 'move' => [], 'guid' => [], 'notes' => [], 'errors' => [] ];
   foreach ( extract_fresh_target_tables() as $t ) {
      if ( !in_array( $t, $staging_tables, true ) ) {
         continue;
      }
      $spec  = $map[ $t ];
      $key   = $spec[ 'key' ];
      $how   = isset( $spec[ 'match' ] ) ? $spec[ 'match' ] : null;
      $mcol  = $how === 'email' ? 'email' : ( $how === 'guid' ? $spec[ 'guid' ] : $key );
      $in    = [];
      $res   = extract_q( $h, "SELECT `$key`, " . ( $how ? "`$mcol`" : "NULL" ) . " FROM `$staging`.`$t`" );
      while ( $row = mysqli_fetch_row( $res ) ) {
         $in[ (string) $row[ 0 ] ] = $row[ 1 ] === null ? null : strtolower( $row[ 1 ] );
      }
      $byval = [];
      foreach ( $in as $id => $v ) {
         if ( $v !== null && $v !== '' ) {
            $byval[ $v ] = $id;
         }
      }
      $tg  = [];
      $res = extract_q( $h, "SELECT `$key`, " . ( $how ? "`$mcol`" : "NULL" ) . " FROM `$target`.`$t`" );
      while ( $row = mysqli_fetch_row( $res ) ) {
         $tg[ (string) $row[ 0 ] ] = $row[ 1 ] === null ? null : strtolower( $row[ 1 ] );
      }
      $max = 0;
      foreach ( array_merge( array_keys( $in ), array_keys( $tg ) ) as $id ) {
         $max = max( $max, (int) $id );
      }
      ## a target row matched to an incoming one takes the incoming ID; an unmatched target row
      ## whose ID an incoming row has moves past every ID in use; any other stays
      foreach ( $tg as $tid => $v ) {
         $tid = (string) $tid;
         if ( $v !== null && $v !== '' && isset( $byval[ $v ] ) ) {
            $iid = (string) $byval[ $v ];
            $plan[ 'match' ][ $t ][ $iid ] = $tid;
            if ( $iid !== $tid ) {
               $plan[ 'move' ][ $t ][ $tid ] = (int) $iid;
            }
         } elseif ( array_key_exists( $tid, $in ) ) {
            $plan[ 'move' ][ $t ][ $tid ] = ++$max;
         }
      }
      ## fixed IDs (the same in every instance): the same ID must be the same thing
      if ( $how === 'key' ) {
         $ccol = !empty( $spec[ 'guid' ] ) ? $spec[ 'guid' ] : 'description';
         $res = extract_q( $h, "SELECT s.`$key`, s.`$ccol`, t.`$ccol` FROM `$staging`.`$t` s JOIN `$target`.`$t` t"
                               . " ON s.`$key` = t.`$key` WHERE NOT ( s.`$ccol` <=> t.`$ccol` )" );
         while ( $row = mysqli_fetch_row( $res ) ) {
            $plan[ 'errors' ][] = "$t {$row[0]} is '{$row[1]}' in the package but '{$row[2]}' in the target";
         }
      }
      if ( $t === 'people' ) {
         foreach ( isset( $plan[ 'match' ][ 'people' ] ) ? $plan[ 'match' ][ 'people' ] : [] as $iid => $tid ) {
            $plan[ 'guid' ][ $iid ] = extract_col( $h, "SELECT personGUID FROM `$staging`.people WHERE personID = " . (int) $iid )[ 0 ];
         }
      }
   }
   ## a unique value an incoming row shares with a target row it is not matched to
   foreach ( [ 'people' => [ 'userNamePAM', 'personGUID' ], 'protocol' => [ 'description' ] ] as $t => $ucols ) {
      if ( !in_array( $t, $staging_tables, true ) ) {
         continue;
      }
      $key = $map[ $t ][ 'key' ];
      $matched = isset( $plan[ 'match' ][ $t ] ) ? $plan[ 'match' ][ $t ] : [];
      foreach ( $ucols as $u ) {
         $res = extract_q( $h, "SELECT s.`$key`, t.`$key`, s.`$u` FROM `$staging`.`$t` s JOIN `$target`.`$t` t ON s.`$u` = t.`$u`" );
         while ( $row = mysqli_fetch_row( $res ) ) {
            if ( !( isset( $matched[ $row[ 0 ] ] ) && (string) $matched[ $row[ 0 ] ] === (string) $row[ 1 ] ) ) {
               $plan[ 'errors' ][] = "$t {$row[0]} has the $u of target row {$row[1]} ({$row[2]}) but is not the same row";
            }
         }
      }
   }
   return $plan;
}

## The plan of an --add import: per table, how many package rows the target already has and how
## many are new, and why it cannot be done. A row the target has under the same key must be the
## same row: for people, lab 1 and the seed rows (whose target content is kept) the same person
## or thing; for every other table identical in every column. A difference means the source
## changed the row since the target got it, or a row of the target's own has the key.
function extract_add_plan( $h, $target, $staging, array $map, array $stables, array $tcols, array $chosen ) {
   $plan = [ 'existing' => [], 'new' => [], 'errors' => [] ];
   ## the target has had this source's data: the chosen people are there with the same ID and GUID
   foreach ( $chosen as $p ) {
      $p = (int) $p;
      $s = extract_col( $h, "SELECT personGUID FROM `$staging`.people WHERE personID = $p" );
      $t = extract_col( $h, "SELECT personGUID FROM `$target`.people WHERE personID = $p" );
      if ( !count( $t ) || !count( $s ) || $s[ 0 ] !== $t[ 0 ] ) {
         $plan[ 'errors' ][] = "person $p is not in $target as in the package; --add is for a target an import of the same people filled";
      }
   }
   $keep_target = [ 'people', 'lab', 'abstractChannel', 'abstractRotor', 'abstractCenterpiece', 'bufferComponent', 'rotor', 'rotorCalibration' ];
   foreach ( $stables as $t ) {
      $cols = array_keys( $tcols[ $t ] );
      $same = implode( ' AND ', array_map( function ( $c ) { return "s.`$c` <=> x.`$c`"; }, $cols ) );
      $total = (int) extract_col( $h, "SELECT COUNT(*) FROM `$staging`.`$t`" )[ 0 ];
      $key = isset( $map[ $t ][ 'key' ] ) ? $map[ $t ][ 'key' ] : null;
      if ( !$key ) {
         $new = (int) extract_col( $h, "SELECT COUNT(*) FROM `$staging`.`$t` s WHERE NOT EXISTS ( SELECT 1 FROM `$target`.`$t` x WHERE $same )" )[ 0 ];
         $plan[ 'new' ][ $t ] = $new;
         $plan[ 'existing' ][ $t ] = $total - $new;
         continue;
      }
      $join = "FROM `$staging`.`$t` s JOIN `$target`.`$t` x ON x.`$key` = s.`$key`";
      $existing = (int) extract_col( $h, "SELECT COUNT(*) $join" )[ 0 ];
      $plan[ 'existing' ][ $t ] = $existing;
      $plan[ 'new' ][ $t ] = $total - $existing;
      if ( !$existing ) {
         continue;
      }
      if ( in_array( $t, $keep_target, true ) || $t === 'editedData' ) {
         $how = isset( $map[ $t ][ 'match' ] ) ? $map[ $t ][ 'match' ] : null;
         if ( $how === 'email' ) {
            $cond = "NOT ( LOWER(s.email) <=> LOWER(x.email) )";
         } elseif ( !empty( $map[ $t ][ 'guid' ] ) ) {
            $cond = "NOT ( s.`{$map[$t]['guid']}` <=> x.`{$map[$t]['guid']}` )";
         } else {
            $cond = "NOT ( s.description <=> x.description )";
         }
         ## editedData: only the unassigned placeholder keeps the target's content
         if ( $t === 'editedData' ) {
            $cond = "( s.editedDataID = 1 AND $cond ) OR ( s.editedDataID <> 1 AND NOT ( $same ) )";
         }
      } else {
         $cond = "NOT ( $same )";
      }
      $diff = extract_col( $h, "SELECT s.`$key` $join WHERE $cond ORDER BY 1 LIMIT 20" );
      if ( count( $diff ) ) {
         $n = (int) extract_col( $h, "SELECT COUNT(*) $join WHERE $cond" )[ 0 ];
         $plan[ 'errors' ][] = "$t: $n row(s) under the same ID differ between the package and $target (changed in the source since,"
                               . " or the target's own): " . implode( ',', $diff ) . ( $n > 20 ? ',...' : '' );
      }
   }
   return $plan;
}

## INSERT for an --add import: the package rows of $t the target lacks.
function extract_add_insert_sql( $target, $staging, $t, $key, array $cols ) {
   $list = '`' . implode( '`,`', $cols ) . '`';
   $slist = 's.`' . implode( '`,s.`', $cols ) . '`';
   if ( $key ) {
      return "INSERT INTO `$target`.`$t` ($list) SELECT $slist FROM `$staging`.`$t` s"
           . " LEFT JOIN `$target`.`$t` x ON x.`$key` = s.`$key` WHERE x.`$key` IS NULL";
   }
   $same = implode( ' AND ', array_map( function ( $c ) { return "s.`$c` <=> x.`$c`"; }, $cols ) );
   return "INSERT INTO `$target`.`$t` ($list) SELECT $slist FROM `$staging`.`$t` s"
        . " WHERE NOT EXISTS ( SELECT 1 FROM `$target`.`$t` x WHERE $same )";
}

## Applies $plan's moves to $target: each moving row's key, then every reference to it.
function extract_apply_moves( $h, $target, array $map, array $plan, array $target_columns ) {
   foreach ( $plan[ 'move' ] as $t => $moves ) {
      if ( !count( $moves ) ) {
         continue;
      }
      $key = $map[ $t ][ 'key' ];
      $max = (int) extract_col( $h, "SELECT COALESCE( MAX(`$key`), 0 ) FROM `$target`.`$t`" )[ 0 ];
      $off = max( $max, max( array_values( $moves ) ) ) + 1000;
      $olds = array_keys( $moves );
      ## out of the way first, so two rows can trade places
      extract_q( $h, "UPDATE `$target`.`$t` SET `$key` = `$key` + $off WHERE `$key` IN (" . implode( ',', array_map( 'intval', $olds ) ) . ")" );
      $case = '';
      foreach ( $moves as $old => $new ) {
         $case .= " WHEN " . ( (int) $old + $off ) . " THEN " . (int) $new;
      }
      extract_q( $h, "UPDATE `$target`.`$t` SET `$key` = CASE `$key`$case END WHERE `$key` IN ("
                     . implode( ',', array_map( function ( $o ) use ( $off ) { return (int) $o + $off; }, $olds ) ) . ")" );
      $case = '';
      foreach ( $moves as $old => $new ) {
         $case .= " WHEN " . (int) $old . " THEN " . (int) $new;
      }
      foreach ( extract_key_references( $map, $t ) as $u => $cols ) {
         foreach ( $cols as $c ) {
            if ( !isset( $target_columns[ $u ][ $c ] ) ) {
               continue;
            }
            extract_q( $h, "UPDATE `$target`.`$u` SET `$c` = CASE `$c`$case ELSE `$c` END WHERE `$c` IN ("
                           . implode( ',', array_map( 'intval', $olds ) ) . ")" );
         }
      }
   }
   ## a person in both takes the incoming GUID, which the incoming rows name
   foreach ( $plan[ 'guid' ] as $pid => $guid ) {
      extract_q( $h, "UPDATE `$target`.people SET personGUID = '" . mysqli_real_escape_string( $h, $guid ) . "' WHERE personID = " . (int) $pid );
   }
}

## References in $db that do not resolve, as [ refname => [ value => true ] ], in the same terms
## as extract_select()'s 'dangling' so the two compare.
function extract_unresolved( $h, $db, array $map, array $columns ) {
   $out = [];
   foreach ( $map as $t => $spec ) {
      if ( !empty( $spec[ 'never' ] ) || !isset( $columns[ $t ] ) ) {
         continue;
      }
      foreach ( isset( $spec[ 'refs' ] ) ? $spec[ 'refs' ] : [] as $col => $rules ) {
         if ( !isset( $columns[ $t ][ $col ] ) ) {
            continue;
         }
         foreach ( $rules as $r ) {
            $when = '';
            if ( isset( $r[ 'when' ] ) ) {
               if ( !isset( $columns[ $t ][ $r[ 'when' ][ 0 ] ] ) ) {
                  continue;
               }
               $when = " AND `{$r['when'][0]}` = '" . mysqli_real_escape_string( $h, $r[ 'when' ][ 1 ] ) . "'";
            }
            $vals = extract_ref_values( extract_col( $h, "SELECT DISTINCT `$col` FROM `$db`.`$t` WHERE 1$when" ), $r );
            $found = [];
            foreach ( explode( '|', $r[ 'to' ] ) as $tt ) {
               $by = isset( $r[ 'by' ] ) ? $r[ 'by' ] : $map[ $tt ][ 'key' ];
               if ( !isset( $columns[ $tt ][ $by ] ) ) {
                  continue;
               }
               foreach ( array_chunk( $vals, EXTRACT_CHUNK ) as $chunk ) {
                  foreach ( extract_col( $h, "SELECT `$by` FROM `$db`.`$tt` WHERE `$by` IN (" . extract_quote_list( $h, $chunk ) . ")" ) as $f ) {
                     $found[ strtolower( (string) $f ) ] = true;
                  }
               }
            }
            foreach ( $vals as $v ) {
               if ( !isset( $found[ strtolower( (string) $v ) ] ) ) {
                  $out[ "$t.$col>" . $r[ 'to' ] ][ (string) $v ] = true;
               }
            }
         }
      }
      foreach ( isset( $spec[ 'embedded' ] ) ? $spec[ 'embedded' ] : [] as $col => $parser ) {
         if ( !isset( $columns[ $t ][ $col ] ) ) {
            continue;
         }
         $refs = [];
         $res = extract_q( $h, "SELECT `$col` FROM `$db`.`$t` WHERE `$col` IS NOT NULL" );
         while ( $row = mysqli_fetch_row( $res ) ) {
            foreach ( $parser( $row[ 0 ] ) as $ref ) {
               $refs[ $ref[ 0 ] . '|' . $ref[ 1 ] ][ (string) $ref[ 2 ] ] = true;
            }
         }
         mysqli_free_result( $res );
         foreach ( $refs as $k => $vals ) {
            $parts = explode( '|', $k );
            $kind  = array_pop( $parts );
            $found = [];
            foreach ( $parts as $tt ) {
               $by = $kind === 'guid' ? $map[ $parts[ 0 ] ][ 'guid' ] : $map[ $tt ][ 'key' ];
               if ( !isset( $columns[ $tt ][ $by ] ) ) {
                  continue;
               }
               foreach ( array_chunk( array_keys( $vals ), EXTRACT_CHUNK ) as $chunk ) {
                  foreach ( extract_col( $h, "SELECT `$by` FROM `$db`.`$tt` WHERE `$by` IN (" . extract_quote_list( $h, $chunk ) . ")" ) as $f ) {
                     $found[ strtolower( (string) $f ) ] = true;
                  }
               }
            }
            foreach ( array_keys( $vals ) as $v ) {
               if ( !isset( $found[ strtolower( (string) $v ) ] ) ) {
                  $out[ "embedded:$t.$col>" . implode( '|', $parts ) . ":$kind" ][ (string) $v ] = true;
               }
            }
         }
      }
   }
   return $out;
}
