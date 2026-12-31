# Databases

The continuous integration runs on PostgreSQL 16, MySQL 8.4, MariaDB 11.8 and SQLite. On another database, the chain is not locked while a transition is recorded.

The table is mapped on the default entity manager. Each database also has rules for the verification: see [Conditions of a reliable verification](verification.md#conditions-of-a-reliable-verification).

## Rights of the account

The bundle only reads the table and inserts into it. Give the account of the application nothing more, so that the application itself cannot change or delete a record. On PostgreSQL, where `app` is that account:

```sql
REVOKE ALL ON baylox_workflow_history FROM app;
GRANT SELECT, INSERT ON baylox_workflow_history TO app;
```

On MySQL, the account also needs `LOCK TABLES` on the database, because MySQL requires it to lock a record that the account cannot change. Do not grant `UPDATE` or `DELETE` on the whole database: they would apply to this table too.

This only protects the table if the account can neither give itself the other rights nor drop the table: it must not own the table or its schema, belong to the role that owns them, or be a superuser. Let another role run the migrations.

## Waiting for the chain

Transitions are recorded one at a time: the chain is locked from the transition to the end of its transaction. On PostgreSQL, MySQL and MariaDB, the other transitions wait, then fail with a `ChainLockedException` once the `lock.timeout` of the bundle is reached.

- A writer waits inside an open transaction, which keeps the locks the application already holds. `lock.timeout` has no upper bound.
- The database does not see this wait. When a writer waits for the chain while the transaction that holds it waits for one of its rows, no deadlock is reported: the writer fails once `lock.timeout` is reached.
- A waiting writer tries again every `retry_delay`: about 500 times with the default values. A larger value sends fewer queries, but notices later that the chain is free. A server that closes idle transactions sooner than `retry_delay` closes the connection during the wait.
- The wait follows the clock of `symfony/clock`: when a test freezes it with a `MockClock`, the attempts follow one another without any pause.

## PostgreSQL

Record the transitions under `READ COMMITTED`, the default isolation level. Under `REPEATABLE READ` or `SERIALIZABLE`, a transition fails when another one was recorded after the first statement of its transaction: with a `ChainConflictException` or, under `SERIALIZABLE`, with a `DeadlockException` of Doctrine DBAL. Replay the whole transaction.

## MySQL and MariaDB

- With `utf8mb4`, the index of the table needs keys of up to 2,040 bytes. The default settings of InnoDB allow it: the `DYNAMIC` row format and pages of 16 KB. With smaller pages, or with the `COMPACT` or `REDUNDANT` row format, its creation fails.
- The strict SQL mode, which is the default, is required: without it, the server could shorten a value that is too long, and the record would no longer match its hash. Otherwise, a transition fails with a `NonStrictSqlModeException`.
- Writers lock the first record of the chain. While the table is empty, two transitions recorded at the same time can conflict: one of them then fails with a `DeadlockException` or a `LockWaitTimeoutException` of Doctrine DBAL or, under `READ COMMITTED`, with a `ChainConflictException`.
- When the server runs with `innodb_rollback_on_timeout`, which is disabled by default, the `lock` options of the bundle are not used: a transition waits up to the `innodb_lock_wait_timeout` of the server, 50 seconds by default, then fails with a `LockWaitTimeoutException` of Doctrine DBAL.
- A deadlock cancels the whole transaction, savepoints included. So does a lock timeout when `innodb_rollback_on_timeout` is enabled. If the application nests transactions, the rollback of the inner one then fails, and you see that error instead of the `DeadlockException` or the `LockWaitTimeoutException`. Close the connection before [replaying the transaction](recording.md#replaying-a-transaction).

## SQLite

One transaction writes at a time, and the others wait. A transition fails with a `LockWaitTimeoutException` of Doctrine DBAL in two cases:

- the wait is longer than the busy timeout of its connection;
- its transaction had already read the database before another one wrote to it: the transition then fails at once. To avoid it, apply the transition before any read.

In both cases, [replay the transaction](recording.md#replaying-a-transaction). Use the WAL journal mode: see [the verification on SQLite](verification.md#on-sqlite).
