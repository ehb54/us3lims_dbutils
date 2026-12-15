#!/bin/bash
# Regression tests for the GRANTS export (grants_export.php), the instance grants
# (instance_grants.php), uslims_upgrade.php's --apply log, uslims_permissions.php --gfac-grants,
# uslims_git_info.php's checkout ownership, uslims_clusters.php (reports and edits),
# uslims_upgrade.php's dispatch heartbeat cron line and its --cron-off and --cron-on,
# uslims_jobs.php's run directory, the character set conversion (charset.php, uslims_charset.php),
# and uslims_db_binary_backup.php's progress (progress.php), in throwaway containers:
#   el8:  OL8,  MariaDB 10.3,  PHP 7.4
#   el10: OL10, MariaDB 10.11, PHP 8.3
# usage: tests/run.sh [el8|el10]...      (default: both)
# ENGINE=docker|podman picks the container engine (default: docker if installed, else podman).
# Exits non-zero if any test fails.
set -u
cd "$(dirname "$0")/.."
ENGINE=${ENGINE:-$(command -v docker >/dev/null 2>&1 && echo docker || echo podman)}
[ $# -gt 0 ] || set -- el8 el10
rc=0
# The character set test (tests/charset_test.php) needs us3_sql with the standard (US3_SQL_DIR, default the
# stack's checkout) and a latin1 one (US3_SQL_BASE_REF in that checkout). The default base is us3_sql's last
# latin1 commit: main just before ehb54/us3_sql#62 made it utf8mb4 (dfa9746, us3_sql 96a3028^1).
US3_SQL_DIR=${US3_SQL_DIR:-$PWD/../../../../../docker/mariadb/sql}
US3_SQL_LATIN1_REF=dfa97464722758fa279a17d5a0badf1daf3c4b1a
SQL_MOUNTS=()
if [ -f "$US3_SQL_DIR/us3.sql" ]; then
    base=$(mktemp -d)
    trap 'rm -rf "$base"' EXIT
    # A base that can't be had (a shallow or older clone lacks the pinned commit) stops the run before any test:
    # charset_test.php would otherwise be skipped and the suite still say "all passed".
    ref=${US3_SQL_BASE_REF:-$US3_SQL_LATIN1_REF}
    if ! git -C "$US3_SQL_DIR" archive "$ref" > "$base/.base.tar" || ! tar -x -C "$base" -f "$base/.base.tar" || [ ! -f "$base/us3.sql" ]; then
        echo "FAIL: no us3.sql at $ref in the us3_sql checkout $US3_SQL_DIR, for tests/charset_test.php's latin1 base."
        echo "      Fetch it there: git -C $US3_SQL_DIR fetch origin $ref (a shallow clone: git -C $US3_SQL_DIR fetch --unshallow),"
        echo "      or set US3_SQL_BASE_REF to another latin1 us3_sql commit there."
        exit 1
    fi
    rm -f "$base/.base.tar"
    chmod -R a+rX "$base"
    SQL_MOUNTS=(-v "$(cd "$US3_SQL_DIR" && pwd)":/us3_sql:ro -v "$base":/us3_sql_base:ro)
else
    echo "note: no us3_sql at $US3_SQL_DIR; tests/charset_test.php is skipped"
fi
for p in "$@"; do
    [ -f tests/containers/$p/Containerfile ] || { echo "unknown platform '$p' (el8, el10)"; exit 2; }
    img=us3lims-dbutils-tests:$p
    echo "== $p: building $img"
    if ! $ENGINE build -q -t $img -f tests/containers/$p/Containerfile tests/containers/$p > /dev/null; then
        echo "FAIL $p: image build"; rc=1; continue
    fi
    $ENGINE run --rm --security-opt label=disable -v "$PWD":/repo:ro "${SQL_MOUNTS[@]}" $img bash /repo/tests/in-container.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/upgrade_log_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/gfac_grants_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/git_info_owner_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/clusters_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/clusters_edit_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/clusters_slurm_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/upgrade_heartbeat_cron_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/upgrade_cron_modes_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable -v "$PWD":/repo:ro $img bash /repo/tests/job_dir_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/jobs_getrun_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/binary_backup_progress_test.sh || rc=1
done
[ $rc = 0 ] && echo "all passed" || echo "FAILURES"
exit $rc
