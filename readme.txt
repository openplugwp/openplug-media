=== OPMedia ===
Contributors: openplugwp
Tags: media library folders, replace media, unused images, svg, media
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Folders for the media library, files replaced without changing their address, unused files, and safe SVGs.

== Description ==

Drag files into folders. Put a new photo or a new PDF in the place of the old one, and every page shows it. Find what takes up room for nothing, and set it aside before deleting it.

= What it does =

* Folders beside the library, one inside the other, and in the window that chooses a picture.
* Brings the folders made with other plugins.
* Replaces a file at the same address. The addresses of the smaller sizes keep opening too.
* Browsers and page caches get the new file at once, and the old one can come back for 30 days.
* Finds the files nobody uses, in pages, fields, page builders, settings, widgets, the theme and the tables of other plugins.
* Sets them aside before deleting them: they come back with a click if something is missing.
* Shows, for each file, the pages that use it.
* SVG files, off until you turn it on: only for the roles you choose, and each one is rewritten with only its drawing.

= What it leaves out =

* It does not move files on the server: folders are only in the library.
* A file can't be replaced with one of another kind, except pictures: its address would change.
* Files kept on another server by a plugin can't be replaced or set aside.
* A file used only outside the site, in an email or on another site, looks unused.

= For developers =

* `openplug_media_changed` fires when a file was replaced, set aside or put back.
* `openplug_media_unused` filters whether a file that was not found anywhere is really not used.

== Frequently Asked Questions ==

= Do folders change the addresses of my files? =

No. They are only in the library. You can move a file as often as you like.

= I replaced a picture and still see the old one. Why? =

A cache outside the site, such as a CDN, may keep it for a while. Empty it from its own page.

= Can I trust the list of unused files? =

It reads everything it can, and when it is not sure it says so. A link in an email or on another site can't be seen from here. This is why files are set aside first.

= Why are SVG files off? =

An SVG can hold scripts. Ours are taken out, but turn it on only if you need it, and only for people you trust.

== Changelog ==

= 1.1.0 =
* From openplugwp.com: new versions show in Dashboard, Updates, and install with a click. Each one is signed, and one that is not ours is refused.

= 1.0.1 =
* Ready for the WordPress.org directory: the actions for AI tools are offered only where WordPress knows them.

= 1.0.0 =
* First public version.
