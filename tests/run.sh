#!/bin/bash
# Regression tests for the GRANTS export (grants_export.php), the instance grants
# (instance_grants.php), uslims_upgrade.php's --apply log, uslims_permissions.php --gfac-grants and --time-zone-grants,
# uslims_git_info.php's checkout ownership, uslims_clusters.php (reports and edits),
# uslims_upgrade.php's dispatch heartbeat cron line and its --cron-off and --cron-on,
# uslims_jobs.php's run directory, the instance inventory (utility.php's lims_instance_inventory() and the
# tools that use it), the character set conversion (charset.php, uslims_charset.php),
# uslims_db_binary_backup.php's progress (progress.php), dbupgrade stage2's --skip-db end to end, dbupgrade's
# stage1 and stage2 progress (progress_db.php), uslims_upgrade.php's step 1 claims and processes and step 4
# host keys, uslims_charset.php --server-default, uslims_git_info.php --checkout-in-place, and the backups of
# credential files in the web root (uslims_webroot_backups.php, uslims_upgrade.php steps 7 and 10), and
# uslims_runtime_advisory.php, in
# throwaway containers:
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
# The character set test (tests/charset_test.php) and the dbupgrade progress test need us3_sql with the standard
# (US3_SQL_DIR, default the stack's checkout) and a latin1 one (US3_SQL_BASE_REF in that checkout). The default
# base is us3_sql's last latin1 commit: main just before ehb54/us3_sql#62 made it utf8mb4 (dfa9746, us3_sql
# 96a3028^1). The stage2 --skip-db test (tests/stage2_skip_db_test.sh) needs the previous release's too
# (US3_SQL_PREV_REF, default origin/release-2026-Q3). The dbupgrade progress test compares the stages with the
# base's (BASE_REF in this repo's git, default the revision before the one that added progress_db.php).
US3_SQL_DIR=${US3_SQL_DIR:-$PWD/../../../../../docker/mariadb/sql}
US3_SQL_LATIN1_REF=dfa97464722758fa279a17d5a0badf1daf3c4b1a
SQL_MOUNTS=()
if [ -f "$US3_SQL_DIR/us3.sql" ]; then
    base=$(mktemp -d)
    prev=$(mktemp -d)
    rv_base=$(mktemp -d)
    trap 'rm -rf "$base" "$prev" "$rv_base"' EXIT
    # extract_sql ref dir [hint...]: that ref of the us3_sql checkout into dir. A ref that cannot be archived, or one
    # without us3.sql (a shallow or older clone lacks the pinned base), stops here, with the hint's lines: otherwise the
    # tests that need it would see no us3_sql and skip, and the run would pass.
    extract_sql() {
        if ! ( set -o pipefail; git -C "$US3_SQL_DIR" archive "$1" | tar -x -C "$2" ) || [ ! -f "$2/us3.sql" ]; then
            echo "FAIL setup: no us3.sql from '$1' in $US3_SQL_DIR"
            shift 2
            for line in "$@"; do echo "      $line"; done
            exit 1
        fi
    }
    ref=${US3_SQL_BASE_REF:-$US3_SQL_LATIN1_REF}
    extract_sql "$ref" "$base" "tests/charset_test.php's latin1 base. Fetch it there: git -C $US3_SQL_DIR fetch origin $ref" \
        "(a shallow clone: git -C $US3_SQL_DIR fetch --unshallow), or set US3_SQL_BASE_REF to another latin1 us3_sql commit there."
    extract_sql "${US3_SQL_PREV_REF:-origin/release-2026-Q3}" "$prev"
    chmod -R a+rX "$base" "$prev"
    SQL_MOUNTS=(-v "$(cd "$US3_SQL_DIR" && pwd)":/us3_sql:ro -v "$base":/us3_sql_base:ro -v "$prev":/us3_sql_prev:ro)
    if [ -f "$US3_SQL_DIR/us3_row_version_tables.tsv" ]; then
        # SQL main with co-sedimenting buffers, before the row-version migration.
        extract_sql "${US3_SQL_ROW_BASE_REF:-09db803467d8ad56f6b77dcb583d2611470904db}" "$rv_base"
        chmod -R a+rX "$rv_base"
        SQL_MOUNTS+=(-v "$rv_base":/us3_sql_row_base:ro)
    fi
else
    echo "note: no us3_sql at $US3_SQL_DIR; tests/charset_test.php, tests/stage2_skip_db_test.sh and tests/dbupgrade_progress_test.sh are skipped"
fi
# The runtime advisory test (tests/runtime_advisory_test.sh) needs a common checkout with class/prediction
# (COMMON_DIR, default the stack's common beside this checkout).
COMMON_DIR=${COMMON_DIR:-$PWD/../common}
COMMON_MOUNTS=()
if [ -f "$COMMON_DIR/class/prediction/runtime_model.php" ]; then
    COMMON_MOUNTS=(-v "$(cd "$COMMON_DIR" && pwd)":/common:ro)
else
    echo "note: no common with class/prediction at $COMMON_DIR; tests/runtime_advisory_test.sh is skipped"
fi
for p in "$@"; do
    [ -f tests/containers/$p/Containerfile ] || { echo "unknown platform '$p' (el8, el10)"; exit 2; }
    img=us3lims-dbutils-tests:$p
    echo "== $p: building $img"
    if ! $ENGINE build -q -t $img -f tests/containers/$p/Containerfile tests/containers/$p > /dev/null; then
        echo "FAIL $p: image build"; rc=1; continue
    fi
    $ENGINE run --rm --security-opt label=disable -v "$PWD":/repo:ro "${SQL_MOUNTS[@]}" $img bash /repo/tests/in-container.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro "${SQL_MOUNTS[@]}" $img bash /repo/tests/upgrade_log_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/gfac_grants_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro "${SQL_MOUNTS[@]}" $img bash /repo/tests/time_zone_grants_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/git_info_owner_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/clusters_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/clusters_edit_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/clusters_slurm_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/upgrade_heartbeat_cron_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/upgrade_cron_modes_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable -v "$PWD":/repo:ro $img bash /repo/tests/job_dir_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/jobs_getrun_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/binary_backup_progress_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro "${SQL_MOUNTS[@]}" $img bash /repo/tests/stage2_skip_db_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -e BASE_REF="${BASE_REF:-}" -v "$PWD":/repo:ro "${SQL_MOUNTS[@]}" $img bash /repo/tests/dbupgrade_progress_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro "${SQL_MOUNTS[@]}" $img bash /repo/tests/inventory_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/upgrade_preflight_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/upgrade_ssh_keys_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/charset_server_default_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/git_info_checkout_in_place_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro $img bash /repo/tests/webroot_backups_test.sh || rc=1
    $ENGINE run --rm --security-opt label=disable --user root -v "$PWD":/repo:ro "${COMMON_MOUNTS[@]}" $img bash /repo/tests/runtime_advisory_test.sh || rc=1
done
[ $rc = 0 ] && echo "all passed" || echo "FAILURES"
exit $rc
