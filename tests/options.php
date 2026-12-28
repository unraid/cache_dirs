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

/* Versions before 3 saved the folders to include. */
check('an old list of folders is not used', args([]), args(['include'=>'Music,Movies']));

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
check('leaves out appdata under another name, and just that', [true, false], [has($args, '-e', 'con\[1\]'), has($args, '-e', 'appdata')]);
check('switches leave out nothing when they are off', false, in_array('-e', args(['skipSystem'=>'', 'appdata'=>'1', 'skipHidden'=>''], $docker('/mnt/user/appdata')), true));
check('a folder may be called *', ['*'], cachedirs_selected(['skipFolders'=>'*'], 'skipFolders'));
$args = args(['appdata'=>'1'], $docker('/mnt/user/appdata/'));
check('includes appdata', true, !has($args, '-e', 'appdata') && has($args, '-e', 'system') && !has($args, '-i'));

$args = args(['skipSystem'=>'']);
check('includes system', [false, true], [has($args, '-e', 'system'), has($args, '-e', 'appdata')]);
check('skips system when that is not saved', true, has(args([]), '-e', 'system'));
check('skips system when it is appdata', true, has(args(['skipSystem'=>''], $docker('/mnt/user/system')), '-e', 'system'));
foreach (['/mnt/user/system/docker', '/mnt/cache/system', '/mnt/disks/ssd/system/x'] as $path) check("$path is in system", true, cachedirs_in_system($path));
foreach (['', '/mnt/user/systems/x', '/mnt/user/docker/system', '/mnt/disks/system/docker', '/mnt/system/docker'] as $path) check("'$path' is not", false, cachedirs_in_system($path));
$inside = $docker('/mnt/user/system/appdata');
$args = args(['appdata'=>'1'], $inside);
check('appdata in system is skipped with it', [true, true], [has($args, '-e', 'system'), has($args, '-E', '/mnt/user/system/appdata')]);
check('not when system is not skipped', [false, false], [has(args(['appdata'=>'1', 'skipSystem'=>''], $inside), '-e', 'system'), has(args(['appdata'=>'1', 'skipSystem'=>''], $inside), '-E')]);
check('skips system by default', '1', cachedirs_defaults()['skipSystem']);

$args = args([], $docker('/mnt/user/docker/appdata'));
check('does not leave out a folder around appdata', [false, true], [has($args, '-e', 'docker'), has($args, '-E', '/mnt/user/docker/appdata')]);
check('unless appdata is included', false, has(args(['appdata'=>'1'], $docker('/mnt/user/docker/appdata')), '-E'));
$args = args(['skipFolders'=>'con', 'appdata'=>'1'], $docker('/mnt/user/con'));
check('only the switch counts for appdata', false, has($args, '-e', 'con'));
foreach (['/mnt/user/docker'=>'docker', '/mnt/fast/My images'=>'My images', '/mnt/user/Media/docker'=>'Media/docker', '/mnt/docker'=>'', '/mnt/disks/docker'=>'', '/mnt/disks/usb/docker'=>'', ''=>''] as $path=>$name) check("below the share $path", $name, cachedirs_below($path));
$image = fn($cfg, $path = '/mnt/user/docker') => args($cfg, $docker('/mnt/user/appdata'), $path);
check('leaves out a Docker share by its path, not on other drives', [false, true], [has($image([]), '-e', 'docker'), has($image([]), '-E', '/mnt/user/docker')]);
check('unless it is not skipped', false, has($image(['skipDocker'=>'']), '-E'));
check('have a switch', ['system', 'con', 'docker'], cachedirs_switched($docker('/mnt/user/con'), '/mnt/user/docker'));
check('have one deeper in a share', ['system', 'stuff/con', 'stuff/docker'], cachedirs_switched($docker('/mnt/user/stuff/con'), '/mnt/user/stuff/docker'));
/* What the page saves: folders to leave out. */
$args = $image(['skipFolders'=>'Music,I %3C3 it,docker,system', 'skipDocker'=>'', 'skipSystem'=>'']);
check('leaves out what was ticked', true, has($args, '-e', 'Music', '-e', 'I <3 it'));
check('but only the switches count for what has one', [false, false], [has($args, '-e', 'docker'), has($args, '-e', 'system')]);
check('all others are cached, also new ones', false, has($args, '-i'));
check('leaves out nothing else by default', ['-e', 'system', '-e', 'appdata', '-E', '/mnt/user/docker'], array_slice($image([]), -6));
check('nothing is ticked by default', '', cachedirs_defaults()['skipFolders']);

