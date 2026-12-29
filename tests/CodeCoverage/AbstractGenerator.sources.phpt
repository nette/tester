<?php declare(strict_types=1);

use Tester\{Assert, FileMock};
use Tester\CodeCoverage\Generators\{CloverXMLGenerator, HtmlGenerator};

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/CodeCoverage/PhpParser.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/AbstractGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/CloverXMLGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/HtmlGenerator.php';


@mkdir(__DIR__ . '/output'); // @ - directory may already exist
@mkdir(__DIR__ . '/output/sources'); // @ - directory may already exist
@mkdir(__DIR__ . '/output/sources/inner'); // @ - directory may already exist
$dir = realpath(__DIR__ . '/output/sources');
$loaded = $dir . DIRECTORY_SEPARATOR . 'loaded.php';
$neverLoaded = $dir . DIRECTORY_SEPARATOR . 'inner' . DIRECTORY_SEPARATOR . 'neverLoaded.php';
file_put_contents($loaded, "<?php\necho 1;\necho 2;\n");
file_put_contents($neverLoaded, "<?php\n\n\necho 3;\n\n"); // 2 non-empty lines
$data = serialize([$loaded => [2 => 1, 3 => 1]]);


test('non-empty lines of never loaded file are counted', function () use ($data, $dir) {
	foreach ([CloverXMLGenerator::class, HtmlGenerator::class] as $class) {
		$generator = new $class(FileMock::create($data), [$dir]);
		$generator->render(FileMock::create());
		Assert::same(50.0, (float) $generator->getCoveredPercent(), $class);
	}
});


test('nothing is reported when there are neither data nor sources', function () {
	$generator = new CloverXMLGenerator(FileMock::create(serialize([])));
	$generator->render($output = FileMock::create('', 'xml'));
	Assert::count(0, simplexml_load_file($output)->xpath('//file'));
	Assert::same(0.0, (float) $generator->getCoveredPercent());

	$generator = new HtmlGenerator(FileMock::create(serialize([])));
	$generator->render($output = FileMock::create('', 'html'));
	Assert::contains('in 0 files', file_get_contents($output));
});


test('directory of loaded files is reported when there are no sources', function () use ($data, $loaded, $neverLoaded) {
	$generator = new CloverXMLGenerator(FileMock::create($data));
	$generator->render($output = FileMock::create('', 'xml'));
	$names = array_map(fn($file) => (string) $file['name'], simplexml_load_file($output)->xpath('//file'));
	sort($names);
	Assert::same([$neverLoaded, $loaded], $names);
});


test('directories in HTML report are weighted by lines', function () use ($data, $dir) {
	$generator = new HtmlGenerator(FileMock::create($data), [$dir]);
	$generator->render($output = FileMock::create('', 'html'));
	preg_match('#let _directories = (.+);\r?$#m', file_get_contents($output), $m);
	$directory = json_decode($m[1])->files->inner;
	Assert::same([0, 2], [$directory->covered, $directory->weight]);
});


test('weight of directory in HTML report is a sum of its files', function () {
	mkdir(($dir = __DIR__ . '/output/sources-weight-' . getmypid()) . '/outer/inner', recursive: true);
	$dir = realpath($dir) . DIRECTORY_SEPARATOR;
	$data = [];
	foreach ([
		'big.php' => [2 => 1, 3 => 1, 4 => 1, 5 => -1, 6 => -2],
		'small.php' => [2 => -1],
		'inner' . DIRECTORY_SEPARATOR . 'nested.php' => [2 => 1, 3 => -1],
		'neverLoaded.php' => null,
	] as $name => $lines) {
		file_put_contents($file = $dir . 'outer' . DIRECTORY_SEPARATOR . $name, "<?php\n\necho 1;\n"); // 2 non-empty lines
		$data[$file] = $lines;
	}

	$generator = new HtmlGenerator(FileMock::create(serialize(array_filter($data))), [$dir]);
	$generator->render($output = FileMock::create('', 'html'));
	preg_match('#let _directories = (.+);\r?$#m', file_get_contents($output), $m);
	$outer = json_decode($m[1])->files->outer;
	Assert::same([4, 9], [$outer->covered, $outer->weight]);
	Assert::same([1, 2], [$outer->files->inner->covered, $outer->files->inner->weight]);
	Assert::same('44', (string) round($generator->getCoveredPercent()));
	Tester\Helpers::purge($dir);
	rmdir($dir);
});


