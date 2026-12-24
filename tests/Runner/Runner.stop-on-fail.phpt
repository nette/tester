<?php declare(strict_types=1);

use Tester\Assert;
use Tester\Runner\{Runner, Test};

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Runner/OutputHandler.php';
require __DIR__ . '/../../src/Runner/Test.php';
require __DIR__ . '/../../src/Runner/TestHandler.php';
require __DIR__ . '/../../src/Runner/Runner.php';


class Logger implements Tester\Runner\OutputHandler
{
	public $results = [];
	public $ended = false;


	public function prepare(Test $test): void
	{
	}


	public function finish(Test $test): void
	{
		$this->results[] = [$test->getResult(), basename($test->getFile())];
	}


	public function begin(): void
	{
	}


	public function end(): void
	{
		$this->ended = true;
	}
}

$interpreter = createInterpreter();
@mkdir(__DIR__ . '/output'); // @ - directory may already exist
$marker = __DIR__ . '/output/stop-on-fail.marker';
$release = __DIR__ . '/output/stop-on-fail.release'; // slow-pass.phptx waits for it


test('Normal stop on the end', function () use ($interpreter) {
	$runner = new Runner($interpreter);
	$runner->outputHandlers[] = $logger = new Logger;
	$runner->paths = [
		__DIR__ . '/stop-on-fail/init-fail.phptx',
		__DIR__ . '/stop-on-fail/runtime-fail.phptx',
		__DIR__ . '/stop-on-fail/pass.phptx',
	];

	Assert::false($runner->run());
	Assert::same([
		[Test::Failed, 'init-fail.phptx'],
		[Test::Failed, 'runtime-fail.phptx'],
		[Test::Passed, 'pass.phptx'],
	], $logger->results);
});


test('Stop in initial phase', function () use ($interpreter) {
	$runner = new Runner($interpreter);
	$runner->outputHandlers[] = $logger = new Logger;
	$runner->stopOnFail = true;
	$runner->paths = [
		__DIR__ . '/stop-on-fail/init-fail.phptx',
		__DIR__ . '/stop-on-fail/pass.phptx',
	];

	Assert::false($runner->run());
	Assert::same([
		[Test::Failed, 'init-fail.phptx'],
	], $logger->results);
});


test('Stop in run-time', function () use ($interpreter) {
	$runner = new Runner($interpreter);
	$runner->outputHandlers[] = $logger = new Logger;
	$runner->stopOnFail = true;
	$runner->paths = [
		__DIR__ . '/stop-on-fail/runtime-fail.phptx',
		__DIR__ . '/stop-on-fail/pass.phptx',
	];

	Assert::false($runner->run());
	Assert::same([
		[Test::Failed, 'runtime-fail.phptx'],
	], $logger->results);
});


test('Stop in run-time lets running parallel jobs finish', function () use ($interpreter, $marker, $release) {
	@unlink($marker); // @ - file may not exist
	@unlink($release); // @ - file may not exist
	$runner = new Runner($interpreter);
	$runner->outputHandlers[] = $logger = new class ($release) extends Logger {
		public function __construct(
			private string $release,
		) {
		}


		public function finish(Test $test): void
		{
			parent::finish($test);
			if ($test->getResult() === Test::Failed) {
				touch($this->release);
			}
		}
	};
	$runner->stopOnFail = true;
	$runner->threadCount = 2;
	$runner->setEnvironmentVariable('TESTER_STOP_ON_FAIL_MARKER', $marker);
	$runner->setEnvironmentVariable('TESTER_STOP_ON_FAIL_RELEASE', $release);
	$runner->paths = [
		__DIR__ . '/stop-on-fail/slow-pass.phptx',
		__DIR__ . '/stop-on-fail/runtime-fail.phptx',
		__DIR__ . '/stop-on-fail/pass.phptx',
	];

	Assert::false($runner->run());
	Assert::true(is_file($marker));
	sort($logger->results);
	Assert::same([
		[Test::Failed, 'runtime-fail.phptx'],
		[Test::Passed, 'slow-pass.phptx'],
	], $logger->results);
});


test('Exception in output handler terminates running jobs and ends all handlers', function () use ($interpreter, $marker, $release) {
	@unlink($marker); // @ - file may not exist
	@unlink($release); // @ - file may not exist
	$runner = new Runner($interpreter);
	$runner->outputHandlers[] = $throwing = new class extends Logger {
		public function finish(Test $test): void
		{
			throw new RuntimeException('Handler failed');
		}
	};
	$runner->outputHandlers[] = $logger = new Logger;
	$runner->threadCount = 2;
	$runner->setEnvironmentVariable('TESTER_STOP_ON_FAIL_MARKER', $marker);
	$runner->setEnvironmentVariable('TESTER_STOP_ON_FAIL_RELEASE', $release);
	$runner->paths = [
		__DIR__ . '/stop-on-fail/runtime-fail.phptx',
		__DIR__ . '/stop-on-fail/slow-pass.phptx',
	];

	Assert::exception(fn() => $runner->run(), RuntimeException::class, 'Handler failed');
	Assert::true($throwing->ended);
	Assert::true($logger->ended);

	touch($release);
	usleep(600_000);
	Assert::false(is_file($marker));
});
