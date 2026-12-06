<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use JsonException;
use RuntimeException;

/**
 * Authenticated provenance declarations for data-only theme imagery.
 *
 * A valid declaration proves only that the publisher signed the statement and
 * bound it to exact package bytes. It is not independent legal or licensing
 * approval and must never be used as publication authority.
 */
final class ThemeAssetProvenance
{
    public const PATH = 'assets/provenance.json';
    public const SCHEMA = 'adult-core-theme-asset-provenance-v1';

    /** @param array<string,mixed> $manifest
     * @return null|array{schema:string,path:string,review_status:string,commercial_approval:bool}
     */
    public static function declaration(array $manifest): ?array
    {
        $declaration = $manifest['asset_provenance'] ?? null;
        if ($declaration === null) {
            return null;
        }
        if (($manifest['type'] ?? null) !== 'theme' || !is_array($declaration) || array_is_list($declaration)) {
            throw new RuntimeException('Invalid signed theme asset provenance declaration.');
        }
        $keys = array_keys($declaration);
        sort($keys, SORT_STRING);
        if ($keys !== ['commercial_approval', 'path', 'review_status', 'schema']
            || ($declaration['schema'] ?? null) !== self::SCHEMA
            || ($declaration['path'] ?? null) !== self::PATH
            || !is_string($declaration['review_status'] ?? null)
            || !in_array($declaration['review_status'], ['publisher_review_required', 'publisher_approved'], true)
            || !is_bool($declaration['commercial_approval'] ?? null)
            || $declaration['commercial_approval'] !== ($declaration['review_status'] === 'publisher_approved')) {
            throw new RuntimeException('Invalid signed theme asset provenance declaration.');
        }
        return [
            'schema' => self::SCHEMA,
            'path' => self::PATH,
            'review_status' => $declaration['review_status'],
            'commercial_approval' => $declaration['commercial_approval'],
        ];
    }

    /**
     * @param array<string,mixed> $manifest
     * @param array<string,string> $files freshly signature/hash-verified package bytes
     * @param null|array<string,mixed> $blueprint already-validated signed blueprint, when available
     * @return list<array<string,mixed>>
     */
    public static function validatePackage(array $manifest, array $files, ?array $blueprint = null): array
    {
        $declaration = self::declaration($manifest);
        if ($declaration === null) {
            return [];
        }
        if (ThemePackageBlueprint::declaration($manifest) !== null && $blueprint === null) {
            throw new RuntimeException('Signed theme asset provenance requires its validated blueprint.');
        }
        $raw = $files[self::PATH] ?? null;
        if (!is_string($raw) || $raw === '' || strlen($raw) > 131_072) {
            throw new RuntimeException('Signed theme asset provenance is missing or unreadable.');
        }
        try {
            $document = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Signed theme asset provenance contains invalid JSON.');
        }
        if (!is_array($document) || array_is_list($document)) {
            throw new RuntimeException('Signed theme asset provenance is invalid.');
        }
        $keys = array_keys($document);
        sort($keys, SORT_STRING);
        if ($keys !== ['assets', 'commercial_approval', 'review_status', 'schema', 'theme_id']
            || ($document['schema'] ?? null) !== self::SCHEMA
            || ($document['theme_id'] ?? null) !== ($manifest['id'] ?? null)
            || ($document['review_status'] ?? null) !== $declaration['review_status']
            || ($document['commercial_approval'] ?? null) !== $declaration['commercial_approval']) {
            throw new RuntimeException('Signed theme asset provenance does not match its manifest declaration.');
        }
        $assets = $document['assets'] ?? null;
        if (!is_array($assets) || !array_is_list($assets) || $assets === [] || count($assets) > 72) {
            throw new RuntimeException('Signed theme asset provenance inventory is invalid.');
        }
        $expected = [];
        foreach ($files as $path => $_bytes) {
            if (preg_match('#^assets/.+\.(?:png|jpe?g|webp)$#iD', $path) === 1) {
                $expected[$path] = true;
            }
        }
        $seen = [];
        $validated = [];
        foreach ($assets as $asset) {
            $validated[] = self::validateAsset($asset, $files, $declaration['review_status'], $seen);
        }
        ksort($expected, SORT_STRING);
        ksort($seen, SORT_STRING);
        if (array_keys($seen) !== array_keys($expected)) {
            throw new RuntimeException('Signed theme asset provenance must cover every packaged image exactly once.');
        }
        if ($blueprint !== null) {
            self::validateBlueprintBindings($blueprint, $validated);
        }
        return $validated;
    }

    /**
     * Provenance is a safety classification, not merely a hash inventory. Bind
     * every blueprint reference to that classification so one signed image
     * cannot be aliased from a preview-only creator slot into public artwork.
     *
     * @param array<string,mixed> $blueprint
     * @param list<array<string,mixed>> $assets
     */
    private static function validateBlueprintBindings(array $blueprint, array $assets): void
    {
        $byPath = [];
        foreach ($assets as $asset) {
            $byPath[$asset['path']] = $asset;
        }
        $definitions = ThemePackageBlueprint::slotDefinitions($blueprint['schema'] ?? null);
        foreach (($blueprint['slots'] ?? []) as $slot) {
            if (!is_array($slot) || array_is_list($slot)) continue;
            $role = $slot['role'] ?? null;
            if (!is_string($role) || !isset($definitions[$role])) continue;
            $definition = $definitions[$role];
            $references = $definition['cardinality'] === 'list'
                ? ($slot['assets'] ?? []) : [$slot['asset'] ?? null];
            foreach ($references as $value) {
                $reference = ThemePackageBlueprint::assetReference($value);
                if ($reference === null) continue;
                $provenance = $byPath[$reference['path']] ?? null;
                $creatorCutout = $definition['type'] === 'creator_cutout';
                if (!is_array($provenance)
                    || $provenance['creator_cutout'] !== $creatorCutout
                    || $provenance['people_free'] !== !$creatorCutout
                    || $provenance['demo'] !== $reference['demo']
                    || ($creatorCutout && $reference['public_default'])) {
                    throw new RuntimeException(
                        'Signed theme blueprint asset classification does not match signed provenance.'
                    );
                }
            }
        }
    }

