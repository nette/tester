<?php declare(strict_types=1);

/**
 * This file is part of the Nette Tester.
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Tester\Runner;

use Tester\Helpers;
use function count, is_array, is_resource, strlen;
use const PHP_OS_FAMILY;


/**
 * Spawns an isolated PHP process for a single test and captures its output and exit code.
 */
class Job
{
	public const
		CodeNone = -1,
		CodeOk = 0,
		CodeSkip = 177,
		CodeFail = 178,
		CodeError = 255;

	/** waiting time between process activity check in microseconds */
	public const RunSleep = 10000;

	/** maximum size of the output in bytes; 8 jobs, the default number, have to fit into the default memory_limit */
	public const MaxOutput = 10_000_000;

	/** time in seconds to watch pipes on Windows before sleeping, because a writing process refills them much sooner than the sleep ends */
	private const BusyWait = 0.0002;

	/** @var string[]  environment variables for test */
	private array $envVars;

	/** @var resource|null */
	private $proc;

	/** @var resource|null */
	private $stdout;
	private ?string $stderrFile = null;

	/** @var resource|null  stderr captured to a temporary file when no temp directory is set */
	private $stderr;
	private int $exitCode = self::CodeNone;

	/** @var array<string, string>  output headers */
	private array $headers = [];
	private float $duration = 0.0;
	private ?float $timeout = null;
	private ?float $terminatedAt = null;
	private bool $killed = false;
	private bool $outputExceeded = false;


	/** @param ?array<string, string>  $envVars */
	public function __construct(
		private Test $test,
		private PhpInterpreter $interpreter,
		?array $envVars = null,
	) {
		if ($test->hasResult()) {
			throw new \LogicException("Test '{$test->getSignature()}' already has result '{$test->getResult()}'.");
		}

		$test->stdout = '';
		$test->stderr = '';

		$this->envVars = (array) $envVars;
	}


	public function setTempDirectory(?string $path): void
	{
		$this->stderrFile = $path === null
			? null
			: $path . DIRECTORY_SEPARATOR . 'Job.pid-' . getmypid() . '.' . uniqid() . '.stderr';
	}


	public function setEnvironmentVariable(string $name, string $value): void
	{
		$this->envVars[$name] = $value;
	}


	public function getEnvironmentVariable(string $name): string
	{
		return $this->envVars[$name];
	}


	/**
	 * Sets the time limit in seconds after which the test process is terminated. Null means no limit.
	 */
	public function setTimeout(?float $timeout): void
	{
		$this->timeout = $timeout > 0 ? $timeout : null;
	}


	public function getTimeout(): ?float
	{
		return $this->timeout;
	}


	/**
	 * Tells whether the test process has been terminated because it exceeded the time limit.
	 */
	public function isTimedOut(): bool
	{
		return $this->terminatedAt !== null && !$this->outputExceeded;
	}


	/**
	 * Tells whether the test process has been terminated because its output exceeded the maximum size.
	 */
	public function isOutputExceeded(): bool
	{
		return $this->outputExceeded;
	}


	/**
	 * Runs single test.
	 */
	public function run(bool $async = false): void
	{
		$prevEnvVars = [];
		foreach ($this->envVars as $name => $value) {
			$prevEnvVars[$name] = getenv($name);
			putenv("$name=$value");
		}

		if (!$this->stderrFile) {
			$this->stderr = tmpfile() ?: null;
		}

		$args = array_map(fn($arg) => is_array($arg) ? "--$arg[0]=$arg[1]" : $arg, $this->test->getArguments());
		$this->duration = -microtime(as_float: true);
		try {
			$this->proc = proc_open(
				$this->interpreter
					->withArguments(['-d', 'register_argc_argv=on', $this->test->getFile(), ...$args])
					->getCommand(),
				[
					['pipe', 'r'],
					['pipe', 'w'],
					$this->stderrFile ? ['file', $this->stderrFile, 'w'] : ($this->stderr ?? ['pipe', 'w']),
				],
				$pipes,
				dirname($this->test->getFile()),
			) ?: throw new \RuntimeException('Cannot start test process.');
		} finally {
			foreach ($prevEnvVars as $name => $value) {
				putenv($value === false ? $name : "$name=$value");
			}
		}

		[$stdin, $this->stdout] = $pipes;
		fclose($stdin);

		if (isset($pipes[2])) {
			fclose($pipes[2]);
		}

		stream_set_blocking($this->stdout, enable: false); // on Windows does not work with proc_open()

		if (!$async) {
			while ($this->isRunning()) {
				self::waitForActivity([$this]);
			}
		}
	}


