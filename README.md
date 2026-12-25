# Pixel Library

A web-based file browser for your own images and videos. You point it at files or folders on the
computer it runs on; it stores **where each file is** (plus a little metadata) in a database - nothing is
uploaded or copied. You then organise the library with your own categories (Tags, Actors, Studios, ...) and
browse, search and filter it.

## What it does

- **Add files by location.** "Add files" opens a folder browser (Drives -> folders -> files). Tick files
  and/or folders, optionally include sub-folders, optionally tag everything you're adding, and it registers
  them. Adding the same file twice is harmless.
- **Library grid** with image thumbnails and video tiles, search (name *and* folder), type filter and sorting (incl.
  longest video). It stays fast on huge libraries: only a small window of the results is ever in the page - see
  "Big libraries" below.
- **Video previews.** ffmpeg pulls 5-10 frames from each video; hovering a video tile scrubs through them
  (left edge = start, right edge = end) with a time label. See "Video previews" below.
- **Video length filter, Playlists, Rescan folders, Duplicate finder** - see the sections of the same names below.
- **Videos the browser cannot play** (AVI, WMV, old codecs, ...): the viewer says so and offers **Make a playable copy...** (see below) or **Play in my player**.
- **Playable copies** (Library tools -> Playable copies; the viewer's "Make a playable copy..." button when a video cannot play, or select videos and press *Playable copies...*): makes an MP4 (H.264 + AAC) of videos the browser cannot play, in a background worker (`bin/convert-worker.php`), one video after the other. Save next to the original or in a folder you give; quality *Fast* (graphics card) or *Best* (CPU, slower). If the picture is already H.264 it is copied untouched (only the container and, if needed, the sound change), otherwise it is re-encoded (the size can change). The original is never changed. While copies are being made (or wait for you) a small box at the bottom left of the library shows the progress, and a message appears when one finishes. By default, when a copy is finished and checks out (readable, same length), the library switches to it and the original goes to the Recycle Bin (untick the box in the dialog to decide yourself). The original's details (size, format, resolution...) are kept for one day so the comparison still works, then dropped. If copying the picture fails, the video is re-encoded once automatically. Database writes that hit a lock are retried; a file left behind by a failed job is listed with a button to move it to the Recycle Bin, and anything the list could not record is shown in a box (and kept in `storage/convert-problems.log`). Otherwise a finished copy waits for your decision (**Play the copy** plays it right there in the browser first): **Use the new file** (the library entry points to it, keeping tags, favourite, playlists and previews, with a new fingerprint; optionally delete the original from disk), **Add as a separate file**, or **Delete the copy**. Subtitles and extra video tracks are not carried over. Table `convert_job` (schema 26).
- **Quick play:** hover a video card in the library and press the round play button in its centre. It opens that video straight in the player chosen under Settings -> Video player ("Quick play button opens videos in": the first VLC / PotPlayer found, a specific one, or this browser in a new tab). Kept in this browser; images have no button.
- **Settings** (under Configuration): choose which file formats are registered (add the ones you are missing, remove the ones you do not need), and
  set the video player's master controls (volume, speed, autoplay, play-next). The file you last watched stays highlighted in the grid.
- **Home** is the library page itself (the app starts there). **Categories** (`categories/`, the *Categories* button; `home/` still redirects there): a tile card for each category. The gear on the top right of a card handles that category: card picture, a
  placeholder picture for its tags that have no photo, name, custom fields, new tags, delete,
  and **+ Add category** adds one. A category opens its tags (`tags/`, with **+ Add tag** and a gear on each tag card that edits it
  for that tag: photo, name, notes, custom fields, bound tags, move, merge, delete); a tag opens
  the library with that tag ticked. **Library** takes you to all the files.
- **Configuration** (`configuration/`, in the top bar): cards that open Playlists, Tag settings (names of the tag info kinds, ratings, Tags-page filters, move and clean-up tools for tag links), Library tools and Settings.
- **Categories and terms.** Make any categories you like (starter: *Tags*, *Actors*). Each holds terms
  ("beach", "Jane Doe"). New terms are created on the fly when you type them. In a tag's gear you can also **move** terms to
  another category and **merge** several into one - see "Moving and merging terms" below.
- **Faceted filtering** in the Filters panel: several terms in the same category = OR, across categories = AND.
  Plus *Untagged only* (great for working through a fresh import) and *Missing files only*.
- **Long tag lists:** the Tags page loads 50 tags per scroll and keeps at most 100 on the page, like the library does
  with files. Its **Display** button changes both numbers and the number of cards per row (5 by default, 1-10).
- **Bound tags on cards:** a tag card on the Tags page shows small pictures of the tags bound to it (a vertical stack centred on the card's left edge, half outside it, as many as the Display dialog allows - 4, 5 and 8 by default - then +1, +2 ... for the rest; a full column wraps into a second one over the card; they use small cached copies of the pictures, the card keeps the full-size one).
- **Profile tags:** a second kind of link between tags, set in the tag gear (**Profile tags...**). Unlike bound tags they are display only: nothing is ever added to a file. They show on the tag's card the same way as bound tags, but down the right edge starting at the bottom. Merging keeps them, deleting a tag or category removes them (table `term_profile_tag`, schema 13).
- **Sort order of the little pictures:** each tag has an optional **Sort order** number (in its gear, next to name and notes). On every card, bound and profile pictures are shown lowest number first; tags with no number come after the ones that have one (then by name). It is one order for all cards, not per card. Merging keeps the survivor's number, or takes the merged tag's if it had none.
- **Tag filters:** next to the search box on the Tags page: rating (as shown on the card), has files or not, has its own photo or not, and two tick-box lists, *Bound tags* and *Profile tags* (tick several: a tag must have all of them). They combine with the category and search, stay in the address, and *Clear filters* resets them.
- **Keywords:** a box under the tags in the viewer takes a comma list describing the file. They are not tags (nothing appears on tag pages or in the filters); the library search box finds files by them (tables `keyword`, `media_keyword`, schema 20).
- **Tagging a file in the viewer:** Enter, a comma or leaving the box lists the name as *waiting*; tick the ones you want and press *Save*. Suggestions appear after half a second without typing.
- **Playlist from a tag or category:** the playlist button on a tag card (or a category card on Home) offers *Play in VLC / PotPlayer* (nothing saved) and *Save as playlist* (new, named after it, or added to an existing one; files already in it are skipped). Videos only. It is a copy: files tagged later join when you save again.
- **Library filters:** a bar above the results always shows what is narrowing the list: the *Filters* button, the video length list, a chip for each active filter (a category shows 3 chips, the rest are under *+N more*; each chip removes itself), *Saved* and *Clear all*. The *Saved* menu also holds the quick filters: favourites, untagged, missing files and videos without previews. *Filters* opens a panel with one list of every tag, A-Z, each row showing its category; one search box finds tags in all categories, or pick a single category beside it. Click a tag once = must have it (green), twice = must not have it (red), three times = off. *Any / all* buttons per category (any of the wanted tags, or every one), a menu to act on all tags shown and a letter jump help with long lists; chosen tags come first. *Saved* keeps named sets of filters in this browser. Cards per row is in *Display*.
- **Filters per category** (Tag settings): tick the categories a Tags-page filter is for and it shows only when one of them is chosen. A filter with nothing ticked shows everywhere (table `filter_category`, schema 19).
- **Delete from the card:** on the Tags page each card has a bin button beside its "i" and gear. It asks first, then deletes the tag (the files are not touched).
- **Move library location** (Settings): after moving your files to another drive or folder, type the old and new folder, check the preview, apply. Only the library's records change; tags, playlists and previews stay with each file, and the database is copied to `storage/backups` first. Files that were renamed or rearranged are found by their **fingerprint** (size + sampled content): new files get one automatically, *Create fingerprints* makes them for older ones. If identical copies are found you pick which to use. Exported `.m3u8` playlists keep the old paths, so export them again.
- **The five kinds of tag info on a tag card** (names renamable in Tag settings -> Names; set in the tag's gear). **Tag info I** (system name "bound", left edge, right after Tag card info II) and **Tag card info II** ("corner", left top) **Tag card info IV** ("info4", top right) and **Tag info V** ("info5", a small row above the name) are added to files together with the tag, and removed with it unless another tag on the file still wants them; **Tag info III** ("profile", bottom right) is only shown and adds to the tag's rating. The Tags page has a filter for each, Settings has tools to move tags between the kinds, and to clear links to tags without files.
- **Ratings:** each tag can have its own rating of 0.5 to 3 stars (pick it from the Rating list in its gear; "Not rated" clears it). The rating shown above the name on a tag card, and next to the name in the info modal, is **its own rating + what its profile tags add**, held to 3 stars. The *Maximum profile tags* setting (Settings page, default 10) is how many profile tags make a whole star; they count in half stars, rounded down. With a maximum of 3, 1 profile tag adds nothing yet, 2 add half a star and 3 add a star; with 10, 5 add half a star. A tag with no rating of its own counts as 0. The profile tags' own ratings don't matter, only how many there are. Merging keeps the survivor's rating, or takes the merged tag's if it had none.
- **Icon buttons**: hover one to see its name. A few that can cost you files or settings keep their text
  (e.g. *Delete from disk*). The mapping from label to icon is in `assets/icons.js`.
- **Viewer** with previous/next (buttons or arrow keys), video playback with seeking, per-file tag editing
  (comma-separated entry, focus stays put for rapid tagging; adding or removing a tag only redraws the chips), copy-path and
  *Open folder* (shows the file in Explorer) buttons, and a **heart** to mark favourites (hearted tiles show a heart in the grid;
  *Favourites* in the Filters panel filters to them). The play / playlist buttons stay pinned at the bottom of the panel;
  *Remove from library* and *Delete from disk* are tucked behind *More actions*.
- **Select mode:** as soon as one file is ticked, clicking any other tile ticks / unticks it instead of opening it (shift-click
  = range, double-click still opens the file, Esc clears the selection and leaves the mode).
- **Bulk actions:** click the tick in a tile's corner (shift-click for a range), then apply or remove a
  term for everything selected, or remove the selection from the library. The name box takes **several names at once,
separated by commas**, and can mix categories: `beach, sunset, Actors: Jane Doe, Jane Roe` applies beach and sunset in
the category chosen in the bar and both actors in Actors (a `Category:` prefix switches category for the names after it).
"Remove" takes the same list. The viewer's side panel and the "Add files" dialog also take comma-separated names.
- **Missing-file check** (Configuration -> Library tools): re-checks every registered file against the disk and flags the ones that moved.
  Files that reappear are un-flagged automatically.
- **Loading feedback.** Anything slow shows it: a thin bar across the top of the page for any request taking
  over ~0.25 s (quick ones never flash it), a dimmed grid with a "Loading..." pill while results reload, spinners
  on buttons that run long actions (which also ignore repeat clicks), a spinner over the folder list while a folder
  is read, and a spinner in the viewer until the image / video starts loading.
- **Two different "remove" actions, on purpose.** *Remove from library* only forgets the entry (the file stays on
  disk). *Delete from disk* **moves the file to the Recycle Bin** - see "Deleting files" below. Deleting a category or
  term only removes the label.

Built-in file types: jpg, jpeg, png, gif, webp, bmp, avif (images) and mp4, m4v, webm, ogv, mov, mkv, avi, wmv, ts (videos).
**They are not fixed:** the **Settings** page (under Configuration) lists the formats the app registers, and you can add any extension you
need (mpg, flv, 3gp, m2ts, heic, ... - common ones are one click away) or remove ones you never want. See "Settings: file formats" below.
(Whether a video *plays* depends on your browser's codecs - e.g. mkv/avi/wmv/ts often won't. The entry is still
catalogued, gets previews, and can be played with "Play in PotPlayer / VLC".)

## Requirements

- **Windows** (the folder picker, launcher and player buttons are written for it; the PHP code itself is portable).
- **Internet, once**, to fetch PHP (and, if you want video previews, ffmpeg) on the first start. Nothing else to install: no Apache,
  no MySQL, no XAMPP, no PHP setup.

## Install and run (standalone - no XAMPP, no database server)

1. **Get the app:** `git clone https://github.com/lankarathnayake/Pixel-Library.git`, or use GitHub's **Code -> Download ZIP** and
   unzip it into a folder you can write to (e.g. `D:\Apps\Pixel-Library` - not `Program Files`).
2. **Double-click `start.bat`.** That's all. It starts PHP's built-in web server on `http://127.0.0.1:8686/` and opens it in
   your browser. Leave its window open while you use the app; closing it stops the app.
   - **The very first time** there is no PHP yet, so `start.bat` downloads a portable one (about 30 MB, official build from
     windows.php.net, checked against its published SHA-256) into a `php` folder next to the app and carries on. Nothing is
     installed system-wide (no registry, no PATH change); delete the `php` folder to uninstall. Later starts take a second.
   - **Video previews** need ffmpeg, a separate program. If `start.bat` cannot find it, it asks whether to download it (about
     115 MB from gyan.dev, checked against its published checksum) into an `ffmpeg` folder next to the app. Answer **Y** (or wait
     20 seconds); **N** means "no previews, don't ask again" (delete `ffmpeg\declined.txt` to be asked again). Set
     `PIXEL_LIBRARY_FFMPEG=yes` to download without asking, or `no` to never offer it. Everything else works without ffmpeg.
   - Windows may show a "Windows protected your PC" notice for a script downloaded as a ZIP: choose *More info -> Run anyway*.
     `start.bat` is plain text - open it in Notepad to see everything it does.
   - No internet on that PC? Download "PHP 8.3, VS16 x64, Non Thread Safe (zip)" from https://windows.php.net/download/ on
     another machine and unzip it into a folder named `php` next to `start.bat`.
   - PHP needs the "Visual C++ 2015-2022 Redistributable (x64)", which most PCs already have
     (https://aka.ms/vs/17/release/vc_redist.x64.exe if it says a DLL is missing).
   - Already have PHP? Put `php.exe` on your PATH, or write its full path into a file named `php.path`. To keep PHP elsewhere:
     `powershell -ExecutionPolicy Bypass -File tools\get-php.ps1 -Dir D:\Tools\php` (also writes `php.path`).
3. Optional: copy `config.local.example.php` to `config.local.php` for your settings (ffmpeg path, time zone, ...).
   (Another port: set `PIXEL_LIBRARY_PORT` first. Don't want the browser to open: set `PIXEL_LIBRARY_NO_BROWSER=1`.)

**Updating**
- **Cloned with git:** `git pull`.
- **Downloaded as a ZIP:** double-click **`update.bat`**. It asks first, downloads the latest code from GitHub (about 1 MB) and
  replaces the app's own files. It **never touches** your library and settings: `storage\` (database, thumbnails, photos, playlists),
  `php\`, `ffmpeg\`, `config.local.php` and `php.path`. Files the new version no longer uses (listed in `tools/retired-files.txt`) are moved into the backup too, and only the newest 5 backups are kept. Every file it replaces is first copied to `update-backup\<date>\`, so you can
  go back. It says "you are up to date" when there is nothing new. (`VERSION` holds the ID of the version you have - GitHub fills it in
  when you download the ZIP. A ZIP from before `update.bat` existed has none: unzip a fresh download over the folder once, answer
  "replace", and from then on use `update.bat`.)
- **By hand:** download the ZIP again and unzip it over the old folder, replacing files. Same effect, because the ZIP does not contain
  your data.
- A newer database layout is upgraded automatically on the next start. To update PHP itself (security fixes), delete the `php`
  folder and start again: the newest 8.3 is fetched.

The library is one SQLite file, `storage/pixel-library.sqlite`, created on the first start and upgraded automatically
when a newer version needs new tables. **That file is your library - back it up by copying it** (with the app stopped, or
together with its `-wal` / `-shm` files if they exist). Thumbnails and actor photos are in `storage/`.

`start.bat` runs `php.exe -S 127.0.0.1:8686 router.php` with `php.standalone.ini`. `router.php` does what `.htaccess` does
under Apache: only pages, `api/` endpoints and `assets/` can be requested; everything else (code, config, the database,
this README) answers 404.

**One request at a time.** PHP's built-in server on Windows handles a single request at a time. In practice that is fine
for one person, and the app is built for it: video is sent in 8 MB slices (browsers ask for the next slice as it plays),
and the long jobs (previews, duplicate scan) run in 3-second slices. Very large jobs are best done with
`php bin\thumbs-worker.php`, which is a separate process.

### Other ways to run it

- **Under Apache (XAMPP etc.):** put the folder in `htdocs` and browse to it - it works unchanged (`.htaccess` is included).
  It needs PHP's `pdo_sqlite` (enabled by default in XAMPP).
- **MySQL / MariaDB instead of SQLite:** create a database, load `db/schema.mysql.sql`, and set `DB_DRIVER`, `DB_HOST`,
  `DB_USER`, `DB_PASS`, `DB_NAME` in `config.local.php` (see `config.local.example.php`).
- **Moving an existing MySQL library to SQLite:** `php bin\migrate-mysql-to-sqlite.php` (read-only on MySQL; keeps every
  id, tag, playlist and preview; verifies row counts and the file's integrity). Add `--force` to rebuild an existing file.
  Options: `--mysql-host= --mysql-user= --mysql-pass= --mysql-db= --out=`.

**Thumbnails:** image thumbnails need PHP's GD extension (`php.standalone.ini` enables it). Without GD the grid loads the
original image files. They are cached in `storage/thumbs/` and regenerated if the source file changes.

## Video previews

ffmpeg is **not** part of the app (it has its own licence, GPL v3 for the build used here, and is large). `start.bat` offers to
download it on first start, or run `powershell -ExecutionPolicy Bypass -File tools\get-ffmpeg.ps1` yourself: it puts `ffmpeg.exe` and
`ffprobe.exe` into an `ffmpeg` folder next to the app (git-ignored; delete it to uninstall), and the app finds them there without
any setting. Already have ffmpeg? Put it on your PATH, or set `FFMPEG_PATH` / `FFPROBE_PATH` in `config.local.php` to the two
.exe files (these settings win over everything else) - `start.bat` then never asks.

- **What is made:** frames at the *middle of equal slices* of the video, so a 10-frame video is sampled at 5%, 15%,
  25% ... 95% (middles avoid black first/last frames). The count grows with length so short clips aren't
  over-sampled: under 1 min = 5 frames, under 5 min = 6, under 20 min = 8, longer = 10. Clips under 3 seconds get a
  single frame. Each frame is a 320 px wide JPEG (`VIDEO_THUMB_WIDTH`). The duration and dimensions are also read
  and stored, and the tile shows the duration. Frames are served with "revalidate" caching (a cheap 304 when
  unchanged), so regenerated previews show up immediately.
- **Where they go:** `storage/thumbs/video/<media id>/<n>.jpg`. The `media_thumb` table points at them (media id,
  order, time in the video, file name), and `api/thumb.php?id=N&n=I` serves a frame *by that DB row*.
- **When they are made:** not while adding (a big folder would take hours). Every new video is queued as
  *pending*; then either click **Generate previews** in Configuration -> Library tools -> Video previews (shows progress, has a Stop button; a small Previews button appears in the library's filter bar while videos are waiting), or - better for thousands of videos - run the worker in a terminal:
  ```
  php bin/thumbs-worker.php                 # everything pending; safe to Ctrl+C and re-run
  php bin/thumbs-worker.php --limit=50      # just 50 videos
  php bin/thumbs-worker.php --retry-failed  # also re-try videos that failed before
  ```
  **Just some videos:** tick them in the grid and press **Generate previews (N)** in the bulk bar (N = how many of
  the selected videos still need them; videos that already have previews are skipped). If every selected video
  already has previews the button reads **Regenerate previews** and asks before redoing them. The same works for one
  video: open it and use the **Generate / Regenerate previews** button in the side panel. A selection run uses the same
  progress panel and Stop button, and only touches the videos you selected. (API: `thumbs_queue` + `thumbs_run` with
  `ids`; up to 20,000 videos at a time.)
  Several frames of one video are extracted at once (`VIDEO_THUMB_PARALLEL`, default 4). Each video is *claimed*
  by exactly one worker, so the button and the terminal can run together, and a crashed worker's claim is retaken
  after 15 minutes.
- **Failures:** unreadable/corrupt videos are marked *failed* (the tile says so) and can be retried. A video whose
  file was replaced (size changed) is re-queued the next time it is added. A moved/deleted file is flagged missing.
- Removing a video from the library deletes its preview rows and files (never the video).

## Actors (profiles, photos, notes, custom fields)

An actor is an entry (tag) of the **Actors** category; the tag's gear (on the Tags page) adds everything else. The category picker at the top
also lets you use the same page for any other category (Studios, ...).

- **The list:** search (name, notes and custom fields), sort (name, files, newest); tick several to move, merge or delete them.
  Add one actor, or several at once separated by commas.
- **Profile** (click a name): photo, name (renames the tag), notes and your custom fields. "Show the files" opens the library
  filtered to that actor; actor names in the viewer's side panel link to their profile.
- **Photo:** upload a JPG/PNG/WebP/GIF (max 5 MB) or drop it on the picture. The file's real content is checked, it is stored
  under a generated name in `storage/actors/` (git-ignored) and only served by `api/profile_photo.php` from the database record. A new
  upload replaces (and deletes) the old one; deleting the actor deletes the photo. No photo = a coloured initial.
- **Photos beside names:** wherever the library shows an actor (the Filters panel and the tag/actor chips in the viewer's
  side panel), an actor *with* a photo gets a small round photo next to the name. Hovering the photo enlarges it in a card
  with the name. Actors without a photo just show their name.
- **Custom fields** belong to a category: pick the category, press "Custom fields..." and add text fields ("Nationality",
  "Height", ...; single or multi-line). Only the profiles of that category get them, and two categories may use the same name.
  Fields made before this have "all categories" and can be limited with **Only here**. Moving a tag to another category hides
  the old category's values (they return if it moves back); deleting a category deletes its fields.
- **Deleting an actor** removes the tag from every file plus their profile, photo and field values. The
  files themselves are never touched.
- Tables added by `db/migrations/003-actor-profiles.mysql.sql` and `004-actor-photo.mysql.sql` (fresh installs already have them).

## Moving and merging terms

Put a tag in the wrong category, or ended up with two terms for the same thing ("Jane" and "Jane Doe")? Open the tag's gear on the
Tags page:

- **Move to** another category. The term keeps its files, and for an actor its profile, photo, notes and custom lists. If the
  destination already has a term with that name you are asked whether to **merge** into it instead (nothing changes unless you agree).
- **Merge into** another term: it stays, the one you are editing is removed after every file that had it gets the surviving term.
  For actors the profiles are combined: the survivor's values win, blanks are filled from the other, notes that differ are kept
  together, custom fields and list memberships it lacked are taken over, and an unused photo file is deleted.
- Your files are never touched, and nothing is added to or removed from the library by either action.

## Bound tags

In a tag's gear, press the **Tag info I...** button to bind other terms to it (from any category). Adding that term to a file
then adds the bound ones too; for example *Beach* can bring *Outdoor* and *Summer*.

- Saving a binding also adds the bound terms to files that already have the main one.
- Removing the main term from a file removes its bound terms, unless another term on that file is bound to them as well.
- Chains are followed (*Beach* > *Outdoor* > *Daylight*). Unbinding leaves the tags files already have.

## Video player controls and "last watched"

The viewer plays videos with your browser's own player; **Settings -> Video player** puts master controls over it. They are kept in
this browser (like the Display settings) and apply to **every** video you open:

- **Volume** and **start muted**, and **playback speed**.
- **Start playing as soon as a video opens** (autoplay) and **when a video ends, open and play the next file in the list** (handy for
  watching a run of videos hands-free).
- **Use what I change inside the player**: on (default), turning the volume or speed up or down in the player becomes the new setting for
  all later videos; off, the values on the Settings page are always used and a change lasts only for that video.
- **Reset the player to defaults**.

**Last watched:** when you close the viewer, the file you were on is **highlighted** in the grid (amber outline, "Last watched" /
"Last viewed" tag) so you can see where you got to after watching a run of videos. It stays until you change the filters, search or
sort (or press **Clear all**) or reload the page. If you have scrolled or jumped far away, **Go to last watched** (filter bar)
brings you back to it, even in a huge list. Nothing about this is stored: it only lives in the open page.

(The player itself is the browser's: which formats *play* still depends on its codecs. For the rest use "Play in PotPlayer / VLC".)
## Settings: file formats

**Settings** (under Configuration, `settings/`) controls which file extensions the app registers, so you are not limited to my list:

- **Videos** and **Images** are listed with the number of library files that use each format.
- **Add a format:** type the extension without the dot (`mpg`), pick Video or Image, and optionally the MIME type (what the file is
  served as; the usual one is filled in for known formats, otherwise `video/mp4` / `image/jpeg`). Common formats that are not in your
  list (mpg, mpeg, flv, 3gp, m2ts, vob, tif, heic, ...) are offered as **one-click** additions.
- **Remove a format:** new files with that extension are no longer added. If library files use it you choose: **keep them** (they
  stay and still play / show) or **take them out of the library** (never off the disk).
- A new format only affects files added from now on; **Rescan all my folders now** picks up files of that kind in folders you added
  earlier. **Reset to the built-in list** undoes all changes.
- Safety: programs, scripts and web pages (`exe`, `php`, `html`, `js`, ...) are refused as formats, and the list can never be empty.
- `.ts` is special: it is also the extension of TypeScript source, so a `.ts` file is only added if its content really is an MPEG
  transport stream (a 0x47 sync byte every 188 bytes). TypeScript files in the same folder are skipped.
- Deleting stays strict: only files whose extension is a known media format can be deleted from disk through the app.
- The list is stored in the `media_format` table (created and filled automatically in SQLite; on MySQL run
  `db/migrations/006-media-formats.mysql.sql` once). Image thumbnails need GD to decode the format (jpg, png, gif, webp, bmp, avif);
  other image formats are shown as the original file if your browser can display them.
## Tag suggestions (local AI, optional)

With [llama.cpp](https://github.com/ggml-org/llama.cpp)'s `llama-server` and a vision model (GGUF plus its mmproj file) set
in `config.local.php` (`AI_SERVER`, `AI_MODEL`, `AI_MMPROJ`), the viewer shows **Suggest tags (AI)** on videos that have
previews. The video's preview frames (up to `AI_FRAMES`, default 30) go to the model on `127.0.0.1`; it may only pick from the existing tags of one category
(`AI_CATEGORY`, default `Tags`). The three locations can also be set on the Settings page, which shows whether the model is loaded and can stop it
(so can **Stop model** in the viewer). Picks appear as waiting tags and nothing is saved until you press Save. **Try again** drops the unticked ones and asks for
other likely tags; these are less certain than the first ones. The model starts on
first use and is unloaded after `AI_IDLE_SECONDS` without requests. Suggestions can be wrong or incomplete.

## Preview grid in the viewer

Opening a video that has previews shows them in a grid first; click one to play from that moment, or **Play video** for the
start. **More previews** adds 10 (up to 30); regenerating a video's previews goes back to the usual number.

## Marking frames

In the preview grid, **Mark frames** lets you tick frames and say which tag they show (the tag is also put on the video).
Marks are stored by time in the video, in the `frame_tag` table, as examples for training a classifier.

## Tag classifier (learned from your library)

With `CLASSIFIER_PYTHON` set to a Python that has torch, transformers and scikit-learn, **Settings > Tag classifier** can
train a small yes/no model per tag from your tagged videos and marked frames (`tools/classifier.py`). **Suggest tags** then
asks it about the open video (one at a time), and Qwen, if set up, about the tags it has not learned. Training data and models
stay in `storage/classifier/`. The only download is the SigLIP vision model, once.

## Setting up the local AI (optional)

The app works without any of this. Everything below runs on your own computer; the internet is only needed for the
downloads. Written for Windows with an NVIDIA graphics card and tried on one with 8 GB of video memory. Keep the files
**outside** the app folder (`C:\llm` below; any drive works).

### 1. Suggest tags with a language model

1. From [llama.cpp releases](https://github.com/ggml-org/llama.cpp/releases) download both
   `llama-<build>-bin-win-cuda-12.4-x64.zip` and `cudart-llama-bin-win-cuda-12.4-x64.zip`, and unzip both into `C:\llm\bin`.
2. From [Qwen3-VL-8B-Instruct-GGUF](https://huggingface.co/Qwen/Qwen3-VL-8B-Instruct-GGUF) download
   `Qwen3VL-8B-Instruct-Q4_K_M.gguf` and `mmproj-Qwen3VL-8B-Instruct-F16.gguf` into `C:\llm\models`.
   Other vision models that llama.cpp supports should work too (each needs its own mmproj file).
3. In the app open **Settings > Tag suggestions (local AI)**, paste the three full paths and **Save**:
   `C:\llm\bin\llama-server.exe`, the model, and the mmproj file.

The app starts the model when you first ask for tags. The first time can take a few minutes on a hard drive.

### 2. The classifier that learns from your library

1. Install [Python](https://www.python.org/downloads/) (tried with 3.14).
2. In PowerShell:

   ```powershell
   python -m venv C:\llm\venv
   C:\llm\venv\Scripts\python.exe -m pip install torch torchvision --index-url https://download.pytorch.org/whl/cu128
   C:\llm\venv\Scripts\python.exe -m pip install transformers pillow numpy scikit-learn
   ```

3. Add to `config.local.php` (create the file next to `config.php` if it is not there; it starts with `<?php`):

   ```php
   define('CLASSIFIER_PYTHON', 'C:\\llm\\venv\\Scripts\\python.exe');
   ```

4. Open **Settings > Tag classifier** and click **Train**. The first run downloads the SigLIP vision model once. A tag needs
   50 tagged videos with previews (or marked frames in 20) to be learned.

### Using it

1. Generate previews for your videos, then open one.
2. Click **Suggest tags (AI)**, tick what is right and **Save**. **Try again** looks for other likely tags.
3. To teach the classifier, use **Mark frames** in the preview grid, then **Retrain** in Settings.
4. **Stop model** frees the video memory.

If something fails, look at `storage/ai.log` (language model) or `train.log` / `predict.log` in `storage/classifier/`.
Suggestions can be wrong; check them before saving. They are meant for describing content, not for identifying people.

## Video length filter

The filter bar's video length list: Under 5 min, 5-10, 10-20, 20-30, 30-60, 1 hour or more, or **Custom...** (from / to in minutes).
A range includes its lower end and excludes its upper end (`5-10` = 5:00 up to, not including, 10:00). Only videos whose length
is known match - lengths are read when previews are generated. The sort menu has "Shortest video" next to "Longest video".

## Playlists (VLC / PotPlayer)

Tick files in the library -> **Add to playlist** in the bar at the top of the grid (choose a playlist or "New playlist...");
the viewer's side panel has the same for one file. The **Playlists** page (`playlists/`) lists them, and for one playlist you
can drag / use the arrows to reorder, remove entries (the file stays in the library), sort (name, length, shuffle), rename, delete.

- **Download .m3u8** - a standard playlist (`#EXTM3U`, length + title + full path per file). Double-click it and Windows opens
  it in your default player. Files that are missing on disk are left out.
- **Play in PotPlayer / VLC** - saves the playlist to `PLAYLIST_DIR` (default `storage/playlists/`, git-ignored) and starts the
  player with it. Only players found on this PC are offered (VLC and PotPlayer in their usual install folders, plus `PLAYER_PATH`
  from `config.local.php` for anything else). The browser only ever sends the player's *name*, never a program path. It starts the
  player on the machine running the web server, so it works when that is your own PC; if the web server runs as a Windows service
  (Apache set up that way) the window may not appear on your desktop; with `start.bat` it always does - use the download instead.
- **Play now, no playlist needed** - tick videos in the library and press **Play in PotPlayer / VLC** in the bar (the viewer's
  side panel has it for one video). They play in the order you ticked them, through a single throw-away file
  `PLAYLIST_DIR/_now-playing.m3u8` that the next "Play now" simply overwrites - nothing is added to your saved playlists.
  Videos only; missing files are skipped.
- **Copy link** - `api/playlist.php?id=N` returns the live playlist, for VLC "Open Network Stream" / PotPlayer "Open URL"
  (works as long as the app is running).
- **Save to playlists folder** writes the `.m3u8` without opening anything.

## Rescan folders

Every folder you add through "Add files" is remembered. **Library tools -> Folders and rescan** (Configuration) lists them with how many files each has;
**Rescan** adds files that appeared since (new files only - nothing is ever removed or changed), **Rescan all** does every
folder, **Forget** stops remembering one (its files stay). Whether sub-folders are included is remembered per folder and
can be toggled. It also suggests folders that already hold most of your files but aren't remembered yet.

## Duplicates

`duplicates/` (Configuration -> Library tools -> "Find duplicates"):

- **Identical files** = same size *and* same fingerprint (SHA-1 of the size plus 1 MB from the start, middle and end; whole file
  when it is 3 MB or less). Only files that share a size are read at all, so scanning a big library is quick. "Scan" works in
  slices and shows progress; you can stop it and continue later. A file that can't be read is never reported as a duplicate.
- **Same length + resolution** is a hint list (probably the same video in another quality) - it is not proof.
- In each group you **tick the files to get rid of** (all but the suggested keeper - highest resolution / largest / oldest - start
  ticked; untick any others you want to keep), then either **Remove ticked from the library** (files stay on disk) or **Delete
  ticked from disk** (to the Recycle Bin, confirmed, logged like any deletion). At least one file always stays. "Move tags and playlist
  places to the kept file" (on by default) merges the ticked copies' tags and playlist entries into the suggested file (or the
  first unticked one) first. "Keep suggested & delete the rest" does that for every group shown after typing DELETE.
- **Play** on a video opens it in a player in a new tab (`play/`), using the player settings from the Settings page.
- Nothing is removed unless the files are genuinely in one group with the file you keep.
- Tables/columns added by `db/migrations/005-folders-playlists-duplicates.mysql.sql` (fresh installs already have them).

## Auto tag

`auto-tag/` (Configuration -> "Auto tag"): pick a category and press **Auto tag**. Every tag in it is compared with the file
names (capitals, punctuation and the extension are ignored).

- **Full match** - the whole tag is in the name as whole words: added at once and listed under **Done**.
- **Partial match** - only some of its words (3 letters or more) are there, or it is buried in other text ("JaneDoe", "cat" in
  "category"): listed under **Pending** per tag, nothing ticked; tick what you want and press **Add ticked** (they move to Done).
- Videos in both lists open in **VLC / PotPlayer** (whichever is installed; otherwise a browser tab). The lists are only for the
  current run - nothing records which tags were added automatically.
- **Undo** takes back everything added since you pressed Auto tag; **Undo selected** only what was added to the files ticked in
  Done (both only until you leave the page).
- **Only some files:** in the library, **Auto tag...** in the selection bar covers the ticked files. The *Auto tag these...* button that used the current filter is gone from the library page. It opens in a new tab; reload the library to see new counts.

## Big libraries: the sliding window (and the Display settings)

Only a limited number of tiles is ever in the page, however many files you have. Defaults: **50 per scroll, 100 at most**.

- Open the page: files 1-50. Scroll to the end: 51-100 load, so 1-100 are shown. Scroll to the end again: 101-150 load and
  1-50 are **removed**, so 51-150 are shown - and so on. Scrolling back **up** does the reverse: the previous rows reload
  and the ones at the bottom are dropped.
- **Two scrollbar modes** (Display dialog, "Scrollbar covers the whole list"):
  - **Off (default): the scrollbar covers only the loaded files.** The page is only as long as what is loaded (a few
    thousand pixels, not hundreds of thousands), so the scrollbar thumb stays large. Rows are added/dropped without the
    page jumping. Home / End load the real first / last files.
  - **On: the scrollbar covers the whole list.** Dropped rows are replaced by empty spacers of the same height (nothing
    is loaded there), so you can drag the scrollbar to any spot and the window is re-cut around it.
  In both modes windows start on a whole row, so tiles never reshuffle, and resizing the browser re-cuts the rows.
- A tile that is on screen is never dropped, so on a very tall screen the page briefly holds more than the maximum.
- **Selection is not lost:** files you ticked stay selected after their tiles leave the page (they come back ticked, and
  bulk actions apply to all of them). *Select all shown* ticks only what is on the page; *Clear* clears everything.
- The viewer (arrow keys) walks through the whole list, sliding the window as needed, and scrolls the grid back to the
  last-viewed file when closed.
- **Display** (button in the top bar) sets *Files loaded per scroll* (10-200) and *Most files shown at once* (at least
  2 x the per-scroll number, up to 1000). Saved in this browser; changing it reloads the list. On a very tall screen the
  page keeps at least enough tiles to fill the screen, even if your maximum is lower.
- API: `api/library.php?offset=ROW&limit=COUNT` (limit capped at 200 per request) alongside the older `page=`.

## Deleting files (to the Recycle Bin)

Tick files and press **Delete from disk** in the bulk bar, or open a file and use **Delete from disk** in its side
panel. The files are moved to the **Recycle Bin** (Windows; the trash on Linux), so you can restore them from there.
The app never deletes a file for good: emptying the Recycle Bin is up to you. If the bin cannot take a file (open in
another program, no permission, a drive without a Recycle Bin) the file is left alone and the message says so. The same
goes for the original after "Playable copies", copies you discard, and files removed in the duplicate finder.

- **Confirmation:** a red dialog shows how many files, their total size and the first few names. For more than one
  file you must type `DELETE`; for a single file the focus starts on *Cancel*, and Enter/Esc never confirm.
- **What goes:** the file, its library entry, its tags (the tags themselves stay) and its preview thumbnails.
- **Safety checks, per file, on the server:** only files that are in the library can be deleted (by id, never a path);
  the file must still be exactly where it was added (a folder swapped for a link/junction is refused); it must be a
  regular file of a supported type; and inside `BROWSE_ROOTS` if you set it. A request without the explicit
  confirmation word or the CSRF token deletes nothing.
- **If it can't be deleted** (open in another program, read-only, no permission) the file *and* its entry/tags are
  kept and the message says which. Other files in the same batch are still deleted. A file that is already gone just
  has its entry cleaned up.
- **Log:** every file moved to the Recycle Bin is appended to `storage/deleted.log` (time, id, size, path; `DELETE_LOG` in the config)
  so there is a record of what was removed.
- *Remove from library* is the safe one: it only forgets the entry and never touches files.

## How it works

- The browser can't tell a web server a file's real path, so the "select file/folder" step is a **server-side
  folder browser** (`api/browse_folders.php`): the PHP process lists folders on the machine it runs on. That is why the
  app is meant to run on the same computer you're using.
- `media` rows hold the absolute path, a hash of it (for de-duplication; case-insensitive on Windows), type,
  size, modified time and image dimensions.
- `api/file.php?id=N` streams a registered file (HTTP Range supported, so video seeks). It only serves files
  **that are in the library, looked up by id** - never an arbitrary path. `api/thumb.php?id=N` does the same for
  thumbnails.

```
index.php, pages/    pages          assets/   CSS + JS (no framework, no build step)
api/                  JSON endpoints and streaming core/     PHP classes (all SQL lives here)
api/file.php, thumb.php   streaming      db/       schemas (sqlite + mysql) and migrations
common/                    bootstrap      tests/    backend tests
start.bat  router.php      standalone launcher + its router
tools/get-php.ps1          portable PHP downloader    tools/get-ffmpeg.ps1   ffmpeg downloader
update.bat                 ZIP installs: update to the latest version (tools/update.ps1)
bin/thumbs-worker.php             CLI worker for video previews
bin/migrate-mysql-to-sqlite.php   one-off copy of a MySQL library into SQLite
```

## Security model - read this before exposing it

The app can list every folder on the machine and has **no login**. So by default it:

- only answers requests from `localhost` (IP *and* Host header checked - also blocks DNS-rebinding pages),
- requires a CSRF token on every state-changing request,
- only serves files that were registered through the picker,
- can be confined to specific folders with `BROWSE_ROOTS` in `config.local.php`.

Do not set `ALLOW_REMOTE` unless you have put your own authentication in front of it.

## Tests

```
php tests\run.php                              (SQLite: a throw-away temp file)
set TEST_DRIVER=mysql && php tests\run.php     (the same tests on MySQL: database pixel_library_test; user root without
                                               a password, or set TEST_MYSQL_HOST / TEST_MYSQL_USER / TEST_MYSQL_PASS)
```
Backend tests (adding, dedupe, search/filters, taxonomy, missing files, removal, video previews, permanent deletion, actors,
folders, duplicates, playlists, Unicode names). They create and drop their own throw-away database, a temp folder of dummy
files and a temp thumbnail folder - they never touch your real library, files or `storage/thumbs`. The video-preview tests
generate real videos with ffmpeg; if ffmpeg isn't on the PATH, point to it with the `FFMPEG_PATH` / `FFPROBE_PATH`
environment variables, otherwise that section is skipped.

## Database

Two engines behind one small layer (`core/Db.php`), chosen by `DB_DRIVER` (default `sqlite`). All SQL is in `core/` and is
plain SQL both understand; deletes are explicit rather than relying on cascades. Where they differ, `Db.php` handles it:

- **Names compare case-insensitively for any letter** (MySQL's `utf8mb4_unicode_ci` does). On SQLite the name columns use a
  `UNICODE_CI` collation registered on every connection - case-insensitive, sorted like MySQL (punctuation, digits, letters,
  emoji last) - and `LIKE` is replaced by a Unicode-aware version. Unlike MySQL, accents still tell names apart ("e" and
  "é" are different). Because those columns depend on it, other tools (sqlite3.exe, DB Browser) cannot sort or search them
  without registering a collation of that name.
- **A new SQLite file is created from `db/schema.sqlite.sql`** and upgraded by `db/migrations/sqlite/NNN-*.sql` files
  (numbered; the file's `PRAGMA user_version` says how far it is). Bump `Db::SCHEMA_VERSION` when adding one.
- **SQL rule for contributors:** a PDO parameter is text; SQLite only converts it to a number when it is compared with a
  column, not an expression - write `ROUND(x) = ROUND(?)`, not `ROUND(x) = ?`.
- SQLite runs in WAL mode with a 15-second busy timeout, so the web server and `bin/thumbs-worker.php` can work at the same time.
## License

MIT - see `LICENSE`.
