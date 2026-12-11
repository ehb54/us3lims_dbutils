# Tests

Regression tests that run in throwaway containers, never against a real server.

```
tests/run.sh            # both platforms
tests/run.sh el10       # one: el8 (OL8, MariaDB 10.3, PHP 7.4) or el10 (OL10, MariaDB 10.11, PHP 8.3)
ENGINE=podman tests/run.sh
```

It exits non-zero if a test fails. The first run builds the images, `us3lims-dbutils-tests:el8` and `:el10`; remove them with `docker rmi` (or `podman rmi`) when done. On a shared host with rootless podman, give podman its own `--root`, `--runroot` and `--tmpdir`.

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
  - a syntax error whose server message quotes the password is reported by its number only;
  - with a password policy that rejects every password, each grant is reported as error 1819;
  - neither report holds any part of a password.

## upgrade_log_test.sh

Runs as root in the same images. It builds a stack of 4.3.0 checkouts whose gridctl has no bootstrap, so `uslims_upgrade.php` passes step 0's version check and then stops. The tests check that:

- step 0 names each checkout's commit, marks one with modified tracked files, and says when a checkout is not a git repository;
- `--check` creates no backup directory;
- `--apply` keeps `report-<time>-pid<pid>.log` (mode 600, owned by the sudo user) in its backup directory, named after that directory, with the command, the OS, PHP and MariaDB versions, step 0's lines, the error that stopped it, and how the run ended;
- an `--apply` that its check pass refuses creates nothing.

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

## git_info_owner_test.sh (ultrascan-tickets#1407)

Runs as root in the same images. It takes `git_cmd()`, `git_update()`, `give_back_root_files_cmd()`, `own_checkout_cmd()` and `checkout_real_path()` from `uslims_git_info.php` (and `run_cmd()`/`error_exit()` from `utility.php`). It runs them on a checkout that us3 owns, cloned from an origin with two branches; the second changes a file and adds a directory, as a release does. root's global git config trusts no checkout. The tests check that:

- `git_cmd()` runs git as root with `-c safe.directory` for that checkout only; a status works, leaves `.git/index` alone, and adds nothing to root's global config;
- an update through `git_update()` (a branch change that adds a directory, then a pull) leaves nothing root-owned, `.git` included, with the checkout's owner and group, and us3 can then change the branch itself;
- an update that fails stops with git's error, and still hands back the root-owned files an earlier version left;
- `give_back_root_files_cmd()` leaves a checkout inside the checkout to its own turn, and a checkout that root owns alone;
- a root-owned symlink in the checkout that points outside it is handed back itself (`chown -h`), and its target stays root's, also after the `chown -R` the updates do;
- a checkout reached through a symlink (`/opt/ultrascan3` -> `/home/<someone>/ultrascan3`) behaves like a real one: it's trusted by its real path, so a status as root works on git 2.43; an update leaves nothing root-owned; and the hand-back and `own_checkout_cmd()` (the `chown -R` the updates do) change the checkout, not only the link;
- no git call in a checkout in `uslims_git_info.php` goes around `git_cmd()`.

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
- with no `/etc/crontab`, one is created holding the line and listed in `created.txt`.

## upgrade_cron_modes_test.sh (ultrascan-tickets#1416)

Runs as root in the same images, since the modes write `/etc/crontab`, `/etc/cron.d` and us3's crontab (through a stand-in `crontab`). It runs `uslims_upgrade.php --cron-off` and `--cron-on` whole, on crontabs laid out as the roles leave them, plus a line off on purpose, an unrelated line, a symlink in `/etc/cron.d` and a leftover `gridctl.php` line in us3's crontab. The tests check that:

- `crontab_lims_off()` marks only lines that run a LIMS program, not an inventory job's `test -f` on one, and a second call changes nothing; `crontab_lims_on()` unmarks all but a retired gridctl line, and lists a LIMS line commented out without the mark;
- a dry run lists each line it would change, reads a symlinked `/etc/cron.d` file once, runs no other step, and changes and creates nothing;
- while live, a monitor started through `exec /usr/bin/php .../jobmonitor.php` blocks step 1's idle check, and the inventory and lint (`php -l`) lines don't;
- `--cron-off --apply` marks exactly the live LIMS lines in all three places, the `exec`'d monitor among them, leaves the inventory and lint lines running, keeps the link a link, and keeps the run's report; step 1's idle check then sees no live LIMS line; `/etc/crontab` and a distinct `/etc/cron.d/crontab` are backed up as `crontab` and `cron.d_crontab`, each byte for byte, so both restore as the README's table says, and us3's crontab as `us3.crontab`; a second run changes nothing;
- `--cron-on` lists the retired controller it leaves off and the line off on purpose it leaves alone; with `--apply` the crontabs are as they were before `--cron-off`, the inventory and lint lines, the `exec`'d monitor and `/etc/cron.d/crontab` included, except that the retired controller stays off and step 6's heartbeat line is on; a second run changes nothing;
- `--cron-off` with `--cron-on`, or either with `--status`, is refused; with us3's crontab unreadable the run fails, saying so, and still turns off the lines elsewhere.

