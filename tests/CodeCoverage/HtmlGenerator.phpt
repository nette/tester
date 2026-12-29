<?php declare(strict_types=1);

use Tester\{Assert, FileMock, Helpers};
use Tester\CodeCoverage\Generators\HtmlGenerator;

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/AbstractGenerator.php';
require __DIR__ . '/../../src/CodeCoverage/Generators/HtmlGenerator.php';


test('file containing only dead code', function () {
	$source = realpath(__DIR__ . '/fixtures.clover/Logger.php');
	$generator = new HtmlGenerator(FileMock::create(serialize([$source => [1 => -2, 2 => -2]])), [$source]);
	$generator->render($output = FileMock::create('', 'html'));

	Assert::contains('"coverage":100', file_get_contents($output));
});


test('report can be rendered repeatedly in one process', function () {
	$source = realpath(__DIR__ . '/fixtures.clover/Logger.php');
	foreach ([1, 2] as $i) {
		$generator = new HtmlGenerator(FileMock::create(serialize([$source => [19 => 1]])), [$source]);
		$generator->render($output = FileMock::create('', 'html'));
		Assert::contains('Logger.php', file_get_contents($output));
	}
});


test('line count does not depend on a trailing newline', function () {
	@mkdir(__DIR__ . '/output'); // @ - directory may already exist
	$dir = __DIR__ . '/output/line-count';
	@mkdir($dir); // @ - directory may already exist
	file_put_contents("$dir/with-newline.php", "<?php\necho 1;\n");
	file_put_contents("$dir/without-newline.php", "<?php\necho 1;");
	$dir = realpath($dir);

	$generator = new HtmlGenerator(FileMock::create(serialize(["$dir/with-newline.php" => [2 => 1]])), [$dir]);
	$generator->render($output = FileMock::create('', 'html'));

	preg_match('#let _files = (.+);\r?$#m', file_get_contents($output), $m);
	$lineCounts = array_column(json_decode($m[1], associative: true), 'lineCount', 'name');
	ksort($lineCounts);
	Assert::same(['with-newline.php' => 2, 'without-newline.php' => 2], $lineCounts);
});


test('source with invalid UTF-8', function () {
	@mkdir(__DIR__ . '/output'); // @ - directory may already exist
	file_put_contents($source = __DIR__ . '/output/invalid-utf8.php', "<?php\n// \xE9\n\$ok = 1;\n");
	$source = realpath($source);

	$generator = new HtmlGenerator(FileMock::create(serialize([$source => [3 => 1]])), [$source]);
	$generator->render($output = FileMock::create('', 'html'));

	preg_match('#let _files = (.+);\r?$#m', file_get_contents($output), $m);
	$file = json_decode($m[1])->F0;
	Assert::same('invalid-utf8.php', $file->name);
	Assert::contains("\u{FFFD}", $file->content);
	Assert::contains('$ok', $file->content);
});


test('name with invalid UTF-8', function () {
	@mkdir(__DIR__ . '/output'); // @ - directory may already exist
	mkdir($dir = __DIR__ . '/output/invalid-name-' . getmypid());
	register_shutdown_function(function () use ($dir): void {
		Helpers::purge($dir);
		rmdir($dir);
	});
	@mkdir($dir . "/sub\xE9"); // @ - may be unsupported by file system
	if (!in_array("sub\xE9", scandir($dir), true)) {
		return;
	}
	file_put_contents($dir . "/sub\xE9/a.php", "<?php\n");
	file_put_contents($dir . '/b.php', "<?php\n");

	$generator = new HtmlGenerator(FileMock::create(serialize([])), [$dir]);
	$generator->render($output = FileMock::create('', 'html'));
	preg_match('#let _directories = (.+);\r?$#m', file_get_contents($output), $m);
	$names = array_keys((array) json_decode($m[1])->files);
	sort($names);
	Assert::same(['b.php', "sub\u{FFFD}"], $names);
});


test('precision of percentages', function () {
	$source = realpath(__DIR__ . '/fixtures.clover/Logger.php');
	$data = serialize([$source => [19 => 1, 20 => 1, 26 => -1]]);

	foreach ([0 => ['67', 67], 2 => ['66.67', 66.67]] as $precision => [$total, $coverage]) {
		$generator = new HtmlGenerator(FileMock::create($data), [$source], precision: $precision);
		$generator->render($output = FileMock::create('', 'html'));

		$html = file_get_contents($output);
		Assert::contains("Code coverage $total&nbsp;%", $html);
		Assert::contains("let precision = $precision;", $html);
		preg_match('#let _files = (.+);\r?$#m', $html, $m);
		Assert::equal((float) $coverage, (float) json_decode($m[1])->F0->coverage);
	}

	$generator = new HtmlGenerator(FileMock::create($data), [$source]);
	$generator->render($output = FileMock::create('', 'html'));
	Assert::contains('Code coverage 67&nbsp;%', file_get_contents($output));

	$generator = new HtmlGenerator(FileMock::create($data), [$source], precision: 9);
	$generator->render($output = FileMock::create('', 'html'));
	Assert::contains('Code coverage 66.666666667&nbsp;%', file_get_contents($output));

	foreach ([-1, 10] as $precision) {
		Assert::exception(
			fn() => new HtmlGenerator(FileMock::create($data), [$source], precision: $precision),
			InvalidArgumentException::class,
			'Precision must be a number from 0 to 9.',
		);
	}
});
