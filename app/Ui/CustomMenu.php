<?php

declare(strict_types=1);

namespace SesamePortal;

final class CustomMenu
{
    private const MAX_JSON_BYTES = 16384;
    private const MAX_ICON_BYTES = 65536;

    /** @return array<string, list<array{href:string, label:string, iconSrc:?string}>> */
    public static function items(string $role, string $locale): array
    {
        $items = ['view' => [], 'admin' => []];
        foreach (self::entries() as $entry) {
            if (!self::allowed($entry, $role)) {
                continue;
            }
            $label = self::label($entry, $locale);
            if ($label === '') {
                continue;
            }
            $items[$entry['section']][] = [
                'href' => $entry['href'],
                'label' => $label,
                'iconSrc' => self::iconSource(Config::stateDir() . '/custom/menu.d', $entry['icon']),
            ];
        }
        return $items;
    }

    public static function allowed(array $entry, string $role): bool
    {
        return !$entry['adminOnly'] || $role === 'admin';
    }

    public static function label(array $entry, string $locale): string
    {
        $label = $entry['label'];
        if (is_array($label)) {
            $label = $label[$locale] ?? $label['en'] ?? $label['ru'] ?? null;
        }
        return is_string($label) ? trim($label) : '';
    }

    /** One registration controls the page, its assets and nginx auth_request. */
    public static function module(string $id): ?array
    {
        foreach (self::entries() as $entry) {
            if ($entry['module'] === $id) {
                return $entry;
            }
        }
        return null;
    }

    private static function entries(): array
    {
        $entries = [];
        $registered = [];
        $dir = Config::stateDir() . '/custom/menu.d';
        if (!is_dir($dir) || is_link($dir)) {
            return [];
        }

        // Independent, ordered files let each local application own its link.
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name[0] === '.' || !str_ends_with($name, '.json')) {
                continue;
            }
            $raw = self::readFile($dir . '/' . $name, self::MAX_JSON_BYTES);
            if ($raw === null) {
                continue;
            }
            $entry = json_decode($raw, true, 8);
            if (!is_array($entry)) {
                continue;
            }
            $section = $entry['section'] ?? 'admin';
            $adminOnly = array_key_exists('adminOnly', $entry) ? $entry['adminOnly'] : false;
            if (!in_array($section, ['view', 'admin'], true) || !is_bool($adminOnly)) {
                continue;
            }

            $href = $entry['href'] ?? null;
            // Browsers also treat backslashes as separators in HTTP URLs.
            if (!is_string($href) || !str_starts_with($href, '/') || str_starts_with($href, '//')
                || str_contains($href, '\\') || preg_match('/[\x00-\x20\x7f]/', $href)) {
                continue;
            }
            $label = $entry['label'] ?? null;
            if (is_array($label)) {
                $label = array_filter($label, static fn($v) => is_string($v) && trim($v) !== '');
            }
            if (!(is_array($label) ? $label !== [] : is_string($label) && trim($label) !== '')) {
                continue;
            }
            $id = $entry['module'] ?? null;
            if (array_key_exists('module', $entry)) {
                if (!is_string($id) || !preg_match('/\A[a-z][a-z0-9_-]{0,62}\z/', $id)
                    || $href !== "/$id/" || in_array($id, ['admin','api','assets','viewer','video-walls','login','logout','settings','favorite','portal-modules'], true)) {
                    continue;
                }
                // Conflicting registrations must never broaden access.
                if (isset($registered[$id])) {
                    unset($entries[$registered[$id]]);
                    continue;
                }
                $registered[$id] = $name;
                $base = Config::stateDir() . '/custom/modules';
                $root = $base . '/' . $id;
                if (is_link($base) || is_link($root) || !is_file($root . '/index.html')
                    || is_link($root . '/index.html') || !is_readable($root . '/index.html')) {
                    continue;
                }
            }
            $entries[$name] = [
                'module' => $id, 'section' => $section, 'href' => $href,
                'api' => $id !== null && ($entry['api'] ?? false) === true,
                'mediaOrigin' => $entry['mediaOrigin'] ?? null,
                'adminOnly' => $section === 'admin' || $adminOnly,
                'label' => $label, 'icon' => $entry['icon'] ?? null,
            ];
        }
        return $entries;
    }

    private static function readFile(string $path, int $limit): ?string
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, $limit + 1);
        return $bytes !== false && strlen($bytes) <= $limit ? $bytes : null;
    }

    private static function iconSource(string $dir, mixed $name): ?string
    {
        if (!is_string($name) || !preg_match('/\A[\pL\pN_-][\pL\pM\pN._ -]*\.(svg|png)\z/iu', $name, $match)) {
            return null;
        }
        $bytes = self::readFile($dir . '/' . $name, self::MAX_ICON_BYTES);
        if ($bytes === null || $bytes === '') {
            return null;
        }

        if (strtolower($match[1]) === 'png') {
            if ((@getimagesizefromstring($bytes)[2] ?? null) !== IMAGETYPE_PNG) {
                return null;
            }
            $type = 'image/png';
        } else {
            if (!preg_match('/<svg[\s>\/]/', $bytes)) {
                return null;
            }
            $type = 'image/svg+xml';
        }
        // Keep local files out of the web root and never insert SVG markup into the page.
        return 'data:' . $type . ';base64,' . base64_encode($bytes);
    }
}
