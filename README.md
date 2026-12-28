# OPMedia

**The media library in order: folders, files replaced without changing their address, the ones nobody uses, and SVGs uploaded safely.**

Drag files into folders. Put a new photo or a new PDF in the place of the old one, and every page shows it. Find what takes up room for nothing, and set it aside before deleting it.

Requires WordPress 6.4 and PHP 7.4, or newer. Tested up to WordPress 7.2. Part of OpenPlugWP: open source WordPress plugins, written from scratch.

![The media library with its folders](.github/screenshot.png)

## What it does

- **Folders** beside the library, one inside the other, and in the window that chooses a picture. Drag files and folders, or choose the folder in the details of a file. What you upload goes in the open folder.
- Brings the folders made with other plugins.
- **Replaces a file** at the same address. The addresses of the smaller sizes keep opening too, even if the new photo has other proportions. A picture of another kind is turned into the kind of the old one.
- Browsers and page caches get the new file at once, and the old one can come back for 30 days.
- **Finds the files nobody uses**: it reads pages, fields, page builders, settings, widgets, the theme and the tables of other plugins, and says how much room they take.
- Sets them aside before deleting them: they leave the site, and come back with a click if something is missing.
- Shows, for each file, the pages that use it.
- **SVG files**, off until you turn it on: only for the roles you choose, and each one is rewritten with only its drawing.

## Install

Clone the repository into the plugins folder of your site, then activate OPMedia from the Plugins page:

```
git clone https://github.com/openplugwp/openplug-media.git wp-content/plugins/openplug-media
```

Without git: **Code → Download ZIP**, unzip it, rename the folder to `openplug-media` and copy it to `wp-content/plugins`.

## First steps

1. Open **Media → Library** and make a folder. Drag some files into it.
2. To replace a file, open its details and click **Replace the file**.
3. Open **OpenPlugWP → Media** and look for unused files.

## Your data

- Folders are terms of WordPress, in a taxonomy of ours. One option for the settings, one for the last search, one table with where each file is used.
- Old files are in `uploads/openplug-media-old`, each in a folder with a name nobody can guess, for the time you choose.
- For its work it contacts no other server.
- Deleting the plugin removes folders, settings and old files. What is set aside goes back to the library first, in the folder `put-back` of the uploads if another file has taken its name by now. Your files stay, each at its address.
- The copy from openplugwp.com asks our site for the list of the new versions, when WordPress looks for its own. The list is the same for everybody: the question does not say which site asks, nor which plugins it has. `add_filter( 'openplug_updates', '__return_false' );` turns it off.

## What it leaves out

- It does not move files on the server: folders are only in the library.
- A file is in one folder at a time.
- A file can't be replaced with one of another kind, except pictures: its address would change.
- Files kept on another server by a plugin can't be replaced or set aside.
- A file used only outside the site, in an email or on another site, looks unused.
- In the tables of other plugins it looks for addresses, not for numbers.
- SVGs lose scripts, links, letters loaded from outside and everything that is not a drawing.

## For developers

- What the plugin can do is described for programs and AI too: `GET /wp-json/openplug/v1/actions` lists every action with what it needs, `POST /wp-json/openplug/v1/actions/openplug-media/{action}` does it. With WP-CLI: `wp openplug actions --user=<login>`. From WordPress 6.9 they are also abilities. Always with the permissions of who is signed in.
- `openplug_media_changed` fires when a file was replaced, set aside or put back.
- `openplug_media_unused` filters whether a file that was not found anywhere is really not used.

## Tests

They need Node 22, WP-CLI and a throwaway WordPress with only this plugin active, user and password `admin`. **Never run them on a real site**: they change content, and at the end they delete the plugin.

```
SITE_URL=http://localhost:8080 SITE_PATH=/path/to/wordpress WP=wp node tests/test.mjs
```

## Contributing

Issues and pull requests are welcome, in English. For a new feature, open an issue first: every plugin does one job, and stays small on purpose.

Some files are the same in every OpenPlugWP plugin and are not changed here: `includes/suite.php`, `includes/actions.php`, `includes/settings.php`, `includes/settings.css`, `includes/settings.js`, `includes/leave.php`, `includes/progress.js` and `tests/lib.mjs`.

What changed in each version is in the changelog of [readme.txt](readme.txt).

## License

[GPL-2.0-or-later](LICENSE)
