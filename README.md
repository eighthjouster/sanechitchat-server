# SaneChitChat community server

SaneChitChat is a calm, private chat app for one small, closed group: a club,
a congregation, a group of neighbors. Each group runs its own **community**,
and this is the server a community runs on. Install it on your own web
hosting, and the people in your group point the SaneChitChat app at its
address.

- Nobody joins on their own: every channel has a passcode, and the moderator
  lets each person in.
- Messages and photos are deleted from the server 24 hours after they are
  sent. Phones keep what they received.
- No ads, no tracking, no analytics, no third-party services.

To see one before installing your own, try **Sane-Public**, a public demo
community run by BlueValente: in the app, enter the address
`sanechitchat.potatobreadshop.com/sane-public`. The usual rules hold there too:
no toxic behavior or harassment, no spam or advertising, and nothing illegal.

The app: [SaneChitChat on the App Store](https://apps.apple.com/us/app/sane-chitchat/id6809558955).
The Android app is on its way to Google Play. More about the app:
<https://sanechitchat.potatobreadshop.com/>.

## What you need

- Web hosting with **PHP 8.1 or later** and the `pdo_mysql`, `mbstring` and
  `json` extensions. `gd` is optional but recommended (hidden data is always
  removed from photos; with `gd` they are also redrawn, so only their pixels
  are kept). Ordinary shared hosting is enough: there is no build
  step, no background process, nothing that needs root, and no Composer.
- **MariaDB** (developed and tested on 10.11) and a database user.
- **Apache** (2.4 or 2.2) that reads `.htaccess` files. The files that must
  stay private are protected by `.htaccess` rules. A server that ignores them
  (nginx on its own, OpenLiteSpeed) is not safe to use until you deny the
  same files in its own configuration; step 5 below is the check.
- **HTTPS.** The app only talks to `https://` addresses.

## Install

Download the latest release from the
[releases page](https://github.com/eighthjouster/sanechitchat-server/releases)
(`.zip` or `.tar.gz`), then:

1. **Database.** Have a database user ready. If your host makes you create
   databases in its panel (most shared hosting does), create an empty
   database there and give the user all privileges on it. On your own server,
   setup can create the database for you.
2. **Upload** the contents of the release into a folder under your web root.
   The folder's name becomes part of your community's address, for example
   `https://example.org/ourclub`. Upload hidden files too (`.htaccess`,
   `.user.ini`).
3. **Open `https://example.org/ourclub/setup.php`** and fill it in, in one
   sitting: the first person to submit the form becomes the moderator. It
   asks for the database (host, name, user, password), a name for the
   community, and the moderator's name and PIN (or a password; see "A password
   for the moderator" below). The PIN is exactly 4 digits, as in the app.
   Setup can also take a table prefix (see "Sharing a database"). Setup creates the tables and writes `config.php`.
4. **Sign in.** Setup shows your community's address and a QR code. In the
   app, on the Community address screen, type the address or tap **Scan a
   code**, then sign in with the moderator name and PIN.
5. **Check that nothing private is served.** Each of these must answer `403`
   or `404`, never `200`:

   ```bash
   for f in config.php config.php~ .user.ini .htaccess src/Db.php bin/install.php; do
     curl -s -o /dev/null -w "%{http_code}  $f\n" "https://example.org/ourclub/$f"
   done
   ```

   And this must answer with your community's name:

   ```bash
   curl https://example.org/ourclub/api.php/info
   ```

   If it does not, your host is not passing `PATH_INFO` to PHP, which the app
   needs.
6. Delete any editor backup or copy of the settings from the folder
   (`config.php~`, `config.php.bak`). You may delete `setup.php` too; once
   `config.php` exists it only ever says "Already set up".

Share the address with your group from the app: **Moderate**, then **Share
your community**. The community's own web page (`https://example.org/ourclub`)
shows the address and its QR code as well.

### From the command line

Instead of the setup page, with shell access:

```bash
php bin/install.php --db NAME --user USER --password PASSWORD \
  --moderator "Your name" --pin 1234 --name "Our club" [--host 127.0.0.1] [--port 3306] [--create-db] [--prefix p_]
```

With `--moderator-password TEXT` in place of `--pin 1234`, the moderator signs
in with a password.

## Sharing a database

By default the tables have plain names (`users`, `messages`, and so on), which
is right when the database is yours alone. If you must share one database with
something else, give setup a **table prefix** (up to 20 letters, digits or
underscores, for example `club_`). It is optional, and it goes in
`config.php` as `table_prefix`. Two communities need two installs, each in its
own folder with its own `config.php` and its own prefix. Never point two
installs at the same prefix.

## A password for the moderator

The moderator may sign in with a password instead of a PIN, never both.
Members always have PINs. A password is at least 8 characters and at most 72
bytes, with no line breaks, used exactly as typed. Choose it at setup (the "password" choice, or `--moderator-password`),
or switch later in the app. This needs app version 1.1.0 or later.

Three settings in `config.php` shape it (see `config.example.php`):

- `moderator_sign_in`: `'either'` (the default) lets the moderator choose a
  PIN or a password. `'password'` allows a password only: a moderator who
  still has a PIN signs in with it once more and must create a password
  before doing anything else.
- `moderator_password_check`: `null` by default. A host that keeps the
  moderator's password itself can set a function that takes the typed password
  and returns true when it is right. The stored password is then ignored and
  the app cannot change it.
- `moderator_handover`: `true` by default. Set it to `false` and the
  moderator cannot hand moderation over to someone else.

## Running it

- **Backups** are yours to arrange, with your host's tools: back up the
  database and `config.php`.
- **Old messages** are purged by the server as it runs. `php bin/purge.php`
  exists for a daily cron entry as a backstop; nothing depends on it.
- **A moderator who cannot sign in.** Wrong PINs or passwords lock sign-in
  for a while (at most an hour). With shell access, `php bin/unlock.php
  "<name>"` clears the locks on that account.
- **A deleted community.** A moderator can delete the whole community from
  the app. It then keeps only a marker, so nobody can set up a new community
  over it from `setup.php`. To start again in the same folder:
  `php bin/reopen.php --yes`, then open `setup.php`.
- **You are the operator.** The people in your community trust you with their
  names, messages and photos for the time the server holds them. Tell them
  who runs the community and how to reach you.

## The moderator forgot the PIN or password

With shell access, run `php bin/reset-moderator-sign-in.php` in the folder. It
asks whether to set a PIN or a password, then reads the new one twice from a
hidden prompt. It signs the moderator out everywhere and clears every lock;
the moderator signs in again with the new one. It refuses when
`moderator_password_check` is set (change the password where the host keeps
it).

## Upgrading

1. Back up the database and `config.php`.
2. Upload the new release over the old files. Keep your `config.php`.
3. Run `php bin/migrate.php` in the folder. It brings the database to the new
   version's schema (now schema 8, which adds moderator passwords), and does
   nothing when there is nothing to do.

## Writing your own client

The API the apps use is described in [API.md](API.md): signing in, joining
channels, reading with one polling route, and sending messages, photos and
reactions.

## About the code

Plain PHP with no dependencies. `api.php` is the API the app talks to,
`index.php` the community's web page, `setup.php` the installer, `src/` the
code behind them and `bin/` the command-line tools. Comments that mention
`docs/`, an "audit" or a "sweep" refer to the maintainers' development notes,
which are not part of this repository; the test suite is kept with them.

## License

Copyright (C) 2027 BlueValente LLC.

This program is free software: you can redistribute it and/or modify it under
the terms of the GNU General Public License, version 3, as published by the
Free Software Foundation. It is distributed in the hope that it will be
useful, but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See [LICENSE](LICENSE).

The SaneChitChat apps are separate programs and are not covered by this
license.

Questions: <sanechitchat@potatobreadshop.com>.
