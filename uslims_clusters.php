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

--compare             : compare global_config.php with global_config.php.template: each cluster entry
                        (keys and values), the entries only one of them has, and whether submission
                        accepts each active entry; then the settings (its other variables) that differ
                        or only one of them sets, by name
--cluster name[,name...]
                      : with --compare, compare only these cluster entries (repeatable), each value in
                        full, the template's for a key this host lacks
--setting name[,name...]
                      : with --compare, compare only these settings (\$name), each value in full
--slurm-memory        : report the job memory limits of this host's Slurm, a recommended RealMemory
                        and DefMemPerCPU (memory - MariaDB - headroom, per CPU), and what the jobs
                        of each active entry request and get under them
--wwwpath dir         : the web document root (default /srv/www/htdocs)

--add name --from entry
                      : add cluster entry 'name' to global_config.php, a copy of its entry 'entry'
                        (its text: same keys, values and layout), placed after it
--add name --from-template entry
                      : the same, copied from global_config.php.template's entry 'entry'
--edit name[,name...] : with --set or --set-from-template, change or add keys in global_config.php's
                        existing entries (repeatable). A key an entry has is changed where it stands; a
                        new one goes on a line of its own, its ',' leading or trailing as the entry's are
--set key=value       : with --add or --edit, set key in the entry (repeatable). The value is read as
                        JSON when it is JSON (true, 1900, "a\\nb", ["#SBATCH --mem=4G"]), else as text
--set-from-template key[,key...]
                      : with --edit, set each key to the value global_config.php.template's entry of
                        the same name has (repeatable):
                          --edit us3iab-node0 --set-from-template env_script_lines
                          --edit anvil,anvil-bigmem,expanse --set-from-template status_script
--edit name[,name...] --from-template entry
                      : with --set-from-template, take the keys from the template's entry 'entry'
--set-from-template name[,name...]
                      : without --edit, set each setting \$name to the template's value: where
                        global_config.php sets it, or, when it doesn't, on a line of its own before
                        \$cluster_details:
                          --set-from-template global_cluster_abandon_hours,global_sbatch_timeout_seconds
--activate name[,name...]
                      : set 'active' => true in global_config.php's entries (repeatable)
--deactivate name[,name...]
                      : set 'active' => false in them
--in-lists            : also add or turn on (--deactivate: turn off) the entries in the instances'
                        cluster_config.php lists, uslims3_newlims's among them
                        After --add, --edit or --activate --apply leaves an entry it changed active,
                        gridctl's cluster_status.php runs as us3, once, so they get status rows at once;
                        after --edit, only when a changed key is one it reads (queue, login, ...), as
                        others (maxproc, prediction_cluster_name, ...) can't change a status row
--skip-cluster-status : don't run cluster_status.php after --apply; the command to run it is printed. It
                        takes no cluster name and asks every active cluster, so it is slow with remote
                        ones. Until it runs (from cron, every 12 minutes on a host the roles built), a
                        cluster with no status row shows as down
--slurm-memory-on     : turn this host's Slurm memory limits on, as us3lims-roles' upgrade-lims-slurm
                        does: ProctrackType=proctrack/cgroup, TaskPlugin with task/cgroup,
                        SelectTypeParameters with _Memory, DefMemPerCPU and the node's RealMemory in
                        slurm.conf; ConstrainRAMSpace, ConstrainSwapSpace and AllowedSwapSpace=0 in
                        cgroup.conf. The values are --slurm-memory's recommendation unless given:
--real-memory MB      : the node's RealMemory, with --slurm-memory-on
--def-mem-per-cpu MB  : DefMemPerCPU, with --slurm-memory-on
--slurm-memory-off    : turn them off: SelectTypeParameters without _Memory, DefMemPerCPU commented
                        out, ConstrainRAMSpace and ConstrainSwapSpace no. RealMemory and the cgroup
                        plugins stay, so a job that asks for memory is still accepted, up to
                        RealMemory, with nothing holding it there
--apply               : make the changes; without it, they are only shown, as a diff

--add, --edit, --activate, --deactivate and --set-from-template change global_config.php in place (and
--in-lists the instance lists), show the change as a diff without --apply, check that the result parses
and reads as intended (a later line that sets the entry is named rather than overridden), copy each
file into ~us3/lims/etc/uslims_clusters-backup-<time>-pid<pid>/ before writing it, read it back after,
and log what they did there. Several entries (--edit a,b) are one change: one diff, one backup
directory, one write of each file. If any entry can't be changed, or a file doesn't read back as
intended, nothing is changed: a file already written is put back. They are not part of
uslims_upgrade.php.

