# Sourced after creating the VERSION-only SQL repo in the disposable host.
# Without SQL, step 0 stops here. With the release SQL it must get to gridctl.
expected_error="Incomplete us3_sql checkout"
if [ -f /us3_sql/us3_row_version_tables.tsv ]; then
    (
        cd /home/us3/lims/database/sql || exit 1
        cp /us3_sql/*.sql /us3_sql/us3_row_version_tables.tsv . &&
            git add -f -- *.sql us3_row_version_tables.tsv && git commit -qm schema
    ) || exit 1
    expected_error="gridctl is not the 4.3.0 contract"
fi
