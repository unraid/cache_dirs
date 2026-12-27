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

/* Shared by the settings page, rc.cachedirs and cache_dirs.
 *
 *   php cachedirs.php mounts [flash] [pool=<name> ...] | saved
 *                              one line per scannable mount: <path> TAB <device> [<device> ...]
 *                              flash: also flash storage, pool: of the pools only these,
 *                              saved: what the saved settings say
 *   php cachedirs.php args     cache_dirs arguments for the saved settings, NUL terminated
 */

const CACHEDIRS_SKIP    = ['appdata', 'system', '.Recycle.Bin'];
const CACHEDIRS_FLASH   = '/boot/config/plugins/dynamix.cache.dirs/dynamix.cache.dirs.cfg';
const CACHEDIRS_DEFAULT = __DIR__.'/../default.cfg';
const CACHEDIRS_DISKS   = '/var/local/emhttp/disks.ini';

/* Mounted array disks and pools holding at least one hard disk, with their devices.
 * Flash storage never spins, so it is left out unless asked for with $flash. A device
 * is only taken for flash when emhttp says so explicitly. When $pools is given, only the
 * pools with these names are used, whatever they consist of. The contents of a missing or
 * disabled array disk are computed from all others. */
function cachedirs_mounts(array $disks, bool $mounted = true, bool $flash = false, ?array $pools = null): array {
	$mounts = [];
	/* What a failed array disk is computed from: the good data disks and one parity disk. */
	$array = [];
	$parity = false;
	foreach ($disks as $disk) {
		if (!in_array($disk['type'] ?? '', ['Data', 'Parity']) || empty($disk['device']) || ($disk['status'] ?? 'DISK_OK') !== 'DISK_OK') continue;
		if ($disk['type'] === 'Parity' && $parity) continue;
		if ($disk['type'] === 'Parity') $parity = true;
		$array[] = $disk['device'];
	}
	foreach ($disks as $slot => $disk) {
		$name = $disk['name'] ?? $slot;
		if (!in_array($disk['type'] ?? '', ['Data', 'Cache'])) continue;
		if ($mounted && ($disk['fsStatus'] ?? '') !== 'Mounted') continue;
		$chosen = $pools !== null && $disk['type'] === 'Cache';
		if ($chosen && !in_array((string)$name, $pools, true)) continue;
		$devices = [];
		$spins = $flash || $chosen;
		foreach ($disks as $key => $member) {
			/* Further members of pool "tank" occupy the slots tank2, tank3, ... */
			$owner = $member['name'] ?? $key;
			if ($disk['type'] === 'Cache') $owner = preg_replace('/(?<=\D)\d+$/', '', $owner);
			if ($owner !== $name && ($member['name'] ?? $key) !== $name) continue;
			if (($member['type'] ?? '') !== $disk['type'] || empty($member['device'])) continue;
			$devices[] = $member['device'];
			if (($member['rotational'] ?? '') !== '0') $spins = true;
		}
		if ($disk['type'] === 'Data' && (!$devices || ($disk['status'] ?? 'DISK_OK') !== 'DISK_OK')) {
			$devices = $array;
			$spins = true;
		}
		if ($spins && $devices) $mounts["/mnt/$name"] = $devices;
	}
	return $mounts;
}

/* Names of all mounted pools. */
function cachedirs_pools(array $disks): array {
	$names = [];
	$mounts = cachedirs_mounts($disks, true, true);
	foreach ($disks as $slot => $disk) {
		$name = $disk['name'] ?? $slot;
		if (($disk['type'] ?? '') === 'Cache' && isset($mounts["/mnt/$name"])) $names[] = $name;
	}
	natcasesort($names);
	return array_values($names);
}

/* The last two arguments of cachedirs_mounts for the saved settings. */
function cachedirs_storage(array $cfg): array {
	$mode = $cfg['flash'] ?? '';
	return [$mode === '-f', $mode === 'pools' ? cachedirs_selected($cfg, 'pools') : null];
}

