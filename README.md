# Scanner

Says early when something harmful lies on a game server, how sure that is, and what to do about it.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![The page Security of a server with three finds](art/page.webp)

## What you get

Every server gets a page **Security**. It says when the server was last checked and what was found. Each find says in plain words what it is, whether that is
sure, likely or only a hint, what exactly was seen, and what to do. From there people can put the file aside, bring it back, delete it for good, or mark the
find as harmless. Below stands simple advice for Minecraft servers with a link to the page where it is changed: accounts that are not checked, a remote
console with a weak password, many operators, no whitelist.

It looks for

- files whose checksum is on a list of proven harmful files, and marks of known families that spread through plugins and mods
- coin miners, programs that steal sign-ins, web shells, command lines opened to somebody far away
- plugins that hide an address or a command in rows of numbers, or that fetch and run something from a bare number address
- scripts that run a download straight away, and programs that call themselves text or pictures
- programs on a Java server that the game does not need, and suspicious start commands
- a Minecraft server whose processor is at its limit for hours while nobody plays

It looks a few minutes after files changed (through the panel, SFTP, an install or another extension), at night, and when somebody presses the button. Only
what is new since the last time is read, and once a week everything. One server at a time on each node, and the program on the node runs with low priority, so that games
do not notice.

**Nothing is ever deleted or moved by itself.** If you want, a sure find stops the server; that is off at first, see Settings. Right before a file is put
aside it is compared with the one that was checked. If somebody changed it in between, nothing is moved and you are asked to check again. A file that is brought
back is checked again.

For the owner of the panel, under Scanner in the administration

- all servers, the heaviest finds first, and one button to check them all
- every rule on or off
- your own rules: words or a pattern, in which files, and what people read. A pattern is tried first and refused when it takes too long
- your own lists of checksums, as a text or from an https address that is read once a day
- everything that was marked as harmless, and by whom; marks for all servers
- the history of all checks

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese.

## Every feature in pictures

### Check now

A check reads what is new and shows how far it is. Below stands simple advice for Minecraft servers.

![A running check and three pieces of advice about server.properties](art/never.webp)

### See why

Details show in which file inside the find sits and what exactly was seen.

![The details of a coin miner inside a plugin](art/details.webp)

### Put a file aside

The file leaves the server and waits in a closed folder on the node.

![The question before a file is put aside](art/aside.webp)

### Bring it back or delete it

Files that are put aside stand in their own list.

![A file that was put aside, with buttons to bring it back or delete it](art/away.webp)

### Say that it is harmless

The find is not reported again as long as the file stays the same.

![The question before a find is marked as harmless](art/harmless.webp)

### Watch over all servers

All servers with the heaviest finds first, and one button to check them all.

![The overview for the owner](art/admin.webp)

### Choose the rules

Every rule on or off.

