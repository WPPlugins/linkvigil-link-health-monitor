=== LinkVigil Link Health Monitor ===
Contributors: brightstep
Tags: broken links, link checker, dead links, 404, seo
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds broken links and missing images in your posts and pages when you press Scan now. Fix them in one click. No account, no cloud.

== Description ==

Broken links annoy visitors and hurt your search ranking. This plugin finds them and lets you fix them from one screen.

Open **Tools > Broken Links** and press **Scan now**. Nothing is checked before you press it. You see one clear answer, like "3 broken links on 2 pages", and a short list:

* the link, its text, and the post it is in
* the problem in plain words: "Page not found", "Server error" or "Site does not exist"
* buttons to fix it: **Edit post**, **Unlink**, **Replace URL**, **Ignore** and **Recheck**

**Few false alarms.** A link is called broken only when the answer is clear and it fails twice. During the weekly re-check (if you turn it on) the two failures must be at least one hour apart. Sites that block automatic checks (codes 401, 403, 429) or are slow are shown as "Could not check", never as broken.

**Safe fixes.** Unlink and Replace URL change only that exact link in that exact post. The post is saved as a new revision, and every fix has an **Undo** button. Links inside blocks that keep the address in their settings (for example a Cover block or a Button) are left for you to fix in the editor, so your blocks stay valid.

**Light on your server.** The plugin works in small steps: while the page is open, and through WP-Cron for a scan you started or the weekly re-check (about 20 seconds per run). It waits one second between requests to the same site. Links are kept in one small table of their own.

**Weekly re-check: off until you turn it on.** Under "More options" you can tick **Re-check links every week**. Only then does the plugin schedule a weekly background check (WP-Cron) and check links you add to posts. Untick it and the schedule is removed. When the weekly re-check finds new broken links, you get one e-mail (you can turn the e-mail off or change the address there too). With the re-check off, no e-mail is sent.

What it checks:

* links (`<a href>`) and images (`<img src>`) in published posts and pages
* links to your own site and to other sites
* other public post types: choose them under "More options"

There is no account, no paid upgrade inside the plugin, no tracking and no ads. It is made by Brightstep Tech Inc.

= Privacy =

* The plugin sends requests only to the web addresses (URLs) found in your own posts and pages.
* It sends them only after you press **Scan now** (or **Recheck** on one link). Activating the plugin requests nothing and schedules nothing.
* It sends them weekly only if you turn on **Re-check links every week** under "More options". This is off by default.
* It sends no data to the plugin author or to any other service. No tracking, no usage statistics, no update checks of its own, no cookies, no remote fonts or scripts. The list of links stays in your own database.

How a link is checked: your server requests the URL the same way a visitor's browser would, a HEAD request and, when needed, a GET request (first 64 KB only). The site you link to sees your server's IP address, as with any visit. The only other lookup: when a linked site seems not to exist, the plugin makes a DNS lookup of wordpress.org (at most once a day, no data sent) to confirm that DNS works on your server before it says "Site does not exist".

== Installation ==

1. Install the plugin from **Plugins > Add New** (search for "LinkVigil Link Health Monitor") or upload the zip file.
2. Activate it. Nothing is checked yet.
3. Go to **Tools > Broken Links** and press **Scan now**.
4. Optional: to check your links every week, open "More options", tick **Re-check links every week** and press **Save options**.

== Frequently Asked Questions ==

= Why is a link shown as "Could not check"? =

Some sites block automatic visits (codes 401, 403, 429, or a bot check), are very slow, or have certificate problems. We cannot be sure such a link is broken, so we do not count it. Open the link yourself; if it works, press Ignore.

= Will the scan slow down my site? =

No. The scan runs in short steps, waits one second between requests to the same site, and reads your posts in small batches.

= What does Unlink do? =

It removes the link but keeps the text, in that one post only. The post is saved as a new revision, and you can press Undo.

= Can I undo a fix? =

Yes. After Unlink or Replace URL, press Undo in the message at the top. Undo works for one day, as long as nobody changed the post in the meantime. You can also use the post's revisions.

= Does it check my links by itself? =

Not unless you ask it to. Links are checked when you press Scan now or Recheck. The weekly re-check is off by default; turn it on under "More options" ("Re-check links every week"). Turn it off again and the weekly schedule is removed. Deactivating the plugin removes the schedule and turns the option off; deleting the plugin removes everything it stored.

= My site has WP-Cron turned off. Does the weekly re-check still run? =

If you turned it on: yes. When the background work is late, it continues quietly the next time an administrator opens the WordPress admin.

= Which content is checked? =

Published posts and pages. You can add other public post types under "More options". Links in menus, widgets and comments are not checked in this version.

= Does it send my data anywhere? =

No. All checks run on your own server and contact only the sites your posts link to (plus, only when a linked site does not seem to exist, one DNS lookup of wordpress.org at most once a day). See "Privacy" above.

= Who can see the page? =

Administrators (the `manage_options` capability). Changing a post also needs permission to edit that post.

== Screenshots ==

1. The Broken Links page: one clear result, the list of broken links and the fix buttons.
2. Unlink with Undo, and Replace URL in place.
3. Links we could not check (never counted as broken) and "More options", where the weekly re-check stays off until you turn it on.

== Changelog ==

= 1.0.0 =
* First release: scan posts and pages on demand (Scan now), plain-words status, Unlink, Replace URL, Undo, Ignore, Recheck, optional weekly re-check (off by default) and e-mail.

== Upgrade Notice ==

= 1.0.0 =
First release.
