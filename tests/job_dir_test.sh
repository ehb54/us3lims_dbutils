#!/bin/bash
# Run by tests/run.sh inside a test container. uslims_jobs.php --getrundir, --getrun and --copyrun
# take a request's run directory from the last "cd" line of its job script (HPCAnalysisResult.jobfile)
# through utility.php's job_dir_from_script(): a remote job runs in
# <workdir>/ultrascan/<submitting host>/<database>-<request> (ultrascan-tickets#1422).
set -u
php -d error_reporting=E_ALL -d display_errors=1 -r '
require "/repo/utility.php";
$fail = 0; $n = 0;
function check( $what, $got, $want ) {
    global $fail, $n; $n++;
    if ( $got === $want ) { echo "ok   $what\n"; return; }
    $fail++; echo "FAIL $what: got " . var_export( $got, true ) . ", want " . var_export( $want, true ) . "\n";
}
$dir = "/anvil/projects/x-test/us3/ultrascan/lims.example.org/uslims3_Demo-000042";
check( "the last cd line, after env_script_lines that cd elsewhere",
       job_dir_from_script( "#!/bin/bash\n#SBATCH -o $dir/stdout\nmodule purge\ncd /tmp\n\ncd $dir\n\nmpirun -n 8 us_mpi_analysis x.tar\n" ), $dir );
check( "a script with no cd line", job_dir_from_script( "#!/bin/bash\nmpirun x\n" ), null );
check( "no script (null jobfile)", job_dir_from_script( null ), null );
check( "a relative workdir", job_dir_from_script( "cd us3/work/uslims3_Demo-000001\n" ), "us3/work/uslims3_Demo-000001" );
check( "a cd with characters submission refuses", job_dir_from_script( "cd \x27/a b/c\x27\n" ), null );
check( "a CRLF line is not taken as part of the path", job_dir_from_script( "cd /a/b\r\n" ), null );
check( "the test-copy host, lowercased", test_copy_host( " Host-A.Example.org " ), "host-a.example.org" );
check( "no test-copy host while \$host_name is the template\x27s placeholder", test_copy_host( "CHANGE-ME.example.org" ), "" );
check( "no test-copy host for an unset \$host_name", test_copy_host( null ), "" );
check( "no test-copy host for a name with a path in it", test_copy_host( "a.org/../b" ), "" );
echo "job_dir_test: $n checks, $fail failed\n";
exit( $fail ? 1 : 0 );
'
