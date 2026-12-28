<?php declare(strict_types=1);

/**
 * @phpVersion 8.4
 */

use Tester\{Assert, CodeCoverage};

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/CodeCoverage/PhpParser.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/AbstractGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/CloverXMLGenerator.php';


$source = Tester\FileMock::create(<<<'XX'
	<?php
	abstract class C
	{
		abstract public string $abstract { get; }

		public function __construct(
			public string $hooked { set => trim($value); }, # -1
			private(set) string $asymmetric, # -1
		) {
			$this->a(); # -1
		}

		public function a(): void
		{
			echo 'a'; # -1
		}
	}
	XX, 'php');

// the source iterator does not support stream wrappers
$method = new ReflectionMethod(CodeCoverage\Generators\CloverXMLGenerator::class, 'estimateUntestedLines');
$lines = array_keys($method->invoke(null, file_get_contents($source)));
Assert::same(array_keys(preg_grep('~# -1~', explode("\n", "\n" . file_get_contents($source)))), $lines);

$parsed = (new CodeCoverage\PhpParser)->parse(file_get_contents($source));
Assert::same(
	['__construct' => [6, 11], 'a' => [13, 16]],
	array_map(fn($info) => [$info->start, $info->end], $parsed->classes['C']->methods),
);


if (PHP_VERSION_ID >= 80500) {
	$lines = $method->invoke(null, "<?php class C {\nfunction __construct(\nfinal string \$promoted,\nstring \$param,\n) {}\n}");
	Assert::same([3], array_keys($lines));
}