/* Top level folders on the given mounts. */
function cachedirs_folders(array $mounts): array {
	$folders = [];
	foreach ($mounts as $mount) {
		foreach (@scandir($mount) ?: [] as $name) {
			if ($name !== '.' && $name !== '..' && is_dir("$mount/$name") && !is_link("$mount/$name")) $folders[$name] = true;
		}
	}
	$folders = array_diff(array_map('strval', array_keys($folders)), CACHEDIRS_SKIP);
	natcasesort($folders);
	return array_values($folders);
}

/* The saved selection is separated by commas, so those in a name are encoded. */
function cachedirs_encode(string $name): string {
	return strtr($name, ['%'=>'%25', ','=>'%2C']);
}

/* Any other percent sign is from a version that did not encode names. */
function cachedirs_selected(array $cfg, string $key = 'include'): array {
	/* Other versions of this plugin may have saved a star for all folders. */
	if (trim($cfg[$key] ?? '') === '*') return [];
	$names = array_filter(array_map('trim', explode(',', $cfg[$key] ?? '')), 'strlen');
	return array_map(fn($name) => strtr($name, ['%25'=>'%', '%2C'=>',']), array_values($names));
}

/* Match a folder name literally where cache_dirs expects a pattern. */
function cachedirs_literal(string $name): string {
	return preg_replace('/[][\\\\*?()|!+@]/', '\\\\$0', $name);
}

/* Split like a shell does, without expanding anything. */
function cachedirs_split(string $text): array {
	$words = [];
	$word = null;
	$length = strlen($text);
	for ($i = 0; $i < $length; $i++) {
		$char = $text[$i];
		if (ctype_space($char)) {
			if ($word !== null) $words[] = $word;
			$word = null;
		} elseif ($char === "'" || $char === '"') {
			for ($i++; $i < $length && $text[$i] !== $char; $i++) {
				/* Between double quotes a backslash escapes only a double quote or a backslash. */
				if ($char === '"' && $text[$i] === '\\' && in_array($text[$i + 1] ?? '', ['"', '\\'])) $i++;
				$word .= $text[$i];
			}
			if ($i >= $length) throw new InvalidArgumentException("User defined options: missing closing $char");
			$word ??= '';
		} else {
			if ($char === '\\' && $i + 1 < $length) $char = $text[++$i];
			$word .= $char;
		}
	}
	if ($word !== null) $words[] = $word;
	return $words;
}

/* Options that end cache_dirs, or keep it in the foreground, cannot run as a service. */
function cachedirs_check_other(array $words): void {
	for ($i = 0; $i < count($words); $i++) {
		$word = $words[$i];
		if (!preg_match('/^-[^-]/', $word)) throw new InvalidArgumentException("User defined options: unexpected '$word'");
		for ($j = 1; $j < strlen($word); $j++) {
			$flag = $word[$j];
			if (strpos('acdDeilmMoptUWXYZ', $flag) !== false) {
				if ($j === strlen($word) - 1 && !isset($words[++$i])) throw new InvalidArgumentException("User defined options: -$flag needs a value");
				break;
			}
			if (strpos('BbfSsTuvwz', $flag) === false) throw new InvalidArgumentException("User defined options: -$flag cannot be used here");
		}
	}
}

function cachedirs_number(array $cfg, string $key, string $label): ?int {
	$value = trim($cfg[$key] ?? '');
	if ($value === '') return null;
	if (!ctype_digit($value)) throw new InvalidArgumentException("$label: '$value' is not a whole number");
	return (int)$value;
}

