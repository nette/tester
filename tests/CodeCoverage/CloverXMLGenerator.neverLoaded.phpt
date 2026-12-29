<?php declare(strict_types=1);

/**
 * Lines of a file which was never loaded are estimated from its source code.
 */

use Tester\{Assert, CodeCoverage};

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/CodeCoverage/PhpParser.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/AbstractGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/CloverXMLGenerator.php';


$source = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures.clover.neverLoaded' . DIRECTORY_SEPARATOR . 'file.php';

// Lines expected to be reported are marked by comment # -1
$expected = array_keys(preg_grep('~# -1~', explode("\n", "\n" . file_get_contents($source))));

$generator = new CodeCoverage\Generators\CloverXMLGenerator(Tester\FileMock::create(serialize([])), [$source]);
$generator->render($output = Tester\FileMock::create('', 'xml'));

$xml = simplexml_load_file($output);
$lines = [];
foreach ($xml->project->file->line as $line) {
	Assert::same('stmt', (string) $line['type']);
	Assert::same('0', (string) $line['count']);
	$lines[] = (int) $line['num'];
}

Assert::same($expected, $lines);
Assert::same(0.0, (float) $generator->getCoveredPercent());

// metrics correspond to the lines
$metrics = $xml->project->file->metrics;
Assert::same(count($expected), (int) $metrics['statements']);
Assert::same(0, (int) $metrics['coveredstatements']);
Assert::same(0, (int) $metrics['coveredmethods']);
Assert::same(0, (int) $xml->project->metrics['coveredelements']);
