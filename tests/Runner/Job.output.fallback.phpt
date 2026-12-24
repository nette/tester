<?php declare(strict_types=1);

/**
 * TEST: Output is complete even if Windows does not tell how many bytes are waiting in the pipe.
 */

namespace Tester\Runner;

use Tester\{Assert, Environment};

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Runner/Test.php';
require __DIR__ . '/pipes/data.php';


/** Replaces the native function in class Job. */
function fstat(): bool
{
	FstatCounter::$calls++;
	return false;
}


class FstatCounter
{
	public static int $calls = 0;
}


if (PHP_OS_FAMILY !== 'Windows') {
	Environment::skip('Requires Windows.');
}


$interpreter = createInterpreter();
$jobs = [];
for ($i = 0; $i < 3; $i++) {
	$jobs[] = $job = new Job((new Test(__DIR__ . '/pipes/emit.phptx'))->withArguments(['300001', '0']), $interpreter);
	$job->setTimeout(30); // a process whose output is not read never ends
	$job->run(async: true);
}

for ($running = $jobs; $running = array_filter($running, fn($job) => $job->isRunning());) {
	Job::waitForActivity($running);
}

Assert::true(FstatCounter::$calls > 0);
foreach ($jobs as $job) {
	Assert::false($job->isTimedOut());
	Assert::same(0, $job->getExitCode());
	Assert::same(md5(getPipeData(300_001)), md5($job->getTest()->stdout));
}
