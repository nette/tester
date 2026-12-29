<?php declare(strict_types=1);

use Tester\{Assert, FileMock};
use Tester\Runner\CliTester;

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Runner/CommandLine.php';
require __DIR__ . '/../../src/Runner/CliTester.php';
require __DIR__ . '/../../src/CodeCoverage/PhpParser.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/AbstractGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/CloverXMLGenerator.php';


$source = realpath(__DIR__ . '/../../src/Runner/Test.php');

$finishCoverage = fn(?string $stdoutFormat, string $data, string $precision = '0', ?string $src = null): array => Assert::with(
	new CliTester,
	function () use ($stdoutFormat, $data, $precision, $src, $source): array {
		$this->stdoutFormat = $stdoutFormat;
		$this->options = ['--coverage-src' => [$src ?? $source], '--coverage-precision' => $precision];
		ob_start();
		$result = $this->finishCodeCoverage(FileMock::create($data, 'xml'));
		return [$result, ob_get_clean()];
	},
);


test('console output', function () use ($finishCoverage, $source) {
	[$result, $output] = $finishCoverage(null, serialize([$source => [1 => 1, 2 => -1]]));
	Assert::true($result);
	Assert::match('Generating code coverage report... %d%%% covered', $output);
});


test('precision of percentage', function () use ($finishCoverage, $source) {
	$data = serialize([$source => [1 => 1, 2 => 1, 3 => -1]]);
	Assert::same("Generating code coverage report... 67% covered\n", $finishCoverage(null, $data)[1]);
	Assert::same("Generating code coverage report... 66.67% covered\n", $finishCoverage(null, $data, '2')[1]);

	$data = serialize([$source => [1 => 1]]);
	Assert::same("Generating code coverage report... 100% covered\n", $finishCoverage(null, $data)[1]);
	Assert::same("Generating code coverage report... 100.00% covered\n", $finishCoverage(null, $data, '2')[1]);
});


test('option --coverage-precision', function () {
	$parse = function (string ...$args): mixed {
		$_SERVER['argv'] = ['tester', ...$args];
		return Assert::with(new CliTester, function () {
			ob_start();
			try {
				$this->loadOptions();
			} finally {
				ob_end_clean();
			}
			return $this->options['--coverage-precision'];
		});
	};

	Assert::same('0', $parse());
	Assert::same('2', $parse('--coverage-precision', '2'));
	Assert::same('2', $parse('--coverage-precision=2'));
	foreach ([
		['--coverage-precision'],
		['--coverage-precision', 'x'],
		['--coverage-precision', '10'],
		['--coverage-precision=-1'],
		['--coverage-precision='],
	] as $args) {
		Assert::exception(fn() => $parse(...$args), Exception::class, 'Value of option --coverage-precision must be a number from 0 to 9.');
	}
});


test('file which cannot be parsed is reported', function () use ($finishCoverage, $source) {
	@mkdir(__DIR__ . '/output'); // @ - directory may already exist
	file_put_contents($invalid = __DIR__ . '/output/coverage-invalid.php', '<?php class {');

	[$result, $output] = $finishCoverage(null, serialize([$source => [1 => 1]]), '0', $invalid);
	unlink($invalid);
	Assert::true($result);
	Assert::match(
		"Generating code coverage report... 0% covered\nWarning: Classes and functions of file '%a%coverage-invalid.php' are not in the report: %a%\n",
		Tester\Ansi::stripAnsi($output),
	);
});


test('machine-readable stdout contains nothing else', function () use ($finishCoverage, $source) {
	foreach (['junit', 'tap', 'none'] as $format) {
		Assert::same([true, ''], $finishCoverage($format, serialize([$source => [1 => 1]])), $format);
	}
});


test('empty coverage file is an error', function () use ($finishCoverage) {
	Assert::same(
		[false, "Generating code coverage report... failed. Coverage file is empty. Do you call Tester\\Environment::setup() in tests?\n"],
		$finishCoverage(null, ''),
	);
	Assert::same([false, ''], $finishCoverage('junit', ''));
});
