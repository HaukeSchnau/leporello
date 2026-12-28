# Leporello v1 spec

Leporello is a flat-file PHP CMS for small-business websites. It replaces Kirby on Hauke's client Sites and is built in public under FSL-1.1-ALv2. This spec covers plan phases 0 to 7. Every decision traces to a closed ticket on the wayfinder map "Leporello: wayfinder map to a v1 spec", to `decisions.md`, or to a research doc, prototype or spike under `notes/`. Terms follow `GLOSSARY.md`.

## Problem Statement

Hauke builds and runs websites for small businesses on Kirby. Kirby works, but it does not do the things his clients and his agents now need:

- **Drift.** Blueprints, templates and Content drift apart. A school's site needed a 193-line checker to catch it.
- **Editing.** Clients find a form-only panel abstract. They want to change a page where they see it, compose pages from the Site's own Sections, and not break the design.
- **AI.** Clients already use Claude or ChatGPT. Today their Assistant cannot touch the Site, and Hauke does not want to pay for or own an LLM contract.
- **Time.** Christmas opening hours, events that expire and English pages that fall behind German ones all need a person to remember them.
- **Hosting.** Clients rent cheap German PHP webspace: no Node, no database, often no SSH or cron, and 128 MB per script. A CMS that needs more does not reach them.
- **Being the vendor.** Every client Site depends on Hauke for security fixes and updates for years. That only works if updates, deploys and backups are one command each and cannot corrupt Content.

## Solution

Leporello is static-first PHP with the Schema in code. Five core parts carry everything:

1. **Schema in code.** Each Site declares its Templates, Section types, Variants, Tones, Embeds and Fields with fluent PHP builders. A JSON dump of the Schema feeds the panel, validation, the MCP server and typed template classes. `leporello check` gives agents a fast feedback loop.
2. **Change sets.** Every edit, from a person, an Assistant, a schedule or a migration, is a Change set of Field changes with `before` and `after` values. Drafts, scheduling, self-reverting changes, Proposals, review, undo, conflict detection and stale Translations all run through it.
3. **A field-aware renderer.** Plain PHP templates with self-escaping values and tag helpers. Rich text is stored as ProseMirror JSON and rendered from its schema, never from stored HTML.
4. **Static output.** An HTML cache in front of PHP serves visitors without running PHP. `.htaccess` wakes PHP when a scheduled change is due. Export writes the whole Site for static hosts.
5. **The Fleet** comes after v1. Until then, Calder CI and the CLI handle releases, deploys and backups.

Clients edit in one panel with three Surfaces: Formular, Auf der Seite and Abschnitte. Their own Assistant connects through the Site's MCP server and creates Proposals that a person reviews in the same panel. Visitors get fast static pages in German and English with search and contact forms.

### Phase map

Each phase ends in a proof. Phases 3 and 4 change how editing feels, so each waits for Hauke's review before later work builds on it.

| Phase | Builds these modules | Proof | Depends on |
|---|---|---|---|
| 0 Ground truth | Repository and licence, Composer skeleton, Calder CI, AGENTS.md | CI is green on an empty package. | |
| 1 Content core | Schema, Content and page.json, Change log and Publish, Translations (data side), CLI (`check`, `schema:diff`, `build` for the dump and classes, `publish`, `adopt`) | Write then read gives byte-identical files. Apply then revert restores identical files. A conflicting edit is rejected. Crash and concurrency tests converge. | 0 |
| 2 Renderer | Templates and rendering, HTML cache and wake-up, language routing, media storage and the image pipeline (server side), site design build, starter site, Export, doctor check | The starter renders at 1440 and 390 px. A cached page is served without `index.php` (access log). The Export works on a plain static host. The wake-up switches on the deadline second. | 1 |
| 3 Panel v1 | Users and login, panel JSON API, panel shell with Formular and Abschnitte, uploads with browser downscale, editing Change set and undo, preview links, Publish and Rückgängig, media library | A non-technical person edits and publishes a page on a real shared host while Hauke watches. Waits for Hauke's review. | 1, 2 |
| 4 Auf der Seite | On-page editing, inserting and moving Sections from the Kit, switching Variants and Tones, the anchored card on phones | The same person repeats the edit on a phone. Waits for Hauke's review. | 3 |
| 5 Ship | Release tags with the prebuilt panel, pointer-file deploy, preflight and migrate endpoints, content migrations, snapshot endpoint, restic backups, `pull`, `rollback` | One command updates the core on two hosts, and client edits on both survive. | 2 (runs alongside 3 and 4) |
| 6 v1 features | Translation editing and stale marking in the panel, forms, news and events with Dated Content, scheduling UI, search with PDFs | Each feature is driven in the browser on the starter Site. Christmas hours switch on and revert on their dates under a simulated clock. | 2, 3 |
| 7 Assistants | MCP server, Assistant tokens, OAuth with CIMD, Proposal review flow | A Claude custom connector and a ChatGPT connector each create an event through OAuth. Each shows up as a Proposal, and the client accepts it. | 1, 3 |
| After v1 | First client live, then the Fleet and the rest of Out of Scope | The client edits the live Site without asking Hauke. | |

## User Stories

### Clients editing their Site

1. As a client, I want to log in with my password, so that I can edit my Site from any browser.
2. As a client, I want to add a passkey, so that I can log in without typing a password.
3. As a client, I want to reset a forgotten password by mail, so that I am never locked out.
4. As a client, I want to edit a page in a form generated from the Site's Schema, so that I only see the Fields that page has.
5. As a client, I want to click a text on the page itself and edit it there, so that I change what I see.
6. As a client, I want an outline of the page's Sections beside it, so that I can jump to any part of a long page.
7. As a client, I want selecting something on the page to select it in the fields card and the outline, and the other way round, so that the three Surfaces feel like one tool.
8. As a client, I want to add a Section from the Kit, so that I can build a new part of a page without breaking the design.
9. As a client, I want to move, remove and duplicate Sections, so that I can rearrange a page.
10. As a client, I want to switch a Section's Variant and Tone from a fixed list with swatches, so that I can vary the look while staying on brand.
11. As a client, I want to write rich text with only the headings, lists and marks the Field allows, so that pages stay consistent.
12. As a client, I want to place an image, notice, button or download inside rich text, so that long articles read like a document.
13. As a client, I want to see "n Änderungen" before I publish, so that I know what will go live.
14. As a client, I want one undo history across all Surfaces, so that undo always reverts my last action.
15. As a client, I want my unpublished edits saved on the server, so that I can close the tab or switch from phone to laptop without losing them.
16. As a client, I want to publish my edits in one step, so that the live Site changes when I decide.
17. As a client, I want to undo a published change with "Rückgängig", so that a mistake is quickly fixed.
18. As a client, I want "Rückgängig" to show a conflict instead of overwriting a colleague's later edit, so that nobody's work is lost.
19. As a client, I want to resolve a conflict per Field by keeping theirs or keeping mine, so that I decide what wins.
20. As a client, I want to schedule a change with a start time and an optional end time, so that Christmas hours switch on and back by themselves.
21. As a client, I want to be told when a scheduled change could not go live because someone changed the same Field, so that I can fix it before the date.
22. As a client, I want to share a preview link of my unpublished changes, so that my boss can see them before they go live.
23. As a client, I want to revoke a preview link, so that I control who sees unfinished work.
24. As a client, I want to edit the page on my phone with the fields card opening under the Section I tapped, so that editing works on a small screen.
25. As a client, I want to upload a photo straight from my phone, so that I do not have to resize it first.
26. As a client, I want uploads to be stripped of location data, so that I do not leak where I live.
27. As a client, I want a media library with every file and where it is used, so that I can reuse images and clean up.
28. As a client, I want alt text, captions, titles and credits on each file, translatable like any Field, so that images are accessible in both languages.
29. As a client, I want the panel to stop me deleting a file that a page still uses, and list those pages, so that no page shows a broken image.
30. As a client, I want deleting a page to offer to delete the files only it used, so that the library stays tidy.
31. As a client, I want to replace an image and still be able to bring the old one back, so that replacing is safe.
32. As a client, I want to see which English texts are stale or missing, so that I know what to translate.
33. As a client, I want an English slug for each page, so that English URLs read naturally.
34. As a client, I want an old URL to redirect after I change a slug, so that links and search results keep working.
35. As a client, I want to read form submissions in the panel for 30 days, so that a lost mail is not a lost customer.
36. As a client, I want to change how long submissions are kept, so that I can match my privacy statement.
37. As a client, I want to create events and news that leave "upcoming" lists by themselves, so that the Site never shows past events as upcoming.
38. As a client, I want my Assistant's Proposals in the same review flow as my own edits, with before and after, so that I accept or reject them with confidence.
39. As a client, I want accepting a Proposal to apply exactly what I reviewed, so that the Assistant cannot change it behind my back.
40. As a client, I want to reject a Proposal with a reason, so that my Assistant learns what I want.
41. As a client, I want to see the doctor check's warnings in the panel, such as the largest image my host can process, so that I understand my host's limits.

### Assistants proposing changes

42. As a client, I want to connect Claude or ChatGPT to my Site with a normal login and consent screen, so that I use the assistant I already pay for.
43. As a client, I want my Assistant to propose and never publish unless I allow it per token, so that nothing goes live without me.
44. As a client, I want to revoke an Assistant token, so that I can cut off an assistant at once.
45. As an Assistant, I want to read the Site's pages, Templates, Section types and my open Proposals in one call, so that I know where to start.
46. As an Assistant, I want each Field's path, label, rules, value and translation state, so that I propose valid changes.
47. As an Assistant, I want to search the Site's Content in all languages, so that I find what the person means.
48. As an Assistant, I want to write rich text as Markdown, so that I do not have to produce ProseMirror JSON.
49. As an Assistant, I want every validation problem in one list with its path, so that I fix them all in one retry.
50. As an Assistant, I want to create a page, add, move or remove Sections, and set Fields in one Proposal, so that one request is one reviewable unit.
51. As an Assistant, I want to schedule a Proposal with a start and end time, so that "Weihnachtsöffnungszeiten" work through me too.
52. As an Assistant, I want a review link and a ready German sentence in the result, so that I can hand the person the next step.
53. As an Assistant, I want to ask whether my Proposal is live, conflicted or rejected and why, so that I can answer "ist das durch?".
54. As an Assistant with a publish-enabled token, I want to publish my own Proposal, so that trusted routine edits go live without a click.
55. As an Assistant, I want the same six tools on every Leporello Site, so that what works on one Site works on the next.

### Agencies and agents building Sites

56. As Hauke, I want a starter Site with ten Section types, templates, fonts and an AGENTS.md, and one command that starts an empty Site, so that every Site begins from something that works.
57. As a coding agent, I want to declare the Schema with fluent PHP builders, so that my editor and PHPStan catch mistakes.
58. As a coding agent, I want `leporello check` to build the dump, check the Schema's rules, run PHPStan, validate all Content and render every page, with output I can read, so that I know my change is sound in one run.
59. As a coding agent, I want `leporello schema:diff` to show orphaned Fields, missing required values and Translations that would go stale, so that I see what a Schema change does to Content before I ship it.
60. As a coding agent, I want typed template classes generated from the Schema, so that a typo in a template fails PHPStan.
61. As a coding agent, I want the build to fail on a Variant with no styles, a selector outside its Section, a hard-coded colour or a Tone below WCAG AA, with a suggested fix, so that I cannot ship a broken design.
62. As a coding agent, I want a Kit preview page with every Section type in every Variant and Tone, so that I can screenshot the design at 390 and 1440 px.
63. As a coding agent, I want to declare a custom Field type as a value shape with validation and a render helper, so that a Site can hold data the core set lacks.
64. As a coding agent, I want to ship a prebuilt editor module for a custom type, so that the panel edits it well without a rebuild.
65. As a coding agent, I want to edit `page.json` by hand and record the drift with `leporello adopt`, so that history has no holes.
66. As Hauke, I want to write a content migration with up, down and path rewriters, so that format changes are reversible.
67. As Hauke, I want the core as the Composer package `leporello/cms` with the prebuilt panel inside each release, so that a Site never needs Node on the host.

### Visitors

68. As a visitor, I want pages served as static files, so that the Site is fast on cheap hosting.
69. As a visitor, I want German at the root and English under `/en/`, so that I find my language, and a switch on each translated page, so that I choose it myself.
70. As an English visitor, I want an untranslated page to send me to the German one, and the English menu to list only translated pages, so that I never hit an empty page.
71. As a visitor, I want responsive images in WebP, with a JPEG for a browser that can't read it, so that pages load fast on my phone.
72. As a visitor, I want search that handles German word forms, umlauts and ß, so that "Strasse" finds "Straße".
73. As a visitor, I want each search hit to show the text around the match, highlighted, so that I pick the right result.
74. As a visitor, I want PDFs found by their full text, so that I find the menu or the registration form.
75. As a visitor, I want "no results" when nothing matches, rather than unrelated pages, so that I trust the search.
76. As a visitor, I want to send a contact form without a captcha, so that contacting the business is easy.
77. As a visitor, I want scheduled changes visible from the deadline second, so that I never see last week's hours.
78. As a search engine, I want hreflang links and a sitemap of every live URL, so that both languages get indexed.

### Operating the Site

79. As Hauke, I want a deploy to upload code only and never touch Content, media or the Change log, so that client edits survive every update.
80. As Hauke, I want a deploy to switch releases atomically, so that no visitor gets a mix of two versions.
81. As Hauke, I want a preflight that dry-runs pending migrations before the switch, so that a broken migration stops the deploy.
82. As Hauke, I want to roll back to the previous release with one command, including down-migrations, so that a bad release is cheap.
83. As Hauke, I want nightly backups of Content into a restic repository, so that I can restore any Site.
84. As Hauke, I want `leporello pull` to fetch a Site's Content and media, so that I develop against real Content.
85. As Hauke, I want the doctor check to test the host's capabilities at install and in the panel, so that a missing capability degrades the Site instead of breaking it.
86. As Hauke, I want Publish to survive a crash at any point and finish forward, so that cheap hosting cannot corrupt Content.
87. As Hauke, I want concurrent editors and Assistants never to lose an update, so that two people can work at once.
88. As Hauke, I want a GDPR erasure request handled with a recorded `redact`, so that history can drop personal data.
89. As Hauke, I want security releases with a clear support window, so that clients and outside users know what to expect.
90. As an outside developer, I want the source public under FSL-1.1-ALv2, so that I can read and run it, and each release becomes Apache 2.0 after two years.

## Implementation Decisions

### Repository, licence and distribution

- **Repository:** public at `schnau/leporello` on the forge, mirrored to GitHub under HaukeSchnau. CI is Calder on the forge.
- **Package:** `leporello/cms`, installed from the GitHub mirror; it is not on Packagist yet. The vendor name stays if the repo later moves to an org.
- **How a Site starts:** `composer create-project` fetches the package, and `leporello new <folder>` writes the Site (see Starter Site). The README's "Starting a Site" is that path.
- **Licence:** FSL-1.1-ALv2, chosen for the Apache 2.0 patent grant when a release converts.
- **What stays out of the repo:** private infrastructure details such as hostnames, the Tailnet and secrets. Naming the forge is fine.
- **Hosting target:** plain German PHP webspace, such as all-inkl, Strato and IONOS, and Hauke's own hosting. No Node, no database, and no SSH or cron required on the host. A Site that runs on webspace runs anywhere.
- **PHP floor:** 8.3. The generated stemmers use typed class constants, and five of six surveyed hosts offer 8.3 or later.
- **Name:** Leporello is free to rename until the first public Packagist release.

### Layouts on disk

These layouts are decisions. Everything else in this spec avoids file paths.

**A client Site's repository** (starter Site, from fu-bfcbad29):

```
site/schema.php                 the Schema
site/theme.css                  type, spacing, shape; no colours
site/layout.php
site/templates/                 one per Template, and <template>.<ics|xml|json|txt>.php for a Feed
site/sections/<type>.php        Section template
site/sections/<type>.css        its styles, scoped to the Section
site/sections/<type>.sample.json  sample Content for the Kit preview
site/embeds/
site/parts/<name>.php           functions that templates share
site/parts/<name>.css           their styles, scoped to the part
site/scripts/<name>.js          the Site's own JavaScript
assets/                         the design's pictures, icons and fonts; no Google Fonts request
content/                        Pages and the Change log
storage/                        accounts, sessions, tokens, throttle counters, submissions, secrets, state; never committed, denied over HTTP, mode 0700
media/                          the media library
build/                          generated, not committed
public/                         the Export, for static hosts only; never deployed to the webspace
AGENTS.md
```

**Content** (from fu-0b8bc7b8, fu-cded4993 and the release design):

```
content/
	home/page.json                  Pages sit where the URL tree puts them
	termine/brotbackkurs/page.json
	.changes/
		lock                        flock target, never deleted
		lock.d/                     the mkdir lock's folder, only on hosts where flock does not exclude
		format.json                 the Site's content format
		pending/                    Change sets that are not live
			cs_<ULID>.json          editing, proposed, approved, conflicted or rejected
			rv_<ULID>.json          scheduled revert of cs_<same ULID>
			mg_<ULID>.json          migration plan before its commit (prefix list in Further Notes)
		set-aside/                  pending Change sets an older format has no place for, during a rollback
		log/                        the Change log, append-only
			0000/00000001.json      seq 1 to 999
			0001/00001000.json      1,000 per bucket, named by seq alone
		tmp/                        temp files for atomic writes; never Content
media/
	md_<ULID>/                      one folder per file
		master or original PDF, derived srcset files, media.json, <hash>.txt for each PDF version
```

**The webspace** (from fu-06e341c6):

```
<docroot>/
	index.php        stable shim, uploaded once
	.htaccess        written by Leporello; default-deny, cache rule, wake-up
	pointers/        empty files; the highest name is the live release
	releases/<id>/   vendor/, site/, panel bundle, hashed CSS; 3 are kept, healthy ones first
	content/         never written by a deploy
	storage/         never written by a deploy, denied over HTTP
	media/           never written by a deploy
	cache/           the live HTML cache: one index.html per path, served by the cache rule
```

Many cheap tiers cannot point the docroot into a subfolder, so `content/` sits next to the docroot and `.htaccess` denies it.

### Schema

- **Written with fluent builders** (direction A of the schema prototype). The JSON dump is the contract between the Schema, the panel and MCP, so how a Site writes its Schema can change later without touching either.
- **The build writes typed PHP template classes** from the dump. In the prototype, PHPStan caught 3 of 3 planted template mistakes with A, 2 with attributes and 0 with arrays.
- **A page body is a stack of Sections** from the Kit. "Block" is not a concept. A text Section's rich text flows like a document and holds Embeds. A school's site needs 226 Sections instead of 1,127 blocks.
- **New Section types come on request.** Agents write them as PRs that Hauke reviews. There is no generic page builder.
- **Embeds** are rich-text nodes declared in the Schema: images, notices, buttons and downloads. They have Fields but no Variant or Tone.
- **Core Field types:** text (with `maxLength`, `multiline`), richtext (allowed `nodes`, `marks`, `headingLevels`, `maxLength`), image, file (`types`), link, pages (`of`, `max`), date (`withTime`), time, number (`decimals`, `unit`), select (`multiple`), colour (`options`, `free`), toggle, tel, email, list (items with their own Fields) and sections (with `allow`). These are the types the prototype dump uses, and file and colour.
- **A date's time** is what the Schema says: never, in every value with `->withTime()`, or as the editor decides with `->withTime(optional: true)`, `"withTime": "optional"` in the dump. Most events of a school last all day, and a time that a second switch then ignores is a time nobody means. The value says itself what it is, `2027-05-08` or `2027-05-08T19:30`, so no other Field can contradict it.
  - **In the panel** it is a date box with the checkbox "Mit Uhrzeit" below, which brings a box for the time. Without a time in that box the date has none. A browser's own box for both can't leave the time out.
  - **In a template** `hasTime()` tells the two apart, `Calendar` writes a day without a time as a whole day, and `dayHasPassed()` keeps either in a list through its day.
  - **In order,** a day without a time counts as its midnight. So it comes before the times of that day where the oldest is first, and after them with `newestFirst()`.
  - `->default('today')` gives the day alone. `schema:diff` has nothing to say when a time becomes optional. When it is needed again, `check` names each date without one.
- **The end of a date:** `Date::make('ende', 'Ende')->after('start')` names the date above it that it ends, `"after": "start"` in the dump. It never lies before it: `check`, Publish and an Assistant's Proposal refuse one that does ("lies before start"), also when only the start moved. A day without a time lasts all day, so an event at 14:00 may end on "the same day". Two dates that don't know each other let an editor's typing slip put an end 227 years before its start.
  - **In the panel** the end asks only for what the start leaves open: a time while both are on one day, or "Am selben Tag" where there are no times. "An einem anderen Tag" and "Dauert mehrere Tage" open a date box that starts from the event's own day. Moving the start moves the end by as many days, in the same undo step.
  - **A year** counts once it has four digits, in every date Field: a browser gives 0002, 0020 and 0202 on the way to 2027. One left with two digits is of this century.
- **A long form in parts:** `->group('Kopfbereich')` on Fields one after the other puts them under that heading, `group` in the dump. `->setting()`, `setting: true`, sends a Field of a Template to "Einstellungen" in the panel. Both are on the Field rather than around it, so a Schema's structure, its Content and `schema:diff` know nothing of them. A group that other Fields interrupt and a setting outside a Template are Schema problems.
- **A file Field** holds any file of the library: `File::make('audio', 'Audio')->types('audio', 'video')`, of `audio`, `video`, `pdf` and `image`, all four when it names none. One Field for all of them, rather than one per kind, because a PDF had only a link Field before. An image Field takes images alone; `check` and Publish refuse a file of another kind in either. In a template its value is `null` or a file with `url()`, `mime()`, `type()`, `title()`, `caption()`, `credit()`, `size()` and `replaced()`. The player, `<audio controls>` or `<video controls>` with a poster image, is the template's own markup.
- **A colour Field** holds a colour a client picks: `Colour::make('farbe', 'Farbe')` takes any, `->options(blau: 'Blau')` only named colours of the Site, and `->options(…)->free()` both. A free colour is stored as `#rrggbb`, a named one by its name, so a new blue in the Schema is the new blue on every Page. In a template it prints as `#rrggbb` either way, and `readable()` is the one of black and white with the better contrast on it by WCAG, at least 4.58:1 on any colour. `build` can't check what a client picks, so a template that puts text on it uses `readable()`. The panel shows a swatch that opens the browser's picker and a text field that takes a pasted `#3A7BD5`, `3a7bd5` or `#abc`.
- **A Pages Field** names several Pages in the order chosen. `Pages::make('ziele', 'Ziele')->of('seite', 'angebot')->max(5)` takes up to five. Omit `of()` for any Template or `max()` for any number. The dump carries the Template names in `of` and the positive limit in `max`. The Schema checks both.
  - **One value for all languages.** Store a nonempty list of distinct Page IDs or `null` for none. A default takes the same list. A required Field needs at least one ID. `whenFilled()` tests the stored value. A Change set, Proposal, conflict, hand edit or redaction treats the list as one value, order included. MCP describes the choices and takes IDs.
  - **In the panel** search public Pages by title or path, choose several in one search and remove them by title. Drag a handle or focus it and use the arrow keys to change their order. Publish checks the Template of a newly chosen Page against `of()`. Like links, references survive deletion and a change of Status or Template. The panel marks unavailable choices and lets the editor remove them. They never hold up a save.
  - **In a template** the Field gives a list of the generated Page classes that `of()` names, or of `PageView` without it. It skips missing Pages, drafts and Templates outside `of()`. An unlisted Page is public. A Page without a Translation falls back to its source language as a link does.
  - **In reverse** `$pages->naming(\Site\NeuigkeitPage::class, $page, 'ziele')` gives the same typed, ordered list as `of()`, limited to Pages whose top-level Pages Field names that Page and is visible. The cache tracks the whole source Template even for an empty result. In the other direction it tracks each referenced Page as for a link.
- **A select with several options:** `->multiple()`. The value is a list, `null` for none. The panel and an Assistant's Proposal write it in the order of the options; `check` accepts any order, because options may move in the Schema while Content stays. In a template it is a list of the select's enum, empty for none.
- **A Field that shows only when it is needed:** `Text::make('ortsname', 'Name')->required()->when('ort', 'anderer')` shows while `ort`, a select or a toggle above it among the same Fields, holds one of the values given; one with several options, while it holds any of them. Fields can follow each other in a chain. A stack of Sections always shows.
  - **`->whenFilled('video')`** shows a Field while a link, pages, an image or a file above it is filled: the format of a video means nothing without the video. It takes no text, since a text can be filled in one language alone and a Field would come and go while someone types, and there is no opposite, which no Site has needed.
  - **While it is hidden** it keeps its value, and nobody asks for it, checks it or sees it: it isn't required, a template and a visitor get it empty in every language, there is nothing to translate, its Translations are never stale, and the bar's "fehlt noch" leaves it out. Values are at rest, not invalid: a text that broke a rule in a Field that is gone from the card would block a Publish at a place nobody can reach. Its files still count as used.
  - **When it shows again,** Publish checks it with the Field that made it show, also when only that one changed. The panel holds the choice back until what it asks for is filled in, and an Assistant's Proposal needs both in one call. A Proposal that fills a hidden Field is refused, since a person would accept what no visitor sees. That doesn't reach into the items of a list, where the value rests as if a client had typed it.
  - **Where the rule lives:** `Schema\When` decides it from the dump's `when: {field, is}` or `{field, filled: true}`, for the Schema's checks, Translations, rendering, the search, `schema:diff` and MCP alike, and the panel's `Dump.hidden` mirrors it.
  - **The search** leaves it out too, on the Site and in `search_content`.
  - A form for visitors has neither `when()` nor `multiple()`, because it works without a script.
- **No table Field, on purpose.** A table is a list whose items have a Field for each column, printed by the template as a `<table>`. Then every column has a label, a type and its own Translation, and a phone can show the rows below each other. A free table would hold layout in Content.
- **Presets:** a configured Field under a name, reused across the Kit, written as a plain closure.
- **Custom Field types:** a named value shape given as JSON Schema in the dump, plus PHP validation and a render helper. The panel edits it with a form generated from the value shape. A Site may add a prebuilt editor module that the panel loads at runtime without a rebuild. The starter Site ships one real custom type to prove the contract.
- **Custom Field types in the panel as built:** the generated form covers the dump's shape subset: a string is a text input, a select with `enum`, or a date input when its `pattern` is a `YYYY-MM-DD` day; `number` and `integer` take a decimal comma within `minimum`/`maximum`; a boolean is a switch; an object is a group with `required` and `additionalProperties`; an array is a list with add and remove within `minItems`/`maxItems`; `title` labels a node and `description` is its hint. An object without `properties` makes the Field read-only with a message to ship an editor. A Site's validation message that starts with a path into the value (`von: …`, `tage[0].tag: …`) shows at that part, any other at the whole Field. A Site ships an editor as `site/editors/<type>.js` for a declared type. `GET /panel/api/editors` answers `{editors: {<type>: "/panel/editors/<type>.<sha256-16>.js"}}`, and that URL serves the module only to a fully logged-in session, only while the hash matches, and only from directly inside `site/editors/` (`text/javascript`, `nosniff`, private and immutable). The module's default export is a class extending `HTMLElement`, defined as `leporello-editor-<type>`. The panel sets the frozen `config` `{type, name, label, help, required, shape}` and then `value` (a JSON copy or `null`, set again on undo) before connecting it; the element fires `new CustomEvent("change", {detail: newValue})` on itself, and the detail goes through JSON with `undefined`, `""`, `[]` and `{}` becoming `null`; focus leaving it ends an undo step. Problems show below the element, prefixed with the part's labels. Under the panel's CSP a module styles itself with a constructed `CSSStyleSheet` in `adoptedStyleSheets`. A module that fails to load falls back to the generated form with a notice.
- **Translations:** every text Field is translatable by default. A Field opts out.
- **A list that each language has of its own:** `Items::make('logos', 'Logos')->perLanguage()`, for a list with other items or another order per language, such as the logos of clients. Any other list has the same items in every language, and only the texts inside them are translated.
  - **The whole list is one Translation,** `{value, source}` at the list's path, and nothing inside it has one. In the dump the list is `translatable: true`, and its Fields aren't. Content keeps its format, because a Translation could always hold any value.
  - **Why not a switch "nur auf Deutsch / nur auf Englisch" on each item:** it can't say another order, which is what the first bilingual Site lost with such a workaround. An item would need a key beside `id` and `fields`, so a content format step, and rendering, search, media uses and MCP would each have to filter. For a client, one list to arrange is easier than two languages mixed in one.
  - **What it costs:** a new German item doesn't appear in English by itself. The English list is then stale, stays online as it is, and the panel shows which items only German has.
  - **Without a list of its own** a language shows the German one, as with any missing Translation. So a language can't have an empty list while German has items.
  - **An item copied from German keeps its ID,** so an ID that is in both lists means the same entry. An ID is unique within its list, not across languages.
  - **Every other rule is that of one value:** a Change set holds the list whole, two people's edits of it conflict, a revert restores it byte for byte, `check` and Publish name a bad item at `logos/it_…/titel` with its language, and a file it shows counts as used and needs its alt text.
  - **When a Site adds the switch,** Translations inside items are orphaned: `schema:diff` lists them and `check` fails on them. Visitors still see them, on the German list, until the language gets its own. The panel's copy takes them along, and the Change set that sets the list removes them; an Assistant's Proposal does the same. Beside an own list they count for nothing.
  - **When a Site removes the switch,** the whole list is what is orphaned, and it counts for nothing at once. Otherwise the texts a client then translates item by item would never show.
