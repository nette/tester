<?php declare(strict_types=1);

/**
 * This file is part of the Nette Tester.
 * Copyright (c) 2009 David Grudl (https://davidgrudl.com)
 */

namespace Tester\CodeCoverage;

use function ord;


/**
 * Parses PHP source code and returns:
 * - the start/end line information about functions, classes, interfaces, traits and their methods
 * - the count of code lines
 * - the count of commented code lines
 * @internal
 */
class PhpParser
{
	/**
	 * Returned structure is:
	 *     stdClass {
	 *         linesOfCode: int,
	 *         linesOfComments: int,
	 *         functions: [functionName => $functionInfo],
	 *         classes: [className => $info],
	 *         traits: [traitName => $info],
	 *         interfaces: [interfaceName => $info],
	 *     }
	 *
	 * where $functionInfo is:
	 *     stdClass {
	 *         start: int,
	 *         end: int
	 *     }
	 *
	 * and $info is:
	 *     stdClass {
	 *         start: int,
	 *         end: int,
	 *         methods: [methodName => $methodInfo]
	 *     }
	 *
	 * where $methodInfo is:
	 *     stdClass {
	 *         start: int,
	 *         end: int,
	 *         visibility: public|protected|private
	 *     }
	 */
	public function parse(string $code): \stdClass
	{
		$tokens = \PhpToken::tokenize($code, TOKEN_PARSE);

		$level = 0;
		$classLevel = null;
		$parentheses = 0;
		$openFunctions = []; // [level of body, depth of parentheses, info] of functions whose end was not found yet
		$namespace = '';
		$line = 1;

		$result = (object) [
			'linesOfCode' => max(1, substr_count($code, "\n")),
			'linesOfComments' => 0,
			'functions' => [],
			'classes' => [],
			'traits' => [],
			'interfaces' => [],
		];

		while ($token = current($tokens)) {
			next($tokens);
			$line = $token->line;
			$id = $token->is(T_ENUM) ? T_CLASS : $token->id; // enums are listed among classes

			switch ($id) {
				case T_NAMESPACE:
					$namespace = self::fetch($tokens, [T_STRING, T_NAME_QUALIFIED]);
					$namespace = ltrim($namespace . '\\', '\\');
					break;

				case T_CLASS:
				case T_INTERFACE:
				case T_TRAIT:
					if ($name = self::fetch($tokens, T_STRING)) {
						if ($id === T_CLASS) {
							$class = &$result->classes[$namespace . $name];
						} elseif ($id === T_INTERFACE) {
							$class = &$result->interfaces[$namespace . $name];
						} else {
							$class = &$result->traits[$namespace . $name];
						}

						$classLevel = $level + 1;
						$class = (object) [
							'start' => $line,
							'end' => null,
							'methods' => [],
						];
					}

					break;

				case T_PUBLIC:
				case T_PROTECTED:
				case T_PRIVATE:
					$visibility = $token->text;
					break;

				case T_ABSTRACT:
					$isAbstract = true;
					break;

				case T_FUNCTION:
					if (
						($name = self::fetch($tokens, T_STRING))
						&& !isset($isAbstract)
						&& (current($tokens) ?: null)?->text === '(' // it is not an import
					) {
						if (isset($class) && $level === $classLevel) {
							$function = &$class->methods[$name];
							$function = (object) [
								'start' => $line,
								'end' => null,
								'visibility' => $visibility ?? 'public',
							];

						} else {
							$function = &$result->functions[$namespace . $name];
							$function = (object) [
								'start' => $line,
								'end' => null,
							];
						}

						$openFunctions[] = [$level + 1, $parentheses, $function];
						unset($function);
					}

					unset($visibility, $isAbstract);
					break;

				case T_CURLY_OPEN:
				case T_DOLLAR_OPEN_CURLY_BRACES:
				case ord('{'):
					$level++;
					unset($isAbstract); // of a class or property
					break;

				case ord(';'):
					unset($isAbstract);
					if ($openFunctions && end($openFunctions)[0] > $level) { // method without body
						array_pop($openFunctions);
					}
					break;

				case ord('('):
					$parentheses++;
					break;

				case ord(')'):
					$parentheses--;
					break;

				case ord('}'):
					if (
						$openFunctions
						&& end($openFunctions)[0] === $level
						&& end($openFunctions)[1] === $parentheses // it is not a hook of promoted property
					) {
						array_pop($openFunctions)[2]->end = $line;

					} elseif (isset($class) && $level === $classLevel) {
						$class->end = $line;
						unset($class);
					}

					$level--;
					break;

				case T_COMMENT:
				case T_DOC_COMMENT:
					$result->linesOfComments += substr_count(trim($token->text), "\n") + 1;
					// break omitted

				case T_WHITESPACE:
				case T_CONSTANT_ENCAPSED_STRING:
					$line += substr_count($token->text, "\n");
					break;
			}
		}

		return $result;
	}


	/**
	 * @param \PhpToken[]  $tokens
	 * @param int[]|int  $take
	 */
	private static function fetch(array &$tokens, array|int $take): ?string
	{
		$res = null;
		while ($token = current($tokens)) {
			if ($token->is($take)) {
				$res .= $token->text;
			} elseif (!$token->is([T_DOC_COMMENT, T_WHITESPACE, T_COMMENT]) && $token->text !== '&') { // & of a function returning by reference
				break;
			}

			next($tokens);
		}

		return $res;
	}
}
