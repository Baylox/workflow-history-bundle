# Configuration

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

## The key

The bundle reads the key from the `WORKFLOW_HISTORY_SECRET` environment variable, or from the Symfony secret of the same name. In production, this command generates the key and stores it as a secret:

```console
$ APP_RUNTIME_ENV=prod php bin/console secrets:set WORKFLOW_HISTORY_SECRET --random=64
```

- After the first secret of the project, clear the production cache with `APP_ENV=prod php bin/console cache:clear`: otherwise, Symfony 8.2 reports that the variable is not found.
- An environment variable wins over a secret: do not also define `WORKFLOW_HISTORY_SECRET` in the environment or in a `.env.local` file of the production server.
- The server needs `config/secrets/prod/prod.decrypt.private.php` to read the secret. This file is not committed: copy it to the server. Without it, the key is reported as shorter than 32 bytes.

Whatever the storage:

- **Never change the key.** With another one, the whole chain is reported as altered from position 1.
- Do not reuse `APP_SECRET`, which is meant to be changed.
- Back the key up apart from the database. Without it, the history can still be read, but no longer verified.
- To verify a copy of the production database elsewhere, use the key of production.

A key that is missing or too short is only reported when it is used, by the transitions and by the verification.

## The lock options

They set how long a transition waits when another one holds the chain. See [Waiting for the chain](databases.md#waiting-for-the-chain).

A duration read from the environment needs the `int:` processor: `'%env(int:WORKFLOW_HISTORY_LOCK_TIMEOUT)%'`. `retry_delay` cannot be read from the environment before `symfony/config` 7.4.9 and 8.0.9.
