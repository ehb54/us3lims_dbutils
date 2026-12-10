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

Runs as root in the same images. It takes `git_cmd()`, `git_update()`, `give_back_root_files_cmd()` and the safe.directory functions from `uslims_git_info.php` (and `run_cmd()`/`error_exit()` from `utility.php`). It runs them on a checkout that us3 owns, cloned from an origin with two branches; the second changes a file and adds a directory, as a release does. root's global git config trusts no checkout. The tests check that:

- `git_cmd()` runs git as root with `-c safe.directory` for that checkout only; a status works, leaves `.git/index` alone, and adds nothing to root's global config;
- an update through `git_update()` (a branch change that adds a directory, then a pull) leaves nothing root-owned, `.git` included, with the checkout's owner and group, and us3 can then change the branch itself;
- an update that fails stops with git's error, and still hands back the root-owned files an earlier version left;
- `give_back_root_files_cmd()` leaves a checkout inside the checkout to its own turn, and a checkout that root owns alone;
- git older than 2.38, which ignores `-c safe.directory`, gets one global entry per checkout not yet listed, and none when `*` is listed; the container's own git reads `-c`;
- no git call in a checkout in `uslims_git_info.php` goes around `git_cmd()`.
