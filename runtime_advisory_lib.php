<?php
## The runtime advisory pilot's models, switch and checks, for uslims_runtime_advisory.php.
## Functions only: including this file runs nothing.

## The families common's advisory serves, one model file each.
function ra_families() {
    return [ '2DSA', 'GA', 'PCSA' ];
}

## The frozen models by family: a staged file is installed only with exactly this sha256.
## These are the artifacts the pilot's z-level tables are keyed to; they are never retrained.
## A test defines RUNTIME_ADVISORY_TEST_PINS (php -d auto_prepend_file=...) for synthetic models.
function ra_pins() {
    if ( defined( 'RUNTIME_ADVISORY_TEST_PINS' ) ) {
        return RUNTIME_ADVISORY_TEST_PINS;
    }
    return [
        '2DSA' => '7370b5822331fd7b41e4dcc02ead93328c4d04d0fca4c3490da66008cc13578b',
        'GA'   => '74a0b1a77b11654869785a137648c2ddf0ebf0241709f4110f5981ad65689563',
        'PCSA' => '50364214e10bd5384675b9f6f86a65976b0eb6f1c1bc54e3432b3545c0e70693',
    ];
}

function ra_file_name( $family ) {
    return "runtime_advisory_$family.json";
}

## Largest model file accepted, as common's runtime_model::MAX_ARTIFACT_BYTES.
function ra_max_bytes() {
    return 4194304;
}

## Why the common under $class_dir cannot run the pilot, or ''.
function ra_common_problem( $class_dir ) {
    foreach ( [ 'runtime_model.php', 'runtime_record.php', 'runtime_cluster_map.php', 'runtime_advisory.php',
                'runtime_features.php', 'runtime_dataset_facts.php', 'runtime_pilot_table.sql' ] as $file ) {
        if ( !is_file( "$class_dir/prediction/$file" ) ) {
            return "$class_dir/prediction/$file is missing: this common has no runtime advisory";
        }
    }
    $submit = (string) @file_get_contents( "$class_dir/submit_slurm.php" );
    if ( strpos( $submit, 'observe_runtime_advisory' ) === false
         || strpos( $submit, 'resolvePredictionClusterIdentity' ) === false ) {
        return "$class_dir/submit_slurm.php does not call the advisory with a prediction identity;"
             . " move common to a release that does";
    }
    return '';
}

## The columns of gfac.runtime_prediction the installed common's record writer inserts.
## Needs common's runtime_record loaded.
function ra_required_columns() {
    return array_keys( runtime_record::row( [], [ 'status' => 'ok' ], [] ) );
}

## The required columns $have lacks, in the writer's order. Pure.
function ra_missing_columns( array $required, array $have ) {
    $have = array_map( 'strtolower', $have );
    return array_values( array_filter( $required, function ( $column ) use ( $have ) {
        return !in_array( strtolower( $column ), $have, true );
    } ) );
}

## Whether SHOW GRANTS rows $grants give $priv (SELECT, INSERT) on $db.runtime_prediction:
## at global, database or table scope, by name or ALL PRIVILEGES. Pure.
function ra_grants_allow( array $grants, $priv, $db = 'gfac' ) {
    $d = preg_quote( $db, '/' );
    foreach ( $grants as $line ) {
        if ( !preg_match( '/^GRANT\s+(.+?)\s+ON\s+(\S+)\s+TO\s/i', $line, $m ) ) {
            continue;
        }
        $scope = str_replace( '`', '', $m[ 2 ] );
        if ( !preg_match( '/^(\*\.\*|' . $d . '\.\*|' . $d . '\.runtime_prediction)$/i', $scope ) ) {
            continue;
        }
        if ( preg_match( '/\bALL PRIVILEGES\b/i', $m[ 1 ] )
             || preg_match( '/(?:^|,)\s*' . preg_quote( $priv, '/' ) . '\s*(?:\(|,|$)/i', $m[ 1 ] ) ) {
            return true;
        }
    }
    return false;
}

