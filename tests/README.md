# Tests

Regression tests that run in throwaway containers, never against a real server.

```
tests/run.sh            # both platforms
tests/run.sh el10       # one: el8 (OL8, MariaDB 10.3, PHP 7.4) or el10 (OL10, MariaDB 10.11, PHP 8.3)
ENGINE=podman tests/run.sh
```

It exits non-zero if a test fails. The first run builds the images, `us3lims-dbutils-tests:el8` and `:el10`; remove them with `docker rmi` (or `podman rmi`) when done. On a shared host with rootless podman, give podman its own `--root`, `--runroot` and `--tmpdir`.

## The us3_sql each test uses

`tests/run.sh` takes us3_sql from one checkout, `US3_SQL_DIR` (default: the stack's, `../../../../../docker/mariadb/sql` from this repo). Without it, the tests that need us3_sql are skipped, with a note.

| Mounted at | What | Default | Used by |
|---|---|---|---|
| `/us3_sql` | the checkout itself, as it is: the standard (utf8mb4) with row versions, the claim clock, access and session tables and grant tools | `US3_SQL_DIR` | `row_versions_test.php`, `web_account_test.php`, `token_accounts_test.php`, `host_migrations_test.php`, `charset_test.php`, `stage2_skip_db_test.sh`, `dbupgrade_progress_test.sh` |
| `/us3_sql_base` | `US3_SQL_BASE_REF` from that checkout (`git archive`): a latin1 instance | `dfa9746`, us3_sql's last latin1 commit (main just before ehb54/us3_sql#62 made it utf8mb4) | `charset_test.php`, `dbupgrade_progress_test.sh` |
| `/us3_sql_row_base` | `US3_SQL_ROW_BASE_REF` before row versions, including co-sedimenting buffers | `09db803` | `row_versions_test.php` |
| `/us3_sql_prev` | `US3_SQL_PREV_REF` from that checkout (`git archive`): the previous release's | `origin/release-2026-Q3` | `stage2_skip_db_test.sh` |

`US3_SQL_BASE_REF` overrides the base, for example `US3_SQL_BASE_REF=origin/release-2026-Q3 tests/run.sh`. It must be a latin1 us3_sql: the test needs one as its "before" state. When the checkout lacks the base's commit (a shallow or older clone), `tests/run.sh` stops before any test, exit 1, naming the commit to fetch, rather than skipping `charset_test.php`; so it does for a previous release's ref it can't archive. The other tests use no us3_sql.

## grants_test.php (ultrascan-tickets#1290)

The container starts two servers with `skip-name-resolve`, as config-lims-database sets it. The source server has an account at a host name, made before a restart, so the server ignores it.

- **GRANTS export** (`grants_export.php`, used by `uslims_daily_backup.php`). The source also gets a role granted to a role that sorts before it, a user with a default role, and, on 10.11, grants to PUBLIC. The tests check that:
  - the export names exactly the accounts the server ignores;
  - every CREATE comes before any GRANT, and SET DEFAULT ROLE after them;
  - there is no CREATE ROLE for PUBLIC;
  - the file loads unmodified, without `--force`, into a freshly initialized server;
  - every exported account and role then has the same grants there.
- **Instance grants** (`instance_grants.php`, used by dbmigrate stage3 and dbupgrade stage2). The user names and passwords hold a quote. The tests check that:
  - the grants apply, and the accounts log in with those passwords;
  - the instance's account, at localhost and '%', has SELECT on mysql.time_zone_name (ultrascan-tickets#1447);
  - a syntax error whose server message quotes the password is reported by its number only;
  - with a password policy that rejects every password, each grant is reported as error 1819;
  - neither report holds any part of a password.

## web_account_test.php

The `instance_web_account` migration on an instance upgraded in place. The tests check that:

- a dry run lists the work and changes nothing;
- applying creates `<dbuser>_web`, which connects with the derived password, reads `people`, updates a contact field and opens a sign-in through its procedure, and cannot change a role, a password, the schema, delete a person or read the sign-in table;
- the overlay names the web account and keeps the owner for the tools;
- a rerun finds nothing to do, a changed grant set is granted again, a missing root password is reported, and a legacy configuration gets a note.

The import checks cover all three runtime logins, the destination issuer registration,
a failed grant generator and a missing token procedure. The SQL checkout must include
`tools/web_runtime_account.sh` and `tools/web_runtime_grants.sh`.

## host_migrations_test.php

The `host_web_credentials` and `host_operator_list` migrations, and the PAM name check in `uslims_permissions.php`. The tests check that:

- the web credential file gets only `[gfac]` and `[globalstats]`, with mode 0640, and the host file is left as it was;
- the registry password goes into a separate mode 0640 newinst file even on a host with an existing web file;
- an existing web file and an operator-set `$host_operators` are never replaced, and a rerun changes nothing;
- the operator list holds the level 5 emails of every instance, and is not written at all when an instance cannot be read;
- a name that could reach a service account or carries a quote is refused for a grant check or fix.

It needs `US3_SQL_DIR` only to decide whether to run its database part.

## charset_test.php

The move to utf8mb4 (`charset.php`, `uslims_charset.php`, dbupgrade stage1 and stage2, dbmigrate stage2 and stage3). The source is a latin1 instance built from `US3_SQL_BASE_DIR`, holding text as each client writes it: UTF-8 sent over a latin1 connection (a name, four-byte text, a 600-byte value), real latin1, text copied into a utf8mb4 audit column, and two names equal under utf8mb4_unicode_ci. The tests check that:

- the report lists each database's default, engines, character sets and collations;
- the check finds the columns holding UTF-8 (the long value too), leaves real latin1 out of the repair, shows samples of the rows converted as latin1 (in a repaired column too), reports the copied audit text, and finds the colliding names; `--check` exits 1 on them, and `--keep-text` keeps a column;
- the export stops on the collision before anything is written;
- after a utf8mb4 dump and a load into an instance built from `US3_SQL_DIR`, the repair restores the UTF-8 text (signed GMP e-signature records too), leaves real latin1 and the audit text as they were, keeps the ON UPDATE timestamps, adds no audit row, and the content matches the export's fingerprints; the routines and the row-version steps then load and complete; with the routines loaded first, the evidence triggers refuse the repair;
- the import preflight refuses a TEXT value that would no longer fit once loaded as utf8mb4, and passes values that fit;
- the fingerprint digest is an exact integer, the same for an InnoDB table and a MyISAM copy filled in reverse order;
- the collision check finds values equal only as loaded (before the repair) and values equal in a prefix key;
- a changed row and a missing row are reported per table; a package without the repair list is refused, the refusal saying to export it with this release's dbutils;
- the stages run the checks before writing anything and the repair after the utf8mb4 load and before the triggers;
- `--convert-shared` leaves every table converted before a failed ALTER repaired;
- `--convert-shared` is a dry run by default, stops on a collision before any change, converts the text columns keeping type, default, comment and ON UPDATE timestamps, leaves a JSON column as utf8mb4_bin, repairs the UTF-8, and changes nothing on a second run.

It needs `US3_SQL_DIR` and `US3_SQL_BASE_DIR`, as row_versions_test.php does.

## upgrade_log_test.sh

Runs as root in the same images. It builds a stack of 4.3.0 checkouts with a deliberately missing gridctl bootstrap. With the matching SQL mounted, step 0 must reach the gridctl check. Without it, the version-only SQL checkout must stop the upgrade first. The tests check that:

- step 0 names each checkout's commit, marks one with modified tracked files, and says when a checkout is not a git repository;
- `--check` creates no backup directory;
- `--apply` keeps `report-<time>-pid<pid>.log` (mode 600, owned by the sudo user) in its backup directory, named after that directory, with the command, the OS, PHP and MariaDB versions, step 0's lines, the error that stopped it, and how the run ended;
- an `--apply` that its check pass refuses creates nothing.
- with the server's default latin1, an instance or a shared database with utf8mb4 as its default makes `--check` and `--apply` refuse before step 0, naming step 8 of "Upgrading a host", and `--apply` creates nothing; with the default utf8mb4, a converted instance next to a shared database that is not converted is refused too, and once both are converted the check goes on to step 0.
- a webinfo that is an untracked copy (no `.git`, no `VERSION`) is said not to be a git checkout, and step 0's remedy names its repository, us3lims_webinfo (not an empty name), and `uslims_git_info.php --checkout-in-place` for it (ultrascan-tickets#1449).

## gfac_grants_test.sh (ultrascan-tickets#1406)

Runs as root in the same images, against a server with `skip-name-resolve` and no PAM. The gfac accounts at localhost, 127.0.0.1 and ::1 have only SELECT, INSERT, UPDATE and DELETE on gfac, as on a host the roles built before 4.3.0, and one more is at a host name. The tests check that:

- `uslims_permissions.php --gfac-grants` names what each account lacks, skips the one at a host name, exits 1, changes nothing, and doesn't stop at the PAM check;
- `--gfac-grants-fix` is refused without `--gfac-grants`, and `--gfac-grants` with another action;
- `--gfac-grants --gfac-grants-fix` grants CREATE, ALTER and INDEX on gfac to the three accounts, keeps their grants and passwords, and leaves the one at a host name alone;
- the gfac account can then create, alter and index a table in gfac, and `uslims_upgrade.php`'s own CREATE and ALTER probes (copied from it) see the privileges;
- a second run finds them and grants nothing;
- `--gfac-grants` with `--system-users` is refused, and a `db_config.php` login that can't grant gets an error naming that login and saying it must be MariaDB root or hold GRANT OPTION on gfac;
- `gfac_grants_missing()` and `gfac_grants_host_matchable()` give the expected answers, and the remedy `uslims_upgrade.php` prints names the command, with no hand-typed gfac SQL left in it or in `migrations/`;
- a server without a gfac account is reported, exit 1.

The `--quiet` checks are in `upgrade_log_test.sh`: `--check --quiet` prints no `[ok]` line; `step()` and `report()` print no `[ok]` or informational `[note]` line but still print a note that asks for action, give a one-line label only to a step with anything else, and count the notes left out; `services_stop_hint()` and `services_start_hint()` name `systemctl stop|start us3-listen` (`restart` when the unit still reads active), and for a host without the unit say to install it (stopping with `services.php` as us3 only until then); `us3_listen_unit_user_outcome()` fails a missing or unreadable unit; the old `services.php` advice is gone; and `uslims_domain_info.php` leaves the restart to root's `systemctl restart us3-listen`; with a stale checkout it prints step 0's header once, before the FAIL; `--apply --quiet` prints no `[ok]` line while its report file keeps them, the step headers and the error; and the check pass `--apply` runs drops `--quiet`.

## time_zone_grants_test.sh (ultrascan-tickets#1447)

Runs as root in the same images, with `US3_SQL_DIR` mounted (skipped without it), against a server with `skip-name-resolve`, no PAM and a global time zone of +02:00. The instance `uslims3_tz` has its accounts as `instance_grants.php` made them before #1447: ALL on its database at localhost and '%', us3php's ALL, and a desktop user with EXECUTE only. Step 9 is `migrations/4.3.0_instance_procedures.php`, run with `uslims_upgrade.php`'s own `report()`, `report_input()` and `time_zone_grants_remedy()`. Everything below runs twice: without the server's time zone tables, then with them loaded (`mysql_tzinfo_to_sql`). The tests check that:

- with older SQL that reads `mysql.time_zone_name` directly, both the definer and the desktop user see error 1142 without the grant. Step 9 reports the definer and the command to repair the grant, and its check pass refuses to proceed.
- with the access release's `CONVERT_TZ` implementation, both users get UTC after `config()` without that grant. Step 9 recognizes the working routine and requests no corrective action.
- `uslims_permissions.php --time-zone-grants` names both instance accounts, leaves out us3php and the desktop user, doesn't stop at the PAM check, exits 1 and changes nothing;
- `--time-zone-grants --time-zone-grants-fix` grants both SELECT on mysql.time_zone_name, keeping their grants and password; `timestamp2UTC()` then runs for the instance's account and the desktop user: before `config()` it gives NULL without the tables (its `@UTC_DIFF` fallback) and the converted time with them, and after `config()` UTC either way. Step 9 then finds it runs and has nothing to do; a second run finds the grants and grants nothing;
- with the procedures defined by root and not this release's, and the grant revoked, step 9's check and apply report an `[input]` naming the account that would define them and the command, and load nothing: root still defines `timestamp2UTC()`, which still runs. Once granted, the check has the load to do, and the apply loads them with the instance's account and finds `timestamp2UTC()` runs;
- `instance_grants.php` (dbupgrade stage2, dbmigrate stage3) gives a new instance's account the grant at localhost and '%', so the procedures it then loads run `timestamp2UTC()`, and `--time-zone-grants` finds nothing missing.

Once:

- `--time-zone-grants-fix` without `--time-zone-grants` is refused, and `--time-zone-grants` with `--list`, `--gfac-grants`, `--user` or `--system-users`; `--help` lists the options;
- accounts that can load the procedures through other grants than ALL on the instance's own database: through a database pattern (`uslims3%`.*), and through a role granted by another role that is the account's default. For each, step 9 asks for the grant for that account, the remedy grants it for both instances, and step 9 then loads the procedures with it and finds `timestamp2UTC()` runs. An account with a global CREATE ROUTINE grant is named and granted for every instance; roles themselves are not listed;
- routines defined by an account that doesn't exist (at localhost, and at a host name) or by an account at a host name, which the server ignores, fail with error 1449; `--time-zone-grants` reports each, exit 1, and exits 0 once they are gone;
- a `db_config.php` login that can't grant gets an error naming that login and saying it must be MariaDB root or hold GRANT OPTION;
- `time_zone_grant_missing()`, `definer_account()`, `db_grant_pattern_matches()`, `routine_creators()` and `time_zone_grant_accounts()` give the expected answers; the remedy names the command, and no hand-typed time zone SQL is in `uslims_upgrade.php` or `migrations/`;
- a server without LIMS databases is reported, exit 0.

## git_info_owner_test.sh (ultrascan-tickets#1407)

Runs as root in the same images. It takes `git_cmd()`, `git_update()`, `give_back_root_files_cmd()`, `own_checkout_cmd()` and `checkout_real_path()` from `uslims_git_info.php` (and `run_cmd()`/`error_exit()` from `utility.php`). It runs them on a checkout that us3 owns, cloned from an origin with two branches; the second changes a file and adds a directory, as a release does. root's global git config trusts no checkout. The tests check that:

- `git_cmd()` runs git as root with `-c safe.directory` for that checkout only; a status works, leaves `.git/index` alone, and adds nothing to root's global config;
- an update through `git_update()` (a branch change that adds a directory, then a pull) leaves nothing root-owned, `.git` included, with the checkout's owner and group, and us3 can then change the branch itself;
- an update that fails stops with git's error, and still hands back the root-owned files an earlier version left;
- `give_back_root_files_cmd()` leaves a checkout inside the checkout to its own turn, and a checkout that root owns alone;
- a root-owned symlink in the checkout that points outside it is handed back itself (`chown -h`), and its target stays root's, also after the `chown -R` the updates do;
- a checkout reached through a symlink (`/opt/ultrascan3` -> `/home/<someone>/ultrascan3`) behaves like a real one: it's trusted by its real path, so a status as root works on git 2.43; an update leaves nothing root-owned; and the hand-back and `own_checkout_cmd()` (the `chown -R` the updates do) change the checkout, not only the link;
- no git call in a checkout in `uslims_git_info.php` goes around `git_cmd()`.

## clusters_test.sh (ultrascan-tickets#1411, #1418)

Runs as root in the same images. It runs `uslims_clusters.php --compare` and `--slurm-memory` on a fixture document root (a `global_config.php`, its template, common's `VERSION` and a stand-in for `jobsubmit::site_directive_error()`), with no `db_config.php`. A stand-in `scontrol` prints `fixtures/slurm/{off,on}-*.txt`. These were cut from a Slurm 26.05.5 host before and after us3lims-roles' `upgrade-lims-slurm` turned its memory limits on (`RealMemory` 15809, `DefMemPerCPU` 988). The tests check that:

- `--compare` shows a value that differs, keys and entries only one side has, and not what is the same;
- with common at 4.3.0-dev, an active entry gets a problem line for no `env_script_lines`, a remote entry for no `status_script`, a `mempercore` that `sbatch_directives` override, and what `site_directive_error()` refuses; an inactive entry gets none;
- with common at 4.2.0, the entries are still compared, with no problem lines, and a note says why;
- `--slurm-memory` with the limits off names what is missing, says a job with no memory request has no limit, and says Slurm refuses one that asks for memory;
- with the limits on, a job with no request is held to `DefMemPerCPU` times its tasks, a `mempercore` past `RealMemory` is refused, and a `--mem=4G` directive is read as 4096 MB;
- with stand-in `slurmd -C`, `mariadbd --verbose --help` and `ps`, the recommendation is memory minus MariaDB's buffers and 1 GB minus the headroom: `RealMemory` 15921 MB, `DefMemPerCPU` 995 MB. `recommended_slurm_memory()` also covers a large host, no MariaDB, a MariaDB holding more than its buffers, and a host too small for any;
- with no `scontrol`, it says so and still lists the local entries;
- `--compare` alone prints no instance listing, while `--compare --list` goes on to it;
- `--compare` lists by name the settings that differ, and those only one side sets, and says how to see their values. `--compare --cluster` compares only the entries named (repeatable, or `a,b`), each value in full, the template's for a key this host lacks, with the command that copies keys; it names an entry only the template has, with the command that adds it, and one neither has. Each command it names carries the same `--wwwpath`; `--compare --setting` shows the settings named, both values in full or "(not set)"; `--cluster` without `--compare` is refused;
- `slurm_mem_mb()`, `slurm_records()`, `slurm_config_values()` and `mariadb_help_values()` read Slurm's sizes, `-o` records, `show config` lines and MariaDB's settings.

## clusters_edit_test.sh (ultrascan-tickets#1411, #1418)

Runs as root in the same images. It runs `uslims_clusters.php --add`, `--edit`, `--activate`, `--deactivate` and `--set-from-template` on a fixture document root: a `global_config.php` with a `$subport` reference and a later line that sets one entry, and a `uslims3_newlims` list with double-quoted keys; for lists of entries, a second `global_config.php` written with trailing commas and its own template. The tests check that:

- a dry run shows the change as a diff, changes nothing and makes no backup directory;
- `--add --from` copies the source entry's own text (`$subport` included), placed right after it. `--set` changes a key in place, or adds it on a line of its own, lined up with the others;
- `--apply` writes a file that parses, and the new entry reads as the source with the `--set` keys. Every other entry reads as before. Owner and mode are kept. The original goes into a backup directory (mode 700, copies 600), with a log of the command and the change;
- an existing name, a missing source, a name with a space, `--add` with no source, `--set` without `--add`, `--apply` alone and an edit with a report are refused;
- `--set` reads a JSON array, a JSON string with a line break and plain text, and writes PHP literals. `--from-template` copies the template's entry;
- after `--add` or `--activate --apply` leaves the entry active, a stand-in `cluster_status.php` runs as us3, from gridctl's directory, with us3's HOME. `--deactivate` and an entry added inactive don't run it. A missing one is said so, and a failing one gets the command to run by hand, while the edit still succeeds;
- `--edit name --set key=value` changes a key of an existing entry where it stands and adds a new one on a line of its own, lined up; nothing else changes. A key already at that value is said so, and an active entry's edit runs `cluster_status.php`. `--edit` with no `--set`, of a missing entry, or with `--in-lists` is refused, as is one a later line would undo;
- `--activate` and `--deactivate` change `active` only, and with `--in-lists` do the same in the instance list. An entry already in that state is left alone;
- `--add --in-lists` copies the source's list entry in the list's own quotes, backs the list up too, and warns that the roles may replace the `uslims3_newlims` list;
- an edit that a later line would undo is refused, with that line named, and nothing is changed;
- a `global_config.php` with a setting made from `__DIR__` (`$site_data_dir = __DIR__ . "/data"`) takes an `--edit`, dry run and `--apply`, also through a symlinked document root and a relative one (`--wwwpath ../www`): the result is checked in the file's own directory, compared resolved, so the setting reads as in the file, and no check file is left there;
- run as an account that can't write the file's directory, it is refused at that check; one that may write the directory but not the file is refused at the write; either way before anything is written;
- `--edit name --set-from-template a,b` shows the template entry's values as a diff, changing a key where it stands and adding one the entry lacks; `--apply` writes them, nothing else changes, and the log says they came from the template. A key already the template's is said so. `--from-template entry` takes the keys from another template entry, and a value with the template's `TODO` is noted;
- `--set-from-template` is refused, changing nothing, for an entry the template lacks (it says to name one with `--from-template`), a key the template entry lacks, a key also given by `--set`, with `--activate`, with `--from`, and an empty name in the list; `--edit --from-template` with `--set` alone is refused too;
- `--set-from-template name,name` without `--edit` changes a setting's last top-level assignment where it stands (one in `uslims_upgrade.php`'s block included, leaving an earlier one alone) and adds one the file lacks before `$cluster_details`; dry run and `--apply`, with owner, mode and backup as for an entry. A setting already the template's is said so, an array setting is copied, a `TODO` value is noted, and no `cluster_status.php` runs. `$cluster_details`, a setting the template lacks, and settings with `--set` or `--compare` are refused;
- `--edit a,b,c --set-from-template status_script`, on entries written with trailing commas (`'k' => v,` lines; one in `var_export()`'s `array (` form with a comment after its last key, one whose last key has no comma), is one change: one diff, one backup directory holding one copy of `global_config.php`, one log line, and `cluster_status.php` run once, for the active ones. Each new line ends with a comma as its entry's lines do (a last key without one gets one), none starts with one, and a comment stays on its line. A rerun says each entry already has the value. `--edit` repeated is one list, and `--edit a,b --set` sets the key in each;
- a list is all or nothing: an unknown entry, an entry the template lacks, a key the template lacks for one entry, or an entry a later line holds (named) is refused, and global_config.php is left as it was, the other entries included, with no backup directory and no `cluster_status.php` run. An empty name in the list, `--add a,b` and `--edit` with `--activate` are refused;
- `--deactivate a,b` and `--activate a,b` change both in one change (an entry already in that state is said so); activating runs `cluster_status.php` once. `--activate a,b --in-lists` makes one change per list, the site's one-line list getting both on its line, all three files in one backup directory;
- when a file doesn't read back as intended (here, a list that reads otherwise once written, the last of three files), the run fails, saying so, and `global_config.php` and both lists are put back as they were, with owner and mode, and no `cluster_status.php` run;
- a new key or entry follows its array's comma style: trailing (with or without a comma after the last key, a comment after it, lined up, `array ( )`), leading (gridctl's, a comment after the last key, one key), inline (with a trailing comma, one key), and an entry added after another in either multi-line style; the most common style wins;
- the commands that `uslims_upgrade.php`'s `[input]` for a missing `env_script_lines` prints (the template's copy and the `--set` one), and the one `--compare` prints, name the selected document root with `--wwwpath`, quoted for the shell (its name has a space and a quote in it). Run as printed, by a copy of the tool whose default root is a second fixture root, they set `env_script_lines` in the selected root's `global_config.php` (the template's value, and the `--set` placeholder as one word) and leave the default root's as it was; the same command without `--wwwpath` edits the default root;
- `php_value_text()`, `cluster_set_option()`, `php_string_value()` and `php_key_like()` give the expected results. So do `name_list_option()` (`a,b` lists), `php_top_level_assignments()` (only top-level `$name = ...;`), `setting_set_text()` (in place, before `$cluster_details`, before `?>` or at the end) and `template_placeholder()`.

