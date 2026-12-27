#!/bin/bash
#
# Runs the plugin against loop mounted disks. Replaces files below /usr/local/emhttp, /boot
# and /mnt: use a disposable Linux machine, never a server in use.
#
# The CACHE_DIRS_TEST_MACHINE variable must be set to confirm that.
#
cd "$(dirname "$0")/.." || exit 1
[[ $EUID -eq 0 && -n $CACHE_DIRS_TEST_MACHINE && ! -e /etc/unraid-version ]] || {
	echo "Run as root with CACHE_DIRS_TEST_MACHINE=1 on a disposable Linux machine"
	exit 1
}

plugin=/usr/local/emhttp/plugins/dynamix.cache.dirs
rc=$plugin/scripts/rc.cachedirs
cache_dirs=$plugin/scripts/cache_dirs
cfg=/boot/config/plugins/dynamix.cache.dirs/dynamix.cache.dirs.cfg
status=/var/run/cache_dirs.status
pressure=/proc/sys/vm/vfs_cache_pressure
work=$(mktemp -d)
failed=0
loops=()

check() {
	if "${@:2}"; then echo "ok   $1"; else echo "FAIL $1"; failed=1; grep -H . /var/run/cache_dirs/*.ini | sed "s/^/       /"; tail -n 12 /var/log/cache_dirs.log | sed "s/^/       /"; fi
}
not() { ! "$@"; }
# usage: state disk key value
state() { grep -q "^$2=\"$3\"" "/var/run/cache_dirs/$1.ini"; }
cached() { state "$1" state cached && state "$1" complete 1; }
stays_cached() { local i; for i in {1..12}; do cached "$1" || return 1; sleep 0.5; done; }
logged() { grep -q -- "$1" /var/log/cache_dirs.log; }
# usage: within seconds command...
within() {
	local end=$((SECONDS + $1))
	until "${@:2}" 2>/dev/null; do
		((SECONDS < end)) || return 1
		sleep 0.5
	done
}
# usage: page_says text: in the status on the settings page
page_says() { php -r 'if (!function_exists("_")) { function _($text) { return $text; } } include "/usr/local/emhttp/plugins/dynamix.cache.dirs/include/status.php";' | grep -qF -- "$1"; }
running() { pgrep -f "$cache_dirs( |\$)" >/dev/null; }
settings() {
	rm -f /var/log/cache_dirs*
	cp source/default.cfg "$cfg"
	local setting
	for setting; do
		sed -i "/^${setting%%=*}=/d" "$cfg"
		echo "${setting%%=*}=\"${setting#*=}\"" >>"$cfg"
	done
}
cleanup() {
	$rc stop &>/dev/null
	umount /mnt/disk1 /mnt/disk2 /mnt/fast /mnt/tank 2>/dev/null
	local loop
	for loop in "${loops[@]}"; do losetup -d "$loop"; done
	rm -rf "$work"
}
trap cleanup EXIT

mkdir -p /usr/local/emhttp/plugins /var/local/emhttp "$(dirname $cfg)" /boot/logs
rm -rf $plugin
cp -r source $plugin
chmod +x $plugin/scripts/* $plugin/event/*

# An array of an XFS and an ext4 disk, a pool of one flash device, and a mirrored btrfs pool
# usage: disk slot type rotational status
disk() {
	truncate -s 400M "$work/$1.img"
	loop=$(losetup -f --show "$work/$1.img")
	loops+=("$loop")
	printf '["%s"]\nname="%s"\ntype="%s"\ndevice="%s"\nrotational="%s"\nfsStatus="%s"\nspundown="0"\n' \
		"$1" "$1" "$2" "${loop#/dev/}" "$3" "$4" >>/var/local/emhttp/disks.ini
}
: >/var/local/emhttp/disks.ini
disk disk1 Data 1 Mounted && mkfs.xfs -q "$loop"
disk disk2 Data 1 Mounted && mkfs.ext4 -q -E lazy_itable_init=0,lazy_journal_init=0 "$loop"
disk fast Cache 0 Mounted && mkfs.ext4 -q -E lazy_itable_init=0,lazy_journal_init=0 "$loop"
disk tank Cache 1 Mounted
disk tank2 Cache 1 -
mkfs.btrfs -q -m raid1 -d raid1 "${loops[3]}" "${loops[4]}"
btrfs device scan >/dev/null
mkdir -p /mnt/{disk1,disk2,fast,tank}
mount -o noatime "${loops[0]}" /mnt/disk1
mount -o noatime "${loops[1]}" /mnt/disk2
mount -o noatime "${loops[2]}" /mnt/fast
mount -o noatime "${loops[3]}" /mnt/tank
rmdir /mnt/disk2/lost+found /mnt/fast/lost+found
mkdir -p /mnt/tank/Music/t
for i in {1..300}; do mkdir "/mnt/tank/Music/t/$i"; touch "/mnt/tank/Music/t/$i/song"; done
mkdir -p "/mnt/disk1/My Movies/a/b/c/d/e/f" /mnt/disk1/Music/x "/mnt/disk2/My Movies/z" /mnt/disk1/appdata/deep "/mnt/disk2/we[ir]d *" /mnt/fast/onlyfast
mkdir -p "/mnt/disk2/My Movies/z/1/2/3/4"
for dir in z z/1 z/1/2 z/1/2/3 z/1/2/3/4; do touch "/mnt/disk2/My Movies/$dir/"file{1..10}; done
dd if=/dev/zero of=/mnt/disk2/busy bs=64k count=4 2>/dev/null
for i in {1..300}; do mkdir -p "/mnt/disk1/Music/x/$i"; touch "/mnt/disk1/Music/x/$i/song" "/mnt/disk1/My Movies/a/$i"; done
# Many, because XFS reads the inodes of 32 neighbours at once
touch /mnt/disk1/loose{1..400}
sync

echo 100 >$pressure
rm -f /var/log/cache_dirs*

# Replace find during scans. It still answers the check of the arguments at the start, and lists
# the top level folders.
find_with() {
	printf '#!/bin/bash\n[[ "$*" == */mnt/*-links* && "$*" != *-mindepth* ]] || exec /usr/bin/find "$@"\n%s\n' "$1" >"$work/find"
	chmod +x "$work/find"
}
# Reads from the second disk, bypassing the cache
read_disk2='dd if=/mnt/disk2/busy of=/dev/null bs=64k count=4 iflag=direct 2>/dev/null'
spundown() { sed -i "s/^spundown=.*/spundown=\"$1\"/" /var/local/emhttp/disks.ini; }
# usage: reads_of n: completed reads of the n-th disk
reads_of() { awk '{print $1}' "/sys/block/${loops[$1]#/dev/}/stat"; }
list_all() { ls -lR /mnt/disk1/Music "/mnt/disk1/My Movies" >/dev/null; }
write_disk2() { while :; do dd if=/dev/zero of=/mnt/disk2/busy bs=64k count=4 oflag=direct conv=notrunc; sleep 0.02; done &>/dev/null; }