## Why $dir cannot be trusted to stage models, or ''. It must be a real directory outside the web
## root $www, owned by one of $owners (uids: root, the account running this, the sudo user), and
## writable by no one else.
function ra_staging_problem( $dir, $www, array $owners ) {
    if ( is_link( rtrim( $dir, '/' ) ) ) {
        return "$dir is a symbolic link";
    }
    if ( !is_dir( $dir ) ) {
        return "$dir is not a directory";
    }
    $real  = realpath( $dir );
    $wreal = realpath( $www );
    if ( $wreal !== false && strpos( $real . '/', rtrim( $wreal, '/' ) . '/' ) === 0 ) {
        return "$dir is inside the web root $www";
    }
    $st = stat( $real );
    if ( !in_array( $st[ 'uid' ], $owners, true ) ) {
        return "$dir is owned by uid {$st['uid']}, not by root, the account running this or the sudo user";
    }
    if ( $st[ 'mode' ] & 0022 ) {
        return sprintf( "%s is writable by its group or by others (mode %04o)", $dir, $st[ 'mode' ] & 07777 );
    }
    return '';
}

## The bytes of the staged model for $family in $dir, read once, or null with $why.
function ra_read_staged( $dir, $family, array $owners, &$why = null ) {
    $path = rtrim( $dir, '/' ) . '/' . ra_file_name( $family );
    if ( is_link( $path ) ) {
        $why = "$path is a symbolic link";
        return null;
    }
    if ( !is_file( $path ) ) {
        $why = "$path is missing";
        return null;
    }
    $st = stat( $path );
    if ( !in_array( $st[ 'uid' ], $owners, true ) ) {
        $why = "$path is owned by uid {$st['uid']}, not by root, the account running this or the sudo user";
        return null;
    }
    if ( $st[ 'mode' ] & 0022 ) {
        $why = sprintf( "%s is writable by its group or by others (mode %04o)", $path, $st[ 'mode' ] & 07777 );
        return null;
    }
    if ( $st[ 'size' ] > ra_max_bytes() ) {
        $why = "$path is larger than " . ra_max_bytes() . " bytes";
        return null;
    }
    $bytes = @file_get_contents( $path );
    if ( $bytes === false ) {
        $why = "$path could not be read";
        return null;
    }
    $why = '';
    return $bytes;
}

## Why $bytes are not the frozen model for $family, or ''. $load reads a file the way the
## advisory does and returns its declared family, throwing for a file it could not use.
function ra_model_problem( $bytes, $family, callable $load ) {
    $pins = ra_pins();
    $sha  = hash( 'sha256', $bytes );
    if ( !isset( $pins[ $family ] ) || $sha !== $pins[ $family ] ) {
        return "sha256 $sha is not the frozen $family model";
    }
    $tmp = tempnam( sys_get_temp_dir(), 'uslims_runtime_advisory-' );
    if ( $tmp === false || file_put_contents( $tmp, $bytes ) !== strlen( $bytes ) ) {
        if ( $tmp !== false ) {
            @unlink( $tmp );
        }
        return "no private temporary copy could be written to check it";
    }
    try {
        $declared = (string) $load( $tmp );
    } catch ( Throwable $e ) {
        @unlink( $tmp );
        return "common's loader refuses it: " . $e->getMessage();
    }
    @unlink( $tmp );
    if ( $declared !== $family ) {
        return "it declares family $declared, not $family";
    }
    return '';
}

## The state of the installed model file $path for $family: 'absent', 'link', 'ok' (pinned content,
## owner $uid, group $gid, mode 0640), 'perms' (pinned content, other owner, group or mode) or
## 'differs'. $sha is set to its sha256 when it is a file.
function ra_installed_state( $path, $family, $uid, $gid, &$sha = null ) {
    $sha = null;
    if ( is_link( $path ) ) {
        return 'link';
    }
    if ( !file_exists( $path ) ) {
        return 'absent';
    }
    if ( !is_file( $path ) ) {
        return 'differs';
    }
    $sha  = hash_file( 'sha256', $path );
    $pins = ra_pins();
    if ( $sha !== ( $pins[ $family ] ?? null ) ) {
        return 'differs';
    }
    clearstatcache( true, $path );
    $st = stat( $path );
    return $st[ 'uid' ] === $uid && $st[ 'gid' ] === $gid && ( $st[ 'mode' ] & 07777 ) === 0640 ? 'ok' : 'perms';
}

