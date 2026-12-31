# Recording transitions

Every transition of every workflow and state machine of the application is recorded. There is nothing to declare, and no option to exclude a workflow.

Only transitions are recorded: the entry of a subject into its initial place is not one.

Contents: [transaction](#the-transaction), [subject](#the-subject), [comment](#the-comment), [actor](#the-actor), [personal data](#personal-data), [order of the records](#order-of-the-records), [transitions that cannot be recorded](#transitions-that-cannot-be-recorded), [existing application](#adding-the-bundle-to-an-existing-application), [errors](#errors).

## The transaction

A transition must be applied inside a database transaction, on a subject that is already flushed:

```php
$entityManager->wrapInTransaction(function () use ($orderStateMachine, $order): void {
    $orderStateMachine->apply($order, 'pay');
});
```

The record is written as soon as the transition is completed, and is committed or rolled back with the changes of the application.

In a Messenger handler, use `wrapInTransaction()` too, or let the `doctrine_transaction` middleware open the transaction. Symfony does not enable it by default:

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        buses:
            messenger.bus.default:
                middleware:
                    - doctrine_transaction
```

Three rules follow:

- Keep the transaction short: the chain is locked from the transition to the end of the transaction, and the other transitions of the application wait. See [Waiting for the chain](databases.md#waiting-for-the-chain).
- Store the subject on the connection of the default entity manager, which holds the history: otherwise, they are not committed together.
- When the recording fails, or when a transition is refused in the `entered` event, the subject already holds its new marking in memory: roll back the transaction and do not flush this subject.

### Replaying a transaction

Four exceptions usually mean that another transaction ran at the same time: `ChainLockedException` and `ChainConflictException`, and the `LockWaitTimeoutException` and `DeadlockException` of Doctrine DBAL. Replay the whole transaction, not only the transition:

1. Close the connection with `$entityManager->getConnection()->close()`: after the failure, its transaction can still be open on SQLite, or already cancelled on MySQL and MariaDB.
2. `wrapInTransaction()` closes the entity manager when it fails: reset it with `ManagerRegistry::resetManager()`.
3. Load the subject again, then apply the transition in a new transaction.

## The subject

The subject must be a Doctrine entity with a single identifier: an integer, a string or a `Stringable` object, such as a UUID. An entity whose identifier is composite, or is an association, is refused.

A subject that has no identifier yet is refused too: flush it before its first transition. When your code sets the identifier itself, such as a UUID in a constructor, nothing is reported: make sure that the subject is saved, otherwise the history describes a subject that does not exist.

## The comment

The comment is optional. Pass it in the context of the transition:

```php
use Baylox\WorkflowHistoryBundle\EventListener\RecordTransitionListener;

$orderStateMachine->apply($order, 'pay', [
    RecordTransitionListener::COMMENT_CONTEXT_KEY => 'Paid by card',
]);
```

It must be a string or `null`.

## The actor

The actor of a transition is the identifier of the authenticated user, read from the token of the Security component: with user switching, it is the user that is impersonated. It is `null` when nobody is authenticated, for instance in a console command or a Messenger worker, and when the application does not use Security.

To name the actor in the other cases, decorate `ActorResolverInterface`. The resolver receives the event, so it can read the subject and the context given to `apply()`. This one uses the `actor` of the context, and otherwise the authenticated user:

```php
// src/Workflow/ActorResolver.php
namespace App\Workflow;

use Baylox\WorkflowHistoryBundle\Actor\ActorResolverInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\Workflow\Event\CompletedEvent;

#[AsDecorator(ActorResolverInterface::class)]
final readonly class ActorResolver implements ActorResolverInterface
{
    public function __construct(
        private ActorResolverInterface $inner,
    ) {
    }

    public function resolve(CompletedEvent $event): ?string
    {
        return $event->getContext()['actor'] ?? $this->inner->resolve($event);
    }
}
```

```php
$orderStateMachine->apply($order, 'cancel', ['actor' => 'nightly cleanup']);
```

To replace the resolver of the bundle completely, write `#[AsAlias(ActorResolverInterface::class)]` instead and remove the constructor. Without one of these attributes, the resolver of the bundle is still used, and nothing reports it. To check which one is used:

```console
$ php bin/console debug:container 'Baylox\WorkflowHistoryBundle\Actor\ActorResolverInterface'
```

## Personal data

A record cannot be corrected, and cannot be erased once another one follows it, without breaking the chain. The bundle has no command to purge or anonymise records.

- Do not write personal data in the comment.
- The actor is often an email address. To store another value, such as an internal identifier, [change the resolver](#the-actor) before the first transition.

## Order of the records

A transition is recorded when its `completed` event is dispatched, before the other listeners of this event. A transition applied by a listener of an earlier event, such as `entered`, is therefore recorded before the one that triggered it.

## Transitions that cannot be recorded

The bundle refuses what it could not record:

- The container refuses a workflow whose `events_to_dispatch` option disables the `workflow.completed` event.
- A transition applied with `Workflow::DISABLE_COMPLETED_EVENT` in its context is refused with an `InvalidArgumentException`.

Two cases remain out of its reach:

- A workflow declared outside of the workflow configuration of Symfony is not checked: it must receive the event dispatcher of the application and dispatch the `completed` event.
- The bundle reads the context of a transition in the `leave`, `transition`, `enter` and `entered` events. When none of them is dispatched, or when a listener of the last one keeps the bundle from reading the final context, a transition that disables the `completed` event is neither refused nor recorded.

## Adding the bundle to an existing application

- Check the subject of every workflow. No workflow can be excluded: if a subject is not a Doctrine entity, or if its identifier is composite or is an association, its transitions are now refused.
- Find every call to `apply()`, in the Messenger handlers too: outside of a transaction, it now throws a `MissingTransactionException`.
- Check the `events_to_dispatch` option of your workflows: when it leaves out `workflow.completed`, the container no longer compiles.
- Create the table in every environment, the test database included. In production, run the migration before the new code receives traffic: without the table, every transition fails.
- The history starts with the first transition applied after the installation. The earlier ones are not known.
- Define `WORKFLOW_HISTORY_SECRET` in every environment, tests and continuous integration included. In the tests, any value of 32 bytes or more will do, for instance in `.env.test`.

## Errors

The exceptions of the bundle are in the `Baylox\WorkflowHistoryBundle\Exception` namespace and implement its `ExceptionInterface`.

| Exception | Cause | What to do |
| --- | --- | --- |
| `MissingTransactionException` | No transaction is open on the connection of the default entity manager. | Wrap the transition in `wrapInTransaction()`. |
| `UnidentifiableSubjectException` | The subject has no identifier yet, is not an entity, or has an identifier that is not supported. | Flush the subject before the transition. In the two other cases, the bundle cannot record this [subject](#the-subject). |
| `InvalidArgumentException` | The key is shorter than 32 bytes, the comment is neither a string nor `null`, or the context disables the `completed` event. | Read the message, which names the cause. |
| `InvalidRecordException` | A text of the record is not valid UTF-8 or contains a null byte, or the places are not a list of strings. | Correct this value: usually the comment or the actor, otherwise a name, a place or the identifier of the subject. |
| `ChainLockedException` | Other transitions held the chain longer than `lock.timeout`. | [Replay the transaction](#replaying-a-transaction). If it happens often, shorten the transactions. |
| `ChainConflictException` | Another transition took the same position. | [Replay the transaction](#replaying-a-transaction). |
| `NonStrictSqlModeException` | MySQL or MariaDB runs without the strict SQL mode. | [Restore this mode](databases.md#mysql-and-mariadb). |

Two exceptions come from elsewhere:

- `EnvNotFoundException` of Symfony, when `WORKFLOW_HISTORY_SECRET` is not defined.
- `LockWaitTimeoutException` and `DeadlockException` of Doctrine DBAL, in the cases listed for each [database](databases.md): [replay the transaction](#replaying-a-transaction).
