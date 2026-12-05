<?php

declare(strict_types=1);

use AdultCore\Theme\ThemeVerifiedGeneration;

/**
 * Test-only constructor for pure renderer fixtures. Production code has no
 * array-to-capability API and must freshly verify an installed generation.
 *
 * @param array<string,mixed> $blueprint
 */
function themeGenerationFixture(
    string $themeId,
    array $blueprint,
    ?string $generationId = null,
): ThemeVerifiedGeneration {
    $reflection = new ReflectionClass(ThemeVerifiedGeneration::class);
    /** @var ThemeVerifiedGeneration $generation */
    $generation = $reflection->newInstanceWithoutConstructor();
    foreach ([
        'themeId' => $themeId,
        'generationId' => $generationId ?? hash('sha256', $themeId . "\0fixture-generation"),
        'blueprint' => $blueprint,
    ] as $property => $value) {
        $reflection->getProperty($property)->setValue($generation, $value);
    }
    return $generation;
}
