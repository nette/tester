<?php declare(strict_types=1);

/**
 * This file is part of the Nette Tester.
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Tester;

use function array_key_exists, count, func_num_args, in_array, is_array, is_float, is_int, is_object, is_string, strlen;


/**
 * Provides assertion methods for verifying values in tests.
 */
class Assert
{
	/** used by equal() for comparing floats */
	private const Epsilon = 1e-10;

	/** used by linearTime(), seconds */
	private const MeasurableTime = 0.02;

	/** used by linearTime(), quadratic time is measurable long before this size */
	private const MaxSize = 1 << 20;

	/** used by linearTime(), a delay caused by other processes would have to hit all of them to change the verdict */
	private const Rounds = 3;

	/** @var array<string, string> used by match(); in values, each $ followed by number is backreference */
	public static array $patterns = [
		'%%' => '%',            // one % character
		'%a%' => '[^\r\n]+',    // one or more of anything except the end of line characters
		'%a\?%' => '[^\r\n]*',  // zero or more of anything except the end of line characters
		'%A%' => '.+',          // one or more of anything including the end of line characters
		'%A\?%' => '.*',        // zero or more of anything including the end of line characters
		'%s%' => '[\t ]+',      // one or more white space characters except the end of line characters
		'%s\?%' => '[\t ]*',    // zero or more white space characters except the end of line characters
		'%S%' => '\S+',         // one or more of characters except the white space
		'%S\?%' => '\S*',       // zero or more of characters except the white space
		'%c%' => '[^\r\n]',     // a single character of any sort (except the end of line)
		'%d%' => '[0-9]+',      // one or more digits
		'%d\?%' => '[0-9]*',    // zero or more digits
		'%i%' => '[+-]?[0-9]+', // signed integer value
		'%f%' => '[+-]?(?:\d+\.?\d*|\.\d+)(?:[Ee][+-]?\d+)?', // floating point number
		'%h%' => '[0-9a-fA-F]+', // one or more HEX digits
		'%w%' => '[0-9a-zA-Z_]+', // one or more alphanumeric characters
		'%ds%' => '[\\\/]',    // directory separator
		'%(\[.+\][+*?{},\d]*)%' => '$1', // range
	];

	/** expand patterns in match() and matchFile() */
	public static bool $expandPatterns = true;

	/** @var ?(callable(AssertException): void) */
	public static $onFailure;
	public static int $counter = 0;


	/**
	 * Asserts that two values are identical (===).
	 */
	public static function same(mixed $expected, mixed $actual, ?string $description = null): void
	{
		self::$counter++;
		if ($actual !== $expected) {
			self::fail(
				self::describe('%1 should be %2', $description) . self::locateDifference($expected, $actual, fn($a, $b) => $a === $b),
				$actual,
				$expected,
			);
		}
	}


	/**
	 * Asserts that two values are not identical (!==).
	 */
	public static function notSame(mixed $expected, mixed $actual, ?string $description = null): void
	{
		self::$counter++;
		if ($actual === $expected) {
			self::fail(self::describe('%1 should not be %2', $description), $actual, $expected);
		}
	}


	/**
	 * Asserts that two values are equal, ignoring object identity, array key order, and tiny float differences by default.
	 */
	public static function equal(
		mixed $expected,
		mixed $actual,
		?string $description = null,
		bool $matchOrder = false,
		bool $matchIdentity = false,
	): void
	{
		self::$counter++;
		if (!self::isEqual($expected, $actual, $matchOrder, $matchIdentity)) {
			self::fail(
				self::describe('%1 should be equal to %2', $description) . self::locateDifference(
					$expected,
					$actual,
					fn($a, $b) => self::isEqual($a, $b, $matchOrder, $matchIdentity),
					intoObjects: !$matchIdentity,
				),
				$actual,
				$expected,
			);
		}
	}


