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
# Without one of these, some checks would pass without testing anything
for tool in fincore inotifywait mkfs.btrfs mkfs.ext4 mkfs.xfs php unzip zip; do
	command -v $tool >/dev/null || { echo "$tool is missing"; exit 1; }
done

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
	umount /mnt/disks/* /mnt/disk1 /mnt/disk2 /mnt/fast /mnt/tank 2>/dev/null
	local loop
	for loop in "${loops[@]}"; do losetup -d "$loop"; done
	rm -rf "$work"
}
trap cleanup EXIT

mkdir -p /usr/local/emhttp/plugins /var/local/emhttp "$(dirname $cfg)" /boot/logs
rm -rf $plugin
cp -r source $plugin
chmod +x $plugin/scripts/* $plugin/event/*
webgui=/usr/local/emhttp/webGui/include
[[ -e $webgui/Wrappers.php ]] || { mkdir -p $webgui; cp tests/Wrappers.php $webgui/; }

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
settings service=1 log=on adaptive=0 "other=-i 'My Movies' -i 'we\\[ir\\]d \\*'" maximum=1
check "starts fixed and unlimited" $rc restart
check "scans" within 10 cached disk1
check "only folders added by hand" state disk1 folders 1
check "finds a folder with special characters" within 10 state disk2 folders 2
check "unlimited depth" state disk1 depth 9999
$rc stop
settings service=1 log=on adaptive=0 maximum=1 "skipFolders=we[ir]d *"
$rc start
check "leaves out a folder with special characters" within 10 state disk2 folders 1
$rc stop
odd="/mnt/disk2/we[ir]d *"
mkdir -p "$odd/a+b.c, (1) <&>/deep/er" "$odd/aab-c, (1) <&>/deep/er"
settings service=1 log=on adaptive=0 maximum=1 "skipFolders=Music/x,My Movies/a/b,we[ir]d */a+b.c%2C (1) %3C%26>,Not there/x"
$rc start
# Of 910: 600 in x, and 4 in b
check "leaves out what is inside a folder deeper in a share" within 10 state disk1 entries 306
check "also with special characters, and only that" within 10 state disk2 entries $(($(find "$odd" "/mnt/disk2/My Movies" | wc -l) - 2))
check "but not the share" state disk1 folders 3
$rc stop
rm -r "$odd"/a*
settings service=1 log=on adaptive=0 maximum=1 "skipFolders=$(printf 'Music/x/%s,' {1..300})"
$rc start
check "leaves out hundreds of folders" within 10 state disk1 entries 610
$rc stop
long=$(printf 'n%.0s' {1..200})
settings service=1 log=on adaptive=0 maximum=1 "skipFolders=Music/x/1,$(printf "Not there/$long%s," {1..900})Music/x/2"
$rc start
check "even with more than fits in one argument" within 10 state disk1 entries 908
$rc stop
# Those that are there need more memory
mapfile -t names < <(for i in {1..300}; do name=$(md5sum <<<"$i"); echo "${name%% *}${name%% *}${name%% *}"; done)
for name in "${names[@]}"; do mkdir -p "/mnt/disk1/My Movies/many/$name/inside"; done
settings service=1 log=on adaptive=0 maximum=1 "skipFolders=$(printf 'My Movies/many/%s,' "${names[@]}")"
$rc start
check "and hundreds with long names that are there" within 10 state disk1 entries 1211
$rc stop
rm -r "/mnt/disk1/My Movies/many"
settings service=1 log=on adaptive=0 maximum=1 "other=-a '-noleaf -name \"x\" -prune -o -print' -e \"My Movies\""
check "accepts the documented filter" $rc start
check "scans with it" within 10 cached disk1
check "excludes a folder with a space" state disk1 folders 2
check "and leaves out what the filter says" state disk1 entries 2
$rc stop
mkdir -p /mnt/disk1/Music/.hidden/deep /mnt/disk1/.top/deep
touch /mnt/disk1/Music/.hidden/deep/file{1..5} /mnt/disk1/Music/.file
settings service=1 log=on adaptive=0 maximum=1 skipHidden=
$rc start
# 909, New share, 7 for .hidden, .file, and 2 for .top
check "caches hidden folders" within 10 state disk1 entries 920
check "at the top too" state disk1 folders 4
$rc stop
settings service=1 log=on adaptive=0 maximum=1 skipHidden=-H
$rc start
# 909, New share, .hidden itself and .file
check "leaves out hidden folders, but no hidden files" within 10 state disk1 entries 912
check "also at the top" state disk1 folders 3
$rc stop
settings service=1 log=on adaptive=0 maximum=1 skipHidden=-H "other=-a '-noleaf -name \"x\" -prune -o -print'"
$rc start
check "together with a filter" within 10 state disk1 entries 310
$rc stop
mkdir -p /mnt/disk1/.top/.inner/deep
settings service=1 log=on adaptive=0 maximum=1 skipHidden=-H "other=-i .top"
$rc start
# .top, deep and .inner, but not what is in .inner
check "caches a hidden folder that was chosen" within 10 state disk1 entries 3
$rc stop
rm -r /mnt/disk1/Music/.hidden /mnt/disk1/Music/.file /mnt/disk1/.top
view="/mnt/disk1/My Movies/a/.DS_Store" large=/mnt/disk1/Music/x/folder.jpg
echo view >"$view"
dd if=/dev/zero of=$large bs=1M count=2 2>/dev/null
mkfifo /mnt/disk1/Music/desktop.ini
sync
# usage: forget file: drop its contents from memory
forget() { dd of="$1" oflag=nocache conv=notrunc,fdatasync count=0 2>/dev/null; }
in_memory() { (($(fincore -b -n -r -o RES "$1") > 0)); }
forget "$view"
forget $large
check "a file can be dropped from memory" not in_memory "$view"
settings service=1 log=on adaptive=0 maximum=1
$rc start
check "keeps small files of a folder view in memory" within 15 in_memory "$view"
check "says so" within 5 logged "disk1: also keeping 1 small files"
check "but no large ones" not in_memory $large
check "counts both" within 5 state disk1 view_files 2
check "and which are in memory" state disk1 view_files_cached 1
check "shows it on the settings page" page_says "1 in memory, 1 not"
forget "$view"
check "notices when one is dropped" within 5 state disk1 view_files_cached 0
check "and goes on" within 10 cached disk1
$rc stop
forget "$view"
export CACHE_DIRS_VIEW_PAUSE=2
$rc start
check "reads them again" within 15 in_memory "$view"
sleep 4
check "is content while they stay in memory" not logged "did not stay in memory"
while :; do forget "$view"; sleep 0.2; done &
other=$!
check "backs off when they do not, so that the disk can sleep" within 20 logged "disk1: small files.*next look in 8 s"
spundown 1
sleep 10
spundown 0
check "even more when it wakes up" within 20 logged "disk1: small files.*next look in 32 s"
check "because a look at a sleeping disk tells nothing" test "$(grep -c "next look in" /var/log/cache_dirs.log)" = 2
check "which is no cache miss" cached disk1
kill $other
$rc stop
unset CACHE_DIRS_VIEW_PAUSE
forget "$view"
spundown 1
$rc start
check "still scans a sleeping disk that is in memory" within 10 cached disk1
sleep 4
check "does not wake it for small files" not in_memory "$view"
check "but counts them" state disk1 view_files_cached 0
$rc stop
cat "$view" >/dev/null
rm /var/log/cache_dirs.log
$rc start
check "but uses those in memory again" within 15 logged "disk1: also keeping 1 small files"
$rc stop
spundown 0
settings service=1 log=on adaptive=0 maximum=1 viewFiles=
forget "$view"
$rc start
within 10 cached disk1
sleep 4
check "reads no small files when that is off" not in_memory "$view"
check "and shows none" not page_says "Folder view files"
$rc stop
rm "$view" $large /mnt/disk1/Music/desktop.ini
# Very many, with long names. Links to one file, so that they take no space
many=/mnt/disk1/Music/many
php -r '[, $many] = $argv; mkdir($many); file_put_contents("$many/file", "x"); for ($i = 0; $i < 40000; $i++) { $folder = "$many/".($i % 200)."/".str_pad((string)$i, 220, "x"); mkdir($folder, 0777, true); link("$many/file", "$folder/desktop.ini"); }' $many
settings service=1 log=on adaptive=0 maximum=1
$rc start
check "keeps as many small files in memory as it can list" within 60 logged "disk1: also keeping 1[0-9]\{4\} small files"
check "shows them" within 15 page_says ",$(sed -n 's/.*disk1: also keeping ..\(...\) small.*/\1/p' /var/log/cache_dirs.log) in memory"
check "in a list that is not too large" test "$(stat -c %s /var/run/cache_dirs/disk1.files)" -le 4194304
$rc stop
rm /var/log/cache_dirs.log
spundown 1
$rc start
check "also while the disk sleeps" within 60 logged "disk1: also keeping 1[0-9]\{4\} small files"
check "and goes on scanning" within 15 cached disk1
check "without lists it does not need" not test -e /var/run/cache_dirs/disk1.small
$rc stop
spundown 0
rm -r $many
settings service=1 log=on "other=-p 0"
$rc start
check "never sets a cache pressure of 0" grep -qx 1 $pressure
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
settings service=1 log=on flash=pools pools=fast maximum=1
$rc start
check "scans all folders" within 15 state disk1 folders 3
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
kill $other
# A start that hangs before it launches the scanner, and goes on after the stop
printf '#!/bin/bash\n[[ $2 != args ]] || until test -e "%s/go_on"; do sleep 0.2; done\nexec %s "$@"\n' "$work" "$(command -v php)" >"$work/php"
chmod +x "$work/php"
rm -f $status
PATH="$work:$PATH" $rc start &
other=$!
sleep 1
check "a stop ends a start that hangs" $rc stop
touch "$work/go_on"
sleep 3
check "for good" not running
rm "$work/php" "$work/go_on"
wait $other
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
rm "$cfg"
$rc start
check "nor without saved settings" not running
check "which is shown as off" page_says "Folder caching is off"
printf 'service="1"\nskipFolders="broken\n[\n' >"$cfg"
check "a damaged settings file is an error" not $rc start
check "which the page shows" page_says "The settings file cannot be read"
# As the web interface of Unraid reads it. The defaults apply to what is not saved.
odd='I <3 Rock &amp; Roll'
printf 'skipFolders="%s"\nservice="1"\n' "$(php -r 'require "source/include/cachedirs.php"; echo cachedirs_encode($argv[1]);' "$odd")" >"$cfg"
php $plugin/include/cachedirs.php args | tr '\0' '\n' >"$work/args"
check "a folder that looks like HTML is found" grep -qxF "$odd" "$work/args"
check "with defaults for the other settings" grep -qx -- "-H" "$work/args"
printf '#!/bin/bash\necho "PHP is broken" >&2\nexit 255\n' >"$work/php"
chmod +x "$work/php"
settings service=1
check "a failing PHP is an error" not env PATH="$work:$PATH" $rc start
check "which is reported" grep -q "PHP is broken" $status
rm "$work/php"
settings service=0 "other=-i Music"
CACHE_DIRS_ZIP_DIR="$work" $cache_dirs -L >/dev/null
check "diagnostics have the options when it is off" grep -q "saved settings as arguments: .*-i Music" <(unzip -p "$work"/cache_dirs_diagnostics-*.zip)
rm "$work"/cache_dirs_diagnostics-*.zip
settings service=0
$rc restart