test('files of overlapping sources are reported once', function () use ($data, $dir, $loaded) {
	$sources = [$dir, dirname($loaded) . DIRECTORY_SEPARATOR . 'inner', $loaded, $dir];

	$generator = new CloverXMLGenerator(FileMock::create($data), $sources);
	foreach ([1, 2] as $i) { // repeated rendering is not affected
		$generator->render($output = FileMock::create('', 'xml'));
		$project = simplexml_load_file($output)->project;
		Assert::count(2, $project->file);
		Assert::same('2', (string) $project->metrics['files']);
		Assert::same(50.0, (float) $generator->getCoveredPercent());
	}

	$generator = new HtmlGenerator(FileMock::create($data), $sources);
	$generator->render($output = FileMock::create('', 'html'));
	Assert::contains('in 2 files', file_get_contents($output));
	Assert::same(50.0, (float) $generator->getCoveredPercent());
});


test('only accepted files are reported', function () {
	mkdir($dir = __DIR__ . '/output/sources-accepted-' . getmypid());
	$dir = realpath($dir) . DIRECTORY_SEPARATOR;
	foreach (['a.php', 'b.phtml', 'c.inc', '.hidden.php', 'readme.md'] as $name) {
		file_put_contents($dir . $name, "<?php\n");
	}

	$getNames = function (array $sources, ?array $acceptFiles = null): array {
		$generator = new CloverXMLGenerator(FileMock::create(serialize([])), $sources);
		$generator->acceptFiles = $acceptFiles ?? $generator->acceptFiles;
		$generator->render($output = FileMock::create('', 'xml'));
		$names = array_map(fn($file) => basename((string) $file['name']), simplexml_load_file($output)->xpath('//file'));
		sort($names);
		return $names;
	};

	Assert::same(['a.php', 'b.phtml'], $getNames([$dir]));
	Assert::same(['a.php'], $getNames([$dir . 'a.php', $dir . 'c.inc', $dir . '.hidden.php']));
	Assert::same(['c.inc'], $getNames([$dir], ['inc']));
	Tester\Helpers::purge($dir);
	rmdir($dir);
});


test('file iterator can be used repeatedly', function () use ($data, $dir) {
	$files = Assert::with(new CloverXMLGenerator(FileMock::create($data), [$dir, $dir]), fn() => $this->getSourceIterator());
	Assert::same(2, iterator_count($files));
	Assert::same(2, iterator_count($files));
});


test('symlinks', function () use ($loaded) {
	mkdir($dir = __DIR__ . '/output/sources-symlinks-' . getmypid());
	$dir = realpath($dir);
	register_shutdown_function(function () use ($dir): void {
		foreach (glob("$dir/*.php") as $link) {
			@unlink($link) || rmdir($link); // @ - Windows removes symlinks to directories by rmdir()
		}
		rmdir($dir);
	});
	file_put_contents($target = $dir . DIRECTORY_SEPARATOR . 'target.php', "<?php\necho 1;\n");
	foreach ([
		'alias.php' => $target,
		'outside.php' => $loaded,
		'broken.php' => $dir . '/missing.php',
		'directory.php' => dirname($loaded),
	] as $name => $path) {
		if (!@symlink($path, $dir . DIRECTORY_SEPARATOR . $name)) { // @ - may be unsupported
			return;
		}
	}

	// coverage data contain real paths
	$data = serialize([$target => [2 => 1], $loaded => [2 => 1, 3 => -1]]);
	$generator = new CloverXMLGenerator(FileMock::create($data), [$dir]);
	$generator->render($output = FileMock::create('', 'xml'));
	$names = array_map(fn($file) => (string) $file['name'], simplexml_load_file($output)->xpath('//file'));
	sort($names);
	$expected = [$target, $loaded];
	sort($expected);
	Assert::same($expected, $names);
	Assert::same('67', (string) round($generator->getCoveredPercent()));

	$generator = new HtmlGenerator(FileMock::create($data), [$dir]);
	$generator->render($output = FileMock::create('', 'html'));
	Assert::contains('in 2 files', file_get_contents($output));
	Assert::same('67', (string) round($generator->getCoveredPercent()));

	// target outside the sources has full path
	preg_match('#let _files = (.+);\r?$#m', file_get_contents($output), $m);
	$names = array_column((array) json_decode($m[1]), 'name');
	sort($names);
	$expected = ['target.php', $loaded];
	sort($expected);
	Assert::same($expected, $names);
});


test('names of files in HTML report', function () {
	$dir = __DIR__ . '/output/sources-names';
	@mkdir($dir); // @ - directory may already exist
	$dir = realpath($dir) . DIRECTORY_SEPARATOR;
	$nested = 'nested' . $dir; // contains path of the source directory
	@mkdir($dir . $nested, recursive: true); // @ - directory may already exist or path may be invalid
	if (!is_dir($dir . $nested)) {
		return;
	}
	file_put_contents($dir . $nested . 'a.php', "<?php\n");
	file_put_contents($dir . 'b.php', "<?php\n");

	$generator = new HtmlGenerator(FileMock::create(serialize([])), [$dir]);
	$generator->render($output = FileMock::create('', 'html'));
	preg_match('#let _files = (.+);\r?$#m', file_get_contents($output), $m);
	$names = array_column((array) json_decode($m[1]), 'name');
	sort($names);
	Assert::same(['b.php', $nested . 'a.php'], $names);
});