	/**
	 * Asserts that two values are not equal (same loose comparison rules as equal()).
	 */
	public static function notEqual(mixed $expected, mixed $actual, ?string $description = null): void
	{
		self::$counter++;
		$res = false;
		try {
			$res = self::isEqual($expected, $actual, matchOrder: false, matchIdentity: false);
		} catch (AssertException $e) {
		}

		if (empty($e) && $res) {
			self::fail(self::describe('%1 should not be equal to %2', $description), $actual, $expected);
		}
	}


	/**
	 * Asserts that a string contains a substring, or an array contains an element (strict).
	 * @param mixed[]|string  $actual
	 */
	public static function contains(mixed $needle, array|string $actual, ?string $description = null): void
	{
		self::$counter++;
		if (is_array($actual)) {
			if (!in_array($needle, $actual, true)) {
				self::fail(self::describe('%1 should contain %2', $description), $actual, $needle);
			}
		} elseif (!is_string($needle)) {
			self::fail(self::describe('Needle %1 should be string', $description), $needle);

		} elseif ($needle !== '' && !str_contains($actual, $needle)) {
			self::fail(self::describe('%1 should contain %2', $description), $actual, $needle);
		}
	}


	/**
	 * Asserts that a string does not contain a substring, or an array does not contain an element (strict).
	 * @param mixed[]|string  $actual
	 */
	public static function notContains(mixed $needle, array|string $actual, ?string $description = null): void
	{
		self::$counter++;
		if (is_array($actual)) {
			if (in_array($needle, $actual, true)) {
				self::fail(self::describe('%1 should not contain %2', $description), $actual, $needle);
			}
		} elseif (!is_string($needle)) {
			self::fail(self::describe('Needle %1 should be string', $description), $needle);

		} elseif ($needle === '' || str_contains($actual, $needle)) {
			self::fail(self::describe('%1 should not contain %2', $description), $actual, $needle);
		}
	}


	/**
	 * Asserts that an array has the given key.
	 * @param mixed[]  $actual
	 */
	public static function hasKey(string|int $key, array $actual, ?string $description = null): void
	{
		self::$counter++;
		if (!array_key_exists($key, $actual)) {
			self::fail(self::describe('%1 should contain key %2', $description), $actual, $key);
		}
	}


	/**
	 * Asserts that an array does not have the given key.
	 * @param mixed[]  $actual
	 */
	public static function hasNotKey(string|int $key, array $actual, ?string $description = null): void
	{
		self::$counter++;
		if (array_key_exists($key, $actual)) {
			self::fail(self::describe('%1 should not contain key %2', $description), $actual, $key);
		}
	}


	/**
	 * Asserts that a value is strictly true (=== true).
	 */
	public static function true(mixed $actual, ?string $description = null): void
	{
		self::$counter++;
		if ($actual !== true) {
			self::fail(self::describe('%1 should be true', $description), $actual);
		}
	}


	/**
	 * Asserts that a value is strictly false (=== false).
	 */
	public static function false(mixed $actual, ?string $description = null): void
	{
		self::$counter++;
		if ($actual !== false) {
			self::fail(self::describe('%1 should be false', $description), $actual);
		}
	}


	/**
	 * Asserts that a value is strictly null (=== null).
	 */
	public static function null(mixed $actual, ?string $description = null): void
	{
		self::$counter++;
		if ($actual !== null) {
			self::fail(self::describe('%1 should be null', $description), $actual);
		}
	}


	/**
	 * Asserts that a value is not null (!== null).
	 */
	public static function notNull(mixed $actual, ?string $description = null): void
	{
		self::$counter++;
		if ($actual === null) {
			self::fail(self::describe('Value should not be null', $description));
		}
	}


	/**
	 * Asserts that a value is NAN. Use only this method for NAN checks, as NAN !== NAN.
	 */
	public static function nan(mixed $actual, ?string $description = null): void
	{
		self::$counter++;
		if (!is_float($actual) || !is_nan($actual)) {
			self::fail(self::describe('%1 should be NAN', $description), $actual);
		}
	}


	/**
	 * Asserts that a value is truthy (non-empty, non-zero, non-null, non-false).
	 */
	public static function truthy(mixed $actual, ?string $description = null): void
	{
		self::$counter++;
		if (!$actual) {
			self::fail(self::describe('%1 should be truthy', $description), $actual);
		}
	}


