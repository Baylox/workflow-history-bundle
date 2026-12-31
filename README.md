# Workflow History Bundle

[![CI](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

A Symfony bundle that automatically records every `symfony/workflow` transition (subject, transition, from, to, actor, date, comment) in an append-only table, protected by a verifiable hash chain.

## Requirements

- PHP >= 8.2
- Symfony 7.4 or 8.x
- Doctrine ORM 3
- PostgreSQL, MySQL >= 8.0, MariaDB >= 10.6 or SQLite. The CI runs on PostgreSQL 16, MySQL 8.4 and MariaDB 11.8. On another database, the chain is not locked while a transition is recorded.

## Installation

```console
$ composer require baylox/workflow-history-bundle
```

Symfony Flex registers the bundle. Without Flex, register it in `config/bundles.php`:

```php
Baylox\WorkflowHistoryBundle\BayloxWorkflowHistoryBundle::class => ['all' => true],
```

### Key

Generate the key that signs the chain, then keep it in the `WORKFLOW_HISTORY_SECRET` environment variable or in a Symfony secret of the same name:

```console
$ php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

Never change the key: with another one, the whole chain is reported as altered. For the same reason, do not reuse `APP_SECRET`. A key that is missing or too short is only reported when it is used, by the transitions and by the verification.

### History table

The bundle maps its table, `baylox_workflow_history`, on the default entity manager. Create it like the tables of the application, for instance with DoctrineMigrationsBundle:

```console
$ php bin/console doctrine:migrations:diff
$ php bin/console doctrine:migrations:migrate
```

### Database account

The bundle only reads the table and inserts into it. Give the account of the application nothing more, so that the application itself cannot change or delete a record. On PostgreSQL, where `app` is that account:

```sql
REVOKE ALL ON baylox_workflow_history FROM app;
GRANT SELECT, INSERT ON baylox_workflow_history TO app;
```

On MySQL, the account also needs `LOCK TABLES` on the database, because MySQL requires it to lock a record that the account cannot change. Do not grant `UPDATE` or `DELETE` on the whole database: they would apply to this table too.

This only protects the table if the account can neither give itself the other rights nor drop the table: it must not own the table or its schema, belong to the role that owns them, or be a superuser. Let another role run the migrations.

## Configuration

The bundle works without any configuration file. These are the default values:

```yaml
# config/packages/baylox_workflow_history.yaml
baylox_workflow_history:
    # The key that signs the chain, at least 32 bytes long.
    secret: '%env(WORKFLOW_HISTORY_SECRET)%'

    # How a writer waits for the chain. Not used on SQLite.
    lock:
        # Time in ms a writer waits for the chain before it gives up. Minimum: 0.
        timeout: 5000
        # Time in ms between two attempts to lock the chain. Minimum: 1.
        retry_delay: 10
```

A duration read from the environment needs the `int:` processor: `'%env(int:WORKFLOW_HISTORY_LOCK_TIMEOUT)%'`. `retry_delay` cannot be read from the environment before `symfony/config` 7.4.9 and 8.0.9.

## Usage

### Recording transitions

Every transition of every workflow is recorded, without any code in the application. Apply it inside a transaction, on a subject that is already flushed:

```php
use Baylox\WorkflowHistoryBundle\EventListener\RecordTransitionListener;

$entityManager->wrapInTransaction(function () use ($orderStateMachine, $order): void {
    $orderStateMachine->apply($order, 'pay', [
        RecordTransitionListener::COMMENT_CONTEXT_KEY => 'Paid by card',
    ]);
});
```

The record is written as soon as the transition is completed, and is committed or rolled back with the changes of the application. The comment is optional.

- Without an open transaction, `apply()` throws a `MissingTransactionException`.
- A transition is recorded when its `completed` event is dispatched, before the other listeners of this event. A transition applied by a listener of an earlier event, such as `entered`, is therefore recorded before the one that triggered it.
- The subject must be a Doctrine entity with a single identifier: an integer, a string or a `Stringable` object, such as a UUID. Store it on the same connection as the history: otherwise, they are not committed together.
- When the recording fails, or when a transition is refused in the `entered` event, the subject already holds its new marking in memory: roll back the transaction and do not flush this subject.
- The chain is locked from the transition to the end of the transaction, so keep it short: the other transitions wait, then fail with a `ChainLockedException` once the `lock.timeout` of the bundle is reached. Replay the whole transaction. SQLite has its own rules, see [Limits](#limits).
- The container refuses a workflow whose `events_to_dispatch` option disables the `workflow.completed` event. A workflow declared outside of the workflow configuration of Symfony is not checked: it must receive the event dispatcher of the application and dispatch this event. A transition applied with `Workflow::DISABLE_COMPLETED_EVENT` in its context is refused with an `InvalidArgumentException`. The bundle reads this context in the `leave`, `transition`, `enter` and `entered` events: when none of them is dispatched, or when a listener of the last one keeps the bundle from reading the final context, the transition is neither refused nor recorded.

### Actor

The actor of a transition is the identifier of the authenticated user, read from the token of the Security component: with user switching, it is the user that is impersonated. It is `null` when nobody is authenticated, for instance in a console command or a Messenger worker, and when the application does not use Security.

To find the actor another way, implement `ActorResolverInterface` and declare it under the name of the interface. The resolver receives the event, so it can also read the subject and the context given to `apply()`:

```yaml
# config/services.yaml
services:
    Baylox\WorkflowHistoryBundle\Actor\ActorResolverInterface:
        class: App\Workflow\ActorResolver
```

### Verifying the chain

```console
$ php bin/console workflow-history:verify
```

The command reads the whole chain in order of position, as it was when the reading started, and recomputes the hash of every record. It exits with code 0 when the chain is intact. Otherwise it names the first faulty position and why (altered record or hash, missing record, repeated position or position below 1, unknown hash version, unreadable record), and exits with code 65. Any other code means that the verification could not be completed, so a scheduled job can tell a broken chain from a failure.

Run the command regularly, for instance every night, on the primary database: a replica that is late misses the latest records. Alert on 65, and treat any other code than 0 as a verification to run again.

The chain alone cannot reveal that its latest records were deleted. To detect it, keep a copy of the last hash, printed when the chain is intact, outside the database, and pass it to the next verification:

```console
$ php bin/console workflow-history:verify --expected-hash=...
```

The chain is then also reported as broken when no record has this hash. Records added and deleted, or altered and restored, between two verifications remain undetected. So does a value rewritten in another form that PHP reads as the same value.

Run the verification outside of any open transaction. Inside one, it reads the chain as this transaction sees it, which can be older than the latest transitions. On PostgreSQL, with DBAL 3 and without savepoints, a verification that fails there also forces the transaction to be rolled back.

On SQLite, use the WAL journal mode. In the other modes, a transition recorded during a verification waits for the verification to end. If it waits longer than its busy timeout, it fails and can leave its connection inside an open transaction: restart the process, because what it writes afterwards is lost and, until then, the other processes can neither record a transition nor verify the chain.

On PostgreSQL:

- Grant `SELECT` on the table itself to the account that verifies: a privilege on each column is not enough.
- Do not migrate the table during a verification: a migration that takes an `ACCESS EXCLUSIVE` lock, as most `ALTER TABLE` do, waits for the verification to end, and transitions wait behind it. The first transition waits until the migration ends, whatever the `lock.timeout` of the bundle; the others fail once it is reached.
- Do not verify the chain inside a `REPEATABLE READ` or `SERIALIZABLE` transaction that is already open: if a migration has rewritten the table in the meantime, this transaction sees it as empty, and the verdict is wrong.

## Limits

### What the chain proves

- A change is detectable, not impossible: someone who has both the database and the key can rewrite the chain.
- Deleting the latest records cannot be detected without the `--expected-hash` option above. An emptied table starts again at position 1 and still verifies.
- The chain proves that a record has not changed since it was written, not that it describes a real transition.

### Waiting for the chain

On PostgreSQL, MySQL and MariaDB:

- A writer waits for the chain inside an open transaction, which keeps the locks the application already holds. `lock.timeout` has no upper bound.
- The database does not see this wait. When a writer waits for the chain while the transaction that holds it waits for one of its rows, no deadlock is reported: the writer fails once `lock.timeout` is reached.
- A waiting writer tries again every `retry_delay`: about 500 times with the default values. A larger value sends fewer queries, but notices later that the chain is free. A server that closes idle transactions sooner than `retry_delay` closes the connection during the wait.
- The wait follows the clock of `symfony/clock`: when a test freezes it with a `MockClock`, the attempts follow one another without any pause.

### On PostgreSQL

- Record the transitions under `READ COMMITTED`, the default isolation level. Under `REPEATABLE READ` or `SERIALIZABLE`, a transition fails when another one was recorded after the first statement of its transaction: with a `ChainConflictException` or, under `SERIALIZABLE`, with a `DeadlockException` of Doctrine DBAL. Replay the whole transaction.

### On MySQL and MariaDB

- The strict SQL mode, which is the default, is required: without it, the server could shorten a value that is too long, and the record would no longer match its hash. Otherwise, a transition fails with a `NonStrictSqlModeException`.
- Writers lock the first record of the chain. While the table is empty, two transitions recorded at the same time can conflict: one of them then fails with a `DeadlockException` or a `LockWaitTimeoutException` of Doctrine DBAL or, under `READ COMMITTED`, with a `ChainConflictException`.
- When the server runs with `innodb_rollback_on_timeout`, which is disabled by default, the `lock` options of the bundle are not used: a transition waits up to the `innodb_lock_wait_timeout` of the server, 50 seconds by default, then fails with a `LockWaitTimeoutException` of Doctrine DBAL.
- A deadlock, or a timeout with this option, cancels the whole transaction, savepoints included: when the application nests transactions, the rollback of the inner one fails and hides this exception. Close the connection before replaying.
- With another driver than PDO, a verification loads the whole table into memory.
- With `utf8mb4`, the index of the table needs keys of up to 2,040 bytes. The default settings of InnoDB allow it: the `DYNAMIC` row format and pages of 16 KB. With smaller pages, or with the `COMPACT` or `REDUNDANT` row format, its creation fails.

### On SQLite

One transaction writes at a time: the others wait before they read the end of the chain. A transition fails with a `LockWaitTimeoutException` of Doctrine DBAL once the busy timeout of its connection is reached, or at once when its transaction had already read the database before another one wrote to it. To avoid the latter, apply the transition first; otherwise, replay the whole transaction.

## Contributing

```console
$ composer install
$ composer test      # PHPUnit, on in-memory SQLite
$ composer phpstan   # PHPStan, level max
$ composer cs        # PHP-CS-Fixer, @Symfony rules
$ composer coverage  # PHPUnit with line coverage
```

`composer coverage` needs Xdebug or PCOV. The CI requires 95 % of line coverage and measures it on PostgreSQL and MySQL together, because the tests of the lock are skipped on SQLite.

The tests drop and create the tables of the database they use. When `DATABASE_URL` is already set in your shell, they use that database instead of SQLite: unset it, or point it to a database that holds nothing else.

To run the integration tests on PostgreSQL, MySQL or MariaDB:

```console
$ docker compose up --detach --wait
$ DATABASE_URL="postgresql://app:app@127.0.0.1:5432/app?serverVersion=16&charset=utf8" vendor/bin/phpunit --testsuite integration

$ docker compose up --detach --wait mysql
$ DATABASE_URL="mysql://app:app@127.0.0.1:3306/app?serverVersion=8.4.0&charset=utf8mb4" vendor/bin/phpunit --testsuite integration

$ docker compose up --detach --wait mariadb
$ DATABASE_URL="mysql://app:app@127.0.0.1:3307/app?serverVersion=11.8.0-MariaDB&charset=utf8mb4" vendor/bin/phpunit --testsuite integration
```

## License

Released under the [MIT License](LICENSE).
