<?PHP
/* Copyright 2026, Lime Technology.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 */

/* Have cache_dirs -L make its zip file in memory, and hand it to the browser. */
$folder = '/tmp/cache_dirs_zip.'.bin2hex(random_bytes(6));
mkdir($folder, 0700);
register_shutdown_function(function() use ($folder) {
	array_map('unlink', glob("$folder/*"));
	rmdir($folder);
});

exec('CACHE_DIRS_ZIP_DIR='.escapeshellarg($folder).' '.escapeshellarg(dirname(__DIR__).'/scripts/cache_dirs').' -L 2>&1', $output, $failed);
$zip = glob("$folder/*.zip")[0] ?? '';
if ($failed || !$zip) {
	http_response_code(500);
	header('Content-Type: text/plain');
	exit("The diagnostics could not be made.\n".implode("\n", $output)."\n");
}
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="'.basename($zip).'"');
header('Content-Length: '.filesize($zip));
readfile($zip);
?>