- **Stable IDs:** every Section, Embed and list item gets an ID at creation. Translations and Change-set paths address items by ID, never by position.
- **Tones live in the Schema** with six colour roles: `bg`, `fg`, `muted`, `accent`, `onAccent` and `line`. Each Section type lists the Tones it accepts.
- **A Section can take the Page's Tone:** a Section type without `tones()` shows no picker "Hintergrund", and its Sections store `tone: null`. One that a Section has from before the type gave up its Tones stays and counts for nothing, since no editor could take it away. The Page's Tone is the option chosen in the select Field that its Template names with `->toneField('grund')`, whose options are Tones; else the Template's own, `->tone('dunkel')`; else the Site's first. `$page->tone()` gives its name, for a `data-tone` in the layout. The Kit shows such a type in every Tone of the Site. Such a Section paints no background where the Page has its Tone already (Site design).
- **Named colours:** `Site::make()->colours(blau: '#1e3a4c', himmel: 'linear-gradient(135deg, var(--blau), #3b566a)')` declares colours beside the Tones, for a design with more than six roles hold. Each is `#rrggbb`, or a CSS gradient of such colours and of others by `var(--name)`. They are under `colours` in the dump when the Site declares any. See Site design for how stylesheets use them.
- **A Schema that grows:** a Page, Section, Embed or list item without a key for a Field holds an empty value there. So Content written before an optional Field was added stays valid, and a new required Field is named wherever it is empty.
- **What a Template says about its Pages,** each rule optional and in the dump under its name:
  - `->under('aktuelles')` names the folders its Pages lie right under, by path in `content/`. A new or moved Page anywhere else is refused, by the panel, for an Assistant and at Publish. The rule counts while the Site has one of the folders, with a Page of its own or without: a client may move "Aktuelles", and a rule that then held would leave them no place for news. A Page that lies elsewhere already stays, and so does one a "Rückgängig" puts back.
  - `->once()`: a Site has one Page of it at most, such as the home Page.
  - `->newestFirst('datum')` lists its Pages by a date Field, the newest first. See the order of Pages.
  - `->area('Nachrichten', new: 'Neue Nachricht', icon: 'news')` makes its Pages an Area of the panel: a list of their own under the name visitors know them by, with a button that starts one (see Panel, The frame). `icon` is one of `news`, `calendar`, `people`, `book`, `star`, `tag`, `place` and `list`, which it is without one. Nothing else is configured, because the rest follows from the other rules: the date and the order from `newestFirst()`, which an Area needs, the options to narrow the list by from a `filteredBy()` that names the Template, and the folder of a new one from `under()`. An Area whose date Field has no `->default('today')` looks ahead (`looksAhead: true` in the dump): a new Page doesn't start with today's date, so the date says when it takes place, as an event's does, and not when it was written. A Template with `once()` is no Area.
  - `->menuField('ohneMenue', hides: true)` names the toggle by which the Site's layout decides whether a Page is in the menu, on when it is not, or without `hides` on when it is. The layout goes on reading the toggle itself. See What is online.
  - `->paged(10)`: a list on its Pages shows 10 entries at a time. `->filteredBy('neuigkeit', 'stufe')`: that list can show the entries of one option of a select Field. See Paged and filtered lists.
  - A Field of a Template takes `->default(…)`, which a new Page starts with; a date Field takes `'today'`, the day on the Site's clock, with the time when every value needs one. A default elsewhere, in a Section or a list item, is a Schema problem, because no new Page starts with it.
- **Empty select:** stores `null`, as the chosen React seat of the bake-off did. PHP and the panel agree on it.

The Schema shape, trimmed from the schema and design-authoring prototypes (Backstube Möwe). The prototype marked Fields with `->translatable()`; under the decision, text Fields are translatable by default, so the snippet leaves that call out.

```php
return Site::make()
	->languages('de', 'en')
	->tones(
		Tone::make('hell', 'Hell')
			->tokens(bg: '#fffaf1', fg: '#1e3a4c', muted: '#76665a', accent: '#b46029', onAccent: '#ffffff', line: '#e5d8c4'),
		Tone::make('dunkel', 'Dunkel')
			->tokens(bg: '#1e3a4c', fg: '#f4ead9', muted: '#b9c8d2', accent: '#e2a46b', onAccent: '#1e3a4c', line: '#3b566a'),
	)
	->kit(
		SectionType::make('hero', 'Titelbild')->description('Begrüßung mit Bild und Knopf')
			->variants(geteilt: 'Bild daneben', gross: 'Großes Bild', schlicht: 'Nur Text')
			->tones('hell', 'dunkel')
			->fields(
				Text::make('titel', 'Überschrift')->required()->maxLength(70),
				Image::make('bild', 'Bild'),
				Text::make('alt', 'Alternativtext')->required(),
				Link::make('ziel', 'Knopf führt zu'),
			),
		SectionType::make('text', 'Text')
			->variants(normal: 'Normal', zentriert: 'Zentriert')
			->tones('hell')
			->fields(
				RichText::make('text', 'Text')->required()
					->marks('bold', 'italic', 'link')->nodes('paragraph', 'heading', 'bulletList')->headingLevels(2, 3),
			),
	)
	->templates(
		Template::make('termin', 'Termin')->fields(
			Text::make('title', 'Titel')->required()->maxLength(70),
			Date::make('start', 'Beginn')->required()->withTime(),
			Select::make('kategorie', 'Kategorie')->options(kurs: 'Kurs', fest: 'Fest', markt: 'Markt'),
			Toggle::make('ausgebucht', 'Ausgebucht'),
			Sections::make('inhalt', 'Inhalt')->allow('text', 'bild', 'faq'),
		),
	);
```

The dump's top level, from the same prototype: `format`, `sourceLanguage`, `languages`, `tones`, `sectionTypes`, `embeds`, `fieldTypes` and `templates`, and `site` when the Site declares Site Fields. A custom Field type appears under `fieldTypes` as `{label, shape}`, where `shape` is a JSON Schema subset (`type`, `title`, `description`; strings with `minLength`, `maxLength`, `pattern`, `enum`; numbers with `minimum`, `maximum`; objects with `properties`, `required`, `additionalProperties`; lists with `items`, `minItems`, `maxItems`). Its PHP validation runs only on values that fit the shape. Each Field entry carries `name`, `type`, `label` and its rules.

Sections, list items and Embeds share one shape in Content: an ID plus `fields`. A Section is `{id, type, variant, tone, hidden?, fields}`. A list item is `{id, fields}`. An Embed is a rich-text node `{"type": "embed", "attrs": {"id", "type", "fields"}}`. An empty sections Field or list is `null`.

### Content and page.json

- **`page.json` is the truth for current state.** One pretty-printed JSON file per Page, in a fixed key order, so write then read is byte-identical.
- **Every `page.json` carries `format`.**
- **Source language fields** live in `fields`. Other languages live in `translations.<lang>`, keyed by the same Field path the Change log uses. Each Translation stores `{ value, source }`, where `source` is a hash of the source-language value it was made from.
- **A Stale translation** is one whose `source` no longer matches the hash of the current source value. A Site that adds English later needs no migration.
- **Images and files** are referenced by media ID, never by path.
- **`status`** is `draft` (not public), `listed` (public and in menus) or `unlisted` (public, not in menus). Each Page has its own: the Pages below one that is a draft or unlisted stay as they are and keep their URLs, and their `parent()` is `null`. The home Page is always `listed`. A Section can carry `hidden: true`: it is kept, but not rendered and not indexed.
- **`sort`** is a Page's place among the Pages of its folder, a whole number from 1. A Page no one gave a place has no such key.
- **The order of Pages:** in each folder, those with a `sort` come first, by it, then the others by folder name, and a Page's child Pages follow it. Numbers in a name count as a person counts them, so `jahrgang-5` comes before `jahrgang-10`. Last come the Pages whose Template lists them by a date, the newest first and one without a date at the end. They take no place: a `sort` one has from before counts for nothing. The home Page is always first. Templates get this order too, because one order everywhere is easier to explain than two, and a template that sorts for itself still does. `Pages::inOrder()` decides it alone, for `$menu`, `$pages->of()`, the sitemap, `get_site` and the panel's list.

```json
{
	"format": 2,
	"id": "pg_01JFQ9BROT…",
	"template": "termin",
	"status": "listed",
	"sort": 2,
	"fields": {
		"title": "Brotbackkurs",
		"start": "2027-02-14T10:00",
		"teaser": { "type": "doc", "content": [ "…ProseMirror…" ] },
		"inhalt": [
			{ "id": "se_01JFQA…", "type": "bild", "variant": "breit", "tone": "hell",
			  "fields": { "bild": "md_01JFQB…", "alt": "Hände kneten Teig" } }
		]
	},
	"translations": {
		"en": {
			"title": { "value": "Bread baking class", "source": "…" },
			"inhalt/se_01JFQA…/alt": { "value": "Hands kneading dough", "source": "…" }
		}
	}
}
```

### Site Fields

Some texts belong to the Site and to no Page: its phone number, address, footer links, slogan, social profiles, a banner. Each Site declares them once, with `Site::make()->site(Text::make(…), Tel::make(…), …)`, and `->siteLabel('Kontakt und Fußzeile')` names them by what is in them. Without that they are "Auf allen Seiten".

- **A Page without an address holds them.** Inside, they are a Template named `site` with one Page at `content/site/page.json`. So Change sets, Translations, scheduling, "Rückgängig", conflicts, drift, `adopt`, `redact`, backups and the Change log treat them as any Page's Fields, and Content needs no format step.
- **Its ID is `pg_0000000000000000000000S1TE`** on every Site, its `status` is `unlisted`, and nothing reads that status. Because the ID is known before the file is there, a first edit is an ordinary Field change from `null`: two people can fill in different Fields of a Site that has no file yet, and both go live. The first Publish writes the file.
- **Without the file every value is empty** and nothing fails, not even a required Field, since a Schema gains `site()` on Sites that exist. Once the file is there, `check` names an empty required Field.
- **It has no URL:** it is in no menu, `$pages->of()`, `children()`, sitemap, search index, Export, link picker or parent picker, and `/site/` is a 404. Publish refuses to move, order, delete or create it (`$path`, `$sort`, `$page` and `$slug` on it, and `$page` with its Template for another Page).
- **Every Field type but sections.** A stack of Sections is a Page's body, so `check` refuses one here.
- **`site` is a reserved slug** on a Site that declares Site Fields, and only there. A Page that sat at `content/site/` before keeps its URL and stays online; the Site Fields stay empty and out of the panel until it moves. `check` says so, and so does `GET warnings` (`{code: "siteFieldsTaken", message, page}`), which asks to give that Page another address. A Template named `site` beside `site()` is a Schema problem.
- **Templates read them as `$site`,** typed `\Site\SiteFields`, in the layout, Templates, Section templates and Embed templates, in the language being rendered. The Kit preview shows the live ones. A Site without `site()` has no `$site`.
- **Every change to them clears the HTML cache,** because any Page may show them.
- **In the dump** they are `site: {label, fields}` beside `templates`, so no list of Templates offers them.
- **An older release has no such Page,** so the step down to format 1 makes it a draft (see Content migrations).
- **In the panel** they have an entry of their own in the rail, under the name `siteLabel()` gives. The preview is the home Page with the draft applied. The form has no address, parent or delete. In any Page's preview, a text of the Site is tagged `data-leporello-field="$site/<path>"`, and a click on it opens its Field here.
- **For an Assistant,** `get_site` lists them as `siteFields`, and `get_page` and `propose_change` take them as the page `site` or by ID.

### Change sets and the Change log

From fu-0b8bc7b8 and its design doc, with the paths that fu-22d1e983 carried into the spec.

**Shape**

- **IDs:** `cs_` plus a ULID. A scheduled revert is `rv_` plus the same ULID, so scheduling it twice writes the same file. A migration is `mg_` plus a ULID. Pages are `pg_` plus a ULID, Sections `se_` plus a ULID, as in the change-log and MCP designs.
- **seq:** a positive integer assigned under the lock at Publish. It orders the log by go-live time and never restarts.
- **A Field change** addresses one value by `page`, `field` (a path) and `lang`. With no `lang` or the source language it addresses `fields`. Any other language addresses `translations.<lang>`, and `before` and `after` hold the whole `{ value, source }` object.
- **One Change set holds at most one Field change per (page, field, lang),** and none with `before` equal to `after`.
- **Values compare as decoded JSON with strict equality.** Rich text and lists are one value per Field.

**Field paths**

| Path | Addresses |
|---|---|
| `title` | a top-level Field |
| `inhalt/se_…/titel` | a Field inside a Section, by Section ID |
| `inhalt/se_…/zeiten/<item ID>/tage` | a translatable Field inside a list item, by item ID (Translations only; the list itself is set as one value) |
| `inhalt/se_…/logos` with a `lang` | the whole list of that language, where each language has its own (`perLanguage()`) |
| `inhalt/$order` | the order of a sections Field, as a list of Section IDs. Adding or moving a Section then does not conflict with edits inside other Sections. |
| `inhalt/se_…` | a whole Section. `before: null` adds it, `after: null` removes it. |
| `inhalt/se_…/$variant`, `inhalt/se_…/$tone` | a Section's Variant or Tone |
| `$page` | a whole Page. `before: null` creates it. |
| `$path` | a Page's place in the URL tree, which moves it. Sketched in the change-log design, not spiked. |
| `$status` | who sees the Page: `listed`, `unlisted` or `draft`. Not for the home Page or the Site Fields. A Page the set creates holds it in its `$page`. |
| `$sort` | a Page's place among its siblings, `null` for none. A move to another folder ends it: Publish adds that change to the set, so a revert brings the place back, but not one taken back from the schedule into a draft, which holds no `$sort`. |

**A pending Change set**

```json
{
	"id": "cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z",
	"status": "approved",
	"format": 2,
	"author": "mcp:anna-claude",
	"createdAt": "2027-12-18T09:12:00Z",
	"approvedBy": "user:anna",
	"publishAt": "2027-12-20T00:00:00Z",
	"revertAt": "2028-01-02T00:00:00Z",
	"note": "Weihnachtsöffnungszeiten",
	"changes": [
		{ "page": "pg_01JFQ9HOME…", "field": "hours", "lang": "de",
		  "before": "Mo–Sa 7–18 Uhr", "after": "20.12.–1.1.: 8–12 Uhr" }
	]
}
```

- `status` is `editing`, `proposed`, `approved`, `conflicted` or `rejected`. A conflicted set also carries `conflicts: [{ page, field, now }]`. An editing set carries a `rev` counter, which each new set starts at 1. A rejected set carries who rejected it and an optional reason.
- `author` is `user:us_<ULID>` (an account ID, never a name or email), `mcp:<token>`, `schedule`, `sync` (from `adopt` and `adopt --all`), `system:cli` (the media commands) or `system:migrate`.
- An editing set also carries `baseSeq`, the head seq it started from, and `createdAt`.

**A log entry** has the same changes plus `seq` and `appliedAt`, and no `status`. Two things are written so that 0.1.0 can read them after a rollback: a whole Page in a `$page` change leaves out its `sort`, which stands beside it as `"sort": {"before": 3}`, and a change of `$sort` or `$status` has `"lang": "zxx"`, ISO 639's code for "no linguistic content". An entry without either reads the same. It never changes after it is written. "Reverted" is not stored: a later entry with `reverts: <id>` is what reverted it.

**Lifecycle**

- `editing` → live on Publish, or → `approved` when scheduled. Taken back from the schedule, `approved` or `conflicted` → `editing`, in the draft of whoever takes it back and without its times, or → `proposed` for an Assistant's set.
- `proposed` → `approved` on accept, or → `rejected` on reject, which an approved, scheduled Proposal can still be. Accepting can lead straight to `conflicted`.
- `approved` → live at `publishAt` when every `before` matches, else → `conflicted`.
- `conflicted` → `approved` after a person resolves each Field and re-approves, or gives a set that only missed its time (Set aside) a new one.
- A rejected Proposal keeps its record for 30 days, then pruning deletes it.

**Publish**, one function for the panel button, accepting a Proposal, the scheduler and the wake-up:

1. Take the Site lock.
2. Recover: if the head log entry's pending file still exists, finish steps 7 to 9 for it.
3. Read the pending file. If it is gone, answer `already` when its ID is in the log and `missing` otherwise.
4. Check every `before` against the current `page.json`. On any mismatch, write `conflicted` with the list and stop. Nothing applies.
5. Write the entry with seq = head + 1 to the temp folder and `fsync` it.
6. Commit with an exclusive `link()` to the seq file. The link fails if the seq exists. From here the Change set is live.
7. Apply each Page idempotently: a Field equal to `after` is done, a Field equal to `before` gets `after`. Any other value is a hand edit made since a crash, and it stays. Write by temp file, `fsync` and `rename`.
8. If the entry has `revertAt`, write the `rv_` set unless it exists or is in the log.
9. Delete the pending file. This is the "finished" marker.
10. Release the lock.

**Locking and writes**

- One `flock` per Site. Where the doctor check finds `flock` does not exclude, a `mkdir` lock with a lease that outlasts the slowest Publish. One that waits for another's search index while it holds this lock renews its lease meanwhile.
- Readers never lock. Creating a fresh pending file needs no lock. Updating an existing pending file, Publish, accept and reject take the lock.
- Every write goes through a temp file and `rename`, or `link` for the commit, with `fsync` before each. If a host disables `link()`, the fallback is `fopen` with mode `x`, and recovery deletes a head entry that does not parse.
- Any lock holder deletes temp files older than a day.
- Whoever refreshes the HTML cache recovers first, a visitor's request included. A refresh from before the recovery would render the old Content and count it as up to date.

**Rules**

- **A Proposal never touches live Content.** Accept sends the hash of the Proposal the person saw, and the server refuses if the Assistant revised it since.
- **Scheduled Change sets are checked twice:** at approval, so the panel warns at once, and at `publishAt`. A set that partly conflicts is all or nothing, and the editor is told.
- **`revertAt` becomes a real Change set at Publish:** the inverse, approved, with `publishAt = revertAt`. Cancelling the scheduled revert deletes the `rv_` set.
- **Scheduling as built:** `POST pages|media/<id>/change-set/schedule {changeSet, rev, start, end}` approves a draft; `GET scheduled` lists what waits; `PUT scheduled/<id> {before: {start, end}, start, end}` moves its times, and `end: null` cancels the end; `before` holds the times the person saw, and when a colleague changed them since, nothing moves (409 `timesMoved`); `POST scheduled/<id>/draft` takes it back, refused when that person already has a draft on the record. Everyone who logs in sees and changes all scheduled sets, so a colleague can step in. Times are entered on the Site's wall clock: one that daylight saving skips is refused, one it repeats means its first occurrence. What is due runs through `DueRun`, which mails each conflict's author once after the publish run and the answer, so a failed mail stops neither; for an Assistant's set the mail goes to the person it works for, for a conflicting end to whoever scheduled it. A conflicted end that spans several Pages can only be cancelled. An entry's `lost` names what it fills that an update of the Site removed. It never goes live then, so the panel says "Geht nicht online" and which Field it is from the update on, on every screen, and offers only what helps: back into the draft, where the card shows what was typed, back to the review, or cancelling the end.
- **Hand edits to `page.json` are allowed.** `leporello check` reports drift: for each Field, the newest log entry that touched it must have `after` equal to the current value. `leporello adopt` records drift as a Change set by `sync`.
- **An import is where a history starts.** An importer writes hundreds of `page.json` files that no log entry knows, so `check` finds no drift in them, `adopt` answers `clean`, and a second import leaves the HTML cache as it is. `leporello adopt --all` records every Page and media file that the log doesn't hold whole, and the place of every Page whose place it doesn't know, as they are now, with any drift, in one Change set by `sync`. From then on every hand edit to them is drift, until `prune` takes the bucket that holds the adoption: then the next `adopt --all` records them again.
  - **Its ID starts with `ad_`,** an adoption. Its `before` is `null` because the log didn't know the Page, not because it wasn't there. Redirects step past it, so a Site with a history keeps its old addresses. A set that only holds drift stays a `cs_` one.
  - **It can't be undone:** "Rückgängig" answers `cannot`, since undoing it would delete the Site. Edits before and after it are undone as ever. The panel offers "Rückgängig" only right after a person's own Publish, so it never shows an adoption.
  - **A Page's place counts on its own.** A content format step's entry holds each Page whole and says nothing of where it lies, so the first `adopt --all` after a step records the places. A Page moved by hand before that is recorded where it lies now: the HTML cache and the search follow, but its address before gets no redirect, because no entry ever knew it.
  - **Run again,** it finds nothing and writes nothing. After a second import it records what changed, moved, went or is new, and through the log the HTML cache, the redirects and the search index follow.
  - **It checks nothing but that every Page and record can be read:** one that can't stops it before it writes. `check` comes first. The log entry is one file, so a run cut short leaves no history or a whole one.
  - **`redact`, `prune` and content format steps** treat its values as any others in the log.
  - **Measured** with 4,000 media files on a busy machine: 326 Pages of 12 KB take 5 s and 32 MB of PHP memory, 1,000 take 9 s and 60 MB. A second import that changes all 1,000 takes 120 MB, the edge of a host's 128 MB: in one of two runs on a webspace it ran out right after its commit, and the next request brought the cache up to date. A larger import needs a higher `memory_limit` where it is adopted. The redirects, which a visitor's request may build, and `check` hold one log entry in memory at a time.
- **Hand edits between a crash and its recovery stay.** The log entry is live and says `after`, so an edited Field shows as drift from it, and `adopt` records it with that `after` as its `before`. The same holds for a Page to delete that was edited, moved or given a child Page, a Page to move that sits elsewhere, a target path that is taken, and a media record. A file to delete stays while a Page uses it. A Page edited before a content format step reached it migrates with the edit.
- **Retention:** full history on the Site. A recorded `redact` rewrites matching values in old entries for GDPR erasure. It is the only exception to immutability, and it records that it ran.
- **Pruning** deletes whole buckets from the oldest end and never the head bucket: `leporello prune <seq>`, where the Fleet passes the newest seq it holds a copy of. Media bytes go with it when only pruned entries name a version. Old URLs that only pruned entries knew are kept in `content/.changes/pruned-urls.json`, so their 301 or 410 survives.
- **`leporello redact <record> <field> <reason>`** sets every non-live value of the Field to `null` (every language, inside whole-Page, whole sections Field, Section and media values); `$file` purges every byte file but the current version. It refuses while a pending set still holds an old value, in its changes or in the conflicts it found, and for structural paths and sections Fields. Its record is a log entry by `system:cli` with no changes and `redaction: {page, field, reason, seqs, purged}`, committed before the rewrite so a cut-short run finishes on rerun. The record never holds a value. A Field that a content format step renamed is followed back through the step's own `upPath`/`downPath` and the Pages in its log entry; for a step the release no longer ships, `warnings` names it and the entries it could not see through.
- **What `redact` does with copies:** after it, no file on the webspace holds the old value where Leporello could erase it, and the answer names every other copy.
  - **Deleted:** every zip in `storage/snapshots/`, both kinds; each rejected Change set that holds an old value; unfinished migration plans; the `note` of each entry it rewrites, since an Assistant may quote the value there; temp files older than 10 minutes in `content/.changes/tmp/` and `storage/tmp/`.
  - **Made again:** the search index without its previous version, the HTML cache, the where-used index, the PDF titles in the doctor check's report, and the Export when `public/` exists.
  - **Why the snapshots go rather than being rewritten:** one at an older content format needs a value its release accepts, which nothing can give. All go at once, because a rollback takes the newest one that fits, and deleting only some would let it fall back to an older one. Until a Deploy with a format step takes the next, a rollback past a step that cannot be reversed refuses, and the live release keeps serving.
  - **The answer** adds `deleted` (paths), `warnings` and `left` (`{where, do}`). `left` always names the backup repository with the restic command, other checkouts, and the host's backups, logs, search engines and browser caches. When they apply, it also names a live Translation made from an older text, the Page's old URLs, form submissions, temp files under 10 minutes old, and the static host.
  - Preview links hold only a Change set's ID, so nothing of a value.
  - Copies go before the log is rewritten, so a run cut short finds the old values again on rerun and finishes. A run that finds no old value deletes nothing and says which snapshots exist.

**Invariants** (from the design doc; tests assert them):

1. `page.json`, pending files and log entries are replaced only by `rename` or created by `link`.
2. Every write to `page.json`, the log and an existing pending file happens under the Site lock.
3. The log is append-only, and seq is contiguous from the oldest kept entry to the head.
4. A Change set is live exactly when its seq file exists.
5. After recovery, an ID is in `pending/` or in the log, never both.
6. At most one Change set is ever half-applied: the head.
7. Applying a Field change is idempotent.
8. A Change set goes live only if every `before` matches.
9. Forward replay from any kept seq reproduces `page.json`. Backward replay with `before` reproduces the state at that seq, back to an adoption (`ad_`): what it recorded was there before it, but the log doesn't know as what.
10. Only Publish writes `page.json`. Anything else shows as a conflict or as drift.
11. Nothing in the temp folder is Content.
12. At most one Field change per (page, field, lang), and none with `before` equal to `after`.

### Translations

- **German at the source,** English as Translations, per fu-1a6b7373 and Round 3.
- **The stale-translation bug from the MCP spike must not ship.** When one Change set changes a source Field and its Translation together, the Translation's `source` is the hash of the source value that Change set publishes, not the old one.
- **Translatable Fields inside list items** are addressed by item ID. A list with `perLanguage()` is one Translation instead (see Schema).
- **`schema:diff`** compares the last build's `build/schema.json` with the current Schema, writes nothing, and exits 0 with `{orphaned, missing, stale, orphanedTranslations, pending}`, the first four grouped by Schema path with the Pages they touch. `pending` lists each draft, Proposal and scheduled set, as `{file, status, page, field, lang?}`, that holds something the changed Schema has no Field for, so the builder can ask its author before the update. It sees the sets in the checkout, which `pull` brings from the webspace. It is no part of `check`, since such a draft is no mistake. A Translation goes stale when its Field's type changes, and is orphaned when its Field is removed, stops being translatable, or its language leaves `languages`. A rename shows as orphaned plus new; only a migration carries a renamed Field's Translations along. Values the new Schema merely invalidates are `check`'s job.
- **Rules settled by ticket #11:**
  - A Translation's path names Sections and list items by ID. Rich text is translated as one whole value, so a path never reaches into an Embed.
  - A Field change in another language holds the whole `{value, source}` in `before` and `after`; `null` means no Translation. A Translation is never `{value: null}`: it is removed instead.
  - Publish restamps `source` only when the same set changes the source value at that path or around it. The log entry records the stamped value. A set that carries `reverts` is never restamped, so a revert restores a Translation byte for byte, stale `source` included.
  - The hash input is canonical JSON: keys sorted, no whitespace, slashes and non-ASCII unescaped, `1.0` written as `1`, matching `JSON.stringify`, so the panel computes the same hash.
  - Removing a Section or list item must remove its Translations in the same set.
  - Custom Fields are not translatable unless the Field opts in with `->translatable()`.
  - A Stale translation is reported by `check` under `stale` but does not fail it: it is work for the client, not a broken Site.
- **Importing Translations:** an importer writes each one as `{"value": …}` without a `source`, which says "made from the German beside it", as the panel's API takes it. `leporello translations:stamp` then gives each its hash, in every `page.json` and `media.json`, a `$slug` too. Whoever computes the hash outside Leporello gets it wrong as soon as a key order or a number differs.
  - **It can't hide a mistake:** it never touches a Translation that has a `source`, right or wrong, so a stale one stays stale. One that names no Field, or whose German is empty, gets none; the command lists it with the reason and exits with 1, and `check` fails on it until someone deals with it.
  - **A command of its own,** and nothing `check` or `adopt` does along the way: `check` writes no Content, and an `adopt` that called every unmarked text current would do so for a hand edit where someone forgot the `source` too.
  - **Order:** import, `translations:stamp`, `check`, then `adopt`. It writes hand edits and no Change set, so `adopt` records them.

### Templates and rendering

