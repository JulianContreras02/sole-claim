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

    public function connectTo(string $database): \PDO
    {
        $config = $this->config();

        return new \PDO("{$this->value}:host={$config['host']};port={$config['port']};dbname=$database", $config['username'], $config['password']);
    }

    /** @return array<string, string> the same database, as config/database.php declares a connection */
    public function config(): array
    {
        $dsn = (string) getenv($this === self::MySql ? 'TEST_MYSQL_DSN' : 'TEST_PGSQL_DSN');
        parse_str(str_replace(';', '&', (string) preg_replace('/^\w+:/', '', $dsn)), $parts);
        $read = static fn(string $name, string $default = ''): string => is_string($parts[$name] ?? null) ? $parts[$name] : $default;

        return [
            'driver' => $this->value,
            'host' => $read('host'),
            'port' => $read('port', $this === self::MySql ? '3306' : '5432'),
            'database' => $read('dbname'),
            'username' => $read('user'),
            'password' => $read('password'),
            'charset' => $this === self::MySql ? 'utf8mb4' : 'utf8',
        ];
    }

    /** Columns, keys and indexes of a table, as the engine sees them. */
    public function describe(string $table): string
    {
        $queries = $this === self::MySql ? ["SHOW CREATE TABLE $table"] : [
            "SELECT column_name, data_type, collation_name, character_maximum_length, datetime_precision, is_nullable, column_default, is_identity, identity_generation
               FROM information_schema.columns WHERE table_name = '$table' ORDER BY ordinal_position",
            "SELECT indexdef FROM pg_indexes WHERE tablename = '$table' ORDER BY indexname",
            "SELECT conname, pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = '$table'::regclass ORDER BY conname",
        ];
        $db = $this->connect();
        $found = array_map(static fn(string $sql): array => $db->prepare($sql) |> (static function (\PDOStatement $statement): array {
            $statement->execute();

            return $statement->fetchAll(\PDO::FETCH_NUM);
        }), $queries);

        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', json_encode($found, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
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
