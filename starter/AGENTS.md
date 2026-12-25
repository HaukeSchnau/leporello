# Agent instructions

This is a Leporello Site: Backstube Möwe, the starter every client Site begins from. Leporello is a flat-file PHP CMS. The Schema lives in code, Content lives in `content/` as one `page.json` per Page, and every edit to Content is a Change set.

## The loop: `check`, then `build`

Run both from this folder after `composer install`.

1. Change the Schema, a template, a stylesheet or a sample.
2. Run `vendor/bin/leporello check`. It builds the Schema dump and the typed template classes, runs PHPStan on `site/`, validates every Page and every sample against the Schema, renders every Page and the Kit preview, and reports drift. It prints JSON and exits 1 when any list holds a problem.
3. Fix every problem it lists, then run it again. Each problem names its file, and its Field path or line.
4. Run `vendor/bin/leporello build`. It writes `build/` and fails on any design problem, each with a `fix`.

To see the Site, run `vendor/bin/leporello serve`. It prints the address and a link that opens the panel as an admin. It builds again whenever `site/` or `assets/` changes, and what you publish there changes `content/` in this folder.

Both must pass with every list empty before you hand the work back. `stale` lists English texts that fell behind the German. They are work for the client and don't fail `check`.

## Where things are

| Path | What it holds |
|---|---|
| `site/schema.php` | The Schema: languages, Tones, the Kit of Section types, the Site Fields, Templates |
| `site/config.php` | Hosts (the first is the canonical origin), time zone, SMTP |
| `site/redirects.php` | Optional: the addresses of the website this one replaces, and where each leads now |
| `site/layout.php` | The HTML around every Page. It gets `$page`, `$site`, `$pages`, `$dates`, `$menu`, `$body`, `$stylesheet` and `$search`, the search client's `<script>` |
| `site/templates/<template>.php` | One per Template. It sees `$page`, `$site`, `$pages`, `$dates` and `$menu` |
| `site/templates/<template>.<format>.php` | Optional: the same Pages as a Feed, in `ics`, `xml`, `json` or `txt` |
| `site/sections/<type>.php` | One per Section type. It sees `$section`, `$page`, `$site`, `$pages` and `$dates`. Leporello writes the `<section>` around it |
| `site/sections/<type>.css` | The Section type's styles |
| `site/sections/<type>.sample.json` | The Fields of one Section of the type, for the Kit preview, with the moment and the Pages it shows |
| `site/parts/<name>.php`, `<name>.css` | What several templates share: functions, and the styles of what they print |
| `site/scripts/<name>.js` | The Site's own JavaScript |
| `site/theme.css` | Type, spacing and shape for the whole Site. No colours |
| `assets/` | The design's own files, such as icons, logos and `fonts/` with their licences. A client's photos belong in `media/` |
| `content/`, `media/` | Pages, the Change log and the media library |
| `storage/`, `build/`, `public/` | Generated or private. Never commit them |

## Rules

- **Colours come only from the Tones** in `site/schema.php`, through `var(--bg)`, `var(--fg)`, `var(--muted)`, `var(--accent)`, `var(--on-accent)` and `var(--line)`. `build` refuses a colour literal and any Tone below WCAG AA. To change the colours of an element with `data-tone`, give it another Tone, not a `background` or `color` in CSS, which would win over half of the Tone where the contrast check can't see it.
- **A Section type's CSS stays inside it.** Start every selector with the type's class, such as `.hero .hero-titel`. Style each Variant through `.hero[data-variant="geteilt"]`, and every Variant needs a rule.
- **Nothing loads from another host.** No CDN, no Google Fonts and no external images. Put fonts in `assets/fonts/` and name them with relative `url()`s in `site/theme.css`.
- **Templates print values, never build HTML from them.** A value escapes itself. `$value->raw()` gives the unescaped string, for comparisons only. An image prints its tag with `$section->bild->img($sizes)`, which takes the alt text from the media library and loads lazily. Pass `fetchpriority: 'high'` for the one large image at the top.
- **Speak the Page's language.** `$page->lang()` and `$section->lang()` say which language is being rendered, for the words a template says itself: `<?= $section->lang() === 'de' ? 'geschlossen' : 'closed' ?>`. A form's own words are translated in the Schema, with `->translate('en', labels: ['name' => 'Name'])` on the form.
- **Read the clock only through `$dates`,** so cached pages change when a date passes. `$dates->hasPassed("{$zeitraum->bis}T24:00")` is true once that day has ended, and `$dates->dayHasPassed($page->start)` says the same for a date Field. For a copyright line, print `$dates->year()`: it re-renders the Pages once a year, where `$dates->now()` does so every midnight.
- **Don't hand-edit `page.json` or `media.json`.** If you must, run `vendor/bin/leporello adopt` afterwards so the Change log records it. Add files with `vendor/bin/leporello media:import <path>...`, which takes many files and whole folders in one run, names what it refused and gives the ID of a file the library already has: JPEG, PNG, WebP, GIF, PDF, MP3, M4A, WAV and MP4 with H.264. It removes the place a phone wrote into a photo or a film.