echo "== adaptive scan"
settings service=1 log=on minDepth=2 maximum=1
check "starts" timeout 20 $rc start
check "is running" running
check "sets the cache pressure" grep -qx 10 $pressure
check "second start is harmless" $rc start
check "gets the first disk into memory" within 15 cached disk1
check "gets the second disk into memory" within 15 cached disk2
check "skips flash storage" not test -e /var/run/cache_dirs/fast.ini
check "finds all folders but appdata" state disk1 folders 2
check "adds levels until it has all" within 60 state disk1 depth 9999
check "on every disk" within 60 state disk2 depth 9999
check "and pool" within 60 state tank depth 9999
# 1 + a..f and 300 files in My Movies, 1 + x + 300 folders and 300 files in Music
check "counts files and folders" state disk1 entries 909

echo 3 >/proc/sys/vm/drop_caches
check "notices that the cache was lost" within 15 logged "disk1: read"
check "and restores it" within 15 cached disk1
check "at the same depth" state disk1 depth 9999
check "also on the pool" within 15 logged "tank: read"
check "which has two devices" within 15 cached tank
check "and is at the same depth" within 30 state tank depth 9999
sleep 2
before=$(reads_of 0)
list_all
check "listing all files with details needs no disk access" test "$before" = "$(reads_of 0)"

