<?php

# user defines

$us3lims             = exec( "ls -d ~us3/lims" );
$ll_base_dir         = "$us3lims/etc/joblog";
$us3bin              = "$us3lims/bin";
$wwwpath             = "/srv/www/htdocs";
$global_config_file  = "$wwwpath/common/global_config.php";

include "$us3bin/listen-config.php";

# end user defines

$self = __FILE__;
    
$notes = <<<__EOD
usage: $self {options} {db_config_file}

information about defined clusters

Options

--help                : print this information and exit

--list                : list clusters
--only-active         : list only active entries
--db dbname           : restrict results to dbname (can be specified multiple times)

--compare             : compare each cluster entry in global_config.php with its entry in
                        global_config.php.template (keys and values), list the entries only one of
                        them has, and check that submission accepts each active entry
--slurm-memory        : report the job memory limits of this host's Slurm, and what the jobs of each
                        active entry request and get under them
--wwwpath dir         : the web document root (default /srv/www/htdocs)

--compare and --slurm-memory only read, and need no db_config_file; with neither --list,
--only-active nor --db given, the instance listing is not printed.


__EOD;

require "utility.php";
$u_argv = $argv;
array_shift( $u_argv ); # first element is program name
$anyargs    = false;

$use_dbs    = [];
$list       = false;
$onlyactive = false;
$compare    = false;
$slurm_memory = false;
$listing    = false;   ## --list, --only-active or --db: the instance listing

while( count( $u_argv ) && substr( $u_argv[ 0 ], 0, 1 ) == "-" ) {
    $anyargs = true;
    switch( $arg = $u_argv[ 0 ] ) {
        case "--help": {
            echo $notes;
            exit;
        }
        case "--db": {
            array_shift( $u_argv );
            $use_dbs[] = array_shift( $u_argv );
            $listing = true;
            break;
        }
        case "--list": {
            array_shift( $u_argv );
            $list = true;
            $listing = true;
            break;
        }
        case "--only-active": {
            array_shift( $u_argv );
            $onlyactive = true;
            $listing = true;
            break;
        }
        case "--compare": {
            array_shift( $u_argv );
            $compare = true;
            break;
        }
        case "--slurm-memory": {
            array_shift( $u_argv );
            $slurm_memory = true;
            break;
        }
        case "--wwwpath": {
            array_shift( $u_argv );
            $wwwpath = rtrim( (string) array_shift( $u_argv ), '/' );
            if ( $wwwpath === '' ) {
                error_exit( "\nOption --wwwpath requires a directory\n\n$notes" );
            }
            $global_config_file = "$wwwpath/common/global_config.php";
            break;
        }
      default:
        error_exit( "\nUnknown option '$u_argv[0]'\n\n$notes" );
    }        
}

$config_file = "db_config.php";
if ( count( $u_argv ) ) {
    $use_config_file = array_shift( $u_argv );
} else {
    $use_config_file = $config_file;
}

if ( !$anyargs || count( $u_argv ) ) {
    echo $notes;
    exit;
}

## --compare and --slurm-memory only read global_config.php, its template and Slurm, so they need no
## db_config file; the instance listing runs only with --list, --only-active or --db (ultrascan-tickets#1411).
if ( $compare ) {
    report_compare( $wwwpath );
}
if ( $slurm_memory ) {
    report_slurm_memory( $wwwpath );
}
if ( ( $compare || $slurm_memory ) && !$listing ) {
    exit( 0 );
}