## Site Fields: what belongs to no Page

A phone number, an address, footer links, a slogan, social profiles, a banner: whatever shows on many Pages and belongs to none is a Site Field. Declare it in `->site(…)` in `site/schema.php`, and print it anywhere with `$site`:

```php
<?php /** @var \Site\SiteFields $site */ ?>
<a href="tel:<?= $site->telefon ?>"><?= $site->telefon ?></a>
```

- Never write such a text into `site/layout.php`, where the client can't change it, and don't put it on the home Page. The client finds the Site Fields in the panel as "Auf allen Seiten", above the Pages.
- They take every Field type but `Sections`, and they are translated like a Page's Fields. Lists such as footer links are `Items`.
- Their values are in `content/site/page.json`, which the first edit in the panel writes. Until then every value is empty, so ask `isEmpty()` before you print what goes around one.
- **Moving a text of a live Site out of a template:** a Deploy never touches Content, so the new Field is empty online until someone fills it. Print the old text as long as it is:

  ```php
  <?= $site->telefon->isEmpty() ? '04651 000000' : $site->telefon ?>
  ```

  Deploy that, fill in the Field in the panel under "Auf allen Seiten" and publish, then take the old text out of the template and deploy again.
- `$page->telefon` is a Field of the Page, `$site->telefon` one of the Site.

## What a value can tell you

Never cut a URL apart or type a title a second time. A cached Page renders again when anything it shows this way changes, and `check` knows every type.

| You need | Write |
|---|---|
| The Page above, or a breadcrumb | `$page->parent()?->title()`, `foreach ($page->ancestors() as $above)` |
| The Pages below or beside it | `$page->children()`, `$page->siblings()`, which holds the Page itself: `$page->isCurrent()` |
| A second level in the menu | `foreach ($item->page()->children() as $child)` |
| A Field of one of those Pages | `if ($child instanceof \Site\TerminPage)`, then `$child->start` |
| The title of a link's target | `$section->ziel->target()?->title()`, `null` for an external address |
| A download's type, size and date | `$datei = $section->ziel->file()`, then `$datei?->type()`, `$datei?->size()`, `$datei?->replaced()` |
| A recording, a film or a PDF | `File::make('ton', 'Aufnahme')->types('audio')` in the Schema, of `audio`, `video`, `pdf` and `image`. Its value is `null` or a file: `<?php if ($section->ton !== null): ?><audio controls src="<?= $section->ton->url() ?>"></audio>` |
| What a file Field's file is | `->title()`, `->caption()`, `->type()` as `MP3`, `->mime()` as `audio/mpeg`, `->size()` |
| An image's caption and credit | `$section->bild->caption()`, `$section->bild->credit()` |
| An image with a class, loaded first | `$section->bild->img('100vw', class: 'gross', fetchpriority: 'high')` |
| A date in your own format | `$page->start->format('D, d.m.Y')`, with day and month names in the Page's language |
| A table of contents | `foreach ($section->text->headings() as $heading)`, then `$heading->id`, `$heading->text`, `$heading->level` |
| The address of a Page's Feed | `$page->feed('ics')`, and `->absolute()` for a calendar or a feed reader |
| A canonical link or `og:image` | `$page->url()->absolute()`, `$page->bild->url()->absolute()` |
| Whether there is anything to print | `$section->titel->isEmpty()`, on every value but numbers, toggles, selects, lists and files |

A heading's `id` never holds an underscore, so give your own `id`s one, such as `suche_feld`.

## Parts, scripts and files of the design

Templates, the layout and parts name all three, and `check` finds a wrong name or argument.

