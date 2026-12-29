# Contributing

Found something wrong, in the code or in what the documents say about it? Open an issue. For a change of behaviour, please open one before writing the code.

## Running it

Only Docker is needed.

```bash
docker compose up --detach --build --wait
docker compose exec php composer install
docker compose exec php vendor/bin/phpunit --testsuite unit,mysql,pgsql
```

| What | Command, inside the `php` container | How long |
|---|---|---|
| Style, static analysis, layers and dependencies | `composer style`, `composer analyse`, `composer layers`, `composer dependencies` | seconds |
| The core | `vendor/bin/phpunit --testsuite unit,mysql,pgsql` | a minute |
| The bridge | `vendor/bin/phpunit --testsuite laravel-mysql,laravel-pgsql` | a minute |
| Real workers that are killed | `vendor/bin/phpunit --testsuite guarantees-mysql,guarantees-pgsql` | several minutes |
| Breaking the code on purpose | `composer mutation` | the longest |

`PHP_VERSION`, `MYSQL_VERSION` and `POSTGRES_VERSION` choose other versions: `POSTGRES_VERSION=15 docker compose up --detach --build --wait`. Changing the version of an engine needs `docker compose down --volumes` first, which deletes its test data.

## What a change needs

- A test that fails without it. If it protects from something, also a control: the same test without the protection.
- The same behaviour on MySQL and PostgreSQL. If that is impossible, the documents say so.
- Both READMEs, when it changes what they say. [A test](tests/Unit/DocumentationTest.php) compares their tables and checks every link inside the repository.
- No new dependency in `require`, unless there is a very good reason.
