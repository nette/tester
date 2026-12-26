<?php declare(strict_types=1);

use Tester\{Assert, AssertException};

require __DIR__ . '/../bootstrap.php';


test('constant and linear time', function () {
	Assert::linearTime(fn() => null);
	Assert::linearTime(fn(int $size) => md5(str_repeat('x', $size)));
	Assert::linearTime(function (int $size) {
		for ($i = 0, $items = []; $i < $size; $i++) {
			$items["key$i"] = $i;
		}
	});
});


test('quadratic time', function () {
	$e = Assert::exception(
		fn() => Assert::linearTime(function (int $size) {
			for ($i = 0, $items = []; $i < $size; $i++) {
				$items = [...$items, $i];
			}
		}, 'Custom description'),
		AssertException::class,
		'Custom description: Time should grow linearly, but input of size %d% took %f% times longer than 16 inputs of size %d%',
	);
	preg_match_all('~\d+(?:\.\d+)?~', $e->getMessage(), $m);
	[$larger, $slowdown, , $size] = $m[0];
	Assert::same(16 * (int) $size, (int) $larger);
	Assert::true($slowdown > 6);
});


test('regular expression already compiled with JIT', function () {
	$trim = fn(int $size) => preg_replace('~[ \t]+$~', '', 'a' . str_repeat(' ', $size) . 'a');
	$jit = ini_get('pcre.jit');
	ini_set('pcre.jit', '1');
	for ($i = 0; $i < 2; $i++) { // the second time with JIT turned on again
		$trim(10);
		Assert::exception(fn() => Assert::linearTime($trim), AssertException::class);
		Assert::same('1', ini_get('pcre.jit'));
	}
	Assert::linearTime(fn(int $size) => preg_replace('~[ \t]++(*SKIP)$~', '', 'a' . str_repeat(' ', $size) . 'a'));
	Assert::same('1', ini_get('pcre.jit'));
	ini_set('pcre.jit', $jit);
});


test('sizes', function () {
	$sizes = [];
	Assert::linearTime(function (int $size) use (&$sizes) {
		$sizes[$size] = true;
	});
	Assert::same(1, array_key_first($sizes));
	Assert::true(16 * max(array_keys($sizes)) <= 1 << 20);
});


test('exception thrown by the function', function () {
	$jit = ini_get('pcre.jit');
	Assert::exception(
		fn() => Assert::linearTime(fn() => throw new LogicException('Failure')),
		LogicException::class,
		'Failure',
	);
	Assert::same($jit, ini_get('pcre.jit'));
});


test('assertion is counted once', function () {
	$counter = Assert::$counter;
	Assert::linearTime(fn() => null);
	Assert::same($counter + 1, Assert::$counter);
});