- **A part** is a typed PHP function in the namespace `Site\Parts`: `<?php Site\Parts\seitenkopf($page->lang(), $page->title) ?>`. It sees only what you pass, `$dates` included. Each selector in `site/parts/<name>.css` starts with `.<name>`. Look at `site/parts/seitenkopf.php` first.
- **A script:** `<?= Site\script('galerie') ?>` loads `site/scripts/galerie.js`, on the Pages that print it only. It is a module: it runs once, after the HTML is read, and its variables are its own. It can't import another file (`build` refuses `import … from`, and an `import(…)` finds nothing), so put a library into the script that uses it.
- **A file:** `<?= Site\asset('icons/telefon.svg') ?>` is the URL of `assets/icons/telefon.svg`. It takes SVG, PNG, JPG, WebP and fonts. In a part, write `\Site\asset()`.
- **A changing name** needs its values in the type, as in `@param 'telefon'|'karte' $icon` for `"icons/$icon.svg"`.
- **Every Page must be readable without its scripts,** because the panel's preview runs none. Hide something only once its script is there: `galerie.classList.add('js')` in the script, then `.galerie.js .galerie-bild { opacity: 0 }`.

`site/parts/metadaten.php` prints the description, the canonical link and Open Graph. Extend it when a Template gets a Field that says it better.

## Adding a Section type

1. Declare it in `site/schema.php` with `SectionType::make()`, its Variants, its Tones and its Fields, and allow it in a sections Field.
2. Write `site/sections/<type>.php`, `site/sections/<type>.css` with a rule for each Variant, and `site/sections/<type>.sample.json` with a value for each Field. Missing values are `null`, and list items need an `it_` ID.
3. Run `check`, then `build`.

## News, events and other lists of Pages

Events are Pages of the Template `termin` and news are Pages of `neuigkeit`, so clients create, schedule and translate them like any other Page. A Template says how its Pages are kept, which matters once there are hundreds:

```php
Template::make('neuigkeit', 'Neuigkeit')->under('aktuelles')->newestFirst('datum')->fields(
    Text::make('title', 'Titel')->required(),
    Date::make('datum', 'Datum')->required()->default('today'),
)
```

- `->under('aktuelles')` keeps its Pages right under `content/aktuelles/`, so "+ Neue Seite" doesn't ask the client where news belongs. If a client moves that folder, a new Page may lie anywhere until you name the new path.
- `->newestFirst('datum')` lists them by that date Field in the panel, `$pages->of()`, `children()` and the menu. Without it, Pages stand as the client drags them and then by folder name, `jahrgang-5` before `jahrgang-10`.
- `->once()` is for a Template with one Page, such as the home Page or the legal notice.
- `->default(…)` on a Field of a Template is what a new Page starts with. A date Field takes `'today'`.

The Sections `termine` and `aktuelles` list the Pages, the events from the next one on:

```php
$termine = array_filter($pages->of(\Site\TerminPage::class), static fn ($termin): bool => !$dates->dayHasPassed($termin->start));
usort($termine, static fn ($a, $b): int => $a->start->raw() <=> $b->start->raw());
```

- `$pages->of()` gives the listed Pages of one Template that exist in the language being rendered, in the order the panel shows them, and with `newestFirst()` by that date across all folders. Drafts and unlisted Pages stay out, of the search too. `->search(unlisted: true)` on a Template lets the search find its unlisted Pages, such as an imprint that is in no menu, and the panel tells the client so. `->search(false)` keeps all its Pages out of the search. Filter in the template, and sort there only when a list needs another order.
- Each entry is that Page, typed as in its own template, and `$termin->url()` links to it.
- A date Field prints in the Page's language. `raw()` is the stored value, for `<time datetime>` and for sorting.
- Leporello renders the list again when one of the Pages changes and when a date it compared passes. You don't clear any cache.
- Leave `data-field` off a listed Page's values: it names Fields of the Page being shown.

### A long list, page by page

`->paged(10)` on the Template of the Page that shows the list gives it `/aktuelles/seite-2/` and so on, and `->filteredBy('neuigkeit', 'stufe')` gives each option of that select Field an address such as `/aktuelles/oberstufe/`. Visitors get them from the cache, where `?seite=2` would render anew each time.

```php
$stufe = $page->filter(); // the option, null for all
$liste = $page->paged(array_filter($pages->of(\Site\NeuigkeitPage::class), static fn ($n): bool => $stufe === null || $n->stufe === $stufe));
foreach ($liste->entries as $neuigkeit) { … }
for ($seite = 1; $seite <= $liste->count; $seite++) { … $liste->url($seite) … $liste->number … }
foreach (\Site\NeuigkeitPageStufeOption::cases() as $option) { … $page->filterUrl($option) … $option->label() … }
```

