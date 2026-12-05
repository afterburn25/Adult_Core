<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use PDO;
use RuntimeException;

/** Connection-scoped per-theme mutex shared by m40 writers and package transitions. */
final class ThemeCustomizationMutex
{
    /** @var array<string,bool> */
    private static array $portable = [];
    private bool $released = false;

    private function __construct(
        private readonly PDO $pdo,
        private readonly string $name,
        private readonly bool $mysql,
    ) {}

    public static function acquire(PDO $pdo, string $themeId): self
    {
        ThemeCustomization::empty($themeId);
        $name = 'ac-theme-' . substr(hash('sha256', $themeId), 0, 48);
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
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
        return new self($pdo, $name, $mysql);
    }

    public function release(): void
    {
        if ($this->released) return;
        $this->released = true;
        if ($this->mysql) {
            $q = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $q->execute([$this->name]);
            if ((int)$q->fetchColumn() !== 1) {
                throw new RuntimeException('Theme customization mutex ownership was lost.');
            }
        } else unset(self::$portable[$this->name]);
    }

    public function __destruct()
    {
        if ($this->released) return;
        try {$this->release();} catch (\Throwable) {}
    }
}