- **Plain PHP templates** with self-escaping Field values. Helpers such as `$page->bild->img()` emit whole tags.
- **Typed template classes** come from the Schema build, and `check` runs PHPStan on templates.
- **Layout and Sections:** `site/layout.php` wraps every Page and gets `$page`, `$dates`, `$menu`, the Template's HTML as `$body`, and the tags `$stylesheet` and `$search`. A Template sees `$page`, `$dates` and `$menu`; a Section template sees `$section`, `$page` (the Page it stands on), `$pages` and `$dates`. Leporello writes each Section's `<section id="se_…" class="<type>" data-variant data-tone>` itself, so templates render only what goes inside and every Section carries the hooks the design build checks. The Section's ID is its anchor: it is the same in every language and stays when the Section moves or gets another heading, so a link to `pg_…#se_…` lands there without a word from the templates. Hidden Sections, unknown types and types the Field doesn't allow render nothing. An Embed's template sees `$embed` and `$page`, the Page it is on; in a Site Field that is the Page being rendered. Every Field resolves its Translation at its full path, such as `inhalt/se_…/zeiten/it_…/tage`.
- **Parts:** each `site/parts/<name>.php` declares plain typed functions in the namespace `Site\Parts`, so PHPStan checks a call as it checks a Field, and there is no template language to learn. Leporello loads all of them before a template runs, wherever one renders: a Page, the Kit, the panel's preview, a preview link and the Export. A part gets values passed and has no `$page` of its own. `check` loads the parts in a process of their own first, because PHP dies when two files declare one function, and names the file and line; then nothing else renders. Where a host lets PHP start no process, `check` loads them in its own, which such a clash ends, and says that PHPStan did not run. The clock rule holds in them too: a part takes `$dates` as an argument.
- **Scripts and Assets by name:** `Site\script('galerie')` prints the tag for `site/scripts/galerie.js`, and `Site\asset('icons/telefon.svg')` is the URL of that file in `assets/`. `build` writes both functions to `build/assets.php`, with every name as their parameter's type, so `check` finds a wrong name through PHPStan even where no Page renders it, and a wrong name that renders throws. They are functions and no variables, because the names belong to the release and not to the Page, so a part calls them too. The tag is a module's: a Section that is on a Page twice prints it twice, and the browser still runs it once.
- **A script before the first paint:** `Site\script('start', blocking: true)` adds `blocking="render"`, for a script that sets a start state, which would flash otherwise. It stays the same module and still runs after the HTML is read, so the script needs no other form, and a Site's `script-src 'self'` allows it, where an inline script would need a nonce that a cached page can't have. Browsers know the attribute since Chrome 105, Safari 18.2 and Firefox 162; an older one shows the flash as before. It counts only in the `<head>`, so the layout prints it. The panel's preview blocks every script, and a blocked one holds nothing up.
- **No `words()` on a text,** for an animation that moves each word. The words would each carry the Field's tag, and the panel would take one word for the Field's whole value. The script splits the text instead: the preview runs none, so there the text is whole and a click finds its Field.
- **Field values:** number is `int|float|null`, toggle `bool`, select its enum or `null`, or a list of it with `multiple()`, colour an object that prints `#rrggbb` and has `readable()`, time, tel and email `Text`, lists give items with `id`, Sections give objects with `id`, `variant` and `tone`. An image value prints its master URL and has `img()`, `alt()`, `caption()` and `credit()` in the Page's language, `file()`, `url()`, `width()` and `height()`. Every value that is an object has `isEmpty()`; a rich text is empty when it holds no text and no Embed.
- **Missing and gone pages** answer 404 or 410 in the language of their path (German at the root, English under `/en/`). A Site shows its own Page there, the one at `content/404/`: an ordinary Page, so clients edit and translate it in the panel, and `check` renders it. It starts `unlisted`, which keeps it out of the menu and the search, and the sitemap leaves it out. One cached copy answers every path, because scanners ask for hundreds that never were. A path in a language the Page lacks shows the German one. Without that Page, or while it is a draft, Leporello's own plain page answers, with a link home.
- **A Publish renders nothing.** It deletes the cached Pages that show what it changed, and the next visit to each renders it. A two-level menu shows every Page on every Page, and rendering 327 of them in the request that published took longer than the 30 seconds a host gives PHP.
- **A new release clears the HTML cache** on its first refresh: the cache records which release rendered it in `cache/.release`. On Apache, cached pages are served without PHP until then, so a Deploy's health check hits a path that reaches PHP. A request or a Publish of the release before that ends after the switch stores no Page and leaves `.htaccess` alone. It only empties the cache, so the live release renders what it changed.
- **The Pages around a Page:** `$page` has `parent()`, `ancestors()` from the top down, `children()` and `siblings()`, itself included, and `isCurrent()` tells the Page being rendered apart. Each gives typed Pages as `$pages->of()` does, listed and in the language being rendered, in the order `Render\UrlTree` holds them, the home Page first at the top. A parent that is not listed is `null` and left out of `ancestors()`; the home Page is nobody's parent. `$menu`'s entries give their Page as `page()`, for a second level.
- **What a link leads to:** a link value has `target()`: the Page, listed or not, or the file, and `null` for an external address or a target that is gone or a draft. `file()` is the target when it is a file. A file has `url()`, `title()`, `caption()`, `credit()`, `type()` (`PDF`), `bytes()`, `size()` (`1,2 MB`, or `1.2 MB` in English) and `replaced()`, when its current version went live. The Change log is the only place that knows that, so it is read when a template asks, and the date is empty once `prune` took the entry.
- **Absolute URLs:** `absolute()` on the URL of a Page, an image, a file or a link puts the Site's origin in front, for canonical links and Open Graph.
- **What a cached Page shows of others:** `cache/.lists` also holds the path of each Page a render looked at through these calls, and `/termine/` for the Pages below `termine`. When one of them changes, those cached Pages are deleted and render at their next visit, where a list of a Template's Pages is rendered at once: a Page in the menu's second level is on every Page, too many for one Publish. It holds the ID of each media file a render read too, whether from a Field, a link, a list, the Site Fields or another Page, and also of one the library lacks. A change to a file deletes the cached Pages that hold its ID and no others, so an upload deletes none.
- **Heading IDs:** rich text prints an `id` on each heading, made from its words (`Über uns` is `ueber-uns`), with `-2` and so on for the same words again on the Page. `headings()` lists them with `id`, `text` and `level` for a table of contents. They hold no underscore, so they can't clash with a Section's ID.
- **Rich text** renders from ProseMirror JSON through a schema-to-HTML function with fixed node and mark types, escaped text, and link targets limited to external URLs with `http`, `https`, `mailto` or `tel`, or an internal reference to a Page or media file by ID (`pg_…` or `md_…`, optionally with `#fragment`). Internal references resolve to the current URL at render time, so moving a Page or changing a slug never breaks a link. Stored HTML is never rendered. Invalid UTF-8 is rejected on input.
- **Link Fields** check their URL scheme on save.
- **Content is data.** No template or expression language reads Content, and no function or method name comes from a request or stored data.
- **Field-aware values** know which Field they came from. Auf der Seite uses this to tag each element with its Field.
- **Field tags as built:** in the panel's preview only, each element that shows a Field's value names it in `data-leporello-field`. The live page, the HTML cache, a preview link and an Export carry none. Values of Pages that a list shows get no tag, since they belong to another Page. An empty Field and a text the template alters have no tag either.
- **The screen's height in the panel's preview:** the preview's frame is as tall as its page, so that the panel scrolls and not the frame. `100vh` would be the page's height there, and frame and Section would make each other taller without end. So the preview gets its styles with every unit of the viewport's height (`vh`, `svh`, `lvh`, `dvh`, `vb`, `vmin`, `vmax`) and every percentage height on `html` or `:root` counted in `--leporello-vh`: in `<style>`, in `style` attributes and in the bundle, which `/assets/site.<hash>.css?vorschau=<hash of what converts it>` serves that way, for browsers to keep. The panel sets it to a hundredth of its own window's height, so a hero of `100vh` is as tall as the window. It measures the page with the frame closed, so a frame also gets shorter with its page. Aspect ratios follow the width and need nothing, and a sticky element stands where its Section does. Media queries stay as written, because they take no `var()`: one on the height or the orientation sees the tall frame. Visitors, preview links and the Export get the styles as the build wrote them.
- **When a preview can't be shown,** its frame says that the Page, or the Proposal, is saved and that whoever looks after the website can fix it. An admin also reads the file and line that `check` would name. The reason goes to the error log alone, since it may name folders of the host.
- **Lists of Pages:** `$pages->of(\Site\TerminPage::class)`, in Templates, Sections and the layout, gives typed Pages with `url()`: those that are `listed` and exist in the language being rendered, the newest first when the Template lists them by a date, whichever folder each lies in, and otherwise in the order the editors gave them (see Content and page.json); the template may sort them by their Fields. `cache/.lists` records what each cached path shows of other Pages, so a changed Page takes only those paths out of the cache. A date Field prints in the Page's language and has `raw()`, `day()` and `format('d.m.Y')`, which takes PHP's `date()` letters and names days and months in the Page's language; `hasPassed()` takes it, and `dayHasPassed()` is true once that day is over. `$dates->year()` records New Year as a boundary, `$dates->now()` the next midnight in the Site's zone. A Kit sample fixes its moment and Pages with `$now` and `$pages`; `check` fails one that needs them and lacks them. A Kit Section's `$page` is an empty Page with the sample's `$pages` as its children.
- **Feeds:** `site/templates/termine.ics.php` beside `termine.php` gives each Page of that Template a second format: `/termine.ics` for the Page at `/termine/`, `/en/events.ics` for its Translation, `/index.ics` for the home Page.
  - The formats are `ics`, `xml`, `json` and `txt`, each sent with its own content type in UTF-8, RSS and Atom as `application/xml`. The file alone declares the Feed. It sees what the Page's template sees, and no layout wraps it.
  - It is cached as `cache/termine.ics` and served without PHP. It leaves the cache when its Page or anything it shows changes, and when a date it compared passes. The Export holds it, and `check` renders it. The sitemap leaves it out.
  - A Page's URL ends in a slash, so no Page can sit at a Feed's. A Feed wins over an address in `site/redirects.php`, as a Page does, and `check` names that address. `/sitemap.xml` stays Leporello's. When the Page moves, the Feed's old URL answers 301 to the new one, so a subscribed calendar goes on. Without the Page, it is a 404.
  - A value prints itself escaped for HTML, which is right in XML too. A control character, U+FFFE or U+FFFF, which XML forbids, is taken out of an `xml` Feed. A template starts with the root element and no `<?xml …?>`, which PHP may read as code; without it a file is XML 1.0 in UTF-8. For other formats `raw()` is the plain value.
  - `Render\Calendar` writes iCalendar (RFC 5545), because every calendar needs the same: escaped and folded lines, times in UTC, an end after the last day, and a `UID` that stays, which is the Page's ID.
  - `$page->feed('ics')` is its URL. `$dates->at($page->datum)` is the moment a date names, for PHP's formats such as `DATE_RSS`, and `$dates->rendered()` that of the render, which makes no boundary.
- **Paged and filtered lists:** a list has addresses below its Page, its List paths: `/aktuelles/seite-2/`, `/aktuelles/oberstufe/` and `/aktuelles/oberstufe/seite-2/`, and `page-2` in any language but German.
  - The Schema says which there may be, with `paged()` and `filteredBy()`. The template says what is in the list: `$page->paged($entries)` gives the entries of the page the URL asks for, its `number`, the `count` of pages and the `url()` of each. `$page->pageNumber()` says the number anywhere, in the layout too. `$page->filter()` is the option the URL asks for, typed as the select's enum, and `$page->filterUrl($option)` leads to one. So a list may leave out what has expired, and the number of pages is right, which it could not be if the Schema counted them.
  - A number after the last page is a 404, and so are `seite-1` and an option the select lacks. An option that no entry chose shows an empty list, since the template links to all of them. Whether a number is after the last page only rendering tells, so such a path costs a render each time.
  - A Page of its own at such a path wins, and what is below that path is that Page's. `check` names a public Page that hides an option this way.
  - They are cached like Pages. The Export holds each of them, and `check` renders each. A moved Page takes them along with a 301, and one without its English along with a 302, each side in its own words: `/en/aktuelles/page-2/` leads to `/aktuelles/seite-2/`. `$page->url()` gives the List path for the canonical link, and a numbered page has no hreflang, because the other language may have fewer.
  - An option can't be named like a numbered page in one of the Site's languages, such as `seite-2`: that address is the list's second page. `check` names it under `schema`.
  - `check` names a Page whose URL hides a filter or a numbered page of a list or of a filter, and one whose Feed something else covers: `/index.ics` is the home Page's, and `/sitemap.xml` the sitemap. The Export leaves such a Feed out, as no visitor of the live Site gets it.
  - The sitemap lists the options that an entry chose, unless the entry hides that select, with the `lastmod` of their Page. It leaves the numbered pages out: they hold only links to Pages that are in it.
  - An old address such as `/aktuelles?seite=2` leads to one from `site/redirects.php`, one line per number, or a loop.
- **Language:** `lang()` works on `$page`, Sections, Embeds and list items, for the words a template says itself.
- **A language switch:** `$page->languages()` lists the languages the Page exists in, the source language first. Each has `lang`, `url` and `isCurrent()`. The starter's layout prints them as links with `lang`, `hreflang` and `aria-current`, on Pages that exist in more than one language, and names each language in itself, "Deutsch" and "English".
- **Templates read the clock only through Leporello's date helpers,** so every time boundary they depend on is known at render time (Dated Content). `new DateTimeImmutable($stored)` names its moment and is no clock read; without an argument, or with a literal such as `'tomorrow'`, it is one. `$dates->hasPassed('YYYY-MM-DD' | 'YYYY-MM-DDTHH:MM')` (with `T24:00` as the end of that day, so a range ends after its last day) reads the time on the Site's wall clock and records each future boundary. The cache keeps each path's next boundary in `cache/.boundaries` and the next wake-up in `cache/.wake`. A path whose boundary has passed leaves the cache with it. Both are derived: a clear deletes them and the next refresh writes them again. Reading the current year or date (a "© 2027" footer) records the next year or day start as a boundary too.
- **Clearing the cache after Publish** is driven by "rendered at seq < head", so it converges after a crash.

### HTML cache and wake-up

- **Visitors get cached HTML** and Feeds without PHP. PHP runs on a miss, for the panel, for form posts and for the API.
- **Cache only anonymous, cookie-free GET responses without a query string,** keyed by an allowlisted host and path. Refuse unknown hosts. Never cache a page that carries form input or a preview.
- **HTML is sent with `Cache-Control: no-cache`,** so a browser revalidation cannot keep a stale page past a deadline.
- **Leporello owns `.htaccess`** and rewrites it from a template by temp file and `rename`, under the Site lock.
- **A cached file may go while Apache is serving it,** since a refresh deletes files at any time. Apache would answer 403 when it finds the file and then can't open it, and 404 when the file goes a moment earlier. So `.htaccess` hands both to PHP, for `cache/` alone, and PHP renders the Page or Feed and answers 200. A 403 for any other reason, such as a host's firewall, stays the host's.

**What applies a due Change set**, in priority order (fu-23137d5b):

1. **The `.htaccess` wake-up.** Each Publish, Export and wake-up writes the next wake-up time into the rule that serves the cache. The next wake-up is the earliest pending `publishAt` (scheduled reverts included) or Dated Content boundary. One that has passed stays the wake-up until it is dealt with: a `publishAt` until its set is applied, a boundary until its Page has left the cache. So a request that renders another Page while a boundary passes can't move the wake-up past it. After it, the next visit reaches PHP, which applies what is due under the Site lock, lets go of the cached Pages it changes and writes the next wake-up. That visitor already gets the new page. With nothing scheduled, the wake-up's `%{TIME}` line is left out. The doctor check's fixed probe line (`%{TIME} <20000101000000` to `cache/.time-probe`) always stays.
2. **A due check on every PHP request** (panel, form post, cache miss). It compares a stored wake-up time with the clock. It is the only trigger on nginx.
3. **Optional:** a ping at the wake-up time from a host cron URL, `GET /_leporello/tick`. It runs only the due check and answers `{"published": n}`. It runs at most once per 10 seconds for the whole Site, and other calls get 429. Page slugs can't contain an underscore, so the path needs no reservation. Later the Fleet takes this over.
4. **Static CDN Exports:** CI or the Fleet runs a fresh Export at the wake-up time.

The rule, from the schedule spike:

```apache
RewriteEngine On
RewriteBase /
RewriteRule ^(?:[a-z0-9-]+/)*$ - [E=LEP_INDEX:index.html]
RewriteCond %{REQUEST_METHOD} =GET
RewriteCond %{QUERY_STRING} =""
# wake-up at 2026-12-20 21:00:00 UTC, written in zone Europe/Berlin
RewriteCond %{TIME} <20261220220000
RewriteRule ^(?:[a-z0-9-]+/)*(?:[a-z0-9-]+\.(?:ics|xml|json|txt))?$ cache/$0%{ENV:LEP_INDEX} [DPI,E=LEP_CACHE:1]
RewriteCond %{ENV:LEP_CACHE} =1
RewriteCond %{REQUEST_FILENAME} -f
RewriteRule ^cache/ - [L]
RewriteRule ^ index.php [L]
```

- **Rules a shared host needs,** learned from the first real deploy, to a host that maps the domain with rewrite rules of its own and runs PHP through suexec. Rules end with `[L]`, never `[END]`, which gave a 404 there; they run again on the rewritten path, so a variable only the first pass sets lets the second serve from `cache/`, and no visitor reaches a file there by name. They never read `%{DOCUMENT_ROOT}`, which names another folder there. What PHP must know, `Authorization` and `%{TIME}`, is set on the second pass under `HTTP_` names, the only ones suexec passes, and a client that sends the clock's header gets no clock. The Apache tests run a stand-in for such a host, the doctor probes all three, and a failed first deploy says when the release answers at `/index.php` but not at `/`.
- **Compare with `<`, never `-lt`.** mod_rewrite's `-lt` uses `atoi()`, which overflows on 14 digits, so the Site never wakes.
- **Times are stored in UTC.** `publishAt` and `revertAt` are RFC 3339 with seconds; anything looser is reported by `check` under `pending` and skipped by `due`. Dated Content boundaries are wall-clock dates in the Site's zone, turned into UTC first. The Site's zone is `zone` in `site/config.php` (UTC if unset).
- **The `%{TIME}` string is written in Apache's own zone, by name.** Never PHP's `date.timezone`, never a fixed offset. A fixed offset goes live an hour late after the autumn change.
- **PHP learns Apache's zone** from the time the rules pass on, on every PHP request: it reads `%{TIME}` as UTC, subtracts `time()`, rounds to 15 minutes, and picks the Site's zone or UTC, whichever has that offset now. It stores the result in `cache/.zone` (a full clear keeps it) for Exports and CLI runs. If neither matches, the last zone that matched stays in use, never a fixed offset, and `GET /panel/api/warnings` reports `{code: "apacheZone", offset, siteZone}` so the panel warns. The first request after a Deploy carries no that time, so the zone is learned on the next one.
- **Late arrivals block on the Site lock** until the render ends, then get the new page.

**How late a change goes live:** on Apache, at the first visit after the deadline. On nginx, at the first PHP request after it. With a ping, within a minute.

### Language routing

From fu-1a6b7373:

- **Paths:** German at the root, English under `/en/`. Example: `/termine/brotbackkurs` and `/en/events/bread-class`.
- **Slugs:** translated, stored in the translations block as `translations.en.$slug = {value, source}` and changed by `{field: "$slug", lang: "en"}`. The value matches the slug pattern, which allows a slug of digits only, such as `2027`. A slug names a Page rather than saying something, so it is never stale and Publish never restamps it.
- **A Page exists in English** once it holds any English Translation. Each English URL segment is that Page's `$slug`, or its German folder name when it has none. Further translation languages get `/<lang>/` the same way. `Render\UrlTree` is the one place that knows every Page's URL in every language.
- **Missing Translation:** `/en/…` redirects to the German page with a 302, not a 301, because the Translation may come later and browsers keep a 301 for good. `/en/` plus the German path of a translated Page goes to its English URL.
- **Menu:** `$menu` lists listed top-level Pages, in the order of Content and page.json, labelled by their `title` Field. The home Page is its first entry, and a layout that shows it elsewhere skips it. A Page that lists show and the menu doesn't has a toggle of its Template for that, which the layout asks: `listed` stays one Status for menus, lists and search, because a fourth would be one more thing for each client to understand. The English menu lists only Pages that exist in English.
- **No automatic language detection, on purpose.** A visitor whose browser asks for English gets the German home page at `/`. The HTML cache answers before PHP runs, so nothing reads `Accept-Language`, and a cache entry per header would end that. A redirect would send crawlers, which ask for English or for nothing, away from the German page, and a person with a link to the German page away from what they were sent. The answer is the language switch on every translated Page, and hreflang, by which search engines offer each person their language.
- **Links in English text** lead to the target's English URL, or to its German one when the target has no English.
- **Reserved paths:** no Page sits at a top-level `content`, `storage`, `media`, `cache`, `pointers`, `releases`, `panel` or a language code, nor under `home/`. Publish refuses a move there, `check` reports a Page there, and no URL serves one. A Site with Site Fields keeps `site` too, but a Page that sat there before stays online (see Site Fields). The home Page has only `/`, so `/home/` is a 404.
- **Slug changes and moves:** the old URL gets a 301 automatically, straight to the newest URL, built by walking the Change log back from the current `content/`. The table is derived and kept in `cache/.redirects` with the seq it was built at. Children of a moved Page redirect too, in every language, and so does a slug changed by hand once `adopt` recorded it. A live Page at an old URL wins.
  - A deleted Page's old URLs answer 410 Gone, so search engines drop them. A URL that never existed is a 404.
  - After an English Translation is removed, the old English URL answers 302 to the German page, by the missing-Translation rule.
  - A Page that is now a draft gets no redirect, so nothing points visitors at a draft.
  - Two sibling Pages with the same English slug are refused by Publish and reported by `check`.
- **Addresses from before Leporello** lead where `site/redirects.php` says. It returns an array: the old address from its first slash on, to a Page ID (with a `?query` or `#anchor` if need be), a media ID, a path or an https URL. The developer writes it when a Site moves here; the panel never edits it.
  - An address may name a file (`/wp-content/uploads/plan.pdf`) or a query (`/?p=1003`). One with a query fits when the request has all its parameters, goes before the Page at the path, and keeps the request's other parameters as they were sent. Names count as written, so `foo.bar` is not `foo_bar`, and `?print` is the same as `?print=`. A slash at the end, percent-encoding and the order of the parameters make no difference, upper and lower case do. The first that fits wins.
  - A Page's ID, not its URL, so an old address follows the Page when a client moves it, in one hop. It answers 301 in the language of the old address, 302 to the German page without that Translation, 410 when the Page is deleted, and 404 for a draft, also when the address has a query and another Page sits at its path. A media file answers 302, because its URL changes with its version.
  - A live Page at the address wins, and so does the redirect of a Page that moved away from it here. A deleted Page's URL can get a new place this way instead of its 410.
  - `check` names each address that is malformed, there twice, under a prefix Leporello answers itself or at `/sitemap.xml`, at a live Page, or leads to a Page, a numbered page of a list or a file that isn't there or to another old address, itself included, under `redirects`. A visitor's request leaves out the malformed ones and follows the rest.
  - There are no patterns. A Site that needs hundreds of similar ones can build the array in PHP.
- **Search engines:** hreflang only between pages that exist in both languages, printed by `$page->hreflang()` as absolute links. `/sitemap.xml` lists every live URL, listed and unlisted, in every language the Page exists in. The origin for both is `https://` plus the first host in `site/config.php`.
- **`<lastmod>` in the sitemap** is the `appliedAt` of the newest log entry that changed the Page or a Page below it, and for the home Page the newest of all. A Page usually lists what lies below it, and a date that is too old would tell a search engine to skip a list with something new in it. A Section that lists Pages lying elsewhere doesn't count. Drafts and content format steps don't either. A Page the log doesn't know has none, nor has one that `adopt --all` found there: the day of an import says nothing about it. A hand edit that it records along the way counts, and so does a deleted Page that someone put back. A webspace keeps the dates in `cache/.changed` for the log's head, as it keeps the old URLs, so only the first sitemap after a Publish reads the log.
- **Static Export:** what the Export renders at an address wins over every redirect from it, as on the webspace: a filter of a list that works at the address a Page moved away from, or in a language the Page there lacks. Redirects are written as `.htaccess` rules (`^old/?$`, so the slashless URL is one hop too), with a meta-refresh fallback page (`noindex`, canonical link) for hosts without `.htaccess`. The `/en/` form of every German-only Page is exported the way the webspace answers it. Addresses with a query from `site/redirects.php` need `.htaccess`, and there they lose the request's other parameters. Their rules match a sign as it is or percent-encoded, as browsers send either, and answer 404 for a draft. Gone URLs get no file, so a host without `.htaccess` answers 404.

### Media library

From fu-cded4993:

- **One library.** Every uploaded file gets `md_` plus a ULID at upload and its own folder holding the master (or the original PDF), the derived srcset files, a `media.json` with metadata, and for PDFs the extracted search text.
- **Metadata:** alt text, caption, title and credit are Fields of the file, translatable like any other. Required alt text is enforced where the Schema says so. Metadata edits are ordinary Change sets that address the file by its ID.
- **References:** Content points at a file by its ID. Moving or renaming Pages never breaks an image. The library shows where each file is used, from a rebuildable index.
- **Deleting:** a referenced file cannot be deleted until every reference is removed, and the panel lists them. Deleting a Page offers to delete the files only it used. The panel deletes files with the entries that only list them; see "Files in one press".
- **History:** an upload or deletion is a Change set on the file record. Bytes are immutable: replacing a file creates a new version under the same ID, and the old bytes stay until history is pruned. `redact` purges bytes for GDPR erasure.
- **Only the current version is public.** Someone who replaces a photo because a child must not be recognised any more believes that the old one is gone. So beside the bytes of every version but the current one lies an empty file `<16 hex>.old`, and the web server serves no version that has one. The request then reaches PHP, which leads to the current version with a 302, at the width asked for or the next wider one, so a link to a replaced PDF opens the new one. The same goes for a version that someone tries in a draft. In the panel old versions show at the address that needs a session.
  - **Why a mark and not a folder for old versions:** nothing moves, so prune, `redact`, backup, `pull` and the Export find bytes by the name they always had, and an older release after a rollback does too. A crash can't lose a file.
  - **The marks follow from the record.** Making a version current takes its mark off before the record is written and marks the others after it. Recovery repeats both, and so do a restore and `pull` for every file.
  - **After an update** from a release without marks, the first request that reaches PHP marks every old version before it writes the new rules. The rules of the older release don't have that rule, which is how the new one knows, also after a rollback and the way forward.
  - What a browser, a search engine or a proxy already keeps of an old address is out of reach.
- **Record:** `media/md_<ULID>/media.json` holds `{format, id, file: {name, type, size, width?, height?}, fields: {title, alt, caption, credit}, translations?}`. Each version's bytes are stored as the first 16 hex characters of their SHA-256 plus `.jpg`, `.png`, `.webp`, `.gif`, `.pdf`, `.mp3`, `.m4a`, `.wav` or `.mp4`, and bytes are only ever added. A Field change addresses the file by its `md_` ID in the `page` key: `$media` adds or deletes the file, `$file` replaces the current version, and `alt`, `title` and so on edit a Field. A replacement keeps the file's kind: image, PDF, sound or film.
- **Library as built:** the panel's library lists every file with its uses and its draft. A file's set lives under `panel/api/media/<md_>/` (`change-set`, `change-set/publish`, `change-set/resolve`, `revert`, `revert/cancel`); `GET media/<md_>` gives its record, Fields, uses, versions (each with when it went online last and who did that) and set, and `PUT media/<md_>/file` stores a new version and puts it online. Metadata edits go through the editor's editing set with autosave, undo, Veröffentlichen and Rückgängig like any Field. Publish and autosave refuse `altRequired` where a use requires alt text, and `missingMedia` for a reference the set brings in. Deleting a used file is refused with its uses; deleting a Page offers the files only it used, unchecked. Replacing keeps the file's kind, and an earlier version can be restored. Prune keeps versions that pending sets name. Wherever a Field shows a photo, the card has its point and its "Beschreibung" under the buttons, so that nothing moves the buttons when the library arrives. Both are part of the Page's own set, so one Publish puts photo and description online, and they name the other Pages that show the photo. A Page's set may hold such changes alone while the live Page shows the photo. Its first change then names the photo and not the Page, so the pending file carries the Page in `record`; the log entry doesn't. Image Embeds are in the rich text insert menu.
- **Where used:** `storage/state/media-uses.json` catches up from the log like the HTML cache. A reference inside rich text, or one of its Embeds, names the rich text Field. Publish refuses a delete with every `{page, field, lang?}` that still uses the file, counted as it will be after the set applies. For that, and before an alt text is emptied, it reads every Page instead of the index, because a hand edit has no log entry to catch up from.
- **Files in one press** (28 Dec 2026, after four first-time testers): what a person does to files outside a Page's form is live at once, one Change set each, and the panel says so with "Rückgängig" beside it. There is no draft of it, because a second "Veröffentlichen" was where the testers got lost.
  - **A new version:** `PUT media/<md_>/file` answers `result: "live"` with the Change set's `id`, or `"same"` when the bytes are the ones online, which the panel says in words. `POST media/<md_>/version {name}` puts an earlier version online again. A set may still hold `$file`, from the CLI or a draft from before.
  - **Deleting several:** `POST media/deletion {files}` answers a plan: the `files` that go, the `pages` that lose an entry, what is `kept` and why, and a `hash`. The same request with `agreed: <hash>` deletes them. When the plan is another by then, it answers 409 `planChanged` with the new one, so what happens is what the person read.
  - **What only lists a file** is derived, so no Site has to say it: a list item or an Embed where one required link, file or image Field leads to the file and every other value is short text, a date, a number or a choice. It goes along. A link inside a sentence, a card with a photo of its own, a Field of the Page and the last item of a required list keep the file, and the plan names the Pages to change first. So does any pending Change set that names the file, also one's own: nobody loses what they work on.
  - **They lie in the trash,** and the question says so. `POST trash/<md_>` brings one back with its own entries, each behind the neighbour it had, also into a list that a colleague changed since; an entry whose Page is gone stays away. With `below` it brings every file of that press back, which is what "Rückgängig" beside the message asks for. So there is one way back and not two.
  - **Describing several:** `POST media/details {changes: [{file, field, before, after}]}` puts descriptions, titles or points online together.