	/**
	 * Asserts that a value is falsy (empty string, 0, null, false, empty array).
	 */
	public static function falsey(mixed $actual, ?string $description = null): void
	{
		self::$counter++;
		if ($actual) {
			self::fail(self::describe('%1 should be falsey', $description), $actual);
		}
	}


	/**
	 * Asserts that an array or Countable has the expected number of items.
	 * @param mixed[]|\Countable  $value
	 */
	public static function count(int $count, array|\Countable $value, ?string $description = null): void
	{
		self::$counter++;
		if (count($value) !== $count) {
			self::fail(self::describe('Count %1 should be %2', $description), count($value), $count);
		}
	}


	/**
	 * Asserts that a value is of the given built-in type, class, or interface.
	 */
	public static function type(string|object $type, mixed $value, ?string $description = null): void
	{
		self::$counter++;
		if ($type === 'integer') {
			trigger_error("Type 'integer' is deprecated, use 'int'.", E_USER_DEPRECATED);
			$type = 'int';
		}

		if ($type === 'list') {
			if (!is_array($value) || !array_is_list($value)) {
				self::fail(self::describe("%1 should be $type", $description), $value);
			}
		} elseif (in_array($type, ['array', 'bool', 'callable', 'float',
			'int', 'null', 'object', 'resource', 'scalar', 'string'], true)
		) {
			if (!("is_$type")($value)) {
				self::fail(self::describe(get_debug_type($value) . " should be $type", $description));
			}
		} elseif (!$value instanceof $type) {
			$actual = get_debug_type($value);
			$type = is_object($type) ? $type::class : $type;
			self::fail(self::describe("$actual should be instance of $type", $description));
		}
	}


	/**
	 * Asserts that a function throws exception of given type and its message matches given pattern.
	 * @template T of \Throwable
	 * @param callable(): mixed  $function
	 * @param class-string<T>  $class
	 * @return T|null
	 */
	public static function exception(
		callable $function,
		string $class,
		?string $message = null,
		int|string|null $code = null,
	): ?\Throwable
	{
		self::$counter++;
		$e = null;
		try {
			$function();
		} catch (\Throwable $e) {
		}

		if ($e === null) {
			self::fail("$class was expected, but none was thrown");

		} elseif (!$e instanceof $class) {
			self::fail(
				"$class was expected but got " . $e::class . ($e->getMessage() !== '' ? " ({$e->getMessage()})" : ''),
				null,
				null,
				$e,
			);

		} elseif ($message !== null && !self::isMatching($message, $e->getMessage())) {
			self::fail("$class with a message matching %2 was expected but got %1", $e->getMessage(), $message, $e);

		} elseif ($code !== null && $e->getCode() !== $code) {
			self::fail("$class with a code %2 was expected but got %1", $e->getCode(), $code, $e);
		}

		return $e;
	}


	/**
	 * Alias for exception(). Asserts that a function throws an exception of the given type.
	 * @template T of \Throwable
	 * @param callable(): mixed  $function
	 * @param class-string<T>  $class
	 * @return T|null
	 */
	public static function throws(
		callable $function,
		string $class,
		?string $message = null,
		int|string|null $code = null,
	): ?\Throwable
	{
		return self::exception($function, $class, $message, $code);
	}


