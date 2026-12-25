# Agent instructions

This is a Leporello Site. The Schema lives in code, Content lives in `content/` as one `page.json` per Page, and every edit to Content is a Change set.

**Read `vendor/leporello/cms/starter/AGENTS.md` first.** It is the full guide: where things are, the rules for templates and CSS, how to add a Section type, and how to move an older website here. It is written for the starter Site, whose Section types and Templates are examples to copy from, and `composer update` keeps it current.

The loop, from this folder:

1. Change the Schema, a template or a stylesheet in `site/`.
2. Run `vendor/bin/leporello check` and fix what it lists.
3. Run `vendor/bin/leporello build`.

`vendor/bin/leporello serve` shows the Site and prints a link that opens the panel as an admin.

Before the first Deploy, put the Site's domain into `site/config.php` and run `vendor/bin/leporello adopt --all`: it records every Page and media file as it is, and the Site's history starts there.
