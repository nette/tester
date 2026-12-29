<?php declare(strict_types=1);

/**
 * This file is part of the Nette Tester.
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Tester\CodeCoverage\Generators;

use DOMDocument;
use DOMElement;
use DOMImplementation;
use Tester\{Environment, Helpers};
use function count, extension_loaded, strlen;


/**
 * Generates code coverage report in Cobertura XML format, which is supported e.g. by GitLab.
 */
class CoberturaXMLGenerator extends AbstractGenerator
{
	private DOMDocument $doc;


	public function __construct(string $file, array $sources = [])
	{
		if (!extension_loaded('dom') || !extension_loaded('tokenizer')) {
			throw new \LogicException('CoberturaXML generator requires DOM and Tokenizer extensions to be loaded.');
		}

		parent::__construct($file, $sources);
	}


	protected function renderSelf(): void
	{
		$this->warnings = [];
		$this->totalSum = $this->coveredSum = 0;

		$dom = new DOMImplementation;
		$this->doc = $doc = $dom->createDocument(
			doctype: $dom->createDocumentType('coverage', '', 'http://cobertura.sourceforge.net/xml/coverage-04.dtd'),
		);
		$doc->encoding = 'UTF-8';
		$doc->formatOutput = true;

		$root = rtrim(Helpers::findCommonDirectory($this->sources), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		$elCoverage = $doc->appendChild($doc->createElement('coverage'));
		$elCoverage->appendChild($doc->createElement('sources'))
			->appendChild($doc->createElement('source'))
			->appendChild($doc->createTextNode(self::sanitizeXml($root)));
		$elPackages = $elCoverage->appendChild($doc->createElement('packages'));

		$packages = $all = [];
		foreach ($this->getSourceIterator() as $file) {
			$file = (string) $file;
			[$code, $lines] = $this->analyzeFile($file);
			$lines = array_filter($lines, fn(int $count): bool => $count !== self::LineDead);
			ksort($lines);

			$this->totalSum += empty($this->data[$file]) ? self::countLines($file) : count($lines);
			$this->coveredSum += self::countCovered($lines);
			array_push($all, ...$lines);

			$name = str_starts_with($file, $root) // target of symlink may be outside
				? substr($file, strlen($root))
				: $file;
			$name = str_replace(DIRECTORY_SEPARATOR, '/', $name);
			$package = dirname($name);
			$packages[$package] ??= ['lines' => [], 'classes' => $doc->createElement('classes')];
			array_push($packages[$package]['lines'], ...$lines);

			foreach ([...$code->classes, ...$code->traits] as $class => $info) {
				$classLines = self::filterLines($lines, $info);
				$lines = array_diff_key($lines, $classLines); // every line belongs to one class only
				$packages[$package]['classes']->appendChild($this->createClass($class, $name, $info->methods, $classLines));
			}

			if ($lines) { // code outside classes
				$packages[$package]['classes']->appendChild($this->createClass(basename($name), $name, $code->functions, $lines));
			}
		}

		ksort($packages);
		foreach ($packages as $name => ['lines' => $lines, 'classes' => $elClasses]) {
			$elPackage = $elPackages->appendChild($doc->createElement('package'));
			$elPackage->setAttribute('name', self::sanitizeXml((string) $name));
			self::setRates($elPackage, $lines);
			$elPackage->appendChild($elClasses);
		}

		self::setRates($elCoverage, $all);
		foreach ([
			'lines-covered' => self::countCovered($all),
			'lines-valid' => count($all),
			'branches-covered' => 0,
			'branches-valid' => 0,
			'version' => 'Nette Tester ' . Environment::Version,
			'timestamp' => time(),
		] as $name => $value) {
			$elCoverage->setAttribute($name, (string) $value);
		}

		echo $doc->saveXML();
	}


	/**
	 * @param  array<string, \stdClass>  $methods  name => info about methods or functions
	 * @param  array<int, int>  $lines  line number => coverage count
	 */
	private function createClass(string $name, string $file, array $methods, array $lines): DOMElement
	{
		$elClass = $this->doc->createElement('class');
		$elClass->setAttribute('name', self::sanitizeXml($name));
		$elClass->setAttribute('filename', self::sanitizeXml($file));
		self::setRates($elClass, $lines);

		$elMethods = $elClass->appendChild($this->doc->createElement('methods'));
		foreach ($methods as $method => $info) {
			$methodLines = self::filterLines($lines, $info);
			if ($methodLines) { // it has executable lines
				$elMethod = $elMethods->appendChild($this->doc->createElement('method'));
				$elMethod->setAttribute('name', self::sanitizeXml((string) $method));
				$elMethod->setAttribute('signature', '');
				self::setRates($elMethod, $methodLines);
				$elMethod->appendChild($this->createLines($methodLines));
			}
		}

		$elClass->appendChild($this->createLines($lines));
		return $elClass;
	}


	/** @param  array<int, int>  $lines  line number => coverage count */
	private function createLines(array $lines): DOMElement
	{
		$elLines = $this->doc->createElement('lines');
		foreach ($lines as $line => $count) {
			$elLine = $elLines->appendChild($this->doc->createElement('line'));
			$elLine->setAttribute('number', (string) $line);
			$elLine->setAttribute('hits', (string) max(0, $count));
		}

		return $elLines;
	}


	/** @param  array<int, int>  $lines  coverage counts */
	private static function setRates(DOMElement $element, array $lines): void
	{
		$rate = $lines ? intdiv(self::countCovered($lines) * 10_000, count($lines)) / 10_000 : 0; // rounded down, so 1 means everything
		$element->setAttribute('line-rate', number_format($rate, 4, '.', ''));
		$element->setAttribute('branch-rate', '0');
		$element->setAttribute('complexity', '0');
	}


	/** @param  array<int, int>  $lines  coverage counts */
	private static function countCovered(array $lines): int
	{
		return count(array_filter($lines, fn(int $count): bool => $count > 0));
	}


	/**
	 * @param  array<int, int>  $lines  line number => coverage count
	 * @return array<int, int>
	 */
	private static function filterLines(array $lines, \stdClass $info): array
	{
		$res = [];
		for ($line = $info->start; $line <= $info->end; $line++) {
			if (isset($lines[$line])) {
				$res[$line] = $lines[$line];
			}
		}

		return $res;
	}
}
