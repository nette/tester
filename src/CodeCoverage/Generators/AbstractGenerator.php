<?php declare(strict_types=1);

/**
 * This file is part of the Nette Tester.
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Tester\CodeCoverage\Generators;

use Tester\CodeCoverage\PhpParser;
use Tester\Helpers;
use function count, is_array;
use const ENT_DISALLOWED, ENT_QUOTES, ENT_SUBSTITUTE, ENT_XML1, FILE_IGNORE_NEW_LINES, FILE_SKIP_EMPTY_LINES;


/**
 * Base class for code coverage report generators.
 */
abstract class AbstractGenerator
{
	protected const
		LineDead = -2,
		LineTested = 1,
		LineUntested = -1;

	/** @var list<string>  file extensions to accept */
	public array $acceptFiles = ['php', 'phpt', 'phtml'];

	/** @var array<string, array<int, int>>  file path => line number => coverage count */
	protected array $data;

	/** @var string[]  source paths */
	protected array $sources;
	protected int $totalSum = 0;
	protected int $coveredSum = 0;

	/** @var list<string> */
	protected array $warnings = [];


	/**
	 * @param  string  $file  path to coverage.dat file
	 * @param  string[]  $sources  paths to covered source files or directories
	 */
	public function __construct(string $file, array $sources = [])
	{
		$data = @unserialize(Helpers::readFile($file)); // @ - unserialization may fail
		if (!is_array($data)) {
			throw new \Exception("Content of file '$file' is invalid.");
		}

		$this->data = array_filter($data, fn(string $path): bool => @is_file($path), ARRAY_FILTER_USE_KEY); // @ the path may be outside open_basedir

		if (!$sources) {
			$sources = $this->data === [] ? [] : [Helpers::findCommonDirectory(array_keys($this->data))];

		} else {
			foreach ($sources as $source) {
				if (!file_exists($source)) {
					throw new \Exception("File or directory '$source' is missing.");
				}
			}
		}

		$this->sources = array_map(fn(string $source): string => (string) realpath($source), $sources);
	}


	public function render(?string $file = null): void
	{
		$handle = $file ? @fopen($file, 'w') : STDOUT; // @ is escalated to exception
		if (!$handle) {
			throw new \Exception("Unable to write to file '$file'.");
		}

		ob_start(function (string $buffer) use ($handle) {
			fwrite($handle, $buffer);
			return '';
		}, 4096);
		try {
			$this->renderSelf();
		} catch (\Throwable $e) {
		}

		ob_end_flush();
		fclose($handle);

		if (isset($e)) {
			if ($file) {
				unlink($file);
			}

			throw $e;
		}
	}


	public function getCoveredPercent(): float
	{
		return $this->totalSum ? $this->coveredSum * 100 / $this->totalSum : 0;
	}


	/**
	 * Returns problems which did not prevent the report from being generated.
	 * @return list<string>
	 */
	public function getWarnings(): array
	{
		return $this->warnings;
	}


	/**
	 * Iterates over accepted files, each of them only once even if the sources overlap or contain symlinks.
	 */
	protected function getSourceIterator(): \Iterator
	{
		$files = [];
		foreach ($this->sources as $source) {
			$iterator = is_dir($source)
				? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source))
				: [new \SplFileInfo($source)];

			foreach ($iterator as $file) {
				if (
					$file->getBasename()[0] !== '.'  // . or .. or .gitignore
					&& in_array($file->getExtension(), $this->acceptFiles, true)
					&& (!$file->isLink() || @is_file((string) $file)) // @ - broken symlinks are skipped, target may be outside open_basedir
				) {
					$path = $file->getRealPath() ?: (string) $file;
					$files[$path] ??= new \SplFileInfo($path); // coverage data contain real paths
				}
			}
		}

		return new \ArrayIterator($files);
	}


	/**
	 * Replaces characters which are not allowed in XML, e.g. invalid UTF-8 in names of files and classes.
	 */
	protected static function sanitizeXml(string $s): string
	{
		return htmlspecialchars_decode(
			htmlspecialchars($s, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8'),
			ENT_QUOTES | ENT_XML1,
		);
	}


	/**
	 * Returns structure of the file and coverage of its lines, which are estimated for a never loaded file.
	 * @return array{\stdClass, array<int, int>}  [result of PhpParser::parse(), line number => coverage count]
	 */
	protected function analyzeFile(string $file): array
	{
		$source = Helpers::readFile($file);
		try {
			$code = @(new PhpParser)->parse($source); // @ - deprecations in the source are not our problem
			$untested = @self::estimateUntestedLines($source); // @ - deprecations in the source are not our problem
		} catch (\ParseError $e) { // e.g. file for a newer PHP version than the runner uses
			$this->warnings[] = "Classes and functions of file '$file' are not in the report: {$e->getMessage()} on line {$e->getLine()}.";
			$code = (object) [
				'linesOfCode' => max(1, substr_count($source, "\n")),
				'linesOfComments' => 0,
				'functions' => [],
				'classes' => [],
				'traits' => [],
			];
			$untested = [];
		}

		return [$code, empty($this->data[$file]) ? $untested : $this->data[$file]];
	}


	/**
	 * Estimates executable lines of a never loaded file, for which the coverage driver knows nothing.
	 * These are lines with code inside bodies of functions and with promoted properties, or the closing line of an empty body.
	 * @return array<int, int>  line number => LineUntested
	 */
	private static function estimateUntestedLines(string $code): array
	{
		$lines = [];
		$level = $parentheses = 0;
		$signature = $bodyLevel = null; // depth of parentheses around signature, level of body
		$hasParameters = $isEmpty = false;

		foreach (\PhpToken::tokenize($code, TOKEN_PARSE) as $token) {
			if ($token->isIgnorable()) {
				continue;

			} elseif ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
				$level++;
				if ($hasParameters && $parentheses === $signature) {
					$bodyLevel = $level;
					$signature = null;
				}
			} elseif ($token->is('}')) {
				if ($level === $bodyLevel) {
					$bodyLevel = null;
					if ($isEmpty) {
						$lines[$token->line] = self::LineUntested;
					}
				}

				$level--;

			} elseif ($bodyLevel !== null) {
				if (!$token->is(['(', ')', '[', ']', ',', ';', T_ELSE, T_TRY, T_FINALLY])) {
					$isEmpty = false;
					$lines[$token->line] = self::LineUntested;
				}
			} elseif ($token->is('(')) {
				$parentheses++;

			} elseif ($token->is(')')) {
				$parentheses--;
				$hasParameters = $hasParameters || $parentheses === $signature;

			} elseif ($signature === null) {
				if ($token->is(T_FUNCTION)) {
					$signature = $parentheses;
					$hasParameters = false;
					$isEmpty = true;
				}
			} elseif ($token->is(';') && $parentheses === $signature) { // import or method without body
				$signature = null;

			} elseif (
				$parentheses === $signature + 1
				&& !$token->is(T_STRING)
				&& preg_match('~^(public|protected|private|readonly|final)(\(set\))?$~Di', $token->text)
			) { // promoted property
				$isEmpty = false;
				$lines[$token->line] = self::LineUntested;
			}
		}

		return $lines;
	}


	/**
	 * Counts non-empty lines of a never loaded file.
	 */
	protected static function countLines(string $file): int
	{
		return count(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
	}


	/**
	 * @param string[] $files
	 * @deprecated
	 */
	protected static function getCommonFilesPath(array $files): string
	{
		return Helpers::findCommonDirectory($files);
	}


	abstract protected function renderSelf(): void;
}
