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

/* Files like .DS_Store, see the setting. Nothing is known before the first look at them. */
function cachedirs_view_files(array $scan): string {
	$found = $scan['view_files'] ?? '';
	$cached = $scan['view_files_cached'] ?? '';
	if ($found === '') return '-';
	/* ZFS does not tell. */
	if ($cached === '') return number_format((int)$found).' '._('found');
	$text = number_format((int)$cached).' '._('in memory');
	return $found > $cached ? $text.', '.number_format($found - $cached).' '._('not') : $text;
}

function cachedirs_row(array $scan, bool $view_files): string {
	$states = [
		'cached'  => ['fa-check-circle', 'green-text',  _('In memory')],
		'reading' => ['fa-refresh',      'orange-text', _('Loading into memory')],
		'slow'    => ['fa-hourglass-half', 'orange-text', _('Not finished, taking more time')],
		'waiting' => ['fa-moon-o',       'orange-text', _('Incomplete, waiting until the disk is awake')],
		'paused'  => ['fa-pause-circle', 'orange-text', _('Paused for the mover')],
	];
	[$icon, $color, $text] = $states[$scan['state']] ?? ['fa-question-circle', 'orange-text', htmlspecialchars($scan['state'])];
	if ($scan['state'] === 'cached' && ($scan['folders'] ?? '') === '0' && $scan['entries'] === '0') {
		$empty = ($scan['found'] ?? '') === '0';
		[$icon, $color, $text] = ['fa-minus-circle', '', $empty ? _('Nothing to cache, there are no folders') : _('Nothing to cache, all folders are left out')];
	}
	/* A complete scan with a problem had to skip something, see the log. */
	$problem = $scan['problem'] ?? '';
	if ($scan['complete'] && $problem != '') {
		[$icon, $color, $text] = ['fa-warning', 'orange-text', _('Some could not be read').': '.htmlspecialchars($problem)];
	}
	/* What it wrote last says nothing when it was killed, or ran out of memory. A normal stop removes
	   the lock file first. */
	$pid = $scan['pid'] ?? '';
	if ($pid !== '' && !str_contains((string)@file_get_contents("/proc/$pid/cmdline"), 'cache_dirs') && file_exists('/var/lock/cache_dirs.LCK')) {
		[$icon, $color, $text] = ['fa-times-circle', 'red-text', _('Stopped unexpectedly. Turn folder caching off and on again.')];
	}
	$levels = $scan['depth'] == 9999 ? _('All') : htmlspecialchars($scan['depth']);
	return '<tr><td>'.htmlspecialchars(substr($scan['mount'], strlen('/mnt/'))).'</td>'
		."<td class=\"cd-state\"><i class=\"fa fa-fw $icon $color\"></i> $text</td>"
		.'<td class="cd-number">'.$levels.'</td>'
		.'<td class="cd-number">'.number_format((int)$scan['entries']).'</td>'
		.($view_files ? '<td class="cd-number">'.cachedirs_view_files($scan).'</td>' : '')
		.'<td class="cd-number cd-last">'.number_format($scan['milliseconds'] / 1000, 2).' s</td></tr>';
}

function cachedirs_running(): bool {
	/* From the start of the line, or it may find the shell that runs pgrep. */
	return (bool)exec('pgrep -f "^[^ ]*bash [^ ]*/scripts/cache_dirs -z"');
}

function cachedirs_status(): string {
	$cfg = cachedirs_config();
	$status = @parse_ini_file('/var/run/cache_dirs.status', false, INI_SCANNER_RAW) ?: [];
	if (isset($status['error'])) return cachedirs_message('fa-times-circle', 'red-text', _('Not started').': '.htmlspecialchars($status['error']));
	if (($cfg['service'] ?? '') != 1) {
		/* For a damaged file these are the defaults, so it only seems to be off. The first scan may not have written anything yet. */
		if (cachedirs_scans() || cachedirs_running()) return cachedirs_message('fa-warning', 'orange-text', _('Still running, although the settings say that it is off. If this stays, the settings file may be damaged. Check the settings below, then click Apply.'));
		return cachedirs_message('fa-power-off', '', _('Folder caching is off'));
	}
	if (isset($status['message'])) return cachedirs_message('fa-info-circle', '', htmlspecialchars($status['message']));
	$scans = cachedirs_scans();
	if (!$scans) {
		if (cachedirs_running()) return cachedirs_message('fa-refresh', 'orange-text', _('First scan is running'));
		$var = @parse_ini_file('/var/local/emhttp/var.ini', false, INI_SCANNER_RAW) ?: [];
		/* In maintenance mode, and while the array starts or stops, it is right that nothing runs. */
		return ($var['fsState'] ?? '') === 'Started' && ($var['startMode'] ?? '') === 'Normal'
			? cachedirs_message('fa-warning', 'orange-text', _('Not running, although the array is started. The system log may tell why.'))
			: cachedirs_message('fa-stop-circle', '', _('Not running. It starts together with the array.'));
	}
	$view_files = ($cfg['viewFiles'] ?? '-I') === '-I';
	return '<table class="unraid cd-status"><thead><tr><td>'._('Storage').'</td><td class="cd-state">'._('State').'</td><td class="cd-number">'._('Levels')
		.'</td><td class="cd-number">'._('Files and folders').'</td>'
		.($view_files ? '<td class="cd-number">'._('Folder view files').'</td>' : '').'<td class="cd-number cd-last">'._('Last scan').'</td></tr></thead><tbody>'
		.implode('', array_map(fn($scan) => cachedirs_row($scan, $view_files), $scans)).'</tbody></table>';
}

echo cachedirs_status();
?>
