<?php declare(strict_types=1);

/**
 * This file is part of the Nette Tester.
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Tester\CodeCoverage\Generators;

use DOMDocument;
use DOMElement;
use function count, extension_loaded;


class CloverXMLGenerator extends AbstractGenerator
{
	/** @var array<string, string>  metric name => XML attribute name */
	private static array $metricAttributesMap = [
		'packageCount' => 'packages',
		'fileCount' => 'files',
		'linesOfCode' => 'loc',
		'linesOfNonCommentedCode' => 'ncloc',
		'classCount' => 'classes',
		'methodCount' => 'methods',
		'coveredMethodCount' => 'coveredmethods',
		'statementCount' => 'statements',
		'coveredStatementCount' => 'coveredstatements',
		'elementCount' => 'elements',
		'coveredElementCount' => 'coveredelements',
		'conditionalCount' => 'conditionals',
		'coveredConditionalCount' => 'coveredconditionals',
	];


	public function __construct(string $file, array $sources = [])
	{
		if (!extension_loaded('dom') || !extension_loaded('tokenizer')) {
			throw new \LogicException('CloverXML generator requires DOM and Tokenizer extensions to be loaded.');
		}

		parent::__construct($file, $sources);
	}


	protected function renderSelf(): void
	{
		$time = (string) time();
		$this->warnings = [];

		$doc = new DOMDocument;
		$doc->formatOutput = true;

		$elCoverage = $doc->appendChild($doc->createElement('coverage'));
		$elCoverage->setAttribute('generated', $time);

		// TODO: @name
		$elProject = $elCoverage->appendChild($doc->createElement('project'));
		$elProject->setAttribute('timestamp', $time);
		$elProjectMetrics = $elProject->appendChild($doc->createElement('metrics'));

		$projectMetrics = (object) [
			'packageCount' => 0,
			'fileCount' => 0,
			'linesOfCode' => 0,
			'linesOfNonCommentedCode' => 0,
			'classCount' => 0,
			'methodCount' => 0,
			'coveredMethodCount' => 0,
			'statementCount' => 0,
			'coveredStatementCount' => 0,
			'elementCount' => 0,
			'coveredElementCount' => 0,
			'conditionalCount' => 0,
			'coveredConditionalCount' => 0,
		];

		foreach ($this->getSourceIterator() as $file) {
			$file = (string) $file;

			[$code, $coverageData] = $this->analyzeFile($file);
			$projectMetrics->fileCount++;

			// TODO: split to <package> by namespace?
			$elFile = $elProject->appendChild($doc->createElement('file'));
			$elFile->setAttribute('name', self::sanitizeXml($file));
			$elFileMetrics = $elFile->appendChild($doc->createElement('metrics'));

			$fileMetrics = (object) [
				'linesOfCode' => $code->linesOfCode,
				'linesOfNonCommentedCode' => $code->linesOfCode - $code->linesOfComments,
				'classCount' => count($code->classes) + count($code->traits),
				'methodCount' => 0,
				'coveredMethodCount' => 0,
				'statementCount' => 0,
				'coveredStatementCount' => 0,
				'elementCount' => 0,
				'coveredElementCount' => 0,
				'conditionalCount' => 0,
				'coveredConditionalCount' => 0,
			];

			foreach ([...$code->classes, ...$code->traits] as $name => $info) { // TODO: interfaces?
				$name = self::sanitizeXml($name);
				$elClass = $elFile->appendChild($doc->createElement('class'));
				if (($tmp = strrpos($name, '\\')) === false) {
					$elClass->setAttribute('name', $name);
				} else {
					$elClass->setAttribute('namespace', substr($name, 0, $tmp));
					$elClass->setAttribute('name', substr($name, $tmp + 1));
				}

				$elClassMetrics = $elClass->appendChild($doc->createElement('metrics'));
				$classMetrics = $this->calculateMethodMetrics($info->methods, $coverageData);
				self::setMetricAttributes($elClassMetrics, $classMetrics);
				self::appendMetrics($fileMetrics, $classMetrics);
			}

			// functions have no element of their own, they are part of the file metrics
			self::appendMetrics($fileMetrics, $this->calculateMethodMetrics($code->functions, $coverageData));

			// statements outside classes and functions are known only from the coverage data
			$statements = array_filter($coverageData, fn(int $count): bool => $count !== self::LineDead);
			$fileMetrics->statementCount = count($statements);
			$fileMetrics->coveredStatementCount = count(array_filter($statements, fn(int $count): bool => $count > 0));
			$fileMetrics->elementCount = $fileMetrics->methodCount + $fileMetrics->statementCount;
			$fileMetrics->coveredElementCount = $fileMetrics->coveredMethodCount + $fileMetrics->coveredStatementCount;

			self::setMetricAttributes($elFileMetrics, $fileMetrics);


			foreach ($statements as $line => $count) {
				// Line type can be 'method' but Xdebug does not report such lines as executed.
				$elLine = $elFile->appendChild($doc->createElement('line'));
				$elLine->setAttribute('num', (string) $line);
				$elLine->setAttribute('type', 'stmt');
				$elLine->setAttribute('count', (string) max(0, $count));
			}

			$this->totalSum += empty($this->data[$file]) ? self::countLines($file) : count($statements);
			$this->coveredSum += $fileMetrics->coveredStatementCount;

			self::appendMetrics($projectMetrics, $fileMetrics);
		}

		self::setMetricAttributes($elProjectMetrics, $projectMetrics);

		echo $doc->saveXML();
	}


	/**
	 * @param  array<string, \stdClass>  $methods  name => info about methods or functions
	 * @param  array<int, int>  $coverageData  line number => coverage count
	 */
	private function calculateMethodMetrics(array $methods, array $coverageData): \stdClass
	{
		$stats = (object) [
			'methodCount' => count($methods),
			'coveredMethodCount' => 0,
			'statementCount' => 0,
			'coveredStatementCount' => 0,
			'conditionalCount' => 0,
			'coveredConditionalCount' => 0,
			'elementCount' => null,
			'coveredElementCount' => null,
		];

		foreach ($methods as $methodInfo) {
			[$lineCount, $coveredLineCount] = $this->analyzeMethod($methodInfo, $coverageData);

			$stats->statementCount += $lineCount;
			$stats->coveredMethodCount += $lineCount === $coveredLineCount ? 1 : 0;
			$stats->coveredStatementCount += $coveredLineCount;
		}

		$stats->elementCount = $stats->methodCount + $stats->statementCount;
		$stats->coveredElementCount = $stats->coveredMethodCount + $stats->coveredStatementCount;

		return $stats;
	}


	/**
	 * @param  array<int, int>  $coverageData  line number => coverage count
	 * @return array{int, int}   [line count, covered line count]
	 */
	private static function analyzeMethod(\stdClass $info, array $coverageData): array
	{
		$count = 0;
		$coveredCount = 0;

		for ($i = $info->start; $i <= $info->end; $i++) {
			if (isset($coverageData[$i]) && $coverageData[$i] !== self::LineDead) {
				$count++;
				if ($coverageData[$i] > 0) {
					$coveredCount++;
				}
			}
		}

		return [$count, $coveredCount];
	}


	private static function appendMetrics(\stdClass $summary, \stdClass $add): void
	{
		foreach (get_object_vars($add) as $name => $value) {
			$summary->{$name} += $value;
		}
	}


	private static function setMetricAttributes(DOMElement $element, \stdClass $metrics): void
	{
		foreach (get_object_vars($metrics) as $name => $value) {
			$element->setAttribute(self::$metricAttributesMap[$name], (string) $value);
		}
	}
}
