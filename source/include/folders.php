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

/* The folders in one folder, for the tree on the settings page. */
require_once __DIR__.'/cachedirs.php';
$disks = @parse_ini_file(CACHEDIRS_DISKS, true, INI_SCANNER_RAW) ?: [];
$folders = cachedirs_choices(cachedirs_config(), $disks, (string)($_GET['dir'] ?? ''));
if ($folders === null) http_response_code(404);
header('Content-Type: application/json');
echo cachedirs_json($folders ?? []);
?>