## The next token from $i that is not whitespace or a comment, or null.
function ra_next_code_token( array $tokens, $i ) {
    for ( $n = count( $tokens ); $i < $n; $i++ ) {
        if ( !is_array( $tokens[ $i ] ) || !in_array( $tokens[ $i ][ 0 ], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
            return $i;
        }
    }
    return null;
}

## Whether token $t opens or closes a bracket: 1, -1 or 0.
function ra_bracket( $t ) {
    if ( is_array( $t ) ) {
        return in_array( $t[ 0 ], [ T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ], true ) ? 1 : 0;
    }
    if ( in_array( $t, [ '(', '[', '{' ], true ) ) {
        return 1;
    }
    return in_array( $t, [ ')', ']', '}' ], true ) ? -1 : 0;
}

## The last top-level "$var = ...;" in $tokens (not inside a block, function or brackets):
## [ variable token, '=' token, ';' token ], or null. Pure.
function ra_last_assignment( array $tokens, $var ) {
    $found = null;
    $depth = 0;
    for ( $i = 0, $n = count( $tokens ); $i < $n; $i++ ) {
        $t = $tokens[ $i ];
        $b = ra_bracket( $t );
        if ( $b !== 0 ) {
            $depth += $b;
            continue;
        }
        if ( $depth !== 0 || !is_array( $t ) || $t[ 0 ] !== T_VARIABLE || $t[ 1 ] !== '$' . $var ) {
            continue;
        }
        $eq = ra_next_code_token( $tokens, $i + 1 );
        if ( $eq === null || $tokens[ $eq ] !== '=' ) {
            continue;
        }
        $end = null;
        for ( $k = $eq + 1, $d = 0; $k < $n; $k++ ) {
            $d += ra_bracket( $tokens[ $k ] );
            if ( $d === 0 && $tokens[ $k ] === ';' ) {
                $end = $k;
                break;
            }
            if ( $d === 0 && is_array( $tokens[ $k ] ) && $tokens[ $k ][ 0 ] === T_CLOSE_TAG ) {
                break;
            }
        }
        if ( $end === null ) {
            continue;
        }
        $found = [ $i, $eq, $end ];
        $i = $end;
    }
    return $found;
}

function ra_tokens_text( array $tokens, $from, $to ) {
    $text = '';
    for ( $i = $from; $i <= $to; $i++ ) {
        $text .= is_array( $tokens[ $i ] ) ? $tokens[ $i ][ 1 ] : $tokens[ $i ];
    }
    return $text;
}

## $text with "$line" added as the file's last statement: before a closing tag that ends it, else at the end. Pure.
function ra_appended_text( $text, $line ) {
    if ( preg_match( '/\?>\s*$/', $text, $m, PREG_OFFSET_CAPTURE ) ) {
        return rtrim( substr( $text, 0, $m[ 0 ][ 1 ] ) ) . "\n\n$line\n?>\n";
    }
    return rtrim( $text ) . "\n\n$line\n";
}

## $text with the advisory switch set to $on, or null with $why: its last top-level assignment changed
## where it stands, or, with $append or when there is none, a new last statement. $how says which. Pure.
function ra_switch_text( $text, $on, $append = false, &$how = null, &$why = null ) {
    $tokens = token_get_all( $text );
    if ( !$tokens || !is_array( $tokens[ 0 ] ) || $tokens[ 0 ][ 0 ] !== T_OPEN_TAG ) {
        $why = "it does not start with <?php";
        return null;
    }
    $value = $on ? 'true' : 'false';
    $why   = '';
    $at    = $append ? null : ra_last_assignment( $tokens, 'global_runtime_advisory_enabled' );
    if ( $at === null ) {
        $how = 'appended';
        return ra_appended_text( $text, "\$global_runtime_advisory_enabled = $value;" );
    }
    $how = 'changed';
    return ra_tokens_text( $tokens, 0, $at[ 1 ] ) . " $value" . ra_tokens_text( $tokens, $at[ 2 ], count( $tokens ) - 1 );
}

## Whether config variables $vars turn the advisory on, as common reads them (empty() is off). Pure.
function ra_switch_on( array $vars ) {
    return !empty( $vars[ 'global_runtime_advisory_enabled' ] );
}

## The variables other than the switch that differ between $before and $after, ignoring $unstable
## (values that differ between two reads of the same file). Pure.
function ra_other_differences( array $before, array $after, array $unstable = [] ) {
    $differ = [];
    foreach ( array_keys( $before + $after ) as $name ) {
        if ( $name === 'global_runtime_advisory_enabled' || in_array( $name, $unstable, true ) ) {
            continue;
        }
        if ( !array_key_exists( $name, $before ) || !array_key_exists( $name, $after )
             || json_encode( $before[ $name ] ) !== json_encode( $after[ $name ] ) ) {
            $differ[] = '$' . $name;
        }
    }
    return $differ;
}

## The names whose values differ between two reads of the same config. Pure.
function ra_unstable_names( array $first, array $second ) {
    $names = [];
    foreach ( $first as $name => $value ) {
        if ( array_key_exists( $name, $second ) && json_encode( $value ) !== json_encode( $second[ $name ] ) ) {
            $names[] = $name;
        }
    }
    return $names;
}

## The instance and site cluster_config.php files under $www that dbinst loads after global_config.php,
## each of which can override any global setting.
function ra_instance_config_files( $www ) {
    $files = glob( rtrim( $www, '/' ) . '/uslims3/*/cluster_config.php' ) ?: [];
    if ( is_file( rtrim( $www, '/' ) . '/uslims3/cluster_config.php' ) ) {
        $files[] = rtrim( $www, '/' ) . '/uslims3/cluster_config.php';
    }
    sort( $files );
    return $files;
}

## The files of $files whose text names an advisory setting, so they may override global_config.php's.
function ra_overriding_files( array $files ) {
    return array_values( array_filter( $files, function ( $file ) {
        return preg_match( '/global_runtime_advisory_(enabled|artifact)/', (string) @file_get_contents( $file ) ) === 1;
    } ) );
}

## The identity the advisory scores a cluster entry as: the same rule as common's
## submit_slurm::resolvePredictionClusterIdentity(). [ identity, source ]. Pure.
function ra_prediction_identity( $alias, $entry ) {
    $entry = is_array( $entry ) ? $entry : [];
    if ( isset( $entry[ 'prediction_cluster_name' ] ) && is_string( $entry[ 'prediction_cluster_name' ] )
         && $entry[ 'prediction_cluster_name' ] !== '' ) {
        return [ $entry[ 'prediction_cluster_name' ], 'configured' ];
    }
    if ( isset( $entry[ 'name' ] ) && $entry[ 'name' ] !== '' ) {
        return [ (string) $entry[ 'name' ], 'fallback_name' ];
    }
    return [ (string) $alias, 'fallback_alias' ];
}

## Per active real cluster entry (pools, which hold 'clusters', left out): [ alias, identity, source,
## code, [ family => 'yes' | 'no' | 'no model' ] ]. $code maps an identity to its code or null;
## $knows( family, code ) says whether that family's model has an indicator for the code, or null
## when there is no model for the family. Pure.
function ra_coverage( array $cluster_details, callable $code, callable $knows ) {
    $rows = [];
    foreach ( $cluster_details as $alias => $entry ) {
        if ( !is_array( $entry ) || empty( $entry[ 'active' ] ) || array_key_exists( 'clusters', $entry ) ) {
            continue;
        }
        list( $identity, $source ) = ra_prediction_identity( $alias, $entry );
        $c = $code( $identity );
        $families = [];
        foreach ( ra_families() as $family ) {
            $k = $c === null ? false : $knows( $family, $c );
            $families[ $family ] = $k === null ? 'no model' : ( $k ? 'yes' : 'no' );
        }
        $rows[] = [ (string) $alias, $identity, $source, $c, $families ];
    }
    return $rows;
}

## One history line: UTC time, who, what, the switch after the run and whether the run changed it. Pure.
function ra_history_line( $time, $user, $action, $switch, array $models, $switched = false ) {
    $parts = [ gmdate( 'Y-m-d\TH:i:s\Z', $time ), "user=$user", "action=$action", "switch=$switch",
               'switched=' . ( $switched ? 'yes' : 'no' ) ];
    foreach ( $models as $family => $sha ) {
        $parts[] = "$family=" . ( $sha === null ? '-' : substr( $sha, 0, 12 ) );
    }
    return implode( ' ', $parts );
}

## The last line of history file $file, or with $switched the last that changed the switch; null when
## there is none.
function ra_last_history( $file, $switched = false ) {
    $lines = is_file( $file ) ? file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : false;
    if ( $lines && $switched ) {
        $lines = array_values( preg_grep( '/ switched=yes /', $lines ) );
    }
    return $lines ? (string) end( $lines ) : null;
}

## One tab-separated line: null as NULL (as the readout reads it), tabs and line breaks as spaces. Pure.
function ra_tsv_line( array $values ) {
    return implode( "\t", array_map( function ( $v ) {
        return $v === null ? 'NULL' : str_replace( [ "\t", "\r", "\n" ], ' ', (string) $v );
    }, $values ) ) . "\n";
}

## The export's instance labels: $labels (name => label, as the key on the host holds them) with each
## name of $names it lacks given the next number after the highest, in name order. Pure.
function ra_assign_labels( array $labels, array $names ) {
    $new = array_values( array_diff( array_unique( $names ), array_keys( $labels ) ) );
    sort( $new );
    $n = 0;
    foreach ( $labels as $label ) {
        $n = max( $n, (int) substr( $label, strlen( 'instance-' ) ) );
    }
    foreach ( $new as $name ) {
        $labels[ $name ] = 'instance-' . ( ++$n );
    }
    return $labels;
}

## The label key's text, one "label<TAB>name" line each, and back. Pure.
function ra_labels_text( array $labels ) {
    $text = '';
    foreach ( $labels as $name => $label ) {
        $text .= "$label\t$name\n";
    }
    return $text;
}

## Null when $text is not a key this tool wrote: empty, a malformed line, or a label or name twice.
function ra_labels_parse( $text ) {
    $labels = [];
    foreach ( preg_split( '/\n/', (string) $text, -1, PREG_SPLIT_NO_EMPTY ) as $line ) {
        $f = explode( "\t", $line );
        if ( count( $f ) !== 2 || !preg_match( '/^instance-[1-9]\d*$/', $f[ 0 ] )
             || isset( $labels[ $f[ 1 ] ] ) || in_array( $f[ 0 ], $labels, true ) ) {
            return null;
        }
        $labels[ $f[ 1 ] ] = $f[ 0 ];
    }
    return $labels ?: null;
}

## Whether $name is a plain database or table name, safe to quote into SQL. Pure.
function ra_sql_name( $name ) {
    return is_string( $name ) && preg_match( '/^[A-Za-z0-9_]{1,64}$/', $name ) === 1;
}

## The readout's outcome row for request $request_id of $us3_db from its results $results (each with
## CPUTime, CPUCount, queueStatus, failed, start_epoch, end_epoch; oldest first) and the request's
## method and submit_epoch: the latest result decides, as the readout keys one outcome per request. Pure.
function ra_outcome_row( $us3_db, $request_id, $method, $submit_epoch, array $results ) {
    $last = $results ? end( $results ) : null;
    return [
        'us3_db'           => $us3_db,
        'request_id'       => $request_id,
        'cpu_time'         => $last === null ? null : $last[ 'CPUTime' ],
        'CPUCount'         => $last === null ? null : $last[ 'CPUCount' ],
        'result_completed' => $last === null ? null
                              : ( $last[ 'queueStatus' ] === 'completed' && !$last[ 'failed' ] ? 1 : 0 ),
        'queue_status'     => $last === null ? 'no-result' : $last[ 'queueStatus' ],
        'result_count'     => count( $results ),
        'method'           => $method,
        'submit_epoch'     => $submit_epoch,
        'start_epoch'      => $last === null ? null : $last[ 'start_epoch' ],
        'end_epoch'        => $last === null ? null : $last[ 'end_epoch' ],
    ];
}