- **A photo's point:** `fields.focus` is `{"x": 0–100, "y": 0–100}` in percent from the top left, or absent, as in every record from before. It is the same in every language. A new version keeps it while its proportions are the same within 1 %; on another shape it would point somewhere else, so the same Change set takes it away. No place that shows a photo has a point of its own: no real case needed one.
- **A document's form** has a title and nothing about pictures, but for what an old record holds already.
- **Many files in the library:** `GET media` lists the newest first, gzipped where the browser takes it, and the panel searches, filters and pages through that one list without asking again. The library shows 60 files at a time with "Mehr zeigen" for the next, and loads a picture as it comes near the window. The search looks at a file's title, its description and the titles of the Pages that use it, without case and accents, and every word must match. A file's title is the name it was uploaded with until someone changes it; the original name is kept nowhere else. A file's address on the website finds it too. Beside the kinds, "Nicht verwendet" shows the files no live Page uses. The search appears from 13 files on. A Field's choice from the library starts with it, the cursor in the box. The panel shows photos, newest first, and documents with sound and films, by name, as two lists. Photos without a description say so, and "Ohne Beschreibung" lists them with a box each and one button for all.
- **The same file again:** when the bytes a file is stored as are the current version of a file in the library, the answer is that file, with `known`, and nothing is stored. When that file still waits for the rest of an upload and is now sent on its own, what waits goes online. For a photo that is its master: the same photo sent again becomes the same master on the same host, so what was sent needs no record of its own, and photos from before this rule are recognised too. The price is resizing it once more. After an update of the host's image library a photo may become another master, and then it is stored twice. A photo the browser shrinks counts as the same only from the same browser, since each writes JPEGs its own way. A deleted file, and an earlier version of one, don't count, and neither does a file of someone else's that still waits for the rest of its upload: the same photo from two people at once is in the library twice.
- **Several files of one upload go online together,** in one Change set, so the history has one entry and not one per photo. The panel sends each but a single one with `X-Leporello-More`: the server stores it, adds it to the person's one set of new files in `pending/`, and answers `waits: true`. `POST media/publish` puts that set online, and answers `nothing` when there is none. The panel asks for it once no file is on its way, as the tab closes, before logging out, and each time it opens, and each but the tab that closes asks every 5 seconds while the server can't be reached or is busy. A file whose answer never came counts as waiting, so those that follow go online with it. An upload the server is still at as it is asked, of a tab that closed or that the panel broke off, gets the line `alone` in its receipt and then puts its file online itself. So a dead phone or a lost line in the middle costs nothing that was stored.
  - **What became of an upload** is something the browser can't always know: the session ends or the line breaks after the server has the file and before the answer is there. So the panel names each upload with a ULID in `X-Leporello-Upload`, and the server keeps a receipt under it, `storage/state/uploads/<ULID>`, for 30 days. The receipt is locked from before the server reads the file until it is done with it. It gets `begun` first, the file's ID before anything is stored and `stored` after, so a request the host killed in between is judged by whether the library, or the set that waits, has the file. `POST media/received {uploads: [<ULID>]}` answers `{stored: [<ULID>]}` for the person's own uploads, and waits for one the server is still at.
  - **The person uses a file that waits like any other:** their library lists it, their drafts and previews take it. So a list shows each photo as it arrives, and its captions can be written meanwhile. Nobody else sees it.
  - **What needs the file live puts the whole set online first:** opening it, describing it, or publishing, scheduling or sharing a draft that names it. The rest of that upload is then a second entry.
  - **Reverting such a set** takes all its files back, and is refused while one is in use. The panel offers no such button. Its "Rückgängig" after a change to one photo leaves the others.
  - An import's clean-up leaves the set and its files alone. So does 0.1.0 after a rollback, which has no such clean-up: the set goes online with the first visit to the panel after the next update.
  - **A file that waits and has lost its bytes,** as after a restore, which brings back only the bytes of files with a record, holds up none of the others. They go online without it, and it waits on in a set of its own, which no library, draft or preview shows. `POST media/publish` names it in `lost`, `[{id, title}]`, each time, so a lost answer or a Publish that failed costs no word of it. The panel asks the person to upload it again, and says once they have closed that message that they have read it, `POST media/lost {files: [<ID>]}`, which drops it.
- **CLI:** `media:import <path>...` takes files, and folders for every file in them and their subfolders but hidden ones, and titles a file by its name as the panel does. All of them go live in one Change set. A refused file is named, stores nothing and stops none of the others. One file answers `{result, id, seq, media}`, or `{result: "known", media}`. Several paths, or a folder, answer `{result, id, seq, files: [{file, media, new, text?}], refused: [{file, error}]}`, where `result` is `known` or `refused` when nothing was new, and the exit code is 1 when a file was refused. PDFs are read last, the largest at the end, since one that runs PHP out of memory ends the reading. An import whose write fails, as on a full disk, or that someone stops with Ctrl+C, takes back everything it stored. A killed import leaves the bytes it stored, maybe in an empty folder, and maybe a Change set that never went live. The next import or upload takes them away under the Site lock once they are a day old, but nothing that the log, another pending Change set or a Page names, and nothing while another import runs. Beside it are `media:delete`, `media:uses [--rebuild]` and `media:resize` (see Image pipeline), all by `system:cli`. A media change takes the Pages that show the file out of the HTML cache, because its URL changes with its version. An editing set may also carry changes on `md_` files (they name their file in `page`); a Page's set never holds media changes alone.
- **Security:** the server chooses file names, and the bytes alone decide the type, from an allowlist: a sound JPEG named `.png` is taken as a JPEG. A file must be its type from its first byte to its last and must not contain `<?php` with the space that opens it, or `__halt_compiler`, which refuses polyglots. No SVG in v1. The media folder serves only allowlisted static types, never runs PHP, and sends `X-Content-Type-Options: nosniff`. A PDF goes out with `Content-Disposition: attachment`; sound and film play at their own address.
- **Sound, film and GIF:** MP3, M4A, WAV, MP4 and GIF are stored as they are, but for what follows. Nothing is transcoded, and the host needs no ffmpeg. A GIF gets no widths and no WebP, since GD would keep only its first picture.
  - **What is checked:** an MP3 is frame after frame between its tags, a WAV is chunks that fill the file, with one of plain samples, an MP4 is boxes that fill the file, the last of which may be an `mdat` of size 0 that runs to its end, with a track of picture or sound, and a GIF is blocks up to its trailer. A MOV is refused, since not every browser plays it, and so is a fragmented MP4, in which a browser can't seek; both messages say to save it as MP4. An MP4 without a picture track, or of the brand `M4A`, is an M4A.
  - **Codecs:** an MP4's picture must be H.264 (`avc1`, `avc3`) and its sound `mp4a`; a WAV holds whole numbers or 32-bit floats. HEVC, ALAC, Opus and compressed WAVs are refused with what to save instead, because some browsers play them and others don't. So is AV1, which Safari plays only on devices with a decoder for it (caniuse, December 2026), and VP9, which no source confirms for Safari inside an MP4.
  - **MP3s with a slip** are cleaned in place, because players skip it and the person can't mend it: what follows the last whole frame or tag is cut off, such as half a frame, a stray byte or a Lyrics3 tag, and junk between frames becomes zeros when two frames follow it. Each may be 64 KB. More is no MP3.
  - **Refusals** carry a `code` and a German sentence that says what to do (`Media\Refusal`). The CLI says in English what exactly is wrong. A file of a kind its Field doesn't take has the code `wrongKind`. Where a WAV is too large, the server's answer says to save it as MP3, as the panel does before it sends one.
  - **Location:** phones write GPS coordinates into films and recordings in several places. In an MP4 or M4A only the boxes a player needs stay, and only the tracks of picture and sound. Every other box (`udta`, `meta`, XMP in `uuid`, `free`) becomes a `free` box of zeros, and so do the samples of every other track, where iPhones, GoPros and drones record the way. Those samples must lie in an `mdat`. Which boxes stay depends on where they are, so an `mdat` inside `moov` goes. Then the file is read again: the same tracks must hold the same samples, or it is refused as damaged. The file keeps its length, so every offset in it still fits. The title, cover, chapters and embedded subtitles inside such a file go with them; subtitles belong in the template's `<track>`. In a WAV every chunk but the format and the samples becomes a `JUNK` chunk of zeros, since field recorders write the place into one. A GIF loses its comments and its XMP. What a camera burns into the picture, hides in the compressed video itself or puts between a film's samples stays, because nothing in the file says it is there. So do an MP3's tags.
- **Range requests:** Apache answers them for these files, on the webspace and for the Export, and `leporello serve` does too. Safari plays nothing without them.

### Image pipeline

From fu-305d6f34:

- **Master:** 3200 px on the long edge. The browser shrinks each photo before upload, fixes EXIF orientation and converts to sRGB. The original is not kept.
- **On the server, in the upload request, one image per request,** and one request at a time (`storage/state/upload.lock`), whoever sends them: decoding a 3200 px photo takes about 140 MB outside PHP's limit, and the next photo is there already while the last is resized. Two at once would halve the wait and double that memory, which a cheap host may not have.
  1. Read the pixel size from the file header and refuse anything over the host's pixel budget before decoding. PHP's `memory_limit` cannot see GD or ImageMagick memory, so this check is the guard. The budget is `max_MP = (memory_limit_MB − 40) / 4.5`, counting a progressive JPEG at 1.4× its pixels.
  2. Resize with GD first. Use Imagick when GD is missing or the image is over GD's budget, for example from the CLI or MCP, which skip the browser step. Imagick always gets the `jpeg:size` hint, applies `autoOrient()`, and runs its output through `stripImage()`.
  3. Write widths 240, 480, 960, 1600 and 2400, never wider than the master, as WebP q80, and one JPEG q82 of 960 px. Where `imagetypes()` lacks WebP, write every width as JPEG. Serve them through `<picture>` and `srcset`.
  4. Otherwise refuse with "image too large for this host, max N MP".
- **The stored master is re-encoded:** upright, at most 3200 px, stripped, JPEG q90 (a PNG stays PNG to keep transparency), and named by the hash of its own bytes. Derived files are named `<hash>-<width>.<ext>`, and the `.htaccess` media rule allows exactly those names. The width list is capped at the master's width and includes the master's own width.
- **Templates** render an image value with `$value->img($sizes, $alt)`, which returns a `<picture>` with WebP and fallback `srcset`s and the alt text in the page's language, or nothing when there is no file. `class`, `loading` and `fetchpriority` are named arguments for the `<img>`. It loads lazily unless `loading` says otherwise or `fetchpriority` is `high`. The `<picture>` is `display: contents`, so flex and grid rules reach the `<img>`. That is the first rule of the bundle, `:where(picture[data-leporello-bild])`, which any selector of the Site's wins over; up to 0.1.0 it was a `style` attribute, which only `!important` did. So a Site whose reset names `picture` now gets the box that rule asks for. An image Field can `->requireAlt()`; `check` and Publish enforce it.
- **Shapes:** `->crops(Crop::make('karte', 'Karte', 3, 2)->onPhones('Karte am Handy', 1, 1))` on the Site declares each shape the design cuts photos to, and `img($sizes, crop: \Site\Crop::Karte)` cuts to it. The build writes the CSS, `:where(img[data-crop="karte"])` with `aspect-ratio` and `object-fit: cover`, which any selector of the Site's wins over, and the dump tells the panel. So the proportions stand in one place, and the panel shows every shape beside a photo.
  - **The point reaches every image** that `img()` prints, with or without a crop, as `object-position` in its `style`. A Site that cuts with its own `object-fit` keeps to it without any change; only the panel can't show its shapes until they are declared. `$bild->position()` gives it to a `background-position`.
  - **No cut files.** Each width holds the whole photo and CSS cuts it, so the point works for whichever width the browser picks, a new point needs no new files, and nothing resizes later.
- **Privacy:** EXIF and GPS are always stripped.
- **Each width is there once.** Up to 0.1.0 every width was written as JPEG and as WebP, and the JPEGs took 41 % of a library's space, for browsers hardly anyone has. Now a browser without WebP gets the JPEG of 960 px, or the master when that is no wider; a PNG has a PNG there. A WebP master can't stand in, so a small one has a JPEG of its own width. The `<img>` names that file and not the master, so that the Export doesn't have to hold the masters. A link preview needs a JPEG or PNG and gets the master, through `$page->bild->url()->absolute()`. 240 px is for portraits and logos: 80 px on a screen with three pixels to one. Measured with 900 photos of 332 MB: 738 MB became 466 MB, of which the masters are 379 MB.
- **A width is not made on its first use.** It would save the widths no page shows, but a visitor's request would resize, the Export has no PHP to do it, and the widths that are left take 19 % of a library.
- **A library from before** goes on as it is: a page names the widths that are there, whatever they are. `leporello media:resize` gives every version of every image the widths of this release, from its master, and deletes the JPEGs that a WebP file of the same width makes needless. The cached Pages that show the image go first, since they name its widths. It answers `{written, deleted, freedBytes, refused: [{media, error}]}`, can run again, and resizes without the Site lock. It takes about as long as importing the photos did, so it runs in the Site's repository, or over SSH on the webspace, and no Deploy or request starts it. 0.1.0 shows a library without the JPEGs too, after a rollback: it names the widths it finds, and the master where there is no JPEG.
- **No AVIF in v1.** It costs 4 to 5 times WebP's CPU, and its files were not smaller.
- **No resizing on visitor requests.** Anonymous on-demand resizing is the Grav DoS class.
- **Upload size:** at least 10 MB per request for an image, whose real cap is the pixel budget. A film is sent in one request too: chunked uploads are left out, so what the host caps stays the limit.
- **Uploads as built:** the panel sends the shrunk file as the raw body of `PUT /panel/api/media`, with its name URI-encoded in `X-Leporello-File-Name`, behind a full login and the CSRF header. PUT, because PHP checks a POST body against `post_max_size` (8 MB by default) before `.user.ini` can raise it, and PHP doesn't check PUT bodies; a host's `LimitRequestBody` or a firewall rule on methods still applies. The body may be 16 MiB for an image or a PDF and 128 MiB for sound or film. The server copies it from `php://input`, which PHP keeps in a temp file, to a temp file of the Site's own, checks it there and renames it into `media/`, so a film is never in memory whole. While that runs, the host's disk holds it twice. The CLI's `media:import` has no limit of its own. `GET /panel/api/media` answers `maxBytes` by kind, the smaller of these limits and what the doctor's `upload` check found, and the panel names it in the library and at a file Field and refuses a larger file before it sends any of it. PHP can't read a web server's cap, so until the doctor ran the panel names Leporello's own limits, and a host's 413 is worded when it comes. For a WAV the panel says that an MP3 is about ten times smaller, once it has more than 20 MB or is too large. The browser sends a GIF, a PDF, sound and film as they are, told apart by their first bytes. The answer is 201 `{media: {id, type, url, thumbnail, title, alt}}`, 200 with `known: true` for a file the library has, 400 `cutShort` when fewer bytes came than `Content-Length` says, since a cut-off MP3 would pass as a shorter one, or 413 `tooBig`, 422 `imageTooLarge` with `maxMp`, 422 with the refusal's code, or 400 for a bad name. The file goes live through the same import as `media:import`, at once or with the others of its upload (Media library), titled by its file name. Image Fields upload or pick from the library. The admin's Server screen (`#/server`) shows the Site's warnings, the doctor's findings with "Jetzt prüfen", and the pixel budget in megapixels; editors don't see it. A PDF uploaded in the panel gets its text read after its version is live; if PHP runs out of memory, the upload stays live and the answer is still `201 {…, text: false}`, sent from the shutdown with an explicit status line.

### Site design

From fu-bfcbad29 (direction C, Schema tokens):

- **`leporello build`** writes the Schema dump, the typed classes and the tokens stylesheet, and bundles the CSS with hashed file names. CSS is built in CI, never on the host.
- **Plain CSS:** one file next to each Section template, scoped to that Section. Selectors start with the Section type's class. Variants are styled through `[data-variant="…"]` and Tones through `[data-tone="…"]`, which set the six colour roles as custom properties.
- **A Section that takes the Page's Tone leaves the background to the Page,** so a gradient the Page's own style paints shows behind it. The tokens stylesheet takes the background away where an element around the Section has the same `data-tone` and no other Tone lies between the two. That element may be the `<body>` or one inside it, as where header and footer keep a Tone of their own. Without one, or with an element or a Section in another Tone between them, it paints as before, or its text would stand on the wrong colour. A Section with Tones of its own always paints, also the Page's: someone chose it as the background. The rule weighs as much as `[data-tone]`, so a `background` in the Section's own stylesheet wins. An element between the two that has a background and no Tone shows too. The design checks stay as they are: they hold a Tone's text to that Tone's `bg`, and can't see what else a Page paints.
- **The build fails on:**
  - any Tone colour pair below WCAG AA, with a suggested fix
  - a Variant without styles, or styles for a Variant the Schema does not declare
  - a selector that reaches outside its Section, also one that steps from the Section to its neighbour, such as `.hero + .text`, nested or not. Siblings inside the Section and a neighbour of the same Section type (`.hero + .hero`) are fine.
  - a hard-coded colour literal
  - text in a named colour on another or on a gradient below WCAG AA, where one rule sets both
- **Named colours** are custom properties on `:root` in the tokens stylesheet, so every stylesheet has `var(--blau)`. A colour literal stays refused, and the fix names the nearest of them. A name can't be one of the six roles.
- **What the contrast check sees of them:** a rule that sets `color` and `background` or `background-color`, each to one `var(--name)`, needs 4.5:1. On a gradient every stop needs it, and so does what lies between two stops, since red to green gets darker on the way, with the text lighter than all stops or darker than all, because between a lighter and a darker stop some place is as bright as the text.
- **What it can't see:** a pair whose halves stand in two rules, or where one is inherited; a Tone's role beside a named colour; a picture, a colour with transparency or `color-mix()`; a `style` in a template and what a client picks in a colour Field; and how large the text is, so large text gets no 3:1.
- **The panel reads each Tone's swatches** from the dump.
- **Self-hosted fonts.** No request to Google Fonts.
- **The bundle's order:** the tokens, `site/theme.css`, the parts by name, the Section types in Kit order. The tokens go first because `[data-tone]` sets a background with the weight of one class: after the theme, it won over `.knopf { background: … }` on the same element. The contrast check knows only the Tones, so an element with `data-tone` gets other colours through another Tone, not through such a rule.
- **A part's CSS** is optional, and its selectors are held to `.<name>` as a Section type's are to its class. A part's stylesheet can't have the name of a Section type.
- **Assets:** `build` copies every file of `assets/` that ends in `svg`, `png`, `jpg`, `webp`, `woff2` or `woff`, used or not: the pictures and fonts a browser shows. An SVG may hold a script, unlike an upload, because it is the Site's own code. PDFs and photos a client may replace belong in the media library.
- **Scripts** are copied as they are, without a bundler or a minifier. The build refuses a static `import` or `export … from`, because the file it names has another name in `build/assets/`. It leaves every `import(…)` alone: a wrong refusal would leave a developer no way to build.
- **As built:** plain PHP bundles and checks the CSS, so no Node runs anywhere. `build` writes `build/tokens.css`, `build/assets/site.<16 hex>.css` (named by the hash of its bytes, stable across builds), each file a `url()` names as `<stem>.<16 hex>.<ext>`, each script and each file of `assets/` under names of the same form, `build/assets.php` with the functions that know them, and `build/stylesheet.html` with the `<link>`; it deletes stale assets. The layout gets that `<link>` as `$stylesheet`. Each Section type has `site/sections/<type>.css`, the theme is `site/theme.css`. The build also refuses `@import`, a `url()` to another host or a missing file, and unbalanced braces. A design problem is `{file, line, message, fix}`. `/assets/` is served by PHP with `immutable` caching and `nosniff`.

### Starter Site

- **Backstube Möwe,** with the layout above and 10 Section types: hero, oeffnungszeiten, aktuelles, karte, kontakt, zitat, bildreihe, text, bild and faq. Templates include home and termin. Its name, phone number and address are Site Fields.
- **A Kit preview page** renders every Section type in every Variant and Tone, for review and for agents' screenshots at 390 and 1440 px.
- **The hero has a required alt text Field.**
- **The crust colour is `#b46029`,** because `#b5602a` fails AA at 4.4955:1.
- **One real custom Field type** proves the custom-type contract.
- **Part 2 as built:** all 10 Section types have samples and render in the Kit in every Variant and both Tones. The custom Field type is `zeitraum` (`{von, bis}`, each a `YYYY-MM-DD` day, the end not before the start), used by aktuelles items and the termin Template; it renders as "24.–26. Dezember 2026", and an item leaves the Page after its last day. A `FieldType` prints through `render(fn ($value, $lang): string)`: plain text that Leporello escapes, in the language being rendered; a type without a render helper fails the render check with a message naming the fix. Templates get a typed `Site\<Type>Value` class from the shape. Custom Fields aren't translatable and aren't indexed for search. A listed `termine/` Page uses the new `seite` Template, and `check` flags a sample that names a media file missing from the library. The `termine` type lists upcoming event Pages, `aktuelles` lists news Pages of the `neuigkeit` Template, and `zeitraum` now serves `oeffnungszeiten`. An event stays listed through its last day.
- **AGENTS.md** tells agents how to work on the Site with `check` and `build`.
- **A calendar and paged news:** the Page `termine` has a Template of its own with a Feed, `/termine.ics`, and a link to subscribe to it. The Section `aktuelles` pages its list, 10 at a time on a Page of the Template `seite`, and shows all of it, or `anzahl`, on the home Page.
- **The head of a Page:** the part `metadaten` prints the description, the canonical link and Open Graph from what the Page has: its `kurztext` or its hero's text, its URL and its first picture. What is empty is left out.
- **As built:** the Starter Site lives in this repository under `starter/`, a complete client Site requiring `leporello/cms` through a path repository. Every Section type has `site/sections/<type>.sample.json`, its sample Content (list items with `it_` IDs, empty values `null`); `check` validates the samples under `content` and renders the Kit under `render`, so a Section type no Page uses yet is still checked. The Kit preview is `/panel/kit/`: its own document with `$stylesheet`, for logged-in people only (401 otherwise), `noindex` and `no-store`. The hero's required alt text is the image's own, through `requireAlt()`, so it stays translatable in the media library.

- **`leporello new <folder>`** writes the smallest Site that builds, passes `check` and opens in the panel: one Template, one Section type, one Tone, one home Page, `format.json`, a `composer.json` that names the GitHub repository, and a short AGENTS.md. It is not a copy of the starter, because each Site that moved here brought its own design, and a copy starts with a bakery's Pages, media and history to delete. The starter stays the reference to copy Section types from, and its AGENTS.md, the full guide, ships in the package.
  - The Change log starts empty: nothing has changed yet, and an importer may still replace the home Page. `adopt --all` before the first Deploy starts the history.
  - It refuses a folder that has a `site/` or a `content/`. Any other file that is there stays, such as the `composer.json` that installed it. A run that fails takes back what it wrote.
- **Uploads in the panel:** every upload goes through one queue, which sends one file at a time, the next as soon as the server has all of the last: at most one is resized and one waits for its turn, so an upload never holds more than two of the host's PHP processes. Ten 12-megapixel photos took 28 s instead of 38 s on a line that costs nothing, and four took 19 s instead of 27 s at 10 Mbit/s; what is left is the resizing. The queue belongs to the panel, not to a screen, so it goes on while the person works elsewhere, and a small sign in the bar says how many files are left and leads to the library. Each file has its own row where it was chosen, and all of them have one in the library: waiting, shrinking, percent sent, storing, done or refused with the reason. "Abbrechen" takes a file off until the server has all of it. A broken connection says so and offers to try again, and neither it nor a refusal stops the files after it. Closing the tab asks first while files are left. When the session ends, by logging out too, so does the queue, and after the same person's next login in that tab the panel names the files that never went up and those in the library that no list or Field has yet. It says so only once it knows: a file that was refused with the session's end, or never sent, is not up; of one whose answer it never got it asks the server first (`media/received`), again every 5 seconds until it hears. A new version of a file that was not taken over is named as that, wherever its bytes are. A file for an image or a file Field that is done after the person left its Page, or after they picked another, stays in the library, and the panel says so.
- **Several files at once:** the library takes several files by its button or dropped on the window. One file opens when it is done, so its description comes next; several stay in the list, which leads to each. A list whose entries hold an image or a file Field has "Mehrere hinzufügen", which makes an entry per file in the order chosen and fills the entry's first such Field. A file sent again later still takes its place in that order. A file that is done while its Page is not open waits, and goes into the list when the Page opens again; the sign in the bar names that Page and leads to it. While files for the open Page's lists are on their way, the bar says "Noch 3 Dateien unterwegs" where it says "Gespeichert" otherwise, so nobody publishes a list with holes unawares. All entries of one choice are one undo step, whatever the person edits in between, also after the Page was left and opened again. Taking that step back stops the files that are still to come, and the panel says how many; those on the server already stay in the library. What went live is no part of the step.

### CLI

- **One `leporello` command** with these subcommands, each with JSON output an agent can read:
  - `check`: builds the dump and typed classes, checks the Schema's rules (unique names, existing Tones and Variants, valid presets), runs PHPStan on templates, validates every Page against the dump, renders every Page, and each Template as a new Page, as a smoke test, and reports drift between `page.json` and the log.
  - `build`: the Schema dump, typed classes, tokens stylesheet and CSS bundle, with the design checks. It writes `build/schema.json`, `build/classes.php`, `build/assets.php` and `build/phpstan.neon`, and writes nothing while the Schema has problems. A release ships `build/`, because the Renderer loads the typed classes.
  - **`check` output** is JSON with the keys `config`, `schema`, `phpstan`, `content`, `drift`, `render`, `clockReads`, `pending`, `redirects` (only with a `site/redirects.php`) and `stale`, in that order. `render` renders every Page, drafts and English included, as a smoke test and names the Page and Section of each failure. It also renders each Template once as the panel previews a Page nobody has filled in yet: Fields with a default hold it, the others are empty, and no URL serves it. A failure there names `site/templates/<template>.php` and starts with "on a new Page". A `once()` Template whose Page exists is left out, since nobody can create another. `deploy` refuses what `render` lists, this included. While the config or the Schema has problems, only `config` and `schema` are printed, because the other checks need a sound Schema. A `page.json` or a folder of `content/` the host fails to read stops it the same way: `content` names it, and nothing else is checked. A Schema problem is `{path, message}` with paths like `templates/termin/title`. Without PHPStan installed, `check` reports a `phpstan` problem rather than passing, so client Sites carry `phpstan/phpstan` as a dev dependency.
  - **Typed classes** live in the namespace `Site`: `TerminPage`, `HeroSection`, `HinweisEmbed`, `…ZeitenItem`, and enums (`Tone`, `HeroSectionVariant`, `…KategorieOption`) with `label()`. A Section's `$tone` is narrowed to the Tones its type accepts. Text-like Fields are `Text`, rich text is `RichText`, links are `Link`, images are `Image`, dates are `Date`, number is `int|float|null`, toggle is `bool`, select is a nullable enum, lists and sections are `list<…>`, and a custom type has a class of its own. Each Field of a Template is an interface as well, `HasKurztext`, on the class of every Template that has it, so a part reads a Field that several Templates share without naming them. Its type is that of any of them. The Schema declares nothing for it.
  - **Names:** Templates, Section types, Embeds, Tones, Variants and options are lower-case letters and digits joined by single hyphens. Field names are letters and digits starting with a lower-case letter. A Section can't have a Field named `id`, `variant` or `tone`, nor a list item one named `id`.
  - `serve [<port>]`: the Site in the repository on PHP's built-in server at `http://localhost:8000`, for whoever builds it. `.leporello/` stands in for the webspace and links to the repository's `content/` and `media/`, so an edit in the panel changes the repository's files. It prints the Site's address and a link, new on every start, that opens the panel as an admin without a password or second factor. A change to `site/` or `assets/` is built before the next answer, and a build problem shows in its place.
  - `schema:diff`: what a Schema change does to Content: orphaned Fields, missing required values and Translations that would go stale.
  - `publish`: Publish a pending Change set.
  - `due`: publish every approved Change set whose `publishAt` has passed, scheduled reverts included, earliest first, and report the next wake-up time. The wake-up, the cron tick and the Fleet ping all call this.
  - `export`: render every Page to static files, rebuild the search index, and write the next wake-up into the Export's manifest. It builds `public.part/` and swaps it in for `public/`: every live Page in each of its languages as `<url>index.html`, `sitemap.xml`, the current version and listed widths of each image the HTML names, `build/assets/` as `public/assets/`, `404.html` and `410.html` per language (chosen by `ErrorDocument` on `^/en/`), and the webspace's headers in `.htaccess`. The manifest `public/.export.json` is `{wakeUp, zone, pages, redirects}`, the wake-up in RFC 3339 on Apache's wall clock (`cache/.zone`, else UTC); an overdue `publishAt` stays the wake-up so CI exports now. A Page linking to a PHP-only path (`/panel`, `/_leporello/`, `/mcp`, OAuth) fails the Export and keeps the last one. `assets` is a reserved slug.
  - `new <folder>`: start a Site (see Starter Site).
  - `adopt`: record drift as a Change set by `sync`. `adopt --all` also records every Page, Page's place and media file the log doesn't know, and answers with how many `pages` and `media` the set holds (see Change sets and the Change log).
  - `translations:stamp`: give each Translation an import wrote as `{value}` alone its `source` (see Translations). The answer is `{stamped: {<file>: <count>}, left: [{file, lang, field, message}]}`.
  - `migrate`: run content format steps up or down.
  - `redact`: rewrite matching values in old entries, purge media bytes and erase every copy on the webspace for an erasure request; name the copies out of its reach.
  - `deploy`, `preflight`, `rollback` and `pull`: see Releases and deploy.
- **The first admin** is created from the CLI with a one-time setup secret.

### Users, roles and login

From fu-9b978ae6:

- **Roles:** `admin` (the agency: users, settings, everyone's tokens), `editor` (the client: edits Content, publishes, and manages their own tokens) and the Assistant token.
- **Login:** a password, plus an optional passkey (WebAuthn). Admins must use a second factor: a passkey or TOTP. One 2FA gate, with no privilege before the second factor.
  - A session has a `stage`: `full` (7 days), `secondFactor` or `enrol` (30 minutes each). Every route answers 403 with the stage as `code` unless it names that stage. `Users\SecondFactor` is the one gate; the panel login, the password link and the OAuth consent screen all pass it.
  - Passkeys use `lbuchs/webauthn` (needs ext-openssl). The RP ID is the configured host the browser's origin names, never the `Host` header. A passkey login with user verification is a full login for anyone, admins included. A challenge lasts 5 minutes and works once. It carries its end and an HMAC with the Site's own key over it, its purpose and its account, so asking for one stores nothing and a flood locks no one out; `storage/challenges/` holds only the used ones until they run out.
  - TOTP is Leporello's own RFC 6238: ±1 step, a used code never again, constant-time comparison, its own throttle. The secret is shown once at enrolment and never in an API answer afterwards; it sits in the account file in `storage/`. Editors may opt in. An admin can't remove their last second factor.
  - The doctor's first run in the panel needs only the password; every later run needs a full login. A first Deploy runs it with its deploy token.
- **Accounts:** files outside the web root, or in a directory the web root denies. Passwords are 12 to 72 bytes and hashed with `password_hash`: Argon2id at OWASP's setting (19 MiB, 2 passes, which cheap shared hosts can afford) where available, bcrypt cost 12 otherwise. Every failure gets the same response and timing, with a dummy hash for unknown users. Identifiers are normalized before counting. No email or display name is ever used as a file name.
- **Accounts** are created by an admin in the panel, editors and admins alike (`POST accounts {email, role?, name?}`). A new account is `invited` with no password, and the admin hands over a one-time link `/panel/#/willkommen/<token>`. The token lives in the URL fragment so it never reaches a request line or log; the account stores only its SHA-256 and an expiry 72 hours out. Using it sets the password, logs in and ends other sessions; a newer link, expiry or disabling voids it, and `POST accounts/<us_>/link` issues a fresh one. For someone who has a password, that is "Passwort zurücksetzen": the old password and its sessions go on until the link is used, so a reset nobody needed locks no one out. Disabling an account ends its sessions at once and blocks its Assistant tokens (blocked, not revoked); enabling restores neither old sessions nor anything else. An admin can't disable their own account.
- **The sheet:** a link comes as a sheet to print or a link to copy, because a Site need not send mail. It names the Site and the person, has three steps, the link as a QR code, the address for a computer and how long it is valid. The link is on the screen this once. The browser draws the QR code itself, so the token reaches no other service.
- **Reading a link:** `POST password/link {token}` answers `{name, email}` for an open link, and one 404 for every other. The page a link opens greets its person, names the Site, and says at once when the link no longer works. The token is in the body, never in the address, and reading uses nothing up. Whoever holds the token can set the password anyway, so the name and address give them nothing more.
- **A lost phone:** another admin lets the person back in with `POST accounts/<us_>/recover`. Before, only someone with access to the server's files could help an admin whose last second factor was gone.
  - The password, the second factors, every session and every OAuth connection go at once, and the account is `invited` again. The one-time link in the answer is the only way in. If the factors alone went, whoever knows the password could enrol a factor of their own before the person does. The lost phone may also still be logged in. The person's own Assistant tokens rest until the link is used, as they do while an account is disabled.
  - The link leads to a new password, and an admin then enrolls a second factor before anything else. The rule that nothing comes before the second factor has no exception here.
  - The caller proves again who they are, with password and code or with a passkey, on the login's throttle. A panel left open is therefore not enough to take over a colleague's account.
  - An admin can already create admins, so recovery gives no new privilege. What it could give is another person's name in the history. So the account keeps who recovered it and when (`recovered {at, by}`), and every admin sees that in the Team list.
  - Nobody recovers their own account, so an admin still can't remove their last second factor. A disabled account is not recovered either. Setting the first password clears second factors once more, for one that a request already under way added.
- **Names:** an account may have a `name`, what its person wants to be called, of at most 80 characters in one line. The link of an invitation asks for it beside the first password (`POST password {token, password, name?}`), and "Dein Name" under "Team und Zugang" changes it (`PUT account/name {name}`, empty for none). Every answer with an account carries `name`, which may be `null`, and `displayName`, what to show: the name, or else the part of the address before the @. Colleagues see each other by `displayName` wherever a person shows, in the history and beside a scheduled change. Only an admin sees the addresses.
- **Sessions:** own random-ID session files, stored under the hash of their ID, valid 7 days from login. The cookie `leporello_session` is Secure, HttpOnly and SameSite=Lax, scoped to `/panel/` so public pages stay cookie-free and cacheable. The ID rotates on login. Changing a password, disabling an account and logging out revoke sessions, which deletes their files. A session that ran out stays on file for 90 days, as long as an untouched draft, and so does its cookie: every 401 to that ID then carries the `code` `sessionRanOut`. The panel needs to know which of the two happened (see Undo), and the browser's clock can't say. Only a request with the ID itself learns it; without one, or with an ID that was ended or never was, the 401 says nothing more.
- **CSRF:** a per-session token in the `X-Leporello-Csrf` header on every JSON API write. Login accepts only `application/json`.
- **First admin:** `leporello setup:secret` mints the one-time setup secret (it refuses once an admin exists), and `leporello user:create --admin <email>` reads the secret and the password from environment variables, never from arguments, because other users on a shared host can read a process's arguments.
- **Throttling:** counters per account and per IP, kept in files. The client IP comes only from a trusted-proxy list that is empty by default: walking `X-Forwarded-For` from its end, the first address that isn't a trusted proxy is the client. A trusted proxy's `X-Forwarded-Proto: https` makes the origin https; anyone else's is ignored.
- **Password reset:** a single-use link that expires after 30 minutes, stored hashed. It is built from the configured base URL (the first host in `site/config.php`), never from the `Host` header, and sent over the form-mail SMTP. `POST /panel/api/password/reset {email}` answers 202 with no body whatever the address, and sends the mail after the answer where PHP-FPM allows it, so a known address answers as fast as an unknown one. Only an active account gets a link, and only once `smtp` is configured. `GET password/reset` answers `{mail}`, whether the Site has a mailbox at all, which says nothing about any account. Without one the panel's "Passwort vergessen" offers no mail and says to ask whoever looks after the accounts, naming nobody. The mailed link is kept beside the link an admin made, so asking never voids that one or an invite. It has its own throttle (5 per 15 minutes per address and per IP). The link opens `#/neues-passwort/<token>`. `POST password/change {current, password}` needs a session and CSRF and returns a fresh one. Every password change ends the account's other sessions and its OAuth refresh tokens; disabling an account blocks refresh without spending the token.
- **The Site's config file** is `site/config.php` returning an array, denied over HTTP like the rest of the release: `hosts` (the first is the canonical origin), `zone`, `smtp` (`host`, `port`, `user`, `from`, `encryption` `tls` or `starttls`; unencrypted SMTP is refused), `indexNow` (see Search), `trustedProxies` and `limits` (`mailsPerHour`, default 50). A misspelt key, or a password under `smtp`, is a `config` problem. The SMTP password lives in `storage/smtp.json` (0600), written by `leporello smtp:password` from `LEPORELLO_SMTP_PASSWORD`. Mail goes through Leporello's own small SMTP client: TLS always, certificate checked against the mailbox host, AUTH only after TLS.
- **Tokens:** shown once, stored hashed, sent only in a header, revocable, with last-used tracking. No wildcard CORS. Every comparison uses `hash_equals`. The API never returns hashes, reset tokens or 2FA secrets.

### Panel JSON API

- **Validates every write against the Schema dump** on the server.
- **Takes no path from the client.** Resources are identified by IDs and slugs that match one strict pattern. Paths are built from server-held IDs, then the real path is checked to sit under the data root.
- **Sends CORS only for the panel's own origin:** the Site's allowed hosts over `https://`, with no port.
- **Routes** under `/panel/api/`: `GET schema`, `GET pages` (`{id, path, template, status, title, date?, entry?, sections, urls}` each, `date` only on a Page whose Template lists it by one, `entry` only on a Page of an Area, `urls` by language and empty while visitors can't see the Page; the Page of the Site Fields comes apart, as `site`, with the home Page's `urls`), `GET pages/<id>` (`{path, page, changeSet}`), `PUT pages/<id>/change-set` with `{changeSet, rev, changes: [{field, lang?, before, after}]}`, `POST pages/<id>/change-set/publish` with `{changeSet, rev}`, and `POST pages/order`. Request bodies are limited to 2 MiB, because a long article's autosave runs to hundreds of KiB and holds the article before and after.
- **The order of Pages** has no draft: `POST pages/order {under, pages}` puts it online at once, for editors and admins. `under` is the folder, `null` for the top, and `pages` every live Page in it but the home Page and those listed by a date, in the new order. The server numbers as many of them from the start as it takes until the rest follow in the order of their folder names, and those get no `sort`, so moving a Page near the top of a long folder writes a few files. It publishes one Change set with the `$sort` changes that takes (`{result: "live", id, seq}`), or none (`{result: "unchanged"}`). When the folder holds other Pages by then, nothing changes: 409 `otherPages` with `pages`, those there now. "Rückgängig" is `POST pages/<id>/revert {id}` through any Page. When the folder got another order since, that one stays: 409 `orderMoved`, and no conflict is left to resolve. An order in the schedule is no draft to take back (409 `orderedPages`). `GET pages` lists the Pages in order, the ones the editor creates where they will go live.
- **What the lists and the start page show** comes with `GET pages`, so opening one asks for nothing more. `entry` is `{chosen?, until?, thumbnail?}`: the options the Page chose in the Field its Area is filtered by, the last day any of its dates names when its Area looks ahead, and its first image. `drafts` lists everyone's drafts, the one saved last first, as `{record, title, by, mine, changes, days, created?}`, where `created` is the Template of a Page the draft creates: only its author can open that one, so for anyone else it is a line without a link. `today` is the day on the Site's clock.
- **Who changed what last,** across the Site: `GET history?limit=20` (100 at most) lists the Change log's entries, the newest first, as `{history: [{record, kind, title, who: {id, name}, at, what, deleted?}]}`.
  - `record` is the Page or media file and `kind` is `page`, `site` (the Site Fields), `image`, `pdf`, `audio` or `video`. An entry about several, such as the files of one upload, an order of Pages or more than 3 Pages, has `record: null` and the `kind` `several`. `deleted` says that the record is not on the Site now, so nothing opens it.
  - `who` is the person who published it or took an Assistant's Proposal, whose `what` then ends in "(mit Assistent)". What the schedule ends by itself is by "Zeitplan", and what the CLI or `adopt` did by "Technik", both without an ID.
  - `at` is in UTC. `what` is one short German phrase by the labels of the Schema, "Titel und Raum geändert" or "2 Fotos in „Galerie“ hinzugefügt", and never holds a value, so nothing a `redact` erased can show in it.
  - Content format steps, adoptions (`ad_`) and the records of a `redact` are nobody's change and are left out, and so is a Page or file that `adopt` took into the log whole. A hand edit of single Fields that `adopt` recorded is there, since visitors see it.
  - It reads as many entries as it lists, so the length of the log doesn't matter.
- **The versions of a record** (Verlauf): `GET pages|media/<id>/history?before=<seq>` lists the entries that changed it, 30 at a time and the newest first, as `{versions: [{seq, who, at, what}], more, newest}`. A version is what the record held after that entry. Where the oldest entry left doesn't create the record, one more version with the `seq` 0 and nobody's name stands for what was there before it.
  - `GET …/history/<seq>` gives what it held, `{page, gone, address, status}` for a Page and `{record, kept, url?}` for a file. It works backwards from the record as it is now, each entry giving its `before` back, and takes a Page from before a content format step through the step. What it shows of a file that is gone is left out, and `gone` names each Page and file it mentions that is deleted. `address` and `status` say that these were others.
  - An entry that removes a Section doesn't say where it stood. The nearest older entry that says the whole order does, such as an adoption, with what came and went since. Without one, the Section comes last.
  - `GET pages/<id>/history/<seq>/preview` renders it, with the files it showed while their bytes are kept.
  - **Pictures no visitor gets,** such as those of a deleted file, have an address that needs a session, `GET media/<id>/file?name=<stored name>`, answered `private, no-store` and with ranges. The web server refuses such a file under `/media/`, so the trash, the preview of a version and a file's versions name this one (`Library::forPanel()`).
  - **Bringing one back changes the draft alone,** as one undo step in the panel, on top of the live values the panel shows. So a colleague's Publish in between is a conflict as with any edit, and "Schritt zurück" gives the draft from before back. Address, visibility and place stay as they are online: whoever wants a text back doesn't expect the Page to move.
  - `storage/state/history.json` holds the entries of each record by seq and which records are deleted, and never a value. It catches up from the log when someone asks. A `redact` deletes it. Measured with 5,000 entries on 326 Pages, 200 MB of log: 3.5 s to build it the first time, then 10 ms for a list and 170 ms for a Page's oldest version.
- **The trash** (Papierkorb): `GET trash` lists the deleted Pages and files, the last one deleted first, 300 at most, as `{trash: [{record, kind, title, who, at, path?, below?, thumbnail}]}`. One stays as long as the log holds the entry that deleted it, and a file as long as its bytes are kept. Nothing takes it away by itself: only `prune` and `redact` do, so the panel names no number of days.
  - `POST trash/<id> {way?, below?}` brings it back at once, byte for byte and at its old address, by a Change set that `reverts` the one that deleted it. A Page brings the deleted files it shows along, and with `below` the deleted Pages below it. A file brings the list entries along that went with it (Media library, "Files in one press"), and with `below` the files deleted in the same press.
  - When it can't, the answer is 409 `{code, error, offers: [{way, name?, path?}]}` and nothing changed: `noParent` offers to bring the Page above along (`above`), its new place when it moved (`moved`), or the top (`top`); `taken` offers a free address (`address`); `incomplete`, such as a required photo that is gone for good, offers the person's draft (`draft`). `template` and `once` offer nothing.
  - **"Endgültig löschen,"** for admins: `DELETE trash/<id>` erases one as `redact` does, with `$page` or `$media` for the Field, which the CLI takes for a deleted record too. Every value goes from every entry of the log, a file's bytes go, and so does every copy on the webspace, the snapshots included. The entries stay without values, and so do a Page's addresses, since its 410 needs them. What a Page's own Fields said about a file, such as the title of a list's entry, is the Page's and stays in its history: `redact` that Field when it names someone. The panel asks once and says in one sentence what it can't reach: backups, search engines and browsers, and for a file what Pages said about it. 409 `inDraft` while someone's draft holds it. "Rückgängig" of the deletion then answers `cannot`. A run that was cut short leaves it in the trash, and the next one finishes.
- **What has no autosave:** `POST pages/<id>/offline` takes a Page off the Website at once (`{result: "live", id, seq}` or `"unchanged"`), and `POST …/change-set/discard` and `…/restore` drop a draft and bring it back. See What is online and The form. `GET` and `PUT …/change-set` and `…/resolve` carry `status`, the live one, for a Page that is live.
- **Page operations** go through the editor's editing set: `POST pages {template, path, fields}` creates a Page with those Fields and the defaults of the others (201 with the server-minted ID; on disk a `$page` and a `$path` change from `null`, later edits fold into `$page.after`). Autosave also takes `$path` (move or rename), `$status`, which on a new Page counts as changed from `listed`, `{field: "$slug", lang: "en", after}` (the server fills a missing source, since a slug never goes stale) and `$page`/`$path` set to `null` (delete; no Field edits alongside). A Page with child Pages can't be deleted. Refusals carry a `code` and a German `message` at their place: `reservedPath`, `urlClash`, `underHome`, `slug`, `template`, `taken`, `insideItself`, `noParent`, `hasChildren`, `displaced`, `wrongPlace`, `once`, `homeStatus`. A folder that holds Pages but has none of its own takes new ones as well. New Pages start `listed`, the one at `404` `unlisted`.
- **Editing Change set:** each editor has one autosaved `editing` Change set per Page on the server, with a `rev` counter. An autosave with an old `rev` is refused with 409 and the current set, and that tab reloads. What it had not saved is offered beside the newest state, never dropped and never put back unasked (see Undo). That holds after a Publish or an undo too, when the Page has no draft again, as it had when the edit was made.
  - An autosave may name in `inFlight` the changes of the one before it, while the panel has not heard whether the server took that: it is still on its way, or its answer got lost. The server takes the new one on top of either. So a tab never takes its own save for another tab's: a 409 counts only once every later save of that tab has its answer.
  - Every request that builds on a set names its ID in `changeSet` beside the `rev`: autosave, publish, schedule and resolve, for Pages and media files. Without a set, `changeSet` is `null` or left out and `rev` is 0. Each set starts at `rev` 1, so the `rev` alone would let a tab on a published draft write into the next one.
  - The panel sends the whole set every time. Each change names its `before`: the live value the person saw when they made it, for every kind of change (a Field, a Translation, a photo's description, a whole Section, an order, `$path`, `$slug`, a deletion). A Field enters the set with that `before` and keeps it, so what a colleague published since the tab read the Page is a conflict from the first autosave on. A made-up `before` puts nothing online, because Publish holds each against the live Page. A change without `before`, from a panel older than the server, is refused with 400; its edits stay in the browser and come back after a reload. A Field back at its `before` drops out, and an empty set is deleted.
  - An order of Sections that was made on other Sections than there are now is read against those: one that is gone drops out, and one a colleague added goes right after the Section it follows. So keeping one's own order keeps the colleague's Section.
  - Autosave refuses an invalid value with 422 `{problems: [{field, lang?, message}]}` and stores nothing, so the panel never autosaves a value its own Effect Schema rejects.
  - A Translation autosave sends `lang`, and `before` and `after` are the whole `{value, source}`. Publish restamps `source` when the set also changes the source value.
  - **A leftover of an update:** `page.json` keeps the value of a Field, a sub-field, an Embed or a Section type that an update removed. An autosave and Publish let it pass inside a list, a rich text or a stack while it is empty or as it is online, so whatever is around it can be edited. Anything else there is refused at its place with `unknownField`, so a tab from before the update never loses it silently. The one exception is what is wrong with the person's set on the server already: an autosave that sends the same place with the same problem keeps it, and Publish still refuses it.
  - The set lists `moved`: its Fields whose live value no longer equals their `before`, so the panel warns before Publish, and `movedBy`, the name of whoever changed the record last since the set began, or `null` when no entry says. Comparing live values also catches hand edits.
  - A set a panel Publish found conflicted stays the editor's. Publishing it again answers 409 while it is `conflicted`. The next autosave makes it `editing` again, and counts as the editor resolving it. Publish still checks every `before`.
  - Publish through the API is the CLI's Publish (`Publish::of`), and a stale `rev`, or one of another set, gets `stale`.
- **Accept** carries the hash of the Proposal the person reviewed.
- **Proposals as built:** `GET proposals`, `GET proposals/<cs_>`, `GET …/preview/<pg_>`, `POST …/accept {hash}`, `…/reject {reason?}`, `…/resolve {hash, resolutions}` (see Conflicts) and `…/preview-links`; any logged-in person decides. The hash covers the ID, format, author, creation time, note, times and every change with `before` and `after`, not the status, conflicts or approver, so a retry still matches. It is compared under the same hold of the Site lock that approves the set; a revised one answers 409 `revised` and changes nothing. A conflicted Proposal is resolved per Field, which changes its hash. One with a `publishAt` to come is checked as if it went live now. `/panel/vorschlaege/<cs_>` redirects into the panel.
- **Translations as built:** an autosave may send a Translation as `{value}`, and the server fills in `source`. Page and change-set answers carry `translations: {en: {path: state}}`, `GET pages` carries counts, and the preview takes `?lang=en`. German and English changed in one draft count as current, and "Übersetzung passt noch" settles a stale one unchanged. English whose German was emptied is stale. Removing a list item removes its Translations.

### Panel

- **Stack:** React 19 + Effect. An Effect Schema is built at runtime from the Schema dump and decodes, validates and writes the ordered JSON. State lives in Effect atoms, one per Field path. dnd-kit handles drag, with keyboard sorting and screen-reader announcements.
- **Rich text:** TipTap 3, storing ProseMirror JSON, generated per Field from its allowed nodes and marks. Restrict the Link mark to `href`. Add a paste rule so table cells don't run together. Use a link dialog, not `window.prompt`. Ship one editor. A pasted heading becomes the nearest allowed level, and a pasted spreadsheet row becomes one paragraph with cells joined by " · ". Shift+Enter breaks the line inside a paragraph, stored as `\n` in its text and printed as `<br>`. An Embed is offered for insertion only when the panel can edit all its required Fields. The editor writes the canonical ProseMirror form from MCP and keeps no undo history of its own: Mod-z steps the panel's one history.
- **Links:** one picker for link Fields and rich text starts with a search, the cursor in it, and shows where a link leads by its title, never an ID, and says when the target is gone. The Pages of the menu come first, then those a Template lists by a date, the newest first and with their year, which a name alone doesn't tell apart. Documents and photos have a tab each. There is no question what kind of link it is: a typed web address, email address or phone number is a target by itself, also for whoever goes on without pressing Enter. `TargetSearch.tsx` knows nothing of links, so a Field that names Pages can use it too. **A link to a Section** is stored as `pg_…#se_…`. The open Page's Sections have a tab of their own, "Auf dieser Seite", named as the outline names them ("Abschnitt 9: Kontakt") from the draft. On another Page the picker asks for the "Stelle auf der Seite", its start or one of its Sections as they are online. Two Sections of one type are told apart by the first text in them. `GET pages` lists each Page's Sections as `sections: [{id, type, text}]`, without hidden ones. An anchor that a Site's own templates set stays as stored. **The way to the website:** the workspace, the card's address and the message after publishing link to the public page at the address visitors use; a Page they can't see has no link and says so.
- **A list of pictures is a grid:** a list whose entries hold one image and at most two short Fields (one line of text, a link, a date, a number, a choice and the like) shows as square pictures with their titles, under "Fotos hinzufügen", which takes several at once, and "Aus den Fotos wählen", which takes several the library has. Where the image is required, no button adds an empty entry. The list decides it from its Fields, so there is no Field type for it. A picture opens to a row of its own on a click, and closes on another. It is sorted by its handle, by touch and by keyboard, and with a mouse by the picture itself. An entry's title is its first text, else the file's. Entries that lack something say "(unvollständig)" and stay closed, since many added at once may all lack a title; the bar leads to the first. 50 pictures take 17 rows of three, where they were 50 open entries with the button 10,595 px down.
- **Long lists:** with more than 8 entries, "Oben hinzufügen" and "Mehrere hinzufügen" stand above the list too.
- **Lists:** an item with more than two Fields, or with rich text or a list in it, is one line with its first text until the person opens it, selects one of its Fields on the page, or the server refuses a value in it. A new item goes to the top or the end, opens and takes the focus. Shorter items stay open.
- **IDs** for new Sections and items are minted as ULIDs, never from `Math.random`.
- **Abschnitte:** the outline rail, the page preview and the docked fields card share one selection and one undo history; the draft holds a sections Field as one value. A new Section starts in its type's first Variant and first accepted Tone, goes last and is selected when the rail adds it; a duplicate goes right after its original with new IDs for itself, its items and its Embeds, and no Translations. Below 900 px the outline is a minimap rail and the card opens under its Section. The preview is `GET /panel/api/pages/<id>/preview`: the Site's own Renderer with the editor's saved set applied by Publish's own apply code (`Publish::preview()`), each Section tagged `data-section` only there, sent `no-store`, `noindex` and with a CSP of `script-src 'none'` and `frame-ancestors 'self'`, shown in a sandboxed frame that reloads after each autosave. A Page that isn't live yet is put in the tree for its own preview (`Publish::previewAll()`), as a preview link does. A saved draft no longer reloads the frame: the panel fetches the new render and patches what differs, never the element being edited. The card switches a Section's Variant and Tone, each choice one undo step. One the Schema no longer allows selects nothing and says so, and other changes still publish. A Section that isn't on the page opens its card below the page.
- **Shipped prebuilt** inside each package release. The host never runs Node. Vite builds `panel/dist/`, which `Http\PanelBundle` serves under `/panel/`; Bun installs the JS dependencies, which Nix fetches with one hash on every platform. The panel routes by URL hash (`#/seiten/<pg_id>`), so the Site serves one `index.html`. Its font, Instrument Sans, ships inside the bundle.
- **Undo labels:** "Schritt zurück" steps back before Publish; "Rückgängig" is the undo after Publish. Its button says how much it takes back, by the count the bar showed before: "3 Änderungen rückgängig machen".
- **Three Surfaces of one screen:** Formular is the fields card, Auf der Seite is the page canvas, Abschnitte is the outline rail. Clients get all three.
- **The frame,** as Hauke approved its prototype on 28 Dec ("start page Desk, yes, build it"): someone who has never seen the panel starts from a task or a list, never from a tree of Pages.
  - **The rail** holds every place in the panel by icon and word: the search, Start, the Areas in the Schema's order with how many they hold (one that looks ahead counts what is to come), Seiten, Dokumente, Fotos, the Site Fields, and Anfragen when the Site has a form. At its foot are "Website ansehen", "Team und Zugang" (for an editor "Dein Zugang") with everything about people and settings, and "Abmelden". What is scheduled and what an Assistant proposes shows there only while there is some. While a record is open in a window under 1280 px, the rail keeps the icons alone, each with its name for a pointer and a screen reader.
  - **The Site's name and mark** stand at its top, not Leporello's. They come from what the home page tells every browser: its `<link rel="icon">` and its `og:site_name`, or else the home Page's title up to a dash. So no Site gives them twice.
  - **Start** has the tasks as large buttons: each Area's own, "Etwas auf der Website ändern", which opens the website, and "Dokument austauschen" when the library holds a PDF. Below are "Noch nicht online", with everyone's drafts, what is scheduled and what is proposed, each with whose it is, "Zuletzt geändert" (`GET history`), and the next events. A Site without Areas has "Startseite ändern" and its Site Fields as tasks and its Pages in the place of the drafts, so a business with one page never looks like a school.
  - **An Area** is a list of its Pages with their first photo, or their day when it looks ahead, the title, the date, the option chosen and the state in words. It is narrowed by those options and by "Entwürfe", and searched by title or date. One that looks ahead has "Kommen noch", the next one first and an event through its last day, and "Vorbei", the last one first. All of its Pages are in the list at once; the browser lays out only the lines in view (`content-visibility`). A new one asks for its title alone, and its address gets a number when last year's has the same.
  - **One search** over everything, from every screen: `Ctrl+K` or `⌘K`, the first entry of the rail, the last tab on a phone. In a rich text with links those keys stay the link's. It finds Pages, the entries of the Areas also by their date, documents and photos also by the Pages they stand on, the Site Fields by what they hold, and what a person can do or where they can go.
    - Hits stand in groups, each with where it lies, five at first with the way to the rest. In a group they stand as wherever a target is chosen (`Targets.ts`): the exact title first, then the Pages of the menu, then those in none, and what has a date with the newest first, but events to come with the next one first. A word typed counts as the start of one before it counts inside another. The group with the exact title comes first, then events to come, then the Pages, the Areas, what the Site Fields hold, documents, photos and places in the panel.
    - A phone number is found however it is typed: spaces, slashes, `0`, `+49` and `0049` count for nothing. A Site Field is found by what it holds and by its label, and opens with the cursor in it, in an entry of a list in the Field that matched.
    - Before anything is typed it offers what to start and the records opened last.
    - It searches in the browser over what the panel has loaded. With 1,000 Pages and 2,000 files a key takes 2 to 40 ms on a busy ARM server, the first one up to 190 ms.
  - **Coming back** from a record finds the list as it was: narrowed, searched and scrolled. Every other screen starts at its top.
  - **While a record is open** the bar stays at the top while the page scrolls below it, and the outline and the card scroll in themselves. It starts with the way back to the list the record is in, "Nachrichten › Titel".
  - **On a phone** the places are tabs under the thumb: Start, the first two Areas around one large plus, which starts an entry of the first, and the search. The start page lists the places the tabs lack. While a record is open the tabs go, since Safari's own bar and the keyboard take that edge, and the bar leads back.
  - **Addresses:** `#/bereich/<template>`, `#/neu/<template>`, `#/seiten`, `#/seiten/neu/<folder>`, `#/dokumente`, `#/fotos`, `#/anfragen` and `#/zugang` are new. Those from before still open: `#/medien` shows the photos, `#/nachrichten` the Anfragen, and `#/passwort` and `#/anmeldung` open their part of `#/zugang`, as `#/name` does.
  - **`#/zugang`** has the person's own things first, each with how it is now and folded away until it is pressed: name, password, "Gesicht, Fingerabdruck und App", and the way to the KI-Assistenten. For an admin, looking after others stands apart below: Team and Technik.
  - **Team** lists people by name with what they may do in words. "Passwort zurücksetzen", "Handy verloren" and "Zugang beenden" stand on the line itself, and each says what will happen before it does.
  - **An admin's first second factor** is offered in the order of least work: this device's own (a passkey), then the authenticator app. When the device has no way of its own, the screen says so and offers the app alone.
- **Layout (A + D docking):**
  - On wide screens the outline rail is pinned, the page sits in the middle, and the fields card docks on the right as the inspector.
  - Below about 900 px the card opens in the flow under its Section, and the outline shrinks to a minimap rail.
  - A dock button switches between the two on a wide screen.
  - **As built:** the minimap is a navigation landmark with one named button per Section, and "Alle Abschnitte" opens the full outline, where Sections are added and moved. The dock choice stays in the browser (`localStorage`, `leporello.card`), and a narrow window ignores it. The Kit and the rich text's "Einfügen" open the same menu: the focus goes to its first item, the arrow keys go round, Escape closes it and returns the focus, and it fits the window. On touch screens every control in the workspace is at least 44 px, a menu's items too, and everything a person types into is at least 16 px, or iOS Safari zooms in and stays zoomed. The canvas gives the Site's own text 16 px only while it takes the focus. The page scrolls the caret above the on-screen keyboard.
  - **The list of Pages** is the screen "Seiten": the Site as its menu shows it, without the Pages of an Area, unless another Page lies below one. A handle on each Page moves it among its siblings, with its child Pages, by drag, by touch or by keyboard with the announcements of the other lists. It shows while the row is pointed at or focused, and always on touch. The home Page is "Startseite" whatever its title, and has no handle, nor has a Page alone in its folder, one not live yet or one listed by its date. The new order is online at once, and a line under the list says so with "Rückgängig". A folder that holds Pages but has none of its own is a line with its name in the address and no link; it has no place, so it comes after the Pages that do. An open folder ends with "+ Neue Seite unter …", and the Page above an Area's Pages has "Zur Liste".
  - **Selten gebraucht:** Pages hardly anyone opens in a year fold away at the end: those at the top without a Page below them that only a link leads to, such as the one for wrong addresses, or have an address the law asks for (`impressum`, `datenschutz`, `barrierefreiheit`, `agb` and their long forms). They stand open while the Page opened last is one of them, so nobody who takes a Page out of the menu loses sight of it.
  - **On a large Site** the list stays short. Child Pages are folded away under their parent, which says how many it holds, and the folders on the way to the Page opened last stand open. The browser keeps which folders someone opened (`localStorage`, `leporello.folders.<account>`) and which Page was last (`leporello.last.<account>`, with the five before it), and the list works without that. Pages listed by a date that are no Area show it, 20 at first with a button for the older ones; the Page opened last and one with a draft always show. "Seite suchen" finds a Page by the words of its title or address, or by the date its Template lists it by, typed as `2023`, `05.2023` or `12.05.2023`, in the whole Site, without the server, a Page of exactly that title first, and shows the folders it lies in; Enter opens the first. A Page that isn't in the menu says "Nur mit Link" or "Nicht online", and a folded folder with a draft in it says so.
  - **Verlauf** in the bar shows the versions in place of the form and the outline, with the one picked in the middle, on a phone one after the other. Each says when in plain words ("heute, 10:12"), who, and what. In the page from then, words that stand only there are underlined, words that stand only online are struck through, and a Section that is gone online or another picture has a frame, so nothing depends on colour. What bringing it back changes stands above it by its label. With a draft the panel asks first.
  - **Papierkorb** at the foot of the rail lists what is deleted, each with "Zurückholen". Where someone deletes, the panel says that it lies there afterwards.
  - **Who sees a Page:** see What is online.
  - **A new Page** asks for a title, and one is writing. It starts where the person was, `#/seiten/neu/<path>`: on a list of news or beside a piece of news it is one, and elsewhere a Page of the section, of the kind most Pages there are. "Was wird es?" offers the other Templates the Site can still use. The panel says where it will lie and asks nothing about addresses: the address comes from the title and follows it until the person writes one of their own or publishes, with a number behind it when the folder has that address already ("hoffest-2"). A colleague's Page that took it meanwhile only moves the number on. "Liegt unter", in a Page's settings, is a field that finds a folder by its name; with one possible place it only names it. News and other Pages listed by a date are no places to choose, unless something lies below them. Its preview shows it where it will lie, with the way to it, its neighbours and its address, though no other draft. The settings promise that the old address leads to the new one only for a Page that visitors reach.
  - **The form** has two tabs, one with the name of the Template and "Einstellungen". The first is what the Page is about, the title first and then the Schema's order, in its groups. The second is what is about the Page: its address, where it lies, who sees it, the Fields the Schema sends there, "Von der Website nehmen" and "Seite löschen". Whatever leads to a Field opens its tab. The start page and the Site Fields have one tab less when nothing is left for it. A one-line text grows with what is in it, so a long sentence shows whole while someone writes it.
  - **Errors wait:** the card says what is missing or wrong at a Field once the person has left it, or pressed "Veröffentlichen", and at once only what the server refused and a text that is too long. The button is never off because something is missing: pressed, it goes there and says it. What someone adds after that waits again.
  - **Names, not numbers:** the outline calls a Section by its first heading or words with its type below, and a list calls an entry by its first text Field, which is there to name it, else by the document, photo or Page it leads to, else by any other text, a choice or a date; only an empty one is "Eintrag 3". A folded entry with a list in it, such as a group of people, has "+ Eintrag" on its line. On the page, "+ Eintrag" stands under the group or the list whose entry is selected.
  - **"Entwurf verwerfen"** is in the bar whenever there is a draft, however old, and asks once. The server keeps the discarded set for 30 days as a rejected one (`POST pages|media/<id>/change-set/discard {changeSet, rev}`), and "Rückgängig" beside the message makes it the draft again, a new Page included (`…/change-set/restore {id}`, 409 `draftExists` when there is another by then). What the server never took comes back from the browser. The notice about drafts nobody touched for 90 days is not about these.
  - **Above the page** stands one row: the way to the website, the two views, and "Vorschau-Link erstellen" while there is a draft to share. The address is in the card's head alone.
  - **The page as on a phone and as on a computer:** one button each above the page. "Am Handy" gives the frame 390 px, and one goes on editing. "Am Computer" gives it at least 1,280 px, scaled to the room there is, and puts the form away; a click in the page leads back to what it hit. Between the outline and the form a page is only as wide as a tablet, which someone took for the phone. On a phone, "Formular" and "Seite ansehen" are the last row of the bar, which stays at the top: they say at which of the two someone is, lead to the other, and never lie on either. A line above the page says that one can write on it, until someone has.
  - **When something keeps the draft from going online,** the bar names the first such place, "„Beginn“ fehlt noch" or "„Adresse“ stimmt noch nicht". It is a button that goes there and puts the cursor in it, opening the list item, the language or, for a Page without Sections, the outline around it.
  - **What stays within reach on a phone:** the bar's row with the status, "Schritt zurück" and "Veröffentlichen" sticks to the top while the page scrolls, in 60 px, with the way between form and page below it; the row with the names and "Einplanen" scrolls away. It sits at the top because Safari's own bar and the on-screen keyboard cover the bottom, and Safari takes the first tap there for itself. The format toolbar of a text edited on the page joins the bar below 900 px, so it never lies on the text. Both follow the screen when iOS moves it down the window for its keyboard. "Seite" in the minimap goes to the Page's card. When a Publish needs a decision or fails, the panel scrolls to the reason.
  - **One tab each:** the panel and the website each have one tab, however often someone goes between them. Links to the website name its tab, and "Seite bearbeiten" names the panel's, which a browser finds when one of the two opened the other.
  - **Publishing keeps the page in place:** the record is read again while it stays on the screen, inert for that moment, and the preview is patched, not loaded again.
  - **What is left to translate:** one line above the list of Pages counts those that are not fully translated, however many lie folded away. Pressed, it shows those Pages alone, with what is missing on each.
  - Below 900 px no text in the panel is smaller than 14 px, but for the names under the icons of the phone's tabs, which have 12.
- **Shared across Surfaces:** one selection, jumping both ways between page and fields, one undo history, one "n Änderungen" count, and one identity per Section.
- **Undo:** before Publish, undo edits the `after` values of the editing Change set. A Field whose `after` returns to `before` drops out, and the count is the number of Field changes. After Publish, "Rückgängig" creates a new Change set with `reverts`, approved by the person who asked; it also brings back a created, moved or deleted Page. When a colleague changed a Field since, it becomes a conflict that overwrites nothing until the person keeps theirs or keeps mine per Field (`POST pages/<id>/revert {id, resolutions?}`, `…/revert/cancel`). The same per-Field resolution settles an editing set the head moved under (`POST pages/<id>/change-set/resolve {changeSet, rev, resolutions}`), and the panel warns before Publish. Ctrl+Z, Ctrl+Shift+Z and Ctrl+Y act on one panel-wide history, in which a typing session in rich text is one step. Unsaved edits survive an expired session in the browser and come back after the next login; each is kept with the `before` it was made on, however long ago, and goes onto the live value as it is now, so what a colleague published since conflicts and what the person never touched stays theirs. **Edits another tab saved over:** the browser's copy also names the set and `rev` it was made on. When the server holds another one as the record opens, because another tab or browser saved since, the newest state shows, and a card "Hier steht noch etwas, das nicht gespeichert ist" shows each place where the copy differs, with both versions. "Meine Fassung einsetzen" puts the copy into the draft, and "Meine Fassung verwerfen" drops it. Until the person decides, the copy stays in the browser and the card comes back. **What an update removed locks nobody out:** a draft, on the server or kept in the browser, may still hold what someone typed in a Field, a Section type, an Embed, a list's sub-field or a language that an update of the Site removed. As the Page opens, the panel takes that out, saves the draft without it, and shows it in a card, "Das Feld „raum“ gibt es so nicht mehr", with "Text kopieren", until the person says "Brauche ich nicht mehr". Everything else in the draft goes on, on a new Page and for the Site Fields as well. The same goes for a value that a Field can't show since the update made it another kind, such as a text that became a list. The card names the Field by its label where the browser kept it, and by its name in the Schema otherwise. It lives in the browser that opened the Page first, under a key of its own (`….gone`), so logging out there asks first. A browser that can't store anything, for want of space or by its settings, shows the same card and leaves the text in the draft on the server, where each autosave keeps it, until "Brauche ich nicht mehr" takes it out. When the text is in the browser alone, in a copy it has no room to sort, the copy stays whole and the rest of it comes back into the draft all the same. "Brauche ich nicht mehr" then takes the copy away, once the server holds that rest. Until then "Veröffentlichen" and "Einplanen" say that they wait for that. A photo's description goes into the card with the Field that showed the photo. A value that is only what lies on the live Page is nothing typed, and is not shown. **A rich text keeps what its Field takes no more:** the editor shows an Embed, a heading or a mark that an update took from the Field, so opening the text loses nothing, but its menus, a paste, a shortcut and a typed `##` bring only what the Field takes. The menus also offer the way out of a heading, a list or a mark it takes no more, which the server refuses once that text is edited. An Embed that is online already keeps nothing around it from being saved or going online. A text with a node the editor doesn't know at all, as after a hand edit, is shown to read and can't be edited. **The panel never goes blank:** when a part of it can't be shown for whatever the Content holds, a message stands in its place, with "Neu laden", and the lists beside it go on working. Every tab keeps its copies under keys of its own (`leporello.unsaved.<account>.<record>.<ulid>`), so none overwrites or clears another's. When the last save fails after the person left the record, the panel names the record and links back to it. A session ended on purpose (disabled account, new password, logout) drops them, of every record. Logging out first saves what the server still takes, for 5 seconds at most. When it still lacks something, of any record and from any tab, or files are on their way, the panel asks before it logs out: it names each record with a link back to it, and only "Trotzdem abmelden" drops them. **Forms without a draft on the server,** such as "Neue Seite", a new account, the times to schedule or the reason to reject a Proposal, are kept in the tab's memory when the session runs out, and are filled in again once the same person has logged in. A kind of Page that an update removed meanwhile gives way to one there is. Never a password, and never past a logout, a session someone ended or a reload. When the server does not hear of the logout, the panel shows no login: it says that the session is still alive and offers to try again, and whoever loads the panel next in that browser finishes the logout instead of getting in. Every problem carries a stable `code`. **No English reason reaches a person bare:** the panel says the codes it knows in German, and for `invalidValue` the reasons someone can cause by editing, such as a required Field, a text that is too long or a heading its Field doesn't take. A test holds those words against the server's own (`panel/src/Reasons.ts`). Any other reason is nothing the person can put right: they read whom to tell, with the server's reason small below. The rule of a custom Field is the Site's own, and so are its words. A notice names a Field by its label, never by its path. It first names the Page, the time and the Fields it takes back, and asks. **What counts as saved:** the bar says "Gespeichert" only when the server holds everything, so not in the pause before an autosave either; what it refused stays in the browser, and the bar says so. **Publish and "Einplanen" save first:** while the server lacks any part of the draft, nothing goes online and the panel says why. What is typed while a Publish or an "Einplanen" is on its way waits in the browser and is the next draft. While a record that stays on the screen is read again, nothing is saved: a save could land behind the answer, which would then show the record without it. **Late answers:** an answer for a record the person has left never changes the one open now, neither its draft nor which one is open; an upload that ends late stays in the library, and a new version of a file is not taken over, which the panel says.
- **Conflicts:** resolved per Field, keep theirs or keep mine (rebase `before` to the current value), then re-approve. A resolution is `{page?, field, lang?, keep, now}`, where `now` is the live value the person was shown. When the live value is another one by then, nothing is resolved, for a draft, a Rückgängig or a Proposal: the answer is 409 `conflicted` with what is live now, and the panel asks again. The card shows both versions of any value as a person reads it: a list item by item, an order by its Sections' names, a Section with its Fields, and of a Page or file about to be deleted what the colleague changed. Keeping theirs for a Page about to be deleted drops the whole deletion. When nothing is left that changes the Page itself, the draft is gone, and the description of a photo that came with it goes too: a Page's set never holds media changes alone. The decision holds in every undo and redo step too, for a path inside a sections Field as well, so "Schritt zurück" never brings back a value from before it.
- **Proposals** land in the same review flow: before and after against the current `page.json`, a preview with the Change set applied in memory, accept and reject with an optional reason. The review page lives at a stable URL per Proposal, which the MCP result hands to the Assistant. One that fills a Field an update removed says so there, and that the Assistant has to make a new one.
- **Auf der Seite** (phase 4): inline editing in a preview that tags each element with its Field, inserting Sections from the Kit, moving them, and switching Variants and Tones. **As built for texts:** a click edits the text in place and selects its Field in the card and the rail; times, numbers, dates, selects, links and images are selected on the page and edited in the card. The preview keeps `script-src 'none'` and its sandbox, and the panel listens from outside; WebKit also needs `allow-scripts`, where the CSP alone stops scripts. The panel's own CSP has `frame-src <host>/panel/api/pages/`. One "Deutsch | Englisch" switch turns the Formular, the rail and the page together. In another language a click opens that text's Translation in the card, so it never edits the German. **As built for Sections:** a "+" between two Sections opens the Kit's menu with only the types the Field allows, and the new Section is selected; a handle moves a Section by drag, by touch too, or by keyboard with the rail's announcements. Each is one undo step, and only the German view has them. The controls are drawn over the frame, never in it. While a new Section's required Fields are empty, the autosave waits, so the panel puts the page in the draft's order itself and shows a dashed stand-in for the new one. A sections Field without any Section has no "+" on the page; the rail adds the first.
- **A list of the language's own** (`perLanguage()`): in English its Field first says that the page shows the German list, with "Eigene Liste anlegen". That copies the German list, as one undo step, and the copy is edited like the German one, with adding, sorting and uploads. "Nur in der deutschen Liste" names the entries the copy lacks, each with "Übernehmen", in every state: any edit makes a stale list current, and the entries still to take over must not go with the mark. A stale list says "Die deutsche Liste hat sich geändert" with "Liste passt noch". "Wieder die deutsche Liste zeigen" drops it. "Rückgängig" of the Publish that started the list brings back the Translations of single items it replaced, although `check` names those. Whoever starts a copy sees it as "Aktuell" although its texts are still German; the panel can't tell a name that is the same in both from one nobody translated yet. In the draft a path inside it is `en:logos/$own/it_…/titel`, so it isn't mistaken for the Translation of a Field in a shared item.
- **Uploads** run the browser downscale before sending.
- **Doctor results** and the host's pixel budget show in the panel.

#### What is online

A person needs one answer, whether visitors see the Page now, and one button that changes it. "Öffentlich" beside "nicht veröffentlicht" gave two answers to one question: four of four first-time testers stopped at it, and two switched it to be safe and later published a Page nobody could see. So the panel never asks for the Status. It says what visitors see, and "Veröffentlichen" always means that visitors see this now.

**The states.** Each is what the live Site has, crossed with what the person's draft would do to it. `panel/src/Online.ts` decides it, and nothing else in the panel words it.

| Live Site | The person's draft | The bar says | The button |
|---|---|---|---|
| no such Page yet | creates it | "Entwurf, noch nicht online" | "Veröffentlichen" |
| `listed` or `unlisted` | none | "Online" | "Veröffentlichen", off: there is nothing to do |
| `listed` or `unlisted` | n changes | "Online. n Änderungen warten" | "Veröffentlichen" |
| `listed` or `unlisted` | sets `draft`, which only a schedule or an older draft leaves behind | "Online, soll von der Website" | "Von der Website nehmen" |
| `listed` or `unlisted` | deletes it | "Online, soll gelöscht werden" | "Seite löschen" |
| `draft` | none, or n changes | "Nicht online", or "Nicht online. n Änderungen warten" | "Veröffentlichen", also without a change |
| `draft` | deletes it | "Nicht online, soll gelöscht werden" | "Seite löschen" |

What a colleague published over the draft adds "inzwischen online geändert" to the line, and the conflict is decided first, as ever. A scheduled change without a draft adds "Eine Änderung ist geplant". A media file and the Site Fields are always online, so they only have the second and third row and the deletion of a file.

**The transitions.**

| From | What the person does | What goes live | To |
|---|---|---|---|
| Entwurf | "Veröffentlichen" | `$page`, as `listed`, or `unlisted` with "Nur mit Link". A draft from before that chose `draft` goes live as `listed`. | Online |
| Entwurf | "Entwurf verwerfen" | nothing | gone, with an undo |
| Online | an edit, "Nur mit Link" included | nothing | Online, 1 waits |
| Online, n wait | "Veröffentlichen" | the draft | Online |
| Online, n wait | "Entwurf verwerfen" | nothing | Online, with an undo |
| Online, n may wait | "Von der Website nehmen", "Jetzt" | `$status` to `draft` alone, at once. The changes that wait go on waiting. | Nicht online |
| Online, n may wait | "Von der Website nehmen", "Später" | the draft with `$status` to `draft`, at its time | Online, planned |
| Nicht online | "Veröffentlichen" | the draft, with `$status` to what it was before it went offline, or to what the settings say since | Online |
| any | "Einplanen" | what the button would do, at its time | planned |
| any, after a Publish | "Rückgängig" | the inverse | as before |

- **Taking a Page off the Website is no draft.** `POST pages/<id>/offline` publishes the one change at once, like an order of Pages, because the person means now, and an unfinished draft beside it must not hold it up. The person's own draft keeps its changes; one of `$status` in it is read against `draft` from then on. A Page that is offline already answers `unchanged`.
- **A Page comes back as it was.** `GET pages/<id>` gives a Page that is offline `cameFrom`, `listed` or `unlisted`, from the newest log entry that took it offline, so one that only a link led to doesn't turn up in the menu.
- **What a colleague did meanwhile.** Each change-set answer carries `status`, the live one, so the bar is right after the next look (every 30 seconds with a draft, when the window comes back, and before a Publish). Someone who presses "Veröffentlichen" on a Page a colleague took offline since doesn't put it back unasked: nothing goes live, the panel says so, and the next press means it. When both wanted the same Status, there is nothing to decide, and the conflict drops out.
- **A Proposal** shows a changed Status as "Wer sieht die Seite?", with "Alle", "Nur mit Link" and "Nur das Team". So does a conflict.
- **In the settings** of a Page stand the two things left to choose: "Wer sieht die Seite?" with "Alle" and "Nur mit Link", and "Von der Website nehmen" on a Page that is online. The start page has neither.
- **A menu switch of the Site's own:** a Template names its toggle, `->menuField('nichtImMenue', hides: true)`, and "Wer sieht die Seite?" has three choices in place of two switches that don't know each other: "Alle, auch im Menü", "Alle, aber nicht im Menü" and "Nur mit Link". The toggle is then no Field of the form. Without `menuField()` the panel promises nothing about the menu, since a layout may leave a Page out for reasons of its own.

### Panel look and feel

Decided by Hauke on 19 Dec (fu-bc84bbf2): direction A, **Passepartout**, in both light and dark, addressing the client as "du". In his words: "the panel shouldn't try to stand out, especially not this brutalist stuff that draws attention away from the content." The prototype is `prototypes/panel-look.html`, direction A.

- **The page is the picture, and the panel is only its mat.** A quiet grey frame, controls drawn in ink only, underlined inputs, soft fade-ins. Nothing decorative competes with the client's content.
- **Light and dark** both ship and follow the system setting.
- **German microcopy uses "du"** in A's calm register. It is warm but never chatty, and it stays consistent across the panel, mails and MCP messages to people.
- **States stay quiet.** Unpublished changes, Proposals, conflicts and scheduled changes each show as a small marker with a text label, never as colour alone. This keeps them readable for colour-blind users and under the BFSG.
- **Motion respects `prefers-reduced-motion`.**
- **Not shown in the prototype:** undo after Publish, and adding Sonderzeiten by hand. Phase 3 designs these in the same language.

### "Seite bearbeiten" on the website

- **Whoever is logged in to the panel** sees a small button on every public Page of their website. It opens that Page in the panel, in the tab the panel has already when that one opened the website, from a part of its list too. A redirect, a 404, a Feed and a preview have none.
- **The mark:** the session's own cookie stays with `/panel/`, so a full login sets a second one for the whole Site, `leporello_edit`. It holds the hash under which `storage/sessions/` keeps the session, which opens nothing: it says only which session to look for. The button shows while that session lasts and its account is active, so a logout, a new password and a disabled account end it. A logout takes the cookie back, and PHP takes back one whose session has ended. `GET /panel/api/session` gives it to a login that has none, such as one from before an update.
- **No visitor gets it.** The HTML cache serves and stores only requests without any cookie, so a marked browser gets each Page from PHP, as `private, no-store`, and nothing the cache holds has the button. The static Export and a cache in front of PHP that ignores cookies simply have none.
- **It leaves the Page alone:** no script and no inline style, so a policy that allows the Site's own files allows it. It lies outside the Page's flow, a shadow root keeps the Site's styles out, and its own stylesheet touches nothing but itself. Where that doesn't load, the button stays hidden. It comes last in the Page, so the keyboard reaches it after everything else.
- **"Für heute ausblenden"** puts it away in this browser until midnight in the Site's zone. The cookie carries that time, and the server keeps nothing.

### Cookies

A visitor gets none. Each of these is needed for what a person asked for, is Secure, HttpOnly and SameSite=Lax, and goes to no one else:

| Cookie | Who gets it | What it holds | Until |
|---|---|---|---|
| `leporello_session` | whoever logs in to the panel, for `/panel/` alone | a random session ID | 7 days, or the logout; its ID is known for 90 days more (see Users, roles and login) |
| `leporello_edit` | the same people, for the whole Site | the hash of that ID, and, once the button was put away, until when | 7 days, or the logout |
| `leporello_preview` | whoever opens a preview link | the link's token | the link ends, or the preview is left |

### Preview links

From fu-df657344:

- **Point at any unpublished Change set:** an editor's editing Change set or an Assistant's Proposal. The editor creates the link in the panel.
- **Show the whole Site** rendered with that Change set applied. A Page the set touches shows at its address though it isn't public, such as one that is about to go offline or a draft being written. Any other draft stays a 404 there too.
- **Protection:** an unguessable 128-bit token in the URL, stored hashed. It expires after 7 days by default. The editor can revoke it, and it dies when the Change set is published or discarded. It is read-only.
- **Out of search engines and the cache:** always served by PHP, never from the HTML cache, with `X-Robots-Tag: noindex` and `Cache-Control: private, no-store`. Forms and the MCP endpoint are switched off in preview.
- **Banner:** a fixed banner says "Vorschau, noch nicht veröffentlicht".
- **As built:** the token is `lpv_` plus 22 base64url characters (128 bits). `storage/preview-links/<sha256(token)>.json` holds `{id: pv_…, changeSet, author, createdAt, expiresAt}`, and nothing stores the token. A link lives while it hasn't expired and its Change set's pending file is still a draft, so Publish, discard and undoing every change end it without a hook; a Proposal's link lives while the Proposal is open. `GET /_leporello/vorschau/<token>` sets the cookie `leporello_preview` (Path=/, HttpOnly, Secure, SameSite=Lax, until expiry) and redirects with 303 to the Page the set changes, so menus and links stay in the preview without rewriting HTML; `…/vorschau/ende` clears it. The token appears in the host's access log for that one landing request. Any cookie already makes Apache and nginx skip the HTML cache, so every page request with the cookie renders through PHP: the whole Site with the set applied in memory (moves, creates and deletes included), under the banner fixed at the bottom with "Vorschau beenden". A dead cookie gets the live page and is cleared. In a preview, non-GET requests get 405 and `/mcp` gets 403. The panel's Teilen above the page preview creates (`POST pages/<id>/preview-links`, 409 `noDraft` without a draft), lists and revokes links; the URL, on the canonical origin, is shown once. A preview applies the set's media changes too.
- **No preview token in MCP results.** The Assistant gets the review URL instead.

### Forms

From fu-37198177:

- **Sending:** authenticated SMTP through the client's own mailbox. Credentials are stored server-side, outside the web root. This avoids Strato's relay block and Hostinger's `mail()` cap and keeps SPF and DKIM aligned.
- **Storage:** the panel keeps submissions as a safety net and deletes them after 30 days. The client can change the period, and the privacy statement names it.
- **Spam:** a honeypot, a minimum fill time and a per-IP rate limit. No third-party captcha and no AI score.
- **No confirmation mail to the submitter.** The notification mail carries the submitter's address as Reply-To.
- **Outgoing cap:** an hourly limit per Site, below the host caps.
- **No file uploads through forms.**
- **Forms as built:** `Form::make(name, label)->fields(...)->recipient(email)->retention(days)` in `Site::forms(...)`, placed by `SectionType::form(name)` or `Embed::form(name)`; the dump gains `forms` (`{label, recipient, retentionDays, fields}`) and a `form` key on a placing type. A form takes text, email, tel, select and toggle Fields; `website` (the honeypot) and, on a placing type, `form` are reserved names. A template prints `$section->form` or `$embed->form`; it posts to its own Page with `#formular-<id>`. Forms take posts only on a webspace's live Site; in a preview, the panel's preview, the Kit and an Export they show disabled and carry no token. A token signed with `storage/forms/.key` carries the render time: under 3 seconds or over a day old is refused, as is a filled honeypot (400). The per-IP limit is 5 a minute (IPv6 per /64), using the address `trustedProxies` allows, and the Site takes 100 messages a day, at most 10 of them from one address, so nobody closes a form for everyone alone (429 past any). The counters keep hashed addresses for a day and nothing else about the sender. The notification's subject is fixed text from the Schema; visitor text goes only into the body, except `Reply-To`, the first email Field's validated value, and a line break in a one-line Field is refused (422). One mail per submission through the Site's SMTP; past `limits.mailsPerHour` a submission is kept but not mailed. Each submission is `storage/forms/<form>/fs_<ULID>.json` `{id, form, path, receivedAt, fields, notified}`. A Page that prints a form gets no cache file and `Cache-Control: no-store`, so Apache and nginx hand it to PHP while other Pages stay cached; the starter's home Page is therefore uncached. Labels and the button follow the Page's language; `->translate('en', labels:, help:, options:)` gives the form's own words. `->thanks('Danke! Wir rufen dich an.', en: 'Thank you! We will call you.')` is what stands in the form's place once it is sent, and `->button('Anfrage senden', en: 'Send request')` what its button says, both plain text. A language left out keeps Leporello's words ("Vielen Dank! Die Nachricht ist angekommen.", "Senden"), rather than German on an English Page. In the dump they are `thanks` and `button` beside `label`, and under `translations.<lang>`. Error messages stay Leporello's, because they say what its own rules refused.
- **Submissions as built:** the panel's Nachrichten screen, for editors and admins and never for Assistants, lists them per form (`GET forms`), exports CSV (`GET forms/<form>/export`), deletes one (`DELETE forms/<form>/submissions/<fs_>`) and sets the retention period, 1 to 3650 days (`PUT forms/<form>/retention {days}`), kept in `storage/forms/<form>/.retention.json` over the Schema's default. The end of the oldest submission's period is one of the Site's wake-ups, so with no visit and no tick a deletion comes late, never early. A form the Schema renames or drops keeps its submissions and the period the Schema last gave it, which `storage/forms/<form>/.schema-retention.json` `{days}` holds from the first submission on. Without that file, on a webspace from before it existed, the period is unknown: such submissions stay for 3650 days, or until an editor sets a period or deletes them. The CSV is UTF-8 with a byte order mark, semicolons and CRLF; a cell that starts like a formula, or an all-digit value with a leading zero, gets an apostrophe.

### News, events and scheduling

- **Events and news** are Pages of their Templates, each under its own folder and listed by its date (`under()` and `newestFirst()`), and a piece of news starts with today's. Lists such as "upcoming events" use Leporello's date helpers, so an event leaves the list at its boundary, and that boundary feeds the next wake-up.
- **Scheduling** sets `publishAt` and an optional `revertAt` on a Change set, from the panel or from an Assistant.
- **Every instant is stored in UTC.**

### Search

From fu-cc28fa80 and the search spike:

- **Engine:** a pure-PHP index builder and a small JS client of Leporello's own. No Pagefind binary and no `exec()`.
- **Stemmers:** German and English, generated from Snowball 3.1.1 (BSD-3) into both PHP and JS from the same `.sbl` files, so index and browser stem identically. ß folds to ss, and ae, oe and ue fold to umlauts. Other accents go on both sides by canonical decomposition, so "Cafe" finds "Café": the browser's `normalize`, and in PHP `Normalizer`, which `symfony/polyfill-intl-normalizer` provides on a host without intl. Both hosts build the same index.
- **Index layout per language:** a manifest, term shards keyed by the stem's first two letters, and metadata buckets of 10 pages. Shards are gzip files that the client inflates with `DecompressionStream`.
- **Query:** stem each word, fetch its shard, expand to indexed terms that start with the stem, and use the raw input as a prefix for the last word while typing. Score with BM25, one IDF per query word, plus a title bonus. All words must match.
- **Missing words:** no fallback to shorter words. A word that is not there gives "no results" with the query echoed.
- **Excerpts:** each hit shows the text around the match, highlighted. Every Page and PDF ships its text in its own fragment file, and the client loads fragments only for the hits it shows.
- **Client as built:** the source is `js/search/`, bundled by Bun into the committed `js/search.min.js` (7.3 KB gzipped with its Snowball notice, both stemmers included). `nix run .#generate-search-client` rewrites it, and the check `search-client-built` fails when it drifts. `leporello build` writes `build/assets/search.<16 hex>.js` and the script tag a layout prints as `$search`. The client mounts every `<form data-search="/search/<lang>/" hidden>` that holds an `input[type=search]` and a `[data-search-results]`; the Site writes the visible texts into data attributes, and without JavaScript the form stays hidden. The last word counts as half typed until a space or Enter. It gives the same hits, order, scores and matched terms as `leporello search`, which a test proves over the spike's queries and more. Hits show five at a time, each with the 160-character passage that holds the most matched terms, and a `/media/` hit is labelled by its kind.
- **PDFs:** full text is searchable. The text is extracted once at upload and stored with the file. The parser candidate is `smalot/pdfparser` (LGPL-3.0). If extraction fails or runs out of memory, the PDF is still found by its title and caption, and the doctor check says so.
- **Sound and films** are found by their title and caption, by the same rule as PDFs, and a hit leads to the file. The search client labels one `Audio` or `Video`, or what `data-audio` and `data-video` on the form say.
- **PDFs as built:** a PDF is in a language's index only while a searched Page in that language links it, in a link Field or in rich text, or holds it in a file Field; links in hidden Sections or `search: false` Fields don't count. An uploaded PDF that nothing links stays out of public search, though its file URL works. The text is read with `smalot/pdfparser` after the version is stored and kept as `media/md_<ULID>/<hash>.txt`, named after that version, so `prune` and `redact` delete it with its bytes; it is never served. A fatal error while reading, such as running out of memory, still leaves the upload in place, and the CLI still prints its JSON (`text: false`). A current PDF without its `.txt` is found by title and caption, and the doctor's `pdfText` check lists it (`{ok, fallback: [{id, title}], message?}`). In the index, PDFs follow the Pages: a row is `["/media/<md_>/<hash>.pdf", title]` and the fragment holds the caption, then the text, so a client tells a PDF hit by its `/media/` URL. The index format is 3, and its freshness key also covers which PDFs in use have their text. Downloads are `application/pdf` with `Content-Disposition: attachment` and `nosniff`. In `search_content`, a PDF hit has the `md_` ID as `page` and `title`, `caption` or `$text` as `field`. Measured on generated PDFs: peak memory about 6.5 times the text size; real office PDFs on a 128 MB host are unmeasured.
- **What is indexed:** Fields by type: titles, plain text, rich text, and the text parts of Sections and Embeds. Skip IDs, references, URLs, dates, colours, numbers, options, toggles, tel and email, and hidden Sections. A `search: false` switch on a Field or Template (`"search": false` in the dump). Only published, listed Pages. The panel tells clients that the search leaves an unlisted Page out, so only the Schema can change that: `->search(unlisted: true)` on a Template (`"search": "unlisted"` in the dump) lets it find that Template's unlisted Pages too, with the PDFs they link, and the panel says so where someone chooses "Nur mit Link". The Page at `content/404/` stays out even then. `$pages->of()` gives listed Pages only, whatever the search finds; a link's `target()` reaches an unlisted one that a template needs. Template text is not indexed. An untranslated Field falls back to the source language in a translated index, as the page shows it.
- **As built:** each Publish (and `export`) rebuilds `search/<lang>/` into a new version folder named by a hash of its files and switches `manifest.json` (`{version, previous, seq, schema, n, avgdl, dl, bucket, shards}`) in one rename; the previous version stays until the next switch or a `redact`, and a cut-short rebuild leaves the old one serving. Shard files are named by the hex of the UTF-8 key; postings are `[doc gap, tf×2 + title bit, …]`, bucket rows `[url, title]`, fragments gzipped text. `.htaccess` serves `/search/` statically (manifest `no-cache`, versions `immutable`, `RemoveEncoding .gz`); the Export writes `public/search/`. `leporello search [--lang] [--prefix] <words>` runs the PHP query, whose scoring constants the JS client must match. `search` is a reserved slug. A build takes the terms of each Page whose title and text are the same, and the bytes of each file that holds the same, from the version before, once the hash in its name proves that version whole. It writes the same bytes as a build from nothing, which the Export does. At 327 generated Pages and 1,000 files a build fell from 390 to 170 ms, and a Publish from about 700 to 335 ms of CPU. A Publish that only touched files no Page uses, such as an upload with or without text, changes nothing a visitor can find: the version stays, and only the manifest's `seq` moves. For that the freshness key covers only the texts of PDFs a Page uses, and once an import has read a PDF's text it brings the index up, in case a Page linked the PDF meanwhile.
- **Publishing:** every Publish but one of unused files rebuilds the index for its language into a new version folder, then switches the manifest in one `rename`, under a lock of its own (`storage/search/`). Versioned shards are immutable. The previous version stays until the next switch, except that it goes at once when a Page went offline or was deleted, on the webspace and in the Export, because anyone who knows its folder can fetch the title and the words of that Page. In the same way a `redact` deletes it at once. A search client whose version is gone (404 or 410) loads the manifest again and searches the new version.
- **The build doesn't hold the Site lock.** It is most of a Publish, and a visitor whose Page isn't cached waits for that lock. So Publish lets go of it first, then builds, then answers: the person who publishes sees the search up to date, and nobody else waits. A log entry is there before its first Page is written, so while the head stays the same, every Page the build read is as it was at that seq. When the head moved, the build stops, and the Publish that moved it builds the index. A Publish that took a Page offline, out of the menu or away builds under the Site lock as well, so the Page is out of the index before anyone else can publish. Only a visitor whose request applies a due Change set still waits for the build. Rebuilding only what an edit touches is put off: it would save CPU, but no one waits for it.
- **After a Deploy** the index is still that of the Schema before, which may hold a Field or a Template the search leaves out now. So the first PHP request of a release that has not seen the index up to date brings it up, once its answer is out, and one request at a time does. `storage/search/release` names the release that saw it last. A Deploy's health check is mostly that request. A host without PHP-FPM can't send an answer before the request ends: there the page is complete, but the connection stays open until the build is done. A rollback works the same way.
  - **A Publish of the release before** may still run when the pointer moves. It leaves the index alone from then on and takes the name out of `storage/search/release`, so the live release builds once more, with what that Publish changed. When it took a Page offline or away, it deletes the index first: until the next request the search finds nothing, rather than a Page that is gone.
- **Known gap:** compound words are not split, so "Buch" does not find "Schulbuch".

**IndexNow** tells Bing and the other engines that take part which addresses changed, instead of leaving it to their next visit:

- **A Site takes part** once `site/config.php` names a key as `indexNow`, 8 to 128 letters, digits and hyphens. The key is no secret: the Site serves it at `/<key>.txt`, where the engines check that a message comes from the Site.
- **After any Publish,** the next request to PHP, mostly the one that published, posts to `api.indexnow.org` once its answer is out. So no Publish waits for it or fails with it. `storage/indexnow/seq` keeps up to which entry of the Change log the engines know, so a Publish from the CLI counts as well, with the next request. `leporello serve` and an Export tell nobody.
- **What it names:** each changed Page's address in every language, the one it had before a move, a deletion or going offline, and those of the Pages that moved along. An address no visitor could open is never named. A new order, `adopt` and a content format step name nothing, and neither do changes to media files and to the Site Fields, which may show on every Page.
- **Each change is told once,** within 3 seconds. When that fails, the error log says so, and the sitemap still has the change.

### MCP server

From fu-22d1e983 and the MCP design doc.

**Protocol**

- **One endpoint at `/mcp`, plain PHP, MCP 2026-07-28** over Streamable HTTP, answering every request with one JSON response. `mcp` is a reserved slug. No SSE, no sessions, no `listChanged`.
- **Dual-era:** the same endpoint also serves the legacy `initialize` handshake for 2025-11-25, 2025-06-18 and 2025-03-26, without a session ID.
- **Headers:** every modern POST is checked for `MCP-Protocol-Version` (equal to the `_meta` version), `Mcp-Method` and, for `tools/call`, `Mcp-Name`, including its Base64 form. A mismatch gets 400 and `-32020`. An unsupported version gets `-32022`. GET and DELETE get 405 with `Allow: POST`. `subscriptions/listen` gets 404.
- **Caching hints:** `tools/list` has `ttlMs` 300000 and `cacheScope: "private"`. `server/discover` has one hour and is public.
- **Origin:** any `Origin` other than the Site's own gets 403. No CORS headers at all.
- **Rate limiting** per token.

**The tools**

| Tool | Annotations | Returns |
|---|---|---|
| `get_site` | read-only | Every Page, in the order the menu has them, with ID, path, URL, Template, title and Translation counts per language (current, stale, missing); the Site Fields; Templates and Section types with Fields, Variants and Tones; images; the library's other files, each with its kind; the caller's open Proposals. Paged for large Sites. |
| `get_page` | read-only | The Page's `version`, and every Field of it with its path, label, rules, value (rich text as Markdown), and each Translation with its state; IDs of pending Proposals that touch the Page. |
| `search_content` | read-only | Hits across Pages and languages with Page, Field path, language and snippet, from the Site's search index. |
| `get_schema` | read-only | JSON Schema for one Template or Section type, plus its Variants and Tones. |
| `propose_change` | write, not destructive | Validates and writes one pending Change set; returns the Proposal with `reviewUrl` and a German `message`. |
| `get_proposal` | read-only | Status (`proposed`, `approved`, `conflicted`, `rejected` or `live`), changes, conflicts, seq, review link, and the rejection reason. Only the caller's own Proposals, matched by person. |
| `publish_proposal` | destructive, idempotent; **publish-enabled tokens only** | Publishes one of the token's own Proposals through the same Publish as the panel. A second call returns the same live entry. It first approves the set as `mcp:<tk_>`, so the log names the token; a set with a later `publishAt` stays approved and goes live through `due`, and one that can't go live is written back as it was. |

- **Rich text over MCP is a strict Markdown subset** that reads back to the identical ProseMirror document: a backslash escapes any character, a lone `*`, `[` or `]` is an error, an empty paragraph is a line holding only `<br>`, and adjacent lists of one kind alternate markers. Documents are stored in canonical form: adjacent text nodes differ in their marks, `marks` is left out when empty and ordered bold, italic, link, an empty paragraph or heading has no `content`, and an ordered list carries `attrs` only when it starts at a number other than 1. The panel's TipTap writes the same form. `leporello richtext:from-markdown <file>` converts for agents and tests.
- **`search_content`** takes `{query}` alone and searches every language of the published index, so drafts stay out. It answers `{query, total, hits[]}`, each hit `{page, title, url, lang, field, snippet}`: one Field of one Page in one language, at the path `get_page` lists (an Embed's text counts toward its rich text, a list item's toward its list unless the item's Field is translatable). At most 20 hits, ordered by the Page's score with the source language first on a tie; a snippet is at most 160 characters, cut at spaces. A missing index is a tool error with its own message. `leporello search` prints the matched `terms` too, which #66's excerpts mark.
- **`get_page`** answers `{id, path, url, template, status, version, fields[], sections[], pendingProposals[]}`. `fields` is flat: `{path, label, type, rules, value, translations?}`, where `rules` is one English sentence. `pendingProposals` lists every Assistant's open Proposals on the Page, not people's drafts. **`get_schema`** answers `{kind, name, label, description, variants, tones, schema}`, with rich text as a Markdown string.
- **The tool names are stable across every Site.** Six tools are 7.3 KB of definitions, against 43.6 KB for 30 typed tools on the Backstube Möwe Schema.
- **The tool list varies only by the token's publish switch.** A propose-only token that calls `publish_proposal` gets `-32602` "Unknown tool".
- **What a Field needs is in its `rules`:** a colour lists the names it offers and whether it takes `#rrggbb`, a select says when it takes a list, and a Field with `when()` says "shown and settable only while ort is anderer". `get_schema` lets such a Field be `null` although it is required. A Section type without Tones has `tones: []`, its Sections `tone: null`, and `add_section` leaves `tone` out.
- **`propose_change` takes `note`, `changes` (1 to 50), and optional `publishAt` and `revertAt`.** Each change is one of five operations: `set` (page, version, field, lang, value), `add_section` (page, version, field, type, variant, tone, fields, after), `remove_section`, `move_section` (page, version, section, after) and `create_page` (template, path, fields, translations). Templates and Section types appear as enums.
- **A Proposal replaces only what its Assistant read.** Each operation on a Page gives back the `version` that `get_page` gave with it, a hash of the whole Page. When the Page changed since, nothing is proposed, and the error tells the Assistant to read it again. A token that may publish could otherwise replace a colleague's value unseen.
- **How operations read:** `after` takes a Section ID, `$start` or `$end` (`add_section` defaults to `$end`; `move_section` requires it). `field` may be left out when the Page has one sections Field. A Page made by `create_page` is `listed` and starts with the defaults of the Fields left out. A `set` whose value is already live is dropped, and a call left with nothing is an error. Removing a Section or a list item removes its Translations in the same set. Translation hashes are stamped against the German the Proposal publishes, so German and English set together leave the English current.
- **A Proposal is a pending Change set** `{id, status: "proposed", format, author: "mcp:tk_…", createdAt, publishAt?, revertAt?, note, changes}`, checked by the same rules Publish runs. The result shows each change with its label and rich text as Markdown.
- **The server turns operations into Field changes** and stamps `before`, source hashes and IDs. The Assistant sends only the `version` of the Page it read.
- **A list inside a Section is set as one value,** keeping item IDs.
- **Every value is validated against the Schema.** Problems come back as one `isError` result listing every problem with its path, and nothing is written. Example:

```
Nothing was proposed. Fix these and call propose_change again:
- changes[0].value (Titel): at most 70 characters, got 75
- changes[1].value (Kurztext): # headings are not allowed here; allowed: paragraphs
- changes[2].type: "hero" is not allowed in inhalt; allowed: text, bild, faq
- changes[3]: "start" is not translatable; it is the same in every language
```

- **Rich text over MCP is Markdown;** on disk it stays ProseMirror JSON. The subset covers paragraphs, `#` headings, `- ` lists, `**bold**`, `*italic*` and `[text](href)`, checked against each Field's allowed nodes, marks, heading levels and link targets. Embeds need a Markdown form, which the build adds.
- **Every tool has an `outputSchema`.** Successes return `structuredContent` and the same JSON as text.
- **No push to the Assistant.** It calls `get_proposal` when the person asks.

**Auth**

- **OAuth with Client ID Metadata Documents is in v1,** so ChatGPT and Claude connect through a login and consent screen. The panel's login is the consent screen. What it adds: Protected Resource Metadata and authorization-server metadata, an authorize page with PKCE in the panel, and a token endpoint with refresh rotation.
- **OAuth as built:** `/.well-known/oauth-protected-resource` (also under `/mcp`), `/.well-known/oauth-authorization-server`, `/panel/oauth/authorize` and `/panel/oauth/token`. The 401 challenge carries `resource_metadata` and `scope="propose"`. Client IDs are fetched only from the allowlisted hosts `claude.ai` and `chatgpt.com` (https, no port, no userinfo), 5 s timeout, no redirects, 64 KB cap, cached 5 minutes; anything else is refused without a connection. Redirect URIs must match the document exactly (loopback port-blind). Only `none` is advertised for token auth, and `iss` comes back on every authorization response. The consent screen always asks for the password, leads with the client ID's host, and never grants publish. The metadata's `scopes_supported` is `propose` alone, because ChatGPT asks for every advertised scope. The consent form never checks `Origin`: the real Claude and ChatGPT logins arrive with `Origin: null` (the page sends no referrer), and the password on every consent is what protects it. Codes live 60 s and work once; access tokens are ordinary Assistant tokens named `<host> (<client_name>)` that live 1 hour; a refresh (`lrt_…`, valid 30 days from last use) gives the same `tk_` record a new secret, so one connection stays one token. A reused refresh token revokes the whole connection (RFC 9700). Codes, refresh tokens and the client cache sit in `storage/` keyed by SHA-256. The doctor's outbound probe opens the same connection to the first allowlisted host.
- **OAuth issues the same Assistant token** behind the scenes: hashed, revocable, with the publish switch.
- **The metadata fetch is limited to an allowlist** of known clients (Claude, ChatGPT), so the no-outbound-fetch rule still holds.
- **The personal header token stays** for Claude and scripts: `lep_` plus 256 random bits in base64url, shown once, stored as SHA-256, sent as `Authorization: Bearer`. Each token has a `tk_` ID and writes as `mcp:<tk_>`. Its record lives in `storage/tokens/<sha256>.json` and its use in `storage/token-use/<tk_>.json`, so counting calls never rewrites the record. The panel API creates (`POST accounts/<us_>/tokens` with `{name, publish?}`), lists and revokes tokens, admin or self only. Call 61 within a minute gets 429 with `Retry-After` and JSON-RPC code `-32600`, because MCP defines no rate-limit code. A token in the query string gets 400. An unknown or revoked token gets 401 with `error="invalid_token"`. Creating a token that may publish, or turning that on later (`PUT accounts/<us_>/tokens/<tk_> {publish, password, code?}` or with `{credential}`), needs a fresh password and second factor, or a passkey, and only the token's owner can do it. An admin sees everyone's tokens, disabled accounts' included, and can turn publishing off or revoke. The answers carry `kind` (`connection` or `personal`), `state` (`active`, `blocked`, `expired`, `revoked`) and `expiresAt`.
- **`X-Api-Key` is the fallback** where the doctor check finds Apache drops the `Authorization` header.
- **The log records `approvedBy: "mcp:<token>"`** for an Assistant's own publish.

### Releases and deploy

From fu-06e341c6 and the release design:

- **Strict SemVer.** Patches only fix bugs. Minors may ship content migrations if they are automatic and reversible. Raising the PHP floor or a migration that cannot be reversed waits for a major. Deprecations are announced in a minor with a notice in the panel and in `check`, and removed in the next major.
- **Support window:** the newest minor of the current major gets every fix. The previous major gets security fixes for 12 months after the next major ships.
- **Release tags:** after all checks pass on main, Calder builds the panel, commits it only under the tag, and pushes the tag. The forge pushes tags to the GitHub mirror, where Composer finds them. The build commit includes a manifest with the source commit, the lockfile hash and the bundle hashes. Sources, tests and build config are `export-ignore`. An existing tag aborts the run.
- **Release tags as built:** Calder's `release` step runs on pushes to main after every check and calls `scripts/release-tag.sh`. A release is a main commit that raises `Cli::VERSION`; `0.0.0` is never released, and a version already tagged skips the step. The tag `v<version>` points at a commit with the source tree plus `panel/dist/` and `release.json` (version, source commit, SHA-256 of `composer.lock`, `panel/bun.lock` and each bundle file), whose parent is the source commit. The script then waits up to 30 minutes for the GitHub mirror to show the tag. `.gitattributes` is an allowlist: only what a Site runs is exported, so a new development file never ships by accident.
- **Deploy over SFTP, no SSH needed.** Each client Site is its own repository requiring `leporello/cms`. Calder deploys on a push to main:
  1. Build in CI: `composer install --no-dev --classmap-authoritative`, CSS with hashed names, a smoke render. The release ID is the UTC time plus the short commit.
  2. Upload to `<id>.part`, then rename it to `<id>`.
  3. Preflight over HTTPS with a per-Site deploy token (an HMAC over the release ID and a timestamp). The candidate release checks PHP, extensions, writable folders and the lock, and dry-runs every pending migration. Hosts with SSH can run the same check from the CLI.
  4. Switch by creating a higher-numbered pointer file, then remove older pointers.
  5. Migrate through the same token endpoint.
  6. Health check through an `X-Leporello-Release` header, re-export, and keep 3 releases, healthy ones first.
- **The shim** reads the highest pointer on every request. While a deploy checks the release it is about to switch to, it names it in `candidates/`, and the shim sends `/_leporello/deploy/*` there:

```php
<?php
$pointers = scandir(__DIR__ . '/pointers', SCANDIR_SORT_DESCENDING) ?: [];
$release = substr((string) reset($pointers), 9);
if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/_leporello/deploy/')) {
    $candidates = array_filter(@scandir(__DIR__ . '/candidates', SCANDIR_SORT_DESCENDING) ?: [], fn ($n) => $n[0] !== '.');
    $release = reset($candidates) ?: $release;
}
require __DIR__ . '/releases/' . $release . '/bootstrap.php';
```

- **Why pointer files:** 0 of 13,005 requests mixed versions, against 4,983 of 13,612 for a directory swap and 7,688 of 9,853 for uploading over live files.
- **A deploy never touches Content, media or the Change log.**
- **As built:** `leporello deploy sftp://user@host/~/html` does the build checks, upload, rename, pointer switch (`pointers/%08d-<Ymd-His-<7 hex>>`), health check on `X-Leporello-Release` and pruning to 3 releases, and prints JSON. A failed health check goes back to the last healthy release. Every secret comes as a file path from CI: `LEPORELLO_SFTP_KNOWN_HOSTS_FILE`, `LEPORELLO_SFTP_KEY_FILE` or `LEPORELLO_SFTP_PASSWORD_FILE`, `LEPORELLO_ADMIN_EMAIL` with `LEPORELLO_ADMIN_PASSWORD_FILE`, and `LEPORELLO_SMTP_PASSWORD_FILE`; an unknown host key stops the deploy before any upload. The first deploy seeds `content/` and `media/`, creates the first admin through the setup secret without printing it, delivers the SMTP password (0600) when the config names a mailbox, and runs the doctor through `POST /_leporello/deploy/doctor`. A Site's CI decides when to deploy and runs `composer install --no-dev --classmap-authoritative`; the package does the rest. `SiteAssets` serves old hashed CSS names from kept releases, so pages cached during a switch keep their styles.
- **Deploy to a server without SFTP,** such as one of the client's own that offers only a web console: `leporello deploy --archive <file> <docroot> [--first]` builds and renders as any Deploy, writes the release to one `.tar.gz` and prints `{release, archive, bytes, sha256, command, rollback}`. Somebody uploads the file, goes to its folder in the console and runs `command`. It unpacks to `releases/<id>.part`, renames, and starts the release's own `leporello deploy`, which does the rest on the server: preflight, snapshot, switch, migration, health check, rollback and pruning are the same code as over SFTP. `rollback` is the line for later.
  - **Complete or nothing:** gzip's checksum covers every byte, and the release starts only after tar has unpacked all of it.
  - **It can run again,** after it was cut short or by mistake: a release that is live already is finished and checked, and one that was healthy before is never rolled back for a check that fails now. An archive older than the live release is refused.
  - **`--first` also takes the repository's Content and media** and the address in `LEPORELLO_ADMIN_EMAIL`. They move into a docroot that has no `index.php`, each only where the docroot has none; on an installed Site they are deleted unread. Without it, an empty docroot is refused.
  - **No secret in the archive or the command,** since a console keeps what it ran. The deploy secret is made on the server for one run and deleted after it. The first admin gets a one-time link (`firstAdminLink`, 72 hours) instead of a password, and a new one on each run until somebody has a password. A mailbox's password still comes from the file `LEPORELLO_SMTP_PASSWORD_FILE` names, on the server.
  - **Root only opens the archive.** The docroot belongs to the web server's user, who could put a link to anywhere where root would write. So the command hands the archive to that user through `runuser`, and refuses a docroot that belongs to root.
  - **The checks go to this machine's own port 443** with the Site's host name, whatever its certificate, and to the public address only when nothing listens there. So a Site can be installed before its domain leads to the server.
  - **Not built: a Deploy over HTTPS to an endpoint of the live release.** It would let CI deploy to such a server without a person. But the deploy secret opens only checks, snapshots and format steps today. There it would run any code, a second password as strong as SFTP's that lies on the webspace itself. It can't do the first install, and a broken live release couldn't take its own repair, so the archive is needed either way. A console that can be scripted automates the archive too.
- **Preflight and migrate as built:** `POST /_leporello/deploy/preflight`, `/snapshot`, `/migrate` and `/doctor`, answered first in `Front`, before anything renders or migrates. The token is the header `X-Leporello-Deploy: <unix>.<hex>`, the HMAC-SHA256 of `<release>\n<unix>`, valid 300 s either way and for that release only. Its secret comes from CI as `LEPORELLO_DEPLOY_SECRET_FILE` (at least 32 characters), and every deploy uploads it to `storage/deploy.json` (0600), so a new secret takes effect with the next deploy. Preflight answers 200 or 409 with `{release, ok, checks: {php, extensions, writable, lock, format, migrations}}`, and refuses a release that reads an older format than the Content's. `migrate` answers 409 unless its release is live. The deploy's JSON gains `preflight`, `snapshot` and `migration`. `leporello preflight` prints the same JSON over SSH. The first deploy skips preflight, since no release routes the request yet; its health check and the doctor cover the host. Once a migration has run, a failed health check no longer points back, because the older release can't read the migrated Content; the error says so, and rollback (#56) takes it from there. Measured: one migration step at 2,000 Pages of the fixture's size logs 19.9 MB (2.7 times the Content) and peaks between 80 and 96 MB of PHP memory, so the 128 MB floor holds to about 2,600 such Pages.

### Content migrations

- **Format version:** every `page.json`, pending Change set and log entry carries a `format`. The Site's format lives in its own file and is written after all Pages migrate. Each release declares the format it needs. A Site without the file that holds no Page, no media record and no log entry is at the release's format, and the first write creates the file. With any of them, a missing file stays an error, since nobody knows their format; the message says what to do.
- **A migration** provides `up`, `down`, `upPath` and `downPath`:

```php
return [
	'from' => 1, 'to' => 2,
	'up'   => fn (\stdClass $page) => $rename($page, 'bildunterschrift', 'unterschrift'),
	'down' => fn (\stdClass $page) => $rename($page, 'unterschrift', 'bildunterschrift'),
	'upPath'   => fn (string $field, \stdClass $page) => /* rewrite a pending Change set's path */,
	'downPath' => fn (string $field, \stdClass $page) => /* the reverse */,
];
```

- **Where migrations live:** the package's `migrations/NNNN-name.php`. The format a release needs is the highest `to` its migrations reach, 1 when there are none. A Page is a `\stdClass`, not an array, so `{}` and `[]` survive and untouched Pages stay byte-identical. A path rewriter also gets the Page as it was before the step, so a rename limited to one Section type can tell its Field from another type's Field of the same name.
- **Format 2** (`0002-order-and-site-fields.php`) adds the optional `sort` and the Page of the Site Fields. Up changes only the `format` of each Page; down drops every `sort` and sets aside every pending set that changes a `$sort`, a `$status` or the Site Fields, which 0.1.0 would refuse for ever once it is due. A step is needed although old Content stays valid: 0.1.0 leaves out a Page with a key it doesn't know, and its preflight looks only at the format, so a rollback would pass and take every sorted Page offline. After a rollback the order is gone from the Pages. Up brings it back from the log entry of the step down, but not for a Page moved to another folder since. Down also makes the Page of the Site Fields a `draft`, and up makes it `unlisted` again. 0.1.0 would otherwise serve it at `/site/`, which answers 500 for want of its Template, list it in the sitemap and refuse to export. A draft has no address there and keeps every value and every pending change. Tried with the 0.1.0 package, after a sorted Page was moved and deleted: it serves, answers 404 and 410, exports, publishes and runs `due`; its panel lists the draft as `site`, and its `check` finds no drift and names the unknown Template. After an `adopt --all`, 0.1.0 answers 404 at the old address of a Page that only ever moved with its parent before it, since it reads the adoption as the Page's creation.
- **One step is one Change set** by `system:migrate`, through the normal Publish journal. Each Page at the old format gets one whole-Page `$page` change, because a Field change can't remove a key; the entry carries `migration` and `to`. Media changes in pending sets never reach the path rewriters, since `media.json` has no format. Its plan is derived from current state, so it runs any number of times. Pending Change sets are rewritten to the new paths; `upPath` and `downPath` answer `null` for one the other format has no place for. On the way up that change goes. "Rückgängig" of an entry from before a step takes its changes through the step first, and a step down followed by its step up cancel out. Old log entries keep their format and are never rewritten.
- **Set aside:** a step down moves each pending set with a change the older format has no place for to `content/.changes/set-aside/`, whole, because a set goes live as one unit. That includes a set that creates or deletes a Page with a key the older format lacks, such as `sort`. No older release reads that folder. The step up puts each back as it was. One that was approved and whose `publishAt` passed meanwhile comes back `conflicted` without conflicts, so it waits for a person instead of going live late. `GET scheduled` calls it `missed`, and the panel says "Zeit verpasst", why nothing went online, and what to do: give it a new time, which approves it again, or take it back into the draft. `migrate` and so the rollback answer with `setAside`, `[{id, status, author, publishAt, changes}]`. While a set is there, the older release's `redact` and `prune` don't see it, and its backups don't hold it, so an erasure request that comes during a rollback is run again after the way forward. An editor who starts another draft for the same Page meanwhile has two after it; the panel shows the older one first.
- **Until the format matches,** Publish answers `format-mismatch` (`{result, id, needs, site, changeSet}`; the panel API answers 409), and visitors keep the exported pages. The new release also runs `migrate` itself when a request finds the format behind. That request, and the cron tick, takes the Site lock without waiting; while another process holds it, or if the migration throws, visitors get the cached page, or a 503 with `Retry-After: 5` when none is cached. A request reads whether the wake-up has passed, migrates, then runs `due`, so a set that fell due during the release change goes live at the new format instead of being skipped.
- **Rollback:** code moves back by writing a pointer to the last healthy release. Across a format change, the newer release migrates Content down first, then the pointer moves back. A migration that cannot be reversed (majors only) restores the pre-deploy snapshot. Only that restores it: any other failure stops the rollback, says what happened and leaves the live release and the Content as they are.
- **Healthy releases:** a release is healthy once it was live and passed its health check, and until a rollback leaves it. The empty file `releases/<id>/.healthy` records that. A rollback, and a Deploy that fails after its switch, goes back to the newest healthy release older than the live one, never to one that failed its preflight or health check. Pruning keeps 3 releases, healthy ones before any other, so failed ones push none out.
- **Webspaces without that record,** installed before it existed: the next Deploy checks the live release before its switch and records it when it passes, so a rollback after that Deploy finds it. A rollback before any such Deploy changes nothing: it lists the older releases on the webspace and asks for the one that worked, `leporello rollback <url> --to <release>`. The named release still has to pass its preflight and health check. A Deploy that fails there with no healthy release known goes back to the release that was live.
- **Rollback as built:** `leporello rollback sftp://user@host/path` runs from the Site's repository with the deploy's credentials and goes back to the last healthy release, or to the older one `--to <release>` names. It names that release in `candidates/` and runs its preflight; when that refuses the Content's newer format, the live release migrates down through `POST /_leporello/deploy/migrate {"to": N}`, looking up every step before it writes, and the preflight runs again before the pointer moves. A migration declares it can't be reversed with `'down' => null, 'downPath' => null`; `migrate` then answers 500 with `irreversible: true` and has written nothing, and `POST /_leporello/deploy/restore {"to": N}` on the live release puts back the newest snapshot at format N or older, so one that an earlier failed Deploy left never wins, under the Site lock and with the format written last, after keeping the Content it replaces once in `storage/snapshots/<live>.replaced.zip`. That restore drops what was published, saved as pending or added to the media records since the deploy; the replaced zip keeps it, but no command brings it back yet. A restore that fails puts the Content back as it was. While `storage/rollback.json` names the live release, it doesn't migrate the Content up on a request or the tick, which closes the gap between migrating down and the switch. A rollback that stops lets the live release migrate the Content up again and says whether it still passes its health check. A deploy whose migration fails or whose health check fails rolls back the same way and says so under `rollback`. The JSON is `{release, from, pointer, preflight, migration, restored, replaced, health}`.

### Backups

- **Snapshot endpoint:** `POST /_leporello/snapshot`, token-protected, it zips Content (Pages, pending, set-aside, log, `pruned-urls.json`, format and the media records `media/md_*/media.json`) read under the Site lock, and never `storage/`, the HTML cache or media bytes. Snapshot tokens are their own kind (`lps_` secrets, `sn_` IDs, `storage/snapshot-tokens/`), never Assistant tokens; admins make them in the panel or with `leporello snapshot-token:create|list|revoke`, and they are sent only in a header. It works while Content is behind a new release.
- **Nightly job per Site,** away from its host, which stores a backup in a restic repository and keeps 30 daily and 12 monthly snapshots. One command, two ways to fetch: `leporello backup` takes everything over HTTPS, and `leporello backup <sftp-url>` takes Content and media over SFTP.
- **A complete backup over HTTPS:** `leporello backup` asks the Site's canonical host and nothing else, so it works for a server that offers no SFTP. It fetches into `storage/backup/` of the repository it runs in, and only a file whose size or time differs travels. So the job keeps that folder from night to night; without it, everything travels once more. `pull` stays what a developer uses: it writes into the repository's Content, takes only what a preview needs, and never sees an account.
  - **What is in it:** `snapshot.zip` (the Snapshot below), `media/` with every version, width and PDF text, `files.json` with the SHA-256 of each file, and `private.sealed`: accounts with password hashes and second factors, Submissions with their chosen periods, the records of Assistant, snapshot and backup tokens (hashes, whose names the history shows), and the SMTP password.
  - **What is left out on purpose:** sessions, so everyone logs in again; OAuth connections, so an Assistant that came through one connects again, since a used refresh token that comes back would end the connection anyway; preview links; the setup and the deploy secret; throttle and mail counters; the search index, the HTML cache, the doctor's report and what else the Site works out again; the copies in `storage/snapshots/`; and the code, which is in the Site's repository. A file or folder in `storage/` that is neither in the backup nor on this list is named in the job's answer as `unknown`, so a new feature can't be forgotten in silence.
  - **The endpoint:** `POST /_leporello/backup/start` answers those files and the list of `media/`, `files` with `{files: [[path, from], …]}` answers files of `media/` from a byte on for up to 15 s per request, and `stored` says that restic has the backup. Files travel in pieces of at most 1 MiB, each after a line of JSON with its SHA-256, and the last line says that the answer is complete.
  - **Consistent:** the Snapshot and the list are read in one hold of the Site lock, about half a second for 333 Pages and 5,600 files. Versions never change under their name. A file that is gone or another one when its turn comes, after a redaction or `media:resize`, makes the job ask for a new list, up to 5 times. Accounts and Submissions are one file each, always replaced whole.
  - **A line that breaks** costs the piece it broke in. The job asks again up to 3 times without progress, then stores nothing and fails; the next run goes on with what is missing. A piece with a wrong hash counts as broken. Each night the job also hashes every file it has, so one that rotted there is fetched again. A byte that rots on the webspace without another size or time isn't seen; the backup keeps the good one.
  - **Measured** on Apache with PHP 8.4 in a container on the same machine, 333 Pages and 5,625 files with 826 MB: 16 s the first time in 5 requests, 5 s and 1.9 MB when nothing changed. Over a real line the first run takes what 826 MB take.
- **Security of the backup:** the endpoint hands out more than any other, so:
  - **A token of its own,** `lpb_` with 256 bits, stored as its hash in `storage/backup-tokens/`. Only `leporello backup-token:create` on the server makes one, never the panel, so a stolen session of an admin can't. `backup-token:revoke` ends it at once. It opens nothing else, and no other token opens the backup.
  - **Accounts and Submissions are sealed** with libsodium's sealed box for the public key the token was made with. `leporello backup:key <file>` makes the pair. The private half stays with the person who would restore the Site, away from the server and from the job, which needs it for nothing. Without it a restore brings back everything else, and the first Deploy makes a new admin. A host without the sodium extension gets a refusal, never an open backup.
  - **Refused** without TLS (403), on any host but the canonical one (421), with a query (400) and without a valid token (401), and never cached. Behind a proxy that ends TLS, the Site believes only the ones in `trustedProxies`.
  - **No throttle:** nobody guesses 256 bits, and a counter that locks would let any stranger stop the backups. A wrong token costs the host less than a page that doesn't exist.
  - **The host can't reach the backups.** The job fetches, and the webspace holds no address or password of the restic repository. Whoever breaks into the webspace can't delete or change an older backup.
  - **Deleted Submissions** stay in older backups, sealed, for as long as retention keeps those: up to 12 months. The Site's privacy notice has to say so.
- **The panel says when the last backup was stored,** as of now and not of the doctor's last run: `GET doctor` answers `backupStoredAt`, the Server screen shows it, and `GET warnings` has `backupLate` once the last one, or the oldest working token without any, is older than 3 days. Of a backup over SFTP it knows nothing and says "keine bekannt".
- **Backups over SFTP as built:** `leporello backup <sftp-url>` runs in the Site's repository from a nightly CI job. It reads `LEPORELLO_SNAPSHOT_TOKEN_FILE`, the SFTP files of the deploy, `RESTIC_REPOSITORY_FILE` and `RESTIC_PASSWORD_FILE`; restic reads the last two itself, plain `RESTIC_REPOSITORY`/`RESTIC_PASSWORD` values are dropped, and the repository's location is masked in errors. It takes the Snapshot first, then mirrors `media/` bytes over SFTP, and refuses a backup whose records name a current version missing from the mirror. A version whose bytes on the webspace do not hash to its name is never stored: the mirror gets its good copy from the newest backup that has one, or goes without. The backup and its retention then finish, and the job exits 1 with `error` and `damaged: [{file, goodCopy}]`, where `goodCopy` is the restic snapshot or `null`. Widths carry no hash and are not checked. Each backup is one restic snapshot under the Site's canonical host, tagged `leporello`, holding `/snapshot.zip` and `/media/…`. Retention is `forget --host H --tag leporello --group-by host --keep-daily 30 --keep-monthly 12`, pruning only when something was forgotten, and every call waits up to 30 minutes for the repository lock, so Sites can share one repository. The answer is `{snapshot, host, time, head, mirrored, damaged, kept, forgotten}`; `head` is the newest seq the backup holds, the number `leporello prune` takes. `leporello restore [<snapshot>]` restores `latest`, the newest by time, or one of this host's snapshots into the repository's `content/` and `media/` (the first Deploy uploads them), keeping what it replaces once in `storage/snapshots/restic-<id>.replaced.zip`. A media file that is missing or whose bytes differ from the backup's gets the backup's, by a copy and a rename; `copied` counts them. A version whose bytes in the backup do not hash to its name was damaged before the backup: it is never written, `damaged` names it, and the exit code is 1. The restore then runs recovery and `check`, whose exit code it returns otherwise; a second run changes nothing. After a redaction, the next night's backup carries the rewritten log and lacks the purged bytes; older snapshots keep them until retention drops them. The mirror downloads all of `media/` each night. Restoring onto a webspace that still has Content, and calling `prune` after a backup, are not built yet. A backup over HTTPS is stored, kept and restored the same way, and its answer also has `{fetched, bytes, accounts, submissions, unknown}`; a damaged version whose good copy is still in `storage/backup/` has `mirror` as its `goodCopy`.
- **Before every deploy with a format step,** the deploy takes a snapshot through the candidate's `POST /_leporello/deploy/snapshot`. It stays on the webspace as `storage/snapshots/<release>.zip`, where rollback reaches it, until that release is pruned or a later snapshot supersedes it: a rollback restores the newest one its target can read, so a new snapshot deletes every older one at its own format or a newer. `*.replaced.zip`, the Content a restore replaced, is kept for 30 days for a person to look up a lost edit; the next holder of the Site lock deletes it after that, and temp files in `storage/tmp/` after a day. A `redact` deletes both kinds at once.
- **`leporello pull <url>`** (token in `LEPORELLO_SNAPSHOT_TOKEN`) uses the same endpoint, then mirrors each record's current version and widths over the public `/media/` URLs. Every name in the zip and in each `media.json` is untrusted: entries are checked against one allowlist, bytes must hash to their name, a version at home whose bytes do not is fetched again, no redirect is followed, and nothing is written outside the Site before everything checks out. The set of files that wait for the rest of an upload stays behind: they have no public URL yet, and only the person who sent them can put them online.
- **Restore:** upload Content, run recovery, then `check`. Both are idempotent.
- **Restore onto an empty server** from a complete backup, in a checkout of the Site with `composer install --no-dev --classmap-authoritative`:
  1. `LEPORELLO_BACKUP_KEY_FILE=… leporello restore` brings Content and media into the repository and writes accounts, Submissions and settings to `storage/restored/<snapshot>.tar.gz` (0600), not into the repository's own `storage/`, where a developer's test accounts may be. A wrong key stops it before it changes anything.
  2. `leporello deploy --archive <file> <docroot> --first`, or a first Deploy over SFTP.
  3. On the server, unpack the first archive in the docroot as its owner, `runuser -u www-data -- tar -xzpf - -C <docroot> < <snapshot>.tar.gz`, and delete it. Then run the Deploy's command. A Deploy that finds accounts makes no first admin. The other order works too and leaves that admin beside the others.
  - Tried on an empty server with the copy above: all 7,042 files the same, login with the old password and second factor, Submissions there, an old version of a photo current again from the panel, and the nightly job goes on with its token. The restore took 2 minutes on a busy machine, the archive 45 s, the install 11 s.
  - An old backup brings back old access: a password changed or an account disabled since is as it was. After a break-in, give everyone new passwords and make a new backup key and token.
- **Secrets** (deploy, backup and SFTP credentials) live in each client Site's CI configuration, never in the public repo.

### Doctor check

Live host facts were never probed (fu-4907a2b7 was dropped). Leporello checks the host itself at install and in the panel, and degrades when a capability is missing:

- PHP 8.3 or later, and the needed extensions (mbstring, json, zlib, ctype, tokenizer, zip; intl optional; GD or Imagick).
- `memory_limit` of at least 128 MB, and the resulting pixel budget. GD's WebP support through `imagetypes()`.
- `flock` excludes across concurrent requests; otherwise switch to the `mkdir` lock. `link()` works and is exclusive.
- `.htaccess` deny rules apply, and the host honours `%{TIME}`: a probe path with a past deadline must come from PHP. The check also learns Apache's zone.
- The `Authorization` header reaches PHP behind Apache with PHP-FPM; otherwise use `X-Api-Key`.
- Outbound HTTPS works, for the OAuth metadata fetch.
- PDF text extraction succeeded, or which PDFs fell back to title and caption.
- The largest upload that reaches PHP (`upload`: `{ok, maxBytes, message?}`). It sends itself 128 MiB of zeros, then half as much, until one arrives, since Apache's `LimitRequestBody` before a CGI and FastCGI's own caps show nowhere in PHP. Where the server can't reach itself, it is unknown.

How it runs:

- **Admin-only panel routes,** no CLI command, because the command-line PHP on a shared host often has other limits and extensions than the web's. `POST /panel/api/doctor` runs it (session and CSRF), and `GET /panel/api/doctor` returns the last report, or 404 before the first run.
- **The report** is `storage/doctor/report.json`: `{checkedAt, lock: "flock"|"mkdir", checks}`. Each check has `ok` (true, false, or null when it can't tell, such as a host where PHP can't reach itself) and a German `message` when it isn't ok.
- **The lock mode is chosen here and saved in the report.** `SiteLock::of()` reads it for web and CLI alike; until the first run the Site uses `flock`. A switch to `mkdir` is permanent, because a later probe may have landed on the same web node.
- **Probes** that need a second, concurrent request go to the server's own address under `/_leporello/doctor/{flock,time,authorization,upload}` and answer only to a one-time key that lives at most 60 seconds. They run before anything takes the Site lock.
- **Outbound HTTPS** is probed against one fixed URL, `https://claude.ai/`, with certificate verification; nothing from a request or Content can change it.

### Security baseline

The v1 checklist from the security research, ordered by impact. Every module above applies its part.

1. **Client input never picks a path, template or destination.** Build paths from server IDs and check the real path after joining.
2. **Uploads never execute.** Server-chosen names, sniffed types, an allowlist, no SVG.
3. **The web root is default-deny.** Serve only the cache and public assets. Refuse Content, the Change log, accounts, config, backups, `.git` and tokens through an allowlist. Test with case variants and nested paths.
4. **Reset links, sessions and 2FA follow one rule set.** Base URL from config, sessions revoked on password change, one 2FA gate, setup behind a one-time secret, forwarded headers ignored unless configured.
5. **Rich text renders from the schema, and Content is data.**
6. **Cache isolation.** Only anonymous, cookie-free responses, keyed by an allowlisted host.
7. **API tokens:** header only, hashed, scoped on the server, revocable, no wildcard CORS, no secrets in responses.
8. **Login throttling and enumeration** defences as in Users.
9. **CSRF** token in a custom header plus SameSite cookies.
10. **No outbound fetch of user-supplied URLs.** The OAuth client allowlist is the one exception, and it is an allowlist. IndexNow's host is fixed in the code.
11. **Image limits** by pixel budget, and no anonymous resizing.
12. **No leaks:** no system paths or versions in errors, HTML or JS globals, and `hash_equals` for every token compare. A logged trace names the failed calls without their arguments, since a login's hold the password. A folder in the webspace answers like a path that doesn't exist.

A security review comes before the first client goes live, with OAuth as its focus, since auth is where the baseline found critical CVEs.

## Testing Decisions

### What makes a good test

- **Tests assert behaviour, never internals.** They drive a public seam and check what a user, an agent or a client would observe: files on disk, JSON output, HTTP responses and what a browser shows.
- **Fewer seams are better.** v1 has three, confirmed with Hauke. No test reaches into a PHP class or a React component, with two exceptions: the stemmers' conformance to Snowball's word lists, and unit tests of the panel's pure functions.
- **Every test runs against a fixture Site** built from the starter Site and the bake-off fixture, and resets it per test.
- **Spike results are the bar.** Where a spike measured something, the test reproduces that measurement against the real code.

### Seam 1: the `leporello` CLI against a fixture Site

Tests run CLI commands and assert the files on disk and the JSON output. This seam covers phase 1, the build side of phase 2, and phase 5's migrations.

- **`check`:** reports planted Schema mistakes, PHPStan errors in templates, invalid Content, render failures and hand-edited drift, each with its path. Prior art: the schema-shapes prototype's planted typos.
- **`build`:** writes the dump, typed classes and tokens stylesheet; fails on a forgotten Variant style, a leaking selector, a colour literal and an AA failure, with the suggested fix. Prior art: the design-authoring prototype's add, forget and fix runs.
- **`publish`:** write then read is byte-identical; apply then revert restores identical files; a conflicting `before` is refused and nothing applies; a scheduled revert is written once; reverted is derived; replay works in both directions.
- **Concurrency and crash convergence:** many writer processes against one Page lose no update and tear no file; a kill at every crash point converges to the clean run's bytes, and a second recovery changes nothing. Prior art: the change-log spike's concurrency and crash scripts, including the `mkdir` lock and its lease steal.
- **`migrate`:** runs twice without change; converges after a kill at every crash point and after random outside kills; a throwing migration writes nothing; pending Change sets follow; reverting keeps a later edit. Prior art: the release spike's migrate script and its scale run.
- **`adopt`:** turns drift into a Change set by `sync`, after which `check` is clean. `adopt --all` after an import, a second import, on a Site with a history, and killed at each crash point.
- **`new`:** the Site it writes passes `check` and `build`.
- **`schema:diff`:** lists orphaned Fields, missing required values, Translations that would go stale and pending sets that would lose something.
- **`export`:** writes every Page, the redirects with meta-refresh fallback, the search index and the next wake-up.
- **Translations:** a Change set that changes German and English together leaves the English current. A list-item Translation is addressed by item ID. An imported Translation gets its `source` from `translations:stamp`.
- **Search index:** hit counts on the spike's 10 queries match the spike's results; "Schuelerzeitung" gives no results; English smoke test finds inflected forms. Prior art: the search spike's bench and English smoke scripts.
- **Images:** run against capped memory, the pixel budget refuses before decoding; outputs carry no EXIF or GPS and are upright. Prior art: the image spike's ceiling, privacy and orientation scripts.

### Seam 2: a real Site over HTTP

PHP's built-in server runs the Site for most tests. Apache runs in CI for every test that depends on `.htaccess`.

- **Feeds and lists:** each Feed and List path has its type, comes from the cache and follows each change; a calendar holds to RFC 5545 and RSS is well-formed XML whatever the texts hold.
- **Rendering and cache:** a cached page is served without `index.php` (checked in the access log). Uncached, cookie-bearing and query-string requests reach PHP. An unknown `Host` is refused. Content, the Change log, accounts and config are denied, including case variants and nested paths.
- **Wake-up:** with `<`, the switch happens on the deadline second; `-lt` must never be written. Time zones: Apache in UTC and in Europe/Berlin both wake on time; both daylight-saving changes behave as in the spike. Twenty concurrent visitors after a deadline apply once. Rewriting `.htaccess` under load gives no errors. nginx falls back to the due check. Prior art: the schedule spike's switch, `-lt`, time-zone, boundary, race, swap and nginx scripts, with libfaketime for the clock.
- **Simulated clock:** the Christmas hours switch on and revert on their dates.
- **Language routing:** `/en/` paths, the redirect for missing Translations, 301 after a slug change, hreflang, the languages of a Page and the sitemap. A list that each language has of its own, from the page to search, `schema:diff` and a Proposal.
- **Panel JSON API:** login, uniform failures, throttling, session rotation and revocation, CSRF refusal, schema validation, the editing Change set's `rev` refusal, accept refusing a revised Proposal.
- **MCP:** the official MCP TypeScript client connects in modern, auto and legacy modes on PHP 8.3 and the newest PHP; the MCP Inspector's strict check finds nothing; every HTTP status and error code from the spike's HTTP checks; tool list per token; publish refused without the switch and idempotent with it; rate limit; OAuth with CIMD end to end against the allowlist. Prior art: the MCP spike's client runner, Inspector runs and HTTP checks.
- **Forms:** delivery through an SMTP test server, honeypot, minimum fill time, rate limit, hourly cap, Reply-To, 30-day deletion.
- **Preview links:** render the Change set, carry noindex and no-store headers, never come from the cache, expire, can be revoked, and die on Publish.
- **Doctor check:** reports a broken `flock`, a missing `%{TIME}`, a dropped `Authorization` header and low memory, each simulated on the test server.
- **Deploy:** pointer switching under load with OPcache on and with timestamp checks off gives no mixed or failed responses; preflight stops a deploy with a throwing migration; rollback across a format change. Prior art: the release spike's switch hammer and SFTP rename probe.

### Seam 3: the prebuilt panel in a real browser

Playwright with nixpkgs' Chromium drives the built panel at 390 and 1440 px against a Site from seam 2, inside `nix flake check`; agent-browser stays the tool for exploring by hand. Prior art: the bake-off seats' drive scripts and the unified-panel prototype's test sequence.

- **Editing flows:** select on the page and see it selected in card and rail; edit in each Surface; one undo history and one count; add, move and remove Sections; switch Variant and Tone; rich text limited to allowed nodes and marks; Publish; Rückgängig; resolve a conflict per Field.
- **Layout:** card docked on wide screens, in the flow below about 900 px, the dock button on wide screens.
- **Uploads:** the browser downscale, the media library with a thousand files, several files at once with progress, cancel and a broken connection on a slowed line, the usage list, delete protection, and playing sound and film with a jump on the timeline.
- **Proposals:** a Proposal from MCP appears in the review flow with before and after, accept and reject with a reason.
- **Translations:** stale and missing states, editing English, and a list that English has of its own.
- **Scheduling:** set a start and end time, see a scheduled conflict.

The phase 3 and 4 proofs add a human session on a real shared host and on a phone. The phase 7 proof adds real Claude and ChatGPT connectors against a public HTTPS Site.

## Out of Scope

- **Ruled out:** a plugin marketplace, whole Sites from one prompt, and a generic drag-and-drop builder.
- **A built-in LLM** ("Sag es einfach"). The client's own Assistant uses MCP instead.
- **Real-time collaboration.** Field-level Change sets keep it possible later.
- **An Effect UI panel.** Revisit once Effect UI loses its experimental tag. Lexical stays possible: its converter was lossless.
- **The Fleet control plane** (plan phase 8): versions, uptime, the wake-up ping and incremental log sync. Until then, CI and the CLI do backups and updates.
- **After v1, from the plan:** checks before publish and privacy statement sync.
- **A docs site, onboarding for other freelancers, and a business model.**
- **Sound and film:** transcoding, MOV, poster images made from a film, chunked or resumable uploads.
- **Images:** AVIF, SVG uploads, full-size originals, focal points, remote images, and resizing on visitor requests.
- **Forms:** file uploads, confirmation mails, third-party captchas and AI spam scores.
- **Search:** compound splitting, "did you mean", and a no-JS search form.
- **MCP:** typed tool shortcuts, media upload through MCP, SSE and `listChanged`, URL elicitation, and revising a pending Proposal in place.
- **Conflicts finer than one Field,** such as per paragraph in rich text.
- **Webhooks and any other outbound fetch of user-supplied URLs.**
- **Guaranteed behaviour on power loss.** `check` after an unclean restart is the safety net.

## Further Notes

### Assumptions that are local-only and untested

The spikes ran on Hauke's own machines. One real shared host has since been deployed to (Strato, Apache with PHP 8.3 as CGI); others are unknown.

- **Locking:** the change-log spikes ran on local btrfs. Whether `flock` excludes across web nodes and NFS on real hosts is unknown. The doctor check and the `mkdir` fallback cover it.
- **Deploy:** the pointer-file switch ran on PHP's built-in server with OpenSSH. Real hosts' SFTP servers and OPcache settings are unknown.
- **Wake-up:** tested on Apache 2.4.71 and nginx. LiteSpeed (Hostinger) is untested, as are multi-node hosts with per-node clocks and the fallback that writes the earliest string over all IANA zones.
- **Images:** a real host's GD build (bundled or external), Imagick's quantum depth, per-process memory caps, HEIC uploads and the browser downscale itself are untested. The image ticket has phase 3 check the host build, HEIC and the browser downscale.
- **Search:** no browser run, no real 1,300-page Site, and PDF extraction memory on a 128 MB host is unmeasured.
- **MCP:** no real Claude or ChatGPT connector, no real host, and OAuth with CIMD is not spiked yet.
- **Power loss** was never tested.

### Infrastructure Hauke must provide

- **A restic repository** on Hauke's storage for nightly backups.
- **Calder secrets per client Site:** the deploy token, the backup token and SFTP credentials. These are set up in phase 5.
- **A public HTTPS Site** for the phase 7 connector proof.
- **Real shared-host accounts** for the phase 3 and 4 proofs.
- **An SMTP mailbox** per client for form mail and password resets.

### Open verdict

- None. The panel look was settled on 19 Dec (fu-bc84bbf2). All 19 map tickets are closed.

### Where sources disagree, and what this spec follows

The ticket result wins in every case.

| Source says | This spec follows | Because |
|---|---|---|
| Plan and map: MCP auth in v1 is a personal token; OAuth with CIMD comes after v1 | OAuth with CIMD in v1 | fu-22d1e983: Hauke's call, since ChatGPT accepts only OAuth or no auth |
| Plan phase 7: typed MCP tools from the Schema | Six generic tools | fu-22d1e983 |
| Plan phase 0: run `phpinfo()` on real all-inkl and Strato accounts | No probe; a doctor check | fu-4907a2b7 dropped by Hauke |
| Plan data sketch: Change sets filed by month, one file moving through proposed, approved, live and reverted | Immutable log by seq, a separate pending folder, reverted derived | fu-0b8bc7b8 |
| Change-log and release designs: media named by content hash | `md_` plus a ULID, with versions under one ID | fu-cded4993 |
| Change-log design: rejected Proposals deleted at once | A rejection record kept 30 days | fu-22d1e983 |
| Static-search research: Pagefind binary through `exec()` | Pure-PHP index and own JS client | fu-cc28fa80 |
| Search spike: plain excerpts, PDF titles only | Highlighted excerpts, PDF full text | fu-cc28fa80, Hauke's calls |
| Host matrix: a 256 MB memory floor | 128 MB with a computed pixel budget | fu-305d6f34 |
| Host matrix: Strato has no cron for packages ordered since 31 March 2025 | No cron on Strato's new platform | fu-f572999c, corrected at the source |
| Schema prototype: Fields translatable by opt-in | Translatable by default, with opt-out | fu-80abe001 |
| Schema prototype: Tones with three tokens | Six colour roles | fu-bfcbad29 |
| Design prototype: Section templates under templates | Under `site/sections/` | fu-bfcbad29 |

### Gaps the lead settled (19 Dec)

No ticket decided these. The lead settled them under Hauke's handover, so phase agents don't decide them silently. Each one can be undone cheaply until phase 1 writes real Content.

- **ID prefixes.** One prefix per kind:

  | Prefix | Kind |
  |---|---|
  | `pg_` | Page |
  | `se_` | Section |
  | `em_` | Embed |
  | `it_` | list item |
  | `md_` | media file |
  | `cs_` | Change set |
  | `tk_` | Assistant token |
  | `rv_` | scheduled revert |
  | `ad_` | adoption, from `adopt --all` |
  | `fs_` | form submission |
  | `mg_` | migration plan |
  | `us_` | account |

  Each prefix is followed by a ULID. The bake-off's `bl_` is dropped.
- **An empty optional value is stored as `null`.** The key stays, so the key order stays fixed. A required Field can't be `null` at Publish.
- **Abandoned editing Change sets.** One untouched for 90 days is discarded: it becomes a rejected set by `system:discard`, kept 30 days as the record (the Change log holds only sets that went live), and the author sees a notice naming the Page. The sweep runs when someone opens the panel. A pending file's `updatedAt`, `rejectedBy`, `rejectedAt` and `reason` never reach the log. The panel shows each draft's age ("Entwurf von vor 12 Tagen").
- **Forms.**
  - Declared in the Schema with their own builder: name, Fields, recipient mailbox, retention.
  - Placed on a Page by a form Section type or a form Embed.
  - The panel's submission view lists the submissions for each form, can export them as CSV, and deletes them by hand or at the end of the retention period.
- **Folder names on the webspace.**
  - The live HTML cache is `cache/`.
  - The Export writes `public/`, which is only for static hosts.
  - The Starter Site's tree follows these names.
- **The cron tick URL takes no secret.** It can only run the due check, which is idempotent and harmless: it applies only what is already due. It's rate-limited, so the security baseline's ban on tokens in query strings stays intact.
- **Scheduled conflicts before the Fleet exists.** The panel shows a marker and a label on the next login. The Change set's author also gets a mail through the Site's SMTP.
- **Creating, moving and deleting Pages as Change sets** (`$page`, `$path`). Phase 1 spikes them first, like the Publish journal: crash points during the directory rename must converge.
- **Embeds over MCP** are fenced blocks in the Markdown, with the language `embed` and a JSON body: `{"type": "hinweis", "id": "em_…", "fields": {…}}`. JSON rather than YAML, for the same reason Content avoids YAML. They round-trip to ProseMirror nodes.
- **A Translation's `source` hash** is SHA-256 of the source value's canonical JSON, cut to 16 hex characters.
- **The first-admin command** is `leporello user:create --admin`. It requires the one-time setup secret.

### Follow-ups worth filing (not v1)

- Add `%{TIME}` and the zone probe to the host probe, and run it on Hostinger, all-inkl and Strato.
- A Fleet "call me at" endpoint, so a Site registers its next wake-up.
- Dated Content on static CDN Exports: ship both states and switch in the browser at the boundary, with a no-JS fallback.
- Compound splitting from the Site's own vocabulary, and "did you mean" from the downloaded shard.
