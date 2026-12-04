<?php

declare(strict_types=1);

namespace AdultCore\Package;

final class PackageCatalog
{
    public const TYPES = ['all', 'module', 'theme'];
    public const STATUSES = ['all', 'enabled', 'disabled', 'attention', 'configurable'];

    /**
     * @param array<string, mixed> $query
     * @return array{q:string,type:string,status:string}
     */
    public static function filters(array $query): array
    {
        $search = is_string($query['q'] ?? null) ? trim($query['q']) : '';
        if (strlen($search) > 80) {
            $search = substr($search, 0, 80);
        }

        $type = is_string($query['type'] ?? null) && in_array($query['type'], self::TYPES, true)
            ? $query['type'] : 'all';
        $status = is_string($query['status'] ?? null) && in_array($query['status'], self::STATUSES, true)
            ? $query['status'] : 'all';

        return ['q' => $search, 'type' => $type, 'status' => $status];
    }

    /**
     * @param list<array<string, mixed>> $packages
     * @return array{installed:int,active:int,attention:int,themes:int,configurable:int}
     */
    public static function summary(array $packages): array
    {
        $summary = ['installed' => count($packages), 'active' => 0, 'attention' => 0, 'themes' => 0, 'configurable' => 0];
        foreach ($packages as $package) {
            $blocked = is_array($package['blocked'] ?? null) ? $package['blocked'] : [];
            if (($package['enabled'] ?? false) === true && $blocked === []) {
                ++$summary['active'];
            }
            if ($blocked !== []) {
                ++$summary['attention'];
            }
            if (($package['type'] ?? null) === 'theme') {
                ++$summary['themes'];
            }
            if (self::isConfigurable($package)) {
                ++$summary['configurable'];
            }
        }
        return $summary;
    }

    /**
     * @param list<array<string, mixed>> $packages
     * @param array{q:string,type:string,status:string} $filters
     * @return list<array<string, mixed>>
     */
    public static function filter(array $packages, array $filters): array
    {
        $result = [];
        foreach ($packages as $package) {
            if ($filters['type'] !== 'all' && ($package['type'] ?? null) !== $filters['type']) {
                continue;
            }
            $blocked = is_array($package['blocked'] ?? null) ? $package['blocked'] : [];
            $matchesStatus = match ($filters['status']) {
                'enabled' => ($package['enabled'] ?? false) === true,
                'disabled' => ($package['enabled'] ?? false) !== true,
                'attention' => $blocked !== [],
                'configurable' => self::isConfigurable($package),
                default => true,
            };
            if (!$matchesStatus) {
                continue;
            }
            if ($filters['q'] !== '') {
                $haystack = implode(' ', array_filter([
                    $package['name'] ?? null,
                    $package['id'] ?? null,
                    $package['publisher'] ?? null,
                    $package['version'] ?? null,
                    $package['type'] ?? null,
                ], 'is_string'));
                if (stripos($haystack, $filters['q']) === false) {
                    continue;
                }
            }
            $result[] = $package;
        }
        return $result;
    }

    /** @param array<string, mixed> $package */
    private static function isConfigurable(array $package): bool
    {
        $settings = $package['admin_info_settings'] ?? null;
        return is_array($settings) && is_array($settings['schema'] ?? null) && $settings['schema'] !== [];
    }
}