write_disk2 &
other=$!
sleep 1
check "writes of others are no cache miss" stays_cached disk2
kill $other
while :; do dd if=/mnt/disk2/busy of=/dev/null bs=64k count=4 iflag=direct; sleep 0.02; done &>/dev/null &
other=$!
before=$(reads_of 1)
check "reads of others are no cache miss" stays_cached disk2
check "although there were some" test "$before" != "$(reads_of 1)"
kill $other

mkdir "/mnt/disk1/New share"
check "picks up a new folder" within 10 state disk1 folders 3
truncate -s 6M /var/log/cache_dirs.log
check "limits the log" within 15 test -s /var/log/cache_dirs.log.1
bash -c 'exec -a "less $0" sleep 60' "$cache_dirs" &
other=$!
check "stops while someone reads the script" $rc stop
kill $other
check "nothing left running" not running
check "removes its status" not test -e /var/run/cache_dirs
check "restores the cache pressure" grep -qx 100 $pressure
check "disk can be unmounted at once" umount /mnt/disk2
mount -o noatime "${loops[1]}" /mnt/disk2

echo "== disk in use"
# Mounted anew, so nothing is in memory
umount /mnt/disk1
mount -o noatime "${loops[0]}" /mnt/disk1
settings service=1 log=on minDepth=2 maximum=1 'other=-W 600'
write_disk2 &
other=$!
$rc start
check "gets all levels of an idle disk" within 30 state disk1 depth 9999
before=$(reads_of 0)
ls -l /mnt/disk1 >/dev/null
check "keeps the whole top level in memory, also what is left out" test "$before" = "$(reads_of 0)"
check "adds none while much is written" cached disk2
check "to the disk" state disk2 depth 2
kill $other
check "but does soon after" within 70 state disk2 depth 9999
$rc stop
settings service=1 log=on minDepth=2 maximum=1 'other=-W 3'
write_disk2 &
other=$!
$rc start
check "adds levels during writes when it has waited" within 60 state disk2 depth 9999
kill $other
$rc stop

echo "== sleeping disks"
settings service=1 log=on minDepth=2 maximum=1
spundown 1
$rc start
check "scans once" within 15 cached disk1
sleep 5
check "adds no level while the disk sleeps" state disk1 depth 2
spundown 0
check "goes on when it wakes up" within 15 not state disk1 depth 2
$rc stop
find_with "$read_disk2; sleep 5"
settings service=1 log=on adaptive=0 maximum=1 'other=-X 1'
spundown 1
PATH="$work:$PATH" $rc start
check "does not repeat an incomplete scan of a sleeping disk" within 15 state disk2 state waiting
$rc stop
spundown 0
# The first scan reads, later ones do not get as far as that
find_with "[[ \"\$*\" == */mnt/disk2/* ]] && mkdir $work/once 2>/dev/null && $read_disk2
sleep 60"
settings service=1 log=on adaptive=0 maximum=1 'other=-X 1'
PATH="$work:$PATH" $rc start
check "an incomplete scan without reads" within 20 logged "disk2: nothing missing.*stopped after"
spundown 1
check "does not make it forget what is missing" within 20 state disk2 state waiting
$rc stop
spundown 0

