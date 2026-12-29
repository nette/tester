<?php declare(strict_types=1);

/**
 * This file is part of the Nette Tester.
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Tester\Runner;

use Tester\{Ansi, CodeCoverage, Dumper, Environment, Helpers};
use function count, function_exists, in_array, ini_get, is_array;
use const PHP_SAPI;


/**
 * Parses CLI options, configures the runner, and executes the test suite.
 */
class CliTester
{
	/** @var array<string, mixed>  parsed command-line options */
	private array $options;
	private PhpInterpreter $interpreter;
	private bool $debugMode = true;
	private ?string $stdoutFormat = null;


	public function run(): int
	{
		Environment::setupColors();
		$this->setupErrors();

		ob_start();
		$cmd = $this->loadOptions();

		$this->debugMode = (bool) $this->options['--debug'];
		if (isset($this->options['--colors'])) {
			Environment::$useColors = (bool) $this->options['--colors'];
		} elseif (in_array($this->stdoutFormat, ['tap', 'junit'], true)) {
			Environment::$useColors = false;
		}

		if ($this->options['--version']) {
			ob_clean();
			echo 'Nette Tester ', Environment::Version, "\n";
			return 0;
		}

		if ($cmd->isEmpty() || $this->options['--help']) {
			$cmd->help();
			return 0;
		}

		$this->createPhpInterpreter();

		if ($this->options['--info']) {
			$job = new Job(new Test(__DIR__ . '/info.php'), $this->interpreter);
			$job->setTempDirectory($this->options['--temp']);
			$job->run();
			echo $job->getTest()->stdout;
			return 0;
		}

		$runner = $this->createRunner();
		$runner->setEnvironmentVariable(Environment::VariableRunner, '1');
		$runner->setEnvironmentVariable(Environment::VariableColors, (string) (int) Environment::$useColors);

		$this->installInterruptHandler();

		if ($this->options['--coverage']) {
			$coverageFile = $this->prepareCodeCoverage($runner);
		}

		if ($this->stdoutFormat !== null) {
			ob_clean();
		}

		ob_end_flush();

		if (
			$this->interpreter->isXdebugActive()
			&& in_array($this->stdoutFormat, [null, 'console', 'console-lines'], true)
			&& ($runner->getEnvironmentVariables()[Environment::VariableCoverageEngine] ?? null) !== CodeCoverage\Collector::EngineXdebug
		) {
			echo Ansi::colorize('Warning: Xdebug is active and makes the run many times slower.', 'red') . "\n";
		}

		echo Ansi::hideCursor();
		register_shutdown_function(fn() => print Ansi::showCursor());

		if ($this->options['--watch']) {
			$this->watch($runner, $coverageFile ?? null);
			return 0;
		}

		$result = $runner->run();

		if (isset($coverageFile)) {
			$result = $this->finishCodeCoverage($coverageFile) && $result;
		}

		return $result && $runner->getTestCount() ? 0 : 1;
	}


