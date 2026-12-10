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
