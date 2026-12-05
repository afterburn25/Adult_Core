<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use PDO;
use RuntimeException;

/** Fail-closed package-transition gate for every retained m40 customization byte set. */
final class ThemeCustomizationCompatibility
{
    /** @param array<string,mixed> $targetBlueprint */
    public static function assertRetained(PDO $pdo, string $themeId, array $targetBlueprint): void
    {
        if (!ThemeCustomizationSchema::installed($pdo)) return;
        $documents = [];
        $q = $pdo->prepare('SELECT draft_json,published_json FROM ac_theme_customizations WHERE theme_id=?');
        $q->execute([$themeId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            if (!is_string($row['draft_json'] ?? null)) {
                throw new RuntimeException('Retained theme customization draft is invalid.');
            }
            $documents[] = $row['draft_json'];
            if (($row['published_json'] ?? null) !== null) {
                if (!is_string($row['published_json'])) {
                    throw new RuntimeException('Retained theme customization publication is invalid.');
                }
                $documents[] = $row['published_json'];
            }
        }
        $q = $pdo->prepare('SELECT customization_json FROM ac_theme_customization_history WHERE theme_id=? ORDER BY revision ASC');
        $q->execute([$themeId]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $json) {
            if (!is_string($json)) throw new RuntimeException('Retained theme customization history is invalid.');
            $documents[] = $json;
        }
        foreach ($documents as $json) {
            try {
                ThemeCustomization::decode($json, $themeId, $targetBlueprint);
            } catch (RuntimeException $e) {
                throw new RuntimeException(
                    'Target theme generation is incompatible with retained customization roles. '
                    . 'Remove or migrate the affected draft, publication and history before transition.',
                    0,
                    $e,
                );
            }
        }
    }
}
