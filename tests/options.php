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
function problem(array $cfg): string {
	try { cachedirs_args($cfg); } catch (InvalidArgumentException $e) { return $e->getMessage(); }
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
check('flash option', [false, true], [in_array('-f', cachedirs_args([]), true), in_array('-f', cachedirs_args(['flash'=>'-f']), true)]);
check('no disks', [], cachedirs_mounts([]));
check('names of the pools', ['cache', 'odd', 'tank'], cachedirs_pools($disks));
$array = ['/mnt/disk1', '/mnt/disk11', '/mnt/disk4', '/mnt/disk5'];
foreach (['a flash pool'=>[['cache'], ['/mnt/cache']], 'a pool that is gone'=>[['gone'], []], 'no pool'=>[[''], []]] as $what => [$pools, $extra])
	check("array and $what", [], array_merge(array_diff($found = array_keys(cachedirs_mounts($disks, true, false, $pools)), $array, $extra), array_diff(array_merge($array, $extra), $found)));
check('a chosen pool has all its devices', ['nvme0n1', 'nvme1n1'], cachedirs_mounts($disks, true, false, ['cache'])['/mnt/cache']);
check('chosen pools', true, has(cachedirs_args(['flash'=>'pools', 'pools'=>'cache,my%2Cpool']), '-o', 'cache', '-o', 'my,pool'));
check('no pool chosen', true, has(cachedirs_args(['flash'=>'pools', 'pools'=>'']), '-o', ''));
check('a list that is not in use', false, in_array('-o', cachedirs_args(['flash'=>'', 'pools'=>'cache']), true));

check('a star stands for all folders', cachedirs_args(['depth'=>'07', 'minDepth'=>'2']), cachedirs_args(['include'=>'*', 'depth'=>'07', 'minDepth'=>'2']));


$args = cachedirs_args([]);
check('all folders by default', false, in_array('-i', $args, true));
check('default exclusions', true, has($args, '-e', 'appdata') && has($args, '-e', 'system'));
check('adaptive by default', true, has($args, '-c', '4', '-d', '0'));
check('fixed, unlimited', true, has(cachedirs_args(['adaptive'=>'0', 'depth'=>'']), '-D', '0'));
check('"unlimited" depth', true, has(cachedirs_args(['adaptive'=>'0', 'depth'=>'Unlimited']), '-D', '0'));
$args = cachedirs_args(['include'=>'My Movies,a[b]*(c)', 'depth'=>'07', 'minDepth'=>'2']);
check('folder with space', true, has($args, '-i', 'My Movies'));
check('folder with special characters', true, has($args, '-i', 'a\[b\]\*\(c\)'));
check('folder with comma', true, has(cachedirs_args(['include'=>'Movies%2C HD,Music']), '-i', 'Movies, HD', '-i', 'Music'));
foreach (['A,B', 'A%2CB', '100% Movies', 'A%252CB'] as $name) check("folder $name survives saving", [$name, 'Music'], cachedirs_selected(['include'=>cachedirs_encode($name).',Music']));
check('percent sign saved by an old version', ['100% Movies'], cachedirs_selected(['include'=>'100% Movies']));
check('escaped quotes', ['-e', 'My "Old" \\ Movies\\x', '-e', 'a\\"b'], cachedirs_split('-e "My \\"Old\\" \\\\ Movies\\x" -e \'a\\"b\''));
check('empty argument', ['-a', ''], cachedirs_split('-a ""'));
check('leading zero', true, has($args, '-d', '7'));
/* In an onchange or onclick the ids and names of the fields hide functions with the same name. */
$page = file_get_contents(__DIR__.'/../source/FolderCachingSettings.page');
preg_match_all('/ on(?:change|click)="(\w+)\(/', $page, $called);
preg_match_all('/ (?:id|name)="(\w+)"/', $page, $fields);
preg_match_all("/cachedirs_(?:switch|number_input)\\(\\\$cfg, '(\w+)'/", $page, $made);
check('page calls functions', ['done', 'openTerminal', 'showFolderList', 'showPoolList', 'tickFolders'], (function($names) { sort($names); return $names; })(array_unique($called[1])));
check('page has fields', true, in_array('service', $made[1]) && in_array('flash', $fields[1]) && in_array('maximum', $made[1]));
check('not hidden by a field', [], array_values(array_intersect($called[1], array_merge($fields[1], $made[1]))));
/* What each switch saves when it is on, and when it is off. */
preg_match_all("/cachedirs_switch\\(\\\$cfg, '(\w+)', _\\('[^']*'\\), '([^']*)', '([^']*)'\\)/", $page, $found, PREG_SET_ORDER);
$switches = array_column($found, null, 1);
$saved = fn($name, $on) => cachedirs_args([$name => $switches[$name][$on ? 2 : 3]]);
check('five switches', 5, count($switches));
check('switch service', ['1', '0'], array_slice($switches['service'], 2));
check('switch log', true, has($saved('log', true), '-l', 'on') && has($saved('log', false), '-l', 'off'));
check('switch suspend pauses', true, !has($saved('suspend', true), '-S') && has($saved('suspend', false), '-S'));
check('switch shares', true, has($saved('shares', true), '-u') && !has($saved('shares', false), '-u'));
check('switch adaptive', true, has($saved('adaptive', true), '-c') && has($saved('adaptive', false), '-D'));
check('interval', true, has(cachedirs_args(['maximum'=>'20']), '-M', '20'));
check('ignores settings that are gone', cachedirs_args([]), cachedirs_args(['mulithreaded'=>'-T','diskIdleTimer'=>'9','scanTimeoutIdle'=>'9','scanTimeoutBusy'=>'x','scanTimeoutStable'=>'9','minimum'=>'20','ulimit'=>'9']));
check('unless entered by hand', true, has(cachedirs_args(['other'=>'-T -W 9']), '-T', '-W', '9'));
check('flags', true, count(array_intersect(['-S','-u'], cachedirs_args(['suspend'=>'-S','shares'=>'-u']))) === 2);
check('documented -a example', true, has(cachedirs_args(['other'=>"-a '-noleaf -name \"*Old\" -prune -o -print' -e \"My Folder\""]), '-a', '-noleaf -name "*Old" -prune -o -print', '-e', 'My Folder'));
check('no shell expansion', true, has(cachedirs_args(['other'=>'-e $(reboot)']), '-e', '$(reboot)') || problem(['other'=>'-e $(reboot)']) !== '');
check('attached value', true, has(cachedirs_args(['other'=>'-Z20 -u']), '-Z20', '-u'));
foreach (['as is'=>'other="-e "My \"Old\" Movies""', 'escaped'=>'other="-e \"My \\\\\"Old\\\\\" Movies\""'] as $how => $line)
	check("escaped quotes saved $how", ['-e', 'My "Old" Movies'], array_slice(cachedirs_args(cachedirs_unescape(parse_ini_string($line, false, INI_SCANNER_RAW))), -2));
foreach (['as is'=>'other="-e "My Movies""', 'escaped'=>'other="-e \\"My Movies\\""'] as $how => $line)
	check("double quotes saved $how", ['-e', 'My Movies'], array_slice(cachedirs_args(cachedirs_unescape(parse_ini_string($line, false, INI_SCANNER_RAW))), -2));
foreach (['-q', '-F', '-uq', '-L', '-C x', 'stray', '-e', "-a '-noleaf", '--help'] as $other) check("rejects $other", true, problem(['other'=>$other]) !== '');
check('rejects bad number', true, problem(['depth'=>'50k']) !== '');

exit($failed ? 1 : 0);
?>