if ( !file_exists( $use_config_file ) ) {
    fwrite( STDERR, "$self: 
$use_config_file does not exist

to fix:

cp {$config_file}.template $use_config_file
and edit with appropriate values
")
        ;
    exit(-1);
}
            
file_perms_must_be( $use_config_file );
require $use_config_file;

### --compare and --slurm-memory (ultrascan-tickets#1411)

## "Key = Value" lines, as "scontrol show config" prints them, its cgroup section included. Pure.
function slurm_config_values( $text ) {
    $values = [];
    foreach ( preg_split( '/\r?\n/', (string) $text ) as $line ) {
        if ( preg_match( '/^(\S+)\s+=\s?(.*)$/', $line, $m ) ) {
            $values[ $m[ 1 ] ] = trim( $m[ 2 ] );
        }
    }
    return $values;
}

## One record per line of "scontrol show node -o" or "scontrol show partition -o": its Key=Value
## fields. A value with spaces in it (a node's OS=) keeps only its first word. Pure.
function slurm_records( $text ) {
    $records = [];
    foreach ( preg_split( '/\r?\n/', (string) $text ) as $line ) {
        preg_match_all( '/(?:^|\s)([A-Za-z][A-Za-z0-9_]*)=(\S*)/', $line, $m, PREG_SET_ORDER );
        $record = [];
        foreach ( $m as $field ) {
            if ( !array_key_exists( $field[ 1 ], $record ) ) {
                $record[ $field[ 1 ] ] = $field[ 2 ];
            }
        }
        if ( $record ) {
            $records[] = $record;
        }
    }
    return $records;
}

## A Slurm memory size in MB: "2000" (MB), "500000M", "16G", "1T", "512K". Null when it isn't one. Pure.
function slurm_mem_mb( $value ) {
    if ( !preg_match( '/^\s*(\d+(?:\.\d+)?)\s*([KMGT]?)\s*$/i', (string) $value, $m ) ) {
        return null;
    }
    $factor = [ '' => 1, 'K' => 1 / 1024, 'M' => 1, 'G' => 1024, 'T' => 1048576 ][ strtoupper( $m[ 2 ] ) ];
    return (int) floor( (float) $m[ 1 ] * $factor );
}

## Whether this Slurm holds each job to its memory: memory a consumable resource
## (SelectTypeParameters ..._MEMORY), each node's RealMemory set, task/cgroup, and
## ConstrainRAMSpace=yes in cgroup.conf, as us3lims-roles' config-lims-slurm and upgrade-lims-slurm
## set them. Returns [ 'on' => bool, 'missing' => [ what is not set ] ]. Pure.
function slurm_memory_state( array $config, array $nodes ) {
    $missing = [];
    if ( stripos( (string) ( $config[ 'SelectTypeParameters' ] ?? '' ), '_MEMORY' ) === false ) {
        $missing[] = "memory is not a consumable resource (SelectTypeParameters="
                   . ( $config[ 'SelectTypeParameters' ] ?? 'unset' ) . ")";
    }
    foreach ( $nodes as $node ) {
        if ( (int) ( $node[ 'RealMemory' ] ?? 0 ) <= 1 ) {
            $missing[] = "node " . ( $node[ 'NodeName' ] ?? '?' ) . " has no RealMemory";
        }
    }
    if ( stripos( (string) ( $config[ 'TaskPlugin' ] ?? '' ), 'task/cgroup' ) === false ) {
        $missing[] = "no task/cgroup (TaskPlugin=" . ( $config[ 'TaskPlugin' ] ?? 'unset' ) . ")";
    }
    if ( strtolower( (string) ( $config[ 'ConstrainRAMSpace' ] ?? '' ) ) !== 'yes' ) {
        $missing[] = "cgroup.conf does not set ConstrainRAMSpace=yes";
    }
    return [ 'on' => !$missing, 'missing' => $missing ];
}

## What an entry's jobs ask Slurm for: a "#SBATCH --mem" or "--mem-per-cpu" directive, or mempercore
## when the entry has no sbatch_directives, as common's jobsubmit.php reads them. Returns
## [ 'basis' => 'per_cpu'|'per_node'|'none', 'mb' => MB or null, 'text' => where it comes from ]. Pure.
function entry_memory_request( array $entry ) {
    $directives = (array) ( $entry[ 'sbatch_directives' ] ?? [] );
    foreach ( $directives as $directive ) {
        if ( preg_match( '/^#SBATCH\s+--mem(-per-cpu)?(?:=|\s+)(\S+)$/', (string) $directive, $m ) ) {
            return [ 'basis' => $m[ 1 ] !== '' ? 'per_cpu' : 'per_node', 'mb' => slurm_mem_mb( $m[ 2 ] ),
                     'text' => (string) $directive ];
        }
    }
    if ( !$directives && isset( $entry[ 'mempercore' ] ) ) {
        return [ 'basis' => 'per_cpu', 'mb' => (int) $entry[ 'mempercore' ],
                 'text' => 'mempercore ' . (int) $entry[ 'mempercore' ] ];
    }
    return [ 'basis' => 'none', 'mb' => null, 'text' => 'no memory request' ];
}

## What the largest job of an entry (maxproc tasks, one CPU each) asks for and gets: $state from
## slurm_memory_state(), $def_mem_per_cpu this Slurm's DefMemPerCPU in MB (0 when not set), $real the
## largest RealMemory in MB of the nodes in the entry's queue (0 or 1 when none is set).
## Returns [ fits => bool, text ]. Pure.
function entry_memory_verdict( array $entry, array $state, $def_mem_per_cpu, $real ) {
    $tasks   = max( 1, (int) ( $entry[ 'maxproc' ] ?? 1 ) );
    $request = entry_memory_request( $entry );
    $of      = $real > 1 ? " of the node's $real MB" : '';
    if ( $request[ 'basis' ] === 'none' ) {
        if ( !$state[ 'on' ] ) {
            return [ true, "no memory request; nothing limits its jobs' memory" ];
        }
        if ( $def_mem_per_cpu <= 0 ) {
            return [ true, "no memory request, and no DefMemPerCPU: a job gets the node's whole memory" ];
        }
        $need = $def_mem_per_cpu * $tasks;
        return $real > 1 && $need > $real
            ? [ false, "no memory request: a job of $tasks tasks gets DefMemPerCPU $def_mem_per_cpu x $tasks"
                     . " = $need MB, more than the node's $real MB, so Slurm refuses it" ]
            : [ true, "no memory request: a job of $tasks tasks is held to DefMemPerCPU $def_mem_per_cpu x $tasks"
                    . " = $need MB$of" ];
    }
    if ( $request[ 'mb' ] === null ) {
        return [ false, "{$request['text']}: not a memory size Slurm reads" ];
    }
    $need = $request[ 'basis' ] === 'per_cpu' ? $request[ 'mb' ] * $tasks : $request[ 'mb' ];
    $asks = $request[ 'basis' ] === 'per_cpu' ? "a job of $tasks tasks asks for $need MB" : "a job asks for $need MB";
    if ( $real <= 1 ) {
        return [ false, "{$request['text']}: $asks, and Slurm refuses every job that asks for memory"
                        . " while the node has no RealMemory" ];
    }
    if ( $need > $real ) {
        return [ false, "{$request['text']}: $asks, more than the node's $real MB, so Slurm refuses it" ];
    }
    return $state[ 'on' ]
        ? [ true, "{$request['text']}: $asks$of, and is held to it" ]
        : [ true, "{$request['text']}: $asks$of, but nothing holds it to that while the limits are off" ];
}

## How each entry of this host's $cluster_details differs from the template's entry of the same
## name. Values compare by type and value. Returns
## [ 'host_only' => [ names ], 'template_only' => [ names ],
##   'entries' => [ name => [ 'differ' => [ key => [ host, template ] ],
##                            'host_keys' => [ keys only the host's entry has ],
##                            'template_keys' => [ keys only the template's entry has ] ] ] ]. Pure.
function cluster_template_diff( array $host, array $template ) {
    $diff = [ 'host_only' => [], 'template_only' => [], 'entries' => [] ];
    foreach ( $host as $name => $entry ) {
        if ( !array_key_exists( $name, $template ) ) {
            $diff[ 'host_only' ][] = (string) $name;
            continue;
        }
        $mine   = is_array( $entry ) ? $entry : [];
        $theirs = is_array( $template[ $name ] ) ? $template[ $name ] : [];
        $result = [ 'differ' => [], 'host_keys' => [], 'template_keys' => [] ];
        foreach ( $mine as $key => $value ) {
            if ( !array_key_exists( $key, $theirs ) ) {
                $result[ 'host_keys' ][] = (string) $key;
            } elseif ( json_encode( $value ) !== json_encode( $theirs[ $key ] ) ) {
                $result[ 'differ' ][ $key ] = [ $value, $theirs[ $key ] ];
            }
        }
        foreach ( $theirs as $key => $value ) {
            if ( !array_key_exists( $key, $mine ) ) {
                $result[ 'template_keys' ][] = (string) $key;
            }
        }
        $diff[ 'entries' ][ (string) $name ] = $result;
    }
    foreach ( $template as $name => $entry ) {
        if ( !array_key_exists( $name, $host ) ) {
            $diff[ 'template_only' ][] = (string) $name;
        }
    }
    return $diff;
}

## Why an active entry would not take jobs, as far as its own keys show: no env_script_lines
## (submission refuses every job; uslims_upgrade.php's step 8 leaves it open), a remote entry without
## status_script (cluster_status.php doesn't probe it, so the web tier greys it out), and a mempercore
## its sbatch_directives make submission ignore. $directive_error is common's
## jobsubmit::site_directive_error() for the entry ('' when it has none, or the class isn't there):
## directives, sharing and memory as submission itself checks them. Pure.
function cluster_entry_problems( array $entry, $directive_error = '' ) {
    $problems = [];
    if ( !array_key_exists( 'env_script_lines', $entry ) ) {
        $problems[] = "no env_script_lines: submission refuses every job ('' when the cluster needs none)";
    }
    if ( trim( (string) ( $entry[ 'status_script' ] ?? '' ) ) === ''
         && !cluster_entry_is_local( $entry[ 'localhost' ] ?? false ) ) {
        $problems[] = "remote, with no status_script: cluster_status.php does not probe it, so the web tier greys it out";
    }
    if ( isset( $entry[ 'mempercore' ] ) && (array) ( $entry[ 'sbatch_directives' ] ?? [] ) ) {
        $problems[] = "mempercore is ignored, because the entry has sbatch_directives;"
                    . " put a #SBATCH --mem-per-cpu line among them instead";
    }
    if ( $directive_error !== '' ) {
        $problems[] = "submission refuses every job: $directive_error";
    }
    return $problems;
}

## A cluster setting on one line: a string quoted, its line breaks shown as " | ", cut to $max
## characters. Pure.
function cluster_value_text( $value, $max = 60 ) {
    if ( is_string( $value ) ) {
        $text = "'" . str_replace( [ "\r\n", "\n" ], ' | ', $value ) . "'";
    } elseif ( is_bool( $value ) ) {
        $text = $value ? 'true' : 'false';
    } elseif ( $value === null ) {
        $text = 'null';
    } elseif ( is_array( $value ) ) {
        $text = json_encode( $value, JSON_UNESCAPED_SLASHES );
    } else {
        $text = (string) $value;
    }
    return strlen( $text ) > $max ? substr( $text, 0, $max - 3 ) . '...' : $text;
}

## Whether the common checkout at $common is 4.3.0 or later, from its VERSION file, with $version set to
## what the file says ('' when there is none). Only the numeric part counts, so "4.3.0-dev" is 4.3.0, as
## in uslims_upgrade.php's version_at_least(). 4.3.0's submission rules apply only from then on.
function common_is_430( $common, &$version = null ) {
    $version = trim( (string) @file_get_contents( "$common/VERSION" ) );
    $numeric = rtrim( preg_replace( '/[^0-9.].*$/', '', $version ), '.' );
    return $numeric !== '' && version_compare( $numeric, '4.3.0', '>=' );
}

## $cluster_details of a config file, read in a separate process (config_vars()), or null with $why.
function read_cluster_details( $file, &$why = null ) {
    if ( !is_file( $file ) ) {
        $why = "$file does not exist";
        return null;
    }
    $vars = config_vars( $file, $read_why );
    if ( $vars === null ) {
        $why = "$file could not be read: $read_why";
        return null;
    }
    if ( !is_array( $vars[ 'cluster_details' ] ?? null ) ) {
        $why = "$file defines no \$cluster_details array";
        return null;
    }
    $why = '';
    return $vars[ 'cluster_details' ];
}

## --compare: this host's global_config.php entries against global_config.php.template's.
function report_compare( $wwwpath ) {
    $host_file = "$wwwpath/common/global_config.php";
    $tpl_file  = "$wwwpath/common/global_config.php.template";
    headerline( "Cluster entries: global_config.php compared with global_config.php.template" );
    echo "this host: $host_file\ntemplate:  $tpl_file\n";
    $host = read_cluster_details( $host_file, $why );
    if ( $host === null ) {
        echo "cannot compare: $why\n";
        return;
    }
    $template = read_cluster_details( $tpl_file, $why );
    if ( $template === null ) {
        echo "cannot compare: $why\n";
        return;
    }
    ## 4.3.0's submission rules, with submission's own check of sbatch_directives, sharing and memory
    ## as uslims_upgrade.php's step 8 uses it; a release before 4.3.0 submits by other rules.
    $rules_430 = common_is_430( "$wwwpath/common", $common_version );
    $jobsubmit_file = "$wwwpath/common/class/jobsubmit.php";
    if ( $rules_430 && is_file( $jobsubmit_file ) ) {
        require_once $jobsubmit_file;
    }
    $can_check_directives = $rules_430 && method_exists( 'jobsubmit', 'site_directive_error' );

    ksort( $host );
    $diff = cluster_template_diff( $host, $template );
    foreach ( $host as $name => $entry ) {
        $entry  = is_array( $entry ) ? $entry : [];
        $active = !empty( $entry[ 'active' ] );
        $pool   = isset( $entry[ 'clusters' ] ) && is_array( $entry[ 'clusters' ] );
        $where  = $pool ? 'pool' : ( cluster_entry_is_local( $entry[ 'localhost' ] ?? false ) ? 'local' : 'remote' );
        echo "\n$name (" . ( $active ? 'active' : 'inactive' ) . ", $where)\n";
        if ( !isset( $diff[ 'entries' ][ $name ] ) ) {
            echo "   not in the template\n";
        } else {
            $d = $diff[ 'entries' ][ $name ];
            foreach ( $d[ 'differ' ] as $key => list( $mine, $theirs ) ) {
                printf( "   %-20s this host %-40s template %s\n", $key, cluster_value_text( $mine, 40 ), cluster_value_text( $theirs ) );
            }
            if ( $d[ 'host_keys' ] ) {
                echo "   keys only this host has: " . implode( ', ', $d[ 'host_keys' ] ) . "\n";
            }
            if ( $d[ 'template_keys' ] ) {
                echo "   keys only the template has: " . implode( ', ', $d[ 'template_keys' ] ) . "\n";
            }
            if ( !$d[ 'differ' ] && !$d[ 'host_keys' ] && !$d[ 'template_keys' ] ) {
                echo "   the same as the template\n";
            }
        }
        if ( $active && !$pool && $rules_430 ) {
            $error = $can_check_directives ? jobsubmit::site_directive_error( $name, $entry ) : '';
            foreach ( cluster_entry_problems( $entry, $error ) as $problem ) {
                echo "   problem: $problem\n";
            }
        }
    }
    if ( $diff[ 'template_only' ] ) {
        echo "\nentries only the template has: " . implode( ', ', $diff[ 'template_only' ] ) . "\n";
    }
    if ( !$rules_430 ) {
        echo "\nnote: common is " . ( $common_version !== '' ? $common_version : "of unknown release (no VERSION file)" )
           . ", so the active entries were not checked against 4.3.0's submission rules\n";
    } elseif ( !$can_check_directives ) {
        echo "\nnote: $jobsubmit_file has no site_directive_error(), so sbatch_directives, sharing and"
           . " memory requests were not checked as submission checks them\n";
    }
}

## --slurm-memory: this host's Slurm memory limits, and what each active entry's jobs ask for under them.
function report_slurm_memory( $wwwpath ) {
    headerline( "Slurm job memory limits on this host" );
    list( $config_text, $config_err, $config_rc ) = capture( 'scontrol show config' );
    $slurm = $config_rc === 0;
    $config = $state = null;
    $nodes = $partitions = [];
    if ( !$slurm ) {
        echo "no local Slurm answered: scontrol show config: "
           . ( $config_err !== '' ? $config_err : "exit $config_rc" ) . "\n";
    } else {
        $config = slurm_config_values( $config_text );
        $nodes  = slurm_records( capture( 'scontrol show node -o' )[ 0 ] );
        $state  = slurm_memory_state( $config, $nodes );
        list( $fs ) = capture( 'stat -fc %T /sys/fs/cgroup' );
        $cgroup = trim( $fs ) === 'cgroup2fs' ? 'cgroup v2' : ( trim( $fs ) === 'tmpfs' ? 'cgroup v1' : 'cgroup ' . trim( $fs ) );
        echo "Slurm " . ( $config[ 'SLURM_VERSION' ] ?? '?' ) . ", $cgroup\n";
        foreach ( [ 'SelectTypeParameters', 'DefMemPerCPU', 'DefMemPerNode', 'MaxMemPerNode', 'TaskPlugin',
                    'ProctrackType', 'ConstrainRAMSpace', 'ConstrainSwapSpace', 'AllowedSwapSpace' ] as $key ) {
            if ( isset( $config[ $key ] ) ) {
                printf( "   %-22s %s\n", $key, $config[ $key ] );
            }
        }
        foreach ( $nodes as $node ) {
            printf( "   node %-17s %s CPUs, RealMemory %s MB, partitions %s\n", $node[ 'NodeName' ] ?? '?',
                    $node[ 'CPUTot' ] ?? '?', $node[ 'RealMemory' ] ?? '?', $node[ 'Partitions' ] ?? '-' );
        }
        echo $state[ 'on' ]
            ? "memory limits: ON. Each job is held to the memory Slurm gives it.\n"
            : "memory limits: OFF: " . implode( '; ', $state[ 'missing' ] ) . ".\n";
    }

    $clusters = read_cluster_details( "$wwwpath/common/global_config.php", $why );
    if ( $clusters === null ) {
        echo "cannot read the cluster entries: $why\n";
        return;
    }
    $def = $slurm ? (int) ( $config[ 'DefMemPerCPU' ] ?? 0 ) : 0;
    ksort( $clusters );
    echo "\nactive entries:\n";
    foreach ( $clusters as $name => $entry ) {
        if ( !is_array( $entry ) || empty( $entry[ 'active' ] ) || isset( $entry[ 'clusters' ] ) ) {
            continue;
        }
        if ( !cluster_entry_is_local( $entry[ 'localhost' ] ?? false ) ) {
            printf( "   %-20s remote: its own Slurm sets the limits; %s\n", $name, entry_memory_request( $entry )[ 'text' ] );
            continue;
        }
        if ( !$slurm ) {
            printf( "   %-20s local, but no local Slurm answered; %s\n", $name, entry_memory_request( $entry )[ 'text' ] );
            continue;
        }
        $queue = (string) ( $entry[ 'queue' ] ?? '' );
        $real  = 0;
        foreach ( $nodes as $node ) {
            if ( in_array( $queue, explode( ',', (string) ( $node[ 'Partitions' ] ?? '' ) ), true ) ) {
                $real = max( $real, (int) ( $node[ 'RealMemory' ] ?? 0 ) );
            }
        }
        list( $fits, $text ) = entry_memory_verdict( $entry, $state, $def, $real );
        printf( "   %-20s queue %s: %s%s\n", $name, $queue, $fits ? '' : 'REFUSED: ', $text );
    }
}

### check global configuration

function check_global_config() {
    global $class_dir;
    global $errors;
    global $debug;
    global $fmt;
    global $global_config_file;
    global $global_cluster_details;
    global $onlyactive;
    
    if ( !isset( $errors ) ) {
        $errors = '';
    }

    $error_msg = function( $msg ) {
        global $errors;
        $errors .= "$msg\n";
    };

    $debug_msg = function( $msg, $debug ) {
        if ( $debug ) {
            echo "debug - $msg\n";
        }
    };

    if ( !isset( $class_dir ) ) {
        $error_msg( "\$class_dir is not set" );
        return;
    }

    if ( !is_dir( $class_dir ) ) {
        $error_msg( "\$class_dir [$class_dir] is not a directory" );
        return;
    }

    ## global configs

    if ( !file_exists( $global_config_file ) ) {
        $error_msg("\$global_config_file_dir [$global_config_file] does not exist");
        return;
    }

    ## read global config first, so dbinst overrides

    try {
        include( $global_config_file );
    } catch ( Exception $e ) {
        $error_msg( "including $global_config_file " . $e->getMessage() );
        return;
    }

    $global_cluster_details = $cluster_details;

    $reqkey = [
        'active'
        ,'airavata'
        ,'name'
        ,'submithost'
        ,'userdn'
        ,'submittype'
        ,'httpport'
        ,'workdir'
        ,'sshport'
        ,'queue'
        ,'maxtime'
        ,'ppn'
        ,'ppbj'
        ,'maxproc'
        ];

    $reqkey_metascheduler = [
        'active'
        ,'name'
        ,'airavata'
        ,'clusters'
        ];

    $msg = (object)[];
    
    ksort( $cluster_details );

    foreach ( $cluster_details as $k => $v ) {
        ## message table fields

        $msg->cluster = $k;
        $msg->active   = array_key_exists( 'active',   $v ) ? boolstr( $v['active'],   'True', 'False' ) : 'Missing';
        $msg->airavata = array_key_exists( 'airavata', $v ) ? boolstr( $v['airavata'], 'True', 'False' ) : 'Missing';
        $msg->pmg      = boolstr( array_key_exists( 'pmg',     $v ) && $v['pmg'],     'True', 'False' );
        $msg->pmgonly  = boolstr( array_key_exists( 'pmgonly', $v ) && $v['pmgonly'], 'True', 'False' );
        $msg->issues   = '';
        if ( array_key_exists( 'airavata', $v ) && array_key_exists( 'clusters', $v ) ) {
            $msg->airavata = sprintf( "Meta[%d]", count( $v['clusters'] ) );
            foreach ( $v['clusters'] as $v2 ) {
                if ( !array_key_exists( $v2, $cluster_details ) ) {
                    $msg->issues .= "meta $v2 missing. ";
                } elseif ( !array_key_exists( 'active', $cluster_details[$v2] ) ) {
                    $msg->issues .= "meta $v2 missing 'active' key. ";
                } elseif ( !$cluster_details[$v2]['active'] ) {
                    $msg->issues .= "meta $v2 is not active. ";
                }
            }
        }
        
        ## do all required keys exist for this cluster?
        foreach ( array_key_exists( "clusters", $v )
                  ? $reqkey_metascheduler
                  : $reqkey
                  as $key ) {
            if ( !array_key_exists( $key, $v ) ) {
                $msg->issues .= "missing '$key' ";
            }
        }
        if ( !$onlyactive ||
             $msg->active == 'True' ) {
            echo sprintf(
                $fmt
                ,$msg->cluster
                ,$msg->active
                ,$msg->airavata
                ,$msg->pmg
                ,$msg->pmgonly
                ,$msg->issues
                );
        }
    }
}

### check cluster status configuration: global_config.php alone says what is probed

function check_cluster_status() {
    global $errors;
    global $fmt;
    global $global_cluster_details;
    global $onlyactive;

    if ( !isset( $errors ) ) {
        $errors = '';
    }

    if ( !isset( $global_cluster_details )
         || !is_array( $global_cluster_details ) ) {
        $errors .= "missing \$global_cluster_details from the global config\n";
        return;
    }

    $details = $global_cluster_details;
    ksort( $details );

    $msg = (object)[];

    foreach ( $details as $k => $v ) {
        if ( !is_array( $v ) || array_key_exists( 'clusters', $v ) ) {
            continue;   ## a pool is not probed; its members are
        }

        $msg->cluster  = $k;
        $msg->active   = array_key_exists( 'active', $v ) ? boolstr( $v['active'], 'True', 'False' ) : 'Missing';
        $msg->airavata = 'n/a';
        $msg->pmg      = 'n/a';
        $msg->pmgonly  = 'n/a';
        $msg->issues   = '';

        if ( $msg->active == 'True' ) {
            if ( trim( (string) ( $v['queue'] ?? '' ) ) === '' ) {
                $msg->issues .= "no queue to probe. ";
            }
            if ( trim( (string) ( $v['status_script'] ?? '' ) ) === ''
                 && !cluster_entry_is_local( $v['localhost'] ?? false ) ) {
                $msg->issues .= "active, but has no status_script, so cluster_status.php does not probe it. ";
            }
        }

        if ( !$onlyactive ||
             $msg->active == 'True' ) {
            echo sprintf(
                $fmt
                ,$msg->cluster
                ,$msg->active
                ,$msg->airavata
                ,$msg->pmg
                ,$msg->pmgonly
                ,$msg->issues
                );
        }
    }
}

function check_db_config( $use_db, $full_path ) {
    global $class_dir;
    global $errors;
    global $fmt;
    global $onlyactive;
    global $debug;
    
    if ( !isset( $errors ) ) {
        $errors = '';
    }

    $error_msg = function( $msg ) {
        global $errors;
        $errors .= "$msg\n";
    };

    $debug_msg = function( $msg, $debug ) {
        if ( $debug ) {
            echo "debug - $msg\n";
        }
    };

    if ( !isset( $class_dir ) ) {
        $error_msg( "\$class_dir is not set" );
        return;
    }

    if ( !is_dir( $class_dir ) ) {
        $error_msg( "\$class_dir [$class_dir] is not a directory" );
        return;
    }

    if ( !isset( $full_path ) ) {
        $error_msg( "\$full_path is not set" );
        return;
    }

    if ( !is_dir( $full_path ) ) {
        $error_msg( "\$full_path [$full_path] is not a directory" );
        return;
    }

    ## dbinst specific configs

    $dbinst_config_file = "$full_path/cluster_config.php";

    if ( !file_exists( $dbinst_config_file ) ) {
        $dbinst_config_file = "$full_path/../uslims3_newlims/cluster_config.php";
        if ( !file_exists( $dbinst_config_file ) ) {
            $error_msg( "no cluster_config.php file found" );
            return;
        }
    }

    echo "config file $dbinst_config_file\n";
    separator();

    ## global configs

    $global_config_file = global_config_for_class_dir( $class_dir );

    if ( !file_exists( $global_config_file ) ) {
        $error_msg("\$global_config_file_dir [$global_config_file] does not exist");
        return;
    }

    ## read global config first, so dbinst overrides

    try {
        include( $global_config_file );
    } catch ( Exception $e ) {
        $error_msg( "including $global_config_file " . $e->getMessage() );
        return;
    }

    try {
        include( $dbinst_config_file );
    } catch ( Exception $e ) {
        $error_msg ( "including $dbinst_config_file " . $e->getMessage() );
        return;
    }

    if ( !isset( $cluster_configuration ) || !is_array( $cluster_configuration ) ) {
        $error_msg( "\$cluster_configuration not set or is not an array" );
        return;
    }

    if ( !isset( $cluster_details ) || !is_array( $cluster_details ) ) {
        $error_msg( "\$cluster_details not set or is not an array" );
        return;
    }

    $reqkey = [
        'active'
        ,'airavata'
        ,'name'
        ,'submithost'
        ,'userdn'
        ,'submittype'
        ,'httpport'
        ,'workdir'
        ,'sshport'
        ,'queue'
        ,'maxtime'
        ,'ppn'
        ,'ppbj'
        ,'maxproc'
        ];

    $reqkey_metascheduler = [
        'active'
        ,'name'
        ,'airavata'
        ,'clusters'
        ];

    $msg = (object)[];
    
    ksort( $cluster_details );

    foreach ( $cluster_details as $k => $v ) {
        ## message table fields

        $msg->cluster = $k;
        $msg->active   = array_key_exists( 'active',   $v ) ? boolstr( $v['active'],   'True', 'False' ) : 'Missing';
        $msg->airavata = array_key_exists( 'airavata', $v ) ? boolstr( $v['airavata'], 'True', 'False' ) : 'Missing';
        $msg->pmg      = boolstr( array_key_exists( 'pmg',     $v ) && $v['pmg'],     'True', 'False' );
        $msg->pmgonly  = boolstr( array_key_exists( 'pmgonly', $v ) && $v['pmgonly'], 'True', 'False' );
        $msg->issues   = '';
        if ( array_key_exists( 'airavata', $v ) && array_key_exists( 'clusters', $v ) ) {
            $msg->airavata = sprintf( "Meta[%d]", count( $v['clusters'] ) );
            foreach ( $v['clusters'] as $v2 ) {
                if ( !array_key_exists( $v2, $cluster_details ) ) {
                    $msg->issues .= "meta $v2 missing. ";
                } elseif ( !array_key_exists( 'active', $cluster_details[$v2] ) ) {
                    $msg->issues .= "meta $v2 missing 'active' key. ";
                } elseif ( !$cluster_details[$v2]['active'] ) {
                    $msg->issues .= "meta $v2 is not active. ";
                }
            }
        }

        ## is this present in $cluster_configuration ?
        if ( !array_key_exists( $k, $cluster_configuration ) ) {
            $msg->active = "False";
            $msg->issues = "not in \$cluster_configuration. "; 
        } else {
            if ( !is_array( $cluster_configuration[$k] ) ) {
                $msg->active = "False";
                $msg->issues = "\$cluster_configuration for this entry is corrupt (not an array). "; 
            }
            
            if ( !array_key_exists( 'active', $cluster_configuration[$k] ) ||
                 $cluster_configuration[$k]['active'] == false
                ) {
                $msg->active = "False";
            }
        }

        ## do all required keys exist for this cluster?
        foreach ( array_key_exists( "clusters", $v )
                  ? $reqkey_metascheduler
                  : $reqkey
                  as $key ) {
            if ( !array_key_exists( $key, $v ) ) {
                $msg->issues .= "missing '$key' ";
            }
        }
        if ( !$onlyactive ||
             $msg->active == 'True' ) {
            echo sprintf(
                $fmt
                ,$msg->cluster
                ,$msg->active
                ,$msg->airavata
                ,$msg->pmg
                ,$msg->pmgonly
                ,$msg->issues
                );
        }
    }
}

$fmt  = " %-18s | %-8s | %-8s | %-8s | %-8s | %s\n";
$flen = 100;
$header =
    sprintf(
        $fmt
        ,"cluster"
        ,"active"
        ,"airavata"
        ,"pmg"
        ,"pmgonly"
        ,"issues"
    );

## header

function separator() {
    global $flen;
    echoline( '-', $flen );
}

echoline( '=', $flen );
echo $header;

## global config

echoline( '=', $flen );
echo "global config : $global_config_file\n";
echoline( '-', $flen );
check_global_config();
if ( strlen( $errors ) ) {
    echo $errors;
    $errors = '';
}

## cluster status config

echoline( '=', $flen );
echo "cluster status config : status_script of each global_config.php entry\n";
echoline( '-', $flen );
check_cluster_status();
if ( strlen( $errors ) ) {
    echo $errors;
    $errors = '';
}

echoline( '=', $flen );

$existing_dbs = existing_dbs();

if ( !count( $use_dbs ) ) {
    $use_dbs = $existing_dbs;
} else {
    $db_diff = array_diff( $use_dbs, $existing_dbs );
    if ( count( $db_diff ) ) {
        error_exit( "specified --db not found in database : " . implode( ' ', $db_diff ) );
    }
}

## Each database's docroot comes from the instance inventory, not from its name.
$inventory = lims_instance_inventory( $wwwpath, exec( 'ls -d ~us3' ), $use_config_file );
foreach ( $inventory[ 'notes' ] as $note ) {
    echo "note: $note\n";
}
foreach ( $inventory[ 'errors' ] as $error ) {
    echo "instance inventory: $error\n";
}
$instance_dir = [];
foreach ( $inventory[ 'configs' ] as $label => $cfg ) {
    $instance_dir[ $cfg[ 'dbname' ] ] = $inventory[ 'dirs' ][ $label ];
}

foreach ( $use_dbs as $use_db ) {
    echoline( '-', $flen );
    echo "dbinst: $use_db\n";
    if ( !isset( $instance_dir[ $use_db ] ) ) {
        echo "no readable instance config under /srv/www/htdocs/uslims3 names $use_db; not checked\n";
        continue;
    }
    check_db_config( $use_db, $instance_dir[ $use_db ] );
    if ( strlen( $errors ) ) {
        echo $errors;
        $errors = '';
    }
}

echoline( '=', $flen );
