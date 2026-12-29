<?php declare(strict_types=1);

/**
 * @phpIni pcov.directory=/
 */

use Tester\{Assert, FileMock};
use Tester\CodeCoverage\Collector;

require __DIR__ . '/../bootstrap.php';


if (!extension_loaded('pcov') || !ini_get('pcov.enabled')) {
	Tester\Environment::skip('Requires PCOV.');
} elseif (ini_get('pcov.directory') !== '/') {
	Tester\Environment::skip('Requires pcov.directory=/.');
} elseif (Collector::isStarted()) {
	Tester\Environment::skip('Requires running without --coverage.');
}

$outputFile = FileMock::create();
Collector::start($outputFile, Collector::EnginePcov);
require $source = realpath(__DIR__ . '/fixtures.clover/Logger.php');
$line = (new ReflectionMethod(CloverXMLGeneratorTest\Logger::class, 'purge'))->getStartLine() + 2;

Collector::save();
Assert::true(unserialize(file_get_contents($outputFile))[$source][$line] < 0);

// coverage is collected also after save()
(fn() => $this->purge())->call(new CloverXMLGeneratorTest\Logger(''));
Collector::save();
Assert::same(1, unserialize(file_get_contents($outputFile))[$source][$line]);

// corrupted file is left for the generator, which reports it
file_put_contents($outputFile, 'a:1:{corrupted');
Collector::save();
Assert::same('a:1:{corrupted', file_get_contents($outputFile));

// collecting is stopped after the last save(), otherwise PHP may crash when it closes streams of userland wrappers
register_shutdown_function(function () use ($source, $line): void {
	register_shutdown_function(function () use ($source, $line): void {
		pcov\clear();
		(fn() => $this->purge())->call(new CloverXMLGeneratorTest\Logger(''));
		pcov\stop();
		Assert::false((pcov\collect(pcov\inclusive, [$source])[$source][$line] ?? 0) > 0);
	});
});