echo "== not enough memory"
# Whatever is deeper than 3 levels has to be read again each time
find_with "[[ \"\$*\" == */mnt/disk2/* && \"\$*\" =~ -maxdepth\\ ([0-9]+) ]] && ((BASH_REMATCH[1] > 3)) && $read_disk2
exec /usr/bin/find \"\$@\""
settings service=1 log=on minDepth=2 maximum=1
PATH="$work:$PATH" $rc start
check "goes back to a depth that stays in memory" within 40 logged "disk2: 4 levels do not stay in memory, going back to 3"
sleep 5
check "and keeps that" cached disk2
check "without trying again soon" state disk2 depth 3
check "but in an hour" logged "going back to 3 for 3600 s"
$rc stop
settings service=1 log=on minDepth=2 maximum=1 "other=-t 3"
PATH="$work:$PATH" $rc start
gave_up() { (( $(grep -c "disk2: 4 levels do not stay in memory" /var/log/cache_dirs.log) >= $1 )); }
check "tries deeper levels again when it is time" within 60 gave_up 2
$rc stop
# Everything fits at first, then nothing below 2 levels
settings service=1 log=on minDepth=2 maximum=1
find_with 'exec /usr/bin/find "$@"'
PATH="$work:$PATH" $rc start
check "gets all levels into memory" within 40 state disk2 depth 9999
mv "$work/find" "$work/find.old"
find_with "[[ \"\$*\" == */mnt/disk2/* && \"\$*\" =~ -maxdepth\\ ([0-9]+) ]] && ((BASH_REMATCH[1] > 2)) && $read_disk2
exec /usr/bin/find \"\$@\""
check "goes back several times" within 60 logged "disk2: .*going back to 2 for"
steps() { grep "disk2: .*going back" /var/log/cache_dirs.log; }
check "in more than one step" [ "$(steps | wc -l)" -gt 1 ]
check "which count as one" [ "$(steps | grep -vc "for 3600 s")" = 0 ]
$rc stop

echo "== selection and options"
mkdir -p "/mnt/disk1/New share"
settings service=1 log=on adaptive=0 "include=My Movies,we[ir]d *" maximum=1
check "starts fixed and unlimited" $rc restart
check "scans" within 10 cached disk1
check "only selected folders" state disk1 folders 1
check "finds a folder with special characters" within 10 state disk2 folders 2
check "unlimited depth" state disk1 depth 9999
$rc stop
settings service=1 log=on adaptive=0 maximum=1 "other=-a '-noleaf -name \"x\" -prune -o -print' -e \"My Movies\""
check "accepts the documented filter" $rc start
check "scans with it" within 10 cached disk1
check "excludes a folder with a space" state disk1 folders 2
check "and leaves out what the filter says" state disk1 entries 2
$rc stop
settings service=1 "other=-a '-delete'"
check "refuses -delete" not $rc start
check "tells why" grep -q '^error=' $status
for other in "-c 'rm -rf'" "-a '-nmae foo'" "-a '( -name foo'" "-q"; do
	settings service=1 "other=$other"
	check "refuses $other" not $rc start
