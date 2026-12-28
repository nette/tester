# Tester internals

How `nette/tester` works underneath, for agents editing it. Two seams —
the **in-process framework** (assertions, `TestCase`, `Environment`) and the
**out-of-process runner** (orchestration, isolation, annotation dispatch) — bridged
by a narrow contract of **process exit codes and environment variables**. One file;
the seams cross-reference through that bridge.

## Assertion model: soft-by-default, exception-based, and deliberately catchable

- **`Assert::$counter` is incremented at the top of every assertion, before the
  actual check.** It backs the "No assertions were executed in this test" guard:
  `Environment`'s shutdown handler fails a test where `$checkAssertions` is on and
  `Assert::$counter` is still 0. So the counter counts *attempts*, not successes.
- **`Assert::fail()` either throws or delegates, depending on `$onFailure`.** With
  no handler it throws `AssertException`; with a handler set it **calls the handler
  instead of throwing**. The switch flips at a specific moment: `Environment`
  installs `Assert::$onFailure = handleException` **inside a shutdown function**, so
  during the test body `$onFailure` is null (assertions throw normally), and only
  at shutdown does a late assertion report via `handleException` rather than
  throwing into a dying process.
- **`AssertException` is intentionally catchable, and internal code depends on
  that.** The catch sites: `Assert::notEqual` swallows it to invert an `equal()`
  comparison (which may run `Expect` constraints); `TestCase::runTest` catches it
  to decorate the message with method, arguments and dataset, then rethrows;
  `TestCase::run` catches per-method `Throwable` so the remaining `test*` methods
  still run (it prints a √/×/s line per method and rethrows the last failure at
  the end); the `test()` helper catches to print its × marker before rethrowing.
  Note `Expect` itself does **not** collect failures — its first failing
  constraint throws. **Turning `fail()` into a hard `exit` would silently break
  all of this.** This is the single most important invariant here.
- **The forgot-assert guard is disabled for output-match tests.** `setup()` sets
  `$checkAssertions = !@outputMatch && !@outputMatchFile`, because those tests
  verify behavior through captured output, not assertion calls. `skip()` and
  `handleException` also clear it.

## `match()` has two grammars, chosen by a delimiter heuristic

`Assert::match`/`isMatching` treats the pattern as a **PCRE regex** iff `isPcre()`
matches — i.e. it **starts and ends with `~` or `#`** (plus optional flags).
Otherwise it is a **wildcard mask**: `%a%`, `%A%`, `%d%`, `%h%`, … are translated to
regex fragments and everything else is `preg_quote`d. The trap is the ambiguity: a
literal mask that happens to be wrapped in `#`/`~` is misread as a regex. When
editing pattern handling, keep the mask and regex branches distinct and remember
the delimiter is the only signal.

## `linearTime()` compares two times that should be equal

`Assert::linearTime` finds a size whose 16 calls take a measurable time and compares
them with **one call with a 16 times larger size**. Linear code needs the same time for
both, quadratic 16 times more. Every part of it guards against a wrong verdict:

- **Both measured times are equally long on purpose.** Tests run in parallel, and a short
  measurement fits into one time slice of the scheduler while a longer one is
  interrupted. When one call was compared with one larger call, linear code on a busy
  machine looked several times slower than it was.
- **Both sizes are measured several times in turns** and the best time of each counts.
  Load can prolong a time, never shorten it, but either of them may be hit: a prolonged
  larger size makes linear code look slow, a prolonged smaller one **hides quadratic
  code**, which nobody notices, so a success takes more rounds than a failure. Turns
  spread the measurements, so one delay does not hit all of them. A size whose best time
  drops below the measurable one is left for a larger one, it only seemed measurable.
- **The limit 6 lies between measured values:** linear code creating many objects reaches
  2.6, as large data do not fit into the processor cache, quadratic code with a linear
  part goes down to 7.
- **Turning `pcre.jit` off is not enough.** PHP keeps compiled patterns in a cache and
  those compiled with JIT use it regardless of the setting. The cache holds 4096
  patterns and drops the oldest ones, so 4096 other patterns replace all of them. If PHP
  changed that, the assertion would silently stop detecting slow regular expressions;
  `Assert.linearTime.phpt` checks it.
- **Time that does not depend on the size** (starting an engine, for example) has to be
  exceeded several times, otherwise it would hide any growth. Exceeded twice, quadratic
  code gives only 8, three times almost 11.
- **`hrtime()`, not `getrusage()`:** processor time has a resolution of 16 ms on Windows.