	/**
	 * Asserts that a function generates one or more PHP errors matching the expected types and messages.
	 * @param callable(): mixed  $function
	 * @param int|string|mixed[]  $expectedType
	 * @throws \Exception
	 */
	public static function error(
		callable $function,
		int|string|array $expectedType,
		?string $expectedMessage = null,
	): ?\Throwable
	{
		if (is_string($expectedType) && !preg_match('#^E_[A-Z_]+$#D', $expectedType)) {
			/** @var class-string<\Throwable> $expectedType */
			return static::exception($function, $expectedType, $expectedMessage);
		}

		self::$counter++;
		$expected = is_array($expectedType) ? $expectedType : [[$expectedType, $expectedMessage]];
		foreach ($expected as &$item) {
			$item = ((array) $item) + [null, null];
			$expectedType = $item[0];
			if (is_int($expectedType)) {
				$item[2] = Helpers::errorTypeToString($expectedType);
			} elseif (is_string($expectedType)) {
				$item[0] = constant($item[2] = $expectedType);
			} else {
				throw new \Exception('Error type must be E_* constant.');
			}
		}

		set_error_handler(function (int $severity, string $message, string $file, int $line) use (&$expected) {
			if (($severity & error_reporting()) !== $severity) {
				return false;
			}

			$errorStr = Helpers::errorTypeToString($severity) . ($message !== '' ? " ($message)" : '');
			[$expectedType, $expectedMessage, $expectedTypeStr] = array_shift($expected);
			if ($expectedType === null) {
				self::fail("Generated more errors than expected: $errorStr was generated in file $file on line $line");

			} elseif ($severity !== $expectedType) {
				self::fail("$expectedTypeStr was expected, but $errorStr was generated in file $file on line $line");

			} elseif ($expectedMessage !== null && !self::isMatching($expectedMessage, $message)) {
				self::fail("$expectedTypeStr with a message matching %2 was expected but got %1", $message, $expectedMessage);
			}

			return true;
		});

		reset($expected);
		try {
			$function();
			restore_error_handler();
		} catch (\Throwable $e) {
			restore_error_handler();
			throw $e;
		}

		if ($expected) {
			self::fail('Error was expected, but was not generated');
		}

		return null;
	}


	/**
	 * Asserts that a function generates no PHP errors and throws no exceptions.
	 * @param callable(): mixed  $function
	 */
	public static function noError(callable $function): void
	{
		if (($count = func_num_args()) > 1) {
			throw new \Exception(__METHOD__ . "() expects 1 parameter, $count given.");
		}

		self::error($function, []);
	}


	/**
	 * Asserts that the time a function takes grows at most linearly with the size of its input, not with its square.
	 * PCRE JIT is off during the measurement, because it hides slow regular expressions.
	 * @param callable(int): mixed  $function  creates an input of the given size and processes it
	 */
	public static function linearTime(callable $function, ?string $description = null): void
	{
		self::$counter++;
		$jit = ini_set('pcre.jit', '0');
		if ($jit) {
			self::flushPcreCache();
		}

		try {
			$overhead = INF;
			for ($i = 0; $i < self::Rounds; $i++) {
				$overhead = min($overhead, self::measureTime($function, 1, 16));
			}

			$required = max(self::MeasurableTime, 3 * $overhead);
			for ($size = 2; ($larger = 16 * $size) <= self::MaxSize; $size *= 2) {
				$time = $largerTime = INF;
				for ($i = 1; $i <= 2 * self::Rounds; $i++) { // nobody notices a wrong success, so it takes more rounds than a failure
					$time = min($time, self::measureTime($function, $size, 16));
					if ($time <= $required) {
						continue 2;
					}

					$largerTime = min($largerTime, self::measureTime($function, $larger, 1));
					$slowdown = $largerTime / $time;
					if ($i >= self::Rounds && $slowdown > 6) { // linear time gives 1, quadratic 16
						self::fail(self::describe(
							sprintf(
								'Time should grow linearly, but input of size %d took %.1f times longer than 16 inputs of size %d',
								$larger,
								$slowdown,
								$size,
							),
							$description,
						));
					}
				}
				break;
			}
		} finally {
			if ($jit) {
				ini_set('pcre.jit', $jit);
			}
		}
	}


	/**
	 * Returns the time of repeated calls in seconds.
	 * @param callable(int): mixed  $function
	 */
	private static function measureTime(callable $function, int $size, int $repeat): float
	{
		gc_collect_cycles();
		$start = hrtime(true);
		for ($i = 0; $i < $repeat; $i++) {
			$function($size);
		}
		return (hrtime(true) - $start) / 1e9;
	}


