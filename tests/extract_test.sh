#!/bin/bash
# Run by tests/run.sh inside a test container, as the image's user (mysql). Tests uslims_extract.php:
# sources built from three us3_sql releases (release-2023-Q4, release-2026-Q3, main), each exported
# and imported into a newly created main instance on the same server, so rows compare exactly.
# Needs network access to clone us3_sql (public). US3_SQL_URL overrides the clone source.
set -u
D=/var/tmp/extract
rm -rf $D && mkdir -p $D || exit 1
BIN=$(ls /usr/libexec/mariadbd /usr/libexec/mysqld 2>/dev/null | head -1)
INIT=$(command -v mariadb-install-db || command -v mysql_install_db)
INIT_OPTS=""
$INIT --help 2>/dev/null | grep -q auth-root-authentication-method && INIT_OPTS="--auth-root-authentication-method=normal"
$INIT $INIT_OPTS --datadir=$D/db > $D/init.log 2>&1 || { echo "FAIL extract: init"; tail $D/init.log; exit 1; }
# A server zone that is not UTC, so people_audit's conversion shows.
$BIN --no-defaults --datadir=$D/db --socket=$D/db.sock --port=3306 --bind-address=127.0.0.1 \
     --skip-name-resolve --default-time-zone='+05:00' --max-allowed-packet=256M --log-error=$D/db.err &
SERVER=$!
trap 'kill $SERVER 2>/dev/null; wait $SERVER 2>/dev/null' EXIT
for i in $(seq 1 60); do
    mysql --no-defaults -S $D/db.sock -u root -e 'SELECT 1' > /dev/null 2>&1 && break
    sleep 1
done
mysql --no-defaults -S $D/db.sock -u root -e "
    CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED BY 'xpw';
    ALTER USER 'root'@'127.0.0.1' IDENTIFIED BY 'xpw';
    GRANT ALL ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;
    CREATE DATABASE gfac;
    CREATE TABLE gfac.analysis ( id INT AUTO_INCREMENT PRIMARY KEY, gfacID VARCHAR(80), us3_db VARCHAR(32),
                                 HPCAnalysisRequestID INT, autoflowAnalysisID INT, status VARCHAR(20) );" \
    || { echo "FAIL extract: server setup"; exit 1; }

# us3_sql at the three pinned commits
git clone -q ${US3_SQL_URL:-https://github.com/ehb54/us3_sql.git} $D/us3_sql || { echo "FAIL extract: clone us3_sql"; exit 1; }
for pair in old:582abde q3:6d3681e main:e852b9b; do
    mkdir -p $D/sql-${pair%%:*}
    git -C $D/us3_sql archive ${pair#*:} | tar x -C $D/sql-${pair%%:*} || { echo "FAIL extract: us3_sql ${pair#*:}"; exit 1; }
done

# a writable copy of dbutils, configured for this server
cp -R /repo $D/dbutils || exit 1
cat > $D/dbutils/db_config.php <<'PHP'
<?php
$dbhost = '127.0.0.1';
$user   = 'root';
$passwd = 'xpw';
PHP
printf '[client]\nhost=127.0.0.1\nport=3306\npassword=xpw\nmax_allowed_packet=256M\n' > $D/dbutils/my.cnf
chmod 600 $D/dbutils/db_config.php $D/dbutils/my.cnf
echo "MariaDB $(mysql --no-defaults -S $D/db.sock -u root -N -B -e 'SELECT VERSION()'), PHP $(php -r 'echo PHP_VERSION;')"
EXTRACT_DIR=$D php $D/dbutils/tests/extract_test.php
