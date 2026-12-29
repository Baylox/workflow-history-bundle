# Workflow History Bundle

[![CI](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

A Symfony bundle that automatically records every `symfony/workflow` transition (subject, transition, from, to, actor, date, comment) in an append-only table, protected by a verifiable hash chain.

## Requirements

- PHP >= 8.2
- Symfony 7.4 or 8.x
- Doctrine ORM 3

## Installation

```console
$ composer require baylox/workflow-history-bundle
```

Symfony Flex registers the bundle in `config/bundles.php`, then runs `cache:clear`, which fails with `The child config "secret" under "baylox_workflow_history" must be configured`: the bundle is installed, but it has no default key. Create `config/packages/baylox_workflow_history.yaml` (see [Configuration](#configuration)), then run the command again:

```console
$ php bin/console cache:clear
```

Do not create this file before the installation: until the bundle is registered, the application does not boot with it (`There is no extension able to load the configuration for "baylox_workflow_history"`). Without Flex, add `Baylox\WorkflowHistoryBundle\BayloxWorkflowHistoryBundle::class => ['all' => true]` to `config/bundles.php` yourself.

### History table

The entity of the bundle is mapped on the default entity manager, so its table, `baylox_workflow_history`, is created like the tables of the application. With DoctrineMigrationsBundle:

```console
$ php bin/console doctrine:migrations:diff
$ php bin/console doctrine:migrations:migrate
```

Without it:

```console
$ php bin/console doctrine:schema:update --force
```

### Database account

The bundle only reads the table and inserts into it. Give the database account of the application nothing more, so that the application itself cannot change or delete a record. On PostgreSQL, as the owner of the table, where `app` is that account:

```sql
REVOKE ALL ON baylox_workflow_history FROM app;
GRANT SELECT, INSERT ON baylox_workflow_history TO app;
```

With these two rights only, the account can append to the chain and verify it, but `UPDATE`, `DELETE` and `TRUNCATE` are refused. The table must belong to another role, the one that runs the migrations: the owner of a table can always grant itself the other rights again. For the same reason, the account must be neither a superuser nor a member of that role. It must not own the schema of the table either, because the owner of a schema can drop its tables: for the `public` schema, that is by default the owner of the database since PostgreSQL 15. The account needs no right on a sequence, because the bundle computes the positions itself, and none for the lock of the chain.

## Configuration

```yaml
# config/packages/baylox_workflow_history.yaml
baylox_workflow_history:
    # Required. The key that signs the chain.
    secret: '%env(WORKFLOW_HISTORY_SECRET)%'

    # How a writer waits for the chain. Only used on PostgreSQL.
    lock:
        # Time in ms a writer waits for the chain before it gives up. Minimum: 0.
        timeout: 5000
        # Time in ms between two attempts to lock the chain. Minimum: 1.
        retry_delay: 10
```

### Secret

The key must be at least 32 bytes long, for instance the output of `bin2hex(random_bytes(32))`:

```console
$ php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

Keep it out of the configuration file: pass it through an environment variable, as above, or through a Symfony secret (`php bin/console secrets:set WORKFLOW_HISTORY_SECRET`).

Never change the key. Every record is signed with it and the bundle knows a single key: with another one, the verification reports the existing chain as altered from position 1. For the same reason, do not reuse `APP_SECRET`: Symfony uses it for its own needs, such as remember-me cookies and signed URIs, and changing it for them would break the chain.

### Lock

On PostgreSQL, a writer locks the chain until the end of its transaction. Meanwhile, another writer tries again every `retry_delay` and, once `timeout` has elapsed, gives up with a `Baylox\WorkflowHistoryBundle\Exception\ChainLockedException`. With a `timeout` of 0, it tries once. The other platforms do not use these two values.

A duration read from the environment needs the `int:` processor, for instance `'%env(int:WORKFLOW_HISTORY_LOCK_TIMEOUT)%'`. Without it, the container is not built: `Expected "int", but got "string"`.

With `symfony/config` 7.4.0 to 7.4.8 or 8.0.0 to 8.0.8, `retry_delay` cannot be read from the environment, even with `int:`: whatever the value of the variable, the container is not built (`The value 0 is too small for path "baylox_workflow_history.lock.retry_delay"`).

### Values checked late

The length of the key and the value of a duration read from the environment are not checked when the container is built. A key that is too short, or such a duration below its minimum, is only refused, with an `InvalidArgumentException` of the bundle, when a record is appended or, for the key, when the chain is verified.

## Usage

### Verifying the chain

```console
$ php bin/console workflow-history:verify
```

The command reads the whole chain in order of position, in batches, and recomputes the hash of every record. It exits with code 0 when the chain is intact. Otherwise it names the first faulty position and why (altered record or hash, missing record, repeated position or position below 1, unknown hash version, unreadable record), and exits with code 65. Any other code means that the verification could not be completed, so a scheduled job can tell a broken chain from a failure.

The chain alone cannot reveal that its latest records were deleted. To detect it, keep a copy of the last hash, printed when the chain is intact, outside the database, and pass it to the next verification:

```console
$ php bin/console workflow-history:verify --expected-hash=...
```

The chain is then also reported as broken when no record has this hash. Records added and deleted between two verifications remain undetected.

## Limits of the chain

### What the chain proves

- A change is detectable, not impossible: someone who has both the database and the key can rewrite the chain.
- Deleting the latest records cannot be detected without an external anchor, the `--expected-hash` option above. An emptied table starts again at position 1 and still verifies: only `--expected-hash` reports it, because no record has the expected hash any more.
- The chain proves that a record has not changed since it was written, not that it describes a real transition.

### Lock and configuration

- `lock.timeout` has no upper bound. A writer waits inside an open transaction, which also keeps the row locks that the application already holds.
- On PostgreSQL, the session is idle in transaction between two attempts: an `idle_in_transaction_session_timeout` shorter than `lock.retry_delay` closes the connection during the wait.
- A waiting writer sends one query per attempt: about 500 with the default values (5000 ms, every 10 ms), and as many for each other waiting writer. A larger `retry_delay` sends fewer queries, but notices later that the chain is free.
- The wait follows the global clock of `symfony/clock`. When the tests of the application freeze the time with a `MockClock`, the attempts follow one another without any pause, then `ChainLockedException` is thrown. This is fine in unit tests, and surprising in a concurrency test on PostgreSQL.
- As described above, the installation stops at `cache:clear` until `secret` is configured, and a duration read from the environment needs `int:`, is checked late and, for `retry_delay`, is refused by the oldest versions of `symfony/config`.

### Other platforms

- MySQL and MariaDB: the bundle does not lock the chain yet. Two writers cannot take the same position, which is the primary key, so one of them fails: with a `Baylox\WorkflowHistoryBundle\Exception\ChainConflictException`, or with the error of the server when it detects the conflict first (MariaDB 11.8 with its default settings: `Record has changed since last read`). Replay the whole transaction.
- SQLite accepts one writer at a time: a second writer waits or fails with a `Doctrine\DBAL\Exception\LockWaitTimeoutException` (`database is locked`).

### Transaction isolation

On PostgreSQL, the chain must be written under `READ COMMITTED`, the default level: a writer that has just locked the chain must see the record committed by the previous writer. The bundle does not set the level: it uses the one of the transaction in which the record is appended, which is the transaction of the application when one is already open. Under a stricter level, the first statement of that transaction, whatever it is, fixes what the transaction sees. When another writer appends between this statement and the append, the append fails, whether the writer had to wait for the chain or not:

- under `REPEATABLE READ`, it fails with a `ChainConflictException`;
- under `SERIALIZABLE`, it fails the same way or with the serialization failure of PostgreSQL, which the bundle leaves as Doctrine DBAL throws it: a `Doctrine\DBAL\Exception\DeadlockException`.

In both cases, replay the whole transaction. Two tests of `tests/Integration/Repository/HistoryRecordRepositoryTest.php` cover a writer that had to wait: `writerThatWaitedUnderRepeatableReadIsToldWhyItsInsertFailed` and `serializationFailureIsLeftForTheApplicationToRetry`.

## Contributing

```console
$ composer install
$ composer test      # PHPUnit, on in-memory SQLite
$ composer phpstan   # PHPStan, level max
$ composer cs        # PHP-CS-Fixer, @Symfony rules
$ composer coverage  # PHPUnit with line coverage
```

`composer coverage` needs Xdebug or PCOV. The CI requires 95 % of line coverage and measures it on PostgreSQL, because the tests of the lock are skipped on SQLite.

To run the integration tests on PostgreSQL:

```console
$ docker compose up --detach --wait
$ DATABASE_URL="postgresql://app:app@127.0.0.1:5432/app?serverVersion=16&charset=utf8" vendor/bin/phpunit --testsuite integration
```

## License

Released under the [MIT License](LICENSE).