$tree = realpath(sys_get_temp_dir()).'/cachedirs_tree_'.getmypid();
foreach (['a/Movies/Old, 1/x', 'a/Movies/.git', 'b/Movies/New', "b/Movies/line\nbreak", "b/Movies/line\rbreak", 'b/Music', 'b/Closed', 'b/system'] as $dir) mkdir("$tree/$dir", 0777, true);
touch("$tree/a/Movies/file"); symlink("$tree/b/Music", "$tree/a/Movies/link"); symlink("$tree/b/Movies", "$tree/a/Linked");
$mounts = ["$tree/a", "$tree/b", "$tree/gone"];
chmod("$tree/b/Closed", 0);
if (posix_getuid()) check('one that cannot be read', null, cachedirs_folders($mounts, [], 'Closed'));
check('an empty one', [], cachedirs_folders($mounts, [], 'Music'));
check('folders at the top', ['Closed', 'Movies/', 'Music'], cachedirs_folders($mounts, ['system']));
check('folders in a folder, of all disks', ['Movies/.git', 'Movies/New', 'Movies/Old, 1/'], cachedirs_folders($mounts, []  , 'Movies'));
check('with only hidden folders inside', ['Closed', 'Movies/.', 'Music'], cachedirs_folders($mounts, ['system', 'Movies/New', 'Movies/Old, 1']));
check('with nothing but folders that have a switch', ['Closed', 'Movies', 'Music'], cachedirs_folders($mounts, ['system', 'Movies/.git', 'Movies/New', 'Movies/Old, 1']));
check('not one with a switch', ['Movies/.git', 'Movies/New'], cachedirs_folders($mounts, ['Movies/Old, 1'], 'Movies'));
foreach (['Movies/../../b', '..', '.', '/Movies', 'Movies/', 'Linked', 'Movies/link', 'Movies/file', 'Nothing', "Movies\0"] as $dir) check("lists nothing for ".json_encode($dir), null, cachedirs_folders($mounts, [], $dir));
chmod("$tree/b/Closed", 0755);
exec('rm -r '.escapeshellarg($tree));
check('safe in a script', '["\u003C/script\u003E \u0026 ü"]', cachedirs_json(['</script> & ü']));
check('no folders are a list too', '[]', cachedirs_json([]));

check('spaces at the ends of a name', [' Movies/Old ', '%20'], cachedirs_selected(['skipFolders'=>'%20Movies/Old%20,%2520'], 'skipFolders'));
$args = $image(['skipFolders'=>'Music,Movies/Old%2C [1],docker/x,system/y,Movies']);
check('leaves out folders in a folder', [true, true, true], [has($args, '-e', 'Music'), has($args, '-e', 'Movies/Old, [1]'), has($args, '-e', 'Movies')]);
check('only the switches count for what is inside theirs', [false, false], [has($args, '-e', 'docker/x'), has($args, '-e', 'system/y')]);
check('also deeper in a share', ['Media/apps', 'Media/data2'], cachedirs_excluded(['skipFolders'=>'Media/data,Media/data/x,Media/apps,Media/data2'], ['/mnt/user/Media/data', 'Media', false], ''));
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
$args = args(['skipFolders'=>'My Movies,a[b]*(c)', 'depth'=>'07', 'minDepth'=>'2']);
check('folder with space', true, has($args, '-e', 'My Movies'));
check('folder with special characters', true, has($args, '-e', 'a\[b\]\*\(c\)'));
check('folder with comma', true, has(args(['skipFolders'=>'Movies%2C HD,Music']), '-e', 'Movies, HD', '-e', 'Music'));
foreach (['A,B', 'A%2CB', '100% Movies', 'A%252CB', 'I <3 Music', 'A &lt; B', '50%3C'] as $name) check("folder $name survives saving", [$name, 'Music'], cachedirs_selected(['skipFolders'=>cachedirs_encode($name).',Music'], 'skipFolders'));
check('percent sign entered by hand', ['100% Movies'], cachedirs_selected(['skipFolders'=>'100% Movies'], 'skipFolders'));
check('escaped quotes', ['-e', 'My "Old" \\ Movies\\x', '-e', 'a\\"b'], cachedirs_split('-e "My \\"Old\\" \\\\ Movies\\x" -e \'a\\"b\''));
check('empty argument', ['-a', ''], cachedirs_split('-a ""'));
check('leading zero', true, has($args, '-d', '7'));
/* In an onchange or onclick the ids and names of the fields hide functions with the same name. */
$page = file_get_contents(__DIR__.'/../source/FolderCachingSettings.page');
/* Unraid turns & into &amp; there, also in PHP. */
check('no PHP with & in the text of the page', 0, preg_match('/<\?(?:(?!\?>).)*&(?:(?!\?>).)*\?>/s', explode('<form markdown="1"', $page, 2)[1]));
preg_match_all('/ on(?:change|click|input)=\\\\?"(\w+)\(/', $page, $called);
preg_match_all('/ (?:id|name)="(\w+)"/', $page, $fields);
preg_match_all("/cachedirs_(?:switch|number_input|radios)\\((?:\\\$cfg, )?'(\w+)'/", $page, $made);
check('page calls functions', ['done', 'openTerminal', 'showPoolList', 'showPressure', 'showTree', 'tickFolders'], (function($names) { sort($names); return $names; })(array_unique($called[1])));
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
check('eleven switches', 11, count($switches));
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
