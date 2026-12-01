<?php

declare(strict_types=1);

/**
 * Local-only paths for the matched release checkout and generated JSON evidence.
 */
final class ReleaseEvidencePaths
{
    /**
     * Verify that the launcher loaded the selected checkout, not another one.
     * @throws InvalidArgumentException
     */
    public static function assertAutoloaded(string $project): void
    {
        if (!in_array(self::autoload($project), get_included_files(), true)) {
            throw new InvalidArgumentException('Start the harness with the selected checkout Composer autoloader via auto_prepend_file.');
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function autoload(string $project): string
    {
        $root = self::project($project);
        $path = $root . '/vendor/autoload.php';

        if (!is_file($path) || realpath($path) !== $path) {
            throw new InvalidArgumentException('Missing or redirected target autoloader.');
        }

        return $path;
    }

    /**
     * Return a canonical local path inside the approved evidence locations.
     * The directory is resolved, the filename grammar excludes path separators,
     * and symlinks and non-regular files are rejected before returning.
     *
     * @throws InvalidArgumentException
     */
    public static function evidence(string $path, bool $mustExist = false): string
    {
        return $mustExist ? self::existing($path) : self::validatedOutput($path);
    }

    /** @throws InvalidArgumentException */
    public static function existing(string $path): string
    {
        $requested = self::validatedOutput($path);

        return self::existingEvidence(dirname($requested), $requested);
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function project(string $path): string
    {
        $root = dirname(__DIR__, 3);
        $resolved = realpath($path);

        if ($resolved === $root) {
            return $root;
        }

        if (basename($root) === 'candidate') {
            $baseline = dirname($root) . '/baseline';
            if ($resolved === $baseline && !is_link($baseline)) {
                return $baseline;
            }
        }

        throw new InvalidArgumentException('Project must be the current or matched baseline checkout.');
    }

    /**
     * Resolve approved roots from the checkout or the system temporary directory.
     * @throws InvalidArgumentException
     */
    private static function approvedEvidenceDirectory(string $directory, string $stem): string
    {
        $root = dirname(__DIR__, 3);
        $workspace = basename($root) === 'candidate' ? dirname($root) : $root;
        $evidence = $workspace . '/release-evidence';

        if ($directory === $evidence) {
            return $evidence;
        }
        if ($directory === $evidence . '/pairs') {
            return $evidence . '/pairs';
        }

        $temp = realpath(sys_get_temp_dir());
        if ($temp === false) {
            throw new InvalidArgumentException('Evidence path is outside the approved local files.');
        }
        if ($directory === $temp && preg_match('/^dblayer-(repository-host|soak-test)-[a-f0-9]{12}$/D', $stem) === 1) {
            return $temp;
        }

        $leaf = basename($directory);
        if (dirname($directory) === $temp && preg_match('/^dblayer-evidence-[a-f0-9]{12}$/D', $leaf) === 1) {
            return $temp . '/' . $leaf;
        }

        throw new InvalidArgumentException('Evidence path is outside the approved local files.');
    }

    /**
     * Select an existing regular file from the approved local directory. The
     * requested path is used only for exact matching, not as a read target.
     * @throws InvalidArgumentException
     */
    private static function existingEvidence(string $directory, string $requested): string
    {
        try {
            $entries = new DirectoryIterator($directory);
            foreach ($entries as $entry) {
                if ($entry->getPathname() === $requested && !$entry->isLink() && $entry->isFile()) {
                    $canonical = $entry->getRealPath();
                    if ($canonical === $requested) {
                        return $canonical;
                    }
                }
            }
        } catch (RuntimeException $failure) {
            throw new InvalidArgumentException('Unable to inspect the approved evidence directory.', previous: $failure);
        }

        throw new InvalidArgumentException('Evidence path is outside the approved local files.');
    }

    /** @throws InvalidArgumentException */
    private static function validatedOutput(string $path): string
    {
        if (str_contains($path, ':') || str_contains($path, "\0")) {
            throw new InvalidArgumentException('Evidence must be a local JSON file.');
        }

        $directory = realpath(dirname($path));
        $name = basename($path);
        if ($directory === false || !str_ends_with($name, '.json')) {
            throw new InvalidArgumentException('Invalid evidence file path.');
        }

        $stem = substr($name, 0, -5);
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D', $stem) !== 1) {
            throw new InvalidArgumentException('Invalid evidence file path.');
        }

        $approved = self::approvedEvidenceDirectory($directory, $stem);
        $resolved = $approved . '/' . $stem . '.json';
        if (is_link($resolved) || (file_exists($resolved) && !is_file($resolved))) {
            throw new InvalidArgumentException('Evidence path is outside the approved local files.');
        }

        return $resolved;
    }
}