/* Translate the saved settings to cache_dirs arguments. */
function cachedirs_args(array $cfg): array {
	$args = ['-z', '-l', ($cfg['log'] ?? '') === 'on' ? 'on' : 'off'];
	if (($cfg['suspend'] ?? '') === '-S') $args[] = '-S';
	if (($cfg['shares'] ?? '') === '-u') $args[] = '-u';
	[$flash, $pools] = cachedirs_storage($cfg);
	if ($flash) $args[] = '-f';
	/* An empty name stands for no pool at all. */
	if ($pools !== null) foreach ($pools ?: [''] as $pool) array_push($args, '-o', $pool);
	/* The key was misspelled from the start; saved settings depend on it. */
	if (($cfg['mulithreaded'] ?? '') === '-T') $args[] = '-T';

	$numbers = [
		'cachePressure'     => ['-p', 'Cache pressure'],
		'diskIdleTimer'     => ['-W', 'Wait for a disk in use'],
		'scanTimeoutIdle'   => ['-X', 'Timeout while reading folders into memory'],
		'scanTimeoutBusy'   => ['-Y', 'Timeout for the first scan'],
		'scanTimeoutStable' => ['-Z', 'Timeout when all folders are in memory'],
		'ulimit'            => ['-U', 'Memory limit'],
	];
	foreach ($numbers as $key => [$flag, $label]) {
		$value = cachedirs_number($cfg, $key, $label);
		if ($value !== null) array_push($args, $flag, (string)$value);
	}

	$minimum = cachedirs_number($cfg, 'minimum', 'Interval while reading folders into memory') ?? 1;
	$maximum = cachedirs_number($cfg, 'maximum', 'Interval when all folders are in memory') ?? 10;
	array_push($args, '-m', (string)$minimum, '-M', (string)max($minimum, $maximum));

	/* The help text used to suggest entering 'unlimited'. */
	if (strcasecmp(trim($cfg['depth'] ?? ''), 'unlimited') === 0) $cfg['depth'] = '0';
	$depth = cachedirs_number($cfg, 'depth', 'Maximum depth') ?? 0;
	if (($cfg['adaptive'] ?? '1') === '1') {
		array_push($args, '-c', (string)max(1, cachedirs_number($cfg, 'minDepth', 'Minimum depth') ?? 4));
		array_push($args, '-d', (string)$depth);
	} else {
		array_push($args, '-D', (string)$depth);
	}

	$folders = cachedirs_selected($cfg);
	if ($folders) {
		foreach ($folders as $folder) array_push($args, '-i', cachedirs_literal($folder));
	} else {
		/* No selection means every folder, including those created later. */
		foreach (CACHEDIRS_SKIP as $folder) array_push($args, '-e', $folder);
	}

	$other = cachedirs_split($cfg['other'] ?? '');
	cachedirs_check_other($other);
	return array_merge($args, $other);
}

/* Some Unraid versions save a double quote as \", others save it as is. In that case it is not escaped. */
function cachedirs_unescape(array $cfg): array {
	return array_map(fn($value) => preg_match('/(?<!\\\\)(\\\\\\\\)*"/', $value) ? $value : preg_replace('/\\\\(["\\\\])/', '$1', $value), $cfg);
}

function cachedirs_config(): array {
	$cfg = @parse_ini_file(CACHEDIRS_DEFAULT, false, INI_SCANNER_RAW) ?: [];
	if (is_file(CACHEDIRS_FLASH)) {
		$saved = @parse_ini_file(CACHEDIRS_FLASH, false, INI_SCANNER_RAW);
		if ($saved === false) throw new InvalidArgumentException('The settings file cannot be read');
		$cfg = array_replace($cfg, $saved);
	}
	return cachedirs_unescape($cfg);
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	try {
		switch ($argv[1] ?? '') {
		case 'mounts':
			$disks = @parse_ini_file(CACHEDIRS_DISKS, true, INI_SCANNER_RAW);
			if ($disks === false) throw new InvalidArgumentException('The disk list cannot be read');
			/* The status may lag behind while the array starts, cache_dirs checks the mounts itself. */
			$pools = array_values(array_map(fn($arg) => substr($arg, 5), preg_grep('/^pool=/', $argv)));
			$storage = in_array('saved', $argv, true) ? cachedirs_storage(cachedirs_config()) : [in_array('flash', $argv, true), $pools ?: null];
			foreach (cachedirs_mounts($disks, false, ...$storage) as $mount => $devices) echo $mount, "\t", implode(' ', $devices), "\n";
			break;
		case 'args':
			foreach (cachedirs_args(cachedirs_config()) as $arg) echo $arg, "\0";
			break;
		default:
			throw new InvalidArgumentException('Usage: cachedirs.php mounts|args');
		}
	} catch (InvalidArgumentException $e) {
		fwrite(STDERR, $e->getMessage()."\n");
		exit(1);
	}
}
?>
