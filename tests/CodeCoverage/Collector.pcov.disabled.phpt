<?php declare(strict_types=1);

use Tester\Assert;
use Tester\CodeCoverage\Collector;
use Tester\Runner\PhpInterpreter;

require __DIR__ . '/../bootstrap.php';


$args = array_slice(createInterpreter()->getCommand(), 1);
if (php_ini_scanned_files()) { // PCOV is usually enabled in one of them
	$args = array_values(array_diff($args, ['-n']));
}

$interpreter = new PhpInterpreter(PHP_BINARY, $args);
if (!$interpreter->hasExtension('pcov')) {
	Tester\Environment::skip('Requires PCOV.');
}

$getEngines = fn(string $enabled): array => array_column(
	(new PhpInterpreter(PHP_BINARY, [...$args, '-d', "pcov.enabled=$enabled"]))->getCodeCoverageEngines(),
	0,
);
Assert::contains(Collector::EnginePcov, $getEngines('1'));
Assert::notContains(Collector::EnginePcov, $getEngines('0'));