done
check "files are still there" test -e /mnt/disk1/Music/x/1/song
settings service=1 "other=-a ''"
check "accepts empty find arguments" $rc start
$rc stop
settings service=1 log=on shares=-u other=-T minDepth=2 maximum=1
mkdir -p /mnt/user/Music
$rc start
check "scans one disk at a time" within 20 cached disk2
check "scans the user shares" within 60 state user folders 4
$rc stop
settings service=1 log=on flash=-f maximum=1
$rc start
check "scans flash storage when asked to" within 15 cached fast
$rc stop
settings service=1 log=on flash=pools pools=fast maximum=1
$rc start
check "scans a chosen flash pool" within 15 cached fast
check "and the array" within 15 cached disk1
check "but no other pool" not test -e /var/run/cache_dirs/tank.ini
$rc stop
settings service=1 log=on flash=pools maximum=1
$rc start
check "scans the array alone" within 15 cached disk1
check "when no pool is chosen" not test -e /var/run/cache_dirs/tank.ini
$rc stop
settings service=1 log=on 'include=*' flash=pools pools=fast maximum=1
$rc start
check "a star stands for all folders" within 15 state disk1 folders 3
check "the settings page shows a disk in memory" page_says '<tr><td>disk1</td><td class="cd-state"><i class="fa fa-fw fa-check-circle green-text"></i> In memory</td>'
php -r '$_SERVER = []; require "/usr/local/emhttp/plugins/dynamix.cache.dirs/include/diagnostics.php";' >"$work/diagnostics.zip"
check "diagnostics can be downloaded" unzip -tqq "$work/diagnostics.zip"
check "with the pools in use" grep -q ^/mnt/fast <(unzip -p "$work/diagnostics.zip" report.txt)
check "and no others" not grep -q ^/mnt/tank <(unzip -p "$work/diagnostics.zip" report.txt)
check "with the log" grep -q cache_dirs.log <(unzip -l "$work/diagnostics.zip")
check "and leave nothing behind" not compgen -G "/tmp/cache_dirs_zip.*"
$rc stop
# The list of folders takes long, as on a disk that does not answer
printf '#!/bin/bash\n[[ "$*" == */mnt/*-mindepth* ]] && sleep 20\nexec /usr/bin/find "$@"\n' >"$work/find"
chmod +x "$work/find"
settings service=1 log=on maximum=1
check "the array does not wait for the start" env "PATH=$work:$PATH" timeout 2 $plugin/event/disks_mounted
sleep 1
check "nor does stopping it" timeout 10 $plugin/event/stopping_svcs
check "which leaves nothing running" not running
sleep 3
check "and nothing starts later" not running
check "and leaves no error" not test -e $status
PATH="$work:$PATH" $rc start &
sleep 2
check "the array does not wait for an earlier start either" timeout 5 $plugin/event/disks_mounted
check "and replaces it" within 15 cached disk1
check "without an error" not test -e $status
earlier=$(</var/lock/cache_dirs.LCK)
$plugin/event/disks_mounted
check "nor keeps a scanner that may have missed disks" within 15 not grep -qx "$earlier" /var/lock/cache_dirs.LCK
check "but starts a new one" within 15 cached disk2
# Something hangs while it holds the lock
flock -o /var/lock/rc.cachedirs.lock sleep 60 &
other=$!
sleep 0.5
export CACHE_DIRS_LOCK_WAIT=2
check "does not start when another start hangs" not $plugin/event/disks_mounted
check "but says so" grep -q "^error=.*hangs" $status
check "also on the settings page" page_says "Not started: Another start"
check "neither does a restart" not $rc restart
check "nor a start" not $rc start
check "a stop still works" $rc stop
check "and nothing runs" not running
printf 'fsState="Started"\nstartMode="Normal"\n' >/var/local/emhttp/var.ini
check "a missing scanner is reported" page_says "Not running, although the array is started"
printf 'fsState="Started"\nstartMode="Maintenance"\n' >/var/local/emhttp/var.ini
check "but not in maintenance mode" page_says "It starts together with the array"
printf 'fsState="Starting"\nstartMode="Normal"\n' >/var/local/emhttp/var.ini
check "nor while the array starts" page_says "It starts together with the array"
rm /var/local/emhttp/var.ini
settings service=0
check "being disabled is no error" $rc restart
check "and none is shown" page_says "Folder caching is off"
unset CACHE_DIRS_LOCK_WAIT
kill $other
settings service=1 log=on maximum=1
PATH="$work:$PATH" $rc start &
other=$!
sleep 2
check "a wrong word is refused" not $rc bogus
check "and does not end what is starting" running
check "a slow start is not taken for one that hangs" env CACHE_DIRS_LOCK_WAIT=2 $rc start
check "and no error is shown" not test -e $status
$rc stop
wait $other
settings service=0
$rc start
check "disabled does not start" not running

