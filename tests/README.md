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

## web_account_test.php

The `instance_web_account` migration on an instance with no sign-in table. The tests check that:

- a dry run lists the work and changes nothing;
- applying creates `account_session` and `<dbuser>_web`, which connects with the derived password, reads `people`, updates a contact field and opens a sign-in through its procedure, and cannot change a role, a password, the schema, delete a person or read the sign-in table;
- the overlay names the web account and keeps the owner for the tools;
- a rerun finds nothing to do, a changed grant set is granted again, a missing root password is reported, and a legacy configuration gets a note.

It needs `US3_SQL_DIR` with `tools/web_runtime_account.sh`.

## host_migrations_test.php

The `host_web_credentials` and `host_operator_list` migrations, and the PAM name check in `uslims_permissions.php`. The tests check that:

- the web credential file gets only `[gfac]` and `[globalstats]`, with mode 0640, and the host file is left as it was;
- an existing web file and an operator-set `$host_operators` are never replaced, and a rerun changes nothing;
- the operator list holds the level 5 emails of every instance, and is not written at all when an instance cannot be read;
- a name that could reach a service account or carries a quote is refused for a grant check or fix.

It needs `US3_SQL_DIR` only to decide whether to run its database part.
