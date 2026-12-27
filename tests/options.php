<?PHP
/* Checks of source/include/cachedirs.php that need no Unraid server. */
require __DIR__.'/../source/include/cachedirs.php';

$failed = 0;
function check(string $what, $expected, $actual): void {
	global $failed;
	if ($expected === $actual) { echo "ok   $what\n"; return; }
	$failed++;
	echo "FAIL $what\n  expected ".json_encode($expected)."\n  actual   ".json_encode($actual)."\n";
}
function has(array $args, string ...$part): bool {
	for ($i = 0; $i <= count($args) - count($part); $i++) if (array_slice($args, $i, count($part)) === $part) return true;
	return false;
}
/* Not the Docker settings of the machine that runs this. */
const NO_APPDATA = ['', 'appdata', true];
function args(array $cfg, array $appdata = NO_APPDATA, string $docker = ''): array {
	return cachedirs_args($cfg, $appdata, $docker);
}
function problem(array $cfg): string {
	try { args($cfg); } catch (InvalidArgumentException $e) { return $e->getMessage(); }
	return '';
}
function disk($name, $type, $device, $rotational, $status = 'Mounted') {
	return ['name'=>$name, 'type'=>$type, 'device'=>$device, 'rotational'=>$rotational, 'fsStatus'=>$status];
}

$disks = [
	'parity' => disk('parity', 'Parity', 'sda', '1', '-'),
	'parity2'=> disk('parity2', 'Parity', 'sdk', '1', '-'),
	'disk1'  => disk('disk1', 'Data', 'sdb', '1'),
	'disk2'  => disk('disk2', 'Data', 'sdc', '0'),
	'disk3'  => disk('disk3', 'Data', 'sdd', '1', 'Not mounted'),
	'disk11' => disk('disk11', 'Data', 'sde', '1'),
	'cache'  => disk('cache', 'Cache', 'nvme0n1', '0'),
	'cache2' => disk('cache2', 'Cache', 'nvme1n1', '0', '-'),
	'tank'   => disk('tank', 'Cache', 'sdf', '0'),
	'tank2'  => disk('tank2', 'Cache', 'sdg', '1', '-'),
	'tank3'  => disk('tank3', 'Cache', '', '', '-'),
	'disk4'  => disk('disk4', 'Data', '', ''),
	'disk5'  => disk('disk5', 'Data', 'sdj', '0') + ['status'=>'DISK_DSBL'],
	'odd'    => ['name'=>'odd', 'type'=>'Cache', 'device'=>'sdh', 'fsStatus'=>'Mounted'],
	'flash'  => disk('flash', 'Flash', 'sdi', '1'),
];
check('mounts', ['/mnt/disk1'=>['sdb'], '/mnt/disk11'=>['sde'], '/mnt/tank'=>['sdf','sdg'], '/mnt/disk4'=>['sda','sdb','sdc','sdd','sde'], '/mnt/disk5'=>['sda','sdb','sdc','sdd','sde'], '/mnt/odd'=>['sdh']], cachedirs_mounts($disks));
check('candidates while the array starts', true, isset(cachedirs_mounts($disks, false)['/mnt/disk3']));
check('with flash storage', true, isset(cachedirs_mounts($disks, true, true)['/mnt/cache'], cachedirs_mounts($disks, true, true)['/mnt/disk2']));
check('flash option', [false, true], [in_array('-f', args([]), true), in_array('-f', args(['flash'=>'-f']), true)]);
check('no disks', [], cachedirs_mounts([]));
/* As in /sys: a disk and an image, each with a partition, and an encrypted partition. */
$sys = sys_get_temp_dir().'/cachedirs'.getmypid();
foreach (['sdb/sdb1', 'loop0/loop0p1', 'loop0/loop', 'dm-0/slaves/sdb1', 'dm-1/slaves/loop0p1'] as $folder) mkdir("$sys/$folder", 0755, true);
foreach (['sdb/sdb1', 'loop0/loop0p1'] as $part) {
	touch("$sys/$part/partition");
	symlink($part, "$sys/".basename($part));
}
foreach (['sdb'=>['sdb'], 'sdb1'=>['sdb'], 'dm-0'=>['sdb'], 'loop0'=>[], 'loop0p1'=>[], 'dm-1'=>[], 'gone'=>[]] as $name => $behind) check("disk behind $name", $behind, cachedirs_disks_behind($name, $sys));
exec('rm -r '.escapeshellarg($sys));
check('names of the pools', ['cache', 'odd', 'tank'], cachedirs_pools($disks));
$array = ['/mnt/disk1', '/mnt/disk11', '/mnt/disk4', '/mnt/disk5'];
foreach (['a flash pool'=>[['cache'], ['/mnt/cache']], 'a pool that is gone'=>[['gone'], []], 'no pool'=>[[''], []]] as $what => [$pools, $extra])
	check("array and $what", [], array_merge(array_diff($found = array_keys(cachedirs_mounts($disks, true, false, $pools)), $array, $extra), array_diff(array_merge($array, $extra), $found)));
