# Changelog

What changes for those who use the library. It follows [semantic versioning](https://semver.org/); while it is `0.x`, a minor version may break something ([what counts as a break](docs/decisions/0007-releases.md)).

## Unreleased

The first version.

- Registering units from a query or from any iterable, each one once.
- Claiming them in chunks, with a lease that the clock of the database measures.
- Closing each unit together with your own writes, in one transaction.
- MySQL 8.4 and 9.7, PostgreSQL 15 to 19, PHP 8.5 and 8.6.
- Laravel 13, through a service provider that is discovered on its own.