printf 'DOCKER_APP_CONFIG_PATH="/mnt/user/appdata/"\n' >/boot/config/docker.cfg
settings service=1 log=on maximum=1 appdata=1
$rc start
check "caches appdata when asked to" logged "Caching on .*[ ,]appdata"
check "with everything in it" within 15 cached disk1
$rc stop
mkdir -p /mnt/disk1/system/libvirt /mnt/fast/system
settings service=1 log=on maximum=1
$rc start
check "skips system by default" not logged "Caching on .*[ ,]system"
$rc stop
settings service=1 log=on maximum=1 skipSystem=
$rc start
check "caches system when asked to" logged "Caching on .*[ ,]system"
$rc stop
mv /mnt/fast/onlyfast "/mnt/disk1/Music/onlyfast"
settings service=1 log=on maximum=1 flash=-f
$rc start
check "says when everything on a pool is skipped" within 15 page_says "Nothing to cache, all folders are left out"
check "but not of the others" page_says "In memory"
$rc stop
rm -r /mnt/fast/system
$rc start
check "says when there is nothing on a pool" within 15 page_says "Nothing to cache, there are no folders"
cp "$cfg" "$work/good.cfg"
printf 'skipFolders="broken\n[\n' >>"$cfg"
check "a settings file damaged later does not look like it is off" page_says "Still running, although the settings say"
cp "$work/good.cfg" "$cfg"
$rc stop
# The same before there is anything to show. An empty pool is ready at once, so without flash storage.
settings service=1 log=on maximum=1
find_with "until test -e '$work/go_on'; do sleep 0.2; done; exec /usr/bin/find \"\$@\""
PATH="$work:$PATH" $rc start
check "says that the first scan is running" page_says "First scan is running"
printf 'skipFolders="broken\n[\n' >>"$cfg"
check "nor does one damaged during the first scan" page_says "Still running, although the settings say"
check "when there is no state to read" not compgen -G "/var/run/cache_dirs/*.ini"
touch "$work/go_on"
$rc stop
check "after a stop it is off" page_says "Folder caching is off"
rm "$work/find" "$work/go_on"
cp "$work/good.cfg" "$cfg"
mkdir -p /mnt/fast/images/layers
printf 'DOCKER_IMAGE_TYPE="folder"\nDOCKER_IMAGE_FILE="/mnt/user/images"\n' >/boot/config/docker.cfg
$rc start
check "says when a pool has only the Docker folder" within 15 page_says "Nothing to cache, all folders are left out"
$rc stop
rm -r /mnt/fast/images
mv "/mnt/disk1/Music/onlyfast" /mnt/fast/onlyfast
# What the page saves, then a folder is added
settings service=1 log=on maximum=1 skipFolders=Music
$rc start
check "leaves out what was ticked" not logged "Caching on .*[ ,]Music"
within 15 cached disk1
before=$(sed -n 's/^folders="\(.*\)"/\1/p' /var/run/cache_dirs/disk1.ini)
mkdir /mnt/disk1/Added
check "caches a folder that is new" within 15 state disk1 folders $((before + 1))
$rc stop
rmdir /mnt/disk1/Added
rm -r /mnt/disk1/system
# The name has characters that mean something in a pattern
mkdir -p "/mnt/disk1/Music/im.age+[1]/layers/"{1..20} "/mnt/disk1/Music/imXage+[1]/kept" "/mnt/disk1/Music/x/Music/im.age+[1]/kept"
printf 'DOCKER_IMAGE_TYPE="folder"\nDOCKER_IMAGE_FILE="/mnt/user/Music/im.age+[1]"\n' >/boot/config/docker.cfg
settings service=1 log=on adaptive=0 maximum=1 "other=-i Music" skipDocker=
$rc start
within 15 cached disk1
all=$(sed -n 's/^entries="\(.*\)"/\1/p' /var/run/cache_dirs/disk1.ini)
$rc stop
settings service=1 log=on adaptive=0 maximum=1 "other=-i Music"
$rc start
check "skips the folder with the Docker image, and only that" within 15 state disk1 entries $((all - 21))
$rc stop
settings service=1 log=on adaptive=0 maximum=1 "other=-i Music -E '/mnt/disk1/Music'"
$rc start
check "can skip a top level folder" within 15 state disk1 entries 0
$rc stop
settings service=1 "other=-E /mnt/user"
check "refuses to skip all shares" not $rc start
settings service=1 "other=-E /mnt/remotes/x"
check "nor what is not on a scanned disk" not $rc start
settings service=1 log=on maximum=1 appdata=1 "other=-i Music -i appdata -E /mnt/disk9"
$rc start
check "reports a disk that is not there" logged "'/mnt/disk9' cannot be left out"
check "caches a folder added by hand" logged "Caching on .*: Music,appdata$"
$rc stop
settings service=1 log=on maximum=1 "other=-E /mnt/disk1/"
$rc start
check "can leave out a whole disk" within 15 cached disk2
check "and only that" not test -e /var/run/cache_dirs/disk1.ini
$rc stop
mkdir -p /mnt/disk1/Music/apps/{1..20}
printf 'DOCKER_APP_CONFIG_PATH="/mnt/user/Music/apps/"\n' >/boot/config/docker.cfg
settings service=1 log=on adaptive=0 maximum=1 "other=-i Music"
$rc start
within 15 cached disk1
some=$(sed -n 's/^entries="\(.*\)"/\1/p' /var/run/cache_dirs/disk1.ini)
$rc stop
settings service=1 log=on adaptive=0 maximum=1 "other=-i Music" appdata=1
$rc start
check "leaves out appdata deeper in a folder unless asked to" within 15 state disk1 entries $((some + 20))
$rc stop
rm -r /mnt/disk1/Music/apps
rm -r /boot/config/docker.cfg /mnt/disk1/Music/im* /mnt/disk1/Music/x/Music

