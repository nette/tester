<?php declare(strict_types=1);

/**
 * @phpExtension dom, simplexml, tokenizer
 */

use Tester\{Assert, FileMock};
use Tester\CodeCoverage\Generators\{CloverXMLGenerator, CoberturaXMLGenerator};

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/CodeCoverage/PhpParser.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/AbstractGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/CloverXMLGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/CoberturaXMLGenerator.php';


@mkdir(__DIR__ . '/output'); // @ - directory may already exist
@mkdir(__DIR__ . '/output/cobertura'); // @ - directory may already exist
@mkdir(__DIR__ . '/output/cobertura/inner'); // @ - directory may already exist
$dir = realpath(__DIR__ . '/output/cobertura');
$loaded = $dir . DIRECTORY_SEPARATOR . 'loaded.php';
$neverLoaded = $dir . DIRECTORY_SEPARATOR . 'inner' . DIRECTORY_SEPARATOR . 'neverLoaded.php';
file_put_contents($loaded, <<<'XX'
	<?php
	namespace App;

	function helper()
	{
		return 1;
	}

	abstract class Service
	{
		abstract function none();

		function run()
		{
			$a = 1;
			return $a;
			$dead = 1;
		}

		function skipped()
		{
			return 1;
		}
	}

	trait Tool
	{
		function use()
		{
			return 1;
		}
	}

	echo helper();
	XX);
file_put_contents($neverLoaded, <<<'XX'
	<?php
	class NeverLoaded
	{
		function a()
		{
			return 1;
		}
	}
	XX);

$data = serialize([$loaded => [31 => 1, 6 => 2, 15 => 1, 16 => 1, 17 => -2, 22 => -1, 30 => -1, 34 => 1]]);


function render(string $data, array $sources): SimpleXMLElement
{
	$generator = new CoberturaXMLGenerator(FileMock::create($data), $sources);
	$generator->render($output = FileMock::create('', 'xml'));
	return simplexml_load_file($output);
}


function lines(SimpleXMLElement $el): array
{
	$res = [];
	foreach ($el->lines->line as $line) {
		$res[(int) $line['number']] = (int) $line['hits'];
	}
	return $res;
}


test('structure', function () use ($data, $dir) {
	$xml = render($data, [$dir]);
	Assert::same($dir . DIRECTORY_SEPARATOR, (string) $xml->sources->source);
	Assert::same(['.', 'inner'], array_map(strval(...), $xml->xpath('//package/@name')));
	Assert::same(
		[
			['App\Service', 'loaded.php'],
			['App\Tool', 'loaded.php'],
			['loaded.php', 'loaded.php'],
			['NeverLoaded', 'inner/neverLoaded.php'],
		],
		array_map(fn($el) => [(string) $el['name'], (string) $el['filename']], $xml->xpath('//class')),
	);
	Assert::same(
		['run', 'skipped', 'use', 'App\helper', 'a'],
		array_map(strval(...), $xml->xpath('//method/@name')),
	);
});


test('lines', function () use ($data, $dir) {
	$xml = render($data, [$dir]);
	[$service, $tool, $rest, $neverLoaded] = $xml->xpath('//class');
	Assert::same([15 => 1, 16 => 1, 22 => 0], lines($service));
	Assert::same([15 => 1, 16 => 1], lines($service->methods->method[0]));
	Assert::same([22 => 0], lines($service->methods->method[1]));
	Assert::same([30 => 0, 31 => 1], lines($tool));
	Assert::same([6 => 2, 34 => 1], lines($rest));
	Assert::same([6 => 0], lines($neverLoaded)); // estimated
});


test('metrics', function () use ($data, $dir) {
	$xml = render($data, [$dir]);
	Assert::same(['5', '8'], [(string) $xml['lines-covered'], (string) $xml['lines-valid']]);
	Assert::same('0.6250', (string) $xml['line-rate']);
	Assert::same(['0.7142', '0.0000'], array_map(strval(...), $xml->xpath('//package/@line-rate')));
	Assert::same(['0.6666', '0.5000', '1.0000', '0.0000'], array_map(strval(...), $xml->xpath('//class/@line-rate')));
	Assert::same(['1.0000', '0.0000', '0.5000', '1.0000', '0.0000'], array_map(strval(...), $xml->xpath('//method/@line-rate')));
});


