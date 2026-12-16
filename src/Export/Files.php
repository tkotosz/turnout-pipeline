<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Export;

/** @internal Where the files of an export are given: relative to a project's root, never from a machine's root. */
final class Files
{
    private function __construct()
    {
    }

    /**
     * A file relative to the root. One outside it that a package installed in the root's
     * `vendor/` holds (a path repository's symlink, resolved by PHP) is given where the project
     * has it: `vendor/acme/lib/src/Step.php`. Any other: null, left out (never a path from the
     * machine's root, never a bare name a link would not find). With no root (''): its name only.
     */
    public static function relative(string $file, string $root): ?string
    {
        if ($root === '') {
            return basename($file);
        }
        $real = realpath($file);
        $real = $real === false ? $file : $real;
        $base = realpath($root);
        foreach ([$root, $base === false ? $root : $base] as $folder) {
            foreach ([$file, $real] as $path) {
                if (str_starts_with($path, "$folder/")) {
                    return substr($path, strlen($folder) + 1);
                }
            }
        }
        foreach (self::installed($root) as $folder => $inProject) {
            if (str_starts_with($real, "$folder/")) {
                return $inProject . substr($real, strlen($folder));
            }
        }

        return null;
    }

    /**
     * @var array<string, array<string, string>> by root: each installed package's real folder → its folder in the
     *     project
     */
    private static array $installed = [];

    /**
     * The packages Composer installed in the root's `vendor/`, by their real folder: where the
     * project has each (`vendor/acme/lib`).
     *
     * @return array<string, string>
     */
    private static function installed(string $root): array
    {
        if (isset(self::$installed[$root])) {
            return self::$installed[$root];
        }
        $installed = [];
        $json = is_file("$root/vendor/composer/installed.json")
            ? file_get_contents("$root/vendor/composer/installed.json")
            : false;
        $data = $json === false ? null : json_decode($json, true);
        $packages = is_array($data) ? ($data['packages'] ?? $data) : [];
        foreach (is_array($packages) ? $packages : [] as $package) {
            if (
                !is_array($package)
                || !is_string($package['name'] ?? null)
                || !is_string($package['install-path'] ?? null)
            ) {
                continue;
            }
            $folder = realpath("$root/vendor/composer/{$package['install-path']}");
            if ($folder !== false) {
                $installed[$folder] = "vendor/{$package['name']}";
            }
        }

        return self::$installed[$root] = $installed;
    }
}
