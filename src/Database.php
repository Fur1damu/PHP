<?php
declare(strict_types=1);

namespace Worktime;

use PDO;
use PDOException;
use PDOStatement;
use Throwable;

final class Database
{
    public readonly PDO $pdo;

    public function __construct(array $config, bool $migration = false)
    {
        $this->pdo = new PDO(
            $config['dsn'],
            $config[$migration ? 'migration_user' : 'user'],
            $config[$migration ? 'migration_password' : 'password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false]
        );
        $this->pdo->exec("SET time_zone = '+00:00', innodb_lock_wait_timeout = 1");
    }

    public function query(string $sql, array $parameters = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    public function one(string $sql, array $parameters = []): ?array
    {
        return $this->query($sql, $parameters)->fetch() ?: null;
    }

    public function all(string $sql, array $parameters = []): array
    {
        return $this->query($sql, $parameters)->fetchAll();
    }

    public function insert(string $sql, array $parameters = []): int
    {
        $this->query($sql, $parameters);
        return (int)$this->pdo->lastInsertId();
    }

    public function transaction(callable $operation): mixed
    {
        $started = hrtime(true);
        for ($attempt = 1; ; $attempt++) {
            $this->pdo->beginTransaction();
            try {
                $result = $operation();
                $this->pdo->commit();
                return $result;
            } catch (Throwable $error) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                if (!$error instanceof PDOException || !in_array((int)($error->errorInfo[1] ?? 0), [1213, 1205], true)) {
                    throw $error;
                }
                if ($attempt >= 3 || hrtime(true) - $started > 1_550_000_000) {
                    throw new Problem(503, 'Данные заняты другой операцией. Повторите запрос.');
                }
                usleep(20_000 * $attempt);
            }
        }
    }
}