## clusters_slurm_test.sh (ultrascan-tickets#1411)

Runs as root in the same images. It runs `uslims_clusters.php --slurm-memory-on` and `--slurm-memory-off` against stand-ins for `systemctl`, `scontrol`, `slurmd`, `sbatch`, `squeue`, `ps` and `mariadbd`. The stand-ins read the fixture's own `slurm.conf` and `cgroup.conf`, in a temporary directory named by `SLURM_CONF`, so Slurm "reads" what the tool wrote. The probe job reports a limit from those files; `PROBE=bad` makes it report a wrong one. No system file is touched. The tests check that:

- a dry run shows each change as a diff, with the recommendation's values, and writes and restarts nothing;
- `--apply` with given values writes them, each in its place (a commented `#TaskPlugin=` line taken over, `cgroup.conf` made with mode 644 when missing). It restarts `slurmctld`, then `slurmd`, backs up and logs (the probe included), and the same again changes nothing;
- `--slurm-memory-off` drops `_Memory`, comments out `DefMemPerCPU` and sets `ConstrainRAMSpace=no`, keeping `RealMemory`; on again takes the commented line back;
- a probe with the wrong limit stops with an error, puts `slurm.conf` back, removes the `cgroup.conf` it made, and restarts Slurm with them;
- queued jobs, an `squeue` that fails (exit 1, a message on stderr, nothing on stdout: the queue is unknown, so neither file is written, nothing restarts and no backup directory is made, on or off), a `RealMemory` above the host's memory, a run as us3, several nodes, an unsupported `SelectTypeParameters`, `--real-memory` with off, and another mode are refused before anything changes;
- `slurm_conf_edited()` replaces, takes a commented line, comments out the rest, inserts after a named line, appends and sets `RealMemory` as us3lims-roles' `slurm_conf_tool.py` does; `slurm_conf_nodes()` and `slurm_probe_problem()` give the expected results.

