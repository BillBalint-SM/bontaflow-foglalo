# Install Foglaló on ordinary PHP hosting

Foglaló is plain PHP 8.1 or newer (with the `mbstring` extension), no database and no Composer. This guide is for shared
hosting with a control panel (cPanel, DirectAdmin or similar), where you can upload files, choose a domain's web root and
add a cron job. Allow about 30 minutes.

You need: a domain or subdomain for the booking page (HTTPS), an email account on your host for sending mail, SSH or
terminal access on the host (or PHP 8.1+ on your own computer; without either, see "No terminal" in step 3), and
optionally the secret iCal address of the calendar whose busy times must stay free.

## 1. Upload the files

1. Unpack `foglalo-<version>.zip` on your computer. It holds one folder with `public/`, `src/`, `bin/` and this guide.
2. Upload that whole folder to your hosting account, **next to** your web folders, not inside one. For example
   `/path/to/foglalo/`.
3. In the control panel set the **document root (web root)** of the booking domain or subdomain to the `public` folder
   inside it, for example `/path/to/foglalo/public`. Only `public/` may be reachable from the web: the code, the
   settings and the bookings stay one level up, out of reach.
4. Choose PHP 8.1 or newer for that domain in the panel and make sure `mbstring` and `openssl` are switched on (they are by default).

If your host cannot point a domain at a subfolder, this tool is not a good fit for it: the settings and bookings must never
sit under the web root.

## 2. Settings and data folder

1. Create a folder for the bookings **outside** `public/`, for example `/path/to/foglalo-data/` (the PHP user must be able to write there).
2. Copy `config.example.json` to `config.json` in the project folder (`/path/to/foglalo/config.json`, still outside `public/`).
3. Edit `config.json` and set at least:

| Setting | What to put |
| --- | --- |
| `provider_name` | Your name or business name |
| `contact_url` | A page where people can contact you (also used by the privacy notice) |
| `base_url` | The public address of the booking page, with `https://` and a closing `/` |
| `owner_email` | Where you get a notice for each booking |
| `data_file` | Full path of the bookings file, for example `/path/to/foglalo-data/bookings.json` |
| `timezone`, `service_name`, `duration_minutes`, `weekdays`, `start_time`, `end_time` | Your opening rules |
| `smtp` | Your mail account: `host`, `port`, `encryption` (`ssl` or `starttls`), `username`, `password`, `from` (copy the shape from `smtp_example`) |
| `busy_ical_url` | The secret iCal address of your calendar, or leave empty |

Everything else has a working default. `README.md` lists every setting.

## 3. Operator password

Set the operator password (used at `<your address>/?a=admin`) from the host's terminal or SSH:

```
php /path/to/foglalo/bin/password.php /path/to/foglalo/config.json
```

It asks for the password twice and stores only its hash in `config.json`.

**No terminal on the host:** if PHP 8.1+ runs on your own computer, run the same command there on a copy of `config.json`,
then upload the file again. If not, add a **one-time** cron job in the panel that runs within the next minutes:

```
echo 'your-password' | php /path/to/foglalo/bin/password.php /path/to/foglalo/config.json
```

The password must not contain an apostrophe (`'`), because the line puts it between apostrophes. On cPanel-style panels a cron
job repeats, so set it to run every minute and delete it right after it has run once (running twice does no harm: it only
writes a new hash of the same password).

Once it has run (the `operator_password_hash` setting is filled in), **delete that cron line at once**: the panel shows the
password in plain text there. Pick a password you use nowhere else. The setup check in step 4 needs no terminal either: use the
"Setup check" page of the operator area.

## 4. Check the setup

```
php /path/to/foglalo/bin/setup.php /path/to/foglalo/config.json --lang=en --mail
```

It prints one line per check, with the fix for every `[Problem]`, and exits 0 only when nothing is red. `--mail` sends
a test mail to `owner_email`. Repeat until it is green. The same list is in the operator area (`?a=admin`, "Setup check").
The "timed job" line stays red until step 5 has run once.

## 5. The timed job (cron)

Add one cron job in the panel, every 5 minutes:

```
*/5 * * * * php /path/to/foglalo/bin/job.php /path/to/foglalo/config.json
```

It deletes old bookings, writes a daily backup, refreshes the calendar copy, releases expired holds, retries failed mails and
sends reminders. If the panel offers several PHP versions, use the full path of the PHP 8.1+ program it shows. Run the setup check again after five minutes.

## 6. Try it

Open your booking address, book a time with your own email address, open the manage link in the mail and cancel it.
Open `?a=privacy` (the "Privacy" link at the bottom of every page): it is a **template**, filled from your settings.
Read it, adapt it to how you really work and have it checked; it is not legal advice.

## Updating

Read the new `CHANGELOG.md` first. Then **delete** the old `public/`, `src/` and `bin/` folders and upload the new ones;
keep `config.json` and the data folder. Do not upload over the old folders: a file the new version no longer has would stay
behind, and a leftover text file can stop every page. Run the setup check afterwards.