test('file which cannot be parsed', function () {
	@mkdir(__DIR__ . '/output/sources-invalid'); // @ - directory may already exist
	$dir = realpath(__DIR__ . '/output/sources-invalid');
	file_put_contents($file = $dir . DIRECTORY_SEPARATOR . 'invalid.php', "<?php\necho 1;\necho 2;\nclass {");

	foreach ([
		'loaded' => [[$file => [2 => 1, 3 => -1]], 50.0, ['1', '0']], // by a newer PHP than the runner uses
		'never loaded' => [[], 0.0, []],
	] as $title => [$data, $percent, $counts]) {
		$generator = new CloverXMLGenerator(FileMock::create(serialize($data)), [$dir]);
		Assert::same([], $generator->getWarnings());
		foreach ([1, 2] as $i) { // warnings are not duplicated
			$generator->render($output = FileMock::create('', 'xml'));
			Assert::count(1, $generator->getWarnings());
		}

		Assert::match(
			"Classes and functions of file '$file' are not in the report: syntax error, %a% on line 4.",
			$generator->getWarnings()[0],
		);
		$el = simplexml_load_file($output)->project->file;
		Assert::same($file, (string) $el['name']);
		Assert::same(['3', '3'], [(string) $el->metrics['loc'], (string) $el->metrics['ncloc']], $title);
		Assert::same($counts, array_map(fn($line) => (string) $line['count'], $el->xpath('line')), $title);
		Assert::same($percent, (float) $generator->getCoveredPercent(), $title);

		$generator = new HtmlGenerator(FileMock::create(serialize($data)), [$dir]);
		$generator->render(FileMock::create());
		Assert::same($percent, (float) $generator->getCoveredPercent(), $title);
	}
});


test('deprecations in sources do not break the report', function () {
	@mkdir(__DIR__ . '/output/sources-deprecated'); // @ - directory may already exist
	$dir = realpath(__DIR__ . '/output/sources-deprecated');
	file_put_contents($dir . DIRECTORY_SEPARATOR . 'deprecated.php', "<?php\n\$a = (integer) '1';\n\$b = \"\\777\";\n");

	set_error_handler(function (int $severity, string $message) {
		if (error_reporting() & $severity) {
			throw new ErrorException($message, 0, $severity);
		}
		return false;
	});
	$generator = new CloverXMLGenerator(FileMock::create(serialize([])), [$dir]);
	$generator->render($output = FileMock::create('', 'xml'));
	restore_error_handler();

	Assert::same([], $generator->getWarnings());
	Assert::count(1, simplexml_load_file($output)->project->file);
});


test('names not allowed in XML', function () {
	@mkdir(__DIR__ . '/output/sources-xml'); // @ - directory may already exist
	$dir = realpath(__DIR__ . '/output/sources-xml');
	file_put_contents($dir . DIRECTORY_SEPARATOR . 'name.php', "<?php\nclass Name\xE9 {}\nclass Příliš {}\nclass Name\u{FFFE} {}\n");
	@file_put_contents($dir . DIRECTORY_SEPARATOR . "file\xE9.php", "<?php\n"); // @ - may be unsupported by file system

	$generator = new CloverXMLGenerator(FileMock::create(serialize([])), [$dir]);
	$generator->render($output = FileMock::create('', 'xml'));
	$names = array_map(strval(...), simplexml_load_file($output)->xpath('//class/@name'));
	Assert::same(["Name\u{FFFD}", 'Příliš', "Name\u{FFFD}"], $names);

	if (is_file($dir . DIRECTORY_SEPARATOR . "file\xE9.php")) {
		$names = array_map(fn($file) => basename((string) $file['name']), simplexml_load_file($output)->xpath('//file'));
		sort($names);
		Assert::same(["file\u{FFFD}.php", 'name.php'], $names);
	}
});


test('names with special characters of XML', function () {
	mkdir($dir = __DIR__ . '/output/sources-entities-' . getmypid());
	$dir = realpath($dir);
	file_put_contents($file = $dir . DIRECTORY_SEPARATOR . "O'Neil & Příliš &amp;.php", "<?php\n");

	$generator = new CloverXMLGenerator(FileMock::create(serialize([])), [$dir]);
	$generator->render($output = FileMock::create('', 'xml'));
	Assert::same($file, (string) simplexml_load_file($output)->project->file['name']);
	Tester\Helpers::purge($dir);
	rmdir($dir);
});