Run against a copy whose probe check always passes, the bad-probe checks fail.

## upgrade_heartbeat_cron_test.sh (ultrascan-tickets#1415)

Runs as root in the same images, since step 6 writes `/etc/crontab`. It runs `uslims_upgrade.php` step 6 alone, as `upgrade_cluster_settings_test.sh` runs step 3, with gridctl in a fixture directory and a stand-in `crontab` for us3's. The tests check that:

- `crontab_with_heartbeat()` appends the line, marked `#lims-upgrade#`, after the text and ends in one newline; `cron_places_running()` counts a commented-out line that runs the script, and not one that only names it;
- `lims_cron_line_program()` (`utility.php`) finds the program a line runs through `cd dir;`, `cronic`, `nice -n`, `timeout`, `env`, `flock`, `sudo -u`, `su - us3 -c "..."`, `runuser`, `sh -c`, assignments and php options, for the roles' and gridctl's line formats, `@reboot`, and a script run directly; `exec`, `command`; `test -f`, `ls`, `grep`, php in a mode that doesn't run the script (`-l`, `--syntax-check`) and `bash -n` run nothing, nor does prose in a comment; a commented-out line counts only when asked;
- an inventory line in `/etc/cron.d` that runs `test -f` on the script doesn't count: `--apply` adds exactly one marked line, leaves the inventory line alone, and a rerun adds no second one; nor does a lint job (`php -l` on the script), next to which `--apply` adds exactly one marked line;
- with no `dispatch_heartbeat_check.php` in gridctl (before 4.3.0), step 6 says nothing about it and leaves `/etc/crontab` alone;
- `--check` lists the addition as a pending change, naming the line, and writes nothing;
- `--apply` adds it at the end of `/etc/crontab` as one change, keeps every other line, and backs up the original; the roles' printed restore (`sed ... s/^#lims-upgrade#//`) turns it into the line the roles' own cron task writes;
- a rerun finds it and adds no second line;
- a line in `/etc/cron.d`, even commented out, or gridctl's `crontab_us3.txt` line in us3's crontab, counts, and `/etc/crontab` is left alone;
- with us3's crontab unreadable, nothing is added, with a note;
- with no `/etc/crontab`, one is created holding the line and listed in `created.txt`;
- the line goes in below a comment line saying what it does (ultrascan-tickets#1449); a heartbeat line an earlier run added without one gets it, by `--check` listed and `--apply` written (backed up, one change), right above the line, and a rerun leaves it; a line under any other comment, the roles' `#Ansible:` one included, is left as it is.

## upgrade_cron_modes_test.sh (ultrascan-tickets#1416)

Runs as root in the same images, since the modes write `/etc/crontab`, `/etc/cron.d` and us3's crontab (through a stand-in `crontab`). It runs `uslims_upgrade.php --cron-off` and `--cron-on` whole, on crontabs laid out as the roles leave them, plus a line off on purpose, an unrelated line, a symlink in `/etc/cron.d` and a leftover `gridctl.php` line in us3's crontab. The tests check that:

- `crontab_lims_off()` marks only lines that run a LIMS program, not an inventory job's `test -f` on one, and a second call changes nothing; `crontab_lims_on()` unmarks all but a retired gridctl line, and lists a LIMS line commented out without the mark;
- a dry run lists each line it would change, reads a symlinked `/etc/cron.d` file once, runs no other step, and changes and creates nothing;
- while live, a monitor started through `exec /usr/bin/php .../jobmonitor.php` blocks step 1's idle check, and the inventory and lint (`php -l`) lines don't;
- `--cron-off --apply` marks exactly the live LIMS lines in all three places, the `exec`'d monitor among them, leaves the inventory and lint lines running, keeps the link a link, and keeps the run's report; step 1's idle check then sees no live LIMS line; `/etc/crontab` and a distinct `/etc/cron.d/crontab` are backed up as `crontab` and `cron.d_crontab`, each byte for byte, so both restore as the README's table says, and us3's crontab as `us3.crontab`; a second run changes nothing;
- `--cron-on` lists the retired controller it leaves off and the line off on purpose it leaves alone; with `--apply` the crontabs are as they were before `--cron-off`, the inventory and lint lines, the `exec`'d monitor and `/etc/cron.d/crontab` included, except that the retired controller stays off and step 6's heartbeat line is on; a second run changes nothing;
- `--cron-off` with `--cron-on`, or either with `--status`, is refused; with us3's crontab unreadable the run fails, saying so, and still turns off the lines elsewhere.


## job_dir_test.sh (ultrascan-tickets#1422)

Runs in the same images. `uslims_jobs.php --getrundir`, `--getrun` and `--copyrun` take a request's run directory from the last `cd` line of its job script (`HPCAnalysisResult.jobfile`), through `utility.php`'s `job_dir_from_script()`. A remote job runs in `<workdir>/ultrascan/<submitting host>/<database>-<request>`. The tests check that it takes the last `cd` line when the cluster's env_script_lines change directory first, and that it takes none from a script without one, from no script, from a `cd` with characters submission refuses, or from a CRLF line. A relative workdir is kept as it is.
It also checks `test_copy_host()`, the name `--copyrun` files a test copy under: `listen-config.php`'s `$host_name`, lowercased, and none while it is unset, still the template's placeholder, or not a host name.

## jobs_getrun_test.sh (ultrascan-tickets#1422)

Runs as root in the same images, and runs `uslims_jobs.php` as us3 against a throwaway MariaDB, with `'localhost' => true` cluster entries and a stand-in `rsync` that copies between local paths:

- `--getrundir` names the directory a job's script changed into, and the layout before #1422 for a request whose script names none, exiting 0 for both;
- with an account that can read the request but not its result, `--getrundir` and `--copyrun` exit non-zero, saying the job's script could not be read: they name no directory and fetch nothing;
- two LIMS hosts each copying their own request 42 of `uslims3_Demo` into one shared work area get `<workdir>/test/<host>/uslims3_Demo/42` each, holding their own job's files;
- `--copyrun` exits non-zero while `$host_name` is still the template's placeholder.

## binary_backup_progress_test.sh (ultrascan-tickets#1442)

Runs as root in the same images. First `tests/progress_test.php` checks `progress.php`'s parts:

- `run_cmd_progress()` returns what `run_cmd()` returns, byte for byte: the verify's sha256 pipeline over file names that end in whitespace or hold a backslash, a newline or a byte that isn't UTF-8, and output with blank lines, without a last newline (also after a line of blanks or one that ends in blanks), with a line's blanks and its newline in two reads, or on stderr; a command that fails stops with `run_cmd()`'s message and exit status; with `$debug` set, the command is echoed first;
- the sha256 plan's running byte totals follow `LC_ALL=C sort -z`'s order, and it places only the files of at least 0.01% of the total (with 20,001 files, two); the copy's measure counts regular files and not symlinks, as `find -type f` does, and sees a file grow between two looks;
- to a log, a line every interval with the percent rising, an ETA, the bytes, the rate and the files, then a last line at 100% with the time it took, and no carriage return;
- on a terminal, one line rewritten in place with `\r`, drawn at once, never wider than the terminal (`COLUMNS` 80 and 40), ended by one newline; when the terminal narrows from 80 to 40 columns while it runs, the next draw, blanks over the line before included, fits the 40;
- with a stand-in `sha256sum` that reads a file slowly, the measure moves inside the file it has open (`/proc/<pid>/fdinfo`), and the pass still returns the real lines;
- the percent never rounds up to 100, the ETA counts a later pass's bytes, and the durations, sizes, rates and clock read as they should.

Then it backs up a throwaway MariaDB's datadir (the system tables and an InnoDB table of 40 MB), with a stand-in for `service mariadb stop|start`:

- to a log: the same `cp -rp` line as before, then a last line for the copy and one for each verify pass, each at 100% with all the datadir's files; no carriage return; the backup verifies;
- the backup has the same types, modes, owners, mtimes and sizes as a plain `cp -rp` copy of the stopped datadir, and as the datadir; the datadir checks against its `SHA256SUMS.txt`, which is the verify pipeline's output as before;
- on a terminal (through `script`): each phase's line is redrawn in place up to 100%, none wider than 79 columns; the backup verifies and the server is restarted;
- `--no-checksum`: the copy's line, no sha256 progress, and the backup verifies;
- with 250,000 more (empty) files in one directory, and one more whose name ends in a space (so one sha256sum line has a space before its newline), under PHP's default `memory_limit` of 128M: the backup verifies, writes its three manifests and reaches the restart prompt, and `SHA256SUMS.txt` lists that name without its trailing space, as before.

## stage2_skip_db_test.sh (ultrascan-tickets#1446)

Runs as root in the same images, end to end on one server set up as a host on the previous release (latin1 by default). The instances and shared databases come from the previous release's us3_sql (`US3_SQL_PREV_REF`, which tests/run.sh mounts with the release's, stopping before any test if either ref cannot be archived or has no us3.sql); one instance also has a column that the release's us3.sql does not define, with data in it, and a routine of its own. The tests check that:

- stage1 exports every instance;
- stage2 refuses `--db` with `--skip-db`, an option without its argument, an unknown option, and an option with no dbhost after it (or too many arguments), printing the usage, exiting non-zero and making nothing (with no arguments at all it still prints the usage and exits 0); a name not on the server, before the package is extracted; and a name with no dump in the package, dropping nothing;
- without an option, the preflight refuses the extra column and drops nothing, and nothing is said about skipping;
- `--skip-db` leaves that instance byte for byte as it was (its dump with routines, its accounts' grants, its metadata row), latin1 with its UTF-8 text unrepaired, names it at the start, in the record counts and at the end, and nowhere else; the other instances are rebuilt as utf8mb4 with their text repaired and the release's tables;
- `--db` rebuilds only the instance it names and reports the others as left untouched this run (the closing note on the old schema is only for those not yet upgraded);
- after `uslims_charset.php --convert-shared --apply` and the server's default switched to utf8mb4 (step 8 of "Upgrading a host"), `uslims_upgrade.php`'s character set check passes, and its step 9 fails the skipped instance only: `--check` and `--apply` exit 1 with both failure totals matching the skipped instance's schema diagnostics, `--apply` is not refused, prints no closing steps, converts the skipped instance's people_audit to UTC and loads no routines into it.

The run of `uslims_upgrade.php` is a copy that jumps from the character set check to step 9's per-instance loop, since steps 0 to 8 need a whole host, and runs no `dispatch_instance_tables` (it needs common's `class/dispatch_schema.php`).

