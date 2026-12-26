<?php declare(strict_types=1);

use Tester\{Assert, AssertException};

require __DIR__ . '/../bootstrap.php';


function appendByCopying(int $size): void
{
	for ($i = 0, $items = []; $i < $size; $i++) {
		$items = [...$items, $i];
	}
}


test('time that does not depend on the size does not hide quadratic time', function () {
	Assert::exception(function () {
		Assert::linearTime(function (int $size) {
			for ($end = hrtime(true) + 1_300_000; hrtime(true) < $end;);
			appendByCopying($size);
		});
	}, AssertException::class);
});


test('one delay of the smaller size does not hide quadratic time', function () {
	$delayed = false;
	Assert::exception(function () use (&$delayed) {
		Assert::linearTime(function (int $size) use (&$delayed) {
			if (!$delayed && $size === 32) { // too small to be measurable without the delay
				$delayed = true;
				usleep(150_000);
			}
			appendByCopying($size);
		});
	}, AssertException::class);
	Assert::true($delayed);
});


test('one delay of the larger size does not spoil linear time', function () {
	$delayed = false;
	$previous = 0;
	Assert::linearTime(function (int $size) use (&$delayed, &$previous) {
		if (!$delayed && $size === 16 * $previous) {
			$delayed = true;
			usleep(300_000);
		}
		$previous = $size;
		for ($i = 0, $items = []; $i < $size; $i++) {
			$items["key$i"] = $i;
		}
	});
	Assert::true($delayed);
});
