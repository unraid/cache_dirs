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
 *   php cachedirs.php args [start]
 *                              cache_dirs arguments for the saved settings, NUL terminated
 *                              start: fails when folder caching is off
 */

const CACHEDIRS_DEFAULT = __DIR__.'/../default.cfg';
const CACHEDIRS_DOCKER  = '/boot/config/docker.cfg';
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

/* The disks behind a block device: /dev/sdb1 is on sdb, an encrypted one on what it is made from.
 * An image is a file on some other disk, so there is no disk of its own. The tests have only images. */
function cachedirs_disks_behind(string $name, string $sys = '/sys/class/block'): array {
	$path = realpath("$sys/$name");
	if ($name === '' || !$path) return [];
	if ($parts = glob("$path/slaves/*")) return array_merge(...array_map(fn($part) => cachedirs_disks_behind(basename($part), $sys), $parts));
	if (is_file("$path/partition")) return cachedirs_disks_behind(basename(dirname($path)), $sys);
	return is_dir("$path/loop") && !getenv('CACHE_DIRS_TEST_LOOP') ? [] : [$name];
}

/* The drives that Unassigned Devices has mounted, with their disks. $table is /proc/mounts.
 * Network shares and images are left out. No disks means that they could not be determined. */
function cachedirs_unassigned(string $table): array {
	$mounts = [];
	foreach (explode("\n", $table) as $line) {
		[$source, $mount, $type] = array_map('stripcslashes', explode(' ', $line)) + ['', '', ''];
		if (!preg_match('#^/mnt/disks/[^/"[:cntrl:]]+$#', $mount)) continue;
		unset($mounts[$mount]);
		$names = [];
		if ($type === 'zfs') {
			exec('zpool list -vHLP '.escapeshellarg(explode('/', $source)[0]).' 2>/dev/null', $list, $failed);
			if ($failed) $mounts[$mount] = [];
			foreach (preg_grep('#^\s+/dev/#', $list) as $member) $names[] = basename(strtok(trim($member), "\t "));
			$list = [];
		} elseif (strncmp($source, '/dev/', 5) === 0) {
			$names[] = basename(realpath($source) ?: $source);
			/* All members, when there are several. */
			if ($type === 'btrfs') foreach (glob("/sys/fs/btrfs/*/devices/$names[0]") as $member) $names = array_map('basename', glob(dirname($member).'/*'));
		}
		$disks = array_unique(array_merge([], ...array_map(fn($name) => cachedirs_disks_behind($name), $names)));
		if ($disks) $mounts[$mount] = array_values($disks);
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

/* Where Docker keeps the data of the containers: the path from its settings, and the name of the
 * top level folder. That one also holds other things when the path is longer, then $own is false. */
function cachedirs_appdata(string $file = CACHEDIRS_DOCKER): array {
	$docker = @parse_ini_file($file, false, INI_SCANNER_RAW) ?: [];
	$path = rtrim(trim($docker['DOCKER_APP_CONFIG_PATH'] ?? ''), '/');
	/* Not one of the places for drives and shares from elsewhere. */
	if (!preg_match('#^/mnt/(?!(?:disks|remotes|rootshare|addons)/)[^/]+/([^/]+)(/.*)?$#', $path, $part)) return ['', 'appdata', true];
	return [$path, $part[1], !isset($part[2])];
}

/* Where Docker keeps its images when that is a folder, or nothing when it is an image file.
 * It can have a whole pool to itself. */
function cachedirs_docker_folder(string $file = CACHEDIRS_DOCKER): string {
	$docker = @parse_ini_file($file, false, INI_SCANNER_RAW) ?: [];
	$path = rtrim(trim($docker['DOCKER_IMAGE_FILE'] ?? ''), '/');
	return ($docker['DOCKER_IMAGE_TYPE'] ?? '') === 'folder' && preg_match('#^/mnt/(?!(?:user0?|disks)$|(?:remotes|rootshare|addons)(?:/|$))[^/]#', $path) ? $path : '';
}

/* For the settings page. The label of a row is not tied to its field, so each field gets its name
   for screen readers. An on/off switch. A browser sends nothing for a box without a tick, then the
   hidden value counts. It sends neither of them when the switch is disabled, so what was saved stays. */
function cachedirs_switch($cfg, $name, $label, $on, $off, $disabled = false) {
	$disabled = $disabled ? ' disabled' : '';
	$checked = ($cfg[$name] ?? '') === $on ? ' checked' : '';
	return "<input type=\"hidden\" name=\"$name\" value=\"$off\"$disabled><input type=\"checkbox\" role=\"switch\" class=\"cd-switch\" name=\"$name\" value=\"$on\" aria-label=\"$label\"$checked$disabled>";
}

/* Whether a path is in the top level folder system, on a share, disk, pool or unassigned drive. */
function cachedirs_in_system(string $path): bool {
	return preg_match('#^/mnt/(?:disks/[^/]+|(?!disks/)[^/]+)/system(?:/|$)#', $path) === 1;
}

/* Including appdata means nothing while it is in the folder system and that one is skipped. */
function cachedirs_appdata_included(array $cfg, array $appdata): bool {
	$skipped = ($cfg['skipSystem'] ?? '1') === '1' && cachedirs_in_system($appdata[0]);
	return ($cfg['appdata'] ?? '') === '1' && !$skipped;
}

/* A path without the disk, pool or share at its start, or nothing. */
function cachedirs_below(string $path): string {
	return preg_match('#^/mnt/(?!(?:disks|remotes|rootshare|addons)/)[^/]+/(.+)$#', $path, $part) ? $part[1] : '';
}

/* Folders that have a switch. They are not in the tree on the page, only the switch counts. */
function cachedirs_switched(array $appdata, string $docker): array {
	return array_values(array_filter(['system', cachedirs_below($appdata[0]) ?: $appdata[1], cachedirs_below($docker)], 'strlen'));
}

/* The folders ticked on the page, to leave out: top level folders like Movies, and others like Movies/Old. */
function cachedirs_excluded(array $cfg, array $appdata, string $docker): array {
	$switched = cachedirs_switched($appdata, $docker);
	return array_values(array_filter(cachedirs_selected($cfg, 'skipFolders'), function($folder) use ($switched) {
		foreach ($switched as $parent) if (strncmp("$folder/", "$parent/", strlen($parent) + 1) === 0) return false;
		return true;
	}));
}

/* Folders that a switch leaves out. The Docker folder is left out by its path. */
function cachedirs_skipped(array $cfg, array $appdata): array {
	$skip = ($cfg['skipSystem'] ?? '1') === '1' ? ['system'] : [];
	if ($appdata[2] && !cachedirs_appdata_included($cfg, $appdata)) $skip[] = $appdata[1];
	return $skip;
}

/* The folders on the given mounts to choose from: at the top, or in the folder $dir. One that has folders inside
 * ends with a slash, and with /. when these are all hidden. Symbolic links are not scanned, so they are neither
 * listed nor followed. Only find can tell a folder without reading about each file. A folder with two links has no
 * folders inside, so there is no need to look for them among many files. Filesystems that do not count have one link.
 * Nothing is returned when it is not there or cannot be read. */
function cachedirs_folders(array $mounts, array $hidden, string $dir = ''): ?array {
	if (strpos($dir, "\0") !== false) return null;
	$paths = array_map(fn($mount) => $dir === '' ? $mount : "$mount/$dir", $mounts);
	$paths = array_values(array_filter($paths, fn($path) => realpath($path) === $path && is_dir($path)));
	if (!$paths) return null;
	$find = proc_open(array_merge(['find'], $paths, ['-mindepth', '1', '-maxdepth', '2', '-type', 'd', '-print0', '-links', '2', '-prune']), [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
	if (!$find) return null;
	$folders = $inside = [];
	$hidden = array_flip($hidden);
	$top = array_flip($paths);
	foreach (explode("\0", stream_get_contents($pipes[1]), -1) as $path) {
		/* A folder, or one inside of it. */
		$path = implode('/', array_slice(explode('/', $path), isset($top[substr($path, 0, (int)strrpos($path, '/'))]) ? -1 : -2));
		/* The settings file cannot hold a line break, and the browser cannot send back what is not UTF-8. */
		if (!preg_match('/^[^[:cntrl:]]+$/Du', $path) || isset($hidden[$dir === '' ? $path : "$dir/$path"])) continue;
		[$name, $child] = explode('/', $path) + [1 => ''];
		if ($child === '') $folders[$name] = $dir === '' ? $name : "$dir/$name";
		elseif ($child[0] !== '.') $inside[$name] = '/';
		else $inside[$name] ??= '/.';
	}
	fclose($pipes[1]);
	/* When only some could not be read, show the others. */
	if (proc_close($find) !== 0 && !$folders) return null;
	natcasesort($folders);
	return array_map(fn($name) => $folders[$name].($inside[$name] ?? ''), array_keys($folders));
}

/* The mounts with folders to choose from, for the saved settings. */
function cachedirs_choice_mounts(array $cfg, array $disks): array {
	$docker = cachedirs_docker_folder();
	$mounts = array_keys(cachedirs_mounts($disks, true, ...cachedirs_storage($cfg)));
	if (($cfg['unassigned'] ?? '') === '-x') $mounts = array_merge($mounts, array_keys(cachedirs_unassigned(file_get_contents('/proc/mounts'))));
	/* It can have a pool to itself. */
	return ($cfg['skipDocker'] ?? '1') === '1' ? array_diff($mounts, [$docker]) : $mounts;
}

function cachedirs_choices(array $cfg, array $disks, string $dir = ''): ?array {
	return cachedirs_folders(cachedirs_choice_mounts($cfg, $disks), cachedirs_switched(cachedirs_appdata(), cachedirs_docker_folder()), $dir);
}

/* Also safe inside a script on the page. */
function cachedirs_json(array $list): string {
	return json_encode($list, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/* The saved selection is separated by commas, so those in a name are encoded. So is what
 * parse_plugin_cfg takes for HTML: it would remove everything after a < from the settings. */
const CACHEDIRS_ENCODED = ['%'=>'%25', ','=>'%2C', '<'=>'%3C', '&'=>'%26'];
function cachedirs_encode(string $name): string {
	return strtr($name, CACHEDIRS_ENCODED);
}

/* Any other percent sign is from a version that did not encode names. */
function cachedirs_selected(array $cfg, string $key): array {
	$names = array_filter(array_map('trim', explode(',', $cfg[$key] ?? '')), 'strlen');
	/* The page encodes a space at the start or end, it would get lost here. */
	return array_map(fn($name) => strtr($name, array_flip(CACHEDIRS_ENCODED) + ['%20'=>' ']), array_values($names));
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
			if (strpos('acdDeEilmMoptUWXYZ', $flag) !== false) {
				if ($j === strlen($word) - 1 && !isset($words[++$i])) throw new InvalidArgumentException("User defined options: -$flag needs a value");
				break;
			}
			if (strpos('BbfHISsTuvwxz', $flag) === false) throw new InvalidArgumentException("User defined options: -$flag cannot be used here");
		}
	}
}

function cachedirs_number(array $cfg, string $key, string $label): ?int {
	$value = trim($cfg[$key] ?? '');
	if ($value === '') return null;
	if (!ctype_digit($value)) throw new InvalidArgumentException("$label: '$value' is not a whole number");
	return (int)$value;
}

function cachedirs_pressure(int $value): int {
	return max(1, min(100, $value));
}

/* Translate the saved settings to cache_dirs arguments. */
function cachedirs_args(array $cfg, ?array $appdata = null, ?string $docker = null): array {
	$appdata ??= cachedirs_appdata();
	$docker ??= cachedirs_docker_folder();
	$args = ['-z', '-l', ($cfg['log'] ?? '') === 'on' ? 'on' : 'off'];
	if (($cfg['suspend'] ?? '') === '-S') $args[] = '-S';
	if (($cfg['shares'] ?? '') === '-u') $args[] = '-u';
	if (($cfg['skipHidden'] ?? '-H') === '-H') $args[] = '-H';
	if (($cfg['viewFiles'] ?? '-I') === '-I') $args[] = '-I';
	if (($cfg['unassigned'] ?? '') === '-x') $args[] = '-x';
	[$flash, $pools] = cachedirs_storage($cfg);
	if ($flash) $args[] = '-f';
	/* An empty name stands for no pool at all. */
	if ($pools !== null) foreach ($pools ?: [''] as $pool) array_push($args, '-o', $pool);

	$pressure = cachedirs_number($cfg, 'cachePressure', 'Cache pressure');
	/* The page has a slider for it. Earlier versions also accepted 0, which can crash the system. */
	if ($pressure !== null) array_push($args, '-p', (string)cachedirs_pressure($pressure));
	$interval = cachedirs_number($cfg, 'maximum', 'Seconds between scans');
	if ($interval !== null) array_push($args, '-M', (string)$interval);

	/* Not on the page any more, and tuned for the scanner before version 3, so ignored when saved:
	   mulithreaded, diskIdleTimer, scanTimeoutIdle, scanTimeoutBusy, scanTimeoutStable, minimum
	   and ulimit. Their options still work when entered by hand. */

	/* The help text used to suggest entering 'unlimited'. */
	if (strcasecmp(trim($cfg['depth'] ?? ''), 'unlimited') === 0) $cfg['depth'] = '0';
	$depth = cachedirs_number($cfg, 'depth', 'Maximum depth') ?? 0;
	if (($cfg['adaptive'] ?? '1') === '1') {
		array_push($args, '-c', (string)max(1, cachedirs_number($cfg, 'minDepth', 'Minimum depth') ?? 4));
		array_push($args, '-d', (string)$depth);
	} else {
		array_push($args, '-D', (string)$depth);
	}

	/* Versions before 3 saved the folders to include. That is not used any more, it left out new ones. */
	$out = array_merge(cachedirs_skipped($cfg, $appdata), cachedirs_excluded($cfg, $appdata, $docker));
	foreach (array_unique($out) as $folder) {
		/* Only the name of a top level folder is a pattern. */
		array_push($args, '-e', strpos($folder, '/') === false ? cachedirs_literal($folder) : $folder);
	}

	/* Deeper than a top level folder, it is left out without what is around it. */
	if (!$appdata[2] && !cachedirs_appdata_included($cfg, $appdata)) array_push($args, '-E', $appdata[0]);
	if ($docker !== '' && ($cfg['skipDocker'] ?? '1') === '1') array_push($args, '-E', $docker);

	$other = cachedirs_split($cfg['other'] ?? '');
	cachedirs_check_other($other);
	return array_merge($args, $other);
}

/* Some Unraid versions save a double quote as \", others save it as is. In that case it is not escaped. */
function cachedirs_unescape(array $cfg): array {
	return array_map(fn($value) => preg_match('/(?<!\\\\)(\\\\\\\\)*"/', $value) ? $value : preg_replace('/\\\\(["\\\\])/', '$1', $value), $cfg);
}

/* The saved settings on top of the defaults. The page, the status and the scanner all read them here,
 * so that they never see different ones. */
function cachedirs_config(): array {
	global $docroot;
	$docroot ??= ($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '/usr/local/emhttp';
	if (!function_exists('parse_plugin_cfg')) require_once "$docroot/webGui/include/Wrappers.php";
	try {
		$cfg = @parse_plugin_cfg('dynamix.cache.dirs', false, INI_SCANNER_RAW);
	} catch (TypeError $error) {
		/* Before Unraid 7.2 it cannot handle a damaged file. Use the defaults, as later versions do. */
		$cfg = cachedirs_defaults();
	}
	return cachedirs_unescape($cfg);
}

function cachedirs_defaults(): array {
	return @parse_ini_file(CACHEDIRS_DEFAULT, false, INI_SCANNER_RAW) ?: [];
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
		case 'unassigned':
			foreach (cachedirs_unassigned(file_get_contents('/proc/mounts')) as $mount => $devices) echo $mount, "\t", implode(' ', $devices), "\n";
			break;
		case 'args':
			$cfg = cachedirs_config();
			/* rc.cachedirs only starts when the file says it is on. */
			if (in_array('start', $argv, true) && ($cfg['service'] ?? '') !== '1') throw new InvalidArgumentException('The settings file cannot be read');
			foreach (cachedirs_args($cfg) as $arg) echo $arg, "\0";
			break;
		default:
			throw new InvalidArgumentException('Usage: cachedirs.php mounts|unassigned|args');
		}
	} catch (InvalidArgumentException $e) {
		fwrite(STDERR, $e->getMessage()."\n");
		exit(1);
	}
}
?>
