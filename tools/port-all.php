<?php
// tools/port-all.php: runs tools/port.php's converter over a whole source tree and tallies failures.
// Usage: php tools/port-all.php <src-root> <out-root>
declare(strict_types=1);

require __DIR__ . '/port.php';

[, $srcRoot, $outRoot] = $argv + [null, null, null];
$ok = 0;
$fails = [];
$detail = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot, FilesystemIterator::SKIP_DOTS));
$files = [];
foreach ($it as $file) {
    if ($file->getExtension() === 'php' && !str_ends_with($file->getFilename(), '.blade.php') && !str_contains($file->getPathname(), '/resources/')) {
        $files[] = $file->getPathname();
    }
}
sort($files);
foreach ($files as $path) {
    $rel = substr($path, strlen(rtrim($srcRoot, '/')) + 1);
    $dest = rtrim($outRoot, '/') . '/' . preg_replace('/\.php$/', '.vibe', $rel);
    @mkdir(dirname($dest), 0777, true);
    try {
        file_put_contents($dest, (new Port((string) file_get_contents($path)))->run());
        $ok++;
    } catch (Throwable $e) {
        $msg = preg_replace('/ at token \d+.*/', '', $e->getMessage());
        $fails[$msg][] = $rel;
        $detail[] = $rel . ' :: ' . $e->getMessage();
    }
}
echo "ok: $ok\n";
$total = 0;
foreach ($fails as $m => $list) {
    $total += count($list);
}
echo "failed: $total\n";
uasort($fails, fn($a, $b) => count($b) <=> count($a));
foreach (array_slice($fails, 0, 25, true) as $m => $list) {
    echo str_pad((string) count($list), 5, ' ', STR_PAD_LEFT) . "  $m  e.g. {$list[0]}\n";
}
file_put_contents(dirname(__DIR__) . '/reports/port-failures.txt', implode("\n", $detail) . "\n");