--slurm-memory-on and --slurm-memory-off change a Slurm of one node whose controller runs here (one
of several nodes needs us3lims-roles' upgrade-slurm-playbook.yml, which changes every node alike).
With --apply, run as root, with no job queued or running, they back up slurm.conf and cgroup.conf,
restart slurmctld and slurmd, check that Slurm reads the limits as asked, and run a one-task probe
job; if anything of that fails, both files are put back and Slurm restarted with them.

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
$edit_action = '';     ## add, edit, activate or deactivate
$edit_names = [];      ## --add: the new entry; --edit, --activate, --deactivate: the entries (a,b)
$edit_from  = null;
$edit_from_template = false;
$edit_set   = [];
$edit_set_template = [];   ## --set-from-template keys
$compare_only = [];        ## --cluster: the entries --compare reports
$compare_settings = [];    ## --setting: the settings --compare reports
$in_lists   = false;
$skip_status = false;      ## --skip-cluster-status
$apply      = false;
$slurm_switch = '';    ## on or off
$real_memory = 0;
$def_mem_per_cpu = 0;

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
        case "--add":
        case "--edit":
        case "--activate":
        case "--deactivate": {
            $action = substr( array_shift( $u_argv ), 2 );
            if ( $edit_action !== '' && ( $edit_action !== $action || $action === 'add' ) ) {
                error_exit( "\nOnly one of --add, --edit, --activate and --deactivate at a time\n\n$notes" );
            }
            $edit_action = $action;
            $arg = (string) array_shift( $u_argv );
            if ( $arg === '' ) {
                error_exit( "\nOption --$action requires a cluster name\n\n$notes" );
            }
            if ( $action === 'add' ) {
                if ( strpos( $arg, ',' ) !== false ) {
                    error_exit( "\n--add takes one new entry's name; add each with its own --add\n\n$notes" );
                }
                $edit_names = [ $arg ];
                break;
            }
            ## --edit, --activate and --deactivate take name,name,... (repeatable): one run, one change.
            $names = array_map( 'trim', explode( ',', $arg ) );
            if ( in_array( '', $names, true ) ) {
                error_exit( "\nOption --$action requires a cluster name or name,name,... ('$arg' has an empty name)\n\n$notes" );
            }
            $edit_names = array_values( array_unique( array_merge( $edit_names, $names ) ) );
            break;
        }
        case "--from":
        case "--from-template": {
            if ( $edit_from !== null ) {
                error_exit( "\nOnly one of --from and --from-template\n\n$notes" );
            }
            $edit_from_template = array_shift( $u_argv ) === '--from-template';
            $edit_from = (string) array_shift( $u_argv );
            break;
        }
        case "--set": {
            array_shift( $u_argv );
            $pair = cluster_set_option( (string) array_shift( $u_argv ) );
            if ( $pair === null ) {
                error_exit( "\nOption --set requires key=value\n\n$notes" );
            }
            $edit_set[ $pair[ 0 ] ] = $pair[ 1 ];
            break;
        }
        case "--set-from-template": {
            array_shift( $u_argv );
            $keys = name_list_option( (string) array_shift( $u_argv ), '/^[A-Za-z_][A-Za-z0-9_]*$/' );
            if ( $keys === null ) {
                error_exit( "\nOption --set-from-template requires a key or key,key,...\n\n$notes" );
            }
            $edit_set_template = array_values( array_unique( array_merge( $edit_set_template, $keys ) ) );
            break;
        }
        case "--cluster": {
            array_shift( $u_argv );
            $names = name_list_option( (string) array_shift( $u_argv ), '/^[A-Za-z0-9._-]+$/' );
            if ( $names === null ) {
                error_exit( "\nOption --cluster requires a cluster name or name,name,...\n\n$notes" );
            }
            $compare_only = array_values( array_unique( array_merge( $compare_only, $names ) ) );
            break;
        }
        case "--setting": {
            array_shift( $u_argv );
            $names = name_list_option( (string) array_shift( $u_argv ), '/^[A-Za-z_][A-Za-z0-9_]*$/' );
            if ( $names === null ) {
                error_exit( "\nOption --setting requires a setting name or name,name,...\n\n$notes" );
            }
            $compare_settings = array_values( array_unique( array_merge( $compare_settings, $names ) ) );
            break;
        }
        case "--slurm-memory-on":
        case "--slurm-memory-off": {
            if ( $slurm_switch !== '' ) {
                error_exit( "\nOnly one of --slurm-memory-on and --slurm-memory-off\n\n$notes" );
            }
            $slurm_switch = substr( array_shift( $u_argv ), strlen( '--slurm-memory-' ) );
            break;
        }
        case "--real-memory":
        case "--def-mem-per-cpu": {
            $opt = array_shift( $u_argv );
            $mb  = (string) array_shift( $u_argv );
            if ( !ctype_digit( $mb ) || (int) $mb <= 0 ) {
                error_exit( "\nOption $opt requires a number of MB\n\n$notes" );
            }
            if ( $opt === '--real-memory' ) {
                $real_memory = (int) $mb;
            } else {
                $def_mem_per_cpu = (int) $mb;
            }
            break;
        }
        case "--in-lists": {
            array_shift( $u_argv );
            $in_lists = true;
            break;
        }
        case "--skip-cluster-status": {
            array_shift( $u_argv );
            $skip_status = true;
            break;
        }
        case "--apply": {
            array_shift( $u_argv );
            $apply = true;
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

if ( ( $compare_only || $compare_settings ) && !$compare ) {
    error_exit( "\n--cluster and --setting go with --compare only\n\n$notes" );
}

## --slurm-memory-on, --slurm-memory-off: on their own.
if ( $slurm_switch !== '' ) {
    if ( $edit_action !== '' || $compare || $slurm_memory || $listing || $edit_from !== null || $edit_set
         || $edit_set_template || $in_lists || $skip_status ) {
        error_exit( "\n--slurm-memory-$slurm_switch goes with --real-memory, --def-mem-per-cpu (on only) and --apply only\n\n$notes" );
    }
    if ( $slurm_switch === 'off' && ( $real_memory || $def_mem_per_cpu ) ) {
        error_exit( "\n--real-memory and --def-mem-per-cpu go with --slurm-memory-on only\n\n$notes" );
    }
    run_slurm_memory_switch( $slurm_switch === 'on', $real_memory, $def_mem_per_cpu, $apply, $us3lims, $argv );
}
if ( $real_memory || $def_mem_per_cpu ) {
    error_exit( "\n--real-memory and --def-mem-per-cpu go with --slurm-memory-on only\n\n$notes" );
}

## --set-from-template without --edit: global_config.php's settings, the variables outside $cluster_details.
if ( $edit_set_template && $edit_action === '' ) {
    if ( $compare || $slurm_memory || $listing || $edit_from !== null || $edit_set || $in_lists || $skip_status ) {
        error_exit( "\n--set-from-template without --edit copies settings, and goes with --apply only\n\n$notes" );
    }
    run_cluster_edit( $wwwpath, $us3lims, 'settings', [], '', false, [], $edit_set_template, false, false, $apply, $argv );
}

## --add, --edit, --activate, --deactivate: on their own, with what they need.
if ( $edit_action !== '' ) {
    if ( $compare || $slurm_memory || $listing ) {
        error_exit( "\n--$edit_action can't be combined with --compare, --slurm-memory, --list, --only-active or --db\n\n$notes" );
    }
    if ( $edit_set_template && $edit_action !== 'edit' ) {
        error_exit( "\n--set-from-template goes with --edit (an entry's keys), or on its own (settings)\n\n$notes" );
    }
    if ( $edit_action === 'add' && ( $edit_from === null || $edit_from === '' ) ) {
        error_exit( "\n--add requires --from or --from-template\n\n$notes" );
    }
    if ( $edit_action === 'edit' && $edit_from !== null && !( $edit_from_template && $edit_set_template ) ) {
        error_exit( "\n--edit takes --from-template only with --set-from-template (the template entry its keys"
                    . " come from), and --from not at all\n\n$notes" );
    }
    if ( !in_array( $edit_action, [ 'add', 'edit' ], true ) && $edit_from !== null ) {
        error_exit( "\n--from and --from-template go with --add only\n\n$notes" );
    }
    if ( $edit_action === 'edit' && $edit_from === '' ) {
        error_exit( "\nOption --from-template requires a template entry name\n\n$notes" );
    }
    if ( $edit_set && !in_array( $edit_action, [ 'add', 'edit' ], true ) ) {
        error_exit( "\n--set goes with --add or --edit only\n\n$notes" );
    }
    if ( $edit_action === 'edit' && !$edit_set && !$edit_set_template ) {
        error_exit( "\n--edit requires at least one --set key=value or --set-from-template key\n\n$notes" );
    }
    $both = array_intersect( array_keys( $edit_set ), $edit_set_template );
    if ( $both ) {
        error_exit( "\n" . implode( ', ', $both ) . ": given by both --set and --set-from-template; pick one\n\n$notes" );
    }
    if ( $edit_action === 'edit' && $in_lists ) {
        error_exit( "\n--in-lists goes with --add, --activate and --deactivate: the lists hold only whether a cluster is on\n\n$notes" );
    }
    run_cluster_edit( $wwwpath, $us3lims, $edit_action, $edit_names, (string) $edit_from, $edit_from_template,
                      $edit_set, $edit_set_template, $in_lists, $skip_status, $apply, $argv );
}
if ( $skip_status ) {
    error_exit( "\n--skip-cluster-status goes with --add, --edit, --activate and --deactivate only\n\n$notes" );
}
if ( $edit_from !== null || $edit_set || $edit_set_template || $in_lists || $apply ) {
    error_exit( "\n--from, --from-template, --set, --set-from-template, --in-lists and --apply go with --add, --edit,"
                . " --activate, --deactivate, --slurm-memory-on or --slurm-memory-off\n\n$notes" );
}

## --compare and --slurm-memory only read global_config.php, its template and Slurm, so they need no
## db_config file; the instance listing runs only with --list, --only-active or --db (ultrascan-tickets#1411).
if ( $compare ) {
    report_compare( $wwwpath, $compare_only, $compare_settings );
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

## The settings $file sets: each top-level "$name = ...;" of its own text but $cluster_details, by name
## in the order the file sets them, with the value it reads as. Null with $why.
function read_settings( $file, &$why = null ) {
    $text = is_file( $file ) ? @file_get_contents( $file ) : false;
    if ( $text === false ) {
        $why = "$file could not be read";
        return null;
    }
    $vars = config_vars( $file, $read_why );
    if ( $vars === null ) {
        $why = "$file could not be read: $read_why";
        return null;
    }
    $settings = [];
    foreach ( php_top_level_assignments( token_get_all( $text ) ) as $var => $at ) {
        if ( $var !== 'cluster_details' && array_key_exists( $var, $vars ) ) {
            $settings[ $var ] = $vars[ $var ];
        }
    }
    $why = '';
    return $settings;
}

## The names in a "name[,name...]" option value, each matching $pattern, or null when one doesn't. Pure.
function name_list_option( $arg, $pattern ) {
    $names = array_map( 'trim', explode( ',', (string) $arg ) );
    foreach ( $names as $name ) {
        if ( !preg_match( $pattern, $name ) ) {
            return null;
        }
    }
    return array_values( array_unique( $names ) );
}

## Whether a value still carries one of the template's placeholders (a TODO). Pure.
function template_placeholder( $value ) {
    if ( is_array( $value ) ) {
        return count( array_filter( $value, 'template_placeholder' ) ) > 0;
    }
    return is_string( $value ) && preg_match( '/\bTODO\b/', $value ) === 1;
}

## The index of the ';' that ends the statement whose '=' is at $eq, or null. Pure.
function php_statement_end( array $tokens, $eq ) {
    $depth = 0;
    for ( $i = $eq + 1, $count = count( $tokens ); $i < $count; $i++ ) {
        $t = php_token_text( $tokens[ $i ] );
        if ( in_array( $t, [ '[', '(', '{', '${' ], true ) ) {
            $depth++;
        } elseif ( in_array( $t, [ ']', ')', '}' ], true ) ) {
            $depth--;
        } elseif ( $depth === 0 && $t === ';' ) {
            return $i;
        } elseif ( $depth === 0 && is_array( $tokens[ $i ] ) && $tokens[ $i ][ 0 ] === T_CLOSE_TAG ) {
            return null;
        }
    }
    return null;
}

## Each variable's last top-level "$name = ...;" (not in a block, a function or brackets, and not
## "$name[...] = "): name => [ 'var' => its token, 'eq' => its '=', 'end' => its ';' ], in the order the
## names are first set. Pure.
function php_top_level_assignments( array $tokens ) {
    $found = [];
    $depth = 0;
    for ( $i = 0, $count = count( $tokens ); $i < $count; $i++ ) {
        $t = php_token_text( $tokens[ $i ] );
        if ( in_array( $t, [ '[', '(', '{', '${' ], true ) ) {
            $depth++;
            continue;
        }
        if ( in_array( $t, [ ']', ')', '}' ], true ) ) {
            $depth--;
            continue;
        }
        if ( $depth !== 0 || !is_array( $tokens[ $i ] ) || $tokens[ $i ][ 0 ] !== T_VARIABLE ) {
            continue;
        }
        $eq = php_token_skip( $tokens, $i );
        if ( $eq >= $count || php_token_text( $tokens[ $eq ] ) !== '=' ) {
            continue;
        }
        $end = php_statement_end( $tokens, $eq );
        if ( $end === null ) {
            continue;
        }
        $found[ substr( $t, 1 ) ] = [ 'var' => $i, 'eq' => $eq, 'end' => $end ];
        $i = $end;
    }
    return $found;
}

## $text with setting $var set to $value: its last top-level "$var = ...;" changed where it stands, or,
## when the file sets none, "$var = value;" added on a line of its own before "$cluster_details =" (at
## the end when there is none). Null with $why. Pure.
function setting_set_text( $text, $var, $value, &$why = null ) {
    $tokens = token_get_all( $text );
    $set    = php_top_level_assignments( $tokens );
    $why    = '';
    if ( isset( $set[ $var ] ) ) {
        return php_tokens_edited( $tokens, [ [ $set[ $var ][ 'eq' ] + 1, $set[ $var ][ 'end' ] - 1, ' ' . php_value_text( $value ) ] ] );
    }
    $line = "\$$var = " . php_value_text( $value ) . ';';
    if ( isset( $set[ 'cluster_details' ] ) ) {
        $at = $set[ 'cluster_details' ][ 'var' ];
        return php_tokens_edited( $tokens, [ [ $at, $at - 1, "$line\n\n" . php_token_line_indent( $tokens, $at ) ] ] );
    }
    $last = php_token_skip( $tokens, count( $tokens ), -1 );
    if ( $last >= 0 && is_array( $tokens[ $last ] ) && $tokens[ $last ][ 0 ] === T_CLOSE_TAG ) {
        return php_tokens_edited( $tokens, [ [ $last, $last - 1, "$line\n" ] ] );
    }
    if ( !$tokens || !is_array( $tokens[ 0 ] ) || $tokens[ 0 ][ 0 ] !== T_OPEN_TAG ) {
        $why = "it is not PHP code";
        return null;
    }
    return rtrim( $text ) . "\n\n$line\n";
}

## --compare: this host's global_config.php against global_config.php.template: its cluster entries,
## then its settings (the top-level variables other than $cluster_details). --cluster names the entries
## and --setting the settings to compare, each value then in full; with neither, every entry is compared
## and the settings are listed by name.
function report_compare( $wwwpath, array $only = [], array $only_settings = [] ) {
    global $self;
    ## The commands it names act on this same document root.
    $cmd = 'php ' . shell_word( $self ) . ' --wwwpath ' . shell_word( $wwwpath );
    $host_file = "$wwwpath/common/global_config.php";
    $tpl_file  = "$wwwpath/common/global_config.php.template";
    $all  = !$only && !$only_settings;
    $full = !$all;
    headerline( "global_config.php compared with global_config.php.template" );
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

    if ( $all || $only ) {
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
        foreach ( $only as $name ) {
            if ( !array_key_exists( $name, $host ) ) {
                echo "\n$name\n   " . ( array_key_exists( $name, $template )
                    ? "only the template has it: $cmd --add " . shell_word( $name )
                      . " --from-template " . shell_word( $name ) . " adds it"
                    : "neither this host nor the template has it" ) . "\n";
            }
        }
        foreach ( $host as $name => $entry ) {
            if ( $only && !in_array( (string) $name, $only, true ) ) {
                continue;
            }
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
                    if ( $full ) {
                        echo "   $key\n      this host  " . cluster_value_text( $mine, PHP_INT_MAX )
                           . "\n      template   " . cluster_value_text( $theirs, PHP_INT_MAX ) . "\n";
                    } else {
                        printf( "   %-20s this host %-40s template %s\n", $key, cluster_value_text( $mine, 40 ), cluster_value_text( $theirs ) );
                    }
                }
                if ( $d[ 'host_keys' ] ) {
                    echo "   keys only this host has: " . implode( ', ', $d[ 'host_keys' ] ) . "\n";
                }
                if ( $d[ 'template_keys' ] && $full ) {
                    foreach ( $d[ 'template_keys' ] as $key ) {
                        echo "   $key\n      this host  (none)\n      template   "
                           . cluster_value_text( $template[ $name ][ $key ], PHP_INT_MAX ) . "\n";
                    }
                } elseif ( $d[ 'template_keys' ] ) {
                    echo "   keys only the template has: " . implode( ', ', $d[ 'template_keys' ] ) . "\n";
                }
                if ( !$d[ 'differ' ] && !$d[ 'host_keys' ] && !$d[ 'template_keys' ] ) {
                    echo "   the same as the template\n";
                } elseif ( $full && ( $d[ 'differ' ] || $d[ 'template_keys' ] ) ) {
                    echo "   to copy keys from the template: $cmd --edit " . shell_word( $name ) . " --set-from-template key[,key...]"
                       . " (a diff; add --apply to make it)\n";
                }
            }
            if ( $active && !$pool && $rules_430 ) {
                $error = $can_check_directives ? jobsubmit::site_directive_error( $name, $entry ) : '';
                foreach ( cluster_entry_problems( $entry, $error ) as $problem ) {
                    echo "   problem: $problem\n";
                }
            }
        }
        if ( $all && $diff[ 'template_only' ] ) {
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

    if ( $all || $only_settings ) {
        $mine   = read_settings( $host_file, $why );
        $theirs = $mine === null ? null : read_settings( $tpl_file, $why );
        echo "\nSettings (global_config.php's variables other than \$cluster_details)\n";
        if ( $theirs === null ) {
            echo "   cannot compare: $why\n";
            return;
        }
        if ( $all ) {
            $differ = array_keys( array_filter( array_intersect_key( $mine, $theirs ), function ( $value, $var ) use ( $theirs ) {
                return config_canonical( $value ) !== config_canonical( $theirs[ $var ] );
            }, ARRAY_FILTER_USE_BOTH ) );
            $lists = [ 'that differ from the template' => $differ,
                       'only the template has'         => array_keys( array_diff_key( $theirs, $mine ) ),
                       'only this host has'            => array_keys( array_diff_key( $mine, $theirs ) ) ];
            foreach ( $lists as $what => $vars ) {
                if ( $vars ) {
                    echo "   settings $what: \$" . implode( ', $', $vars ) . "\n";
                }
            }
            if ( !$lists[ 'that differ from the template' ] && !$lists[ 'only the template has' ] ) {
                echo "   every setting the template has is set here to its value\n";
            } else {
                echo "   --compare --setting name[,name...] shows their values; $cmd --set-from-template"
                   . " name[,name...] copies the template's (a diff; add --apply to make it)\n";
            }
            return;
        }
        foreach ( $only_settings as $var ) {
            echo "   \$$var\n";
            if ( !array_key_exists( $var, $mine ) && !array_key_exists( $var, $theirs ) ) {
                echo "      neither this host nor the template sets it\n";
            } elseif ( array_key_exists( $var, $mine ) && array_key_exists( $var, $theirs )
                       && config_canonical( $mine[ $var ] ) === config_canonical( $theirs[ $var ] ) ) {
                echo "      the same as the template: " . cluster_value_text( $mine[ $var ], PHP_INT_MAX ) . "\n";
            } else {
                echo "      this host  " . ( array_key_exists( $var, $mine ) ? cluster_value_text( $mine[ $var ], PHP_INT_MAX ) : '(not set)' )
                   . "\n      template   " . ( array_key_exists( $var, $theirs ) ? cluster_value_text( $theirs[ $var ], PHP_INT_MAX ) : '(not set)' ) . "\n";
            }
        }
    }
}

## "name value" lines of "mariadbd --verbose --help" (or mysqld's): the server's settings after its
## config files, read without starting it. Values stay text. Pure.
function mariadb_help_values( $text ) {
    $values = [];
    foreach ( preg_split( '/\r?\n/', (string) $text ) as $line ) {
        if ( preg_match( '/^([a-z][a-z0-9-]*)\s+(\S+)$/', $line, $m ) ) {
            $values[ $m[ 1 ] ] = $m[ 2 ];
        }
    }
    return $values;
}

## What this host's Slurm can give its jobs, leaving room for MariaDB and for the rest of the host:
## RealMemory = memory - MariaDB - headroom, and DefMemPerCPU = RealMemory / CPUs, all in MB.
## MariaDB's share is its global buffers (innodb_buffer_pool_size, key_buffer_size,
## aria_pagecache_buffer_size, query_cache_size, innodb_log_buffer_size) plus 1 GB for its
## connections, or what it holds now ($mariadb_rss_mb) when that is more; no buffers and no process: 0.
## The headroom, for the OS, Apache and PHP, the LIMS services and logins, is the larger of 4 GB and
## 10 % of the memory. Returns [ 'real', 'per_cpu', 'mariadb', 'buffers', 'headroom' ]. Pure.
function recommended_slurm_memory( $memory_mb, $cpus, array $mariadb, $mariadb_rss_mb ) {
    $bytes = 0;
    foreach ( [ 'innodb-buffer-pool-size', 'key-buffer-size', 'aria-pagecache-buffer-size', 'query-cache-size',
                'innodb-log-buffer-size' ] as $key ) {
        $bytes += (int) ( $mariadb[ $key ] ?? 0 );
    }
    $buffers  = (int) floor( $bytes / 1048576 );
    $share    = $buffers > 0 ? max( $buffers + 1024, (int) $mariadb_rss_mb ) : (int) $mariadb_rss_mb;
    $headroom = max( 4096, (int) ceil( $memory_mb * 0.10 ) );
    $real     = max( 0, (int) $memory_mb - $share - $headroom );
    return [ 'real' => $real, 'per_cpu' => $cpus > 0 ? intdiv( $real, (int) $cpus ) : 0, 'mariadb' => $share,
             'buffers' => $buffers, 'headroom' => $headroom ];
}

## This host's memory and CPUs (slurmd -C, else /proc/meminfo and nproc), MariaDB's settings
## ("mariadbd --verbose --help", or mysqld's, read without connecting) and what it holds now (MB):
## [ 'memory', 'cpus', 'source', 'help', 'rss' ].
function host_memory_facts() {
    list( $c_out, , $c_rc ) = capture( 'slurmd -C' );
    $node   = $c_rc === 0 ? ( slurm_records( $c_out )[ 0 ] ?? [] ) : [];
    $memory = (int) ( $node[ 'RealMemory' ] ?? 0 );
    $cpus   = (int) ( $node[ 'CPUs' ] ?? 0 );
    $source = 'slurmd -C';
    if ( $memory <= 1 || $cpus <= 0 ) {
        $memory = preg_match( '/^MemTotal:\s+(\d+)\s+kB/m', (string) @file_get_contents( '/proc/meminfo' ), $m ) ? intdiv( (int) $m[ 1 ], 1024 ) : 0;
        $cpus   = (int) trim( (string) capture( 'nproc' )[ 0 ] );
        $source = '/proc/meminfo and nproc';
    }
    $help = '';
    foreach ( [ 'mariadbd', 'mysqld', '/usr/libexec/mariadbd', '/usr/libexec/mysqld', '/usr/sbin/mariadbd', '/usr/sbin/mysqld' ] as $bin ) {
        list( $h_out, , $h_rc ) = capture( escapeshellarg( $bin ) . ' --verbose --help' );
        if ( $h_rc === 0 && strpos( $h_out, 'innodb-buffer-pool-size' ) !== false ) {
            $help = $h_out;
            break;
        }
    }
    list( $ps ) = capture( 'ps -C mariadbd,mysqld -o rss=' );
    $rss = intdiv( array_sum( array_map( 'intval', preg_split( '/\s+/', trim( $ps ) ) ) ), 1024 );
    return [ 'memory' => $memory, 'cpus' => $cpus, 'source' => $source, 'help' => $help, 'rss' => $rss ];
}

## The recommendation for this host, printed under --slurm-memory.
function report_recommended_slurm_memory() {
    $f = host_memory_facts();
    if ( $f[ 'memory' ] <= 0 || $f[ 'cpus' ] <= 0 ) {
        echo "\nrecommended: cannot tell this host's memory and CPUs\n";
        return;
    }
    $r = recommended_slurm_memory( $f[ 'memory' ], $f[ 'cpus' ], mariadb_help_values( $f[ 'help' ] ), $f[ 'rss' ] );
    echo "\nrecommended for this host: RealMemory {$r['real']} MB, DefMemPerCPU {$r['per_cpu']} MB\n"
       . "   = memory {$f['memory']} MB ({$f['source']})\n"
       . "   - MariaDB {$r['mariadb']} MB (" . ( $f[ 'help' ] === ''
            ? "its settings could not be read; it holds {$f['rss']} MB now"
            : "its buffers {$r['buffers']} MB + 1024 MB for connections; it holds {$f['rss']} MB now" ) . ")\n"
       . "   - headroom {$r['headroom']} MB (the larger of 4096 MB and 10 %: the OS, Apache and PHP, the LIMS services, logins)\n"
       . "   / {$f['cpus']} CPUs for DefMemPerCPU\n";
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
        report_recommended_slurm_memory();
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

### --add, --activate, --deactivate (ultrascan-tickets#1411)
##
## They change the array literal itself ($cluster_details in global_config.php, $cluster_configuration
## in the instance lists), so the file stays one a person reads and edits: a new entry is the source
## entry's own text, renamed, with --set's keys changed or added. Every result is linted and read back
## in a separate process before it is written, and must define exactly what was intended.

## The text of a token. Pure.
function php_token_text( $token ) {
    return is_array( $token ) ? $token[ 1 ] : $token;
}

## Whether a token is whitespace or a comment. Pure.
function php_token_blank( $token ) {
    return is_array( $token ) && in_array( $token[ 0 ], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true );
}

## The index of the next non-blank token after $i ($step -1: before it). Pure.
function php_token_skip( array $tokens, $i, $step = 1 ) {
    $count = count( $tokens );
    for ( $i += $step; $i >= 0 && $i < $count && php_token_blank( $tokens[ $i ] ); $i += $step );
    return $i;
}

## The index of the bracket that closes the '[' or '(' at $open, or null. Pure.
function php_token_closing( array $tokens, $open ) {
    $depth = 0;
    for ( $i = $open, $count = count( $tokens ); $i < $count; $i++ ) {
        $t = php_token_text( $tokens[ $i ] );
        if ( $t === '[' || $t === '(' ) {
            $depth++;
        } elseif ( ( $t === ']' || $t === ')' ) && --$depth === 0 ) {
            return $i;
        }
    }
    return null;
}

## The opening bracket of the last top-level "$var = [ ... ]" (or "= array( ... )"), or null. Pure.
function php_assigned_array( array $tokens, $var ) {
    $found = null;
    $depth = 0;
    for ( $i = 0, $count = count( $tokens ); $i < $count; $i++ ) {
        $t = php_token_text( $tokens[ $i ] );
        if ( $t === '[' || $t === '(' || $t === '{' ) {
            $depth++;
            continue;
        }
        if ( $t === ']' || $t === ')' || $t === '}' ) {
            $depth--;
            continue;
        }
        if ( $depth !== 0 || !is_array( $tokens[ $i ] ) || $tokens[ $i ][ 0 ] !== T_VARIABLE || $t !== "\$$var" ) {
            continue;
        }
        $eq = php_token_skip( $tokens, $i );
        if ( $eq >= $count || php_token_text( $tokens[ $eq ] ) !== '=' ) {
            continue;
        }
        $open = php_token_skip( $tokens, $eq );
        if ( $open < $count && strtolower( php_token_text( $tokens[ $open ] ) ) === 'array' ) {
            $open = php_token_skip( $tokens, $open );
        }
        if ( $open < $count && in_array( php_token_text( $tokens[ $open ] ), [ '[', '(' ], true ) ) {
            $found = $open;
        }
    }
    return $found;
}

## The value of a quoted PHP string literal with no variables in it ('...' or "..."). Pure.
function php_string_value( $literal ) {
    $body = substr( $literal, 1, -1 );
    return $literal[ 0 ] === "'" ? strtr( $body, [ '\\\\' => '\\', "\\'" => "'" ] ) : stripcslashes( $body );
}

## The entries with a quoted key of the array literal opened at $open:
## [ 'close' => index, 'entries' => [ key => [ 'key' => index, 'value' => index, 'end' => index, 'comma' => index ] ] ],
## 'value' and 'end' being the first and last token of the value, 'comma' the ',' after it (null when
## none follows); or null. Pure.
function php_array_entries( array $tokens, $open ) {
    $close = php_token_closing( $tokens, $open );
    if ( $close === null ) {
        return null;
    }
    $entries = [];
    $depth   = 0;
    for ( $i = $open + 1; $i < $close; $i++ ) {
        $t = php_token_text( $tokens[ $i ] );
        if ( $t === '[' || $t === '(' ) {
            $depth++;
            continue;
        }
        if ( $t === ']' || $t === ')' ) {
            $depth--;
            continue;
        }
        if ( $depth !== 0 || !is_array( $tokens[ $i ] ) || $tokens[ $i ][ 0 ] !== T_CONSTANT_ENCAPSED_STRING ) {
            continue;
        }
        $arrow = php_token_skip( $tokens, $i );
        if ( $arrow >= $close || !is_array( $tokens[ $arrow ] ) || $tokens[ $arrow ][ 0 ] !== T_DOUBLE_ARROW ) {
            continue;
        }
        $value = php_token_skip( $tokens, $arrow );
        $end   = $value;
        $inner = 0;
        for ( $k = $value; $k < $close; $k++ ) {
            $u = php_token_text( $tokens[ $k ] );
            if ( $u === '[' || $u === '(' ) {
                $inner++;
            } elseif ( $u === ']' || $u === ')' ) {
                $inner--;
            } elseif ( $u === ',' && $inner === 0 ) {
                break;
            }
            if ( !php_token_blank( $tokens[ $k ] ) ) {
                $end = $k;
            }
        }
        $entries[ php_string_value( $tokens[ $i ][ 1 ] ) ] = [ 'key' => $i, 'value' => $value, 'end' => $end,
                                                               'comma' => $k < $close ? $k : null ];
        $i = $k - 1;
    }
    return [ 'close' => $close, 'entries' => $entries ];
}

## The text of tokens $from..$to. Pure.
function php_tokens_text( array $tokens, $from, $to ) {
    $text = '';
    for ( $i = $from; $i <= $to; $i++ ) {
        $text .= php_token_text( $tokens[ $i ] );
    }
    return $text;
}

## $tokens as text again, each [ from, to, text ] edit replacing tokens from..to by text; to = from - 1
## inserts the text before token from. Edits must not overlap. Pure.
function php_tokens_edited( array $tokens, array $edits ) {
    $at = [];
    foreach ( $edits as $edit ) {
        $at[ $edit[ 0 ] ][] = $edit;
    }
    $out  = '';
    $skip = -1;
    for ( $i = 0, $count = count( $tokens ); $i <= $count; $i++ ) {
        foreach ( $at[ $i ] ?? [] as $edit ) {
            $out .= $edit[ 2 ];
            $skip = max( $skip, $edit[ 1 ] );
        }
        if ( $i < $count && $i > $skip ) {
            $out .= php_token_text( $tokens[ $i ] );
        }
    }
    return $out;
}

## The spaces and tabs that start the line token $i is on, a leading ',' not counted. Pure.
function php_token_line_indent( array $tokens, $i ) {
    $text = '';
    for ( $k = $i - 1; $k >= 0; $k-- ) {
        $t  = php_token_text( $tokens[ $k ] );
        $nl = strrpos( $t, "\n" );
        if ( $nl !== false ) {
            $text = substr( $t, $nl + 1 ) . $text;
            break;
        }
        $text = $t . $text;
    }
    preg_match( '/^[ \t]*/', $text, $m );
    return $m[ 0 ];
}

## A PHP literal for $value: true/false, a number, a string (in double quotes when it has a line
## break or tab), or [ ... ] for an array. Pure.
function php_value_text( $value ) {
    if ( is_bool( $value ) ) {
        return $value ? 'true' : 'false';
    }
    if ( $value === null ) {
        return 'null';
    }
    if ( is_int( $value ) || is_float( $value ) ) {
        return var_export( $value, true );
    }
    if ( is_array( $value ) ) {
        if ( !$value ) {
            return '[]';
        }
        $list  = array_keys( $value ) === range( 0, count( $value ) - 1 );
        $items = [];
        foreach ( $value as $k => $v ) {
            $items[] = ( $list ? '' : php_value_text( $k ) . ' => ' ) . php_value_text( $v );
        }
        return '[ ' . implode( ', ', $items ) . ' ]';
    }
    $s = (string) $value;
    return strpbrk( $s, "\n\r\t" ) !== false ? '"' . addcslashes( $s, "\\\"\$\n\r\t" ) . '"' : var_export( $s, true );
}

## $key as a PHP string literal in the quotes of $like, another key's literal. Pure.
function php_key_like( $key, $like ) {
    return substr( (string) $like, 0, 1 ) === '"' ? '"' . addcslashes( (string) $key, "\\\"\$\n\r\t" ) . '"'
                                                  : var_export( (string) $key, true );
}

## How the elements of the array literal opened at $open ($array: its php_array_entries()) are
## separated, from the commas after them: 'leading' (each line after the first starts with ",", as
## gridctl and the template write them), 'trailing' (each line ends with ",", as var_export() does) or
## 'inline' (on one line). The most common wins, 'leading' then 'trailing' on a tie; with no comma, an
## array on one line is 'inline' and one on several 'leading'. Pure.
function php_array_comma_style( array $tokens, $open, array $array ) {
    $votes = [ 'leading' => 0, 'trailing' => 0, 'inline' => 0 ];
    foreach ( $array[ 'entries' ] as $e ) {
        if ( $e[ 'comma' ] === null ) {
            continue;
        }
        $next = php_token_skip( $tokens, $e[ 'comma' ] );
        if ( strpos( php_tokens_text( $tokens, $e[ 'end' ] + 1, $e[ 'comma' ] - 1 ), "\n" ) !== false ) {
            $votes[ 'leading' ]++;
        } elseif ( strpos( php_tokens_text( $tokens, $e[ 'comma' ] + 1, $next - 1 ), "\n" ) !== false ) {
            $votes[ 'trailing' ]++;
        } else {
            $votes[ 'inline' ]++;
        }
    }
    if ( max( $votes ) === 0 ) {
        return strpos( php_tokens_text( $tokens, $open, $array[ 'close' ] ), "\n" ) === false ? 'inline' : 'leading';
    }
    return array_search( max( $votes ), $votes, true );
}

## Where a new line goes after token $i: [ the index to insert before, whether the text starts with the
## line break ]. Right after $i, or past a comment on $i's line. Before PHP 8 a '//' or '#' comment's
## token holds the line break itself, so the text then goes after it and ends with one instead. Pure.
function php_line_end_insert( array $tokens, $i ) {
    $at = $i + 1;
    for ( $k = $i + 1, $count = count( $tokens ); $k < $count && php_token_blank( $tokens[ $k ] ); $k++ ) {
        $t = php_token_text( $tokens[ $k ] );
        if ( $tokens[ $k ][ 0 ] === T_WHITESPACE ) {
            if ( strpos( $t, "\n" ) !== false ) {
                break;
            }
            continue;
        }
        if ( substr( $t, -1 ) === "\n" && strpos( substr( $t, 0, -1 ), "\n" ) === false ) {
            return [ $k + 1, false ];
        }
        if ( strpos( $t, "\n" ) !== false ) {
            break;
        }
        $at = $k + 1;
    }
    return [ $at, true ];
}

## Edits that add $text, an element ("'key' => value"), to the array literal opened at $open ($array:
## its php_array_entries(), with at least one entry), after its entry $prev (the last when null), in
## the array's comma style $style (php_array_comma_style() when null): on a line of its own, indented as
## $prev, starting with ',' (leading) or ending with one when $prev's does (trailing, which gives $prev
## a ',' when it has none); or ", 'key' => value" after $prev on its line (inline). Pure.
function php_array_element_edits( array $tokens, $open, array $array, $text, $prev = null, $style = null ) {
    $style = $style ?? php_array_comma_style( $tokens, $open, $array );
    $p     = $prev ?? end( $array[ 'entries' ] );
    $comma = $p[ 'comma' ];
    if ( $style === 'inline' ) {
        return $comma === null ? [ [ $p[ 'end' ] + 1, $p[ 'end' ], ", $text" ] ] : [ [ $comma + 1, $comma, " $text," ] ];
    }
    $indent = php_token_line_indent( $tokens, $p[ 'key' ] );
    $edits  = [];
    if ( $style === 'leading' ) {
        ## A ',' on $prev's own line (one ending the array) then follows the new element.
        list( $at, $nl ) = $comma !== null && strpos( php_tokens_text( $tokens, $p[ 'end' ] + 1, $comma ), "\n" ) === false
                         ? [ $p[ 'end' ] + 1, true ] : php_line_end_insert( $tokens, $p[ 'end' ] );
        $line = "$indent,$text";
    } else {
        if ( $comma === null ) {
            $edits[] = [ $p[ 'end' ] + 1, $p[ 'end' ], ',' ];
        }
        list( $at, $nl ) = php_line_end_insert( $tokens, $comma ?? $p[ 'end' ] );
        $line = $indent . $text . ( $comma === null ? '' : ',' );
    }
    $edits[] = [ $at, $at - 1, $nl ? "\n$line" : "$line\n" ];
    return $edits;
}

## Edits that make key $key of the array opened at $open hold the PHP text $value_text: its value
## replaced, or "'key' => value" added on a line of its own after the last element, lined up with it and
## in the array's own comma style (php_array_element_edits()). Pure.
function php_array_set_edits( array $tokens, $open, $key, $value_text ) {
    $array = php_array_entries( $tokens, $open );
    if ( isset( $array[ 'entries' ][ $key ] ) ) {
        $e = $array[ 'entries' ][ $key ];
        return [ [ $e[ 'value' ], $e[ 'end' ], $value_text ] ];
    }
    if ( !$array[ 'entries' ] ) {
        return [ [ $open + 1, $open, ' ' . php_value_text( $key ) . ' => ' . $value_text . ' ' ] ];
    }
    $last  = end( $array[ 'entries' ] );
    $name  = php_key_like( $key, php_token_text( $tokens[ $last[ 'key' ] ] ) );
    $style = php_array_comma_style( $tokens, $open, $array );
    if ( $style === 'inline' ) {
        return php_array_element_edits( $tokens, $open, $array, "$name => $value_text", null, $style );
    }
    $arrow = php_token_skip( $tokens, $last[ 'key' ] );
    $width = strlen( php_tokens_text( $tokens, $last[ 'key' ], $arrow - 1 ) );
    return php_array_element_edits( $tokens, $open, $array, $name . str_repeat( ' ', max( 1, $width - strlen( $name ) ) )
                                    . '=> ' . $value_text, null, $style );
}

## Entry $source's text in $text's $var array, as "'name' => value", renamed to $name and with $set's
## keys changed or added; or null with $why. Pure.
function array_entry_copy( $text, $var, $source, $name, array $set, &$why = null ) {
    $tokens = token_get_all( $text );
    $open   = php_assigned_array( $tokens, $var );
    $array  = $open === null ? null : php_array_entries( $tokens, $open );
    if ( !isset( $array[ 'entries' ][ $source ] ) ) {
        $why = "no '$source' entry in the \$$var array";
        return null;
    }
    $e     = $array[ 'entries' ][ $source ];
    $entry = php_tokens_text( $tokens, $e[ 'key' ], $e[ 'end' ] );
    ## The copy on its own, so its keys can be edited with the same functions.
    $prefix = "<?php\n\$copy = [\n";
    $copy   = token_get_all( $prefix . $entry . "\n];\n" );
    $outer  = php_array_entries( $copy, php_assigned_array( $copy, 'copy' ) );
    $item   = reset( $outer[ 'entries' ] );
    $edits  = [ [ $item[ 'key' ], $item[ 'key' ], php_key_like( $name, php_token_text( $copy[ $item[ 'key' ] ] ) ) ] ];
    if ( $set ) {
        if ( !in_array( php_token_text( $copy[ $item[ 'value' ] ] ), [ '[', 'array' ], true ) ) {
            $why = "'$source' is not an array literal, so --set cannot change its keys";
            return null;
        }
        $value_open = php_token_text( $copy[ $item[ 'value' ] ] ) === 'array'
                    ? php_token_skip( $copy, $item[ 'value' ] ) : $item[ 'value' ];
        foreach ( $set as $key => $value ) {
            $edits = array_merge( $edits, php_array_set_edits( $copy, $value_open, $key, php_value_text( $value ) ) );
        }
    }
    $out = php_tokens_edited( $copy, $edits );
    $why = '';
    return substr( $out, strlen( $prefix ), -strlen( "\n];\n" ) );
}

## $text with $entry_text ("'name' => value") added to its $var array: after entry $after when it has
## one, else after the last entry, on a line of its own like theirs, in the array's comma style. Null
## with $why. Pure.
function array_entry_added( $text, $var, $entry_text, $after = null, &$why = null ) {
    $tokens = token_get_all( $text );
    $open   = php_assigned_array( $tokens, $var );
    if ( $open === null ) {
        $why = "no \$$var array";
        return null;
    }
    $array = php_array_entries( $tokens, $open );
    $why   = '';
    if ( !$array[ 'entries' ] ) {
        return php_tokens_edited( $tokens, [ [ $open + 1, $open, "\n" . $entry_text . "\n" ] ] );
    }
    $prev = $after !== null && isset( $array[ 'entries' ][ $after ] ) ? $array[ 'entries' ][ $after ] : null;
    return php_tokens_edited( $tokens, php_array_element_edits( $tokens, $open, $array, $entry_text, $prev ) );
}

## $text with key $key of entry $name in its $var array set to $value. Null with $why. Pure.
function array_entry_key_set( $text, $var, $name, $key, $value, &$why = null ) {
    $tokens = token_get_all( $text );
    $open   = php_assigned_array( $tokens, $var );
    $array  = $open === null ? null : php_array_entries( $tokens, $open );
    if ( !isset( $array[ 'entries' ][ $name ] ) ) {
        $why = "no '$name' entry in the \$$var array";
        return null;
    }
    $value_at = $array[ 'entries' ][ $name ][ 'value' ];
    if ( strtolower( php_token_text( $tokens[ $value_at ] ) ) === 'array' ) {
        $value_at = php_token_skip( $tokens, $value_at );
    }
    if ( php_token_text( $tokens[ $value_at ] ) !== '[' && php_token_text( $tokens[ $value_at ] ) !== '(' ) {
        $why = "'$name' is not an array literal";
        return null;
    }
    $why = '';
    return php_tokens_edited( $tokens, php_array_set_edits( $tokens, $value_at, $key, php_value_text( $value ) ) );
}

## $value with every array's keys sorted, as JSON: two configs read the same when these match. Pure.
function config_canonical( $value ) {
    $sort = function ( $v ) use ( &$sort ) {
        if ( !is_array( $v ) ) {
            return $v;
        }
        ksort( $v );
        return array_map( $sort, $v );
    };
    return json_encode( $sort( $value ) );
}

## What differs between two configs' variables, by variable and, inside $var, by entry. Pure.
function config_differences( array $got, array $want, $var ) {
    $names = [];
    foreach ( array_unique( array_merge( array_keys( $got ), array_keys( $want ) ) ) as $k ) {
        if ( config_canonical( $got[ $k ] ?? null ) === config_canonical( $want[ $k ] ?? null ) ) {
            continue;
        }
        if ( $k === $var && is_array( $got[ $k ] ?? null ) && is_array( $want[ $k ] ?? null ) ) {
            foreach ( array_unique( array_merge( array_keys( $got[ $k ] ), array_keys( $want[ $k ] ) ) ) as $e ) {
                if ( config_canonical( $got[ $k ][ $e ] ?? null ) !== config_canonical( $want[ $k ][ $e ] ?? null ) ) {
                    $names[] = "\${$k}['$e']";
                }
            }
        } else {
            $names[] = "\$$k";
        }
    }
    return $names;
}

## The lines of $text that assign to $var[ '$name' ] after the array literal: what can override an edit
## of the literal. Pure.
function later_assignments( $text, $var, $name ) {
    $lines = [];
    foreach ( preg_split( '/\r?\n/', $text ) as $n => $line ) {
        if ( preg_match( '/^\s*\$' . preg_quote( $var, '/' ) . '\s*\[\s*([\'"])' . preg_quote( $name, '/' )
                         . '\1\s*\].*[^=!<>]=[^=>]/', $line ) ) {
            $lines[] = ( $n + 1 ) . ': ' . trim( $line );
        }
    }
    return $lines;
}

## Why the PHP config $text would not define exactly $expected, read as a file the way the web code
## reads it: it doesn't parse, can't be read, or reads otherwise. '' when it does. It is read from a
## file next to $file, so a setting made from __DIR__ ($site_data_dir = __DIR__ . "/data") reads as in
## the file itself; tempnam() makes it 0600, so the web server can't serve it while it is there.
## tempnam() returns the resolved directory, and falls back to the system's temp directory when it can't
## write the one given: the two are compared resolved, so a symlinked or relative document root passes
## and a fallback doesn't.
function config_text_problem( $text, array $expected, $var, $file ) {
    $dir = realpath( dirname( $file ) );
    $tmp = $dir === false ? false : @tempnam( $dir, '.uslims_clusters-check-' );
    if ( $tmp === false || realpath( dirname( $tmp ) ) !== $dir || file_put_contents( $tmp, $text ) === false ) {
        if ( $tmp !== false ) {
            @unlink( $tmp );
        }
        return "could not write a file in " . dirname( $file ) . " to check the result there, as the file itself reads:"
             . " run this as root; nothing was changed";
    }
    list( $out, $err, $rc ) = capture( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $tmp ) );
    if ( $rc !== 0 ) {
        @unlink( $tmp );
        return "the result does not parse: " . trim( $err !== '' ? $err : $out );
    }
    $got = config_vars( $tmp, $why );
    @unlink( $tmp );
    if ( $got === null ) {
        return "the result could not be read: $why";
    }
    $differ = config_differences( $got, $expected, $var );
    return $differ ? "the result does not read as intended: " . implode( ', ', $differ ) . " would differ" : '';
}

## The instance lists of clusters under $wwwpath: the site's uslims3/cluster_config.php and each
## instance's (uslims3_newlims's among them), which dbinst reads in that order of preference.
function instance_list_files( $wwwpath ) {
    $files = array_merge( glob( "$wwwpath/uslims3/cluster_config.php" ) ?: [],
                          glob( "$wwwpath/uslims3/*/cluster_config.php" ) ?: [] );
    sort( $files );
    return $files;
}

## A --set key=value: [ key, value ], the value read as JSON when it is one (true, 1900,
## "a\nb", ["#SBATCH --mem=4G"]), else as the text itself; null when it isn't key=value. Pure.
function cluster_set_option( $arg ) {
    $eq = strpos( (string) $arg, '=' );
    if ( $eq === false || !preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', substr( $arg, 0, $eq ) ) ) {
        return null;
    }
    $raw   = substr( $arg, $eq + 1 );
    $value = json_decode( $raw, true );
    if ( $raw === '' || json_last_error() !== JSON_ERROR_NONE ) {
        $value = $raw;
    }
    return [ substr( $arg, 0, $eq ), $value ];
}

## One planned change to a config file: its path, its text now and after, and what it must then read as.
function planned_change( $file, $old, $new, array $expected, $var, $what ) {
    return [ 'file' => $file, 'old' => $old, 'new' => $new, 'expected' => $expected, 'var' => $var, 'what' => $what ];
}

## The names, quoted and joined, for a message: 'a', 'b'. Pure.
function quoted_names( array $names ) {
    return implode( ', ', array_map( function ( $n ) { return "'$n'"; }, $names ) );
}

## What an --edit of several entries sets, for the diff's heading and the log: $parts, each
## [ 'name', 'keys' (set), 'copied' (of them, from the template) ], grouped by the keys they set:
## "set a, b in 'x', 'y' (a, b from the template's entries of the same names)". Pure.
function edit_change_what( array $parts, $source ) {
    $groups = [];
    foreach ( $parts as $part ) {
        $groups[ json_encode( [ $part[ 'keys' ], $part[ 'copied' ] ] ) ][] = $part;
    }
    $what = [];
    foreach ( $groups as $group ) {
        $names = array_column( $group, 'name' );
        $from  = $source !== '' ? "'$source'" : ( count( $names ) > 1 ? 'entries of the same names' : quoted_names( $names ) );
        $what[] = "set " . implode( ', ', $group[ 0 ][ 'keys' ] ) . " in " . quoted_names( $names )
                . ( $group[ 0 ][ 'copied' ] ? " (" . implode( ', ', $group[ 0 ][ 'copied' ] ) . " from the template's $from)" : '' );
    }
    return implode( '; ', $what );
}

## What an instance list's change does, for the diff's heading and the log: $done, [ verb, name ] pairs
## ('activate', 'deactivate', 'list as active', 'list as inactive'), grouped by verb. Pure.
function list_change_what( array $done ) {
    $by = [];
    foreach ( $done as $d ) {
        $by[ $d[ 0 ] ][] = $d[ 1 ];
    }
    $what = [];
    foreach ( $by as $verb => $names ) {
        $what[] = substr( $verb, 0, 5 ) === 'list '
                ? 'list ' . quoted_names( $names ) . substr( $verb, 4 ) : "$verb " . quoted_names( $names );
    }
    return implode( '; ', $what );
}

## The keys of a cluster's entry that its gfac.cluster_status row depends on. gridctl's cluster_status.php
## reads the first five: whether to probe the entry, and the command to run. common's remote_exec reads
## the rest, and 'localhost', to reach the cluster. It no longer supports the last five, and refuses an
## entry that has one: the cluster isn't asked, and its row goes stale. Pure.
function cluster_status_keys() {
    return [ 'active', 'clusters', 'queue', 'status_script', 'localhost',
             'name', 'login', 'sshport', 'ssh_host_key_policy', 'remote_exec_overrides',
             'ssh_connect_timeout', 'ssh_command_timeout', 'ssh_copy_timeout', 'ssh_retries', 'ssh_retry_wait' ];
}

## The changes --add, --edit, --activate, --deactivate or --set-from-template alone ('settings') make:
## global_config.php's, then (--in-lists) each instance list's, one change per file however many entries
## it touches. $active is set to the entries they change that are active after them and whose status rows
## that can alter; $unread to the keys changed in the other active ones, which cluster_status.php doesn't
## read. $names: the entries to edit, activate or deactivate (--add: the one new entry). $set_template:
## with --edit, the keys copied from the template's entry ($source, or the one of each entry's own name);
## for 'settings', the settings copied from the template. When any one change can't be made it exits with
## the reason, and nothing is changed.
function plan_cluster_edit( $wwwpath, $action, array $names, $source, $from_template, array $set, array $set_template,
                            $in_lists, &$active = null, &$unread = null ) {
    $gc_file  = "$wwwpath/common/global_config.php";
    $tpl_file = "$wwwpath/common/global_config.php.template";
    $gc_text = @file_get_contents( $gc_file );
    $gc_vars = $gc_text === false ? null : config_vars( $gc_file, $why );
    if ( $gc_vars === null || !is_array( $gc_vars[ 'cluster_details' ] ?? null ) ) {
        error_exit( "cannot read the cluster entries of $gc_file" . ( isset( $why ) && $why !== '' ? ": $why" : '' ) );
    }
    $clusters = $gc_vars[ 'cluster_details' ];
    $changes  = [];
    $expected = $gc_vars;
    $active   = [];
    $unread   = [];

    if ( $action === 'settings' ) {
        $template = read_settings( $tpl_file, $why );
        if ( $template === null ) {
            error_exit( "cannot read the template's settings: $why; nothing was changed" );
        }
        if ( in_array( 'cluster_details', $set_template, true ) ) {
            error_exit( "\$cluster_details is not a setting: copy an entry with --add name --from-template entry, or its"
                        . " keys with --edit name --set-from-template key; nothing was changed" );
        }
        $missing = array_values( array_diff( $set_template, array_keys( $template ) ) );
        if ( $missing ) {
            error_exit( "$tpl_file sets no \$" . implode( ', $', $missing ) . "; nothing was changed" );
        }
        $new  = $gc_text;
        $vars = [];
        foreach ( $set_template as $var ) {
            $value = $template[ $var ];
            if ( array_key_exists( $var, $gc_vars ) && config_canonical( $gc_vars[ $var ] ) === config_canonical( $value ) ) {
                echo "\$$var is already " . cluster_value_text( $value ) . ", as in the template\n";
                continue;
            }
            if ( template_placeholder( $value ) ) {
                echo "note: the template's \$$var is a placeholder (TODO); this host needs its own value\n";
            }
            $new = setting_set_text( $new, $var, $value, $why );
            if ( $new === null ) {
                error_exit( "cannot set \$$var in $gc_file: $why; nothing was changed" );
            }
            $expected[ $var ] = $value;
            $vars[] = "\$$var";
        }
        if ( $vars ) {
            $changes[] = planned_change( $gc_file, $gc_text, $new, $expected, 'cluster_details',
                                         "set " . implode( ', ', $vars ) . " to the template's value" );
        }
        return $changes;
    }

    if ( $action !== 'add' ) {
        $missing = array_values( array_filter( $names, function ( $n ) use ( $clusters ) { return !is_array( $clusters[ $n ] ?? null ); } ) );
        if ( $missing ) {
            error_exit( "global_config.php has no " . quoted_names( $missing ) . ( count( $missing ) > 1 ? ' entries' : ' entry' )
                        . "; nothing was changed" );
        }
    }
    ## --edit: the keys each entry gets, --set's and the template's (from its entry of the same name, or $source).
    $sets = array_fill_keys( $names, $set );
    if ( $action === 'edit' && $set_template ) {
        $template = read_cluster_details( $tpl_file, $why );
        if ( $template === null ) {
            error_exit( "cannot read the template's cluster entries: $why; nothing was changed" );
        }
        foreach ( $names as $name ) {
            $tpl_name = $source !== '' ? $source : $name;
            if ( !is_array( $template[ $tpl_name ] ?? null ) ) {
                error_exit( "$tpl_file has no '$tpl_name' entry" . ( $source !== '' ? ''
                            : ( count( $names ) > 1 ? "; edit '$name' on its own, naming the template entry to copy from with"
                                                      . " --from-template entry" : "; name the template entry to copy from with"
                                                      . " --from-template entry" ) ) . "; nothing was changed" );
            }
            $missing = array_values( array_diff( $set_template, array_keys( $template[ $tpl_name ] ) ) );
            if ( $missing ) {
                error_exit( "the template's '$tpl_name' entry has no " . implode( ', ', $missing ) . "; nothing was changed" );
            }
        }
        $noted = [];
        foreach ( $names as $name ) {
            $tpl_name = $source !== '' ? $source : $name;
            foreach ( $set_template as $key ) {
                $sets[ $name ][ $key ] = $template[ $tpl_name ][ $key ];
                if ( template_placeholder( $sets[ $name ][ $key ] ) && !isset( $noted[ "$tpl_name/$key" ] ) ) {
                    $noted[ "$tpl_name/$key" ] = true;
                    echo "note: the template's $key in '$tpl_name' is a placeholder (TODO); set the cluster's own"
                       . " value with --set $key=...\n";
                }
            }
        }
    }

    if ( $action === 'add' ) {
        $name = $names[ 0 ];
        if ( array_key_exists( $name, $clusters ) ) {
            error_exit( "global_config.php already has a '$name' entry" );
        }
        $from_file = $from_template ? "$wwwpath/common/global_config.php.template" : $gc_file;
        $from_text = $from_template ? @file_get_contents( $from_file ) : $gc_text;
        $from_vars = $from_template ? ( $from_text === false ? null : config_vars( $from_file, $why ) ) : $gc_vars;
        if ( !is_array( $from_vars[ 'cluster_details' ][ $source ] ?? null ) ) {
            error_exit( "$from_file has no '$source' entry to copy" );
        }
        $entry_text = array_entry_copy( $from_text, 'cluster_details', $source, $name, $set, $why );
        if ( $entry_text === null ) {
            error_exit( "cannot copy '$source' from $from_file: $why" );
        }
        $new = array_entry_added( $gc_text, 'cluster_details', $entry_text, $from_template ? null : $source, $why );
        if ( $new === null ) {
            error_exit( "cannot add '$name' to $gc_file: $why" );
        }
        $expected[ 'cluster_details' ][ $name ] = array_merge( $from_vars[ 'cluster_details' ][ $source ], $set );
        $changes[] = planned_change( $gc_file, $gc_text, $new, $expected, 'cluster_details',
                                     "add '$name', copied from '$source'" . ( $from_template ? ' in the template' : '' )
                                     . ( $set ? ', with ' . implode( ', ', array_keys( $set ) ) . ' set' : '' ) );
        if ( !empty( $expected[ 'cluster_details' ][ $name ][ 'active' ] ) ) {
            $active[] = $name;
        }
    } elseif ( $action === 'edit' ) {
        $new   = $gc_text;
        $parts = [];
        foreach ( $names as $name ) {
            $keys = [];
            foreach ( $sets[ $name ] as $key => $value ) {
                if ( array_key_exists( $key, $clusters[ $name ] ) && json_encode( $clusters[ $name ][ $key ] ) === json_encode( $value ) ) {
                    echo "'$name' already has $key " . cluster_value_text( $value ) . "\n";
                    continue;
                }
                $new = array_entry_key_set( $new, 'cluster_details', $name, $key, $value, $why );
                if ( $new === null ) {
                    error_exit( "cannot change '$name' in $gc_file: $why; nothing was changed" );
                }
                $expected[ 'cluster_details' ][ $name ][ $key ] = $value;
                $keys[] = $key;
            }
            if ( $keys ) {
                $parts[] = [ 'name' => $name, 'keys' => $keys, 'copied' => array_values( array_intersect( $keys, $set_template ) ) ];
                if ( !empty( $expected[ 'cluster_details' ][ $name ][ 'active' ] ) ) {
                    if ( array_intersect( $keys, cluster_status_keys() ) ) {
                        $active[] = $name;
                    } else {
                        $unread = array_values( array_unique( array_merge( $unread, $keys ) ) );
                    }
                }
            }
        }
        if ( $parts ) {
            $changes[] = planned_change( $gc_file, $gc_text, $new, $expected, 'cluster_details', edit_change_what( $parts, $source ) );
        }
    } else {
        $on      = $action === 'activate';
        $new     = $gc_text;
        $changed = [];
        foreach ( $names as $name ) {
            if ( ( $clusters[ $name ][ 'active' ] ?? null ) === $on ) {
                echo "'$name' is already " . ( $on ? 'active' : 'inactive' ) . " in $gc_file\n";
                continue;
            }
            $new = array_entry_key_set( $new, 'cluster_details', $name, 'active', $on, $why );
            if ( $new === null ) {
                error_exit( "cannot change '$name' in $gc_file: $why; nothing was changed" );
            }
            $expected[ 'cluster_details' ][ $name ][ 'active' ] = $on;
            $changed[] = $name;
        }
        if ( $changed ) {
            $changes[] = planned_change( $gc_file, $gc_text, $new, $expected, 'cluster_details', "$action " . quoted_names( $changed ) );
        }
        if ( $on ) {
            $active = $changed;
        }
    }

    if ( $in_lists ) {
        $files = instance_list_files( $wwwpath );
        if ( !$files ) {
            echo "no instance list (cluster_config.php) under $wwwpath/uslims3\n";
        }
        foreach ( $files as $file ) {
            $text = (string) @file_get_contents( $file );
            $vars = config_vars( $file, $why );
            if ( $vars === null || !is_array( $vars[ 'cluster_configuration' ] ?? null ) ) {
                echo "$file: no readable \$cluster_configuration array; left as it is\n";
                continue;
            }
            $list = $vars[ 'cluster_configuration' ];
            $want = $vars;
            $new  = $text;
            $done = [];
            foreach ( $names as $name ) {
                $on = $action === 'add' ? !empty( $expected[ 'cluster_details' ][ $name ][ 'active' ] ) : $action === 'activate';
                if ( $action === 'add' || ( $on && !array_key_exists( $name, $list ) ) ) {
                    if ( array_key_exists( $name, $list ) ) {
                        echo "$file already lists '$name'; left as it is\n";
                        continue;
                    }
                    $copy_of = $action === 'add' && array_key_exists( $source, $list ) ? $source : null;
                    $quote   = strpos( $text, '"active"' ) !== false ? '"' : "'";   ## the list's own key quotes
                    $entry_text = $copy_of !== null
                                ? array_entry_copy( $new, 'cluster_configuration', $copy_of, $name, [ 'active' => $on ], $why )
                                : php_key_like( $name, $quote ) . ' => [ ' . php_key_like( 'active', $quote ) . ' => ' . php_value_text( $on ) . ' ]';
                    $new = $entry_text === null ? null : array_entry_added( $new, 'cluster_configuration', $entry_text, $copy_of, $why );
                    $want[ 'cluster_configuration' ][ $name ] = $copy_of !== null
                        ? array_merge( $list[ $copy_of ], [ 'active' => $on ] ) : [ 'active' => $on ];
                    $done[] = [ 'list as ' . ( $on ? 'active' : 'inactive' ), $name ];
                } elseif ( !array_key_exists( $name, $list ) || ( $list[ $name ][ 'active' ] ?? null ) === $on ) {
                    continue;
                } else {
                    $new = array_entry_key_set( $new, 'cluster_configuration', $name, 'active', $on, $why );
                    $want[ 'cluster_configuration' ][ $name ][ 'active' ] = $on;
                    $done[] = [ $on ? 'activate' : 'deactivate', $name ];
                }
                if ( $new === null ) {
                    error_exit( "cannot change $file: $why; nothing was changed" );
                }
                if ( $on && !in_array( $name, $active, true ) ) {
                    $active[] = $name;
                }
            }
            if ( $done ) {
                $changes[] = planned_change( $file, $text, $new, $want, 'cluster_configuration', list_change_what( $done ) );
            }
        }
    }
    return $changes;
}

## A unified diff of a planned change, for the dry run.
function planned_change_diff( array $change ) {
    $a = tempnam( sys_get_temp_dir(), 'usclusters' );
    $b = tempnam( sys_get_temp_dir(), 'usclusters' );
    file_put_contents( $a, $change[ 'old' ] );
    file_put_contents( $b, $change[ 'new' ] );
    list( $out ) = capture( 'diff -U2 ' . escapeshellarg( $a ) . ' ' . escapeshellarg( $b ) );
    @unlink( $a );
    @unlink( $b );
    return implode( "\n", array_slice( explode( "\n", $out ), 2 ) );
}

## --add, --edit, --activate, --deactivate, --set-from-template: show the changes, and with --apply make
## them: every file backed up before any is written, each read back after; if one fails, every file
## written is put back, so a run changes all of them or none. cluster_status.php then runs once, when an
## entry it changed is active and the change can alter its status row, unless $skip_status. Exits.
function run_cluster_edit( $wwwpath, $us3lims, $action, array $names, $source, $from_template, array $set, array $set_template,
                           $in_lists, $skip_status, $apply, $argv ) {
    foreach ( $names as $name ) {
        if ( !preg_match( '/^[A-Za-z0-9._-]+$/', $name ) ) {
            error_exit( "'$name' is not a cluster name: use letters, digits, '.', '_' and '-' only" );
        }
    }
    $changes = plan_cluster_edit( $wwwpath, $action, $names, $source, $from_template, $set, $set_template, $in_lists,
                                  $active, $unread );
    foreach ( $changes as $change ) {
        $problem = config_text_problem( $change[ 'new' ], $change[ 'expected' ], $change[ 'var' ], $change[ 'file' ] );
        if ( $problem !== '' ) {
            $later = [];
            foreach ( $names as $name ) {
                $later = array_merge( $later, later_assignments( $change[ 'old' ], $change[ 'var' ], $name ) );
            }
            error_exit( "{$change['file']}: cannot {$change['what']}: $problem"
                        . ( $later ? "\nthese lines after the array set it, and win; change them by hand:\n  " . implode( "\n  ", $later ) : '' ) );
        }
    }
    if ( !$changes ) {
        echo "nothing to change\n";
        exit( 0 );
    }
    foreach ( $changes as $change ) {
        echo "\n{$change['file']}: {$change['what']}\n" . planned_change_diff( $change ) . "\n";
    }
    $newlims_list = "$wwwpath/uslims3/uslims3_newlims/cluster_config.php";
    if ( in_array( $newlims_list, array_column( $changes, 'file' ), true ) ) {
        echo "\nnote: us3lims-roles' config-lims-lims copies a fixed $newlims_list on every play that sets"
           . " submit_localonly or submit_remoteonly, which drops this change\n";
    }
    ## Why cluster_status.php won't run, '' when it will.
    $no_status = '';
    if ( $skip_status ) {
        $no_status = '--skip-cluster-status';
    } elseif ( !$active ) {
        $no_status = "it doesn't read " . implode( ', ', $unread );
    }
    if ( !$apply ) {
        if ( !$active && !$unread ) {
            $then = '';
        } elseif ( $no_status !== '' ) {
            $then = "; cluster_status.php won't run ($no_status)";
        } elseif ( count( $active ) > 1 ) {
            $then = ", and to run cluster_status.php as us3 once, for the status rows of " . quoted_names( $active );
        } else {
            $then = ", and to run cluster_status.php as us3 for the entry's status row";
        }
        echo "\ndry run: nothing was changed; add --apply to make the changes above$then\n";
        exit( 0 );
    }

    foreach ( $changes as $change ) {
        if ( !is_writable( $change[ 'file' ] ) ) {
            error_exit( "cannot write {$change['file']}: run this as root or as its owner; nothing was changed" );
        }
    }
    backup_dir_init( "$us3lims/etc/uslims_clusters-backup" );
    global $util_backup_dir;
    $log = "$util_backup_dir/uslims_clusters.log";
    file_put_contents( $log, gmdate( 'Y-m-d H:i:s' ) . " UTC, run by " . ( function_exists( 'posix_getpwuid' ) ? posix_getpwuid( posix_geteuid() )[ 'name' ] : get_current_user() )
                             . ": " . implode( ' ', array_map( 'escapeshellarg', $argv ) ) . "\n" );
    chmod( $util_backup_dir, 0700 );
    $saved = [];
    foreach ( $changes as $n => $change ) {
        $saved[ $n ] = "$util_backup_dir/" . ( $n + 1 ) . '-' . str_replace( '/', '_', ltrim( $change[ 'file' ], '/' ) );
        if ( !copy( $change[ 'file' ], $saved[ $n ] ) ) {
            error_exit( "could not back up {$change['file']} to {$saved[$n]}; stopped, nothing was changed" );
        }
        chmod( $saved[ $n ], 0600 );
    }
    foreach ( $changes as $n => $change ) {
        $problem = '';
        if ( file_put_contents( $change[ 'file' ], $change[ 'new' ], LOCK_EX ) === false ) {
            $problem = "could not write {$change['file']}";
        } else {
            $got = config_vars( $change[ 'file' ], $why );
            if ( $got === null || config_differences( $got, $change[ 'expected' ], $change[ 'var' ] ) ) {
                $problem = "{$change['file']} did not read back as intended";
            }
        }
        if ( $problem === '' ) {
            continue;
        }
        ## Put back every file written so far, this one included.
        $not_back = [];
        for ( $k = 0; $k <= $n; $k++ ) {
            if ( !copy( $saved[ $k ], $changes[ $k ][ 'file' ] ) ) {
                $not_back[] = "{$changes[$k]['file']} (its original is {$saved[$k]})";
            }
        }
        $outcome = $not_back ? "; could NOT put back " . implode( ', ', $not_back ) . ": copy it back by hand"
                             : ( $n ? ", so it and the $n file" . ( $n > 1 ? 's' : '' ) . " written before it were put back from"
                                      . " their copies in $util_backup_dir" : ", so it was put back from its copy in $util_backup_dir" )
                               . "; nothing was changed";
        file_put_contents( $log, "$problem$outcome\n", FILE_APPEND );
        error_exit( "$problem$outcome" );
    }
    foreach ( $changes as $n => $change ) {
        file_put_contents( $log, "{$change['file']}: {$change['what']}; original in {$saved[$n]}\n", FILE_APPEND );
        echo "done: {$change['file']}: {$change['what']} (original in {$saved[$n]})\n";
    }
    echo "log: $log\n";
    if ( $active || $unread ) {
        run_cluster_status( $us3lims, $no_status );
    }
    $advise = $action === 'add' ? $names : ( $action === 'activate' ? $active : [] );
    if ( $advise ) {
        $one = count( $advise ) === 1;
        echo "\nUsers can submit to " . quoted_names( $advise ) . " once " . ( $one ? 'it is' : 'each is' ) . " active in"
           . " global_config.php, on in their instance's cluster_config.php list" . ( $in_lists ? '' : ' (--in-lists)' )
           . ", and in their clusterAuthorizations (gridctl's set_cluster_authorizations.php <db> sets an instance's"
           . " default; with updatepeople it replaces every user's). Check the " . ( $one ? 'entry' : 'entries' )
           . " with --compare and --slurm-memory.\n";
    }
    exit( 0 );
}

## cluster_status.php, run as us3 from gridctl's directory, so a cluster just added or turned on gets its
## gfac.cluster_status row at once rather than at the next cron run (every 12 minutes on a host the
## roles built); until then the web tier shows it as down. It ssh-es to remote clusters, so it runs
## with us3's HOME. If it can't run, or isn't to ($skip says why), the command to run is printed.
function run_cluster_status( $us3lims, $skip = '' ) {
    $bin = "$us3lims/bin";
    $dir = is_file( "$bin/gridctl/cluster_status.php" ) ? "$bin/gridctl" : $bin;
    $by_hand = "sudo -u us3 php $dir/cluster_status.php";
    if ( !is_file( "$dir/cluster_status.php" ) ) {
        echo "\nno $dir/cluster_status.php, so no status row was written; run it as us3 when gridctl is there\n";
        return;
    }
    if ( $skip !== '' ) {
        echo "\ncluster_status.php wasn't run ($skip); to run it: $by_hand\n";
        return;
    }
    $us3  = function_exists( 'posix_getpwnam' ) ? posix_getpwnam( 'us3' ) : false;
    $euid = function_exists( 'posix_geteuid' ) ? posix_geteuid() : -1;
    $cd   = 'cd ' . escapeshellarg( $dir ) . ' && ';
    if ( $us3 && $euid === (int) $us3[ 'uid' ] ) {
        $cmd = $cd . 'php cluster_status.php';
    } elseif ( $us3 && $euid === 0 ) {
        $runuser = 'runuser';
        foreach ( [ '/usr/sbin/runuser', '/sbin/runuser' ] as $candidate ) {
            if ( is_executable( $candidate ) ) {
                $runuser = $candidate;
                break;
            }
        }
        $cmd = $cd . $runuser . ' -u us3 -- env HOME=' . escapeshellarg( $us3[ 'dir' ] ) . ' php cluster_status.php';
    } else {
        echo "\ncluster_status.php runs as us3, so it wasn't run; for a status row now: $by_hand\n";
        return;
    }
    list( $out, $err, $rc ) = capture( $cmd );
    echo "\ncluster_status.php, run as us3 for a status row now:\n" . ( trim( $out ) !== '' ? rtrim( $out ) . "\n" : '' );
    if ( $rc !== 0 ) {
        echo "it exited $rc" . ( $err !== '' ? ": $err" : '' ) . "; run it again as us3: $by_hand\n";
    } elseif ( $err !== '' ) {
        echo "$err\n";   ## it names an entry it can't ask, and why, on stderr, and goes on to the others
    }
}

### --slurm-memory-on and --slurm-memory-off (ultrascan-tickets#1411)
##
## The changes us3lims-roles' upgrade-lims-slurm makes for memory limits, for a Slurm of one node on
## this host: a Slurm of several nodes needs every node's slurm.conf changed alike, which that role's
## upgrade-slurm-playbook.yml does. Off leaves RealMemory and the cgroup plugins in place, so a job that
## asks for memory is still accepted, up to RealMemory, but nothing holds it there.

## The value of the first active Key= line in slurm.conf or cgroup.conf $lines (keys match regardless
## of case, as Slurm reads them), or null. Pure.
function slurm_conf_value( array $lines, $key ) {
    foreach ( $lines as $line ) {
        if ( preg_match( '/^\s*' . preg_quote( $key, '/' ) . '\s*=\s*(.*?)\s*$/i', $line, $m ) ) {
            return $m[ 1 ];
        }
    }
    return null;
}

## slurm.conf or cgroup.conf $text with each of $set's Key=value: the first active Key= line replaced
## (later ones commented out), else the first "#Key=" line, else inserted after the active line
## $after[ Key ] names, else appended. Each key in $comment is commented out, with $note after it, and
## RealMemory= is set on the NodeName line of each node in $node_realmemory. As us3lims-roles'
## slurm_conf_tool.py edits them. Pure.
function slurm_conf_edited( $text, array $set, array $after = [], array $comment = [], array $node_realmemory = [], $note = '' ) {
    $final = $text === '' || substr( $text, -1 ) === "\n";
    $lines = $text === '' ? [] : explode( "\n", rtrim( $text, "\n" ) );
    $active = function ( $key ) use ( &$lines ) {
        $found = [];
        foreach ( $lines as $i => $line ) {
            if ( preg_match( '/^\s*' . preg_quote( $key, '/' ) . '\s*=/i', $line ) ) {
                $found[] = $i;
            }
        }
        return $found;
    };
    foreach ( $comment as $key ) {
        foreach ( $active( $key ) as $i ) {
            $lines[ $i ] = '#' . $lines[ $i ] . $note;
        }
    }
    foreach ( $set as $key => $value ) {
        $new   = "$key=$value";
        $found = $active( $key );
        if ( $found ) {
            $lines[ array_shift( $found ) ] = $new;
            foreach ( $found as $i ) {
                $lines[ $i ] = '#' . $lines[ $i ] . '  # set above';
            }
            continue;
        }
        foreach ( $lines as $i => $line ) {
            if ( preg_match( '/^\s*#\s*' . preg_quote( $key, '/' ) . '\s*=/i', $line ) ) {
                $lines[ $i ] = $new;
                continue 2;
            }
        }
        $anchor = isset( $after[ $key ] ) ? $active( $after[ $key ] ) : [];
        if ( $anchor ) {
            array_splice( $lines, end( $anchor ) + 1, 0, [ $new ] );
        } else {
            $lines[] = $new;
        }
    }
    foreach ( $node_realmemory as $node => $mb ) {
        foreach ( $lines as $i => $line ) {
            if ( !preg_match( '/^(\s*NodeName\s*=\s*' . preg_quote( $node, '/' ) . ')(\s.*)?$/i', $line, $m ) ) {
                continue;
            }
            $rest = $m[ 2 ] ?? '';
            $rest = preg_match( '/\bRealMemory\s*=/i', $rest )
                  ? preg_replace( '/\bRealMemory\s*=\s*\d+/i', 'RealMemory=' . (int) $mb, $rest )
                  : ' RealMemory=' . (int) $mb . $rest;
            $lines[ $i ] = $m[ 1 ] . $rest;
        }
    }
    return implode( "\n", $lines ) . ( $final && $lines ? "\n" : '' );
}

## The NodeName lines of slurm.conf $text, NodeName=DEFAULT left out: [ name => RealMemory, or 0 ]. Pure.
function slurm_conf_nodes( $text ) {
    $nodes = [];
    foreach ( explode( "\n", (string) $text ) as $line ) {
        if ( preg_match( '/^\s*NodeName\s*=\s*(\S+)/i', $line, $m ) && strtoupper( $m[ 1 ] ) !== 'DEFAULT' ) {
            $nodes[ $m[ 1 ] ] = preg_match( '/\bRealMemory\s*=\s*(\d+)/i', $line, $r ) ? (int) $r[ 1 ] : 0;
        }
    }
    return $nodes;
}

## The edits that turn memory limits on (RealMemory $real, DefMemPerCPU $def, both MB) or off in
## slurm.conf $conf_text: [ 'slurm' => [ set, after, comment, node_realmemory ], 'cgroup' => set ], or a
## string saying why not. Pure.
function slurm_memory_edits( $conf_text, $on, $real = 0, $def = 0 ) {
    $lines  = explode( "\n", (string) $conf_text );
    $nodes  = slurm_conf_nodes( $conf_text );
    $select = (string) slurm_conf_value( $lines, 'SelectTypeParameters' );
    if ( count( $nodes ) !== 1 || strpbrk( (string) key( $nodes ), '[,' ) !== false ) {
        return "slurm.conf has " . ( $nodes ? 'the nodes ' . implode( ', ', array_keys( $nodes ) ) : 'no NodeName line' )
             . "; for a Slurm of several nodes, use us3lims-roles' upgrade-slurm-playbook.yml, which changes every node alike";
    }
    if ( !preg_match( '/^CR_(Core|CPU|Socket)(_Memory)?$/i', $select ) ) {
        return "SelectTypeParameters=" . ( $select === '' ? '(not set)' : $select ) . ": set CR_Core, CR_CPU or CR_Socket first";
    }
    if ( !$on ) {
        return [ 'slurm'  => [ [ 'SelectTypeParameters' => preg_replace( '/_Memory$/i', '', $select ) ], [], [ 'DefMemPerCPU' ], [] ],
                 'cgroup' => [ 'ConstrainRAMSpace' => 'no', 'ConstrainSwapSpace' => 'no' ] ];
    }
    $task = (string) slurm_conf_value( $lines, 'TaskPlugin' );
    if ( !in_array( 'task/cgroup', array_map( 'trim', explode( ',', $task ) ), true ) ) {
        $task = ( $task === '' ? '' : "$task," ) . 'task/cgroup';
    }
    return [ 'slurm'  => [ [ 'ProctrackType' => 'proctrack/cgroup', 'TaskPlugin' => $task,
                             'SelectTypeParameters' => preg_match( '/_Memory$/i', $select ) ? $select : "{$select}_Memory",
                             'DefMemPerCPU' => (int) $def ],
                           [ 'TaskPlugin' => 'ProctrackType', 'DefMemPerCPU' => 'SelectTypeParameters' ],
                           [], [ (string) key( $nodes ) => (int) $real ] ],
             'cgroup' => [ 'ConstrainRAMSpace' => 'yes', 'ConstrainSwapSpace' => 'yes', 'AllowedSwapSpace' => '0' ] ];
}

## The tightest memory limit on the path of a probe job's memory cgroup ("limit=" bytes, empty when
## none), with SLURM_MEM_PER_CPU: Slurm sets the limit on the job and step cgroups, and the task cgroup
## the job runs in (newer Slurm) has none of its own. The probe us3lims-roles' upgrade-lims-slurm runs.
function slurm_probe_script() {
    return <<<'SH'
#!/bin/bash
m=$(awk -F: '$2 ~ /(^|,)memory(,|$)/ {print $3}' /proc/self/cgroup)
if [ -n "$m" ]; then
  root=/sys/fs/cgroup/memory; file=memory.limit_in_bytes
else
  m=$(awk -F: '$1 == "0" && $2 == "" {print $3}' /proc/self/cgroup)
  root=/sys/fs/cgroup; file=memory.max
fi
echo "node=$SLURMD_NODENAME mem_per_cpu=${SLURM_MEM_PER_CPU:-} memcg=$m"
limit=; levels=; p=$m
while [ -n "$p" ]; do
  v=$(cat "$root$p/$file" 2>/dev/null)
  levels="$levels $p=${v:-none}"
  case "$v" in
    ''|max) ;;
    *) if [ -z "$limit" ] || [ "$v" -lt "$limit" ]; then limit=$v; fi ;;
  esac
  [ "$p" = / ] && break
  p=$(dirname "$p")
done
echo "limit=$limit"
echo "levels:$levels"
SH;
}

## Whether a probe's output shows what $on asks for: on, a limit that is a whole number of
## DefMemPerCPU $def MB and at most RealMemory $real MB, with SLURM_MEM_PER_CPU = $def; off, no
## SLURM_MEM_PER_CPU and no limit below the host's memory $memory MB. '' when it does, else why not. Pure.
function slurm_probe_problem( $output, $on, $real, $def, $memory ) {
    $limit = preg_match( '/^limit=(\d*)$/m', (string) $output, $m ) ? $m[ 1 ] : null;
    $mpc   = preg_match( '/mem_per_cpu=(\d*)/', (string) $output, $p ) ? $p[ 1 ] : null;
    if ( $limit === null || $mpc === null ) {
        return "the probe printed no limit: " . trim( (string) $output );
    }
    if ( $on ) {
        $unit = (int) $def * 1048576;
        return (int) $mpc === (int) $def && $limit !== '' && (float) $limit > 0 && fmod( (float) $limit, $unit ) == 0
               && (float) $limit <= (float) $real * 1048576
            ? '' : "the probe job was not held to DefMemPerCPU $def MB (mem_per_cpu=$mpc, limit=$limit bytes)";
    }
    return $mpc === '' && ( $limit === '' || (float) $limit > (float) $memory * 1048576 )
        ? '' : "the probe job still had a memory limit (mem_per_cpu=$mpc, limit=$limit bytes)";
}

## Restart slurmctld, wait for it, restart slurmd and wait for the node to take jobs. '' or why not.
function slurm_restart() {
    list( , $err, $rc ) = capture( 'systemctl restart slurmctld' );
    if ( $rc !== 0 ) {
        return "systemctl restart slurmctld failed: $err";
    }
    for ( $t = 0; $t < 30 && strpos( capture( 'scontrol ping' )[ 0 ], 'UP' ) === false; $t++ ) {
        sleep( 2 );
    }
    if ( strpos( capture( 'scontrol ping' )[ 0 ], 'UP' ) === false ) {
        return "slurmctld did not come up within a minute";
    }
    list( , $err, $rc ) = capture( 'systemctl restart slurmd' );
    if ( $rc !== 0 ) {
        return "systemctl restart slurmd failed: $err";
    }
    for ( $t = 0; $t < 30; $t++ ) {
        $node  = slurm_records( capture( 'scontrol show node -o' )[ 0 ] )[ 0 ] ?? [];
        $state = strtoupper( (string) ( $node[ 'State' ] ?? '' ) );
        if ( $state !== '' && !preg_match( '/DOWN|INVAL|DRAIN|NOT_RESPONDING|UNKNOWN/', $state ) ) {
            return '';
        }
        sleep( 2 );
    }
    return "the node did not come back after slurmd restarted (State=" . ( $state ?? '?' ) . ")";
}

## Run the probe as a one-task job and return its output, or null with $why.
function slurm_run_probe( $dir, &$why = null ) {
    file_put_contents( "$dir/probe.sh", slurm_probe_script() );
    chmod( "$dir/probe.sh", 0700 );   ## root submits it, from root's own backup directory
    list( $id, $err, $rc ) = capture( 'sbatch --parsable -N 1 -n 1 -J uslims-clusters-probe -o '
                                      . escapeshellarg( "$dir/probe.out" ) . ' ' . escapeshellarg( "$dir/probe.sh" ) );
    $id = trim( explode( ';', trim( $id ) )[ 0 ] );
    if ( $rc !== 0 || !ctype_digit( $id ) ) {
        $why = "sbatch refused the probe job: " . ( $err !== '' ? $err : $id );
        return null;
    }
    for ( $t = 0; $t < 60; $t++ ) {
        $state = preg_match( '/JobState=(\S+)/', capture( 'scontrol -o show job ' . $id )[ 0 ], $m ) ? $m[ 1 ] : '';
        if ( $state !== '' && !in_array( $state, [ 'PENDING', 'RUNNING', 'CONFIGURING', 'COMPLETING' ], true ) ) {
            break;
        }
        sleep( 2 );
    }
    if ( $state !== 'COMPLETED' ) {
        $why = "probe job $id ended " . ( $state === '' ? 'with no state' : $state );
        return null;
    }
    $why = '';
    return (string) @file_get_contents( "$dir/probe.out" );
}

## The recommendation for this host as numbers, from host_memory_facts(): recommended_slurm_memory()'s
## values and 'memory' (MB), or null when the host's memory and CPUs are unknown.
function host_recommended_slurm_memory() {
    $f = host_memory_facts();
    if ( $f[ 'memory' ] <= 0 || $f[ 'cpus' ] <= 0 ) {
        return null;
    }
    return recommended_slurm_memory( $f[ 'memory' ], $f[ 'cpus' ], mariadb_help_values( $f[ 'help' ] ), $f[ 'rss' ] )
           + [ 'memory' => $f[ 'memory' ] ];
}

## Whether this host's cgroups let Slurm limit memory: cgroup v1 with its memory and freezer
## controllers, or cgroup v2 and Slurm's cgroup_v2 plugin in $plugin_dir. '' or why not.
function slurm_cgroup_problem( $plugin_dir ) {
    $fs = trim( capture( 'stat -fc %T /sys/fs/cgroup' )[ 0 ] );
    if ( $fs === 'tmpfs' ) {
        $missing = array_filter( [ '/sys/fs/cgroup/memory', '/sys/fs/cgroup/freezer' ], function ( $d ) { return !is_dir( $d ); } );
        return $missing ? "cgroup v1 without " . implode( ', ', $missing ) : '';
    }
    if ( $fs === 'cgroup2fs' ) {
        return is_file( "$plugin_dir/cgroup_v2.so" ) ? '' : "cgroup v2, and no $plugin_dir/cgroup_v2.so: Slurm must be built with cgroup v2 support (rpmbuild --with cgroupv2, dbus-devel)";
    }
    return "/sys/fs/cgroup is $fs, neither cgroup v1 nor v2";
}

## --slurm-memory-on / --slurm-memory-off: show the changes, and with --apply make them, restart Slurm,
## check with a probe job, and put everything back if that fails. Exits.
function run_slurm_memory_switch( $on, $real, $def, $apply, $us3lims, $argv ) {
    $what = $on ? 'on' : 'off';
    list( $cfg_text, $cfg_err, $cfg_rc ) = capture( 'scontrol show config' );
    if ( $cfg_rc !== 0 ) {
        error_exit( "no local Slurm answered: scontrol show config: " . ( $cfg_err !== '' ? $cfg_err : "exit $cfg_rc" ) );
    }
    $config  = slurm_config_values( $cfg_text );
    $conf    = $config[ 'SLURM_CONF' ] ?? '/etc/slurm/slurm.conf';
    $cg_conf = dirname( $conf ) . '/cgroup.conf';
    $text    = @file_get_contents( $conf );
    if ( $text === false ) {
        error_exit( "cannot read $conf" );
    }
    $cg_text = is_file( $cg_conf ) ? (string) @file_get_contents( $cg_conf ) : '';
    if ( trim( capture( 'systemctl is-active slurmctld' )[ 0 ] ) !== 'active' ) {
        error_exit( "slurmctld does not run on this host; this changes a Slurm of one node whose controller is here" );
    }
    $memory = 0;
    if ( $on ) {
        $rec = host_recommended_slurm_memory();
        if ( $rec === null ) {
            error_exit( "slurmd -C tells no memory and CPUs for this host" );
        }
        $memory = $rec[ 'memory' ];
        $real   = $real > 0 ? $real : $rec[ 'real' ];
        $def    = $def > 0 ? $def : $rec[ 'per_cpu' ];
        if ( $real <= 0 || $def <= 0 || $real > $memory || $def > $real ) {
            error_exit( "RealMemory $real MB and DefMemPerCPU $def MB: both above 0, RealMemory at most this host's $memory MB,"
                        . " and DefMemPerCPU at most RealMemory" );
        }
        $problem = slurm_cgroup_problem( $config[ 'PluginDir' ] ?? '/usr/lib64/slurm' );
        if ( $problem !== '' ) {
            error_exit( "Slurm can't limit memory here: $problem" );
        }
    } else {
        list( $c_out ) = capture( 'slurmd -C' );
        $memory = (int) ( slurm_records( $c_out )[ 0 ][ 'RealMemory' ] ?? 0 );
    }
    $edits = slurm_memory_edits( $text, $on, $real, $def );
    if ( is_string( $edits ) ) {
        error_exit( "cannot turn memory limits $what: $edits" );
    }
    list( $set, $after, $comment, $nodes ) = $edits[ 'slurm' ];
    $changes = [];
    $new = slurm_conf_edited( $text, $set, $after, $comment, $nodes, "  # memory limits off (uslims_clusters.php)" );
    if ( $new !== $text ) {
        $changes[] = [ 'file' => $conf, 'old' => $text, 'new' => $new ];
    }
    $new_cg = slurm_conf_edited( $cg_text, $edits[ 'cgroup' ] );
    if ( $new_cg !== $cg_text ) {
        $changes[] = [ 'file' => $cg_conf, 'old' => $cg_text, 'new' => $new_cg, 'created' => !is_file( $cg_conf ) ];
    }
    if ( !$changes ) {
        echo "memory limits are already $what" . ( $on ? " with RealMemory $real MB and DefMemPerCPU $def MB" : '' ) . "; nothing to change\n";
        exit( 0 );
    }
    echo "memory limits $what" . ( $on ? ": RealMemory $real MB, DefMemPerCPU $def MB" : '' ) . "\n";
    foreach ( $changes as $change ) {
        echo "\n{$change['file']}" . ( !empty( $change[ 'created' ] ) ? ' (new)' : '' ) . "\n" . planned_change_diff( $change ) . "\n";
    }
    echo "\nthen: restart slurmctld and slurmd (refused while any job is queued or running) and run a one-task probe job\n";
    if ( !$apply ) {
        echo "\ndry run: nothing was changed; add --apply to make the changes above\n";
        exit( 0 );
    }

    if ( !function_exists( 'posix_geteuid' ) || posix_geteuid() !== 0 ) {
        error_exit( "turning memory limits $what restarts Slurm: run this as root; nothing was changed" );
    }
    ## An empty answer means an idle queue only when squeue succeeded: a controller that doesn't answer
    ## prints nothing too, and its queue is unknown (review on #73).
    list( $queue, $queue_err, $queue_rc ) = capture( 'squeue -h -o %i' );
    if ( $queue_rc !== 0 ) {
        error_exit( "could not read Slurm's queue (squeue exited $queue_rc" . ( trim( $queue_err ) !== '' ? ': ' . trim( $queue_err ) : '' )
                    . "), so whether jobs are queued or running is unknown; nothing was changed" );
    }
    if ( trim( $queue ) !== '' ) {
        error_exit( "Slurm has jobs queued or running (" . implode( ' ', preg_split( '/\s+/', trim( $queue ) ) )
                    . "); turn memory limits $what when none is; nothing was changed" );
    }
    backup_dir_init( "$us3lims/etc/uslims_clusters-backup" );
    global $util_backup_dir;
    chmod( $util_backup_dir, 0700 );
    $log = "$util_backup_dir/uslims_clusters.log";
    file_put_contents( $log, gmdate( 'Y-m-d H:i:s' ) . " UTC, run by root: " . implode( ' ', array_map( 'escapeshellarg', $argv ) ) . "\n" );
    $restore = function () use ( $changes, $util_backup_dir ) {
        foreach ( $changes as $n => $change ) {
            if ( !empty( $change[ 'created' ] ) ) {
                @unlink( $change[ 'file' ] );
            } else {
                copy( "$util_backup_dir/" . ( $n + 1 ) . '-' . basename( $change[ 'file' ] ), $change[ 'file' ] );
            }
        }
        $again = slurm_restart();
        return $again === '' ? "both files are back as they were, and Slurm runs with them"
                             : "both files are back as they were, but Slurm did not restart with them: $again";
    };
    foreach ( $changes as $n => $change ) {
        $saved = "$util_backup_dir/" . ( $n + 1 ) . '-' . basename( $change[ 'file' ] );
        if ( empty( $change[ 'created' ] ) && !copy( $change[ 'file' ], $saved ) ) {
            error_exit( "could not back up {$change['file']}; nothing was changed" );
        }
        if ( empty( $change[ 'created' ] ) ) {
            chmod( $saved, 0600 );
        }
        if ( file_put_contents( $change[ 'file' ], $change[ 'new' ], LOCK_EX ) === false ) {
            error_exit( "could not write {$change['file']}; " . $restore() );
        }
        if ( !empty( $change[ 'created' ] ) ) {
            ## Readable by all, as slurm.conf is and us3lims-roles' config-lims-slurm makes it: slurmctld
            ## runs as SlurmUser and reads it.
            chmod( $change[ 'file' ], 0644 );   // NOSONAR: a Slurm config file, read by SlurmUser; holds no secret
        }
        file_put_contents( $log, "{$change['file']}: memory limits $what; "
                                 . ( empty( $change[ 'created' ] ) ? "original in $saved" : 'new file' ) . "\n", FILE_APPEND );
    }
    $why = slurm_restart();
    if ( $why === '' ) {
        $after = slurm_memory_state( slurm_config_values( capture( 'scontrol show config' )[ 0 ] ),
                                     slurm_records( capture( 'scontrol show node -o' )[ 0 ] ) );
        if ( $after[ 'on' ] !== $on ) {
            $why = "Slurm still reads memory limits " . ( $on ? 'off: ' . implode( '; ', $after[ 'missing' ] ) : 'on' );
        }
    }
    if ( $why === '' ) {
        $output = slurm_run_probe( $util_backup_dir, $why );
        if ( $output !== null ) {
            $why = slurm_probe_problem( $output, $on, $real, $def, $memory );
            file_put_contents( $log, "probe: " . str_replace( "\n", '; ', trim( $output ) ) . "\n", FILE_APPEND );
        }
    }
    if ( $why !== '' ) {
        file_put_contents( $log, "failed: $why\n", FILE_APPEND );
        error_exit( "memory limits $what did not work: $why\n" . $restore() . "\nlog: $log" );
    }
    file_put_contents( $log, "memory limits $what, Slurm restarted, probe as expected\n", FILE_APPEND );
    echo "done: memory limits are $what" . ( $on ? " (RealMemory $real MB, DefMemPerCPU $def MB)" : '' )
       . "; Slurm restarted and a probe job " . ( $on ? "was held to $def MB per CPU" : "had no memory limit" ) . "\n"
       . "backups and log: $util_backup_dir\n";
    exit( 0 );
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

## Each database's docroot is uslims3/<dbname>, once the instance inventory finds its config resolves to it.
$inventory = lims_instance_inventory( $wwwpath, exec( 'ls -d ~us3' ), $use_config_file );
foreach ( $inventory[ 'errors' ] as $error ) {
    echo "instance inventory: $error\n";
}
$instance_dir = $inventory[ 'dirs' ];

foreach ( $use_dbs as $use_db ) {
    echoline( '-', $flen );
    echo "dbinst: $use_db\n";
    if ( !isset( $instance_dir[ $use_db ] ) ) {
        echo "no config under $wwwpath/uslims3/$use_db names $use_db; not checked\n";
        continue;
    }
    check_db_config( $use_db, $instance_dir[ $use_db ] );
    if ( strlen( $errors ) ) {
        echo $errors;
        $errors = '';
    }
}

echoline( '=', $flen );
