<?php

declare(strict_types=1);

// The reusable PHPForge QA job has no custom setup step. Root-project
// Composer updates provide a CI-only setup boundary; consumers do not run it.
if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('GITHUB_JOB') !== 'run'
    || getenv('IC_SQLITE_MEMORY_DSN') === false) {
    return;
}

passthru('bash ' . escapeshellarg(__DIR__ . '/provision-sqlite.sh'), $status);
if ($status !== 0) {
    throw new RuntimeException('SQLite CI provisioning failed with status ' . $status);
}