test('attributes required by DTD', function () use ($data, $dir) {
	$xml = render($data, [$dir]);
	$rates = ['line-rate', 'branch-rate', 'complexity'];
	foreach ([
		'/coverage' => [...$rates, 'lines-covered', 'lines-valid', 'branches-covered', 'branches-valid', 'version', 'timestamp'],
		'//package' => ['name', ...$rates],
		'//class' => ['name', 'filename', ...$rates],
		'//method' => ['name', 'signature', ...$rates],
		'//line' => ['number', 'hits'],
	] as $path => $expected) {
		foreach ($xml->xpath($path) as $el) {
			Assert::same($expected, array_keys(current((array) $el->attributes())), $path);
		}
	}
	Assert::true(abs(time() - (int) $xml['timestamp']) < 60); // in seconds
});


test('packages', function () {
	@mkdir(__DIR__ . '/output'); // @ - directory may already exist
	$dir = __DIR__ . '/output/cobertura-packages-' . getmypid();
	mkdir($dir . '/migrations/2024', recursive: true);
	$dir = realpath($dir);
	$files = [
		$dir . DIRECTORY_SEPARATOR . 'index.php',
		$dir . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . 'functions.php',
		$dir . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '2024' . DIRECTORY_SEPARATOR . 'init.php',
	];
	foreach ($files as $file) {
		file_put_contents($file, "<?php\necho 1;\n");
	}
	$data = serialize(array_fill_keys($files, [2 => 1]));
	$xml = render($data, array_reverse($files)); // order of sources does not matter
	$numeric = render($data, [$dir . DIRECTORY_SEPARATOR . 'migrations']);

	array_map(unlink(...), $files);
	rmdir($dir . '/migrations/2024');
	rmdir($dir . '/migrations');
	rmdir($dir);

	Assert::same(['.', 'migrations', 'migrations/2024'], array_map(strval(...), $xml->xpath('//package/@name')));
	Assert::same(
		[
			['index.php', 'index.php'],
			['functions.php', 'migrations/functions.php'],
			['init.php', 'migrations/2024/init.php'],
		],
		array_map(fn($el) => [(string) $el['name'], (string) $el['filename']], $xml->xpath('//class')),
	);
	Assert::same(['.', '2024'], array_map(strval(...), $numeric->xpath('//package/@name')));
});


test('percentage is the same as in Clover, also when rendered repeatedly', function () use ($data, $dir) {
	$clover = new CloverXMLGenerator(FileMock::create($data), [$dir]);
	$clover->render(FileMock::create('', 'xml'));
	$cobertura = new CoberturaXMLGenerator(FileMock::create($data), [$dir]);
	foreach ([1, 2] as $i) {
		$cobertura->render(FileMock::create('', 'xml'));
		Assert::same($clover->getCoveredPercent(), $cobertura->getCoveredPercent());
	}
});


test('code without coverage data', function () use ($dir, $loaded, $neverLoaded) {
	$xml = render(serialize([$loaded => [34 => 1, 15 => 1, 6 => 1]]), [$loaded]);
	Assert::same(['App\Service', 'App\Tool', 'loaded.php'], array_map(strval(...), $xml->xpath('//class/@name')));
	Assert::same(['run', 'App\helper'], array_map(strval(...), $xml->xpath('//method/@name')));
	[$service, $tool, $rest] = $xml->xpath('//class');
	Assert::same([15 => 1], lines($service));
	Assert::same([], lines($tool));
	Assert::same([6 => 1, 34 => 1], lines($rest)); // sorted

	$xml = render(serialize([$neverLoaded => []]), [$neverLoaded]);
	Assert::same([6 => 0], lines($xml->xpath('//class')[0])); // estimated
});


test('single file, no data', function () use ($data, $dir, $loaded) {
	$xml = render($data, [$loaded]);
	Assert::same($dir . DIRECTORY_SEPARATOR, (string) $xml->sources->source);
	Assert::same('loaded.php', (string) $xml->xpath('//class')[0]['filename']);

	$xml = render(serialize([]), []);
	Assert::same(['0', '0.0000'], [(string) $xml['lines-valid'], (string) $xml['line-rate']]);
	Assert::count(0, $xml->xpath('//package'));
});


