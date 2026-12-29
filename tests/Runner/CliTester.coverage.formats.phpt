<?php declare(strict_types=1);

/**
 * @phpExtension dom, simplexml, tokenizer
 * @timeout 60
 */

use Tester\{Assert, Environment, Helpers};
use Tester\Runner\PhpInterpreter;

require __DIR__ . '/../bootstrap.php';

if (PHP_SAPI !== 'cli') {
	Environment::skip('Requires CLI.');
} elseif (!(new PhpInterpreter(PHP_BINARY))->getCodeCoverageEngines()) {
	Environment::skip('Requires Xdebug or PCOV.');
}


@mkdir(__DIR__ . '/output'); // @ - directory may already exist
mkdir($dir = __DIR__ . '/output/formats-' . getmypid());
$dir = realpath($dir);
file_put_contents($source = $dir . DIRECTORY_SEPARATOR . 'calculator.php', <<<'XX'
	<?php
	class Calculator
	{
		public function add(int $a, int $b): int
		{
			return $a + $b;
		}


		public function subtract(int $a, int $b): int
		{
			return $a - $b;
		}
	}
	XX);
file_put_contents($test = $dir . DIRECTORY_SEPARATOR . 'calculator.phpt', '<?php
	require ' . var_export(realpath(__DIR__ . '/../../src/bootstrap.php'), true) . ';
	require __DIR__ . "/calculator.php";
	Tester\Assert::same(3, (new Calculator)->add(1, 2));
');


$run = function (string $name) use ($dir, $source, $test): string {
	$args = [
		PHP_BINARY, __DIR__ . '/../../src/tester.php', '-C', '-p', PHP_BINARY, '-o', 'none', '--temp', $dir,
		'--coverage', $file = $dir . DIRECTORY_SEPARATOR . $name, '--coverage-src', $source, $test,
	];
	exec(implode(' ', array_map(Helpers::escapeArg(...), $args)), $output, $code);
	Assert::same(0, $code, implode("\n", $output));
	$report = file_get_contents($file);
	unlink($file);
	return $report;
};


test('Cobertura', function () use ($run) {
	$xml = simplexml_load_string($run('cobertura.xml'));
	$hits = array_map(fn($line) => (int) $line['hits'] > 0, $xml->xpath('//method/lines/line'));
	Assert::same([true, false], $hits);
	Assert::same('calculator.php', (string) $xml->xpath('//class')[0]['filename']);
});


test('Clover', function () use ($run, $source) {
	$file = simplexml_load_string($run('coverage.xml'))->project->file;
	Assert::same($source, (string) $file['name']);
	Assert::same(['2', '1'], [(string) $file->metrics['methods'], (string) $file->metrics['coveredmethods']]);
});


test('HTML', function () use ($run) {
	Assert::contains('calculator.php', $run('coverage.html'));
});


Helpers::purge($dir);
rmdir($dir);