	/**
	 * Checks if the test is still running.
	 */
	public function isRunning(): bool
	{
		if (!is_resource($this->stdout)) {
			return false;
		}

		if (!$this->outputExceeded) {
			$this->test->stdout .= self::readAvailable($this->stdout);
			$this->outputExceeded = strlen($this->test->stdout) + $this->getStderrSize() > self::MaxOutput;
		}

		assert($this->proc !== null);
		$status = proc_get_status($this->proc);
		if ($status['running']) {
			$now = microtime(as_float: true);
			if (
				$this->outputExceeded
				|| ($this->timeout !== null && $now + $this->duration >= $this->timeout) // $duration holds the negative start time while running
			) {
				if ($this->terminatedAt === null) {
					$this->terminatedAt = $now;
					proc_terminate($this->proc);
				} elseif (!$this->killed && $now - $this->terminatedAt > 1) {
					$this->killed = true;
					proc_terminate($this->proc, 9); // SIGKILL when the process ignores the previous signal
				}
			}

			return true;
		}

		$this->duration += microtime(as_float: true);

		$this->test->stdout .= self::readAvailable($this->stdout); // not to the end, a descendant of the process may keep the pipe open
		fclose($this->stdout);

		if ($this->stderrFile) {
			$this->test->stderr .= Helpers::readFile($this->stderrFile, self::MaxOutput);
			unlink($this->stderrFile);
		} elseif ($this->stderr) {
			rewind($this->stderr);
			$this->test->stderr .= stream_get_contents($this->stderr, self::MaxOutput);
			fclose($this->stderr);
		}

		$code = proc_close($this->proc);
		$this->exitCode = $code === self::CodeNone
			? $status['exitcode']
			: $code;

		if ($this->interpreter->isCgi() && count($tmp = explode("\r\n\r\n", $this->test->stdout, 2)) >= 2) {
			[$headers, $this->test->stdout] = $tmp;
			// lines may be separated by LF alone when the interpreter prints something before the headers
			foreach (preg_split('#\r?\n#', $headers) as $header) {
				if (preg_match('#^([^\s:]+)\s*:(.*)#', $header, $m)) {
					$this->headers[$m[1]] = trim($m[2]);
				}
			}
		}

		return false;
	}


	/**
	 * Reads what is already available in the pipe, at most 1 MB, because the output may keep coming.
	 * @param  resource  $pipe
	 */
	private static function readAvailable($pipe): string
	{
		// Linux/macOS: reads without blocking
		// Windows: a pipe always blocks, so only what is waiting in it is read
		$length = PHP_OS_FAMILY === 'Windows' ? self::getWaitingBytes($pipe) : null;
		return (string) stream_get_contents($pipe, $length ?? 1_000_000);
	}


	private function getStderrSize(): int
	{
		if ($this->stderrFile) {
			clearstatcache();
			return (int) filesize($this->stderrFile);
		}

		return $this->stderr ? (int) (fstat($this->stderr)['size'] ?? 0) : 0;
	}


	/**
	 * Terminates the test process if it is still running and waits for it to end.
	 * @internal
	 */
	public function terminate(): void
	{
		if ($this->proc && is_resource($this->stdout)) {
			proc_terminate($this->proc);
			while ($this->isRunning()) {
				usleep(self::RunSleep);
			}
		}
	}


	public function getTest(): Test
	{
		return $this->test;
	}


	/**
	 * Returns exit code.
	 */
	public function getExitCode(): int
	{
		return $this->exitCode;
	}


	/**
	 * Returns output headers.
	 * @return array<string, string>
	 */
	public function getHeaders(): array
	{
		return $this->headers;
	}


	/**
	 * Returns process duration in seconds.
	 */
	public function getDuration(): ?float
	{
		return $this->duration > 0
			? $this->duration
			: null;
	}


	/**
	 * Waits for activity on any of the running jobs.
	 * @param  self[]  $jobs
	 */
	public static function waitForActivity(array $jobs): void
	{
		$streams = array_filter(array_map(fn($job) => $job->stdout, $jobs), fn($stream) => $stream && !feof($stream));
		if ($streams && PHP_OS_FAMILY !== 'Windows') {
			$w = $e = [];
			if (@stream_select($streams, $w, $e, 0, self::RunSleep) === false) { // @ a signal may interrupt the call
				usleep(self::RunSleep);
			}
			return;
		}

		$end = microtime(as_float: true) + self::BusyWait;
		do {
			if (array_filter($streams, fn($stream) => self::getWaitingBytes($stream) > 0)) {
				return;
			}
		} while (microtime(as_float: true) < $end);

		usleep(self::RunSleep);
	}


	/**
	 * Returns the number of bytes waiting in the pipe on Windows and in the buffer of PHP, or null if it cannot be found out.
	 * @param  resource  $pipe
	 */
	private static function getWaitingBytes($pipe): ?int
	{
		$stat = @fstat($pipe); // @ Windows does not guarantee it for pipes
		return $stat ? $stat['size'] + stream_get_meta_data($pipe)['unread_bytes'] : null;
	}
}
