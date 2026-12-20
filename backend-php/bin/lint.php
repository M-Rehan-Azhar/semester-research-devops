<?php

declare(strict_types=1);

/**
 * Syntax check every PHP file (php -l) in src/, public/, tests/ and bin/.
 * Exits non-zero on the first broken file set; used by `composer lint` and CI.
 */
$root = dirname(__DIR__);
$failed = 0;
$count = 0;
foreach (['src', 'public', 'tests', 'bin'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $count++;
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            $failed++;
            fwrite(STDERR, implode(PHP_EOL, $out) . PHP_EOL);
        }
    }
}
echo "php -l: $count files checked, $failed with errors" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
