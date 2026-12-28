<?php declare(strict_types=1);

use Tester\{Assert, CodeCoverage};

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/CodeCoverage/PhpParser.php';


$parser = new CodeCoverage\PhpParser;
$parsed = $parser->parse(file_get_contents(__DIR__ . '/fixtures.parse/edge.php'));

Assert::equal([
	'foo' => (object) [
		'start' => 3,
		'end' => 6,
	],
], $parsed->functions);

Assert::equal([
	'fun' => (object) [
		'start' => 10,
		'end' => 14,
		'visibility' => 'public',
	],
], $parsed->classes['C']->methods);


// The '::class' construct
Assert::equal((object) [
	'linesOfCode' => 1,
	'linesOfComments' => 0,
	'functions' => [],
	'classes' => [
		'A' => (object) ['start' => 1, 'end' => 1, 'methods' => []],
		'B' => (object) ['start' => 1, 'end' => 1, 'methods' => []],
	],
	'traits' => [],
	'interfaces' => [],
], $parser->parse('<?php class A {}  echo A::class;  class B {}'));


// function returning by reference
Assert::equal([
	'foo' => (object) ['start' => 1, 'end' => 1],
], $parser->parse('<?php function &foo() { static $x; return $x; }')->functions);

Assert::equal([
	'bar' => (object) ['start' => 1, 'end' => 1, 'visibility' => 'public'],
], $parser->parse('<?php class C { public function &bar() { return $this->x; } }')->classes['C']->methods);


// enum
$parsed = $parser->parse('<?php enum E: string { case A = "a"; public function f() { return 1; } }');
Assert::equal([], $parsed->functions);
Assert::equal([
	'E' => (object) [
		'start' => 1,
		'end' => 1,
		'methods' => ['f' => (object) ['start' => 1, 'end' => 1, 'visibility' => 'public']],
	],
], $parsed->classes);


// imported functions
Assert::equal([
	'foo' => (object) ['start' => 3, 'end' => 3],
], $parser->parse("<?php use function strlen, count;\nuse function Foo\\bar as baz; use Foo\\{function qux, Bar};\nfunction foo() { return function () use (&\$x) {}; }")->functions);


// first method of abstract class
Assert::same(
	['first', 'second'],
	array_keys(
		$parser->parse('<?php abstract class C { function first() {} abstract function none(); function second() {} }')->classes['C']->methods,
	),
);


// methods of anonymous class do not affect the outer method
$parsed = $parser->parse("<?php class C { function outer() {\nreturn new class { function inner() {\n} };\n}\nfunction next() {} }");
Assert::equal([
	'outer' => (object) ['start' => 1, 'end' => 4, 'visibility' => 'public'],
	'next' => (object) ['start' => 5, 'end' => 5, 'visibility' => 'public'],
], $parsed->classes['C']->methods);


// methods without body
$parsed = $parser->parse("<?php interface I { function a(); }\nclass C { function b() { if (1) {} } }\nif (1) { if (1) {} }");
Assert::equal(['a' => (object) ['start' => 1, 'end' => null, 'visibility' => 'public']], $parsed->interfaces['I']->methods);
Assert::equal(['b' => (object) ['start' => 2, 'end' => 2, 'visibility' => 'public']], $parsed->classes['C']->methods);
