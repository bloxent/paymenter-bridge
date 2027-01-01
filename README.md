# Bridge for Paymenter

Your shop and your Pterodactyl panel as one. People buy here, their server is made there, and one sign-in opens both.

<!-- cover -->
![Bridge for Paymenter: your shop and your panel as one](art/cover.png)
<!-- /cover -->

This is the half for the shop. With Pterodactyl 2, the other half is [Bridge for the panel](https://github.com/bloxent/bridge). **Pterodactyl 1 works without anything in the panel**, with two keys. You need Paymenter 1.6.

## What your customers get

- Their server on the page of its service: address, load, start, stop, restart and the console
- **Everything about the server without leaving the shop:** files with an editor and uploads, databases, backups, schedules, helpers, start values and a new installation
- Schedules in plain words ("every day at 04:00"), and rights for helpers as whole areas, not as forty single boxes
- A file that was changed in the meantime is never written over without a question
- One button into the panel, without signing in again
- A choice of game, name and start values when they buy, only as far as you allow
- A letter when the server is ready, and one before it is deleted

In English, Arabic, German, French, Spanish, Russian and Chinese.

## What it takes care of

- **Never two servers for one order.** Every step is written down first. When the panel is silent, the order waits and is tried again.
- **Full is full.** Nobody can buy a server that has no room. If you like, the page of a product says how many places are left, and it is always the true number.
- **Not paid** means paused. Once it is paid, the server is open again.
- **No sudden deletion.** When a service ends, the server is paused and deleted days later, seven unless you choose otherwise. You see the list before, and can keep a server or delete it at once.
- More memory, disk or processor after an upgrade, on the same server.
- A service that goes to another customer takes its server along.

<!-- pictures -->
## In pictures

### The server on the page of its service

Address, load, start, stop and one button into the panel, without signing in again.

![A service page with a running game server](art/page.webp)

### Files, without leaving the shop

Folders, uploads by dropping them on the page, packing, unpacking, copies and SFTP.

![The files of a game server in the shop](art/files.webp)

### Change a file where it lies

When the game or a friend changed the file in the meantime, nobody's work is lost: the page asks which one stays.

![A text editor with the settings of a game](art/edit.webp)

### Things that happen by themselves

Choose a day and a time in plain words. Restart, start, stop, a backup or a command, one after the other.

![The schedules of a game server: a restart every night and a backup every week](art/schedules.webp)

### Backups

Make them, keep them, download them and put them back.

![The backups of a game server](art/backups.webp)

### Databases

With address, user and a password that is only shown when somebody asks for it.

![Two databases of a game server](art/databases.webp)

### Friends who help

Invite somebody and say in plain words what they may use.

![The helpers of a game server and what each may use](art/helpers.webp)

### How many places are left

Always the true number, straight from the panel. You choose from when on it is shown.

![The page of a product that says three places are left](art/places.webp)

### Name and start values

Switches, lists and text, by the rules of the game. The version of Java too.

![The name and the start values of a game server](art/settings.webp)

### Every server that belongs to a service

See what is paid, what is in use and what will be deleted, before it happens.

![The list of servers in the admin area](art/servers.webp)

### Move in with what you have

Servers that exist in your panel already are joined to services. Nothing is made anew.

![The page to join existing servers with services](art/move.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The same page in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The same page on a phone">

<!-- /pictures -->

## Set it up

<!-- way -->
The short way is one press on our page [Bloxent](https://github.com/bloxent/paymenter-bloxent), or `blx shop install bridge` on the command line. By hand:
<!-- /way -->

1. In the panel: install Bridge, open it in the admin area and make a code.
2. Put the folder `BloxentBridge` into `extensions/Servers` of your Paymenter.
3. Admin area, **Servers**, new, **Bridge**. Paste the code and press the button that tests the connection.
4. Make a product that uses it, and choose games, places and sizes.

### With Pterodactyl 1, by keys

1. In the panel, admin area, **Application API**: make a key that may read and write servers and users, and read everything else.
2. In the account of an administrator, **API Credentials**: make a second key. If you limit it to addresses, give the one of your shop.
3. In the shop, admin area, **Servers**, new, **Bridge**: choose "Pterodactyl 1 or Pelican, with keys", fill in the address and both keys, and press the button that tests the connection.

Customers get the same pages in the shop: console, files, databases, backups, schedules, helpers and start values. Two things need our half in the panel, so they only come with Pterodactyl 2: one sign-in for both, and one design for both. With keys, the button into the panel is a plain link, and people sign in there with the account the panel makes for them.

Both keys can do a lot. They are kept encrypted and never leave the shop. Whatever a customer does is only ever sent to their own server.

The queue and the scheduler of Paymenter have to run, as for Paymenter itself.

## You already sell with the link that Paymenter brings along?

Open **Bridge, Move in**. For each product you first see which services were found in the panel. A server only moves when its number **and** the address of its customer fit. Nothing changes on a server, and you can go back by choosing the old server for the product again.

**You come from another shop?** Products that were brought by [Move](https://github.com/bloxent/paymenter-move) stand there too. Their servers are found by the number the service had in the old shop, and the product learns its game and size from them. A server without any number is only offered when its customer has exactly one service and one server and confirmed the address, and you have to agree to it.

Services that were not found stay on the list, and can be joined later.

CPU pinning, dedicated IP and port ranges are not taken over. The page tells you when a product uses them.

## What customers may do in the shop

Every page of a server can be switched off for your whole panel: Admin area, **Servers**, your Bridge. Without the console, schedules cannot send commands either. Databases and backups only show when the product has room for them. The panel itself decides what is possible, with its own rights, limits and records, as if the owner of the server had pressed the button there. These pages need Bridge 1.1 in the panel too; with an older one, the shop shows what it showed before.

Uploads and downloads go straight between the browser and the machine the server runs on, with a link that holds for minutes. When your shop uses https, that machine has to as well.

## Product options

Name an option of Paymenter `memory`, `disk`, `cpu` or `backups`, and it wins over the number in the product.

## Good to know

- Keys were tried with Pterodactyl 1.15.3 and a real machine. Not tried: Pelican, which is built on Pterodactyl 1 and answers in the same words for most things. Tell us what you see.
- There is no last backup before a server is deleted.
- An upgrade changes the size, not the game.
- One service is one server. A quantity above one is refused.

## Tests

`tests/run.sh <container>` runs them against a pretended panel, silence at every step included. `tests/live.sh` uses a real local panel: it buys, runs, pauses and deletes. `tests/keys.sh` does the same with a panel that only has keys. `tests/pages.sh` presses every button of the pages of a server on a real panel. Never on a shop with customers.

Bloxent by Zrzur. See `LICENSE`.
