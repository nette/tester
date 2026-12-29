<?php declare(strict_types=1);

use Tester\{Assert, Environment, Helpers};

require __DIR__ . '/../bootstrap.php';

if (PHP_SAPI !== 'cli') {
	Environment::skip('Requires CLI.');
}


@mkdir(__DIR__ . '/output'); // @ - directory may already exist
mkdir($dir = __DIR__ . '/output/coverage-run-' . getmypid());
$dir = realpath($dir) . DIRECTORY_SEPARATOR;
register_shutdown_function(function () use ($dir): void {
	Helpers::purge($dir);
	rmdir($dir);
});

mkdir($dir . 'src');
file_put_contents($source = $dir . 'src' . DIRECTORY_SEPARATOR . 'source.php', "<?php\necho 1;\necho 2;\necho 3;\n");
file_put_contents(
	$dir . 'test.phptx',
	'<?php require ' . var_export(__DIR__ . '/../../src/bootstrap.php', true) . '; Tester\Assert::true(true);',
);

// engine PHPDBG is simulated, so no extension is needed
file_put_contents($dir . 'engine.php', '<?php
	define("PHPDBG_VERSION", "0");
	function phpdbg_start_oplog() {}
	function phpdbg_end_oplog() { return ' . var_export([$source => [2 => 1, 3 => 1]], true) . '; }
	function phpdbg_get_executable() { return ' . var_export([$source => [2 => 0, 3 => 0, 4 => 0]], true) . '; }
');


$run = function (string ...$args) use ($dir): array {
	$proc = proc_open(
		[
			PHP_BINARY, __DIR__ . '/../../src/tester.php', $dir . 'test.phptx',
			'-p', PHP_BINARY, '-d', 'pcov.enabled=0', '-d', "auto_prepend_file={$dir}engine.php",
			'--colors', '0', '--coverage-src', $dir . 'src', ...$args,
		],
		[1 => ['file', $dir . 'stdout', 'w'], 2 => ['file', $dir . 'stderr', 'w']],
		$pipes,
	);
	$code = proc_close($proc);
	return [$code, file_get_contents($dir . 'stdout'), file_get_contents($dir . 'stderr')];
};


test('precision is used in both console and HTML report', function () use ($run, $dir) {
	[$code, $stdout] = $run('--coverage', $dir . 'coverage.html', '--coverage-precision', '2');
	Assert::same(0, $code);
	Assert::contains('Code coverage by PHPDBG: ', $stdout);
	Assert::contains('Generating code coverage report... 66.67% covered', $stdout);
	Assert::contains('Code coverage 66.67&nbsp;%', file_get_contents($dir . 'coverage.html'));
});


test('warnings of the generator do not break machine-readable stdout', function () use ($run, $dir) {
	file_put_contents($dir . 'src/invalid.php', '<?php class {');
	[$code, $stdout, $stderr] = $run('--coverage', $dir . 'coverage.xml', '-o', 'tap');
	unlink($dir . 'src/invalid.php');
	Assert::same(0, $code);
	Assert::match("TAP version 13\nok %a%test.phptx\n1..1", $stdout);
	Assert::contains(
		"Warning: Classes and functions of file '{$dir}src" . DIRECTORY_SEPARATOR . "invalid.php' are not in the report",
		$stderr,
	);
	Assert::count(2, simplexml_load_file($dir . 'coverage.xml')->project->file);
});
