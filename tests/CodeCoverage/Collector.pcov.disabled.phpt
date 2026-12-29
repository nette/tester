<?php declare(strict_types=1);

use Tester\Assert;
use Tester\CodeCoverage\Collector;
use Tester\Runner\PhpInterpreter;

require __DIR__ . '/../bootstrap.php';


$interpreter = createInterpreter();
if (!$interpreter->hasExtension('pcov')) {
	Tester\Environment::skip('Requires PCOV.');
}

$args = array_slice($interpreter->getCommand(), 1);
$getEngines = fn(string $enabled): array => array_column(
	(new PhpInterpreter(PHP_BINARY, [...$args, '-d', "pcov.enabled=$enabled"]))->getCodeCoverageEngines(),
	0,
);
Assert::contains(Collector::EnginePcov, $getEngines('1'));
Assert::notContains(Collector::EnginePcov, $getEngines('0'));
