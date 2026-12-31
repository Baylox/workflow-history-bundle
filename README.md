# Workflow History Bundle

[![CI](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

A Symfony bundle that automatically records every `symfony/workflow` transition (subject, transition, from, to, actor, date, comment) in an append-only table, protected by a verifiable hash chain.

## Requirements

- PHP >= 8.2
- Symfony 7.4 or 8.x
- Doctrine ORM 3
- PostgreSQL or SQLite. Other databases are not supported yet: the chain is not locked while a transition is recorded, and a verification can load the whole table into memory.

## Installation

## Configuration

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
- When the recording fails, the subject already holds its new marking in memory: roll back the transaction and do not flush this subject.
- On PostgreSQL, the chain is locked from the transition to the end of the transaction, so keep it short: the other transitions wait, then fail with a `ChainLockedException` once the `lock.timeout` of the bundle is reached.
- A transition applied with `Workflow::DISABLE_COMPLETED_EVENT` in its context is not recorded.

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

The chain alone cannot reveal that its latest records were deleted. To detect it, keep a copy of the last hash, printed when the chain is intact, outside the database, and pass it to the next verification:

```console
$ php bin/console workflow-history:verify --expected-hash=...
```

The chain is then also reported as broken when no record has this hash. Records added and deleted, or altered and restored, between two verifications remain undetected. So does a value rewritten in another form that PHP reads as the same value.

Run the verification outside of any open transaction. Inside one, it reads the chain as this transaction sees it, which can be older than the latest transitions. On PostgreSQL, with DBAL 3 and without savepoints, a verification that fails there also forces the transaction to be rolled back.

On SQLite, use the WAL journal mode, and retry a transition that fails because another one was recorded at the same time. In the other modes, a transition recorded during a verification waits for the verification to end. If it waits longer than its busy timeout, it fails and can leave its connection inside an open transaction: restart the process, because what it writes afterwards is lost and, until then, the other processes can neither record a transition nor verify the chain.

On PostgreSQL:

- Grant `SELECT` on the table itself to the account that verifies: a privilege on each column is not enough.
- Do not migrate the table during a verification: a migration that takes an `ACCESS EXCLUSIVE` lock, as most `ALTER TABLE` do, waits for the verification to end, and transitions wait behind it. The first transition waits until the migration ends, whatever the `lock.timeout` of the bundle; the others fail once it is reached.
- Do not verify the chain inside a `REPEATABLE READ` or `SERIALIZABLE` transaction that is already open: if a migration has rewritten the table in the meantime, this transaction sees it as empty, and the verdict is wrong.

## License

Released under the [MIT License](LICENSE).