	/**
	 * Pushes all patterns out of the PCRE cache, those compiled with JIT would use it even when it is off.
	 */
	private static function flushPcreCache(): void
	{
		for ($i = 0; $i < 4096; $i++) { // size of the cache
			preg_match("~$i~", '');
		}
	}


	/**
	 * Asserts that a string matches a given pattern.
	 *   %a%    one or more of anything except the end of line characters
	 *   %a?%   zero or more of anything except the end of line characters
	 *   %A%    one or more of anything including the end of line characters
	 *   %A?%   zero or more of anything including the end of line characters
	 *   %s%    one or more white space characters except the end of line characters
	 *   %s?%   zero or more white space characters except the end of line characters
	 *   %S%    one or more of characters except the white space
	 *   %S?%   zero or more of characters except the white space
	 *   %c%    a single character of any sort (except the end of line)
	 *   %d%    one or more digits
	 *   %d?%   zero or more digits
	 *   %i%    signed integer value
	 *   %f%    floating point number
	 *   %h%    one or more HEX digits
	 * @param  string  $pattern  mask|regexp; only delimiters ~ and # are supported for regexp
	 */
	public static function match(string $pattern, string $actual, ?string $description = null): void
	{
		self::$counter++;
		if (!self::isMatching($pattern, $actual)) {
			$hint = preg_match('#^/.+/[imsxuUD]*$#Ds', $pattern)
				? "\n    regular expressions are delimited by ~ or #, so this pattern is a mask"
				: '';
			if (self::$expandPatterns) {
				[$pattern, $actual] = self::expandMatchingPatterns($pattern, $actual);
			}

			self::fail(self::describe('%1 should match %2', $description) . $hint, $actual, $pattern);
		}
	}


	/**
	 * Asserts that a string does not match a given pattern.
	 * @param  string  $pattern  mask|regexp; only delimiters ~ and # are supported for regexp
	 */
	public static function notMatch(string $pattern, string $actual, ?string $description = null): void
	{
		self::$counter++;
		if (self::isMatching($pattern, $actual)) {
			if (self::$expandPatterns) {
				[$pattern, $actual] = self::expandMatchingPatterns($pattern, $actual);
			}

			self::fail(self::describe('%1 should not match %2', $description), $actual, $pattern);
		}
	}


	/**
	 * Asserts that a string matches a pattern loaded from a file.
	 */
	public static function matchFile(string $file, string $actual, ?string $description = null): void
	{
		self::$counter++;
		$pattern = Helpers::readFile($file);
		if (!self::isMatching($pattern, $actual)) {
			if (self::$expandPatterns) {
				[$pattern, $actual] = self::expandMatchingPatterns($pattern, $actual);
			}

			self::fail(self::describe('%1 should match %2', $description), $actual, $pattern, null, basename($file));
		}
	}


	/**
	 * Throws AssertException with given message, or passes it to the onFailure handler if one is registered.
	 */
	public static function fail(
		string $message,
		mixed $actual = null,
		mixed $expected = null,
		?\Throwable $previous = null,
		?string $outputName = null,
	): void
	{
		$e = new AssertException($message, $expected, $actual, $previous);
		$e->outputName = $outputName;
		if (self::$onFailure) {
			(self::$onFailure)($e);
		} else {
			throw $e;
		}
	}


	private static function describe(string $reason, ?string $description = null): string
	{
		return ($description ? $description . ': ' : '') . $reason;
	}


	/**
	 * Runs a closure bound to the given object, granting access to its private and protected members.
	 * @template TReturn
	 * @param object|class-string  $objectOrClass
	 * @param \Closure(): TReturn  $closure
	 * @return TReturn
	 */
	public static function with(object|string $objectOrClass, \Closure $closure): mixed
	{
		return $closure->bindTo(is_object($objectOrClass) ? $objectOrClass : null, $objectOrClass)();
	}


	/********************* helpers ****************d*g**/


