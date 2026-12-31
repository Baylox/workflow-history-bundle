# Workflow History Bundle

[![CI](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml)
[![Version](https://img.shields.io/packagist/v/baylox/workflow-history-bundle.svg)](https://packagist.org/packages/baylox/workflow-history-bundle)
[![PHP](https://img.shields.io/packagist/dependency-v/baylox/workflow-history-bundle/php.svg)](composer.json)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

This bundle records every transition of `symfony/workflow` in your database: which subject, which transition, from where to where, who, when and why. The records are chained by hashes signed with a key: a console command verifies the chain and reports a record that was changed or deleted.

## In short

Apply a transition as usual, inside a transaction:

```php
use Baylox\WorkflowHistoryBundle\EventListener\RecordTransitionListener;

$entityManager->wrapInTransaction(fn () => $orderStateMachine->apply($order, 'pay', [
    RecordTransitionListener::COMMENT_CONTEXT_KEY => 'Paid by card',
]));
```

It is recorded without any other code. After three transitions, the history of the order reads:

| Position | Date | Transition | From | To | Actor | Comment |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | 2026-12-31 14:03:00 | submit | cart | review | alice | |
| 3 | 2026-12-31 14:03:01 | pay | review | paid | alice | Paid by card |
| 4 | 2026-12-31 14:03:02 | ship | paid | shipped | bob | Parcel 8X42 |

Position 2 is a transition of another order: all the subjects share one chain.

Someone then changes the comment of the payment directly in the database:

```console
$ php bin/console workflow-history:verify

 [ERROR] The history chain is broken at position 3: the record or its hash was
         altered. The records before it are intact.
```

## What it does not do

- It does not prevent a change: it reports it when you run the verification. The deletion of the latest records is only reported if you [keep the last hash](docs/verification.md#detecting-the-deletion-of-the-latest-records).
- It does not see a status that is changed without a transition.
- It cannot exclude a workflow: every transition is recorded, and every subject must be a Doctrine entity with a single identifier.
- It does not record transitions in parallel: they wait for each other, until the end of each transaction.
- It does not correct, purge or archive records.

## Requirements

- PHP >= 8.2
- Symfony 7.4 or 8.x
- Doctrine ORM 3
- PostgreSQL, MySQL >= 8.0, MariaDB >= 10.6 or SQLite

## How it is tested

Every pull request runs the tests on PHP 8.2 to 8.5 and on Symfony 7.4 and 8, then once more with the oldest dependencies allowed. The integration tests also run on real PostgreSQL, MySQL and MariaDB servers, where two connections compete to write in the chain.

Some of these tests change or delete records, then check that the verification reports it. PHPStan runs at its highest level, and the build fails below 95% of line coverage. All the results are [public](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml).

## Installation

Does your application already use workflows? Read [Adding the bundle to an existing application](docs/recording.md#adding-the-bundle-to-an-existing-application) first: once the bundle is installed, a transition applied outside of a transaction throws an exception.

1. Install the bundle. Symfony Flex registers it:

   ```console
   $ composer require baylox/workflow-history-bundle
   ```

   Without Flex, add this line to `config/bundles.php`:

   ```php
   Baylox\WorkflowHistoryBundle\BayloxWorkflowHistoryBundle::class => ['all' => true],
   ```

2. Generate the key that signs the chain, and store it as `WORKFLOW_HISTORY_SECRET` in `.env.local`:

   ```console
   $ echo "WORKFLOW_HISTORY_SECRET=$(php -r 'echo bin2hex(random_bytes(32));')" >> .env.local
   ```

   Use another key in production, and never change it: see [The key](docs/configuration.md#the-key).

3. Create the `baylox_workflow_history` table in the database of `DATABASE_URL`, for instance with DoctrineMigrationsBundle:

   ```console
   $ composer require doctrine/doctrine-migrations-bundle
   $ php bin/console doctrine:migrations:diff
   $ php bin/console doctrine:migrations:migrate
   ```

## Documentation

- [Getting started](docs/index.md): a complete example, from the workflow to the verification
- [Recording transitions](docs/recording.md): transactions, comment, actor, errors
- [Reading the history](docs/reading.md): the content of a record, and how to query it
- [Verifying the chain](docs/verification.md): the command, what it proves and what it does not
- [Configuration](docs/configuration.md): the key and the options
- [Databases](docs/databases.md): rights of the account, concurrency, limits of each database

## Versions

Until version 1.0, a minor version can change the classes and the configuration. Code marked `@internal` can change in any version. A new version still verifies, with the same key, the chains signed by the earlier versions.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). To report a vulnerability, follow [SECURITY.md](SECURITY.md) instead of opening an issue.

## License

Released under the [MIT License](LICENSE).
