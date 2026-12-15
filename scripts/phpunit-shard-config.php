<?php

declare(strict_types=1);

if ($argc !== 4 || ! ctype_digit($argv[2]) || ! ctype_digit($argv[3]) || ($shard = (int) $argv[2]) < 1 || $shard > ($total = (int) $argv[3])) {
    fwrite(STDERR, "Usage: php phpunit-shard-config.php <output-in-src> <shard> <total>\n");
    exit(1);
}

$root = dirname(__DIR__).'/src';
if (realpath(dirname($argv[1])) !== realpath($root) || file_exists($argv[1])) {
    throw new RuntimeException('Use a new output file alongside src/phpunit.xml.');
}

$config = new DOMDocument;
if (! $config->load($root.'/phpunit.xml', LIBXML_NONET)) {
    throw new RuntimeException('Cannot load PHPUnit configuration.');
}

$directories = (new DOMXPath($config))->query('/phpunit/testsuites/testsuite/directory');
if ($directories->length === 0) {
    throw new RuntimeException('No PHPUnit test directories found.');
}

$index = 0;
$selected = 0;
foreach (iterator_to_array($directories) as $directory) {
    $relativeRoot = trim($directory->textContent);
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$relativeRoot, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && (str_ends_with($file->getFilename(), 'Test.php') || str_ends_with($file->getFilename(), '.phpt'))) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($files, SORT_STRING);

    $suite = $directory->parentNode;
    foreach ($files as $path) {
        if ($index++ % $total === $shard - 1) {
            $member = $config->createElement('file');
            $member->appendChild($config->createTextNode($path));
            $suite->insertBefore($member, $directory);
            $selected++;
        }
    }
    $suite->removeChild($directory);
}

if ($selected === 0 || $config->save($argv[1]) === false) {
    throw new RuntimeException('Could not write a nonempty PHPUnit shard.');
}
printf("PHPUnit shard %d/%d: %d of %d test files\n", $shard, $total, $selected, $index);
