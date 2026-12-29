<?php declare(strict_types=1);

use Tester\{Assert, Environment, FileMock};
use Tester\CodeCoverage\Collector;

require __DIR__ . '/../bootstrap.php';


if (defined('PHPDBG_VERSION')) {
	Environment::skip('Requires running without PHPDBG.');
} elseif (Collector::isStarted()) {
	Environment::skip('Requires running without --coverage.');
}

// engine PHPDBG is simulated, so no extension is needed
define('PHPDBG_VERSION', '0');
$executed = [];

eval(<<<'XX'
	function phpdbg_start_oplog(): void
	{
	}

	function phpdbg_end_oplog(): array
	{
		return $GLOBALS['executed'];
	}

	function phpdbg_get_executable(): array
	{
		return ['a.php' => [1 => 0, 2 => 0]];
	}
	XX);

$outputFile = FileMock::create();
Collector::start($outputFile, Collector::EnginePhpdbg);


test('data are merged', function () use ($outputFile, &$executed) {
	Collector::save();
	Assert::same(['a.php' => [1 => -1, 2 => -1]], unserialize(file_get_contents($outputFile)));

	$executed = ['a.php' => [2 => 1]];
	Collector::save();
	Assert::same(['a.php' => [1 => -1, 2 => 1]], unserialize(file_get_contents($outputFile)));

	$executed = ['a.php' => [1 => 1]];
	Collector::save();
	Assert::same(['a.php' => [1 => 1, 2 => 1]], unserialize(file_get_contents($outputFile)));
});


test('nothing is left after shorter data', function () use ($outputFile, &$executed) {
	$executed = ['a.php' => [1 => 1, 2 => 1]];
	file_put_contents($outputFile, serialize([]) . str_repeat(' ', 1000));
	Collector::save();
	Assert::same(serialize(['a.php' => [1 => 1, 2 => 1]]), file_get_contents($outputFile));
});


test('corrupted file is left for the generator, which reports it', function () use ($outputFile) {
	foreach (['a:1:{corrupted', 'i:1;'] as $content) {
		file_put_contents($outputFile, $content);
		Collector::save();
		Assert::same($content, file_get_contents($outputFile));
	}
});
