<?php declare(strict_types=1);

/**
 * @timeout 60
 */

use Tester\{Assert, FileMock};
use Tester\CodeCoverage\Collector;
use Tester\Runner\{CliTester, PhpInterpreter, Runner};

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Runner/CommandLine.php';
require __DIR__ . '/../../src/Runner/exceptions.php';
require __DIR__ . '/../../src/Runner/Runner.php';
require __DIR__ . '/../../src/Runner/TestHandler.php';
require __DIR__ . '/../../src/Runner/CliTester.php';
require __DIR__ . '/../../src/CodeCoverage/PhpParser.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/AbstractGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/CloverXMLGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/CoberturaXMLGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/HtmlGenerator.php';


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
	file_put_contents($invalid = __DIR__ . '/output/coverage-invalid-' . getmypid() . '.php', '<?php class {');

	[$result, $output] = $finishCoverage(null, serialize([$source => [1 => 1]]), '0', $invalid);
	unlink($invalid);
	Assert::true($result);
	Assert::match(
		"Generating code coverage report... 0% covered\nWarning: Classes and functions of file '%a%coverage-invalid-%d%.php' are not in the report: %a%\n",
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


test('corrupted coverage file is an error', function () use ($finishCoverage) {
	[$result, $output] = $finishCoverage(null, 'a:1:{corrupted');
	Assert::false($result);
	Assert::match("Generating code coverage report... failed. Content of file '%a%' is invalid.\n", $output);
	Assert::same([false, ''], $finishCoverage('junit', 'a:1:{corrupted'));
});


test('raw data are left untouched', function () {
	foreach (['a:0:{}' => true, '' => true, 'a:1:{corrupted' => false] as $data => $expected) {
		Assert::with(new CliTester, function () use ($data, $expected): void {
			ob_start();
			Assert::same($expected, $this->finishCodeCoverage($file = FileMock::create($data, 'dat')));
			$output = Tester\Ansi::stripAnsi(ob_get_clean());
			Assert::same($expected ? '' : "Error: Content of coverage file '$file' is invalid.\n", $output);
			Assert::same($data, file_get_contents($file));
		});
	}
});


test('XDEBUG_MODE has precedence over xdebug.mode', function () {
	$interpreter = new class extends PhpInterpreter {
		public function __construct()
		{
		}


		public function getCodeCoverageEngines(): array
		{
			return [[Collector::EngineXdebug, '3.5.0']];
		}


		public function withPhpIniOption(string $name, ?string $value = null): static
		{
			return $this;
		}
	};

	@mkdir(__DIR__ . '/output'); // @ - directory may already exist
	$file = __DIR__ . '/output/coverage-' . getmypid() . '.dat';
	$original = getenv('XDEBUG_MODE');
	foreach (['' => null, 'off' => 'off,coverage', 'debug' => 'debug,coverage'] as $mode => $expected) {
		putenv("XDEBUG_MODE=$mode");
		$runner = new Runner($interpreter);
		Assert::with(new CliTester, function () use ($interpreter, $runner, $file): void {
			$this->interpreter = $interpreter;
			$this->options = ['--coverage' => $file, '--coverage-src' => []];
			ob_start();
			$this->prepareCodeCoverage($runner);
			ob_end_clean();
		});
		Assert::same($expected, $runner->getEnvironmentVariables()['XDEBUG_MODE'] ?? null);
	}

	// variable set in setup script has precedence
	putenv('XDEBUG_MODE=off');
	$runner = new Runner($interpreter);
	$runner->setEnvironmentVariable('XDEBUG_MODE', 'debug');
	Assert::with(new CliTester, function () use ($interpreter, $runner, $file): void {
		$this->interpreter = $interpreter;
		$this->options = ['--coverage' => $file, '--coverage-src' => []];
		ob_start();
		$this->prepareCodeCoverage($runner);
		ob_end_clean();
	});
	Assert::same('debug,coverage', $runner->getEnvironmentVariables()['XDEBUG_MODE']);

	unlink($file);
	putenv($original === false ? 'XDEBUG_MODE' : "XDEBUG_MODE=$original");
});


test('report is generated after each run in watch mode', function () use ($source) {
	@mkdir(__DIR__ . '/output'); // @ - directory may already exist
	@mkdir($dir = __DIR__ . '/output/watch-' . getmypid()); // @ - directory may already exist
	file_put_contents($watched = $dir . '/watched.php', '');
	$file = FileMock::create('obsolete', 'xml');

	$runner = new class ($file, $watched, serialize([$source => [1 => 1]])) extends Runner {
		/** @var list<string> */
		public array $contents = [];


		public function __construct(
			private string $file,
			private string $watched,
			private string $data,
		) {
		}


		public function run(): bool
		{
			$this->contents[] = file_get_contents($this->file); // assertion here would be caught by watch()
			if (count($this->contents) > 1) {
				throw new Tester\Runner\InterruptException;
			}

			file_put_contents($this->file, $this->data);
			touch($this->watched, time() + 10); // triggers the next run
			return true;
		}
	};

	ob_start();
	Assert::exception(
		fn() => Assert::with(new CliTester, function () use ($runner, $file, $source, $dir): void {
			$this->options = ['--watch' => [$dir], '--coverage-src' => [$source], '--coverage-precision' => '0'];
			$this->watch($runner, $file);
		}),
		Tester\Runner\InterruptException::class,
	);
	Assert::contains('100% covered', ob_get_clean());
	Assert::same(['', ''], $runner->contents); // previous report is removed
	unlink($watched);
	rmdir($dir);
});


test('watch mode continues after an error', function () {
	@mkdir(__DIR__ . '/output'); // @ - directory may already exist
	mkdir($dir = __DIR__ . '/output/watch-error-' . getmypid());
	file_put_contents($watched = $dir . '/watched.php', '');

	$runner = new class ($watched) extends Runner {
		public int $count = 0;


		public function __construct(
			private string $watched,
		) {
		}


		public function run(): bool
		{
			if (++$this->count > 1) {
				throw new Tester\Runner\InterruptException;
			}

			touch($this->watched, time() + 10); // triggers the next run
			throw new RuntimeException('Something failed.');
		}
	};

	ob_start();
	Assert::exception(
		fn() => Assert::with(new CliTester, function () use ($runner, $dir): void {
			$this->debugMode = false;
			$this->options = ['--watch' => [$dir]];
			$this->watch($runner, null);
		}),
		Tester\Runner\InterruptException::class,
	);
	Assert::contains("Error: Something failed.\n", Tester\Ansi::stripAnsi(ob_get_clean()));
	Assert::same(2, $runner->count);
	unlink($watched);
	rmdir($dir);
});


test('format of report is chosen by file name', function () use ($source) {
	@mkdir($dir = __DIR__ . '/output/cobertura'); // @ - directory may already exist
	foreach ([
		'coverage.html' => '<!DOCTYPE html>',
		'coverage.xml' => '<project ',
		'cobertura.xml' => '<packages>',
		'Cobertura-coverage.xml' => '<packages>',
		'unit.cobertura.xml' => '<packages>',
		'cobertura.html' => '<!DOCTYPE html>',
	] as $name => $expected) {
		file_put_contents($file = $dir . '/' . $name, serialize([$source => [1 => 1]]));
		Assert::with(new CliTester, function () use ($file, $source): void {
			$this->options = ['--coverage-src' => [$source], '--coverage-precision' => '0'];
			ob_start();
			Assert::true($this->finishCodeCoverage($file));
			Assert::contains('100% covered', ob_get_clean());
		});
		Assert::contains($expected, file_get_contents($file), $name);
	}
	file_put_contents($file = __DIR__ . '/output/cobertura/clover.xml', serialize([$source => [1 => 1]])); // directory name is ignored
	Assert::with(new CliTester, function () use ($file, $source): void {
		$this->options = ['--coverage-src' => [$source], '--coverage-precision' => '0'];
		ob_start();
		$this->finishCodeCoverage($file);
		ob_end_clean();
	});
	Assert::contains('<project ', file_get_contents($file));
});