![The list of rules with a switch for each](art/rules.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The page Security in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The page on a phone">

## What it cannot do

- Finding nothing does not prove that a server is clean. Somebody who writes something new and hides it well is not found.
- One check names at most 5,000 files that can be run and 5,000 others; when there are more, the page says so. The program on the node reads all of them for the known signs.
- Each check first proves that the program on the node still sees. It puts a small archive `.scanner-check-...` into the folder of the server, with harmless pieces of text, one for each
  word the program knows, and deletes it again. If the program does not name all of them, the check ends with "The check did not work on this node", and earlier finds stay. ClamAV is not
  proven this way: what it found stays until the file changes, is put aside or is marked as harmless.
- What could not be read, because it is too large, locked or broken, is counted and named on the page.
- A pattern of your own finds places of up to 4,000 characters.
- Worlds, pictures, sounds and logs are not read closely, because nothing in them is run. Files over 64 MB are read only by the program on the node.
  Archives are opened two levels deep.
- It does not know which plugin versions have known security holes. There is no free and reliable source for that, so it says nothing about it.
- The hint about work without players needs a Minecraft server that answers the server list.
- It was tried with the EICAR test text, made-up signs and dummy archives of our own, not with real harmful files.

## False alarms

On 2026-12-23 the closer look of the panel read 130 well-known plugins and mods (112 different files) from Modrinth and Hangar: 45 plugins from Modrinth, 35 for Fabric, 15 for Forge and
NeoForge, 35 from Hangar. None was reported. The same 130 files
were then put on a test server and read the whole way, by the program on the node too: again none, in 136 seconds on a busy computer.

You can repeat it with your own folder: `php tests/honest.php <folder>`.

## The lists that come with it

| List | Checksums | Source | Licence |
|---|---|---|---|
| fractureiser (June 2023) | 13 | [the public investigation](https://github.com/trigram-mrp/fractureiser/blob/main/docs/tech.md) | CC BY-SA 4.0 |
| Windows Borderless (May 2024) | 4 | [the notice of Modrinth](https://modrinth.com/news/article/windows-borderless-malware-disclosure) | no licence named |

They are small. For more, add a list of your own. MalwareBazaar for example offers exports under CC0 and asks for a free key, which goes into the address; we
have not tried that one.

## With Zrzur Bot

Where the extension Zrzur Bot is there, the mails about finds go through Zrzur for whoever chose that under Notifications. The message names the server and how many were found, never a file, a path or a rule. It follows the mail switches of the administrator: no mails set up, no message.

## With Plans

With the extension Plans you decide per group of eggs whether the Scanner watches a server at all and whether people may start a check themselves. While it is
closed for a server, its page and notice are gone and no check starts by itself (after changes, at night, the hint about heavy work). Files put aside stay
aside, and administrators can still check the server from the administration. Without Plans nothing changes.

## Install

    byp install https://github.com/byteprinthq/scanner

You need Pterodactyl v2, [byp](https://github.com/byteprinthq/byteprint) and the extension [Node](https://github.com/byteprinthq/node) with its program on each
node. Without byp: take the `.byp` file from the newest release, rename it to `.pteroext` and upload it under Admin, Extensions. The queue worker and the
scheduler (cron) of the panel have to run, as Pterodactyl asks for anyway. If ClamAV is installed on a node, its finds are shown too. While no node has the program yet, Scanner runs nothing on the schedule.

## Settings

Under Admin, Extensions, Scanner.

| Setting | At first |
|---|---|
| Check after changes | on |
| Check every night, from and until | on, 2 to 6 |
| Days until everything is read again | 7 |
| Servers checked at once on one node | 1 |
| Mail to the owner of the panel, and to which addresses | on, every administrator |
| Mail to the owner of the server | on |
| Stop the server when a find is sure | off |
| Hours of heavy work without players | 3 |
| Ask Modrinth about files with a find | off |
| Days the history is kept | 60 |

Mails name finds that are sure or likely. Each person gets one mail about all of their servers, at most one in ten minutes. Hints only stand on the page.

**Stop the server when a find is sure** counts only for something new and sure in a file that the game loads: plugins, mods and the program of the server. A text
for testing scanners never stops anything. Still, anybody who may upload files to a server can cause this stop, so it is off at first. A stopped server stays
off: put the file aside, then start it on its console page as usual.

## Rights

| Right | Allows |
|---|---|
| `ext.scanner.view` | see what was checked and found. Also needs the right to read files; what was seen inside a file also needs the right to open files |
| `ext.scanner.scan` | start a check |
| `ext.scanner.act` | put aside and delete (also needs the right to delete files), bring back (also needs the right to create files), mark as harmless |

A find that is sure can only be marked as harmless by an administrator, so that whoever put a miner on a server cannot silence it. A mark counts for exactly that
file; when the file changes, it is reported again.

## What leaves your panel

At first nothing. Files are never sent anywhere.

- **Ask Modrinth about files with a find** (off): your panel sends the SHA-1 checksum of such plugins and mods to `api.modrinth.com`.
- **Lists with an address** (none): your panel reads that address once a day.

## Remove it

    byp remove scanner

Nothing stays on the panel: history, rules, lists, marks and settings are deleted.
Remove it while it is switched on: when it is off, the panel does not ask it to tidy up, and its tables (`scanner_...`) stay in the database.

Files that were put aside belong to people. They lie on the node, outside of the server, and stay there. So look first at the end of the page Scanner in the
administration: it says how many there are, and brings all of them back or deletes them. On the command line, the first line says what lies where, the second brings it
back for one server:

    php artisan scanner:bring-back
    php artisan scanner:bring-back <server>

A check that is running while the extension is switched off or removed ends quietly.

## Build it yourself

    byp dev

`tests/unit.php`, `tests/panel.php`, `tests/blind.php` (a node that went blind) and `tests/honest.php` say in their first lines how they are run.

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