echo "== unassigned drives"
usb=/mnt/disks/USB_Stick
devs_ini=/var/local/emhttp/devs.ini
row() { test -e "/var/run/cache_dirs/disks:USB_Stick.ini"; }
export CACHE_DIRS_TEST_LOOP=1
# A label that would run a command, if the shell ever looks at it again. And it begins like the other.
other_usb='/mnt/disks/USB_Stick.$(touch label_ran)'
other_row() { test -e "/var/run/cache_dirs/disks:${other_usb##*/}.ini"; }
mkdir -p $usb "$other_usb" /var/state/unassigned.devices
truncate -s 400M "$work/usb.img"
usb_loop=$(losetup -f --show "$work/usb.img")
loops+=("$usb_loop")
mkfs.ext4 -q -E lazy_itable_init=0,lazy_journal_init=0 "$usb_loop"
marker=/var/state/unassigned.devices/unmounting_${usb_loop#/dev/}.state
usb_mount() { mount -o relatime,nosuid "$usb_loop" $usb; }
usb_mount
rmdir $usb/lost+found
mkdir -p $usb/appdata/x $usb/Films/{1..300} $usb/Films/1/2/3/4/5 $usb/.Trashes/{1..9}
touch -a -d "3 days ago" $usb/Films
read_at=$(stat -c %X $usb/Films)
settings service=1 log=on maximum=1
$rc start
check "scans the array" within 15 cached disk1
sleep 6
check "but no unassigned drive unless asked to" not row
$rc stop
umount $usb
settings service=1 log=on maximum=1 unassigned=-x "other=-i Music"
$rc start
check "starts without an unassigned drive" within 15 cached disk1
usb_mount
check "finds one that is mounted later" within 15 cached disks:USB_Stick
check "with all levels" within 30 state disks:USB_Stick depth 9999
check "and all folders but the hidden ones" state disks:USB_Stick entries 305
check "shows it on the settings page" page_says "disks/USB_Stick"
check "records no access times" test "$(stat -c %X $usb/Films)" = "$read_at"
check "and keeps the other mount options" grep -q " $usb ext4 rw,nosuid,noatime" /proc/mounts
umount $usb
check "notices that it is gone" within 15 not row
check "and goes on without it" cached disk1
$rc stop
usb_mount
# The name of the drive is no folder on it
settings service=1 log=on adaptive=0 maximum=1 unassigned=-x "skipFolders=Films/1/2/3,USB_Stick/Films" "other=-E /mnt/user/USB_Stick/Films"
$rc start
check "leaves out a folder deeper in a share there too" within 15 state disks:USB_Stick entries 303
$rc stop
settings service=1 log=on adaptive=0 maximum=1 unassigned=-x "other=-E $usb/Films/1/2"
$rc start
check "or just on that drive" within 15 state disks:USB_Stick entries 302
$rc stop
umount $usb
usb_mount
printf '["dev1"]\nname="dev1"\ndevice="%s"\nspundown="1"\n' "${usb_loop#/dev/}" >$devs_ini
settings service=1 log=on minDepth=2 maximum=1 unassigned=-x
$rc start
check "scans a sleeping one once" within 15 state disks:USB_Stick state waiting
sleep 4
check "but adds no level" state disks:USB_Stick depth 2
sed -i 's/spundown="1"/spundown="0"/' $devs_ini
check "until it wakes up" within 15 not state disks:USB_Stick depth 2
$rc stop
# It has a folder open for a minute
find_with "[[ \"\$*\" == */mnt/disks/* ]] || exec /usr/bin/find \"\$@\"
cd $usb/Films; touch $work/busy; sleep 60"
settings service=1 log=on maximum=1 unassigned=-x
PATH="$work:$PATH" $rc start
check "scans it" within 15 test -e "$work/busy"
check "which is in the way of unmounting" not umount $usb 2>/dev/null
sleep 2
touch $marker
asked=${EPOCHREALTIME/[.,]/}
until umount $usb 2>/dev/null || ((${EPOCHREALTIME/[.,]/} - asked > 2000000)); do sleep 0.002; done
took=$(((${EPOCHREALTIME/[.,]/} - asked) / 1000))
check "lets go right before it is unmounted, after $took ms" test $took -lt 250
sleep 0.5
check "without a trace" not row
usb_mount
rm $marker "$work/busy"
check "goes on when that is over" within 15 test -e "$work/busy"
check "and all the time with the others" cached disk1
check "stops with an unassigned drive" $rc stop
check "completely" not pgrep -f "inotifywait.*unassigned.devices"
truncate -s 400M "$work/other.img"
other_loop=$(losetup -f --show "$work/other.img")
loops+=("$other_loop")
mkfs.ext4 -q "$other_loop"
mount "$other_loop" "$other_usb"
settings service=1 log=on maximum=1 unassigned=-x
$rc start
check "scans two of them" within 15 cached "disks:${other_usb##*/}"
check "both" within 15 cached disks:USB_Stick
touch "/var/state/unassigned.devices/unmounting_${other_loop#/dev/}.state"
check "lets go of one" within 2 not other_row
sleep 6
check "but not of the other" not logged "USB_Stick: no longer"
check "nor starts it again too early" not other_row
check "runs nothing that is in a label" not test -e "/proc/$(cat /var/lock/cache_dirs.LCK)/cwd/label_ran"
touch /var/state/unassigned.devices/unmounting_backup.state
check "lets go of all when it is not clear which" within 2 not row
rm /var/state/unassigned.devices/unmounting_*
check "and scans both again" within 15 cached "disks:${other_usb##*/}"
within 15 cached disks:USB_Stick
within 15 test -e "/var/run/cache_dirs/disks:${other_usb##*/}.files"
touch $marker
check "lets go of the other one" within 2 not row
check "and keeps what it knows of the first" test -e "/var/run/cache_dirs/disks:${other_usb##*/}.files"
rm $marker
$rc stop
settings service=1 log=on maximum=1 unassigned=-x "other=-E '$other_usb'"
$rc start
check "can leave out a drive" within 15 cached disks:USB_Stick
check "just that" not other_row
$rc stop
umount "$other_usb"
# Without the tool that waits for a marker, and before there ever was one
rm -r /var/state/unassigned.devices
mkdir "$work/bin"
for folder in ${PATH//:/ }; do ln -s "$folder"/* "$work/bin/" 2>/dev/null; done
rm -f "$work/bin/inotifywait"
settings service=1 log=on maximum=1 unassigned=-x
PATH="$work/bin" $rc start
check "there is no inotifywait" not grep -qz "^PATH=.*:" "/proc/$(cat /var/lock/cache_dirs.LCK)/environ"
check "needs no inotifywait" within 15 cached disks:USB_Stick
mkdir /var/state/unassigned.devices
touch $marker
asked=${EPOCHREALTIME/[.,]/}
until ! row || ((${EPOCHREALTIME/[.,]/} - asked > 5000000)); do sleep 0.01; done
took=$(((${EPOCHREALTIME/[.,]/} - asked) / 1000))
check "lets go almost as fast, after $took ms" test $took -lt 600
rm $marker
check "and comes back" within 15 cached disks:USB_Stick
check "without it all the time" not pgrep -f "inotifywait.*unassigned.devices"
$rc stop
umount $usb
# The list of drives fails at first, then the mount option
printf '#!/bin/bash\n[[ $2 == unassigned && -e "%s/no_list" ]] && { echo no list; exit 1; }\n[[ $2 == unassigned && -e "%s/no_disks" ]] && { printf "/mnt/disks/USB_Stick\\t\\n"; exit; }\nexec %s "$@"\n' "$work" "$work" "$(command -v php)" >"$work/php"
printf '#!/bin/bash\n[[ -e "%s/no_mount" ]] && exit 1\nexec %s "$@"\n' "$work" "$(command -v mount)" >"$work/mount"
chmod +x "$work/php" "$work/mount"
rm -f "$work/find"
touch "$work/no_list" "$work/no_disks" "$work/no_mount"
usb_mount
export CACHE_DIRS_DRIVE_RETRY=1
settings service=1 log=on maximum=1 unassigned=-x
PATH="$work:$PATH" $rc start
check "says that it has no list of drives" within 10 logged "Cannot determine the unassigned drives. no list"
sleep 12
check "only once" test "$(grep -c "Cannot determine" /var/log/cache_dirs.log)" = 1
rm "$work/no_list"
check "nor scans one with unknown disks" within 15 logged "Cannot determine the disks of $usb"
rm "$work/no_disks"
check "tries again" within 15 logged "Not caching $usb"
check "but does not scan a drive that it would write to" not row
rm "$work/no_mount"
check "until that works too" within 15 cached disks:USB_Stick
unset CACHE_DIRS_DRIVE_RETRY
$rc stop
rm "$work/php" "$work/mount"
umount $usb
cp /var/local/emhttp/disks.ini "$work/disks.ini"
: >/var/local/emhttp/disks.ini
settings service=1 log=on maximum=1 unassigned=-x
$rc start
check "waits for a drive when there is no other disk" within 10 page_says "Waiting for an unassigned drive"
usb_mount
check "and then caches it" within 15 page_says "disks/USB_Stick"
$rc stop
umount $usb
unset CACHE_DIRS_TEST_LOOP
usb_mount
check "takes no image for a drive" test -z "$(php $plugin/include/cachedirs.php unassigned)"
umount $usb
cp "$work/disks.ini" /var/local/emhttp/disks.ini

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
settings service=1 log=on maximum=1
$rc start
within 15 cached disk1
within 15 cached disk2
check "shows no worker as stopped" not page_says "Stopped unexpectedly"
kill -KILL "$(sed -n 's/^pid="\(.*\)"/\1/p' /var/run/cache_dirs/disk1.ini)"
check "shows one that was killed" within 5 page_says "Stopped unexpectedly"
check "and that the others go on" page_says "In memory"
mv /var/lock/cache_dirs.LCK "$work/lock"
check "but not while it is stopped" not page_says "Stopped unexpectedly"
mv "$work/lock" /var/lock/cache_dirs.LCK
$rc stop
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
