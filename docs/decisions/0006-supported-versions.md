# 6. Only versions with active support

*2026-12-22*

## Decision

| | Supported | Source, read on 2026-12-22 |
|---|---|---|
| PHP | 8.5 and 8.6 | [php.net](https://www.php.net/supported-versions.php): 8.4 leaves active support on 2026-12-31 |
| Laravel | 13 | [laravel.com](https://laravel.com/docs/13.x/releases): 12 only receives security fixes |
| MySQL | 8.4 and 9.7 | The two long-term versions, in the [lifetime support document](https://www.oracle.com/us/assets/lifetime-support-technology-069183.pdf) |
| PostgreSQL | 15 to 19 | [postgresql.org](https://www.postgresql.org/support/versioning/): 14 ended on 2026-11-12 |

Every push tests all the engines with both versions of PHP, and also the oldest dependencies that `composer.json` accepts.

When a version leaves active support, the next minor version of the library stops accepting it. Composer keeps giving the last one that worked to those who still use it.

## Rejected

- **Everything that receives security fixes.** Twice the combinations, for projects that are not adopting new libraries.
- **Only the latest of each one.** Databases are updated late: a library for PostgreSQL 19 alone would be of no use to almost anybody.
- **MariaDB, because it resembles MySQL.** Its locks and its functions differ, and nothing here was tested on it.

## Consequences

PHP 8.5 is a high requirement in 2026. In exchange, ignoring a lost unit is a warning of the language and not a paragraph in the documentation.
