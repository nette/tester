<?php declare(strict_types=1);

use Tester\Assert;

require __DIR__ . '/../bootstrap.php';

$interpreter = createInterpreter();

Assert::true($interpreter->hasExtension('DaTe'));
Assert::false($interpreter->hasExtension('foo-bar'));

Assert::contains(PHP_BINARY, $interpreter->getCommandLine());
Assert::type('list', $interpreter->getCommand());
Assert::same(PHP_BINARY, $interpreter->getCommand()[0]);
Assert::same([...$interpreter->getCommand(), '-v'], $interpreter->withArguments(['-v'])->getCommand());
Assert::same(PHP_VERSION, $interpreter->getVersion());
Assert::same(str_contains(PHP_SAPI, 'cgi'), $interpreter->isCgi());

$count = 0;
$engines = $interpreter->getCodeCoverageEngines();
if (defined('PHPDBG_VERSION')) {
	Assert::contains([Tester\CodeCoverage\Collector::EnginePhpdbg, PHPDBG_VERSION], $engines);
	$count++;
}

if (extension_loaded('xdebug')) {
	Assert::contains([Tester\CodeCoverage\Collector::EngineXdebug, phpversion('xdebug')], $engines);
	$count++;
}

// PCOV may be disabled only in this process, so ask the interpreter itself
$isPcovEnabled = $interpreter->isCgi()
	? extension_loaded('pcov') && ini_get('pcov.enabled')
	: shell_exec($interpreter->withArguments(['-r', "echo (int) ini_get('pcov.enabled');"])->getCommandLine()) === '1';
if ($isPcovEnabled) {
	Assert::contains([Tester\CodeCoverage\Collector::EnginePcov, phpversion('pcov')], $engines);
	$count++;
}

Assert::count($count, $engines);


// startup errors larger than the buffer of a pipe
$args = ['-n', '-d', 'log_errors=1'];
for ($i = 0; $i < 50; $i++) {
	array_push($args, '-d', 'extension=' . str_repeat('x', 400) . $i);
}

$error = (new Tester\Runner\PhpInterpreter(PHP_BINARY, $args))->getStartupError();
Assert::true(strlen($error) > 65_536, 'size ' . strlen($error));
Assert::contains(str_repeat('x', 400) . '49', $error);


// createInterpreter() uses same php.ini as parent
if (!$interpreter->isCgi()) {
	$output = shell_exec($interpreter->withArguments(['-r', 'echo php_ini_loaded_file();'])->getCommandLine());
	Assert::same(php_ini_loaded_file(), $output);
}


// the runner may run tests with a different xdebug.mode, so ask the interpreter itself
if (!$interpreter->isCgi()) {
	$output = shell_exec(
		$interpreter->withArguments(['-r', "echo (int) (function_exists('xdebug_info') && xdebug_info('mode'));"])->getCommandLine(),
	);
	Assert::same($output === '1', $interpreter->isXdebugActive());
}
