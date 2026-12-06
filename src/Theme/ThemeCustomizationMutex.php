<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use PDO;
use RuntimeException;

/** Selected-database/theme mutex shared by m40 writers and package transitions. */
final class ThemeCustomizationMutex
{
    /** @var array<int,array<string,bool>> Locks owned by this process on each PDO connection. */
    private static array $owned = [];
    /** @var array<string,bool> Portable same-process locks for non-MySQL test/runtime drivers. */
    private static array $portable = [];
    private bool $released = false;

    private function __construct(
        private readonly PDO $pdo,
        private readonly int $connectionId,
        private readonly string $name,
        private readonly string $themeId,
        private readonly bool $mysql,
    ) {}

    public static function acquire(PDO $pdo, string $themeId): self
    {
        ThemeCustomization::empty($themeId);
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $mysql = $driver === 'mysql';
        $scope = self::databaseScope($pdo, $driver);
        // MySQL/MariaDB named locks are server-wide. Include the authenticated
        // selected database so unrelated Adult Core sites on shared hosting
        // cannot collide on a common theme slug.
        $name = 'ac-theme-' . substr(hash('sha256', $scope), 0, 16)
            . '-' . substr(hash('sha256', $themeId), 0, 32);
        $connectionId = spl_object_id($pdo);
        if (isset(self::$owned[$connectionId][$name])) {
            // GET_LOCK is re-entrant on one MySQL session, so refuse locally
            // before the server can silently increment the ownership count.
            throw new RuntimeException('Theme customization or package transition is already in progress.');
        }
        if ($mysql) {
            $q = $pdo->prepare('SELECT GET_LOCK(?,0)');
            $q->execute([$name]);
            if ((int)$q->fetchColumn() !== 1) {
                throw new RuntimeException('Theme customization or package transition is already in progress.');
            }
        } else {
            if (isset(self::$portable[$name])) {
                throw new RuntimeException('Theme customization or package transition is already in progress.');
            }
            self::$portable[$name] = true;
        }
        self::$owned[$connectionId][$name] = true;
        return new self($pdo, $connectionId, $name, $themeId, $mysql);
    }

    /**
     * Guard an explicit repository operation that runs inside a package-owned
     * transition. This proves the exact PDO connection and theme mutex are
     * still held; it is not an alternate lock acquisition path.
     */
    public function assertHeld(PDO $pdo, string $themeId): void
    {
        ThemeCustomization::empty($themeId);
        if ($this->released || $pdo !== $this->pdo || $themeId !== $this->themeId
            || !isset(self::$owned[$this->connectionId][$this->name])) {
            throw new RuntimeException('The required theme customization mutex is not held.');
        }
    }

    public function release(): void
    {
        if ($this->released) return;
        $this->released = true;
        try {
            if ($this->mysql) {
                $q = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
                $q->execute([$this->name]);
                if ((int)$q->fetchColumn() !== 1) {
                    throw new RuntimeException('Theme customization mutex ownership was lost.');
                }
            } else unset(self::$portable[$this->name]);
        } finally {
            unset(self::$owned[$this->connectionId][$this->name]);
            if ((self::$owned[$this->connectionId] ?? []) === []) unset(self::$owned[$this->connectionId]);
        }
    }

    public function __destruct()
    {
        if ($this->released) return;
        try {$this->release();} catch (\Throwable) {}
    }

    private static function databaseScope(PDO $pdo, string $driver): string
    {
        if ($driver === 'mysql') {
            $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
            if (!is_string($database) || $database === '' || strlen($database) > 128) {
                throw new RuntimeException('Cannot identify the selected theme-customization database.');
            }
            return "mysql\0" . $database;
        }
        if ($driver === 'sqlite') {
            $rows = $pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if (($row['name'] ?? null) === 'main' && is_string($row['file'] ?? null)) {
                    return $row['file'] === '' ? 'sqlite-memory-' . spl_object_id($pdo) : 'sqlite\0' . $row['file'];
                }
            }
        }
        return $driver . '\0' . spl_object_id($pdo);
    }
}