- Give `paged()` the whole list, filtered and in order. A Template without `->paged()` gets all of it back, so the Section `aktuelles` works on every Page.
- A Page of its own at the same address wins and hides that option, so `check` names a piece of news called `oberstufe`. Give it another address.
- Old addresses with a number need a line each in `site/redirects.php`: `foreach (range(2, 25) as $n) { $alt["/aktuelles?seite=$n"] = "/aktuelles/seite-$n/"; }`

### A calendar or RSS beside a Page

`site/templates/termine.ics.php` answers `/termine.ics` for the Page at `/termine/`, and so for every Page of the Template `termine`. It sees what `termine.php` sees and gets no layout.

- **A calendar:** `Calendar` escapes, folds and names the events. Copy `termine.ics.php`, and add `'LOCATION' => $termin->ort` beside `DESCRIPTION` if you have one.
- **RSS** in `aktuelles.xml.php`: values print themselves escaped, as in HTML. Start with `<rss`, without an `<?xml` line, which PHP would run. Dates are `<?= $dates->at($neuigkeit->datum)->format(DATE_RSS) ?>`, and URLs need `->absolute()`. Rich text goes in as `<?= htmlspecialchars((string) $neuigkeit->text) ?>`.
- **JSON and text:** `json_encode($page->title->raw())`. `raw()` is the plain value.
- Tell visitors and their programs about it: `<link rel="alternate" type="application/rss+xml" href="<?= $page->feed('xml')->absolute() ?>">`. A `webcal:` link, as in `termine.php`, subscribes instead of importing once.

## A custom Field type

`zeitraum` in `site/schema.php` is a range of whole days, such as a holiday closure. A custom Field type has three parts:

- `shape()`: what a value looks like, as JSON Schema. The panel builds its form from it.
- `validate()`: what the shape can't say, such as an end before the start. It returns a list of messages.
- `render()`: the plain text a value prints as, in the Page's language. Leporello escapes it.

A template prints the value with `<?= $sonder->zeitraum ?>` and reads its parts as `$sonder->zeitraum->von`, typed from the shape. Declare a new type with `FieldType::make()` in `fieldTypes()`, and use it with `Custom::make()->of('<type>')`.

## The Kit preview

`/panel/kit/` shows every Section type in every Variant and Tone it accepts, filled from its sample. It needs a panel login and is never indexed. The preview never shows the Site's own Pages or today's date, so it doesn't go stale. A sample names both itself, beside its Fields, and `check` asks for them when a template reads them:

- `"$now": "2026-12-21T10:00"` is the moment the Section shows at. A Section type that reads `$dates` needs it.
- `"$pages": [ … ]` holds the Pages `$pages` lists, each as a whole `page.json`. They are also the children of the Section's `$page`, which is empty otherwise.

Take screenshots of it at 390 and 1440 px wide to review a design change.

## Starting a client Site from this starter

- Put the client's domain first in `hosts` in `site/config.php`, and their mailbox under `smtp`.
- In `composer.json`, the repository points at the Leporello checkout this starter lives in. Leporello isn't on Packagist yet, so name its GitHub repository instead, and require a release:

  ```json
  "repositories": [{ "type": "vcs", "url": "https://github.com/HaukeSchnau/leporello" }],
  "require": { "php": "^8.3", "leporello/cms": "^0.1" }
  ```

- Replace the Tones, fonts, Content, Site Fields and media with the client's, and keep `check` and `build` passing.
- **Replacing an older website:** collect its addresses before it goes, from its sitemap, its redirects and its server log. Send each one that people still use to its new place in `site/redirects.php`, and `check` names those that lead nowhere:

  ```php
  return [
      '/ueber-uns.html' => 'pg_01MAC…',              // a Page, wherever clients move it
      '/?p=1003' => 'pg_01MAD…#anmeldung',           // an address with a query, and an anchor
      '/wp-content/uploads/plan.pdf' => 'md_01MAE…', // a file of the media library
      '/shop' => 'https://shop.example/',
  ];
  ```

- **The page for paths that lead nowhere** is the Page at `content/404/`. Create it in the panel with the address `404`, and write what helps a lost visitor. The menu, the search and the sitemap leave it out. Without it, a plain page answers.
