# Folder Caching for Unraid

**Browse your folders without waiting, and without waking your disks.**

Folder Caching keeps the names and details of your files in memory. Opening a folder then needs no disk
access. It is fast, and a sleeping disk stays asleep. The plugin is also known as *Dynamix Cache Directories*.

![The Folder Caching page, with the status of each disk at the top and the settings below](docs/images/overview.png)

## Contents

- [What it does for you](#what-it-does-for-you)
  - [Why it was rewritten](#why-it-was-rewritten)
- [Install](#install)
- [Quick start](#quick-start)
- [Read the status](#read-the-status)
- [Settings](#settings)
- [Advanced settings](#advanced-settings)
- [Which settings suit me?](#which-settings-suit-me)
- [How it works](#how-it-works)
- [Questions and problems](#questions-and-problems)
- [Themes and phones](#themes-and-phones)
- [On the command line](#on-the-command-line)
- [Development](#development)

## What it does for you

When you open a folder, your server looks up the name, size and date of everything in it. Linux keeps that in
memory for a while, but forgets it when it needs the memory for something else. The next time, the disk has to spin
up, and you wait for it.

| | Without Folder Caching | With Folder Caching |
|---|---|---|
| Open a folder on a sleeping disk | The disk spins up first, that takes seconds | The listing comes from memory |
| Look through a large media library | Each folder can wake another disk | The disks can stay asleep |
| Open or play a file | The disk spins up | The disk spins up, the *contents* of files are not cached |

### Why it was rewritten

The original script had a very good idea: walking through the folders again and again keeps them in memory. It was
modified many times over the years, but its core still had to *guess* what version 3 can *measure*. So version 3 is a new
scanner, not another round of changes.

Here, *original* means the script in plugin version 2025.03.06, and *modified* a later version of that script from
December 2026, both with their default options.

**1. It keeps all that a folder listing needs, not only the names.**
A listing also shows sizes and dates, and on most disks those are stored apart from the names. The older scripts read
only the names. So the first time you opened a "cached" folder, the disk still had to work. Measured on a small XFS test
disk with 9,000 empty files, with nothing in memory before each scan:

| | Read by the scan | Still read by the first full listing |
|---|---:|---:|
| Original and modified | 252 KiB | **4,608 KiB** |
| Version 3 | 4,860 KiB | **0 KiB** |

If you open all folders, the disk has to read the same amount either way. The difference is that version 3 has done it
before you need it.

**2. It knows if a scan had to read from disk.**
The original looked at how long a scan took, and at how long the disks had been idle according to `rdevLastIO`. Recent
Unraid versions do not report that any more, so all disks seemed idle and it kept adding levels, whether they fit in
memory or not. The modified script looks at the activity of the array disks instead. But while someone watches a film
the disks are busy anyway, and then it has to judge by time again: a scan that reads from disk counts as good when it
takes less than 15 seconds. It does not look at pools. Version 3 asks the kernel what *its own scan* read. Only for
drives that work through FUSE, such as some NTFS drives, it has to look at the whole disk too.

**3. It checks if a disk is asleep.**
The older scripts do not, so adding a level can wake a disk. Version 3 waits until something else wakes it.

**4. Each disk gets the depth that fits.**
The older scripts use one depth for the whole server, so one disk with very many files holds back all the others.
Version 3 has a worker for each disk or pool, and each finds its own depth.

**5. New shares are cached by themselves.**
The older versions saved a list of the shares you had when you clicked **Apply**, and scanned only those. A share that
you created later was never scanned, until you went back to the settings, selected it, and clicked **Apply** again.
Version 3 caches all folders, except for those you [exclude](#excluded-folders).

**6. There are fewer technical settings.**
Seven technical settings, such as timeouts and a memory limit, are off the page. They have fixed defaults that you can
still change under *User defined options*. The new settings are about what you want in memory.

**7. You can see what it does.**
The status shows for each disk what is in memory, live. Before, you had to read a log.

| | Original | Modified | Version 3 |
|---|---|---|---|
| Sizes and dates in memory too | Not on most disks | Not on most disks | Yes |
| Notices what fell out of memory | By guessing, and not without `rdevLastIO` | By disk activity and time, for the array only | By what its own scan read |
| Checks if a disk is asleep | No | No | Yes, except for the first scan after a start |
| Depth | One for the server | One for the server | One for each disk |
| Caches new shares | Only after you select them in the settings | Only after you select them in the settings | Yes |
| Status of each disk on the page | No | No | Yes |
| Folder view files, unassigned drives | No | No | Yes |
| Puts the cache pressure back when it stops | No | Yes | Yes |

**What it costs, and what it does not solve**

- The first scan after a start reads what is not in memory yet, also from a sleeping disk. Later, one scan can still wake
  a disk when Linux forgot something.
- Sizes and dates need more memory than names alone. When that does not fit, you get fewer levels.
- A scan takes more processor time: for 100,000 files on XFS that are all in memory 0.07 instead of 0.02 seconds, every
  10 seconds.
- Pools with only SSDs are not scanned by default any more. The original did scan them. Change that under
  [Storage to scan](#storage-to-scan).
- The older scripts have run on many servers for years. Version 3 is new. If something is wrong, please
  [report it](#how-do-i-report-a-problem).

## Install

You need Unraid 7.0.0 or later.

1. Open the **Apps** tab and search for **Dynamix Cache Directories**.
2. Choose the one from the **Official Unraid Plugin Repository** and install it.

You can also open **Plugins → Install Plugin** and enter this address:

```text
https://raw.githubusercontent.com/unraid/cache_dirs/master/dlandon.cache.dirs.plg
```

> [!NOTE]
> This page describes version 3 of the scanner. Plugin version 2025.03.06 and earlier have an older scanner and a
> different settings page. If yours has no status table with your disks, look for an update under **Plugins**.

## Quick start

1. Open **Settings → Folder Caching**.
2. Turn on **Folder caching**.
3. Click **Apply**.

![The switch that turns on Folder Caching](docs/images/setting-on.png)

That is all most servers need. Disks may spin up now, because the folders have to be read into memory once. This also
happens when the array starts, and each time you click **Apply**.

The table at the top shows how each disk is doing. When it says **In memory** and **All** levels, you can look through
the folders on that disk without waking it. That does not count for what is [left out](#excluded-folders), such as
`appdata` and hidden folders.

> [!TIP]
> Each setting has its own help. Click the name of a setting to see it, or the question mark in the menu bar to see
> all of it.

## Read the status

The table updates by itself every two seconds. It never wakes a disk.

![All disks are in memory](docs/images/status-normal.png)

| Column | Meaning |
|---|---|
| **Storage** | The disk, pool or unassigned drive |
| **State** | What Folder Caching is doing there, see below |
| **Levels** | How many folder levels are kept in memory. *All* means everything. With a number, deeper folders are not in memory and opening one can wake the disk |
| **Files and folders** | How many were found in the last scan |
| **Folder view files** | How many small files of Finder and Explorer are in memory, see [below](#cache-folder-view-files) |
| **Last scan** | How long it took. A fraction of a second is normal once all is in memory |

### The states

![A disk in memory, one that is asleep, one that is loading, and one that needs more time](docs/images/status-states.png)

| State | What it means | What you can do |
|---|---|---|
| ✅ **In memory** | Everything down to that number of **Levels** is in memory. The number goes up step by step after a start, but only while the disk is awake | Nothing. If it stays low on a disk that is awake, see [Questions](#it-keeps-loading-into-memory) |
| 🌙 **Incomplete, waiting until the disk is awake** | Something is missing, but the disk sleeps. It is not woken for that | Nothing. It goes on when something else wakes the disk |
| 🔄 **Loading into memory** | It reads the folders from disk. Normal after a start | Wait. If it never ends, see [Questions](#it-keeps-loading-into-memory) |
| ⏳ **Not finished, taking more time** | A scan ran out of time without missing anything | Nothing. The next one gets more time |
| ➖ **Nothing to cache, there are no folders** | The disk or pool is empty, or has only files at the top | Nothing |
| ➖ **Nothing to cache, all folders are left out** | You excluded all folders on this disk or pool, or they are skipped, such as `appdata` and `system` | Nothing. To cache them, see [Excluded folders](#excluded-folders) |
| ❌ **Stopped unexpectedly** | The scanner of this disk has ended, for example because memory ran out | Turn **Folder caching** off and click **Apply**, then turn it on again the same way. If it comes back, [report it](#how-do-i-report-a-problem) |

**While the mover runs**, scanning pauses so that the mover has the disks for itself:

![All disks are paused for the mover](docs/images/status-mover.png)

**If some folders cannot be read**, the table tells you why. The other folders are still cached. A message like this
one can mean that the filesystem of the disk needs a check:

![A disk with a folder that cannot be read](docs/images/status-problem.png)

**If it cannot start**, for example because of a mistake in the *User defined options*, you see the reason:

![Folder Caching did not start because of an option](docs/images/status-error.png)

**When it is off**, it says so:

![Folder Caching is off](docs/images/status-off.png)

## Settings

### Storage to scan

![Three choices: hard disks, hard disks and flash storage, array and selected pools](docs/images/setting-storage.png)

| Choice | What is scanned |
|---|---|
| **Hard disks** *(default)* | The hard disks of the array, and each pool with at least one hard disk |
| **Hard disks and flash storage** | Also SSD and NVMe devices. They do not spin up, so there is less to gain |
| **Array and selected pools** | The hard disks of the array, and exactly the pools you tick |

With the last one you can leave out a pool, or add just one. Tick every pool you want, also those with hard disks:

![Two pools to tick](docs/images/setting-storage-pools.png)

### Unassigned drives

Drives that the *Unassigned Devices* plugin has mounted, such as a USB disk. You see this switch only when that
plugin is installed. It is off by default.

![The switch for unassigned drives, with its help](docs/images/setting-unassigned.png)

- A drive you connect later is found by itself.
- Folder Caching lets go of a drive right before it is unmounted, so it does not get in the way.
- Network shares and image files are left out.

A drive has its own row in the table:

![The status with a USB drive](docs/images/status-unassigned.png)

### Skip system folder

![The switch to skip the system folder](docs/images/setting-system.png)

Unraid keeps the image files of Docker and virtual machines in the folder `system`. There is seldom a reason to look
through it, so it is left out by default. When you turn this off, it is cached like other folders.

If `appdata` or the Docker folder is inside `system`, it is skipped as well. Its own switch means nothing then, so it is
hidden until you turn this one off.

> [!TIP]
> Look at what is in `system` before you turn this off. If Docker once stored its image there as a directory, that may
> have left a very large number of files behind.

### Include appdata, and Skip Docker folder

Docker can have more files than all your shares together. So both are left out by default.

![Include appdata is off and Skip Docker folder is on, the defaults](docs/images/setting-docker.png)

| Setting | Default | What it is about |
|---|---|---|
| **Include appdata** | Off | The settings and databases of your containers. Turn it on if you often look through them. It is cached on the storage you chose to scan, so if it is on a pool with only SSDs, see [Storage to scan](#storage-to-scan) as well |
| **Skip Docker folder** | On | The image, with everything the containers are made from. Nobody looks through that |

Both locations come from your Docker settings. If Docker uses an image *file*, there is no folder to skip, and the
switch is gray:

![The switch is gray because Docker uses an image file](docs/images/setting-docker-image.png)

### Skip hidden folders

![The switch to skip hidden folders](docs/images/setting-hidden.png)

The names of hidden folders start with a dot, such as `.git`. They often hold very many small files that you never
look at.

### Excluded folders

All folders are cached, also those you create later. The ones you left out are listed here. Fewer folders need less memory,
and are more likely to stay there.

![A Select button, and behind it the four folders that are left out](docs/images/setting-folders-list.png)

**Select** opens a tree of your folders. Tick the ones to leave out.

![A tree of folders. Two shares are ticked to leave them out, and one folder inside Documents](docs/images/setting-folders.png)

Click the arrow in front of a folder to see the folders inside, and tick just some of them. Without an arrow there are
none. Behind a closed folder you see how many you left out inside. **Select** and the arrows read your folders, so they
can wake up a disk if these are not in memory.

A folder counts by its name and place, on every disk, pool and unassigned drive. If you rename or move it, it is cached
again. The tree then still shows the old one, as *not found on a scanned disk*, until you remove its tick.

`system`, appdata, the Docker folder and hidden folders are left out by default. They have switches, described above. The
first three are not in the tree, and hidden folders only when you do not skip those.

> [!NOTE]
> Versions before 3 had a list of folders to *include*. It is not used any more, because it left out every new folder.
> If you had left some out there, tick them here once.

### Cache folder view files

Finder and Explorer keep the view, icon or picture of a folder in small files, and read them each time you open it.
When these are in memory too, folders open faster.

![The switch for folder view files, with its help](docs/images/setting-view-files.png)

A sleeping disk is not woken for these files. If they do not stay in memory, they are read less and less often, so
that the disk can fall asleep. There is a limit of 64 MB for each disk, and of some tens of thousands of files.

> [!TIP]
> **Using a Mac?** Finder does not need its `.DS_Store` files on a server. To stop them, enter this in Terminal *on
> the Mac*, then log out and in again:
>
> ```bash
> defaults write com.apple.desktopservices DSDontWriteNetworkStores -bool TRUE
> ```
>
> The Mac then does not remember the view of folders on any server. [More at Apple](https://support.apple.com/en-us/102064).

### Cache pressure

![A slider from 1 to 100, set to 10](docs/images/setting-pressure.png)

How eagerly Linux forgets names of files and folders when it needs memory.

| Value | Effect |
|---|---|
| **Lower** | Folders stay in memory longer. Try this if disks still wake up |
| **10** | The default of Folder Caching |
| **100** | What Linux uses by itself. Try a higher value if programs run short of memory |

The value from before is put back when Folder Caching stops.

### Logging

![The logging switch with buttons to show the log and to get diagnostics](docs/images/setting-logging.png)

The log tells when folders were read from disk, and when the number of levels changed. It is kept in memory, so it
does not wear out your flash drive. **Get diagnostics** gives you a zip file for a problem report.

> [!IMPORTANT]
> The diagnostics contain private information: names of folders and drives, sometimes with a serial number, your
> settings, and lines from the system log with the name of your server. Look through the file before you share it.

## Advanced settings

You rarely need these. The section opens by itself when you changed something in it.

![The advanced settings with their defaults](docs/images/advanced.png)

| Setting | Default | What it does |
|---|---|---|
| **Pause while the mover runs** | On | Leaves the disks to the mover |
| **Scan user shares** | Off | Also scans `/mnt/user`. Try it if disks still spin up when you open a user share. Needs much more processor time |
| **Adaptive depth** | On | Finds out for each disk how many levels stay in memory. When off, it always scans down to the maximum |
| **Minimum depth** | 4 | Adaptive depth starts with this many levels |
| **Maximum depth** | Unlimited | Never scan deeper than this |
| **Seconds between scans** | 10 | The pause when everything is in memory |
| **User defined options** | Empty | Extra [options for the script](#on-the-command-line) |

## Which settings suit me?

| Your server | Try this |
|---|---|
| Media on array disks that should sleep | The defaults |
| A pool with SSDs only, and you want faster browsing | **Hard disks and flash storage** |
| Very many files and little memory | **Excluded folders** for all that you do not browse, or a **Maximum depth** |
| You often work in `appdata` | **Include appdata**. If it is on an SSD pool, also choose **Hard disks and flash storage**, or tick that pool *and* the others you want |
| A USB disk that stays connected | **Unassigned drives** |
| Your disks never sleep | The defaults. Browsing still gets faster |

## How it works

Each disk or pool has its own worker. It walks through the folders again and again, so that Linux sees them as in
use and keeps them. After each scan it asks the kernel one question: *did this scan have to read from disk?*

```mermaid
flowchart TD
    A[Scan the folders] --> B{Did it read<br>from the disk?}
    B -- No --> C[Everything is in memory]
    C --> D{Deeper levels left,<br>and the disk is awake?}
    D -- Yes --> E[Add one level]
    D -- No --> F[Wait 10 seconds]
    E --> A
    F --> A
    B -- Yes --> G{Does it keep<br>happening?}
    G -- No --> A
    G -- Yes --> H[It does not fit in memory:<br>go back to fewer levels]
    H --> A
```

**A sleeping disk is left alone.** It is not woken to add levels, or to read again what was found missing:

```mermaid
flowchart LR
    A[Something is missing] --> B{Is the disk<br>asleep?}
    B -- No --> C[Read it now]
    B -- Yes --> D[Wait until something<br>else wakes the disk]
    D --> C
```

There are two limits. The first scan after a start has to read what is not in memory yet, also from a sleeping disk. And
nobody can know *beforehand* that Linux forgot something, so later on one scan may still wake a disk before Folder
Caching notices.

**When levels do not stay in memory**, it goes back to fewer levels and tries again after an hour. If that fails too,
it waits twice as long each time, up to a day.

## Questions and problems

### A disk still wakes up

Folder Caching only helps with looking through folders. Some other things that wake a disk:

- Opening, playing or copying a file.
- A container or virtual machine that uses the disk.
- Programs that read files, such as a backup, a media scan or a search index.

To see if Folder Caching has a part in it, turn on **Logging** and look for `read` in the log at that time. If you find
it often, try a lower **Cache pressure**, or cache fewer folders.

### It keeps loading into memory

There are more files than fit in memory, or other programs need that memory. In this order, try to:

1. Leave out what you do not browse, with **Excluded folders**.
2. Lower the **Cache pressure**.
3. Set a **Maximum depth**.

This command counts the files in each top level folder, so you see which ones are large. It reads from the disks:

```bash
/usr/local/emhttp/plugins/dynamix.cache.dirs/scripts/cache_dirs -P -H
```

It does not use your settings. The list also has folders that are left out by default, such as `appdata`. It looks at
hard disks only. Add `-f` for flash storage too.

### Is it still useful when my disks never sleep?

Yes. A listing from memory is faster than one from a hard disk, also when that is spinning.

### Does it cache my files too?

No, only their names and details. The one exception are the small [folder view files](#cache-folder-view-files).

### Does it work with ZFS?

Yes. ZFS does not tell what it has in memory, so for a ZFS pool the *Folder view files* column shows what was read last.

### Can it cache a network share of another server?

No. The other server has the disks, so Folder Caching has to run there.

### How do I report a problem?

1. Turn on **Logging**, click **Apply**, and wait until the problem happens again.
2. Click **Get diagnostics**.
3. Look through the file and remove what is [private](#logging). An issue is public, everybody can read it.
4. Attach it to a [new issue](https://github.com/unraid/cache_dirs/issues/new).

## Themes and phones

The page follows the theme of your server:

| Black | White |
|---|---|
| ![The page in the black theme](docs/images/theme-black.png) | ![The page in the white theme](docs/images/theme-white.png) |

| Azure | Gray |
|---|---|
| ![The page in the azure theme](docs/images/theme-azure.png) | ![The page in the gray theme](docs/images/theme-gray.png) |

It also works on a phone:

<img src="docs/images/phone.png" alt="The settings on a phone" width="300">

## On the command line

The page starts a script for you. You can enter these options under **User defined options**:

| Option | What it does |
|---|---|
| `-e "Old*"` | Leave out all top level folders with a name like this. For a single one, see [Excluded folders](#excluded-folders) |
| `-E /mnt/user/Media/Old` | Leave out what is inside this folder, on every disk |
| `-T` | Scan one disk at a time |
| `-t 3600` | Try deeper levels again after an hour at most |
| `-a '-noleaf -name temp -prune -o -print'` | Leave out all folders called `temp`, at every level |

This shows all options. Some of them only work in a terminal: with `-h`, `-V`, `-P`, `-L`, `-q` or `-F` in the settings,
Folder Caching does not start.

```bash
/usr/local/emhttp/plugins/dynamix.cache.dirs/scripts/cache_dirs -h
```

## Development

| Path | What is in it |
|---|---|
| `source/scripts/cache_dirs` | The scanner |
| `source/FolderCachingSettings.page` | The settings page |
| `source/include/cachedirs.php` | Turns the settings into options, and finds the disks |
| `source/include/folders.php` | The folders inside a folder, for the tree of excluded folders |
| `source/include/status.php` | The status table |
| `tests/` | The tests |

`tests/options.php` checks how settings become options. It is safe to run anywhere:

```bash
php tests/options.php
```

`tests/run.sh` runs the scanner against loop mounted disks. It replaces files below
`/usr/local/emhttp`, `/boot` and `/mnt`, so run it on a disposable Linux machine only, never on a server in use:

```bash
sudo CACHE_DIRS_TEST_MACHINE=1 tests/run.sh
```

Besides what every Linux has, it needs PHP, `zip`, `unzip`, `fincore` (`util-linux-extra` on Ubuntu),
`inotify-tools`, and the tools that make the test disks: `e2fsprogs`, `xfsprogs` and `btrfs-progs`. The GitHub
workflow runs both for every pull request, and checks the scripts with `shellcheck` and `php -l`.

The pictures on this page show the real settings page, with a made-up server.
