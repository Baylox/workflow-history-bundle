# Reading the history

The history is a regular Doctrine entity, `Baylox\WorkflowHistoryBundle\Entity\HistoryRecord`. Doctrine never updates it, but can still delete it: never pass a record to `remove()`. To forbid it in the database, see [Rights of the account](databases.md#rights-of-the-account).

## The content of a record

`toTransitionRecord()` returns what was recorded, in an object with public read-only properties:

| Property | Type | Content |
| --- | --- | --- |
| `workflowName` | `string` | The name of the workflow, such as `order` |
| `subjectClass` | `string` | The class of the entity |
| `subjectId` | `string` | Its identifier, always as a string |
| `transitionName` | `string` | The name of the transition |
| `from` | `list<string>` | The places the subject left |
| `to` | `list<string>` | The places the subject entered |
| `actor` | `?string` | See [The actor](recording.md#the-actor) |
| `occurredAt` | `DateTimeImmutable` | The date in UTC, to the second |
| `comment` | `?string` | See [The comment](recording.md#the-comment) |

The record itself adds its place in the chain: `getPosition()`, `getHash()` and `getHashVersion()`. All the subjects share a single chain, so the positions of one subject do not follow one another.

## Querying it

The properties have the same names in a query, whether you use `findBy()`, DQL or a query builder:

```php
use App\Entity\Order;
use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;

$records = $entityManager->getRepository(HistoryRecord::class)->findBy(
    ['subjectClass' => Order::class, 'subjectId' => (string) $order->getId()],
    ['position' => 'ASC'],
);
```

- Sort by `position`: several records can have the same date.
- `occurredAt` is stored as a Unix timestamp: compare it with an integer.
- `from` and `to` are stored as JSON lists: `findBy(['to' => 'paid'])` finds nothing. Filter by `transitionName` instead.
- The table has an index on `subjectClass` and `subjectId`: give both. The actor, the date and the other recorded values have none.
- The history keeps the class name of the time of the transition. After renaming an entity class, query both names: `'subjectClass' => [Order::class, 'App\Entity\OldOrder']`. Do not update the records: it would break the chain.
- On MySQL and MariaDB, the default collations ignore case and accents: a query for the subject `aB1` also returns the records of `ab1`. If your identifiers can differ only in this way, compare `subjectId` again in PHP.

## Displaying it

In a Twig template that receives these records:

```twig
<ul>
    {% for record in records %}
        {% set transition = record.toTransitionRecord %}
        <li>
            {{ transition.occurredAt|date('Y-m-d H:i') }}:
            {{ transition.from|join(', ') }} → {{ transition.to|join(', ') }}
            by {{ transition.actor ?? 'nobody' }}
            {% if transition.comment %}({{ transition.comment }}){% endif %}
        </li>
    {% endfor %}
</ul>
```
