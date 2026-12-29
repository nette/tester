<?php declare(strict_types=1);

/**
 * This file is part of the Nette Tester.
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Tester\CodeCoverage\Generators;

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