check('a chosen pool has all its devices', ['nvme0n1', 'nvme1n1'], cachedirs_mounts($disks, true, false, ['cache'])['/mnt/cache']);
check('chosen pools', true, has(args(['flash'=>'pools', 'pools'=>'cache,my%2Cpool']), '-o', 'cache', '-o', 'my,pool'));
check('no pool chosen', true, has(args(['flash'=>'pools', 'pools'=>'']), '-o', ''));
check('a list that is not in use', false, in_array('-o', args(['flash'=>'', 'pools'=>'cache']), true));

check('a star stands for all folders', args(['depth'=>'07', 'minDepth'=>'2']), args(['include'=>'*', 'depth'=>'07', 'minDepth'=>'2']));


$args = args([]);
check('all folders by default', false, in_array('-i', $args, true));
check('default exclusions', true, has($args, '-e', 'appdata') && has($args, '-e', 'system'));
$docker = function($path) {
	$file = tempnam(sys_get_temp_dir(), 'docker');
	file_put_contents($file, "DOCKER_ENABLED=\"yes\"\nDOCKER_APP_CONFIG_PATH=\"$path\"\n");
	$appdata = cachedirs_appdata($file);
	unlink($file);
	return $appdata;
};
check('appdata from the Docker settings', ['/mnt/user/containers', 'containers', true], $docker('/mnt/user/containers/'));
check('appdata on a pool', ['/mnt/fast/My data', 'My data', true], $docker('/mnt/fast/My data'));
check('appdata in another folder', ['/mnt/user/docker/appdata', 'docker', false], $docker('/mnt/user/docker/appdata/'));
foreach (['', '/mnt/user/', '/mnt/disks/usb/appdata', '/appdata'] as $path) check("appdata when Docker has '$path'", ['', 'appdata', true], $docker($path));
check('appdata without Docker settings', ['', 'appdata', true], cachedirs_appdata('/nowhere/docker.cfg'));
$args = args([], $docker('/mnt/user/con[1]'));
check('leaves out appdata under another name', true, has($args, '-e', 'appdata') && has($args, '-e', 'con\[1\]'));
$args = args(['appdata'=>'1'], $docker('/mnt/user/appdata/'));
check('includes appdata', true, !has($args, '-e', 'appdata') && has($args, '-e', 'system') && !has($args, '-i'));
check('adds appdata to the selected folders', true, has(args(['appdata'=>'1', 'include'=>'Music'], $docker('/mnt/user/appdata/')), '-i', 'Music', '-i', 'appdata'));
check('not unless asked to', false, has(args(['include'=>'Music'], $docker('/mnt/user/appdata/')), '-i', 'appdata'));
$args = args([], $docker('/mnt/user/docker/appdata'));
check('does not leave out a folder around appdata', [false, true], [has($args, '-e', 'docker'), has($args, '-E', '/mnt/user/docker/appdata')]);
check('unless appdata is included', false, has(args(['appdata'=>'1'], $docker('/mnt/user/docker/appdata')), '-E'));
$args = args(['include'=>'Music,con'], $docker('/mnt/user/con'));
check('caches appdata that was ticked', [true, false], [has($args, '-i', 'con'), has($args, '-n', 'con')]);
check('leaves out the same on unassigned drives', true, has($args, '-n', 'appdata') && has($args, '-n', 'system'));
check('but not a folder added by hand', false, has(args(['include'=>'Music', 'other'=>'-i system']), '-e'));
check('offers appdata when it was ticked', ['appdata', 'system', '.Recycle.Bin'], cachedirs_left_out(['include'=>'Music,con'], $docker('/mnt/user/con')));
check('on the page', 1, substr_count(file_get_contents(__DIR__.'/../source/FolderCachingSettings.page'), "cachedirs_folders(\$scanned, cachedirs_left_out(['appdata'=>''] + \$cfg, \$appdata))"));
$image = function($type, $path) {
	$file = tempnam(sys_get_temp_dir(), 'docker');
	file_put_contents($file, "DOCKER_IMAGE_TYPE=\"$type\"\nDOCKER_IMAGE_FILE=\"$path\"\n");
	$folder = cachedirs_docker_folder($file);
	unlink($file);
	return $folder;
};
check('Docker folder', '/mnt/user/system/docker', $image('folder', '/mnt/user/system/docker/'));
check('Docker image file', '', $image('xfs', '/mnt/user/system/docker/docker-xfs.img'));
check('Docker folder elsewhere', '', $image('folder', '/var/lib/docker'));
check('Docker has a pool to itself', '/mnt/docker', $image('folder', '/mnt/docker/'));
check('Docker has a drive to itself', '/mnt/disks/docker', $image('folder', '/mnt/disks/docker/'));
foreach (['/mnt/user/', '/mnt/disks', '/mnt/', '/mnt/remotes/docker', '/mnt/addons/docker/x'] as $path) check("no Docker folder is $path", '', $image('folder', $path));
check('no Docker settings', '', cachedirs_docker_folder('/nowhere/docker.cfg'));
check('skips the Docker folder by default', true, has(args([], NO_APPDATA, '/mnt/user/system/docker'), '-E', '/mnt/user/system/docker'));
check('unless told not to', false, has(args(['skipDocker'=>''], NO_APPDATA, '/mnt/user/system/docker'), '-E'));
check('nothing to skip with an image file', false, has(args([], NO_APPDATA, ''), '-E'));
check('adaptive by default', true, has($args, '-c', '4', '-d', '0'));
check('fixed, unlimited', true, has(args(['adaptive'=>'0', 'depth'=>'']), '-D', '0'));
check('"unlimited" depth', true, has(args(['adaptive'=>'0', 'depth'=>'Unlimited']), '-D', '0'));
$args = args(['include'=>'My Movies,a[b]*(c)', 'depth'=>'07', 'minDepth'=>'2']);
check('folder with space', true, has($args, '-i', 'My Movies'));
check('folder with special characters', true, has($args, '-i', 'a\[b\]\*\(c\)'));
check('folder with comma', true, has(args(['include'=>'Movies%2C HD,Music']), '-i', 'Movies, HD', '-i', 'Music'));
foreach (['A,B', 'A%2CB', '100% Movies', 'A%252CB', 'I <3 Music', 'A &lt; B', '50%3C'] as $name) check("folder $name survives saving", [$name, 'Music'], cachedirs_selected(['include'=>cachedirs_encode($name).',Music']));
check('percent sign saved by an old version', ['100% Movies'], cachedirs_selected(['include'=>'100% Movies']));
check('escaped quotes', ['-e', 'My "Old" \\ Movies\\x', '-e', 'a\\"b'], cachedirs_split('-e "My \\"Old\\" \\\\ Movies\\x" -e \'a\\"b\''));
check('empty argument', ['-a', ''], cachedirs_split('-a ""'));
check('leading zero', true, has($args, '-d', '7'));
/* In an onchange or onclick the ids and names of the fields hide functions with the same name. */
$page = file_get_contents(__DIR__.'/../source/FolderCachingSettings.page');
preg_match_all('/ on(?:change|click|input)=\\\\?"(\w+)\(/', $page, $called);
preg_match_all('/ (?:id|name)="(\w+)"/', $page, $fields);
preg_match_all("/cachedirs_(?:switch|number_input|radios)\\((?:\\\$cfg, )?'(\w+)'/", $page, $made);
check('page calls functions', ['done', 'openTerminal', 'showFolderList', 'showPoolList', 'showPressure', 'tickFolders'], (function($names) { sort($names); return $names; })(array_unique($called[1])));
check('page has fields', true, in_array('service', $made[1]) && in_array('flash', $made[1]) && in_array('maximum', $made[1]));
check('not hidden by a field', [], array_values(array_intersect($called[1], array_merge($fields[1], $made[1]))));
preg_match("/cachedirs_radios\('flash', .*?\[(.*)\]\)/", $page, $radios);
preg_match_all("/'([^']*)' =>/", $radios[1] ?? '', $values);
check('choices of storage', ['', '-f', 'pools'], $values[1]);
/* What each switch saves when it is on, and when it is off. */
preg_match_all("/cachedirs_switch\\(\\\$cfg, '(\w+)', _\\('[^']*'\\), '([^']*)', '([^']*)'(?:, [^)]*)?\\)/", $page, $found, PREG_SET_ORDER);
$switches = array_column($found, null, 1);
$saved = fn($name, $on) => args([$name => $switches[$name][$on ? 2 : 3]]);
check('a switch in the page that is off saves its hidden value', 1, preg_match('/^<input type="hidden" name="a" value="0"><input type="checkbox" [^>]*name="a" value="1"[^>]*>$/', cachedirs_switch(['a'=>'0'], 'a', 'A', '1', '0')));
check('and a disabled one saves nothing', 2, preg_match_all('/<input [^>]* disabled>/', cachedirs_switch(['a'=>'1'], 'a', 'A', '1', '0', true)));
check('ten switches', 10, count($switches));
check('switch service', ['1', '0'], array_slice($switches['service'], 2));
check('switch log', true, has($saved('log', true), '-l', 'on') && has($saved('log', false), '-l', 'off'));
check('switch suspend pauses', true, !has($saved('suspend', true), '-S') && has($saved('suspend', false), '-S'));
check('switch shares', true, has($saved('shares', true), '-u') && !has($saved('shares', false), '-u'));
check('switch hidden', true, has($saved('skipHidden', true), '-H') && !has($saved('skipHidden', false), '-H'));
check('hidden folders are skipped by default', true, has(args([]), '-H'));
check('switch view files', true, has($saved('viewFiles', true), '-I') && !has($saved('viewFiles', false), '-I'));
check('switch unassigned', true, has($saved('unassigned', true), '-x') && !has($saved('unassigned', false), '-x') && !has(args([]), '-x'));
check('a drive with unknown disks', ['/mnt/disks/z'=>[]], cachedirs_unassigned("cachedirs_gone /mnt/disks/z zfs rw 0 0\n"));
check('only drives are unassigned drives', [], cachedirs_unassigned("//nas/films /mnt/disks/films cifs rw 0 0\n/dev/sdzz9 /mnt/disks/gone xfs rw 0 0\ntmpfs /mnt/disks tmpfs rw 0 0\n/dev/sda1 /mnt/disks/a/b xfs rw 0 0\n"));
check('switch adaptive', true, has($saved('adaptive', true), '-c') && has($saved('adaptive', false), '-D'));
check('interval', true, has(args(['maximum'=>'20']), '-M', '20'));
check('ignores settings that are gone', args([]), args(['mulithreaded'=>'-T','diskIdleTimer'=>'9','scanTimeoutIdle'=>'9','scanTimeoutBusy'=>'x','scanTimeoutStable'=>'9','minimum'=>'20','ulimit'=>'9']));
check('unless entered by hand', true, has(args(['other'=>'-T -W 9']), '-T', '-W', '9'));
check('flags', true, count(array_intersect(['-S','-u'], args(['suspend'=>'-S','shares'=>'-u']))) === 2);
check('documented -a example', true, has(args(['other'=>"-a '-noleaf -name \"*Old\" -prune -o -print' -e \"My Folder\""]), '-a', '-noleaf -name "*Old" -prune -o -print', '-e', 'My Folder'));
check('no shell expansion', true, has(args(['other'=>'-e $(reboot)']), '-e', '$(reboot)') || problem(['other'=>'-e $(reboot)']) !== '');
check('attached value', true, has(args(['other'=>'-Z20 -u']), '-Z20', '-u'));
foreach (['as is'=>'other="-e "My \"Old\" Movies""', 'escaped'=>'other="-e \"My \\\\\"Old\\\\\" Movies\""'] as $how => $line)
	check("escaped quotes saved $how", ['-e', 'My "Old" Movies'], array_slice(args(cachedirs_unescape(parse_ini_string($line, false, INI_SCANNER_RAW))), -2));