## dbupgrade_progress_test.sh (ultrascan-tickets#1445)

Runs as root in the same images, with us3_sql mounted as for `charset_test.php`. dbupgrade's stage1 and stage2 show the progress of their long phases (`progress_db.php`). It starts a throwaway server on the default socket, with root's password in the stages' `my.cnf` and `db_config.php`. First `tests/progress_db_test.php` checks the parts:

- the plans list exactly the statements `charset.php` makes, each once: the check (a scan per text column, one per unique key), the record (a fingerprint per table, the text lengths) and the import's (a repair per listed column, a fingerprint per table);
- watched, those reads give the same report, the same record file byte for byte, the same repaired import and the same error for a statement that fails, and the connection stays usable after it. The watcher is called while a statement runs: so that this holds on a machine of any speed (84-1 in #1445's review), the watched check is held on a row lock until a call of the watcher has found it waiting;
- to a log: while one statement reads 300,000 rows the percent moves with the rows the server reads; each line has the place (i/n), the ETA, the rows per second and the table; the percent rises and stays under 100 until the last line, which has the time it took; a step over two databases ends with one line for both. So that this holds on a machine of any speed (84-1 in #1445's review), the statement is held on a row lock a third and two thirds of the way through, each until a sample has found it waiting; the same step not held, which may end before the first sample, ends with the same last line and the same fingerprints;
- a dump's lines name the table mysqldump reads, k of n; compression and an import follow how far the compressor or zcat has read the file; a package grows to its files' bytes; each run returns what `run_cmd()` returns, and one that fails stops with `run_cmd()`'s message and status. The dump and the compression run twice: as fast as they go, when they may end before the first sample and only the last line is checked, and through a pipe that passes a quarter of their bytes a second, so that they take at least 4 seconds and the lines between are checked; paced, the dump is the same and the compressed dump holds it;
- the record counts of two databases are one display with one last line, and their files are `table_record_counts.php`'s;
- the dumps read with the progress give the same tables and columns (`dump_insert_columns()`);
- on a terminal (through `script`), a line the script writes takes the open progress line's place, which is drawn again below it, and an `error_exit()` message starts on a line of its own; when the terminal narrows from 80 to 40 columns while a line is open, the blanks that take its place fit the 40 (as #1442's review, 81-2, asked of the redraw); not on a terminal, the output is the script's as it writes it.

Then both stages run on three latin1 instances built from the latin1 us3_sql (`/us3_sql_base`): one with 40 MB of raw data and 60,000 models, one nearly empty, one with UTF-8 stored in latin1.

- to a log: both exit 0, with no carriage return; each long phase ends with a line at 100% with the time it took, the place (i/n) and, as fits the phase, the bytes and their rate, the rows per second, or all its tables: stage1's character set check and record counts (one line for the 3 databases), each export, fingerprints and compression, the package; stage2's extraction, the reading of the dumps, each import and content check, the record counts. An export's line comes between its `starting:` and `complete:` lines; each source table retains its record count, new tables are empty except for one version sequence row, 12 policy records and one session issuer, and the content matches the export's fingerprints;
- the same instances through the base's dbutils (`BASE_REF`, from /repo's git; by default `502cfdf`, the access upgrade with the same schema and no progress output, and a failure when that revision isn't in the clone, as in a shallow one): the same exit statuses; the output line for line after accounting for progress lines and the expected pre-replacement rehearsal and repair messages; the package's file list and contents (excluding dump dates and checking counters against the source server because the historical exporter omitted some counters); the imported databases including routines and triggers, adjusting the procedure marker only for older baselines without trigger checksums and verifying the foreign-key completion record and destination web and token grant checksums separately; the import's record counts; and, with each stage under PHP's default `memory_limit` of 128M, a peak memory within 2 MiB of the base's (PHP takes memory in 2 MiB pieces);
- on a terminal: each phase's line is redrawn in place up to 100%, no wider than the terminal less one column, and the stages' own lines are those they write to a log;
- stage2 with `--skip-db` (#1446): the place (i/n) and the totals count only the dbinstances it processes, and no progress line names the one it skips.

## inventory_test.sh (ultrascan-tickets#1443)

Runs as root in the same images, against a throwaway MariaDB. The instance inventory (`utility.php`'s `lims_instance_inventory()`) takes the tenants from the database list alone: each `uslims3_*` database is served from `uslims3/<dbname>`. The host has two tenants, one with a plain `config.php` and one whose `config.php` loads the shared base and its overlay, webinfo's and newinst's own configs, and leftover directories no database points to: a retired instance's checkout, a `.bak` copy of the overlay instance's docroot, a copy of the plain one's, a config that can't be read, a `VERSION`-only and a loader-only remnant, and a config naming a server that doesn't answer. The tests check that:

- the tenants are exactly the databases, each at `uslims3/<dbname>`, with no error and no note; the overlay instance resolves through its base to its overlay, and webinfo's and newinst's newus3 configs are still the host configs;
- none of the leftovers is named by the inventory, `uslims_upgrade.php --check` (which reaches step 0 with both tenants), `migrate_people_audit_utc.php`, `uslims_git_info.php` (which lists both tenants' checkouts and newinst's), `uslims_domain_info.php`, `uslims_clusters.php --list` or dbmigrate's `stage2_export_databases.php`;
- a tenant database with no `uslims3/<dbname>`, a config naming another database, an overlay docroot whose `config.php` loads another instance's overlay, and a config naming another server each stop `uslims_upgrade.php --check` before step 0, naming the database and the path, and the refusal names no leftover;
- no tool scans `uslims3/` for instances, and each tool the ticket names calls `lims_instance_inventory()`.

`stage2_export_databases.php` reads its metadata with SimpleXML, so the images install `php-xml`.

## upgrade_preflight_test.sh (ultrascan-tickets#1449)

Runs as root in the same images. It takes step 1's functions from `uslims_upgrade.php`. The tests check that:

- `cleanup_claim_dirs()` gives only the job directories of the jobs gfac.analysis lists, as `<gfacID>` or `<gfacID>@<cluster>`, and of a running jobmonitor's job, whose row its cleanup may have deleted; a database or job name that would leave the job log is skipped, and with no job and no monitor no directory is looked at. `cleanup_claims()` finds a fresh claim and one whose owner runs there, and not an abandoned one, nor a live claim in a directory nothing names. Step 1 calls them, and no longer globs `joblog/*/*`;
- `ultrascan_processes()` and `ultrascan_process_lines()` list each program running from /opt/ultrascan3/bin by user (`alice: us (pid 4100), us_somo (pid 4105)`), leaving out this script's own processes and a process that only names the path; on real processes of two users, step 1's `ps -eo pid=,user:32=,args=` lists them apart;
- `--help` says `--site-admin-email` takes one address, why, and what to give for several, and a list (with a comma or a space) is refused, saying so.

## upgrade_ssh_keys_test.sh (ultrascan-tickets#1449)

Runs as root in the same images. It runs `uslims_upgrade.php` step 4 alone, as `upgrade_cluster_settings_test.sh` runs step 3, with stand-ins for `su`, `ssh` (`-G` too), `ssh-keyscan` and `ssh-keygen`: the images have no OpenSSH. An entry's login host is mapped by us3's ssh configuration to the end of a tunnel, `localhost` with the entry's port. The tests check that:

- `ssh_g_values()`, `ssh_host_key_target()` and `host_keys_for_target()` read `ssh -G`, give the name ssh looks a key up as (`[host]:port`, the host off port 22, or the `HostKeyAlias`), and put an alias on fetched keys;
- with the key in known_hosts where us3's ssh reaches the login, ssh passes with no FAIL, `ssh -G` runs as us3, a note says where ssh goes, and known_hosts is left alone;
- with no key yet, `--check` proposes the one fetched from the tunnel's end and writes nothing; `--apply --accept-host-keys` records it as `[localhost]:22035` (us3's, mode 600), and ssh then passes;
- with a `HostKeyAlias`, the key is recorded under the alias;
- without a mapping, or when `ssh -G` fails (a note), the entry's own host and port are used, as before.

## charset_server_default_test.sh (ultrascan-tickets#1449)

Runs as root in the same images, with the container's own MariaDB started from the image's real option files, and a stand-in `systemctl` that restarts it. `uslims_charset.php --server-default` does README.md's "Upgrading a host" step 8 for the server's default. The tests check that:

- `mariadb_server_options()` reads the option files in the server's order (an `!includedir`'s `*.cnf` sorted, an `!include` where it stands, a line after the `!includedir` last), the server's groups only, `_` as `-`, without `loose-`, and a version's own group (`[mariadb-10.3]`) only for that version; the overrides name the file and line the server reads after the drop-in, or a drop-in it doesn't read at all; `charset_print_defaults_values()` reads `my_print_defaults`, and `mariadb_major_minor()` the server's `VERSION()`;
- on the container's own server, a later file's group for another MariaDB version is neither refused nor listed, as `my_print_defaults --mysqld` doesn't read it either, while the server's own version's group is refused;
- a dry run shows the server's default, the file and its text, and the restart, and changes nothing;
- an option file read after the drop-in that sets another default (a later `/etc/my.cnf.d` file, a line of `/etc/my.cnf` after its `!includedir`), another client running a statement, and a run as another account than root are refused, changing nothing;
- a restart that fails: the file is taken away again and MariaDB restarted with the old default; with a drop-in already there (root's, mode 600), its text, owner and mode are put back, and the message says so;
- a drop-in that is a symbolic link (to a file of root's, mode 600) is refused by the dry run and by `--apply` with a failed restart armed, exit 1, naming what it points to: the link, the file it names (text, owner, mode) and the server are as they were, nothing saved; so is a directory at that path;
- `--apply` writes the README's file (mode 644, root's), restarts MariaDB once, and the server's default is then utf8mb4 with utf8mb4_unicode_ci, as `my_print_defaults` reads it too; a rerun has nothing to do and restarts nothing; a file with another text is saved outside the option directories (mode 600) and replaced;
- README.md's step 8 and `uslims_upgrade.php`'s refusal name the tool, with no hand-written drop-in.

## git_info_checkout_in_place_test.sh (ultrascan-tickets#1449)

Runs as root in the same images. `uslims_git_info.php --checkout-in-place` on a webinfo copied into place from an old release (no `.git`, no `VERSION`), with its `config.php` (root's, mode 600), a root-owned directory with a file in it, a stray file and an instance that is its own checkout under it. root's and us3's git read the repository's GitHub URL as a local fixture origin, so nothing is fetched from the network: each rewrite is set from a fixture repository (`git -C`, as the test may run from a linked worktree, whose `.git` file names a directory outside the container) and the test stops, exit 2, when one can't be set. The tests check that:

- a directory (holding an operator's file) where the release has a file, and a file where it has a directory, are named by the dry run and refused by `--apply`, exit 1, with the operator's file kept and nothing changed or saved;
- once they are moved away, a dry run lists the files that differ from the branch and those missing, and changes nothing;
- `--apply` makes it a checkout of the branch in `$repo_branches` (tracking `origin/<branch>`, no local change), its tracked files the branch's, the missing ones added in a new directory; `config.php`, the stray file and the instance checkout are as they were; what it wrote (`.git`, the replaced and added files, the new directory) is the directory's owner's and group's, while the untracked root-owned files keep their owner and mode; the replaced file and `config.php` are saved first (mode 600); us3 can then pull in it;
- a rerun has nothing to do; a branch that can't be fetched, one not set in `$repo_branches`, a directory the tool doesn't know and `--apply` alone are refused, changing nothing;
- with a throwaway MariaDB holding two tenant databases: an instance directory that is an untracked copy of dbinst (as step 0's remedy names one) is refused with `--no-db`, saying it is known from the database inventory; without it, the dry run and `--apply` make it a dbinst checkout, its `config.php` kept; an instance directory the inventory has a problem with (no config for its database) is refused.

`upgrade_log_test.sh` checks the other half: step 0 says such a webinfo is not a git checkout, names its repository (us3lims_webinfo, not an empty name), and gives this command.

## webroot_backups_test.sh (ultrascan-tickets#1448)

Runs as root in the same images, which have httpd for it: the tool moves files other accounts own into `~us3/lims/etc`, and step 7 writes `/etc/httpd/conf.d`. The test serves a fixture web root with httpd and fetches from it. Every copy holds a stand-in password, which no output may show. The tests check that:

- `webroot_backup_kind()` calls every backup name of `config.php`, `global_config.php`, `listen-config.php` and an `.ini` served (`~`, `#...#`, `.swp`, `.swo`, `.bak`, `.orig`, `.save`, a date, a number, emacs' `.~1~`, `-save`, `.phps`, upper case, an instance's `.legacy-<time>`, a `.template~`), and, with Apache's PHP handler not known, a copy whose name ends in `.php` (not `.phtml`, `.phar` or `.PHP`) run by PHP; with the handler known, only a copy it takes is run (`\.php$`: not `.phtml` or `.phar`; RHEL's `\.(php|phar)$`: `.phar` too; no handler: not even `.php`; not where the handler's `<Directory>` leaves the copy's directory out); and none of the live files, the shipped `.template` files, dbinst's overlay candidate, other files' `~` copies, `jquery.init.js`, or an emacs lock link;
- the Apache reader (`apache_files_sections()`, `apache_backup_facts()`, `apache_denying_files()`, following the include tree) finds the conf step 7 installs, under its web root only, and included outside any `<VirtualHost>`; a rule outside any `<Directory>`, in `<Directory />` or a matching `<DirectoryMatch>`, `<Files ~>` with `Deny from all`, inside `<IfModule>` of a loaded module or `<IfModule !module>` of one that is not, a line continued with a backslash; and not a rule for `~` and `#` alone, `Require all granted`, a commented-out rule, a rule for a directory below the web root, one that refuses every file, one inside a `<VirtualHost>` (with or without its own document root), step 7's conf included inside a `<VirtualHost>`, inside `<IfModule>` of a module not loaded (or with the loaded modules unknown), `<IfDefine>`, `<If>` or `<Location>`, a `Require all denied` beside another `Require`, or one inside a nested `<RequireAny>`; it reads RHEL's php.conf as running `.php` and `.phar`, and neither a PHP handler inside a `<VirtualHost>` nor `php-source` as running anything;
- `uslims_webroot_backups.php`: no option prints the help and exits 1; `--check` with `--apply`, or a missing web root, is refused; `--check`, with the LIMS image's `\.php$` PHP handler in Apache, lists every copy once (in instance docroots, `common/`, the Airavata bridge's `.ini`, deep in a data directory, a link, a name with spaces, `.phtml`, `.phar` and `.PHP` copies, two in a directory outside the web root reached through a link), none of the files that stay (the live `config.php` files, `global_config.php`, the `.ini`, templates, a `.php`-ending copy, a `.git` directory, a directory named like a copy), scans a link back into the web root once, exits 1, and changes nothing; `--apply` as another account than root is refused and changes nothing;
- `--apply` moves every copy into one new `~us3/lims/etc/webroot-backups-<time>-pid<pid>`, root's, mode 700, every directory in it 700, each at its path under the web root with its contents, owner, group, mode and time (a link as the link); the files that stay are untouched; `moved.txt` (600) lists each with its mode and owner; it scans again, finds none left, exits 0 and says how to put one back; a second run finds none and makes no directory; a copy on another file system (the container's `/dev/shm`) moves the same way;
- an account that cannot read a directory under the web root, or one a link there leads to, gets "could not scan" and exit 1, never a clean web root; a link to a parent of the web root is reported, not followed (exit 1); with Apache's configuration broken the tool says it could not read it and leaves only `.php`-ending copies; with RHEL's `\.(php|phar)$` handler it leaves a `.phar` copy;
- step 7 alone, with `common/` a link to a directory outside the web root and the backup rule only in another virtual host (`*:8080`, its own document root): before it, Apache serves `config.php~`, password and all, `global_config.php.bak` through the link, and a `.phtml` copy; `--check` lists `lims-deny-backups.conf` as a change, naming the rule in the other virtual host as not counting, FAILs each copy of a credential file (the ones through the link once, the `.phtml` one, not a `.php` one), names the tool, prints no password and writes nothing; `--apply` writes the conf (root's, writable by root only, not in `created.txt`), `httpd -t` passes, and Apache then answers 403 for `config.php~`, `#config.php#`, `.config.php.swp`, `.bak` (through the link), `.orig` and `.save`, and still serves a dated copy and the `.phtml` one (which only the scan finds) and ordinary files; a rerun changes nothing; a conf of that name that refuses only `~` and `#` is rewritten, backed up first; another loaded file with the rule is enough; `--skip-deny-backups` installs nothing, with a note; a conf Apache rejects is removed, or the one it replaced put back byte for byte; a broken Apache configuration gets a note; in Debian's layout (`conf-available`, `conf-enabled`, stand-ins for `a2enconf`, `a2disconf` and `apache2ctl`) the conf is installed and enabled, and when Apache rejects a rewrite a conf that was disabled is put back disabled, one that was enabled stays enabled, and a new one is removed with its link; with RHEL's `\.(php|phar)$` handler a `.phar` copy is no FAIL, and with `\.php$` it is; once the tool has moved the copies, step 7 fails nothing;
- step 10 alone, with a stand-in for dbinst's checker: its other failures stay notes, a backup of a credential file that step 7 did not list is a FAIL, and one step 7 listed is not reported again.

## Optional bufferLink recovery

Build the pinned undrop submodule's c_parser for the test image architecture.
Mount its directory read-only at `/parsers` alongside the usual test mounts
when running `tests/in-container.sh`. The recovery check copies two real
tablespaces under a MariaDB export lock, then recovers each into a versioned
destination. This test only runs when the parser is mounted.
