<?php declare(strict_types=1);

/**
 * @timeout 60
 */

use Tester\{Assert, Environment, Helpers};

require __DIR__ . '/../bootstrap.php';

if (PHP_SAPI !== 'cli') {
	Environment::skip('Requires CLI.');
}


@mkdir(__DIR__ . '/output'); // @ - directory may already exist
mkdir($dir = __DIR__ . '/output/coverage-raw-' . getmypid());
$dir = realpath($dir) . DIRECTORY_SEPARATOR;
register_shutdown_function(function () use ($dir): void {
	Helpers::purge($dir);
	rmdir($dir);
});

mkdir($dir . 'src');
file_put_contents($source = $dir . 'src' . DIRECTORY_SEPARATOR . 'source.php', "<?php\necho 1;\necho 2;\n");
$bootstrap = '<?php require ' . var_export(__DIR__ . '/../../src/bootstrap.php', true) . '; Tester\Assert::true(true);';
file_put_contents($dir . 'valid.phptx', $bootstrap);
file_put_contents($dir . 'corrupting.phptx', $bootstrap . 'file_put_contents(getenv("NETTE_TESTER_COVERAGE"), "a:1:{corrupted");');

// engine PHPDBG is simulated, so no extension is needed
file_put_contents($dir . 'engine.php', '<?php
	define("PHPDBG_VERSION", "0");
	function phpdbg_start_oplog() {}
	function phpdbg_end_oplog() { return ' . var_export([$source => [2 => 1]], true) . '; }
	function phpdbg_get_executable() { return ' . var_export([$source => [2 => 0, 3 => 0]], true) . '; }
');


$start = fn(string $test, string ...$args) => proc_open(
	[
		PHP_BINARY, __DIR__ . '/../../src/tester.php', $dir . $test,
		'-p', PHP_BINARY, '-d', 'pcov.enabled=0', '-d', "auto_prepend_file={$dir}engine.php",
		'--colors', '0', '--coverage-src', $dir . 'src', ...$args,
	],
	[1 => ['file', $dir . 'stdout', 'w'], 2 => ['file', $dir . 'stderr', 'w']],
	$pipes,
);


test('valid raw data', function () use ($start, $dir, $source) {
	Assert::same(0, proc_close($start('valid.phptx', '--coverage', $dir . 'coverage.dat')));
	Assert::same([$source => [2 => 1, 3 => -1]], unserialize(file_get_contents($dir . 'coverage.dat')));
	Assert::notContains('Generating', file_get_contents($dir . 'stdout'));
});


test('corrupted raw data are an error even if the tests passed', function () use ($start, $dir) {
	$message = "Error: Content of coverage file '{$dir}coverage.dat' is invalid.\n";
	Assert::same(1, proc_close($start('corrupting.phptx', '--coverage', $dir . 'coverage.dat')));
	Assert::match("%A%OK (1 test, %a%\n$message%A?%", Tester\Ansi::stripAnsi(file_get_contents($dir . 'stdout')));

	Assert::same(1, proc_close($start('corrupting.phptx', '--coverage', $dir . 'coverage.dat', '-o', 'tap')));
	Assert::match("TAP version 13\nok %a%corrupting.phptx\n1..1", file_get_contents($dir . 'stdout'));
	Assert::contains($message, file_get_contents($dir . 'stderr'));
});


test('watch mode', function () use ($start, $dir) {
	$watch = function (string ...$args) use ($start, $dir): string {
		$proc = $start('valid.phptx', '--watch', $dir . 'src', ...$args);
		$limit = microtime(true) + 20;
		do {
			usleep(50_000);
			$stdout = file_get_contents($dir . 'stdout');
		} while (!str_contains($stdout, 'Watching') && proc_get_status($proc)['running'] && microtime(true) < $limit);

		proc_terminate($proc);
		proc_close($proc);
		return Tester\Ansi::stripAnsi($stdout);
	};

	Assert::match(
		"%A%OK (1 test, %a%\nGenerating code coverage report... 50% covered\n\nWatching %A%",
		$watch('--coverage', $dir . 'coverage.html'),
	);
	Assert::contains('Code coverage 50&nbsp;%', file_get_contents($dir . 'coverage.html'));

	// without --coverage
	Assert::match("%A%OK (1 test, %a%\n\nWatching %A%", $watch());
});
