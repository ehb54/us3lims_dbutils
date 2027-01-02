# Sourced after creating the VERSION-only SQL repo in the disposable host.
# Without SQL, step 0 stops here. With the release SQL it must get to gridctl.
expected_error="Incomplete us3_sql checkout"
if [ -f /us3_sql/us3_row_version_tables.tsv ] && [ -f /us3_sql/tools/web_runtime_grants.sh ]; then
    (
        cd /home/us3/lims/database/sql || exit 1
        mkdir -p tools && cp /us3_sql/tools/web_runtime_grants.sh tools/ &&
            cp /us3_sql/*.sql /us3_sql/us3_row_version_tables.tsv . &&
            git add -f -- tools/web_runtime_grants.sh *.sql us3_row_version_tables.tsv && git commit -qm schema
    ) || exit 1
    expected_error="gridctl is not the 4.3.0 contract"
fi
