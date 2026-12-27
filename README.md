**Dynamix Cache Directories**

Dynamix Cache Directories keeps folder information in memory to prevent unnecessary disk spin up.

One worker for each hard disk or pool walks through its folders again and again. After each scan it asks the kernel
whether that scan had to read from disk. If not, everything is in memory and it may add a folder level. If it keeps
having to read, the folders do not fit in memory and it goes back to fewer levels. A sleeping disk is not woken to add
levels, or to read again what was found missing. A scan that ran out of time without missing anything is repeated.

Dynamix builds a GUI front-end to allow entering of parameters for the cache_dirs script which is running in the background.

### Development

`tests/run.sh` checks the option handling and runs the scanner against loop mounted disks. It replaces files below
`/usr/local/emhttp`, `/boot` and `/mnt`, so run it on a disposable Linux machine only, never on a server in use:
`sudo CACHE_DIRS_TEST_MACHINE=1 tests/run.sh`. Besides what every Linux has, it needs PHP, `zip`, `unzip`,
`fincore` (`util-linux-extra` on Ubuntu), `inotify-tools`, and the tools that make the test disks: `e2fsprogs`,
`xfsprogs` and `btrfs-progs`.
The GitHub workflow runs it for every pull request.