foreach (['as is'=>'other="-e "My Movies""', 'escaped'=>'other="-e \\"My Movies\\""'] as $how => $line)
	check("double quotes saved $how", ['-e', 'My Movies'], array_slice(args(cachedirs_unescape(parse_ini_string($line, false, INI_SCANNER_RAW))), -2));
foreach (['-q', '-F', '-uq', '-L', '-C x', 'stray', '-e', "-a '-noleaf", '--help'] as $other) check("rejects $other", true, problem(['other'=>$other]) !== '');
foreach (['0'=>'1', '1'=>'1', '7'=>'7', '50'=>'50', '100'=>'100', '500'=>'100'] as $saved => $used) check("cache pressure $saved", true, has(args(['cachePressure'=>(string)$saved]), '-p', (string)$used));
check('cache pressure by default', false, has(args(['cachePressure'=>'']), '-p'));
check('higher cache pressure by hand', ['-p', '200'], array_slice(args(['cachePressure'=>'10', 'other'=>'-p 200']), -2));
check('rejects bad number', true, problem(['depth'=>'50k']) !== '');

/* The page and the scanner must see the same settings, so there is one way to read them. Only the
   service script looks for itself whether it is on, and the diagnostics copy the file. */
$readers = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../source', FilesystemIterator::SKIP_DOTS)) as $file) {
	foreach (file($file) as $line) if (preg_match('/dynamix\.cache\.dirs\.cfg|parse_plugin_cfg\(|^\$cfg\s*=/', $line)) $readers[] = basename($file).': '.trim($line);
}
sort($readers);
check('one way to read the settings', [
	'FolderCachingSettings.page: $cfg = cachedirs_config();',
	'cache_dirs: cp /boot/config/plugins/dynamix.cache.dirs/dynamix.cache.dirs.cfg "$work/settings.cfg" 2>/dev/null',
	"cachedirs.php: \$cfg = @parse_plugin_cfg('dynamix.cache.dirs', false, INI_SCANNER_RAW);",
	'rc.cachedirs: saved=/boot/config/plugins/dynamix.cache.dirs/dynamix.cache.dirs.cfg',
], $readers);
check('off without saved settings', '0', cachedirs_defaults()['service']);

exit($failed ? 1 : 0);
?>
