# Verifying the chain

Each record holds a hash, computed with the key from its own content and from the hash of the previous record. Changing a record, or adding one by hand, therefore breaks the chain at this position. So does deleting a record, as long as another one follows it.

```console
$ php bin/console workflow-history:verify
```

The command reads the whole chain in order of position, as it was when the reading started, recomputes every hash and stops at the first fault.

| Exit code | Meaning |
| --- | --- |
| 0 | The chain is intact. The command prints the last position and the last hash, unless the table is empty. |
| 65 | The chain is broken. The command prints the reason and the first faulty position. |
| Any other | The verification was not completed, and says nothing about the chain. Read the message, fix the cause and run the command again. The usual causes are a missing key, a key that is too short, a database that cannot be reached or a malformed `--expected-hash`. |

| Reason | Usual cause |
| --- | --- |
| The record or its hash was altered | A value was changed, a record was added by hand, or the key is not the one that signed the chain |
| The record is missing | A record was deleted before others |
| The position appears more than once, or is below 1 | A record was added or moved by hand |
| No record has the expected hash | The latest records were deleted or replaced, see below |
| No hasher is registered for the hash version of the record | The version of the record was changed |
| The record cannot be read | A value no longer has the format the bundle wrote |

## When the chain is broken

The bundle does not repair the chain.

- The verification stops at the first fault: the records after it are not checked.
- New transitions are still recorded.
- Compare the faulty record with a backup. Once its exact values are restored, the chain is valid again at this position.
- During development, empty the table: the chain starts again at position 1.

## Detecting the deletion of the latest records

A chain that lost its latest records is still a valid chain, only shorter. To detect it, keep a copy of the last hash outside of the database and pass it to the next verification:

```console
$ php bin/console workflow-history:verify --expected-hash=30a8ba6a26c45871680e2664beaa6fc3c413c1f2625d45f82dc06d0a4baf41b0
```

The chain is then also reported as broken when no record has this hash. In this case, no position is printed.

## Scheduling the verification

Run the verification regularly, for instance every night. This script keeps the last hash in a file, and leaves this file unchanged when the verification fails. Replace both paths:

```sh
#!/bin/sh
cd /path/to/the/project || exit 1
file=/var/backups/workflow-history.hash

[ -s "$file" ] && set -- "--expected-hash=$(cat "$file")"
output=$(php bin/console workflow-history:verify --no-ansi "$@") || { code=$?; echo "$output"; exit "$code"; }
hash=$(printf '%s\n' "$output" | sed -n 's/^Last hash: //p')
[ -n "$hash" ] && printf '%s\n' "$hash" > "$file.new" && mv "$file.new" "$file"
```

- Alert on every code other than 0. Code 65 means that the chain is broken. With any other code, the verification was not completed, or its hash was not saved: this is also the case while the history is empty.
- Run one verification at a time: otherwise, an older hash can replace the latest one.
- Verify the primary database: a replica that is late misses the latest records.
- Keep the file where an account that can change the history can neither change nor delete it: without this file, the deletion of the latest records is not detected.

## What the chain proves

It proves that a record has not changed since it was written. It does not prove that:

- the record describes a real transition;
- the subject only changed through its workflow: an order whose status is updated directly in its own table leaves no trace in the history;
- nobody rewrote the chain: someone who has both the database and the key can do it.

Some changes also remain undetected:

- the deletion of the latest records, without the `--expected-hash` option. An emptied table starts again at position 1 and still verifies;
- records added and deleted, or altered and restored, between two verifications;
- a value rewritten in another form that PHP reads as the same value;
- the order of the places in `from` or `to`, when there are several.

## Conditions of a reliable verification

Run the verification outside of any open transaction. Inside one, it reads the chain as this transaction sees it, which can be older than the latest transitions.

### On PostgreSQL

- Grant `SELECT` on the table itself to the account that verifies: a privilege on each column is not enough.
- Do not migrate the table during a verification: a migration that takes an `ACCESS EXCLUSIVE` lock, as most `ALTER TABLE` do, waits for the verification to end, and transitions wait behind it. The first transition waits until the migration ends, whatever the `lock.timeout` of the bundle; the others fail once it is reached.
- Do not verify the chain inside a `REPEATABLE READ` or `SERIALIZABLE` transaction that is already open: if a migration has rewritten the table in the meantime, this transaction sees it as empty, and the verdict is wrong.
- With DBAL 3 and without savepoints, a verification that fails inside an open transaction also forces this transaction to be rolled back.

### On MySQL and MariaDB

With another driver than PDO, a verification loads the whole table into memory.

### On SQLite

Use the WAL journal mode. In the other modes, a transition recorded during a verification waits for the verification to end. If the wait is longer than the busy timeout of the connection, the transition fails, and the connection can stay inside an open transaction. Until this connection is closed, what it writes is lost, and the other processes can neither record a transition nor verify the chain: see [Replaying a transaction](recording.md#replaying-a-transaction).