	/**
	 * Compares using mask.
	 * @internal
	 */
	public static function isMatching(string $pattern, string $actual, bool $strict = false): bool
	{
		$old = ini_set('pcre.backtrack_limit', '10000000');
		try {
			if (!self::isPcre($pattern)) {
				// characters are matched as UTF-8 only when both strings are UTF-8 text, otherwise as bytes
				$utf8 = preg_match('#[\x80-\x{10FFFF}]#u', $pattern) && preg_match('##u', $actual) ? 'u' : '';
				$suffix = ($strict ? '$#DsU' : '\s*$#sU') . $utf8;
				$patterns = static::$patterns + [
					'[.\\\+*?[^$(){|\#]' => '\$0', // preg quoting
					'\x00' => '\x00',
					'[\t ]*\r?\n' => '[\t ]*\r?\n', // right trim
				];
				$pattern = '#^'
					. preg_replace_callback(
						'#' . implode('|', array_keys($patterns)) . '#U' . $utf8,
						function ($m) use ($patterns): string {
							foreach ($patterns as $re => $replacement) {
								$s = preg_replace("#^$re$#D", str_replace('\\', '\\\\', $replacement), $m[0], 1, $count);
								if ($count) {
									return $s ?? $m[0];
								}
							}
							return $m[0];
						},
						rtrim($pattern, " \t\n\r"),
					)
					. $suffix;
			}

			$res = preg_match($pattern, $actual);

		} finally {
			ini_set('pcre.backtrack_limit', $old);
		}

		if ($res === false || preg_last_error()) {
			throw new \Exception('Error while executing regular expression. (' . preg_last_error_msg() . ')');
		}

		return (bool) $res;
	}