    /**
     * @param mixed $asset
     * @param array<string,string> $files
     * @param array<string,bool> $seen
     * @return array<string,mixed>
     */
    private static function validateAsset(mixed $asset, array $files, string $reviewStatus, array &$seen): array
    {
        if (!is_array($asset) || array_is_list($asset)) {
            throw new RuntimeException('Invalid signed theme asset provenance entry.');
        }
        $keys = array_keys($asset);
        sort($keys, SORT_STRING);
        $expectedKeys = [
            'creator_cutout', 'demo', 'generated_at', 'generator', 'mode', 'path', 'people_free',
            'prompt', 'rights_status', 'sha256', 'source_artifact_id', 'source_sha256',
            'source_type', 'transformation',
        ];
        sort($expectedKeys, SORT_STRING);
        if ($keys !== $expectedKeys) {
            throw new RuntimeException('Invalid signed theme asset provenance entry.');
        }
        $path = $asset['path'] ?? null;
        $sha = $asset['sha256'] ?? null;
        $sourceSha = $asset['source_sha256'] ?? null;
        $sourceId = $asset['source_artifact_id'] ?? null;
        $sourceType = $asset['source_type'] ?? null;
        $transformation = $asset['transformation'] ?? null;
        if (!is_string($path) || strlen($path) > 190
            || preg_match('#^assets/[A-Za-z0-9_./-]+\.(?:png|jpe?g|webp)$#iD', $path) !== 1
            || preg_match('#(?:^|/)\.{1,2}(?:/|$)#D', $path) === 1
            || !isset($files[$path]) || isset($seen[$path])
            || !is_string($sha) || preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1
            || !hash_equals($sha, hash('sha256', $files[$path]))
            || !is_string($sourceSha) || preg_match('/^[a-f0-9]{64}$/D', $sourceSha) !== 1
            || !is_string($sourceId) || preg_match('/^[A-Za-z0-9_.:-]{1,120}$/D', $sourceId) !== 1
            || !is_string($sourceType) || !in_array($sourceType, [
                'repository_baseline', 'repository_composite', 'openai_image_generation',
            ], true)
            || !is_string($transformation)
            || !in_array($transformation, [
                'none', 'ffmpeg-libwebp-q84', 'ffmpeg-libwebp-q82-alpha',
                'ffmpeg-theme-preview-v1',
            ], true)) {
            throw new RuntimeException('Invalid signed theme asset provenance binding.');
        }
        foreach (['people_free', 'creator_cutout', 'demo'] as $field) {
            if (!is_bool($asset[$field] ?? null)) {
                throw new RuntimeException('Invalid signed theme asset provenance safety flag.');
            }
        }
        if ($asset['creator_cutout'] && ($asset['people_free'] || !$asset['demo'])) {
            throw new RuntimeException('Creator cutout provenance must remain demo-only and separate from people-free art.');
        }
        $previewComposite = $sourceType === 'repository_composite'
            && preg_match('#^assets/previews/(?:desktop|tablet|mobile)\.webp$#D', $path) === 1;
        if (!$asset['creator_cutout'] && $asset['demo'] && !$previewComposite) {
            throw new RuntimeException('Environment and overlay provenance cannot be marked as demo creator imagery.');
        }
        if ($previewComposite && ($asset['creator_cutout'] || $asset['people_free'] || !$asset['demo'])) {
            throw new RuntimeException('Creator-bearing theme previews must remain private demo composites.');
        }
        if (($asset['rights_status'] ?? null) !== $reviewStatus) {
            throw new RuntimeException('Theme asset rights status does not match the signed package declaration.');
        }
        $generatedAt = $asset['generated_at'] ?? null;
        $generator = $asset['generator'] ?? null;
        $mode = $asset['mode'] ?? null;
        $prompt = $asset['prompt'] ?? null;
        if ($sourceType === 'repository_baseline') {
            if ($generatedAt !== null || $generator !== null || $mode !== null || $prompt !== null
                || $transformation !== 'none' || !hash_equals($sha, $sourceSha)) {
                throw new RuntimeException('Baseline theme asset provenance is inconsistent.');
            }
        } elseif ($sourceType === 'repository_composite') {
            $backgroundOnly = $path === 'assets/previews/backgrounds-only.webp';
            if ($generatedAt !== null || $generator !== 'ffmpeg' || $mode !== 'maintainer'
                || $prompt !== null || $transformation !== 'ffmpeg-theme-preview-v1'
                || (!$backgroundOnly && !$previewComposite)
                || ($backgroundOnly && (!$asset['people_free'] || $asset['creator_cutout'] || $asset['demo']))) {
                throw new RuntimeException('Repository-derived theme preview provenance is inconsistent.');
            }
        } else {
            if (!is_string($generatedAt) || preg_match('/^20\d{2}-\d{2}-\d{2}$/D', $generatedAt) !== 1
                || $generator !== 'openai-imagegen' || $mode !== 'built-in'
                || !is_string($prompt) || strlen(trim($prompt)) < 40 || strlen($prompt) > 4_000
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $prompt) === 1
                || $transformation === 'none') {
                throw new RuntimeException('Generated theme asset provenance is incomplete.');
            }
        }
        $seen[$path] = true;
        return $asset;
    }
}
