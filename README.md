# Workflow History Bundle

[![CI](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/Baylox/workflow-history-bundle/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

A Symfony bundle that automatically records every `symfony/workflow` transition (subject, transition, from, to, actor, date, comment) in an append-only table, protected by a verifiable hash chain.

## Requirements

- PHP >= 8.2
- Symfony 7.4 or 8.x
- Doctrine ORM 3

## Installation

## Configuration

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

## License

Released under the [MIT License](LICENSE).