	/**
	 * @return array{string, string}  [expanded pattern, expanded actual]
	 * @internal
	 */
	public static function expandMatchingPatterns(string $pattern, string $actual): array
	{
		if (self::isPcre($pattern)) {
			return [$pattern, $actual];
		}

		$parts = preg_split('#(%)#', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
		$patternX = $patternY = $patternZ = '';
		for ($i = count($parts); $i >= 0; $i--) {
			$patternX = implode('', array_slice($parts, 0, $i));
			$patternY = "$patternX%A?%";
			if (self::isMatching($patternY, $actual)) {
				$patternZ = implode('', array_slice($parts, $i));
				break;
			}
		}

		foreach (['%A%', '%A?%'] as $greedyPattern) {
			if (str_ends_with($patternX, $greedyPattern)) {
				$patternX = substr($patternX, 0, -strlen($greedyPattern));
				$patternY = "$patternX%A?%";
				$patternZ = $greedyPattern . $patternZ;
				break;
			}
		}

		$low = 0;
		$high = strlen($actual);
		while ($low <= $high) {
			$mid = ($low + $high) >> 1;
			if (self::isMatching($patternY, substr($actual, 0, $mid))) {
				$high = $mid - 1;
			} else {
				$low = $mid + 1;
			}
		}

		$low = $high + 2;
		$high = strlen($actual);
		while ($low <= $high) {
			$mid = ($low + $high) >> 1;
			if (!self::isMatching($patternX, substr($actual, 0, $mid), strict: true)) {
				$high = $mid - 1;
			} else {
				$low = $mid + 1;
			}
		}

		$actualX = substr($actual, 0, $high);
		$actualZ = substr($actual, $high);

		return [
			$actualX . rtrim(preg_replace('#[\t ]*\r?\n#', "\n", $patternZ)),
			$actualX . rtrim(preg_replace('#[\t ]*\r?\n#', "\n", $actualZ)),
		];
	}


	/**
	 * Compares two structures and checks expectations. The identity of objects, the order of keys
	 * in the arrays and marginally different floats are ignored.
	 * @param ?\SplObjectStorage<object, object>  $objects
	 */
	private static function isEqual(
		mixed $expected,
		mixed $actual,
		bool $matchOrder,
		bool $matchIdentity,
		int $level = 0,
		?\SplObjectStorage $objects = null,
	): bool
	{
		switch (true) {
			case $level > 10:
				throw new \Exception('Nesting level too deep or recursive dependency.');

			case $expected instanceof Expect:
				$expected($actual);
				return true;

			case is_float($expected) && is_float($actual) && is_finite($expected) && is_finite($actual):
				$diff = abs($expected - $actual);
				return ($diff < self::Epsilon) || ($diff / max(abs($expected), abs($actual)) < self::Epsilon);

			case !$matchIdentity && is_object($expected) && is_object($actual) && $expected::class === $actual::class:
				$objects = $objects ? clone $objects : new \SplObjectStorage;
				if (isset($objects[$expected])) {
					return $objects[$expected] === $actual;
				} elseif ($expected === $actual) {
					return true;
				}

				$objects[$expected] = $actual;
				$objects[$actual] = $expected;
				$expected = (array) $expected;
				$actual = (array) $actual;
				// break omitted

			case is_array($expected) && is_array($actual):
				if ($matchOrder) {
					reset($expected);
					reset($actual);
				} else {
					ksort($expected, SORT_STRING);
					ksort($actual, SORT_STRING);
				}

				if (array_keys($expected) !== array_keys($actual)) {
					return false;
				}

				foreach ($expected as $value) {
					if (!self::isEqual($value, current($actual), $matchOrder, $matchIdentity, $level + 1, $objects)) {
						return false;
					}

					next($actual);
				}

				return true;

			default:
				return $expected === $actual;
		}
	}


	/**
	 * Describes where in the structures the first difference lies, when their one-line dump does not show it.
	 * @param  \Closure(mixed, mixed): bool  $isEqual
	 */
	private static function locateDifference(mixed $expected, mixed $actual, \Closure $isEqual, bool $intoObjects = false): string
	{
		$hidden = str_contains(Dumper::toLine($expected) . Dumper::toLine($actual), '...');
		$path = self::findDifference($expected, $actual, $isEqual, $intoObjects, $hidden);
		return $hidden && $path ? "\n    at " . str_replace('%', '%%', $path) : '';
	}


	/**
	 * Returns the path to the first differing item and its description, or null when there is none to descend to.
	 * @param  \Closure(mixed, mixed): bool  $isEqual
	 * @param  object[]  $ancestors
	 */
	private static function findDifference(
		mixed $expected,
		mixed $actual,
		\Closure $isEqual,
		bool $intoObjects,
		bool &$hidden,
		array $ancestors = [],
	): ?string
	{
		$isObject = $intoObjects && is_object($expected) && is_object($actual) && $expected::class === $actual::class;
		if ($isObject) {
			$hidden = true; // the dump shows no properties
			$ancestors[] = $expected;
			$expected = (array) $expected;
			$actual = (array) $actual;
		} elseif (!is_array($expected) || !is_array($actual)) {
			return null;
		}

		foreach (array_keys($expected + $actual) as $key) {
			if (is_object($expected[$key] ?? null) && in_array($expected[$key], $ancestors, true)) {
				continue; // back-reference, the difference lies elsewhere
			}

			$segment = $isObject
				? '->' . preg_replace('#^\0.+\0#', '', (string) $key) // strips the class prefix of private and protected properties
				: '[' . Dumper::toLine($key) . ']';
			if (!array_key_exists($key, $actual)) {
				return "$segment: key is missing";
			} elseif (!array_key_exists($key, $expected)) {
				return "$segment: key is unexpected";
			}

			try {
				$same = $isEqual($expected[$key], $actual[$key]);
			} catch (AssertException) {
				$same = false;
			}

			if (!$same) {
				[$e, $a] = is_string($expected[$key]) && is_string($actual[$key])
					? Dumper::cropToDifference($expected[$key], $actual[$key])
					: [$expected[$key], $actual[$key]];
				return $segment
					. (self::findDifference($expected[$key], $actual[$key], $isEqual, $intoObjects, $hidden, $ancestors)
						?? ': ' . Dumper::toLine($a) . ' should be ' . Dumper::toLine($e));
			}
		}

		return null;
	}


	private static function isPcre(string $pattern): bool
	{
		return (bool) preg_match('/^([~#]).+(\1)[imsxUu]*$/Ds', $pattern);
	}
}
