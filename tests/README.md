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

## git_info_owner_test.sh (ultrascan-tickets#1407)

Runs as root in the same images. It takes `git_cmd()` and `give_back_root_files_cmd()` from `uslims_git_info.php`, and runs the commands they build on a checkout that us3 owns, cloned from an origin with two branches. The second branch changes a file and adds a directory, as a release does. root's git config is unreadable to us3. The tests check that:

- `git_cmd()` runs git as the checkout's owner, with the owner's HOME; a status works and leaves `.git/index` alone;
- after git as root has left root-owned files (what an earlier version did), `give_back_root_files_cmd()` hands them back with the checkout's group, and leaves a checkout inside it to its own turn;
- a checkout, or a branch change that adds a directory, as the owner leaves nothing root-owned, and us3 can then change the branch itself;
- a checkout that root owns runs plain git and gets nothing handed back;
- no git call in a checkout in `uslims_git_info.php` still runs as root.
