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

/* What the scanner is doing. Part of the settings page, which also fetches it again and again. */
$docroot ??= ($_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp');
if (!function_exists('_')) {
	$_SERVER['REQUEST_URI'] = 'settings';
	require_once "$docroot/webGui/include/Translations.php";
}
require_once __DIR__.'/cachedirs.php';

/* Written by cache_dirs: why it does not run, and one file for each disk or pool. */
function cachedirs_scans(): array {
	$scans = array_filter(array_map(fn($file) => @parse_ini_file($file, false, INI_SCANNER_RAW), glob('/var/run/cache_dirs/*.ini') ?: []));
	usort($scans, fn($a, $b) => strnatcmp($a['mount'], $b['mount']));
	return $scans;
}

/* A translation is HTML already, only what comes from elsewhere has to be escaped. */
function cachedirs_message(string $icon, string $color, string $html): string {
	return "<p class=\"cd-message\"><i class=\"fa fa-fw $icon $color\"></i> $html</p>";
}

function cachedirs_row(array $scan): string {
	$states = [
		'cached'  => ['fa-check-circle', 'green-text',  _('In memory')],
		'reading' => ['fa-refresh',      'orange-text', _('Reading from disk')],
		'slow'    => ['fa-hourglass-half', 'orange-text', _('Not finished, taking more time')],
		'waiting' => ['fa-moon-o',       'orange-text', _('Incomplete, waiting until the disk is awake')],
		'paused'  => ['fa-pause-circle', 'orange-text', _('Paused for the mover')],
	];
	[$icon, $color, $text] = $states[$scan['state']] ?? ['fa-question-circle', 'orange-text', htmlspecialchars($scan['state'])];
	/* A complete scan with a problem had to skip something, see the log. */
	$problem = $scan['problem'] ?? '';
	if ($scan['complete'] && $problem != '') {
		[$icon, $color, $text] = ['fa-warning', 'orange-text', _('Some could not be read').': '.htmlspecialchars($problem)];
	}
	$levels = $scan['depth'] == 9999 ? _('All') : htmlspecialchars($scan['depth']);
	return '<tr><td>'.htmlspecialchars(basename($scan['mount'])).'</td>'
		."<td class=\"cd-state\"><i class=\"fa fa-fw $icon $color\"></i> $text</td>"
		.'<td class="cd-number">'.$levels.'</td>'
		.'<td class="cd-number">'.number_format((int)$scan['entries']).'</td>'
		.'<td class="cd-number cd-last">'.number_format($scan['milliseconds'] / 1000, 2).' s</td></tr>';
}

function cachedirs_status(): string {
	try {
		$cfg = cachedirs_config();
	} catch (InvalidArgumentException $error) {
		return cachedirs_message('fa-times-circle', 'red-text', htmlspecialchars($error->getMessage()));
	}
	$status = @parse_ini_file('/var/run/cache_dirs.status', false, INI_SCANNER_RAW) ?: [];
	if (isset($status['error'])) return cachedirs_message('fa-times-circle', 'red-text', _('Not started').': '.htmlspecialchars($status['error']));
	if (($cfg['service'] ?? '') != 1) return cachedirs_message('fa-power-off', '', _('Folder caching is off'));
	if (isset($status['message'])) return cachedirs_message('fa-info-circle', '', htmlspecialchars($status['message']));
	$scans = cachedirs_scans();
	if (!$scans) {
		if (exec('pgrep -f "scripts/cache_dirs -z"')) return cachedirs_message('fa-refresh', 'orange-text', _('First scan is running'));
		$var = @parse_ini_file('/var/local/emhttp/var.ini', false, INI_SCANNER_RAW) ?: [];
		/* In maintenance mode, and while the array starts or stops, it is right that nothing runs. */
		return ($var['fsState'] ?? '') === 'Started' && ($var['startMode'] ?? '') === 'Normal'
			? cachedirs_message('fa-warning', 'orange-text', _('Not running, although the array is started. The system log may tell why.'))
			: cachedirs_message('fa-stop-circle', '', _('Not running. It starts together with the array.'));
	}
	return '<table class="unraid cd-status"><thead><tr><td>'._('Storage').'</td><td class="cd-state">'._('State').'</td><td class="cd-number">'._('Levels')
		.'</td><td class="cd-number">'._('Files and folders').'</td><td class="cd-number cd-last">'._('Last scan').'</td></tr></thead><tbody>'
		.implode('', array_map('cachedirs_row', $scans)).'</tbody></table>';
}

echo cachedirs_status();
?>
