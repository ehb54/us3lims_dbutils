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

## extract_test.sh (uslims_extract.php)

Runs as the image's user. It clones us3_sql from GitHub (set `US3_SQL_URL` for a local mirror, `EXTRACT=0` to skip) and builds source instances from three pinned commits (release-2023-Q4, before people.userNamePAM and people_audit; release-2026-Q3, 4.2.0; main, 4.3.0), each with a newly created main instance as the target, on one server whose zone is +05:00. The source holds eight people whose data cross-references: a chosen person's solution uses another's buffer, staff ran a model on a chosen person's data, a custom-grid model belongs to someone else's experiment, a rotor calibration names someone else's run, GMP e-sign and status JSON name a reviewer, a raw data row names a deleted solution. The target already has one of the chosen people (its administrator) and a staff member, under other IDs. The tests check that:

- with no arguments it prints help only;
- the export refuses an unknown email, an ID column it does not know, a table or column name that is not a plain identifier, and a job gfac still holds, notes a result left running with no job anywhere, and `--plan` writes nothing;
- the package is mode 600 and the source is unchanged;
- the import refuses a target with a trigger, rows larger than the server's max_allowed_packet, a package whose references do not resolve (rolled back, nothing changed), a manifest whose tables are not the data's, a second import, and a leftover staging database, which `--drop-staging` removes; `--plan` changes nothing;
- every chosen row arrives with the same ID and bytes (blobs with every byte value, UTF-8 text, FLOAT columns), the other people's rows do not, people named in the data arrive without login or address, the Optima login is blanked;
- the target's administrator and staff member take the source's IDs and GUIDs and keep their logins, the target's other rows that were in the way move and their references follow;
- `--add` refuses a target no import of these people filled, a row of the target's own under an ID the package needs, and a row the source changed since; with new work in the source (an experiment with its data, a model owned by a newly named person, an analysis, a solution), `--plan` counts the new rows and changes nothing, the add brings exactly them, byte for byte, keeps the target's own change to a person, and a second `--add` of the same package adds nothing;
- people_audit is converted from the source's zone to UTC, userNamePAM is set from email for a source older than it, and autoflow's next ID is past autoflowHistory's.
