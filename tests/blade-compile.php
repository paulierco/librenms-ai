<?php

declare(strict_types=1);

$viewsDir = realpath(__DIR__.'/../resources/views');
if ($viewsDir === false) {
    fwrite(STDERR, "Views directory not found\n");
    exit(1);
}

$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewsDir));
$files = [];
foreach ($rii as $f) {
    if ($f->isFile() && str_ends_with($f->getFilename(), '.blade.php')) {
        $files[] = $f->getPathname();
    }
}
sort($files);

foreach ($files as $file) {
    $src = (string) file_get_contents($file);
    $rel = str_replace(dirname($viewsDir, 2).'/', '', $file);
    if (preg_match('/@php\s*\([^)]*\([^)]*\)/', $src)) {
        fwrite(STDERR, "FAIL nested parentheses in inline @php(...) in {$rel}\n");
        exit(1);
    }
    echo "PASS no nested parens in inline @php(...) in {$rel}\n";
}

$lnmsAutoload = '/opt/librenms/vendor/autoload.php';
$lnmsBootstrap = '/opt/librenms/bootstrap/app.php';
if (is_file($lnmsAutoload) && is_file($lnmsBootstrap)) {
    require_once $lnmsAutoload;
    $app = require $lnmsBootstrap;
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
    $compiler = $app->make('blade.compiler');

    foreach ($files as $file) {
        $rel = str_replace(dirname($viewsDir, 2).'/', '', $file);
        $compiled = $compiler->compileString((string) file_get_contents($file));
        $tmp = tempnam(sys_get_temp_dir(), 'ai-blade-');
        file_put_contents($tmp, $compiled);
        $out = [];
        $rc = 0;
        exec('php -l '.escapeshellarg($tmp).' 2>&1', $out, $rc);
        @unlink($tmp);
        if ($rc !== 0) {
            fwrite(STDERR, "FAIL Blade compile error in {$rel}:\n".implode("\n", $out)."\n");
            exit(1);
        }
        echo "PASS Blade compiles cleanly: {$rel}\n";
    }
}

echo "All Blade checks passed.\n";
