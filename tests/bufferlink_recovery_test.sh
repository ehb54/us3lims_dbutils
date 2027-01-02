#!/bin/bash
# Opt-in with the bundled undrop c_parser built for the test container.
# Use a separate scratch database and real exported InnoDB files.
set -eu
[ -f /.dockerenv ] || [ -f /run/.containerenv ] || exit 2
[ -x /parsers/c_parser ] || exit 2
work=$(mktemp -d)
cd "$work"
mkdir undrop-for-innodb
cp /parsers/c_parser undrop-for-innodb/
echo '<?php $dbhost="127.0.0.1"; $user="root"; $passwd="";' >db_config.php
touch my.cnf
chmod 600 my.cnf db_config.php
sql() { mysql --no-defaults -S /var/tmp/source.sock -u root -N -e "$1"; }
sql 'CREATE DATABASE uslims3_recovery'
trap 'sql "DROP DATABASE uslims3_recovery"' EXIT
for layout in legacy versioned; do
    extra=''
    if [ "$layout" = versioned ]; then
        extra=', rowVersion BIGINT UNSIGNED NOT NULL DEFAULT 0, rowUpdatedAt TIMESTAMP NULL DEFAULT NULL, rowUpdatedBy INT NULL, rowUpdatedVia VARCHAR(64) NULL'
    fi
    sql "USE uslims3_recovery; DROP TABLE IF EXISTS bufferLink;
         CREATE TABLE bufferLink (bufferID INT NOT NULL, bufferComponentID INT NOT NULL, concentration FLOAT NULL
           $extra, KEY(bufferID), KEY(bufferComponentID)) ENGINE=InnoDB;
         INSERT INTO bufferLink(bufferID,bufferComponentID,concentration) VALUES (5,6,0.25)"
    if [ "$layout" = versioned ]; then
        sql "UPDATE uslims3_recovery.bufferLink SET rowVersion=43,rowUpdatedAt=NOW(),rowUpdatedVia='desktop',rowUpdatedBy=2"
    fi
    mkdir -p "mariadb-binary-backup-$layout/uslims3_recovery"
    # Keep the table flushed during the copy.
    mysql --no-defaults -S /var/tmp/source.sock -u root <<SQL
FLUSH TABLES uslims3_recovery.bufferLink FOR EXPORT;
system cp /var/tmp/source/uslims3_recovery/bufferLink.* mariadb-binary-backup-$layout/uslims3_recovery/
UNLOCK TABLES;
SQL
    sql "TRUNCATE uslims3_recovery.bufferLink"
    if [ "$layout" = legacy ]; then
        sql "ALTER TABLE uslims3_recovery.bufferLink ADD rowVersion BIGINT UNSIGNED NOT NULL DEFAULT 0,
             ADD rowUpdatedAt TIMESTAMP NULL DEFAULT NULL, ADD rowUpdatedBy INT NULL, ADD rowUpdatedVia VARCHAR(64) NULL"
    fi
    php /repo/uslims_bufferlink_recover.php --update --db uslims3_recovery db_config.php
    test "$(sql 'SELECT COUNT(*) FROM uslims3_recovery.bufferLink WHERE bufferID=5 AND bufferComponentID=6 AND concentration=0.25 AND rowVersion=0')" = 1
    mv "mariadb-binary-backup-$layout" "processed-$layout"
    echo "ok   recovered $layout bufferLink into the upgraded table"
done
