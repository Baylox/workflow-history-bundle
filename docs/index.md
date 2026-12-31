# Getting started

This page follows an order from its cart to its payment, reads its history, then verifies it. It assumes that the bundle is [installed](../README.md#installation). The other pages are listed [at the end](#all-the-pages).

To try it without a database server, use SQLite in `.env.local`:

```dotenv
DATABASE_URL="sqlite:///%kernel.project_dir%/var/data_%kernel.environment%.db"
```

## 1. A workflow and its entity

The bundle works with any workflow or state machine. Nothing in this configuration mentions the history:

```yaml
# config/packages/workflow.yaml
framework:
    workflows:
        order:
            type: state_machine
            marking_store:
                type: method
                property: status
            supports: App\Entity\Order
            initial_marking: cart
            places: [cart, review, paid]
            transitions:
                submit: { from: cart, to: review }
                pay: { from: review, to: paid }
```

On Symfony 7.4, if the console then reports that the `debug.stopwatch` service does not exist, run `composer require --dev symfony/stopwatch`.

The subject is a Doctrine entity:

```php
// src/Entity/Order.php
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'orders')]
class Order
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private string $status = 'cart';

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }
}
```

Create the table of the orders. The same commands also create the table of the history, if the installation has not done it yet:

```console
$ php bin/console doctrine:migrations:diff
$ php bin/console doctrine:migrations:migrate
```

## 2. Apply transitions

This command creates an order, submits it and pays it:

```php
// src/Command/PayOrderCommand.php
namespace App\Command;

use App\Entity\Order;
use Baylox\WorkflowHistoryBundle\EventListener\RecordTransitionListener;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

#[AsCommand('app:order:pay')]
final readonly class PayOrderCommand
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Target('order')]
        private WorkflowInterface $orderStateMachine,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $order = new Order();
        $this->entityManager->persist($order);
        $this->entityManager->flush();

        $this->entityManager->wrapInTransaction(fn () => $this->orderStateMachine->apply($order, 'submit'));
        $this->entityManager->wrapInTransaction(fn () => $this->orderStateMachine->apply($order, 'pay', [
            RecordTransitionListener::COMMENT_CONTEXT_KEY => 'Paid by card',
        ]));

        $io->success('Order '.$order->getId().' is '.$order->getStatus().'.');

        return Command::SUCCESS;
    }
}
```

- The order is flushed before its first transition: the history needs its identifier.
- `wrapInTransaction()` flushes the order and commits it together with its record. If anything fails in the closure, neither is saved.

```console
$ php bin/console app:order:pay

 [OK] Order 1 is paid.
```

## 3. Read the history

```php
// src/Command/OrderHistoryCommand.php
namespace App\Command;

use App\Entity\Order;
use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:order:history')]
final readonly class OrderHistoryCommand
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument] int $id): int
    {
        $records = $this->entityManager->getRepository(HistoryRecord::class)->findBy(
            ['subjectClass' => Order::class, 'subjectId' => (string) $id],
            ['position' => 'ASC'],
        );

        foreach ($records as $record) {
            $transition = $record->toTransitionRecord();
            $io->writeln($transition->transitionName.': '.implode(', ', $transition->from).' -> '.implode(', ', $transition->to).' '.$transition->comment);
        }

        return Command::SUCCESS;
    }
}
```

```console
$ php bin/console app:order:history 1
submit: cart -> review
pay: review -> paid Paid by card
```

[Reading the history](reading.md) lists everything a record contains.

## 4. Verify the chain

```console
$ php bin/console workflow-history:verify

 [OK] The history chain is intact. Records verified: 2.

Last position: 2
Last hash: 30a8ba6a26c45871680e2664beaa6fc3c413c1f2625d45f82dc06d0a4baf41b0
```

Now change the comment of the payment with any database client, and run the command again:

```console
$ php bin/console workflow-history:verify

 [ERROR] The history chain is broken at position 2: the record or its hash was
         altered. The records before it are intact.
```

The chain stays broken, even after new transitions. In this test database, empty the `baylox_workflow_history` table to start a new chain.

## All the pages

- [Recording transitions](recording.md): the transaction, the comment, [the actor](recording.md#the-actor), the [errors](recording.md#errors)
- [Reading the history](reading.md): the content of a record, and how to query it
- [Verifying the chain](verification.md): the command, [a verification every night](verification.md#scheduling-the-verification), what the chain proves
- [Configuration](configuration.md): the key and the lock options
- [Databases](databases.md): the [rights of the account](databases.md#rights-of-the-account), concurrency, the limits of each database
