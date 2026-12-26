<?php declare(strict_types=1);

use Tester\Assert;
use Tester\Runner\Test;

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Runner/OutputHandler.php';
require __DIR__ . '/../../src/Runner/Test.php';
require __DIR__ . '/../../src/Runner/TestHandler.php';
require __DIR__ . '/../../src/Runner/Runner.php';


class Logger implements Tester\Runner\OutputHandler
{
	public $results = [];


	public function prepare(Test $test): void
	{
	}


	public function finish(Test $test): void
	{
		$this->results[] = [basename($test->getFile()), $test->getResult(), $test->message];
	}


	public function begin(): void
	{
	}


	public function end(): void
	{
	}
}


test('tests exceeding --timeout limit are terminated and fail', function () {
	$runner = new Tester\Runner\Runner(createInterpreter());
	$runner->paths[] = __DIR__ . '/timeout/fast.phptx';
	$runner->paths[] = __DIR__ . '/timeout/sleep.phptx';
	$runner->timeout = 3; // enough to start fast.phptx on a busy machine
	$runner->outputHandlers[] = $logger = new Logger;
	$runner->run();

	sort($logger->results);
	Assert::same([
		['fast.phptx', Test::Passed, null],
		['sleep.phptx', Test::Failed, 'Timed out after 3 s'],
	], $logger->results);
});


test('tests with too large output are terminated and fail', function () {
	$runner = new Tester\Runner\Runner(createInterpreter());
	$runner->paths[] = __DIR__ . '/pipes/flood.phptx';
	$runner->outputHandlers[] = $logger = new Logger;
	$runner->run();

	Assert::same([
		['flood.phptx', Test::Failed, 'Output exceeded 10 MB'],
	], $logger->results);
});


test('@timeout annotation overrides the runner default', function () {
	$runner = new Tester\Runner\Runner(createInterpreter());
	$runner->paths[] = __DIR__ . '/timeout/annotated.phptx';
	$runner->outputHandlers[] = $logger = new Logger;
	$runner->run();

	Assert::same([
		['annotated.phptx', Test::Failed, 'Timed out after 0.5 s'],
	], $logger->results);
});
