<?php

namespace CloverXMLGeneratorTest;

use DateTime;
use function strlen;
use function Foo\{
	bar,
	baz
};
use Foo\{function qux, Bar};

throw new \Exception('This file must not be loaded.');


interface NeverLoadedInterface
{
	public const Foo = 1;

	public function declared(): void;
}


abstract class NeverLoadedClass implements NeverLoadedInterface
{
	private array $property = [
		'a' => 1,
	];


	public function __construct(
		#[Attribute('foo')]
		private readonly int $promoted,  # -1
		int $param,
		protected ?DateTime $date = null,  # -1
		readonly array $options = [],  # -1
	) {
	}


	abstract protected function abstractMethod();


	public function emptyBody(): void
	{
		// comment
	}  # -1


	public function oneLine(): int { return 1; }  # -1


	public function body(int $a): string
	{
		/** @var int $x */
		$x = strlen(  # -1
			'foo',  # -1
		);

		if ($a) {  # -1
			$fn = function () use ($a) {  # -1
				return "{$a} ${a}";  # -1
			};
		} else {
			$fn = fn() => new class {  # -1
				public function nested(): int  # -1
				{
					return 1;  # -1
				}
			};
		}

		return $fn();  # -1
	}
}


#[Attribute(Type::Function)]
class NeverLoadedKeywords
{
	public const Foo = [
		'a' => 1,
	];


	public function private(
		Visibility $visibility = Visibility::Public,
	): void
	{
	}  # -1
}


enum NeverLoadedEnum
{
	case A;

	public static function &create(): self
	{
		return self::A;  # -1
	}
}


function neverLoaded()
{
	try {
		return true;  # -1
	} finally {
		echo 'foo';  # -1
	}
}


function neverLoadedEmptyStatement()
{
	;
}  # -1


function neverLoadedArray(): array
{
	return [  # -1
		'a' => neverLoaded(),  # -1
	];
}


array_map(
	function (int $a): int {
		return $a + 1;  # -1
	},
	[1, 2],
);

use function Foo\{
	first,
	second
};