## The runner reads annotations statically, then dispatches by reflection

Test metadata is parsed from the file's **first docblock without executing the
file** (`TestHandler::getAnnotations`, regex over the source). This is a hard
constraint, not an implementation detail: the runner must decide skips and variants
*before* spawning the process. The parsed annotations are cached in memory per
file, keyed by mtime and size, so `--watch` re-reads only changed files.

Dispatch is **convention + reflection**, not a switch:

- `initiate()` scans its own `initiate<Name>` methods (via `get_class_methods` +
  a name match against annotation keys) and runs each. A method returns **`null`**
  (keep the test), a **`Test`** (replace it — possibly already carrying a skip
  result), or an **array of `Test`s** (variants; an empty array drops the test,
  which `initiateTestCase` uses when it defers to a discovery job). This is how `@dataProvider`,
  `@multiple`, and `@testCase` **fan one file out into many tests** before
  execution. One outlier: `initiatePhpIni` returns nothing and instead takes the
  interpreter **by reference** (`PhpInterpreter &$interpreter`), mutating it for
  all jobs of that file — don't copy that signature blindly when adding a new
  `initiate*` method.
- `assess(Job)` similarly dispatches `assess<Name>` methods (`@exitCode`,
  `@httpCode`, `@outputMatch`, `@outputMatchFile`) against the finished job; the
  first one that returns a failing `Test` wins, else the test passes. Defaults
  `exitcode=0`, `httpcode=200` are injected. A timed-out job is reported as failed
  before any `assess*` method runs.

Two consequences worth knowing: **file-level annotations cannot be fully replaced
by PHP attributes** (a `.phpt` with no class gives an attribute nothing to attach
to, and the runner needs the metadata without loading the file); and adding a new
annotation means adding an `initiate*` or `assess*` method — nothing registers it
explicitly. The one exception is `@timeout`, read directly by `resolveTimeout`.
Method-level metadata is a different story: `@dataProvider` and `@throws` of a
`TestCase` method are resolved in the child by `TestCase::resolveTestMeta`, where
the `#[DataProvider]`/`#[Throws]` attributes take precedence over the docblock.

**Process isolation:** every test runs in its own PHP process (`Job` via
`proc_open`). A `@testCase` file is handled in **two phases** — a discovery job
lists the `test*` methods (`--method=nette-tester-list-methods`, the
`TestCase::ListMethods` sentinel), then each method is scheduled as a **separate**
job (`--method=testFoo`). The discovery job runs in parallel with other tests: it
is added by `Runner::addJob($job, $onFinished)`, and when it finishes the runner
calls `finishTestCaseDiscovery` **instead of `assess()`**, which adds the method
jobs. So the number of tests grows during the run: output handlers get
`prepare()` calls mid-run and `Runner::getJobCount()` is not final until the end.
Phase 1 is **cached** in the temp dir (`TestHandler.testCase.<md5>.list`): the
listing child also prints `Dependency:` lines (the class file plus all parents
and traits), and the cache is invalidated when any of those files' mtimes change
— edit `sendMethodList` and `initiateTestCase` together.

**Scheduling:** with a temp dir, each finished test's result is persisted to a
`<name>.<hash>.result` file, and the next run sorts jobs ascending by that value
(`Test::Prepared`=0, `Failed`=1, `Passed`=2, `Skipped`=3) — so new tests run
first, then last run's failures, and previously skipped tests go last. The sort
happens once before the loop; jobs added by a discovery callback are appended
unsorted.

**Run lifecycle:** no test process outlives `Runner::run`. Once interrupted
(`--stop-on-fail`), no new job is started, but the jobs already running are
finished and assessed, so their results are reported. When an exception leaves the
loop (Ctrl+C, a throwing output handler), running processes are terminated
(`Job::terminate`). `end()` is called on every handler even if discovery or another
handler throws.

**Time limit:** `--timeout` (overridden per file by `@timeout`) is enforced by
`Job::isRunning`, which terminates the process once it runs over and kills it a
second later if it still lives; it applies to discovery jobs too.

**Output limit:** a test whose stdout and stderr together exceed `Job::MaxOutput`
megabytes is terminated in the same way and fails. The runner keeps the output of all
running jobs in memory, so without the limit a test writing in an endless loop would
exhaust it and end the whole run. The value lets 8 jobs, the default number, fit into
the default `memory_limit`. One check reads at most 1 MB of stdout, otherwise a test
that writes without a pause would hold up the others on Linux and macOS.