echo "== trouble"
settings service=1 log=on adaptive=0 maximum=1
# find fails on one folder, as with a damaged filesystem
find_with '/usr/bin/find "$@"; echo "find: Structure needs cleaning" >&2; exit 1'
PATH="$work:$PATH" $rc start
check "an unreadable folder does not fail the scan" within 10 cached disk1
check "but is logged" logged "Structure needs cleaning"
$rc stop
printf '#!/bin/bash\n[[ "$*" == "/mnt/disk1 -mindepth"* ]] && exit 1\nexec /usr/bin/find "$@"\n' >"$work/find"
settings service=1 log=on adaptive=0 maximum=1
PATH="$work:$PATH" $rc start
check "a failed folder list is reported" within 10 logged "cannot list the folders on /mnt/disk1"
check "and not taken for complete" state disk1 complete 0
check "other disks go on" within 10 cached disk2
$rc stop
# One folder cannot be read, the others are listed
printf '#!/bin/bash\n/usr/bin/find "$@"\n[[ "$*" != "/mnt/disk1 -mindepth"* ]]\n' >"$work/find"
settings service=1 log=on adaptive=0 maximum=1
PATH="$work:$PATH" $rc start
check "an unreadable top level folder does not stop the others" within 10 cached disk1
check "but it is logged" logged "cannot read all folders on /mnt/disk1"
check "and shown on the settings page" page_says "Some could not be read: cannot read all folders on /mnt/disk1"
$rc stop
timeout -s TERM 6 $cache_dirs -F -v -M 1 >"$work/foreground"
check "prints the log in the foreground" grep -q "disk1: .* in memory" "$work/foreground"
check "and cleans up when it is stopped" not test -e /var/run/cache_dirs
check "completely" not running
$cache_dirs -F -M 1 &
other=$!
sleep 3
$cache_dirs -q >/dev/null
check "being stopped by another is no error" wait $other
settings service=1 log=on maximum=0 'other=-m 0'
$rc start
check "no pause at all becomes a second" within 10 cached disk1
$rc stop
settings service=1 log=on maximum=2 'other=-m 3'
$rc start
check "a pause by hand can be longer than the one on the page" logged "seconds between scans=3 to 3"
$rc stop
settings service=1 log=on adaptive=0 maximum=1 'other=-X 1'
find_with 'sleep 5; exec /usr/bin/find "$@"'
spundown 1
PATH="$work:$PATH" $rc start
check "a timeout is reported" within 15 state disk1 complete 0
check "a slow scan gets more time, even if the disk sleeps" within 60 state disk1 complete 1
check "and is no cache miss" not logged "disk1: read"
$rc stop
spundown 0
find_with "$read_disk2; sleep 5"
PATH="$work:$PATH" $rc start
check "backs off after repeated timeouts" within 40 logged "next in 4 s"
check "stops during a scan" $rc stop
bash -c 'exec -a "/bin/bash $0" sleep 300' "$cache_dirs" &
old=$!
sleep 1
echo $old >/var/lock/cache_dirs.LCK
settings service=1 maximum=1
check "replaces the scanner of the version before" $rc start
check "which is gone" not kill -0 $old
check "with the new one" within 15 cached disk1
kill -KILL "$(cat /var/lock/cache_dirs.LCK)"
$rc stop
check "stops workers that lost their parent" not running
sleep 300 &
echo $! >/var/lock/cache_dirs.LCK
$rc stop
check "does not kill an unrelated process" kill -0 $!
kill $!
sed -i 's/rotational="1"/rotational="0"/' /var/local/emhttp/disks.ini
settings service=1
$rc start
check "nothing to do without hard disks" not running
check "and says so" grep -q '^message=' $status

((failed)) && { echo "== log"; tail -n 60 /var/log/cache_dirs.log; }
exit $failed