test('file which cannot be parsed', function () {
	$file = __DIR__ . '/output/cobertura-invalid-' . getmypid() . '.php';
	file_put_contents($file, "<?php\necho 1;\nclass {");
	$file = realpath($file);
	$generator = new CoberturaXMLGenerator(FileMock::create(serialize([$file => [2 => 1]])), [$file]);
	foreach ([1, 2] as $i) { // warnings are not duplicated
		$generator->render($output = FileMock::create('', 'xml'));
		Assert::count(1, $generator->getWarnings());
	}
	(new CloverXMLGenerator(FileMock::create(serialize([])), [$file]))->render($clover = FileMock::create('', 'xml'));
	unlink($file);
	Assert::same('2', (string) simplexml_load_file($clover)->project->file->metrics['loc']); // lines are counted anyway
	Assert::same([2 => 1], lines(simplexml_load_file($output)->xpath('//class')[0]));
});


test('every line is reported once', function () {
	$file = __DIR__ . '/output/cobertura-lines.php';
	file_put_contents($file, <<<'XX'
		<?php
		class A { function a() { return 1; } } class B { function b() { return 1; } }
		class Outer
		{
			function a()
			{
				return new class {
					function inner()
					{
						return 1;
					}
				};
			}
		}
		XX);
	$file = realpath($file);
	$lines = [2 => 1, 7 => 1, 10 => -1, 12 => 1];
	$xml = render(serialize([$file => $lines]), [$file]);
	$found = [];
	foreach ($xml->xpath('//class/lines/line') as $line) {
		$found[] = (int) $line['number'];
	}
	sort($found);
	Assert::same(array_keys($lines), $found);
	Assert::same(['A', 'B', 'Outer'], array_map(strval(...), $xml->xpath('//class/@name')));
});


test('names not allowed in XML', function () {
	$file = __DIR__ . '/output/cobertura-names.php';
	file_put_contents($file, "<?php\nclass Name\xE9\n{\n\tfunction method\xE9() { return 1; }\n}\n");
	$xml = render(serialize([]), [realpath($file)]);
	Assert::same("Name\u{FFFD}", (string) $xml->xpath('//class/@name')[0]);
	Assert::same("method\u{FFFD}", (string) $xml->xpath('//method/@name')[0]);
});


test('paths not allowed in XML', function () {
	$base = realpath(__DIR__ . '/output') . DIRECTORY_SEPARATOR . 'cobertura-paths-' . getmypid();
	$file = $base . "\xE9/inner\xE9/file\xE9.php";
	if (!@mkdir(dirname($file), recursive: true) || !@file_put_contents($file, "<?php\necho 1;\n")) { // @ - may be unsupported by file system
		@rmdir(dirname($file)); // @ - may not exist
		@rmdir(dirname($file, 2)); // @ - may not exist
		return;
	}
	$data = serialize([realpath($file) => [2 => 1]]);
	$xml = render($data, [dirname($file, 2)]);
	(new CloverXMLGenerator(FileMock::create($data), [$file]))->render($clover = FileMock::create('', 'xml'));
	unlink($file);
	rmdir(dirname($file));
	rmdir(dirname($file, 2));

	Assert::same("$base\u{FFFD}" . DIRECTORY_SEPARATOR, (string) $xml->sources->source);
	Assert::same("inner\u{FFFD}", (string) $xml->xpath('//package/@name')[0]);
	Assert::same("file\u{FFFD}.php", (string) $xml->xpath('//class/@name')[0]);
	Assert::same("inner\u{FFFD}/file\u{FFFD}.php", (string) $xml->xpath('//class/@filename')[0]);
	Assert::same("$base\u{FFFD}/inner\u{FFFD}/file\u{FFFD}.php", (string) simplexml_load_file($clover)->project->file['name']);
});


test('file outside of sources', function () use ($data, $loaded) {
	@mkdir(__DIR__ . '/output/cobertura-symlinks'); // @ - directory may already exist
	$dir = realpath(__DIR__ . '/output/cobertura-symlinks');
	@unlink($link = $dir . DIRECTORY_SEPARATOR . 'link.php'); // @ - may not exist
	if (!@symlink($loaded, $link)) { // @ - may be unsupported
		return;
	}

	$xml = render($data, [$dir]);
	Assert::same(str_replace(DIRECTORY_SEPARATOR, '/', $loaded), (string) $xml->xpath('//class/@filename')[0]);
});
