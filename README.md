# us3lims_dbutils

## In-place run reservation upgrade (#1567)

**Prerequisites.** Even `--check` stops at step 0 with SQL main until it contains
both us3_sql #49 and #55. When binary logging is enabled require
`binlog_format=ROW` globally and for writing sessions. Use this release’s stage1/stage2
or dbmigrate for rebuilds. Older loaders lack the import preflight. Incompatible data
can fail to load after the instance has already been dropped.

For an existing instance already on the pre-row-version schema (including the
co-sedimenting buffer changes) with the required character set, use the matching
us3_sql checkout containing #49 and #55. For this access release, also include the
access tables and grant tools from #59 on top of that schema. Check that each dbinst
loader supports the web and token settings before upgrading (dbinst #98). This path skips the stage1/stage2 rebuild
in step 7 below. Keep the host idle throughout the upgrade and follow the other
host prerequisites below. Keep the full rollback backup from step 5.

Before step 9, stop all writers and verify a recent backup. For a logical backup,
use the updated `uslims_daily_backup.php` after the last write. Preserve any earlier
backup with the same filename first. The upgrade checks the dump start marker,
since a dump can finish after a change it missed. A verified backup from
`uslims_db_binary_backup.php` also qualifies.

Run `php uslims_upgrade.php --check` as root. Resolve any reported problems before
running `php uslims_upgrade.php --apply`. Step 9 upgrades the schema and counters,
then loads routines and triggers. Let it perform that loading in order. It preserves
experiment 1 and existing investigator links. Both check and apply list shared run names by investigator and experiment
IDs. Resolve them before procedure loading. Older clients can silently use
velocity and hardware defaults for an ambiguous lookup. On rebuilt instances
the counter reset precedes completion markers. Keep writers stopped until
the first post-restore version is known to exceed the restored values.

After an interruption, keep writers stopped, correct the reported problem and
rerun the check and apply commands. Completed steps are recorded per instance.
To roll back, restore the full pre-upgrade backup and matching code together.
Cross-host moves and rebuilds are separate from this in-place procedure.

### Buffer link recovery

Use `uslims_bufferlink_recover.php` with the matching bufferLink.frm and
bufferLink.ibd from each backup. The bundled c_parser reads the clustered
index of 16 KiB file-per-table backups. Check the recovery preview before
using `--update`. Restore only the business columns, letting the destination
triggers assign versions.

## Upgrading a host

`uslims_upgrade.php` runs inside the usual upgrade sequence: check each checkout for local
changes with `uslims_git_info.php`, pull, build, follow the applicable in-place or rebuild path in step 7, then
validate. That sequence starts from an idle host with gfac.analysis empty. Steps 1 to 5 below
get the host there for this release, since its jobs have to finish under the code that
started them. What `uslims_upgrade.php` itself checks and fixes is under its own entry below.

How to run these steps: log in to the LIMS host with ssh as your own account, then run
`sudo -i` for a root login shell (`module` and the builds need one). Run every step from that
shell. Paste each code block whole at its prompt and wait for it to finish before the next; do
not save a block to a file and run it as a script. Where a step says to run a command as us3 or
as a checkout's owner, run it from the same shell with `sudo -u <account>`. Answer the prompts
the tools ask (the backup tool and stage2 ask y/n). The blocks call `command cp`, so root's
`cp -i` alias does not stop them.

1. Let any dispatch request settle first, with Resolve or Close on the dispatch dashboard for
   a held one: that needs the web server and services running. Then stop the web server (or
   otherwise block access), so nothing can write to any LIMS database while the upgrade runs.
   Take the gridctl services out of service too, so nothing is submitted while the code
   moves: `systemctl stop us3-listen`, then turn the LIMS cron lines off, from this repo's
   directory: `php uslims_upgrade.php --cron-off --apply`. It puts `#lims-upgrade#` in front of
   each live LIMS line in `/etc/crontab`, `/etc/cron.d` and us3's crontab, backing up each
   crontab first, and step 10 turns those lines back on. This repo is still on the release the
   host runs. On 4.2.0, whose `uslims_upgrade.php` doesn't have `--cron-off`, put the mark in
   front of each of those lines by hand this once (the us3lims-roles play's printed steps do it
   for `/etc/crontab` with `sed`).
   Every LIMS host runs gridctl through the us3-listen unit, and `uslims_upgrade.php` fails a host
   without it. Don't run `services.php stop` or `start` by hand: the unit stays marked active after a
   `services.php stop`, so a later `systemctl start us3-listen` does nothing.
2. Check each checkout for local changes as root: `php uslims_git_info.php` (`--diff-report`
   shows them). Before resolving them, record as root each checkout's commit, branch and local
   changes, staged and not, and this repo's `db_config.php`, which "Backing out a failed upgrade"
   puts back. `uslims_git_info.php` also reports any instance inventory problem that would stop
   `uslims_upgrade.php` (see "Instance discovery during upgrades" below). This finds the
   checkouts where `uslims_git_info.php` does, following symlinks as it does:

   ```
   mkdir -p ~us3/lims/etc/pre-upgrade-changes
   command cp ~us3/lims/database/utils/db_config.php ~us3/lims/etc/pre-upgrade-db_config.php
   find -L ~us3/lims/bin ~us3/lims/database ~us3/us3-nodb /opt/ultrascan3 /srv/www/htdocs \
       -name .git 2>/dev/null | while read -r g; do readlink -f "${g%/.git}"; done | sort -u |
     while read -r d; do
       p=~us3/lims/etc/pre-upgrade-changes/"$(echo "$d" | tr / _)"
       git -c safe.directory='*' -C "$d" diff --cached --binary > "$p.staged.diff"
       git -c safe.directory='*' -C "$d" diff --binary > "$p.diff"
       echo "$d $(git -c safe.directory='*' -C "$d" rev-parse HEAD) $(git -c safe.directory='*' -C "$d" branch --show-current)"
     done > ~us3/lims/etc/pre-upgrade-checkouts.txt
   ```

   Then resolve the local changes, as for any release, without hiding them in git, and leave none
   staged either: step 6's `--update-pull` refuses a checkout with unstaged edits, which
   `uslims_git_info.php` reports, and step 6's checkout stops at a staged change to a file the
   release changes.
3. Move this repo only to the new release, as us3: `git fetch`, `git checkout <release branch>`,
   then `git pull --ff-only`. This works from the release branch, another branch or a tag.
   Keep a copy of this README outside the checkout (`command cp README.md ~us3/lims/etc/upgrade-README.md`, since root's `cp` may be aliased to ask before overwriting):
   once a backout's step 2 has run, this repo is the old release's, which has no backout section.
4. Finish every job. `php uslims_jobs.php --busy` lists each one and what to do; repeat
   until it says idle. This has to come before gridctl and common move: this release's
   monitors don't run until `--apply` has converted `listen-config.php`, so the code that
   started the jobs has to finish them. If gridctl and common were already moved, check
   out the code that started the jobs in both, finish the jobs, and move them again. That is
   the release tag, or on a host that tracks `main`, the commit each checkout was on before
   the pull: `git reflog` in each lists it.
   `--busy` also names any instance whose name this release can't run; it stays busy until
   that instance is retired: `--busy` prints the commands (dump, then drop the database and
   its newus3.metadata row, then move its directory out of the web root).
5. Take a full backup of the whole database server (`uslims_db_binary_backup.php`, or your
   own backup process), now that the finished jobs are imported. "Backing out a failed
   upgrade" restores it; stage1's export below covers only the instances, not gfac or newus3.
6. Pull the rest to the new release and build, as for any release: common, every instance's
   dbinst, gridctl, webinfo, newinst and us3_sql, and the UltraScan checkouts. First set each
   repository's entry in this repo's `db_config.php` `$repo_branches` to its release branch:
   `uslims_git_info.php` reports against it and `--update-branch` checks it out (`--update-pull`
   pulls whatever is checked out), newinst clones new instances from it, and
   `uslims_upgrade.php` step 0 prints the commands that move a missed checkout to it. In each checkout, as its
   owner, `git fetch`, then `git checkout <its release branch>`; then, as root from
   a login shell (`sudo -i`, which the builds' `module` needs), `php uslims_git_info.php
   --update-pull all --update-pull-build` pulls each to its branch's head and builds. The code has to be in place before the next steps.
   Before stage2 or an in-place upgrade installs triggers, review the output of
   `mysql "$instance_db" < ~us3/lims/database/sql/tools/gmp_integrity_report.sql`
   with `instance_db` set to each production database name where the report is available. Keep writers stopped.

   For a rebuild, allow temporary space for one extra copy of the largest
   instance plus its indexes. Stage2 loads each stage1 dump into a temporary
   database, checks its content and references, then removes the temporary copy.
   If `_dbutils_rehearsal` already exists, stage2 stops. Check for a running
   upgrade and confirm who owns that database before clearing an interrupted
   rehearsal. Resolve any data errors and repeat the export before replacement.
   Stage1 and dbmigrate omit the source host's account and migration completion
   records. The destination records successful steps and verified grants itself.

7. **Skip this step for in-place row-version upgrades.** For rebuilds run dbupgrade's stage1 and stage2 (see dbupgrade below), from `dbupgrade/` as root with its
   `my.cnf`. Stage1 reads its `[mysqldump]` section and stage2 its `[client]` section; if
   `dbupgrade/my.cnf` doesn't exist yet, this creates it, mode 600, asking for MariaDB root's
   password:

   ```
   [ -e ~us3/lims/database/utils/dbupgrade/my.cnf ] || ( umask 077
     read -rsp 'MariaDB root password: ' pw; echo
     printf '[%s]\npassword=%s\nmax_allowed_packet=256M\n' mysqldump "$pw" client "$pw" \
       > ~us3/lims/database/utils/dbupgrade/my.cnf )
   ```

   If stage1 then stops at its mysqldump with "exit status '2'" (the error goes into its export
   file), or stage2 reports "Access denied", the password in that file is wrong: a mistyped one,
   or a blank line pasted after the block that `read` took as the password. Write it again: run
   `command rm ~us3/lims/database/utils/dbupgrade/my.cnf`, then paste the block alone.

   Then, in `dbupgrade/`, `php stage1_export_dbinsts.php <dbhost>`, then `php
   stage2_import_dbinsts.php <dbhost>`. Stage2 rebuilds every instance from the release's
   us3.sql, which is what puts each one on the release's schema: tables, columns, enum values
   and stored procedures. It also converts every instance to utf8mb4 ("Character set
   conversion" below).

   Both stage2 and dbmigrate stage3 restore the web, token issuer and token consumer
   accounts and test their logins against the destination database. If any setup or
   login fails, the importer lists the affected instances and exits with status 1.
   Keep the site offline, correct the reported problem and run step 9 with DBPW set.

   To leave an instance out of stage2, such as a development instance carrying a column from a
   us3_sql branch that is not merged (stage2 refuses its dump as "not in the imported schema",
   dropping nothing), put `--skip-db <instance>` before `<dbhost>`, once for each one;
   `--db <instance>` instead processes only the instances it names. Each name has to be a
   database on the server with its dump in the package. A skipped instance is left exactly as it
   is: not dropped, rebuilt or imported, and its newus3.metadata row and grants are not touched.
   It stays on its old schema and character set, with its double-encoded text unrepaired, until
   a later upgrade converts it. Stage2 names the skipped instances at its start and its end.
   Step 8's check passes with a skipped instance, since it counts only databases whose default is
   utf8mb4. Step 9 fails it when the release's us3.sql defines anything it lacks, and loads no
   stored procedures into it; `--apply` still makes its other step 9 changes there (people_audit
   to UTC, the dispatch tables) and every other change, then ends with exit 1 without printing
   its closing steps: do step 10, then run `sudo -u us3 php <gridctl>/cluster_status.php` once.
8. Convert the shared databases and switch the server's default character set, still with
   nothing serving. The pages choose no character set, so they connect with the server's
   default, which on an existing host is latin1: with that default they would read the
   converted instances' text as latin1 and store what is typed in them garbled. From this repo's
   directory, `php uslims_charset.php --convert-shared` lists what it would change in gfac,
   newus3, uslims3_global and us3_notice; `php uslims_charset.php --convert-shared --apply`
   converts them. Then set the server's default to utf8mb4 with utf8mb4_unicode_ci and restart
   MariaDB, as root: `php uslims_charset.php --server-default` shows the server's default now, the
   option files that set one, and the file it would write, `/etc/my.cnf.d/server-charset.cnf`;
   `php uslims_charset.php --server-default --apply` writes it, restarts MariaDB, waits for it and
   checks `@@character_set_server` and `@@collation_server`. It refuses, changing nothing, when an
   option file the server reads after that one sets another default (it names the file and line;
   a group for another MariaDB version, such as `[mariadb-10.3]` on 10.11, doesn't count), while
   another client runs a statement, or when that path is a symbolic link or anything else but a
   regular file; if the restart fails, it puts the file back as it was, with its
   owner and mode, and restarts MariaDB again. On a host the us3lims-roles play manages, also set
   `lims_db_charset_standard: true` for it, so the play keeps the same file.

   `uslims_upgrade.php` refuses, before its step 0 and changing nothing, while a database with
   utf8mb4 as its default is on a server whose default is not utf8mb4, or a converted instance
   is next to a shared database that is not converted.
9. `php uslims_upgrade.php --check` as root to see what it would do, then `--apply` to make
   the changes. Its step 9 refuses an instance that lacks anything us3.sql defines, naming
   stage1 and stage2: it adds only this release's own tables and columns in place. Row versions
   are among them: an instance stage2 rebuilt already has them, and any other gets them in place
   after a read-only preflight. The preflight wants a backup of the instance newer than its last
   change, so on a host that skips stage1 and stage2, take the backup in step 5 after stopping
   the writers, with `uslims_daily_backup.php` or `uslims_db_binary_backup.php`.
   Preflight reads the dump through its completion footer and checks the database
   name and decompression status. For binary backups it checks the completed
   verification manifest and the presence and sizes of listed files, including
   the instance. It does not repeat the binary checksum pass or test a restore.

   Where the gfac account lacks CREATE, ALTER or INDEX on gfac (a host built before 4.3.0 has only
   SELECT, INSERT, UPDATE and DELETE there), `--check` says so and names
   `php uslims_permissions.php --gfac-grants --gfac-grants-fix`. Root runs that here, then
   `--check` again. It reads MariaDB root from `db_config.php`, as uslims_permissions.php's
   other options do, and needs no PAM. With those privileges, `--apply` creates gfac's
   dispatch tables and adds gfac.analysis.HPCAnalysisRequestID itself. Step 9 loads the
   release's stored procedures with each instance's own account, which then defines them, and
   their timestamp2UTC() reads mysql.time_zone_name with its definer's privileges. Where that
   account can't read it, `--check` says so, `--apply` loads nothing there, and both name
   `php uslims_permissions.php --time-zone-grants --time-zone-grants-fix`; a host whose
   timestamp2UTC() already fails that way is reported too. Root runs that here as well, then
   `--check` again.

   When creating or refreshing web or token accounts, `--apply` needs MariaDB root's password in `DBPW` and fails that
   step without it. Set it without echoing it first, with `read -rsp 'MariaDB root password: ' DBPW; export DBPW`, and `unset DBPW` after `--apply`.

   On a host whose instances already have the web account, `--apply` also rewrites its grants as MariaDB root when this release changes them, so `DBPW` is needed there too.


10. Finish as `--apply` prints at its end: turn the LIMS cron lines back on with
    `php uslims_upgrade.php --cron-on --apply`. It turns on each line marked `#lims-upgrade#`, the
    dispatch heartbeat check `--apply` added among them, and lists them. A leftover `gridctl.php`,
    `gridctl_pro.php` or `gridctl_dev.php` line stays off, and a LIMS line commented out without
    the mark is listed and left alone, since it may be off on purpose. Until this runs, the lines,
    such as `cluster_status.php` and the nightly backup, stay off, and a later run of the roles'
    play leaves them off too. Then start the services as it prints: `systemctl start us3-listen`.
11. Validate: restart the web server, confirm the host is actually serving again, and test
    (log in, submit a job, check queue_viewer.php) before considering the host upgraded.

Steps 1-8 happen before `--apply` ever runs, with nothing serving requests in between.
That's what makes step 9 of `--apply` (the UTC migration) and every config rewrite in
between safe: there is no window where new code could write a row, or read a config
file, before the migration has run. `uslims_upgrade.php` doesn't defend against that
window itself; its own preflight (step 1) checks that the host is idle (no jobs, no
other DB client, cron entries commented out) the same way, without also needing to
account for live web traffic, because this procedure already guarantees that.

No separate script is needed for a host starting from an older release than the
previous one, or several releases behind at once: every step in `uslims_upgrade.php`
checks the host's own current state and decides whether it has anything to do, rather
than assuming a specific starting point. A host several releases behind just sees more
`todo`s in one `--apply`, not a different tool.

### Instance discovery during upgrades

`uslims_upgrade.php` (with its migrations), `migrate_people_audit_utc.php` (without `--db-*`),
`uslims_git_info.php`, `uslims_domain_info.php`, `uslims_clusters.php` and dbmigrate's
`stage2_export_databases.php` take the instances from the database list alone. The tenants are
exactly the `uslims3_*` databases that `db_config.php`'s account lists (the roles configure root),
the same list backup and export use (`existing_dbs()`). That account needs global `SHOW DATABASES`
or `ALL PRIVILEGES`; a partial view is not taken to mean a database was deleted. Each tenant is
served from `uslims3/<dbname>`, and its `config.php` must name that database: a plain config, or
the generated one that loads the shared base and the tenant's overlay (read from
`~us3/lims/etc/config/instances/<dbname>.php`). Each instance's own config supplies the
credentials for its migrations. No new grants or password prompts.

`uslims_upgrade.php` refuses before step 0, changing nothing, when a tenant database's
`uslims3/<dbname>/config.php`:
- is missing or cannot be read, or its database settings cannot be read;
- names another database;
- names a database server other than `db_config.php`'s and cannot be shown to be the same server
  with that config's own account. Spellings of this host's own server on the same port
  (`localhost`, `127.0.0.1`, the host name) count as the same server.

Each refusal names the database and the path. Nothing else under `uslims3/` is read as an
instance: a directory no tenant database points to (a retired instance, a `.bak` copy, a checkout
left with only `VERSION`) gets no note, error or check, is not migrated and is not used for base or
branch selection. A docroot whose name is not its database's, and an instance served from
`uslims3/` itself, are not instances. webinfo's `uslims3/config.php` and newinst's
`uslims3/uslims3_newlims/config.php`, which name `newus3`, are the host's own configs, not
instances. `uslims_git_info.php` lists, under `uslims3/`, only the tenants' docroots and newinst's
checkout, and reports inventory problems in every mode. `--update-pull` and `--update-branch`
update the other checkouts and leave those with inventory problems alone. With no tenants, the
base-contract fallback is kept. Backup and export membership comes from `existing_dbs()` and does
not depend on website files.

## Backing out a failed upgrade

For an emergency only: it puts the host back on the release it ran before, with the code,
the databases and every file `uslims_upgrade.php --apply` changed. Restoring the backup
discards everything written since step 5 of "Upgrading a host", including any job submitted on
the new release. Run it the way "Upgrading a host" says, from the same root login shell.

1. Stop the web server and the gridctl services (`systemctl stop us3-listen`), and turn the LIMS
   cron lines off with `php uslims_upgrade.php --cron-off --apply`, from this repo's directory.
2. Put db_config.php back from the copy step 2 of "Upgrading a host" saved, and every checkout
   back as that step recorded it, at its commit with its local changes, staged and not, as root.
   Then the files git wrote are given to each checkout's owner, once all are back, since a
   submodule's git directory sits inside its parent's; files git ignores, such as the database
   backup and `dbupgrade/my.cnf`, stay root's:

   ```
   command cp ~us3/lims/etc/pre-upgrade-db_config.php ~us3/lims/database/utils/db_config.php
   f=
   while read -r d c b; do
     p=~us3/lims/etc/pre-upgrade-changes/"$(echo "$d" | tr / _)"
     g() { git -c safe.directory='*' -C "$d" "$@"; }
     g checkout -q -f "$c" &&
       { [ ! -s "$p.staged.diff" ] || g apply --index --binary "$p.staged.diff"; } &&
       { [ ! -s "$p.diff" ] || g apply --binary "$p.diff"; } || { echo "FAILED: $d"; f=1; }
   done < ~us3/lims/etc/pre-upgrade-checkouts.txt
   while read -r d c b; do
     find "$d" -user root -newer ~us3/lims/etc/pre-upgrade-checkouts.txt | while read -r f; do
       git -c safe.directory='*' -C "$d" check-ignore -q "$f" 2>/dev/null || chown -h "$(stat -c %U:%G "$d")" "$f"
     done
   done < ~us3/lims/etc/pre-upgrade-checkouts.txt
   [ -z "$f" ]
   ```

   A `FAILED:` line names a checkout not put back, and the block then returns non-zero. After `--remove-retired` moved the Airavata bridge checkout into a backup directory, its line fails here; step 4 puts that directory back, and the other lines stand. A stale
   `.git/index.lock` leaves it as it was; a file in the way of one its saved changes create
   leaves it at its commit without its saved changes. Fix that, then run the whole block again.

   Then build the UltraScan checkouts without pulling, as `uslims_git_info.php` does: as root
   from a login shell, which `module` needs, then each given to the owner it uses. This uses the
   host's core count; `uslims_git_info.php` uses the Slurm node's:

   ```
   su - -c 'cd ~us3/us3-nodb && module swap ultrascan/mpi-build && ./make-uma build && ./make-uma install && chown -R us3:us3 ~us3/us3-nodb/'
   su - -c 'cd /opt/ultrascan3 && module swap ultrascan/gui-build && ./makeall.sh -j$(nproc) && ./makesomo.sh -j$(nproc) && chown -R usadmin:usadmin /opt/ultrascan3/'
   ```

   `uslims_git_info.php` can't do this: it pulls first, and stops at a checked-out commit. Each
   checkout is now at a detached commit; a next attempt's steps 3 and 6 move it from there. To
   take routine updates on the old release instead, first put each checkout on the branch the
   record names for it (its third field; for one recorded detached, its repository's entry in
   `db_config.php`'s `$repo_branches`) at its recorded commit, as its owner,
   `git checkout -B <branch> <commit>`: 4.2.0's `--update-pull` stops at a detached
   checkout. A branch that also carries the new release, such as dbutils' `main` or UltraScan's
   `master`, then pulls the new release again.
3. If step 8 of "Upgrading a host" switched the server's default character set, switch it back
   first, since the backup's databases are latin1: `command rm /etc/my.cnf.d/server-charset.cnf`
   (with us3lims-roles, set `lims_db_charset_standard: false` for the host instead, so the play
   removes it), and restart MariaDB if the restore below does not.
   Restore the full backup from step 5 of "Upgrading a host", with its tool's own restore
   (for `uslims_db_binary_backup.php`: stop MariaDB, replace its data directory with the
   backup, as the script printed, and start it again; it names the backup by its full path,
   so its lines run from any directory). It returns every instance as it
   was before stage2 rebuilt it, and undoes everything `--apply` did in the databases: the
   people_audit UTC conversion, the stored procedures, the dispatch tables in gfac and each
   instance, gfac.analysis.HPCAnalysisRequestID and gfac.runtime_prediction. Request ids are
   then given out again, so remove the cluster work directory of each job submitted after the
   backup, such as step 11's test job: a job reusing its id would extract its input over the old
   files and fail. Each is `<db>-<request id as six digits>` (`uslims3_x-000003`) under the old
   listen-config.php's `$work_remote`, or the cluster's `workdir`; those to remove are numbered
   above the restored instance's `SELECT MAX(HPCAnalysisRequestID) FROM HPCAnalysisRequest`.
4. Put back the files `--apply` changed, and delete the ones it created. Each run of `--apply`
   copies the files it changes into its own directory,
   `~us3/lims/etc/uslims_upgrade-backup-<time>-pid<pid>`, and lists the files it creates in
   that directory's `created.txt`. Use only this attempt's directories, the ones newer than the
   checkouts record:

   ```
   find ~us3/lims/etc -maxdepth 1 -name 'uslims_upgrade-backup-*' \
     -newer ~us3/lims/etc/pre-upgrade-checkouts.txt | sort
   ```

   For each file, the oldest of these directories that names it decides: a copy there is the
   original, so put it back; a `created.txt` entry means the host didn't have it, so delete
   it (on Debian, `a2disconf lims-csp` or `a2disconf lims-common-alias` first for those two).

   | Copy in the backup directory | Put back as |
   |---|---|
   | `global_config.php` | `/srv/www/htdocs/common/global_config.php` |
   | `listen-config.php` | `~us3/lims/bin/` |
   | `db_config.php` | not from here: step 2 put back its pre-upgrade copy |
   | `config.default` | webinfo's `config.php` (`/srv/www/htdocs/uslims3/config.php`) |
   | `config.<name>` | the `config.php` (or its overlay) of the instance or newinst `<name>` under `/srv/www/htdocs` that the run's output names |
   | `dbinst-base.v1.php` | `~us3/lims/etc/config/dbinst-base.v1.php` |
   | `ultrascan-airavata-bridge/` | `/srv/www/htdocs/common/class/`, only when `--remove-retired` moved it: `command mv` the directory back |
   | `lims-bin-cluster_config.php` | `~us3/lims/bin/cluster_config.php`, which step 3 moved: `command mv` the file back; the old release's `cluster_status.php` can't run without it |
   | `known_hosts.<account>`, `authorized_keys.<account>` | that account's `~/.ssh/` |
   | `us3.crontab` | us3's crontab: `crontab -u us3 us3.crontab` |
   | `crontab` | `/etc/crontab` |
   | `cron.d_<name>` | `/etc/cron.d/<name>` (named so a file called `crontab` there can't take the place of `/etc/crontab`'s copy) |
   | `lims-common-alias.conf` | `/etc/httpd/conf.d/`, or `/etc/apache2/conf-available/` then `a2enconf lims-common-alias` on Debian |
   | `lims-deny-backups.conf` | `/etc/httpd/conf.d/`, or `/etc/apache2/conf-available/` then `a2enconf lims-deny-backups` on Debian; there is a copy only when step 7 rewrote one that was already there |
   | `report-<time>-pid<pid>.log` | nothing: it is that run's report (versions, commits, every step, how it ended) |
5. Nothing else in Apache needs undoing: step 4 removed the confs `--apply` installed and put
   back one it replaced or removed. The web server starts again in step 7.
6. What else `--apply` made can stay, since a release before 4.3.0 doesn't use it or, for
   `elog.txt`, appends to it: the circuit-breaker, dispatch spool and ssh-control directories,
   `~us3/lims/etc/elog.txt` and its HMAC key, the accounts' `id_ed25519` keys, and
   `~us3/lims/etc/config/instances/`. So can step 7's `lims-deny-backups.conf` when the run
   created it (it is not in `created.txt`): no release needs backup files served. Move dbupgrade's export files (`dbupgrade/export-*`) aside
   before a next attempt, whose stage1 refuses while they are there.
7. Turn the LIMS cron lines back on: `php uslims_upgrade.php --cron-on --apply`, when the release
   you went back to has it (4.3.0 or later). It turns on the lines step 1 here and step 1 of
   "Upgrading a host" marked `#lims-upgrade#`, including those in the crontabs step 4 restored.
   Going back to 4.2.0, whose `uslims_upgrade.php` doesn't have it, remove the mark from those
   lines by hand, and remove the dispatch heartbeat line the upgrade added, and its comment line, since the old
   gridctl doesn't have it. Then start the old release's services with `systemctl start us3-listen`
   (`systemctl restart us3-listen` if they were stopped with `services.php stop`, which leaves the
   unit marked active). Start
   the web server. Test as in step 11 of "Upgrading a host": log in, submit a job, and watch it
   finish in queue_viewer.php.

## Various utilities for managing the database

 - general tools, can be used with any mysql database
   - php field_dep_tree.php
     - produces a dependency graph of foreign key constraints
     - general tool for this, can be used with any mysql database
   - php table_record_counts.php
     - returns a list of record counts

## UltraScan LIMS specific
 - uslims_db_binary_backup.php
   - creates a binary backup of the mysql database in a unique directory
   - while it copies and verifies, shows the percent done, the rate and an ETA: on a terminal one line updated in place, otherwise (a log or a pipe) a line every 60 seconds
 - uslims_certs.php
   - reports on https cert and scigap expiration dates
 - uslims_db_schemas.php
   - creates diff-able schema dumps with stored procedures, events and triggers for each dbinstance found in the database
 - uslims_db_variables.php
   - lists global mysqld variables of interest
   - also lists status of Threads_connected & Max_used_connections
 - uslims_clusters.php
   - lists the cluster entries of `global_config.php` and of each instance's `cluster_config.php` list (`--list`, `--only-active`, `--db`)
   - `--compare` shows how each `global_config.php` entry differs from its entry in `global_config.php.template` (values, keys only one side has, entries only one side has). With common at 4.3.0 or later, it also checks each active entry against 4.3.0's submission rules: `env_script_lines` set, `status_script` on a remote entry, no `mempercore` that `sbatch_directives` override, and common's own `jobsubmit::site_directive_error()`. It then lists by name the settings (the variables other than `$cluster_details`) that differ from the template's, and those only one side sets. `--cluster name[,name...]` compares only those entries, and `--setting name[,name...]` only those settings, each value in full, the template's for a key or setting this host lacks
   - `--slurm-memory` reports whether this host's Slurm holds jobs to their memory (`SelectTypeParameters` with `_MEMORY`, each node's `RealMemory`, `task/cgroup`, `ConstrainRAMSpace=yes`). It recommends a `RealMemory`: the memory `slurmd -C` finds, minus MariaDB's share (its global buffers, read with `mariadbd --verbose --help`, plus 1 GB for connections, or what it holds now if more), minus a headroom of the larger of 4 GB and 10 % for the OS, Apache and PHP, the LIMS services and logins. `DefMemPerCPU` is that divided by the CPUs. It also reports what the largest job of each active entry (`maxproc` tasks) asks for and gets under that, or why Slurm refuses it
   - both only read, and need no `db_config.php`; `--wwwpath dir` points them at another document root
   - `--add name --from entry` (or `--from-template entry`) adds an entry copied from another (its own text: keys, values, layout), with `--set key=value` changing or adding keys; `--edit name --set key=value` changes or adds keys of an existing entry (a key it has is changed where it stands; a new one goes on a line of its own, its comma leading or trailing as the entry's others are). `--edit name --set-from-template key[,key...]` sets those keys to the values of the template's entry of the same name (`--from-template entry` takes them from another), and `--set-from-template name[,name...]` without `--edit` sets those settings to the template's (the last line that sets one is changed where it stands; one the file lacks goes on a line of its own before `$cluster_details`). Each refuses, changing nothing, a key or setting the template doesn't have, and notes a value with the template's `TODO` in it. Upgrading 4.2.0, for example: `--edit us3iab-node0 --set-from-template env_script_lines`, which `uslims_upgrade.php` names when an active entry has no `env_script_lines`, with `--wwwpath` set to its own `--www`. The commands `--compare` names carry its `--wwwpath` too. `--activate name` and `--deactivate name` set its `active`. `--in-lists` does the same in the instances' `cluster_config.php` lists. `--edit`, `--activate` and `--deactivate` take several entries, `a,b,c` or repeated, as one change; for example `--edit anvil,anvil-bigmem,expanse --set-from-template status_script` copies each entry's `status_script` from the template's entry of the same name. Without `--apply` the change is shown as a diff. With it, every file is copied into one `~us3/lims/etc/uslims_clusters-backup-<time>-pid<pid>/` before any is written, written once, only if the result parses and reads exactly as intended (a later line that sets an entry is named, not overridden), read back after, and logged there. If any entry can't be changed (it doesn't exist, or the template lacks it or a key for it), nothing is changed; if a file doesn't read back as intended, every file the run wrote is put back. After `--add`, `--edit` or `--activate --apply` leaves an entry it changed active, gridctl's `cluster_status.php` runs once, as us3, so the entries get their `gfac.cluster_status` rows at once instead of at the next cron run (every 12 minutes on a roles-built host). The roles' `config-lims-lims` replaces `uslims3_newlims/cluster_config.php` on a play with `submit_localonly` or `submit_remoteonly`, dropping a change made there
   - `--slurm-memory-on` turns this host's Slurm memory limits on, with `--slurm-memory`'s recommendation unless `--real-memory MB` and `--def-mem-per-cpu MB` say otherwise, making us3lims-roles' `upgrade-lims-slurm` changes to `slurm.conf` and `cgroup.conf`. `--slurm-memory-off` drops `_Memory` from `SelectTypeParameters`, comments out `DefMemPerCPU` and sets `ConstrainRAMSpace` and `ConstrainSwapSpace` to `no`; `RealMemory` and the cgroup plugins stay, so a job that asks for memory is still accepted up to `RealMemory`, with nothing holding it there. Both work on a Slurm of one node whose controller runs here (several nodes: the roles' `upgrade-slurm-playbook.yml`). Without `--apply` the changes are shown as diffs. With it, run as root with no job queued or running, both files are backed up, `slurmctld` and then `slurmd` restarted, the result checked with `scontrol` and a one-task probe job, and everything put back if that fails
 - uslims_dbs.php
   - lists all dbs with names like 'uslims3_%' except 'uslims3_global'
   - optionally lists times of last update - both from database and the innodb files themselves (see --help for details) 
 - uslims_domain_info.php
   - examines and validates domain name information
     1. checks os hostname
     2. checks newus3.metadata dbhost & limshost for status==completed
     3. compares mysql uslims3_% databases with newus3.metadata completed hosts
     4. checks global and dbinstance config.phps
     5. reports on ```$class_dir```s used
     6. checks listen-config.php
     7. checks httpd configs
   - optionally changes the domain name by updating the above appropriately and providing sudo commands to finalize change
     - the sudo commands end by restarting httpd and the gridctl services (```systemctl restart us3-listen```), so they pick up the changed configs
     - includes support for both certbot and self-signed certs.
     - ```php uslims_domain_info.php --change old_domain_name new_domain_name```
       - old_domain_name is required for metadata & httpd config changes.
   - optionally sets up redirects
 - uslims_upgrade.php
   - Each step checks the host's current state and does only what is missing, so a rerun changes nothing it already did. A host still on 4.2.0 is converted by its first run. The upgrade makes the host changes a release needs. Routine cluster changes are a hand edit of the entry in `global_config.php`. Step 3 changes cluster entries only for the release: every run deactivates an active entry whose `submittype` is not `slurm` (reported as a `[todo]` line) and folds cluster lines written by an earlier version of this script into the entries with the same effective values, and `--convert-http` and `--remove-retired` (below) convert or remove leftover Airavata entries. Runtime consumers read that file directly.
   - Site timer settings survive a rerun. A missing timer, or any non-zero timer on a host that still lacks the tenant setting (a first conversion), is set to zero, because gridctl cancels a job whose status has not updated within a non-zero timer. The roles may repeat `--apply --yes` after installation.
   - `--remove-retired` removes the inactive cluster entries left over from Airavata or another scheduler that the template does not have, and moves the dead Airavata bridge checkout under `common/class/` into the backup directory (it is left in place when `git status` can't read it or it has local changes). Without the option they are only listed. For a site variable also set in the upgrade block, edit its effective assignment in or after that block. Later roles and site assignments retain their precedence. If a computed definition cannot be edited safely, the check names the problem and continues. Resolve the open input before applying.
   - For a cluster to become selectable, enable its submission entry and instance authorization, then run or wait for `cluster_status.php` and verify a fresh row in `gfac.cluster_status`. `cluster_status.php` probes the clusters `global_config.php` has active, using each entry's `status_script` (the path of gridctl's `status/slurm` on the cluster) and `queue`; an active remote entry without `status_script` is not probed, and step 8 fails it. A host upgraded from 4.2.0 keeps its own `global_config.php`, so add `status_script` by hand to each of its active remote entries; the upgrade does not carry a value over. Step 8 also leaves an `[input]` open (exit 3) for an active entry with no `env_script_lines` key, because submission refuses every job to it; the `[input]` names the `uslims_clusters.php` command that sets it in the run's document root (its `--www`, given as `--wwwpath`): `--set-from-template env_script_lines` when the template's entry of that name has a value without a `TODO`, else `--set 'env_script_lines=<setup lines>'`, and `--set env_script_lines=` for a cluster that needs none. `~us3/lims/bin/cluster_config.php` is no longer read: step 3 moves it into the run's backup directory as `lims-bin-cluster_config.php` (left in place while the installed `cluster_status.php` still reads it), and its `status` lines show where gridctl's `status/slurm` is on each cluster, for `status_script`.
    The upgrade does not edit a cluster entry's `env_script_lines`, except that `--convert-http` writes the template's value into an entry it converts that has none (or only a `TODO`): a converted entry keeps its own `login`, `account` (also one its `sbatch_directives` charge, with `#SBATCH -A` or `--account=`, as a list or a single string; that one replaces an `account` that is only a `TODO`), `workdir` and `env_script_lines`. A fresh install gets the MPICH launcher settings (`HYDRA_RMK=slurm`, `HYDRA_LAUNCHER=slurm`, which launch ranks through Slurm inside the job's allocation) from the `us3iab-node0` and `us3iab-node1` entries in `global_config.php.template`. A host upgraded from 4.2.0 keeps its own `env_script_lines`; on a host that uses MPICH, copy those lines from the template into its entry by hand. The roles write them when they set up an MPICH host.
   - moves an existing host to the Slurm submission contract; run as root at step 9 of "Upgrading a host" above, once the jobs are finished, every repo has moved, stage2 has rebuilt the instances and step 8 has converted the shared databases and switched the server's default character set
   - host configuration only: the stack code and the database schema are upgraded separately, and the code must be in place first
     0. checks that every stack checkout (us3_sql included) is at 4.3.0 or newer, read from each repository's VERSION, and refuses to go further while one is older (each instance docroot is its own dbinst clone, so each is checked on its own). A directory that is not a git checkout, such as a webinfo copied into place years ago, is named as one, with its repository, and with the command that makes it a checkout in place: `php uslims_git_info.php --checkout-in-place <dir>`, then with `--apply`, as root. That saves the files that differ from the branch, and `config.php`, and keeps every untracked file, with its own owner and mode, the instance directories under webinfo included. It refuses, changing nothing, while a directory stands where the branch has a file or a file where it has a directory, since git would remove it with what is under it
     1. refuses to run unless the host is idle: none of listen, manage-us3-pipe, submitctl, dispatchone or esign running (however they were started, not only via the us3-listen unit), no jobmonitor and no unfinished gfac.analysis row, no unsettled dispatch request, no cleanup claim (looked for only in the job directories of the jobs gfac.analysis lists or a running jobmonitor names, where a live one can be, not in every job's), nothing running from /opt/ultrascan3/bin (each listed by user and program, so a user's desktop reads apart from an analysis job), an empty local Slurm queue, no node allocated, no other client on MariaDB, nobody else logged in, and the LIMS cron entries commented out (`--cron-off --apply` does that); every failing check is reported before it stops. A login that has to stay, such as a console autologin or a monitor, is listed as a note instead when ```--allow-login user[,user]``` (or ```LIMS_ALLOW_LOGINS``` in the environment, comma-separated) names its user; any other login still fails the check. It also fails a host without the us3-listen unit, or one whose unit doesn't run as us3: every LIMS host runs gridctl through that unit
     2. rewrites listen-config.php from the gridctl template, carrying the site's values
     3. deactivates cluster entries the Slurm code cannot submit to (anything whose submittype is not slurm; a metascheduler pool stays active), or with --convert-http converts the national HPC entries left over from Airavata (active or not) to the template's SSH shape (`submittype` 'slurm', `airavata` false) -- an entry keeps its own `login`, `account`, `workdir` and `env_script_lines`, the template's fill in those it lacks or has only a `TODO` for, and the partition and limits are the template's; an account the entry charges in its `sbatch_directives` (a list or a single string) is kept too, so the template's `account` is not added beside it, an `account` of the entry's that is only a `TODO` is set to it, and the template's directives are written with that line; conversion leaves the entry inactive; check it, then turn it on with `uslims_clusters.php --activate name` -- then sets the global_config.php settings the new code requires (initial stall-timer defaults, tenant scope, and `$default_local_cluster`, where a request naming `localhost` goes: `--default-local-cluster`, else the only local entry, else of several the one the template names; every entry with `'localhost' => true` stays local either way)
     4. records the host key for each active cluster, and checks ssh for us3 and the web account (the PHP-FPM pool user); the host and port come from that account's own ssh (`ssh -G`), so an entry its `~/.ssh/config` maps elsewhere (a tunnel: `HostName localhost`, `Port 22035`) is looked up, fetched and recorded as ssh reaches it (under its `HostKeyAlias` when it has one); authorizes an account's own key too, but only for the host's own local cluster -- a remote cluster still needs that account's key created if missing and authorized for login by hand
     5. creates the shared circuit-breaker directory, the shared ssh-control directory, elog.txt and its HMAC key (shared from the start so a split web/us3 account host does not depend on whichever account touches them first), the gfac.runtime_prediction table the runtime-advisory pilot uses if it is ever turned on -- including, for a pilot table created without prediction_cluster/prediction_cluster_source, the additive column migration (runtime_pilot_table_add_prediction_cluster.sql) those two columns need ; it no longer creates the retired job-count selector's tables (metascheduler_decision, cluster_status_nudge), and an existing decision table is kept as history
     6. removes any leftover entries for the retired gridctl.php, gridctl_pro.php and gridctl_dev.php from us3's crontab, /etc/crontab and /etc/cron.d. Hosts normally have none: per-job monitors already manage jobs. These names remain in the cleanup matcher only so a stale entry cannot call a removed script. It also adds gridctl's dispatch heartbeat check (`*/5 * * * * us3 /usr/bin/php ~us3/lims/bin/dispatch_heartbeat_check.php >/dev/null 2>&1`, as us3lims-roles writes it) to /etc/crontab when no line in us3's crontab, /etc/crontab or /etc/cron.d runs it, live or commented out (a commented-out one may be off on purpose; a line that only names the file, such as `test -f` on it, doesn't count). The line goes in commented out with `#lims-upgrade#`, like the other LIMS lines while the host is idle, and comes back on with them. A comment line above it says what it does; a heartbeat line an earlier run added without one gets it, by the tool. One under any other comment (the roles' `#Ansible:` line) is left as it is.
     7. installs the util/csp policy as Report-Only in Apache (lims-csp.conf) unless a policy is already configured; enforcing it is a later step. Installs `lims-deny-backups.conf`, which makes Apache refuse every name under the web root that ends in `~`, `.bak`, `.orig`, `.save` or `.swp`, or starts or ends with `#` (editors' backups, autosaves and lock files), unless Apache already applies that same rule, `(?i)(^#|#$|~$|\.(bak|orig|save|swp)$)`, to every request for a file under the web root (a rule with another expression may cover only some names, and one inside a `<VirtualHost>`, or in a file included into one, refuses them for that virtual host only, so neither counts); ```--skip-deny-backups``` leaves it out, for a host that refuses them some other way. It is enabled (Debian), checked with `apachectl configtest` and read back from Apache's own configuration as in force for the whole web root, and taken out again if any of those fails, or the one it replaced put back, enabled or disabled as it was (Debian). Then it FAILs each backup copy of a credential file in the web root (`config.php`, `global_config.php`, `listen-config.php` or any `.ini`, under a backup name: `config.php~`, `#config.php#`, `.config.php.swp`, `global_config.php.bak`, `.orig`, `.save`, a date or a number after the name), since Apache's PHP handler runs only names ending in `.php` and sends those as plain text (a copy counts as run by PHP only if a PHP handler section Apache loads matches its name; any name ending in `.php` when Apache's configuration cannot be read). The scan follows links to directories, as Apache does, and reads `common/` too; `uslims_webroot_backups.php --apply` moves them out (ultrascan-tickets#1448)
     8. verifies the result, including that every active cluster passes the submission sizing gate rather than refusing every job
     9. per instance: migrates people_audit.created_at to UTC if not already done, using the running config.php (or overlay) each instance already connects with -- idempotent, so a host dbupgrade/stage1+stage2 already migrated is reported 'ok' here, not migrated again; creates the dispatch tables; checks that the instance has every table, column and enum value us3.sql defines, and if not, FAILs it, naming stage1 and stage2, and loads no procedures there; loads the release's stored procedures, once the instance's account, which then defines them, can read mysql.time_zone_name (until then an [input] names `php uslims_permissions.php --time-zone-grants --time-zone-grants-fix`), and checks that the instance's timestamp2UTC() runs. Host-level: the dbinst base (dbinst-base.v1.php) and `instances/` under `~us3/lims/etc/config` that newinst needs to make an instance, made from the instances' and newinst's configs as the roles make them, when the host has none (with no instance yet, dbinst's contract comes from a temporary clone at db_config.php's dbinst entry); db_config.php's `$repo_branches` dbinst entry, set to the branch or tag the instances run, since newinst clones a new instance from it; the gfac dispatch tables and gfac.analysis.HPCAnalysisRequestID. The idle check refuses a host with any row in gfac.analysis, since a finished cleanup deletes its row; a row without a request that reaches this step is listed and kept, and no monitor acts on it
     10. runs dbinst's read-only installation check (tools/check_installation.php) and reports what needs the operator, as notes; a backup copy of a credential file that step 7 did not list (an instance docroot outside the web root) is a FAIL
   - ```--site-admin-email address``` sets who receives the site's submission-failure and outage notices. It takes one address: common and gridctl also send the notices from it, where a list is not a valid address; for several recipients, give a mail alias or list that forwards to them. Without it the address comes from listen-config.php's ```$admin_email```, except on a host built from the roles' main branch, whose listen-config.php still has their former default (us3-admin@biophysics.uleth.ca): that is reported as input to supply, and the given address replaces it in listen-config.php too. The idle check treats a host that global_config.php records as shared as shared, without ```--single-tenant no```
   - ```--runtime-advisory``` is retired: the upgrade no longer installs the runtime advisory models or changes its switch (see `uslims_runtime_advisory.php`). Step 5 still creates and completes gfac.runtime_prediction where the gfac account can; while the advisory is on, a table it can't create or complete is a FAIL
   - ```--cron-off``` and ```--cron-on``` change only the LIMS cron lines, in us3's crontab, `/etc/crontab` and `/etc/cron.d`, and stop: no other step runs. `--cron-off` puts `#lims-upgrade#` in front of each live line that runs a LIMS program (the lines step 1 needs off: gridctl*, `cluster_status.php`, `update_notice.php`, `listen.php`, `jobmonitor.php`, `dispatch_heartbeat_check.php`, `uslims_daily_backup.php`, `uslims_daily_rsync.php`, `save-jobstats.sh`, run directly or by php, sh or bash, through `cd dir;`, `exec`, `command`, `cronic`, `nice`, `timeout`, `env`, `flock`, `sudo`, `su` or `runuser`). A line that only names one, such as an inventory job's `test -f`, or checks its syntax (`php -l`), runs on through the upgrade, and step 1 doesn't count it either; `--cron-on` takes the mark off again, except from a retired `gridctl.php`, `gridctl_pro.php` or `gridctl_dev.php` line, and lists a LIMS line commented out without the mark, which it leaves alone. Without ```--apply``` each lists what it would change; with it, each crontab it changes is backed up first, like any other file this script changes. Steps 1 and 10 of "Upgrading a host" use them, so nobody edits a crontab by hand
   - ```--quiet``` leaves out the [ok] lines and the informational [note] lines (a note that asks for action still prints) and gives each step that has anything else to show a one-line label instead of its banner; the end says how many notes were left out, and an --apply's report file still has every line
   - dry run by default; ```php uslims_upgrade.php --apply``` makes the changes, backing up each file first; safe to rerun. See "Upgrading a host" above for the actual procedure this fits into, and "Backing out a failed upgrade" for the way back
 - uslims_git_info.php
   - for all expected and discovered repos, reports path, url, branch, use, rev#, rev date, local changes, and deltas
   - also allows updating to expected branches, git pull, and build (for gui & mpi)
   - optional "diff report" (see --help for details)
   - runs git as root, trusting each checkout for that call only (`-c safe.directory`, by the checkout's real path), and after `--update-branch` or `--update-pull` hands what root wrote back to the checkout's owner and group. git older than 2.38 ignores that `-c`: it refuses a checkout another account owns ("detected dubious ownership") and names the `git config --global --add safe.directory <path>` to run. Run that as root and run `uslims_git_info.php` again, once for each checkout it refuses
 - uslims_runtime_advisory.php
   - the runtime advisory pilot on one host: three frozen runtime models, one per family (2DSA, GA, PCSA), that record a predicted runtime for each eligible submission in gfac.runtime_prediction while `$global_runtime_advisory_enabled` is on in `global_config.php`. It never changes what is submitted, and nothing is restarted: a change applies from the next submission
   - `--status` reports the switch (and any instance `cluster_config.php` that names an advisory setting, since dbinst loads those after `global_config.php`), when this tool last changed the switch, each installed model's sha256 and owner, whether gfac.runtime_prediction has every column the installed common's record writer uses and whether the gfac account may insert, the records of the last `--hours n` (default 24, UTC) by status, and for each active cluster entry the identity it is scored as and which families recognize it. Changes nothing
   - `--enable dir` installs `runtime_advisory_2DSA.json`, `runtime_advisory_GA.json` and `runtime_advisory_PCSA.json` from dir into `~us3/lims/etc` (owner us3, the web account's group, 0640) and turns the switch on. dir must be outside the web root, owned by root or by the account that ran sudo, and writable by no one else (a directory in the admin's own home is fine), and each file is read once and installed only if its sha256 is the frozen model's (pinned in `runtime_advisory_lib.php`) and common's own loader reads it as that family; the same check applies however the files got there (Ansible or scp). It is the whole setup in one run: where gfac.runtime_prediction is missing or lacks a column the record writer uses, it first creates or completes it from common's own `runtime_pilot_table.sql` and `runtime_pilot_table_add_prediction_cluster.sql` (`CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS`, so its records stay), logging in with `db_config.php`'s MariaDB root (`--db-config file` for another). It refuses, changing nothing, while any check fails: common without the advisory, no INSERT for the gfac account, `$global_runtime_advisory_artifact` set, an instance file naming an advisory setting, or an installed model that differs while the advisory is on (`--disable --apply` first)
   - `--disable` turns the switch off and nothing else: the models, the table and its records stay. It needs no model, table or common to do it
   - `--export dir` writes what the paper's readout (`pearc27.readout_advisory` in ehb54/ustfpp) reads: `records.tsv`, every row of gfac.runtime_prediction (`--since 'YYYY-MM-DD'`, UTC, for fewer), `outcomes.tsv`, one row per recorded request from its instance's HPCAnalysisRequest and latest HPCAnalysisResult (`us3_db`, `request_id`, `cpu_time`, `CPUCount`, `result_completed`, `queue_status`, `result_count`, `method` and the submit, start and end times as epochs), and `manifest.json`, with the counts, each file's sha256, the requests and databases not found, and the installed models. Every file names each instance database by a label (`instance-1`, ...) instead of its name; the key stays on the host in `/var/lib/uslims_runtime_advisory/instance-labels.tsv` (root's, 0600), and a label, once given, is kept for later exports. `--names` keeps the database names instead, for a readout that excludes test databases by name or joins a `requests.tsv` keyed by them; the admin decides whether names leave the host. Each file is read back from disk and must hold every row written, or the export fails. dir must be new or empty and outside the web root; it is made 0700, its files 0600, all owned by the account that ran sudo, so it can be copied off. Records hold no request XML, names or results, but keep the export out of public repositories. It runs as root and changes nothing else (apart from adding new instances to the label key), and needs no `--apply`
   - `--remove` takes the pilot off the host: it turns the switch off, then removes the three models, keeping copies in the backup directory. The table and its records stay; with `--drop-table` (refused while an instance `cluster_config.php` names an advisory setting) the table is then renamed aside so nothing more can be written to it, every record is exported into the backup directory's `export/` (with the instance names, as it stays on the host), and the table is dropped only if that export, read back from disk, holds as many records as it. If that part fails, the table is renamed back and the switch stays off and the models removed. A later `uslims_upgrade.php` run recreates an empty table in step 5 where the gfac account can, which records nothing while the switch is off
   - the whole lifecycle: `--enable` (setup), `--status`, `--disable` (stop recording at once, keeping everything), `--export` (data for the paper, as often as wanted), `--remove [--drop-table]` (take it off). An `--apply` that fails puts back the switch and the models it changed (a table it created or completed stays, and records nothing while the switch is off); to undo an earlier change by hand, each run's backup directory has the files it replaced
   - the switch is changed where `global_config.php` last sets it, or as a new last line when that line doesn't decide it; the new file is checked to read that way with every other setting unchanged, written beside the old one with its owner, mode and SELinux label, renamed over it only while the old one is still as read, and read back in a new process. Models are written the same way, only after every check passes and before the switch is turned on
   - for example, with the three models copied into a directory of the admin's own, mode 0700: `sudo php uslims_runtime_advisory.php --enable ~/runtime-advisory` shows what it will do, and the same with `--apply` does it
   - dry run by default; `--apply` (as root) makes the changes, copying what it replaces into `/var/lib/uslims_runtime_advisory/backup-<time>-pid<pid>/` and adding a line to `/var/lib/uslims_runtime_advisory/history.log` (root's, 0600) that records the switch after the run and whether the run changed it; `--status` shows when the switch last changed, which is where a readout window starts. us3 is trusted, as it owns this checkout, which root runs; the state directory is root's so that us3's working files in `~us3/lims/etc` stay apart from the backups and the history. `--json` prints one object for automation. Exit status 0 nothing to change (and `--status`), 2 changed or pending, 1 refused or failed, 3 usage, 4 a `--status` that reported a FAIL
   - an entry whose identity has no cluster code records `unsupported`; give it the identity of the hardware it runs on with `uslims_clusters.php --edit <entry> --set prediction_cluster_name=<identity>`
 - uslims_jobs.php
   - reports on jobs
     - summary report for db
     - detailed reports by gfacID or HPCAnalysisRequestID
     - e.g. monitor a running job
       - ```php uslims_jobs.php --db uslims3_DBINSTNAME --gfacid GFACID --monitor```
     - see --help for full command line options
 - uslims_people.php
   - lists and optionally updates dbinsts.people from newus3.people
   - optional administrator report (lists people with userlevel+advancelevel >= 3 )
 - demo_data.sql.xz
   - contains demo1_veloc1 2.A.259 demo data which can be imported into a *fresh* dbinst
     - *fresh* since it may clobber existing data
   - unxz demo_data.sql.xz && mysql dbname < demo_data.sql
 - uslims_update_notice.php
   - syncs us3_notice.notice with a remote server
 - uslims_webroot_backups.php
   - moves the backup copies of credential files (`config.php`, `global_config.php`, `listen-config.php`, any `.ini`) out of the web root: `config.php~`, `#config.php#`, `.config.php.swp`, `config.php.bak`, `.orig`, `.save`, a date or a number after the name, an instance's `<instance>.config.php.legacy-<time>`. Apache's PHP handler runs only names ending in `.php`, so it sends those as plain text, passwords and all. The live files and the shipped `.template` files stay
   - ```php uslims_webroot_backups.php --check``` lists them, following links to directories as Apache does (one that leads to a directory holding the web root is reported, not followed); as root, ```--apply``` moves them into a new `~us3/lims/etc/webroot-backups-<time>-pid<pid>` that only root can read (mode 700), each at the path it had under the web root and with its owner, mode and time (a link as the link, with its time), lists them in its `moved.txt`, and scans again. ```--www path``` names the web root (default `/srv/www/htdocs`). It exits 1 while any copy is left
   - `uslims_upgrade.php` step 7 FAILs on these copies, and dbinst's `tools/check_installation.php` too
### backups/rsync
 - uslims_daily_backup.php
   - creates sql.gz for all dbinsts
   - exports every account's grants (uslims3_GRANTS-dump-*.sql.gz: every account and role first, as CREATE USER or CREATE ROLE IF NOT EXISTS, then each one's GRANTs, then the default roles, so the file loads in order; PUBLIC's grants without creating it; edit out root before loading it); an account it cannot export is named in that file, the log and the summary, and the run exits non-zero after the rest of the backup completes
   - optionally calls uslims_daily_rsync.php
   - optionally sends email report with statistics
 - uslims_daily_rsync.php
   - runs rsync of daily backups   
### Character set conversion (uslims_charset.php)
 - use : move a host's databases to the standard character set, utf8mb4 with utf8mb4_unicode_ci (JSON columns stay utf8mb4_bin)
 - older hosts store text as latin1. The web pages send UTF-8 over a latin1 connection, so a name such as Jürgen typed in a page is stored as UTF-8 bytes in a latin1 column and reads as JÃ¼rgen once converted plainly; text from the desktop is real latin1. The conversion keeps the second kind and repairs the first
 - ```php uslims_charset.php --report```
   - read-only: the engines, character sets and collations in use, per database and for the whole server
 - ```php uslims_charset.php --check [--db dbname]```
   - read-only, per dbinstance (all of them without --db): for each latin1 column with text outside ASCII, how many rows are real latin1 and how many hold UTF-8, with samples of how the UTF-8 rows read now and once repaired, and samples of the rows converted as latin1 (real latin1 reads correctly there; UTF-8 that was cut short or damaged does not); the columns with UTF-8 are the ones the conversion repairs
   - also lists utf8mb4 columns holding UTF-8 that was read as latin1 and copied there (for example people_audit rows written by the triggers); these are a record of what was stored at the time and are left as they are
   - also lists unique keys whose values would be equal under utf8mb4_unicode_ci (jurgen and jürgen, for example), both as the load first writes them and as the repair leaves them, comparing only the prefix of a prefix key; exits 1 when there are any. The keys checked are the dbinstance's own; a key that only the new us3.sql adds is not checked. Change one value of each pair by hand before the export: the export refuses to start while any remain
   - real latin1 text that happens to form valid UTF-8 cannot be told apart from it; check the samples, and pass ```--keep-text dbname.table.column``` to leave a column as stored (the export takes the same option)
 - ```php uslims_charset.php --convert-shared [--db dbname] [--apply]```
   - converts gfac, newus3, uslims3_global and us3_notice in place: runs the same checks first, then changes the database and table defaults and each text column (keeping its type, default and comment; JSON columns are left as utf8mb4_bin), then repairs the UTF-8 stored in latin1, keeping each ON UPDATE timestamp. A collision in any of them stops it before any change
   - a dry run unless --apply: lists what it would do and changes nothing. Take a backup first
   - if it stops partway, run it again: the columns converted but not yet repaired are kept in a table us3_charset_repair_pending in that database, repaired by the next run, and the table is removed once it is empty
 - where it runs
   - run the exports with the site offline: the web server stopped and the gridctl services and LIMS cron lines off, as in the first step of "Upgrading a host". The export already refuses a host with unfinished jobs, and a change made after the checks would show up as a table that differs at the import
   - the dbinstances are converted by their dump and reload, in dbupgrade (stage1, stage2; also the way for a host converting without moving) and in dbmigrate (stage2, stage3): see those sections. The shared databases are converted in place with --convert-shared, on the host that keeps them
   - in an upgrade, step 8 of "Upgrading a host" runs --convert-shared and then switches the server's own default character set to utf8mb4 (us3lims-roles: `lims_db_charset_standard: true`), only after stage2 has converted the dbinstances; `uslims_upgrade.php` refuses until both are done

### dbmigrate
 - use : move dbinstances from one server to another
 - on the server to export
   - run the stages with this release's dbutils: an older release's stage2 writes no repair list, and stage3 refuses its package. On a host still on an older release, clone this release into a directory of its own, leaving the host's dbutils as it is, and run the stages from its `dbmigrate/`:

     ```
     git clone -b <release branch> https://github.com/ehb54/us3lims_dbutils.git ~us3/lims/database/utils-export
     command cp ~us3/lims/database/utils/db_config.php ~us3/lims/database/utils-export/
     ```

     then create `dbmigrate/my.cnf` there as stage1 asks
   - ```php stage0_metadata_dbhosts.php```
     - lists the dbname, dbhost & limshost in the database where status==completed 
   - ```php stage1_export_metadata.php dbhost```
     - extracts metadata, then you can edit, for example to manually remove dbinstance or adjust metadata
     - optionally extracts named databases (see --help for usage details)
   - ```php stage2_export_databases.php dbhost```
     - first runs the character set checks on every database ("Character set conversion" above) and stops, writing nothing, if a unique key would collide
     - dumps the data as utf8mb4, and puts in the package each database's repair list and a fingerprint of each table's content as the import should find it
     - extracts databases, each instance's config (its overlay for a migrated instance, found as "Instance discovery during upgrades" describes; kept for reference, stage3 writes the new config) and packages with metadata in a tar file
     - optionally renames databases (see --help for usage details)
   - copy the ```export-full-dbhost.tar``` file to the server to import
     - can also be used in-place in combination with renaming
 - on the server to import 
   - ```php -d mysqli.allow_local_infile=On stage3_import_databases.php export_dbhost this_dbhost ipaddress_of_this_dbhost```
     - the -d mysqli is needed for importing metadata from the xml
     - refuses, before creating anything, a package without each database's repair list (one an older release's dbutils exported: export it again as above), or with a text value that would no longer fit its column in the new us3.sql once loaded as utf8mb4 (a long TEXT value grows, and UTF-8 stored in latin1 doubles until it is repaired; the load would cut it short without an error)
     - creates each database as utf8mb4_unicode_ci, loads us3.sql and the data as utf8mb4, repairs the listed columns, then loads the routines (us3_procedures.sql, whose GMP evidence triggers would refuse the repair of a signed record), the counter reset and the row-version triggers; then compares every table's content with the fingerprints from the export and lists the tables that differ (exit 1). Stage3 drops nothing: the exporting host keeps each database as it was, so the way back from a table that differs is to drop the new database here and import again
     - a FLOAT or DOUBLE value is compared as the server writes it as text, which can differ between MariaDB releases, so a moved table with such columns may be listed as differing when its values are the same
   - ```php uslims_people.php --update```
     - to set the newus3.people and pws in the newly created databases
   - ```php uslims_permissions.php --grant-integrity dbname --grant-integrity-fix```
     - restores each moved dbinstance's grants, including PAM user accounts, on this host (repeat --grant-integrity per dbname)
 - todo/notes
   - admin people are not updated with new system specific data nor are people adjusted to our current admins
   - add validation of table_record_counts in package for comparison after import
   - make sure there is sufficient disk space on the drive where this repo is mounted to handle the .tar file
     - note the sql files remain .xz'd so perhaps a bit more than double the size of the tar file is sufficient (one for the tar file itself, one for the extracted files) 

### dbupgrade
  - use: upgrade existing dbinstances on a server to the latest us3_sql sql & procedures 
  - both stages show the progress of their long phases (progress_db.php): the percent done, a rate and an ETA, with the dbinstance's place (i/n); on a terminal one line updated in place, otherwise (a log or a pipe) a line every 60 seconds, then a line with the time each took. Stage1: the character set check, the record counts, and for each dbinstance its dump, table fingerprints and compression, then the package; stage2: the extraction, the check of every dump, and for each dbinstance its import and content check, then the record counts. The progress only watches them: the commands, statements and files are the same
  - stage1_export_dbinsts.php
    - exports all dbinstances and record counts
    - first runs the character set checks on every dbinstance ("Character set conversion" above) and stops, writing nothing, if a unique key would collide; dumps the data as utf8mb4 and puts each dbinstance's repair list and table fingerprints in the package
  - stage2_import_dbinsts.php
    - drops dbinstance databases, creates new from latest us3_sql, imports stage1 exported data, compares record counts
    - `--skip-db <db>` (repeatable) leaves that dbinstance exactly as it is, and `--db <db>` (repeatable) processes only those; each name must be on the server and in the package, and the two cannot be combined. A db left out is not dropped, recreated, imported, repaired, checked or compared, and its newus3.metadata row and grants are not touched, so one not yet upgraded keeps its old schema and character set (step 7 of "Upgrading a host" says what the rest of the upgrade then reports for it). With either option, a command with no dbhost after it exits non-zero with the usage (without an option, the usage still exits 0)
    - the character set conversion: refuses, before the drop, a package without each dbinstance's repair list or with a text value that would no longer fit its new column once loaded as utf8mb4; creates each database as utf8mb4_unicode_ci and loads us3.sql and the data as utf8mb4; after the data, and before the routines (us3_procedures.sql), the counter reset and the row-version triggers, repairs the UTF-8 stored in latin1 in the listed columns (only rows outside ASCII that are valid UTF-8, keeping each ON UPDATE timestamp); then compares every table's content with the export's fingerprints and lists the tables that differ next to the record counts (exit 1). Each database was dropped before its load, so the way back from a table that differs is the full backup taken in step 5 of "Upgrading a host" (`uslims_db_binary_backup.php`), restored as step 3 of "Backing out a failed upgrade" says
    - before the drop, checks every dump's tables (empty ones included) and columns against the latest us3_sql schema and stops, dropping nothing, if any is missing (stage3_import_databases.php does the same before creating any dbinstance)
    - before the drop, applies every dbinstance's grants (defined once in instance_grants.php) and stops, dropping nothing, if one fails (stage3_import_databases.php does the same before creating any dbinstance); grants go to localhost and '%' only, never to the server's host name, which MariaDB ignores under skip-name-resolve
    - the dispatch tables (dispatch_request, dispatch_attempt, dispatch_event) are defined once in us3_sql's us3_dispatch.sql, which us3.sql loads and uslims_upgrade.php applies in place, and dbmigrate exports them even when its schema rev predates them
    - converts each dbinstance's people_audit.created_at to UTC from the zone the original exporting host actually wrote those rows in, captured by stage1 into a per-dbinstance timezone file and carried across the export/import round trip -- falls back to the stage2 connection's own session time zone for a package made before this file existed, once per dbinstance -- each row's created_at_utc flag travels with the data, so a later re-import does not shift already-correct rows again; a named zone always converts row-by-row in PHP (DateTimeZone), since CONVERT_TZ() returns NULL without the server's time zone tables -- no zone tables and no privilege on mysql.time_zone_name required
    - a row actually written during the repeated local hour when clocks fall back (e.g. 1:30am occurring twice) is ambiguous by nature; accepted, since the original data carries no way to tell the two occurrences apart. Which occurrence a conversion resolves it to depends on the path, and is not uniform across zones: confirmed directly (MariaDB, named zone 'America/Chicago', west of UTC) CONVERT_TZ() resolves it to daylight time (the first occurrence), not standard, so a row genuinely written during the standard-time occurrence converts up to 60 minutes off. The default zone, 'SYSTEM', resolves the same ambiguous hour the other way on that same host (confirmed directly: a server with its OS zone set to 'America/Chicago' reads @@system_time_zone as 'CDT' but CONVERT_TZ(..., 'SYSTEM', '+00:00') against the repeated 01:30 applies the -6h CST offset, not -5h CDT) -- so for SYSTEM there, it is the daylight-time occurrence that converts up to 60 minutes off instead. A named zone east of UTC does not necessarily follow 'America/Chicago''s pattern either: PHP's own DateTime (the path a named zone actually takes -- see above) resolves 'Europe/Berlin''s repeated hour (its clocks fall back in October) to standard time (the second occurrence), confirmed directly, the opposite of 'America/Chicago''s CONVERT_TZ result. It is a real, accepted gap either way, just not a single, predictable direction
  - uslims_upgrade.php's step 9 runs this same people_audit UTC migration in place, against every LIMS instance on the host (found as "Instance discovery during upgrades" describes), using each instance's own config.php for the migration
  - step 9 also loads the release's stored procedures (us3_procedures.sql), then its row-version triggers (us3_row_version_triggers.sql), into each instance whose procedures or triggers are not this release's, with the instance's own account, which is then the triggers' definer; _dbutils_procedures_checksum() in the instance records the release's checksum and a fingerprint of the routines and triggers as loaded, so a later change to them (a rollback) is reloaded
  - stage2 (and dbmigrate's stage3) follow us3_sql's loading order: us3.sql, the data, text repair and content checks, the procedures, then us3_counter_reset.sql and us3_row_version_triggers.sql, so imported versions and attribution are kept and new ones start above them. stage1 exports data without triggers. Before the data, they drop the link tables' primary keys and the unique solution GUID, which an older dump's duplicates would break; after it, they make the same repairs and backfills as the in-place migration, which put those keys back, and they stop before recording the triggers as loaded when any versioned table lacks its columns or triggers
  - that account then defines the routines, and timestamp2UTC() reads mysql.time_zone_name with its definer's privileges, so instance_grants.php (stage2 here, and dbmigrate's stage3) grants the instance's account SELECT on it; on a host set up before, `php uslims_permissions.php --time-zone-grants --time-zone-grants-fix` grants it to every account that defines, or can create, routines in an instance's database, through a global, database or database-pattern grant or a role, and reports routines whose definer has no account or is at a host name, which fail whatever is granted (ultrascan-tickets#1447)
  - migrate_people_audit_utc.php runs the migration by itself, with none of uslims_upgrade.php's or stage2's other machinery: for a host already upgraded in-place before step 9 existed, or to fix one dbinstance by hand

## Tests

`tests/run.sh` runs regression tests in throwaway containers (docker or podman), on OL8 with MariaDB 10.3 and PHP 7.4 and on OL10 with MariaDB 10.11 and PHP 8.3. They never touch a real server. See `tests/README.md`.

## New instance credentials and upgrades

The host credential migration creates `~us3/lims/.us3lims-web.ini` for
`gfac` and optional `globalstats`. If the host INI has a `newus3` password,
it also creates `~us3/lims/.us3lims-newinst.ini` with just that password.
Both files use mode 0640 and the configured web group. A rerun adds a
missing file without overwriting either existing file. Update the local
newinst configuration from its template and verify registry access before
restricting the host INI to mode 0600.

Use a unique database owner per instance. The web and token migrations
and the importers check existing runtime logins on localhost and % against
the credentials derived for that instance. If ownership cannot be verified,
check for a shared owner or a previous password change before retrying.