	private function loadOptions(): CommandLine
	{
		$outputFiles = [];

		printf(
			<<<'XX'
				 _____ ___  ___ _____ ___  ___
				|_   _/ __)( __/_   _/ __)| _ )
				  |_| \___ /___) |_| \___ |_|_\  v%s


				XX,
			Environment::Version,
		);

		$cmd = new CommandLine(
			<<<'XX'
				Usage:
				    tester [options] [<test file> | <directory>]...

				Options:
				    -p <path>                    Specify PHP interpreter to run (default: php).
				    -c <path>                    Use custom php.ini, ignore system configuration.
				    -C                           With -c, include system configuration as well.
				    -d <key=value>...            Define INI entry 'key' with value 'value'.
				    -s                           Show information about skipped tests.
				    --stop-on-fail               Stop execution upon the first failure.
				    --timeout <seconds>          Time limit for each test in seconds, can be overridden by @timeout.
				    -j <num>                     Run <num> jobs in parallel (default: 8).
				    -o <console|console-lines|github|tap|junit|log|none>  (e.g. -o junit:output.xml)
				                                 Specify one or more output formats with optional file name.
				    -w | --watch <path>          Watch directory.
				    --slowest [<count>]          Print the 10 (or <count>) slowest tests after the run.
				    -i | --info                  Show tests environment info and exit.
				    --setup <path>               Script for runner setup.
				    --temp <path>                Path to temporary directory. Default by sys_get_temp_dir().
				    --colors [1|0]               Enable or disable colors.
				    --coverage <path>            Generate code coverage report to file.
				                                 Format is HTML, Clover (*.xml) or Cobertura (*cobertura*.xml).
				    --coverage-src <path>        Path to source code.
				    --coverage-precision <num>   Number of decimal digits in coverage percentages (default: 0).
				    -h | --help                  This help.
				    --version                    Show version and exit.

				XX,
			[
				'-c' => [CommandLine::RealPath => true],
				'--watch' => [CommandLine::Repeatable => true, CommandLine::RealPath => true],
				'--setup' => [CommandLine::RealPath => true],
				'--temp' => [],
				'--slowest' => [CommandLine::Normalizer => function ($arg) {
					if ($arg !== true && !ctype_digit((string) $arg)) {
						throw new \Exception('Value of option --slowest must be a number.');
					}
					return $arg;
				}],
				'paths' => [CommandLine::Repeatable => true, CommandLine::Value => getcwd()],
				'--debug' => [],
				'--cider' => [],
				'--coverage-src' => [CommandLine::RealPath => true, CommandLine::Repeatable => true],
				'--coverage-precision' => [CommandLine::Normalizer => function ($arg) {
					if (!preg_match('~^\d$~D', (string) $arg) || $arg === true) {
						throw new \Exception('Value of option --coverage-precision must be a number from 0 to 9.');
					}
					return $arg;
				}],
				'-o' => [CommandLine::Repeatable => true, CommandLine::Normalizer => function ($arg) use (&$outputFiles) {
					[$format, $file] = explode(':', $arg, 2) + [1 => null];

					if (isset($outputFiles[$file ?? ''])) {
						throw new \Exception(
							$file === null
								? 'Option -o <format> without file name parameter can be used only once.'
								: "Cannot specify output by -o into file '$file' more than once.",
						);
					} elseif ($file === null) {
						$this->stdoutFormat = $format;
					}

					$outputFiles[$file ?? ''] = true;

					return [$format, $file];
				}],
			],
		);

		/** @var list<string> $argv */
		$argv = $_SERVER['argv'] ?? [];
		if ($argv) {
			if (
				($tmp = array_search('-l', $argv, strict: true))
				|| ($tmp = array_search('-log', $argv, strict: true))
				|| ($tmp = array_search('--log', $argv, strict: true))
			) {
				$argv[$tmp] = '-o';
				$argv[$tmp + 1] = 'log:' . $argv[$tmp + 1];
			}

			if ($tmp = array_search('--tap', $argv, strict: true)) {
				unset($argv[$tmp]);
				$argv = [...$argv, '-o', 'tap'];
			}

			$_SERVER['argv'] = $argv;
		}

		$this->options = $cmd->parse();
		if ($this->options['--temp'] === null) {
			if (($temp = sys_get_temp_dir()) === '') {
				echo "Note: System temporary directory is not set.\n";
			} elseif (($real = realpath($temp)) === false) {
				echo "Note: System temporary directory '$temp' does not exist.\n";
			} else {
				$this->options['--temp'] = Helpers::prepareTempDir($real);
			}
		} else {
			$this->options['--temp'] = Helpers::prepareTempDir($this->options['--temp']);
		}

		return $cmd;
	}


	private function createPhpInterpreter(): void
	{
		$args = [];
		if ($this->options['-c']) {
			if (!$this->options['-C']) {
				$args[] = '-n';
			}
			array_push($args, '-c', $this->options['-c']);
		}

		if (in_array($this->stdoutFormat, ['tap', 'junit'], true)) {
			array_push($args, '-d', 'html_errors=off');
		}

		foreach ($this->options['-d'] as $item) {
			array_push($args, '-d', $item);
		}

		$this->interpreter = new PhpInterpreter($this->options['-p'], $args);

		if ($error = $this->interpreter->getStartupError()) {
			echo Ansi::colorize("PHP startup error: $error", 'red') . "\n";
		}
	}


	private function createRunner(): Runner
	{
		$runner = new Runner($this->interpreter);
		$runner->paths = $this->options['paths'];
		$runner->threadCount = max(1, (int) $this->options['-j']);
		$runner->timeout = $this->options['--timeout'] === null ? null : (float) $this->options['--timeout'];
		$runner->stopOnFail = (bool) $this->options['--stop-on-fail'];
		$runner->setTempDirectory($this->options['--temp']);

		$slowest = $this->options['--slowest'] === null
			? null
			: ($this->options['--slowest'] === true ? 10 : max(1, (int) $this->options['--slowest']));

		if ($this->stdoutFormat === null) {
			$runner->outputHandlers[] = new Output\ConsolePrinter(
				$runner,
				(bool) $this->options['-s'],
				mode: $this->options['--cider'] ? Output\ConsolePrinter::ModeCider : Output\ConsolePrinter::ModeDots,
				slowestCount: $slowest,
			);
		}

		foreach ($this->options['-o'] as $output) {
			[$format, $file] = $output;
			match ($format) {
				'console', 'console-lines' => $runner->outputHandlers[] = new Output\ConsolePrinter(
					$runner,
					(bool) $this->options['-s'],
					$file,
					mode: $format === 'console-lines' ? Output\ConsolePrinter::ModeLines : Output\ConsolePrinter::ModeDots,
					slowestCount: $slowest,
				),
				'github' => $runner->outputHandlers[] = new Output\GitHubActionsPrinter($file),
				'tap' => $runner->outputHandlers[] = new Output\TapPrinter($file),
				'junit' => $runner->outputHandlers[] = new Output\JUnitPrinter($file),
				'log' => $runner->outputHandlers[] = new Output\Logger($runner, $file),
				'none' => null,
				default => throw new \LogicException("Undefined output printer '$format'."),
			};
		}

		if ($this->options['--setup']) {
			(function () use ($runner): void {
				require func_get_arg(0);
			})($this->options['--setup']);
		}

		// annotates failures in the pull request diff view when running on GitHub Actions
		if (
			$this->stdoutFormat === null
			&& getenv('GITHUB_ACTIONS')
			&& !array_filter($runner->outputHandlers, fn($handler) => $handler instanceof Output\GitHubActionsPrinter)
		) {
			$runner->outputHandlers[] = new Output\GitHubActionsPrinter;
		}

		return $runner;
	}


	private function prepareCodeCoverage(Runner $runner): string
	{
		$engines = $this->interpreter->getCodeCoverageEngines();
		if ($engines === []) {
			throw new \Exception("Code coverage functionality requires Xdebug or enabled PCOV extension or PHPDBG SAPI (used {$this->interpreter->getCommandLine()})");
		}

		file_put_contents($this->options['--coverage'], '');
		$file = realpath($this->options['--coverage'])
			?: throw new \RuntimeException("Cannot resolve path '{$this->options['--coverage']}'.");

		[$engine, $version] = reset($engines);

		$runner->setEnvironmentVariable(Environment::VariableCoverage, $file);
		$runner->setEnvironmentVariable(Environment::VariableCoverageEngine, $engine);

		if ($engine === CodeCoverage\Collector::EngineXdebug && version_compare($version, '3.0.0', '>=')) {
			$runner->addPhpIniOption('xdebug.mode', ltrim(ini_get('xdebug.mode') . ',coverage', ','));
			$mode = $runner->getEnvironmentVariables()['XDEBUG_MODE'] ?? (string) getenv('XDEBUG_MODE');
			if ($mode !== '') { // has precedence over xdebug.mode
				$runner->setEnvironmentVariable('XDEBUG_MODE', "$mode,coverage");
			}
		}

		if ($engine === CodeCoverage\Collector::EnginePcov && count($this->options['--coverage-src'])) {
			$runner->addPhpIniOption('pcov.directory', Helpers::findCommonDirectory($this->options['--coverage-src']));
		}

		echo "Code coverage by $engine: $file\n";
		return $file;
	}


	/**
	 * Generates the coverage report if the file is to contain it; returns false when it cannot be generated.
	 */
	private function finishCodeCoverage(string $file): bool
	{
		// stdout with a machine-readable format must contain nothing else
		$quiet = in_array($this->stdoutFormat, ['none', 'tap', 'junit'], true);

		if (!preg_match('#\.(?:html?|xml)$#D', $file)) { // raw data
			ini_set('memory_limit', '-1'); // it applies to tests, data can be large
			$content = Helpers::readFile($file);
			if ($content === '' || is_array(@unserialize($content))) { // @ - file may be corrupted by a killed process
				return true;
			}

			$message = "Content of coverage file '$file' is invalid.";
			if ($quiet) {
				file_put_contents('php://stderr', "Error: $message\n");
			} else {
				echo Ansi::colorize("Error: $message", 'red') . "\n";
			}

			return false;
		}

		if (!$quiet) {
			echo 'Generating code coverage report... ';
		}

		if (filesize($file) === 0) {
			$message = 'Coverage file is empty. Do you call Tester\Environment::setup() in tests?';
			if ($quiet) {
				file_put_contents('php://stderr', "Error: $message\n");
			} else {
				echo "failed. $message\n";
			}

			return false;
		}

		$precision = (int) $this->options['--coverage-precision'];
		$sources = $this->options['--coverage-src'];
		try {
			$generator = match (true) {
				pathinfo($file, PATHINFO_EXTENSION) !== 'xml'
					=> new CodeCoverage\Generators\HtmlGenerator($file, $sources, precision: $precision),
				stripos(basename($file), 'cobertura') !== false => new CodeCoverage\Generators\CoberturaXMLGenerator($file, $sources),
				default => new CodeCoverage\Generators\CloverXMLGenerator($file, $sources),
			};
		} catch (InterruptException $e) {
			throw $e;
		} catch (\Throwable $e) { // file may be corrupted by a killed process
			if ($quiet) {
				file_put_contents('php://stderr', "Error: {$e->getMessage()}\n");
			} else {
				echo "failed. {$e->getMessage()}\n";
			}

			return false;
		}

		$generator->render($file);
		if (!$quiet) {
			echo number_format($generator->getCoveredPercent(), $precision, '.', '') . "% covered\n";
		}

		foreach ($generator->getWarnings() as $warning) {
			if ($quiet) {
				file_put_contents('php://stderr', "Warning: $warning\n");
			} else {
				echo Ansi::colorize("Warning: $warning", 'yellow') . "\n";
			}
		}

		return true;
	}


	private function watch(Runner $runner, ?string $coverageFile): void
	{
		$prev = [];
		$counter = 0;
		$time = time();
		while (true) {
			$state = [];
			clearstatcache();
			foreach ($this->options['--watch'] as $directory) {
				foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory)) as $file) {
					if (str_starts_with($file->getExtension(), 'php') && !str_starts_with($file->getBasename(), '.')) {
						$state[(string) $file] = @filemtime((string) $file); // @ file could be deleted in the meantime
					}
				}
			}

			if ($state !== $prev) {
				$prev = $state;
				if ($counter) {
					echo "\n\n"; // leaves the status line
				}

				try {
					if ($coverageFile !== null) {
						file_put_contents($coverageFile, ''); // contains the report of the previous run
					}

					$runner->run();
					if ($coverageFile !== null) {
						$this->finishCodeCoverage($coverageFile);
					}
				} catch (InterruptException $e) {
					throw $e;
				} catch (\Throwable $e) {
					$this->displayException($e);
				}

				echo "\nWatching " . implode(', ', $this->options['--watch']) . "\n";
				$time = time();
			}

			$idle = time() - $time;
			if ($idle >= 60 * 60) {
				$idle = 'long time';
			} elseif ($idle >= 60) {
				$idle = round($idle / 60) . ' min';
			} else {
				$idle .= ' sec';
			}

			echo "\r" . str_pad("(idle for $idle) " . str_repeat('.', ++$counter % 5), 30); // padding overwrites the previous text
			sleep(2);
		}
	}


	private function setupErrors(): void
	{
		error_reporting(E_ALL);
		ini_set('html_errors', '0');

		set_error_handler(function (int $severity, string $message, string $file, int $line) {
			if (($severity & error_reporting()) === $severity) {
				throw new \ErrorException($message, 0, $severity, $file, $line);
			}

			return false;
		});

		set_exception_handler(function (\Throwable $e) {
			if (!$e instanceof InterruptException) {
				$this->displayException($e);
			}

			exit(2);
		});
	}


	private function displayException(\Throwable $e): void
	{
		echo "\n";
		echo $this->debugMode
			? Dumper::dumpException($e)
			: Ansi::colorize('Error: ' . $e->getMessage(), 'white/red');
		echo "\n";
	}


	private function installInterruptHandler(): void
	{
		if (function_exists('pcntl_signal')) {
			pcntl_signal(SIGINT, function (): void {
				pcntl_signal(SIGINT, SIG_DFL);
				throw new InterruptException;
			});
			pcntl_async_signals(true);

		} elseif (function_exists('sapi_windows_set_ctrl_handler') && PHP_SAPI === 'cli') {
			sapi_windows_set_ctrl_handler(function (): void {
				throw new InterruptException;
			});
		}
	}
}
