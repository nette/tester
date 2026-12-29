<?php declare(strict_types=1);

/**
 * This file is part of the Nette Tester.
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Tester\CodeCoverage\Generators;

use Tester\Helpers;
use function count, strlen;


/**
 * Code coverage report generator.
 */
class HtmlGenerator extends AbstractGenerator
{
	private const Classes = [
		self::LineTested => 't', // tested
		self::LineUntested => 'u', // untested
		self::LineDead => 'dead', // dead code
	];

	/** @var list<object{name: string, file: string, lines: array<int, int>, coverage: int|float, total: int, covered: int, weight: int, class: string|null}> */
	private array $files = [];


	/**
	 * @param  string    $file  path to coverage.dat file
	 * @param  string[]  $sources  files/directories
	 */
	public function __construct(
		string $file,
		array $sources = [],
		private ?string $title = null,
		/** number of decimal digits in percentages */
		private int $precision = 0,
	) {
		if ($precision < 0 || $precision > 9) {
			throw new \InvalidArgumentException('Precision must be a number from 0 to 9.');
		}

		parent::__construct($file, $sources);
	}


	protected function renderSelf(): void
	{
		$this->setupHighlight();
		$this->parse();

		$title = $this->title;
		$classes = self::Classes;
		$files = $this->files;
		$precision = $this->precision;
		$coveredPercent = $this->getCoveredPercent();

		include __DIR__ . '/template.phtml';
	}


	private function setupHighlight(): void
	{
		ini_set('highlight.comment', 'hc');
		ini_set('highlight.default', 'hd');
		ini_set('highlight.html', 'hh');
		ini_set('highlight.keyword', 'hk');
		ini_set('highlight.string', 'hs');
	}


	private function parse(): void
	{
		if ($this->files !== []) {
			return;
		}

		$this->files = [];
		$commonSourcesPath = Helpers::findCommonDirectory($this->sources) . DIRECTORY_SEPARATOR;
		foreach ($this->getSourceIterator() as $entry) {
			$entry = (string) $entry;

			$coverage = $covered = $total = 0;
			$loaded = !empty($this->data[$entry]);
			$lines = [];
			if ($loaded) {
				$lines = $this->data[$entry];
				foreach ($lines as $flag) {
					if ($flag >= self::LineUntested) {
						$total++;
					}

					if ($flag >= self::LineTested) {
						$covered++;
					}
				}

				$coverage = $total ? round($covered * 100 / $total, $this->precision) : 100; // only dead code, nothing left uncovered
			}

			$weight = $loaded ? $total : self::countLines($entry);
			$this->totalSum += $weight;
			$this->coveredSum += $covered;

			$light = $total ? $total < 5 : count(file($entry) ?: []) < 50;
			$this->files[] = (object) [
				'name' => str_starts_with($entry, $commonSourcesPath) // target of symlink may be outside
					? substr($entry, strlen($commonSourcesPath))
					: $entry,
				'file' => $entry,
				'lines' => $lines,
				'coverage' => $coverage,
				'total' => $total,
				'covered' => $covered,
				'weight' => $weight,
				'class' => $light ? 'light' : ($loaded ? null : 'not-loaded'),
			];
		}
	}
}
