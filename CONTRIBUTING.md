# Contributing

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
