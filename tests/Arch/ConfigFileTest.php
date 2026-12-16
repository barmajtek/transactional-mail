<?php

declare(strict_types=1);

it('keeps env() calls inside the published config file only', function (): void {
    $root = dirname(__DIR__, 2);
    $offenders = [];

    foreach (['src', 'database'] as $directory) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            if (preg_match('/(?<![\w>:$])env\s*\(/', (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('declares strict types in the config and migration files', function (): void {
    $root = dirname(__DIR__, 2);
    $files = array_merge(
        glob($root.'/config/*.php') ?: [],
        glob($root.'/database/*/*.php') ?: [],
        glob($root.'/database/*.php') ?: [],
    );

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        expect((string) file_get_contents($file))->toContain('declare(strict_types=1);');
    }
});
