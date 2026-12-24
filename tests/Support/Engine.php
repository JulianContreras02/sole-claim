<?php

declare(strict_types=1);

namespace SoleClaim\Tests\Support;

/** A real engine and the tables this PHPUnit process owns in it: Infection runs several processes at once. */
enum Engine: string
{
    case MySql = 'mysql';
    case PgSql = 'pgsql';

    public static function table(): string
    {
        $token = getenv('TEST_TOKEN');

        return 'work_units_' . (is_string($token) && $token !== '' ? $token : 'main');
    }

    /** @param array<int, mixed> $options */
    public function connect(array $options = [], string $charset = 'utf8mb4'): \PDO
    {
        $dsn = getenv($this === self::MySql ? 'TEST_MYSQL_DSN' : 'TEST_PGSQL_DSN');
        if (! is_string($dsn)) {
            throw new \LogicException("Set TEST_{$this->name}_DSN, or run only the suites of the engines you have.");
        }

        return new \PDO($this === self::MySql ? "$dsn;charset=$charset" : $dsn, options: $options + [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /** Creates the control table from the DDL the package ships, and a table for the writes of the "user". */
    public function migrate(\PDO $db): void
    {
        $table = self::table();
        $ddl = (string) file_get_contents(__DIR__ . "/../../resources/schema/{$this->value}.sql");
        $db->exec("DROP TABLE IF EXISTS $table");
        foreach (explode(';', str_replace('work_units', $table, (string) preg_replace('/^--.*$/m', '', $ddl))) as $statement) {
            if (trim($statement) !== '') {
                $db->exec($statement);
            }
        }
        $db->exec("DROP TABLE IF EXISTS {$table}_effects");
        $db->exec("CREATE TABLE {$table}_effects (id INT PRIMARY KEY, note VARCHAR(50))" . ($this === self::MySql ? ' ENGINE=InnoDB' : ''));
    }
}