**Child I/O:** the child's **stderr goes to a file, not a pipe**
(`Job.pid-*.stderr` in the temp dir, read and deleted on finish, or a `tmpfile()`
when no temp dir is set). **Stdout is a pipe that has to be read while the child
runs:** a child that fills it (about 4 KB on Windows) stops and waits. The read must
not block, otherwise one test holds up the others and their time limits.

**Reading stdout on Windows:** PHP cannot make a pipe non-blocking there
(`stream_set_blocking()` returns false), and reading an empty one waits. So `Job`
asks `fstat()` how many bytes are waiting (`Job::getWaitingBytes`) and reads only
those. PHP implements `fstat()` by `GetFileInformationByHandle()`, which returns the
number of waiting bytes as the file size. This is observed behavior, the same on all
supported PHP versions, not a guarantee: Microsoft says the function should not be
used with pipes. It can break in two ways:

- `fstat()` fails: `Job` falls back to the blocking read. The output is complete,
  but as long as a read blocks, other tests wait and no time limit is checked.
- `fstat()` returns 0 although data is waiting: the output is lost and a child with
  a larger one stops, without a time limit forever. Nothing detects it at runtime,
  only `Job.output.phpt` in CI on Windows.

PHP may take more from the pipe than requested and keep the rest in its own buffer,
which `fstat()` does not count, so `unread_bytes` has to be added. Otherwise the end
of the output is lost.

**The final read takes only what is available, not everything up to the end of the
pipe** (all platforms). A process started by the test may outlive it and keep the pipe
open; waiting for it would block the runner without any time limit. What it writes
after the test has ended is dropped.

The official way is `stream_select()`, **usable once the minimum is PHP 8.5**; older
versions report every pipe on Windows as ready. Its limits even then:

- Even with a zero timeout it sleeps about 15 ms when nothing is ready
  (php/php-src#25763), so call it once for all jobs, not for each.
- It can watch at most 64 pipes. PHP 8.5 and 8.6 do not check the limit and may
  crash, the development version of 8.7 returns false (php/php-src#14452), so the
  jobs have to be split.

Dead ends: with a `['socket']` descriptor the whole output may be lost when the child
exits (seen on Windows with PHP 8.2 to 8.6). A connection whose both ends the runner
keeps open would prevent that, but `proc_open()` cannot hand a socket over on Windows
and nothing the child writes arrives. With a file, the output gets overwritten when
a test passes its `STDOUT` to `proc_open()`.

## The runner↔child bridge: exit codes and environment variables

The child reports its outcome to the runner almost entirely through its **process
exit code** (`Job::CodeOk/CodeFail/CodeError/CodeSkip`): `handleException` exits
`CodeFail` for an `AssertException` and `CodeError` for anything else; `skip()`
exits `CodeSkip`; `assessExitCode` compares against `@exitCode`. Configuration flows
the other way through env vars — `NETTE_TESTER_RUNNER`, `NETTE_TESTER_THREAD`,
`NETTE_TESTER_COVERAGE(_ENGINE)`, and **`NETTE_TESTER_COLORS`**. That last one is the
runner→child color channel; an explicit color override in a bootstrap can therefore
disagree with the runner's decision (e.g. under `-o tap` / `--colors 0`).

The runner itself exits 0 only when all tests passed **and at least one test
ran** (`Runner::getTestCount()`), so a mistyped path fails in CI.

## The CLI option grammar IS the help text

`CommandLine` does not have a separate option table: it **parses the usage string
passed to its constructor** (the one `CliTester::loadOptions` prints for
`--help`). From that text it derives, per option: whether it takes an argument
(`<...>` required, `[...]` optional), repeatability (a `...` suffix), allowed
enum values (`<a|b|c>`), and the default (a literal `(default: 8)` in the
description). So **rewording the help text can change parsing behavior** — e.g.
`-j`'s default of 8 lives only in that string. The second constructor argument
(`$defaults`) adds normalizers/realpath flags to parsed options and defines
**hidden options that are deliberately absent from the help** (`--debug`,
`--cider`, `paths`). Editing help wording and editing option
behavior are the same act; treat the string as code.

## Coverage: every child merges into one shared file

Each test process (child, not runner) collects its own coverage and at shutdown
**merges into the single shared file** under `flock(LOCK_EX)`:
`array_replace_recursive($negative, $original, $positive)` — argument order is
load-bearing, it makes "covered" (positive) win over any earlier "uncovered"
(negative) data across processes. Two subtleties: the `save` handler is
registered as a **shutdown function inside a shutdown function**, so it runs
after the test's own shutdown handlers; and the runner pre-creates the file
empty, so a zero-size file after the run means tests never called
`Environment::setup()`.

## Output: a stripping buffer plus a buffer-bypassing `print`

`setupColors` decides colors (from `NETTE_TESTER_COLORS` if set, else tty/`NO_COLOR`/
`FORCE_COLOR` autodetection) and then **wraps all output in an `ob_start` handler
that strips ANSI when colors are off** — so ordinary `echo` is filtered centrally.
`Environment::print()` deliberately **bypasses that buffer**, writing straight to
`STDOUT` (with its own strip), which is why status lines and the fatal-error notice
appear even when the buffer is in an odd state.

On the runner side, `ConsolePrinter` has three modes: **dots** (default), **lines**
(`-o console-lines`), and **cider** (hidden `--cider` flag, not in `--help`) — a
live ANSI panel with a progress bar, one row per thread, and a 🍏/🍎 summary,
redrawn in place via cursor moves. Cider needs parallelism; with fewer than 2
threads it silently falls back to lines. The panel is driven by **optional,
duck-typed `OutputHandler` hooks**: `Runner` calls `jobStarted(Job)` and
`tick(Job[] $running)` only via `method_exists` — they are not part of the
`OutputHandler` interface, so adding a runner→handler hook means duck-typing,
not extending the interface.

`GitHubActionsPrinter` (`-o github`, added automatically by
`CliTester::createRunner` when `GITHUB_ACTIONS` is set and no `-o` writes to
stdout) buffers its `::error` lines until `end()`, so they never break into the
dots line. It takes the line number from the failure message by matching
`<basename>(<line>)`, the frame format of `Dumper::dumpException`; changing that
format silently drops the line from the annotations.

## FileMutator: a `file://` stream wrapper, and the re-entrancy dance

`FileMutator` powers `bypassFinals()` by **registering itself as the `file` stream
wrapper**. On `stream_open` of a **`.php` file in `rb` mode** (i.e. an include) it
reads the real source, runs it through all registered mutators (`bypassFinals`
tokenizes and drops `T_FINAL`), writes the result to a `tmpfile`, and serves that;
every other path passes through untouched.

The critical, easy-to-miss part is **`native()`**: before calling any real
filesystem function it **restores the original wrapper**, and in a `finally`
**re-registers itself**. Without this, each internal `fopen`/`stat`/etc. would
recurse back into the wrapper. Preserve that restore/`finally` re-register exactly
when touching this class (it is `@internal` and excluded from PHPStan).

## Navigation map

| Concern | Where |
|---|---|
| Assert counter, soft/throw, catchability | `Assert::$counter`/`fail`, `Environment::setupErrors` (`$onFailure`) |
| Mask vs regex | `Assert::isMatching`/`isPcre` |
| Static annotations, variant/skip fan-out | `TestHandler::initiate`/`assess`, `Helpers::parseDocComment` |
| Process isolation, TestCase two-phase + cache | `Runner\Job`, `TestHandler::initiateTestCase`/`finishTestCaseDiscovery`, `TestCase::sendMethodList` |
| Jobs with a completion callback | `Runner::addJob`, `Runner::run` (`jobCallbacks`) |
| Method-level metadata, attributes | `TestCase::resolveTestMeta`, `Tester\Attributes` |
| Time limit, output limit | `Job::setTimeout`/`isRunning`, `TestHandler::resolveTimeout`/`createLimitResult` |
| Job ordering by last result | `Runner::run`/`getLastResult` |
| CLI grammar parsed from help text, hidden options | `Runner\CommandLine::__construct`, `CliTester::loadOptions` |
| Child stderr file, reading stdout on Windows | `Job::setTempDirectory`/`isRunning`/`getWaitingBytes` |
| Coverage merge semantics | `CodeCoverage\Collector::save` |
| Exit-code + env-var bridge | `Environment::handleException`/`exit`, `Job::Code*` (Skip=177, Fail=178, Error=255) |
| Color decision & output channels | `Environment::setupColors`/`print` |
| Console modes incl. cider, duck-typed hooks | `Output\ConsolePrinter`, `Runner::run` (`method_exists`) |
| GitHub annotations, auto-enabling | `Output\GitHubActionsPrinter`, `CliTester::createRunner` |
| Final-stripping loader | `FileMutator` (`stream_open`, `native`), `Environment::bypassFinals` |
