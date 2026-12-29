<?php declare(strict_types=1);

/**
 * TEST: Output handlers.
 */

use Tester\{Ansi, Assert, FileMock};
use Tester\Runner\{Output, Runner};

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Runner/Test.php';
require __DIR__ . '/../../src/Runner/TestHandler.php';
require __DIR__ . '/../../src/Runner/Runner.php';
require __DIR__ . '/../../src/Runner/OutputHandler.php';
require __DIR__ . '/../../src/Runner/Output/ConsolePrinter.php';
require __DIR__ . '/../../src/Runner/Output/GitHubActionsPrinter.php';
require __DIR__ . '/../../src/Runner/Output/JUnitPrinter.php';
require __DIR__ . '/../../src/Runner/Output/Logger.php';
require __DIR__ . '/../../src/Runner/Output/TapPrinter.php';

$tempDir = Tester\Helpers::prepareTempDir(sys_get_temp_dir()) . '/oh-test-' . getmypid(); // tests may be run in parallel
Tester\Helpers::purge($tempDir);
register_shutdown_function(function () use ($tempDir): void {
	Tester\Helpers::purge($tempDir);
	rmdir($tempDir);
});

$runner = new Runner(createInterpreter());
$runner->setTempDirectory($tempDir);
$runner->setEnvironmentVariable(Tester\Environment::VariableRunner, '1');
$runner->setEnvironmentVariable(Tester\Environment::VariableColors, '0');
$runner->paths[] = __DIR__ . '/cases/*.phptx';
$runner->outputHandlers[] = new Output\ConsolePrinter($runner, false, $console = FileMock::create());
$runner->outputHandlers[] = new Output\ConsolePrinter($runner, true, $consoleWithSkipped = FileMock::create());
$runner->outputHandlers[] = new Output\ConsolePrinter(
	$runner,
	false,
	$consoleLines = FileMock::create(),
	mode: Output\ConsolePrinter::ModeLines,
);
$runner->outputHandlers[] = new Output\JUnitPrinter($jUnit = FileMock::create());
$runner->outputHandlers[] = new Output\Logger($runner, $logger = FileMock::create());
$runner->outputHandlers[] = new Output\TapPrinter($tap = FileMock::create());
$runner->outputHandlers[] = new Output\GitHubActionsPrinter($gitHub = FileMock::create());
$runner->run();

Assert::matchFile(__DIR__ . '/OutputHandlers.expect.console.txt', Ansi::stripAnsi(file_get_contents($console)));
Assert::matchFile(__DIR__ . '/OutputHandlers.expect.consoleWithSkip.txt', Ansi::stripAnsi(file_get_contents($consoleWithSkipped)));
Assert::matchFile(__DIR__ . '/OutputHandlers.expect.consoleLines.txt', Ansi::stripAnsi(file_get_contents($consoleLines)));
Assert::matchFile(__DIR__ . '/OutputHandlers.expect.jUnit.xml', file_get_contents($jUnit));
Assert::matchFile(__DIR__ . '/OutputHandlers.expect.logger.txt', file_get_contents($logger));
Assert::matchFile(__DIR__ . '/OutputHandlers.expect.tap.txt', file_get_contents($tap));
Assert::matchFile(__DIR__ . '/OutputHandlers.expect.github.txt', file_get_contents($gitHub));
