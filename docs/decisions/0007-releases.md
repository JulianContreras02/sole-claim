# 7. Releases and what counts as a break

*2026-12-22*

## Decision

[Semantic versioning](https://semver.org/). While it is `0.x`, a minor version may break something, and says so in [the changelog](../../CHANGELOG.md). `1.0.0` comes when a real application depends on it.

A person starts each release. The tests run before the tag exists, because [Packagist does not let a stable version be changed](https://blog.packagist.com/immutable-versions-on-packagist/).

These are part of the API: the public classes without `@internal`, their methods and properties, **the names of the parameters**, the settings, the three columns that a source returns, and reading `workload`, `unit_key`, `partition_key`, `state` and `outcome` from the table.

These are not: the text of the messages, the SQL and the other columns.

| Change | Major version |
|---|---|
| An optional parameter at the end, a new event, a new field in a result | No |
| Renaming a parameter, or a new result for a unit | Yes |
| Having to migrate the table | Yes, with a guide |
| The formula of the idempotency key | Never, without keeping the old one |

## Rejected

- **A release on every push**, with `semantic-release`. Publishing is a decision, not a consequence.
- **`release-please`.** It opens a pull request with the token of the workflow, and GitHub does not run the CI on those by itself.
- **Starting at `1.0.0`.** It would promise stability for an API that nobody has used yet.

## Consequences

The date of a release depends on a person. There is no fixed calendar.
