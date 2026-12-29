<?php declare(strict_types=1);

use Tester\Runner\PhpInterpreter;

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/Runner/PhpInterpreter.php';


Tester\Environment::setupFunctions();


/**
 * Creates an interpreter using the same configuration files as the current process.
 */
function createInterpreter(): PhpInterpreter
{
	$args = [];
	if (php_ini_scanned_files() === false) { // scanning of additional files is disabled
		$args[] = '-n';
	}

	if ($file = php_ini_loaded_file()) {
		array_push($args, '-c', $file);
	}

	return new PhpInterpreter(PHP_BINARY, $args);
}
