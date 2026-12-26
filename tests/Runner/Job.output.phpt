<?php declare(strict_types=1);

/**
 * TEST: Reading the output of running processes.
 */

use Tester\Assert;
use Tester\Runner\{Job, Test};

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Runner/Test.php';
require __DIR__ . '/pipes/data.php';


function createJob(string $file, int $size = 0, int $sleep = 0): Job
{
	static $interpreter;
	$interpreter ??= createInterpreter();
	$job = new Job((new Test(__DIR__ . "/pipes/$file.phptx"))->withArguments([(string) $size, (string) $sleep]), $interpreter);
	$job->setTimeout(30); // a process whose output is not read never ends
	return $job;
}


/**
 * Waits for all jobs and returns the number of checks.
 * @param  Job[]  $jobs
 */
function finishJobs(array $jobs): int
{
	for ($count = 0; $jobs = array_filter($jobs, fn($job) => $job->isRunning()); $count++) {
		Job::waitForActivity($jobs);
	}

	return $count;
}


function checkOutput(Job $job, int $size): void
{
	Assert::false($job->isTimedOut());
	Assert::same(0, $job->getExitCode());
	$expected = md5(getPipeData($size));
	Assert::same([$size, $expected], [strlen($job->getTest()->stdout), md5($job->getTest()->stdout)]);
	Assert::same([$size, $expected], [strlen($job->getTest()->stderr), md5($job->getTest()->stderr)]);
}


$sizes = [0, 1, 4095, 4096, 4097, 8191, 8192, 8193, 65_535, 65_536, 65_537, 1_000_001];

test('parallel jobs, sizes around the buffers', function () use ($sizes) {
	$jobs = [];
	foreach ($sizes as $size) {
		$jobs[$size] = $job = createJob('emit', $size);
		$job->run(async: true);
	}

	finishJobs($jobs);
	foreach ($jobs as $size => $job) {
		checkOutput($job, $size);
	}
});


test('synchronous jobs, sizes around the buffers', function () use ($sizes) {
	foreach ($sizes as $size) {
		$job = createJob('emit', $size);
		$job->run();
		checkOutput($job, $size);
	}
});


test('more jobs than one stream_select() can watch on Windows', function () {
	$jobs = [];
	for ($i = 0; $i < 70; $i++) {
		$jobs[] = $job = createJob('emit', 20_000, sleep: 500);
		$job->run(async: true);
	}

	finishJobs($jobs);
	foreach ($jobs as $job) {
		checkOutput($job, 20_000);
	}
});


test('process that closed its output is not checked all the time', function () {
	$job = createJob('emit', 10, sleep: 1000);
	$job->run(async: true);
	$count = finishJobs([$job]);
	checkOutput($job, 10);
	Assert::true($count < 500, "$count checks");
});


test('descendant that keeps the output open is not waited for', function () {
	$job = createJob('descendant');
	$job->run(async: true);
	$start = microtime(as_float: true);
	finishJobs([$job]);
	$time = microtime(as_float: true) - $start;
	Assert::true($time < 4, "waited for $time");
	Assert::same(0, $job->getExitCode());
	Assert::same('parent', $job->getTest()->stdout);
});


test('time limit of a synchronous job that writes nothing', function () {
	$job = new Job(new Test(__DIR__ . '/timeout/sleep.phptx'), createInterpreter());
	$job->setTimeout(1);
	$job->run();
	Assert::true($job->isTimedOut());
	Assert::true($job->getDuration() < 5, "duration {$job->getDuration()}");
});


test('processes with too large output are terminated', function () {
	$jobs = [createJob('flood'), createJob('flood', 1), $withFile = createJob('flood', 1)];
	$withFile->setTempDirectory(Tester\Helpers::prepareTempDir(sys_get_temp_dir()));
	foreach ($jobs as $job) {
		$job->run(async: true);
	}

	finishJobs($jobs);
	$jobs[] = $job = createJob('flood');
	$job->run();

	foreach ($jobs as $job) {
		Assert::true($job->isOutputExceeded());
		Assert::false($job->isTimedOut());
		Assert::true($job->getDuration() < 10, "duration {$job->getDuration()}");
		$size = strlen($job->getTest()->stdout . $job->getTest()->stderr);
		Assert::true($size >= 10_000_000 && $size < 13_000_000, "size $size");
	}
});


test('continuously writing processes delay neither the others nor the time limit', function () {
	$writers = [createJob('endless'), createJob('endless')];
	foreach ($writers as $job) {
		$job->setTimeout(5);
		$job->run(async: true);
	}

	$short = createJob('emit', 10);
	$short->run(async: true);
	finishJobs([...$writers, $short]);
	checkOutput($short, 10);
	Assert::true($short->getDuration() < 5, "duration {$short->getDuration()}");
	foreach ($writers as $job) {
		Assert::true($job->isTimedOut());
		Assert::true($job->getDuration() < 8, "duration {$job->getDuration()}");
		Assert::true(strlen($job->getTest()->stdout) > 10_000); // more than the pipe holds
	}
});
