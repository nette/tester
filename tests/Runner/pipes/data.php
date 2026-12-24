<?php declare(strict_types=1);

/**
 * Returns binary data incl. NUL, CR, LF and Ctrl+Z, in which every 8 bytes are unique, so a gap or a wrong order shows.
 */
function getPipeData(int $size): string
{
	$res = '';
	for ($i = 0; strlen($res) < $size; $i++) {
		$res .= pack('CCnN', 0x1A, 0, ($i * 40503) & 0xFFFF, $i);
	}

	return substr($res, 0, $size);
}
