# Agent instructions

This is a Leporello Site: Backstube Möwe, the reference client Sites copy from. Leporello is a flat-file PHP CMS. The Schema lives in code, Content lives in `content/` as one `page.json` per Page, and every edit to Content is a Change set.

## The loop: `check`, then `build`

Run both from this folder after `composer install`.

1. Change the Schema, a template, a stylesheet or a sample.
2. Run `vendor/bin/leporello check`. It builds the Schema dump and the typed template classes, runs PHPStan on `site/`, validates every Page and every sample against the Schema, renders every Page, each Template as a new Page and the Kit preview, and reports drift. It prints JSON and exits 1 when any list holds a problem.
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
| `site/embeds/<embed>.php` | One per Embed, an element inside rich text. It sees `$embed`, `$page` and `$site` |
| `site/parts/<name>.php`, `<name>.css` | What several templates share: functions, and the styles of what they print |
| `site/scripts/<name>.js` | The Site's own JavaScript |
| `site/theme.css` | Type, spacing and shape for the whole Site. No colours |
| `assets/` | The design's own files, such as icons, logos and `fonts/` with their licences. A client's photos belong in `media/` |
| `content/`, `media/` | Pages, the Change log and the media library |
| `storage/`, `build/`, `public/` | Generated or private. Never commit them |

## Rules

- **Colours come only from `site/schema.php`,** from the Tones, through `var(--bg)`, `var(--fg)`, `var(--muted)`, `var(--accent)`, `var(--on-accent)` and `var(--line)`. `build` refuses a colour literal and any Tone below WCAG AA. To change the colours of an element with `data-tone`, give it another Tone, not a `background` or `color` in CSS, which would win over half of the Tone where the contrast check can't see it.
- **Name each shape you cut photos to:** `->crops(Crop::make('karte', 'Karte', 3, 2)->onPhones('Karte am Handy', 1, 1))` on the Site, and `crop: \Site\Crop::Karte` in `img()`. The build writes the CSS, so leave `aspect-ratio` and `object-fit` out of your stylesheet. Say at each image Field which shapes its photo is cut to, `Image::make('foto', 'Foto')->crops('karte')`: the client then sees those beside the photo and says with one press what must stay visible. `check` names a Field that lacks one. The labels are theirs to read: name the place, as in "Karte" or "Titelbild".
- **When six roles are too few, name more colours:** `->colours(blau: '#1e3a4c', himmel: 'linear-gradient(135deg, var(--blau), #3b566a)')` on the Site gives every stylesheet `var(--blau)` and `var(--himmel)`. Set `color` and `background` in one rule, both to a named colour, and `build` holds the pair to WCAG AA. It can't see a pair split over two rules or inherited, a Tone's role beside a named colour, transparency, pictures or a `style` in a template: check those yourself.
- **A Section type's CSS stays inside it.** Start every selector with the type's class, such as `.hero .hero-titel`. Style each Variant through `.hero[data-variant="geteilt"]`, and every Variant needs a rule.
- **Nothing loads from another host.** No CDN, no Google Fonts and no external images. Put fonts in `assets/fonts/` and name them with relative `url()`s in `site/theme.css`.
- **Templates print values, never build HTML from them.** A value escapes itself. `$value->raw()` gives the unescaped string, for comparisons only. An image prints its tag with `$section->bild->img($sizes)`, which takes the alt text from the media library and loads lazily. Pass `fetchpriority: 'high'` for the one large image at the top. Give `$sizes` the width it really shows at, `'80px'` for a portrait, and a phone loads 240 px and not 960. Style the `img`. The `picture` around it has no box until your CSS gives it one, as in `.hero picture { display: block }`. So leave `picture` out of a reset such as `img, picture { display: block }`: in a grid or a flex row, the `picture` would take the place of the `img`.
- **Speak the Page's language.** `$page->lang()` and `$section->lang()` say which language is being rendered, for the words a template says itself: `<?= $section->lang() === 'de' ? 'geschlossen' : 'closed' ?>`. A form's own words are translated in the Schema, with `->translate('en', labels: ['name' => 'Name'])` on the form. Its thank-you and its button are `->thanks('Danke!', en: 'Thank you!')` and `->button('Anfrage senden', en: 'Send request')`; without them Leporello's own words stand there.
- **A new Page is empty.** The panel shows it as soon as it is created, when only its title and the Fields with a `->default(…)` have a value, required ones too. Ask `isEmpty()`, or `=== null` for a number, a select or a file, before you calculate with a value. `check` renders each Template this way and says "on a new Page" where one fails.
- **`100vh` works in the panel's preview** as on a visitor's screen, and so do `svh`, `dvh` and `html { height: 100% }`. A media query on the height or the orientation doesn't: the preview's frame is as tall as its page.
- **Read the clock only through `$dates`,** so cached pages change when a date passes. `$dates->hasPassed("{$zeitraum->bis}T24:00")` is true once that day has ended, and `$dates->dayHasPassed($page->start)` says the same for a date Field. For a copyright line, print `$dates->year()`: it re-renders the Pages once a year, where `$dates->now()` does so every midnight.
- **Don't hand-edit `page.json` or `media.json`.** If you must, run `vendor/bin/leporello adopt` afterwards so the Change log records it. Add files with `vendor/bin/leporello media:import <path>...`, which takes many files and whole folders in one run, names what it refused and gives the ID of a file the library already has: JPEG, PNG, WebP, GIF, PDF, MP3, M4A, WAV and MP4 with H.264. It removes the place a phone wrote into a photo or a film. It has no size limit, on purpose: a film above the 128 MB the panel's upload takes goes in this way.
- **After an update of Leporello,** `vendor/bin/leporello media:resize` brings the photos of a library from before to the widths the new release writes, and deletes those it no longer needs. Nothing breaks without it. From 0.1 it frees about a third of `media/`.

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

## Fields for the less common case

| You need | Write in the Schema |
|---|---|
| A colour the client picks | `Colour::make('farbe', 'Farbe')`. Offer the design's own with `->options(blau: 'Blau')`, each a name from `colours()`, and any other too with `->free()` |
| Several of a few options | `Select::make('tage', 'Tage')->options(mo: 'Montag', …)->multiple()` |
| A Field that is needed only sometimes | `Text::make('ortsname', 'Name des Ortes')->required()->when('ort', 'anderer')`, below the select or toggle it follows. While it is hidden it keeps its value, isn't required and is empty in the template |
| A Field that means something only beside a link, an image or a file | `Select::make('format', 'Format des Videos')->options(…)->whenFilled('video')`, below that Field |
| A date that may have a time | `Date::make('start', 'Beginn')->withTime(optional: true)`. `withTime()` alone asks for a time in every value. In the template `$page->start->hasTime()` tells an event that lasts all day, and `Calendar` writes it as one |
| The end of an event | `Date::make('ende', 'Ende')->withTime(optional: true)->after('start')`, below the date it ends. It never lies before the start, the panel asks for a time alone while both are on one day, and an event that moves takes its end along |
| A long form in parts | `->group('Kopfbereich')` on each Field of a part, one after the other. They stand under that heading |
| A Field about the Page rather than on it | `->setting()` on a Field of a Template, such as a text for search engines. It stands under "Einstellungen", beside the address |
| One background for the whole Page | Leave `tones()` off the Section types, and set the Tone on the Template: `->tone('dunkel')`, or `->toneField('grund')` for a select whose options are Tones. `<body data-tone="<?= $page->tone() ?>">` gives it to the layout. Such a Section then paints no background of its own, so `body[data-tone="dunkel"] { background: var(--himmel) }` in `site/theme.css` shows behind it |
| A list of anything | `Items::make('personen', 'Personen')->entry('Person')->fields(…)`. `entry()` is the word for one of them, and the button says "Person hinzufügen" |
| A list of sentences or words | `Items::make('punkte', 'Punkte')->fields(Text::make('satz', 'Satz')->required())`: one `Text` of one line and nothing else. It is typed like a list, Enter for the next one. Don't use a multiline `Text` with one per line |
| The address of another website, such as a social network | `Link::make('ziel', 'Adresse')->website()`. It takes nothing else, and the panel asks for the address alone |
| Many pictures | `Items` with one `Image` and at most two short Fields. The panel shows it as a grid, with each required `Text` or else the description below its picture |
| A list with other entries or another order per language | `Items::make('logos', 'Logos')->perLanguage()->fields(…)`. English shows the German list until someone gives it its own in the panel. The template prints it like any list |
| A table | `Items` with a Field for each column, printed as a `<table>`. There is no table Field |

A client may pick yellow, so text on a picked colour takes the one of black and white that reads on it:

```php
<p style="background: <?= $section->farbe ?>; color: <?= $section->farbe->readable() ?>">
```

## What a value can tell you

Never cut a URL apart or type a title a second time. A cached Page renders again when anything it shows this way changes, and `check` knows every type.

| You need | Write |
|---|---|
| The Page above, or a breadcrumb | `$page->parent()?->title()`, `foreach ($page->ancestors() as $above)` |
| The Pages below or beside it | `$page->children()`, `$page->siblings()`, which holds the Page itself: `$page->isCurrent()` |
| A second level in the menu | `foreach ($item->page()->children() as $child)` |
| A Field of one of those Pages | `if ($child instanceof \Site\TerminPage)`, then `$child->start` |
| A Field that several Templates have | `$page instanceof \Site\HasKurztext ? $page->kurztext : null`. `build` writes such an interface for each Field of a Template; of names that differ only in case, the first one gets it, and none whose name a class has, such as `HasContactPage` beside a Template `has-contact`. A part that needs two takes a `HasTitle&HasKurztext $page` |
| The title of a link's target | `$section->ziel->target()?->title()`, `null` for an external address |
| A download's type, size and date | `$datei = $section->ziel->file()`, then `$datei?->type()`, `$datei?->size()`, `$datei?->replaced()` |
| A recording, a film or a PDF | `File::make('ton', 'Aufnahme')->types('audio')` in the Schema, of `audio`, `video`, `pdf` and `image`. Its value is `null` or a file: `<?php if ($section->ton !== null): ?><audio controls src="<?= $section->ton->url() ?>"></audio>` |
| What a file Field's file is | `->title()`, `->caption()`, `->type()` as `MP3`, `->mime()` as `audio/mpeg`, `->size()` |
| An image's caption and credit | `$section->bild->caption()`, `$section->bild->credit()` |
| A photo cut to a shape of the design, which the Schema declares with `crops()` | `$section->bild->img('20rem', crop: \Site\Crop::Karte)` |
| A photo that a text beside it describes, such as a partner's logo and name: the text is its `alt`, and nobody is asked to describe the file | `Image::make('logo', 'Logo')->describedBy('name')` in the Schema |
| A photo as a CSS background | `style="background-image: url(<?= $page->foto ?>); background-position: <?= $page->foto->position() ?>"` |
| An image with a class, loaded first | `$section->bild->img('100vw', class: 'gross', fetchpriority: 'high')` |
| A language switch | `foreach ($page->languages() as $language)`, then `$language->lang`, `$language->url`, `$language->isCurrent()`. The layout has one, on Pages that exist in more than one language. Nothing sends a visitor to their browser's language by itself |
| A date in your own format | `$page->start->format('D, d.m.Y')`, with day and month names in the Page's language |
| A table of contents | `foreach ($section->text->headings() as $heading)`, then `$heading->id`, `$heading->text`, `$heading->level` |
| The address of a Page's Feed | `$page->feed('ics')`, and `->absolute()` for a calendar or a feed reader |
| A canonical link or `og:image` | `$page->url()->absolute()`, `$page->bild->url()->absolute()` |
| Several options | `foreach ($section->tage as $tag)`, then `$tag->label()` |
| The Page an Embed is on | `$page` in `site/embeds/<embed>.php`, beside `$embed` |
| Whether there is anything to print | `$section->titel->isEmpty()`, on every value but numbers, toggles, selects, lists and files |

A heading's `id` never holds an underscore, so give your own `id`s one, such as `suche_feld`.

## Parts, scripts and files of the design

Templates, the layout and parts name all three, and `check` finds a wrong name or argument.

- **A part** is a typed PHP function in the namespace `Site\Parts`: `<?php Site\Parts\seitenkopf($page->lang(), $page->title) ?>`. It sees only what you pass, `$dates` included. Each selector in `site/parts/<name>.css` starts with `.<name>`. Look at `site/parts/seitenkopf.php` first.
- **A script:** `<?= Site\script('galerie') ?>` loads `site/scripts/galerie.js`, on the Pages that print it only. It is a module: it runs once, after the HTML is read, and its variables are its own. It can't import another file (`build` refuses `import … from`, and an `import(…)` finds nothing), so put a library into the script that uses it.
- **A file:** `<?= Site\asset('icons/telefon.svg') ?>` is the URL of `assets/icons/telefon.svg`. It takes SVG, PNG, JPG, WebP and fonts. In a part, write `\Site\asset()`.
- **A changing name** needs its values in the type, as in `@param 'telefon'|'karte' $icon` for `"icons/$icon.svg"`.
- **A script that sets a start state,** such as what it fades in later, runs after the first paint, so the page flashes. Print it in the `<head>` of `site/layout.php` with `<?= Site\script('start', blocking: true) ?>`, and the browser shows nothing until it ran. That holds up the whole page, so keep such a script short, print it only where it is needed (`if ($page instanceof \Site\HomePage)`) and leave the rest to a plain one. In a Template or a Section it is too late and changes nothing.
- **Every Page must be readable without its scripts,** because the panel's preview runs none. Hide something only once its script is there: `galerie.classList.add('js')` in the script, then `.galerie.js .galerie-bild { opacity: 0 }`.
- **What a script places needs a resting place in CSS,** where it stands without the script: a slider's pictures side by side in a row that scrolls, a counter's last number as the text, a pinned scene as an ordinary Section. A person edits the page as it looks at rest.
- **Split a text into words or letters in the script,** not in the template: `titel.innerHTML = …` from `titel.textContent`. The preview then shows the whole text, and a click on it opens its Field. A text that a template takes apart belongs to no Field any more.

`site/parts/metadaten.php` prints the description, the canonical link and Open Graph. Extend it when a Template gets a Field that says it better.

### Styles that several Sections share

`build` puts `site/theme.css` first, then each `site/parts/*.css`, then each `site/sections/*.css`, so the later one wins at the same specificity. A design that brings its own class names, such as an older website's, goes into them like this:

- **Classes that stand alone go into `site/theme.css`,** the only file that takes any selector: `.btn`, `.container`, the headings, the spacing.
- **A component with parts of its own goes into `site/parts/<class>.css`,** one file for each class, also without a `.php` beside it. Each selector starts with that class. Names such as `teaser__titel` nest in it, and a modifier stands beside it:

  ```css
  .teaser {
  	border: 1px solid var(--line);

  	.teaser__titel { font-weight: 700; }
  }

  .teaser.teaser--gross { padding: 2rem; }
  ```

- **What only one Section type uses goes into its own stylesheet,** below its class.

## The menu

`$menu` holds every listed Page at the top of the Site, and the home Page is always its first entry. "Nur mit Link" in the panel takes a Page out of lists, cards and the search too, so it is the wrong switch for a Page that should only leave the menu. Give its Template a switch of its own, name it with `->menuField('ohneMenue', hides: true)` on the Template, and leave out both in the layout. The panel then asks one question, "Wo finden Besucher die Seite?", with "Im Menü", "Nicht im Menü" and "Nur mit Link":

```php
Toggle::make('ohneMenue', 'Nicht im Menü zeigen')->help('Die Seite steht weiter auf Karten, in Listen und in der Suche.')
```

```php
<?php foreach ($menu as $item): ?>
<?php $seite = $item->page() ?>
<?php if ($seite instanceof \Site\HomePage || ($seite instanceof \Site\HasOhneMenue && $seite->ohneMenue)) continue ?>
<a href="<?= $item->url ?>"><?= $item->title ?></a>
<?php endforeach ?>
```

Name such a switch by what it turns off. A Page from before has no value for it, which counts as off, so nothing changes until someone sets it.

## Adding a Section type

1. Declare it in `site/schema.php` with `SectionType::make()`, its Variants, its Tones (none when it takes the Page's) and its Fields, and allow it in a sections Field.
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
- `->area('Aktuelles', new: 'Neuigkeit schreiben', icon: 'news')` gives them a list of their own in the panel. It also lets an admin invite someone who may change the Pages of the Areas and nothing else of the Site.
- `->once()` is for a Template with one Page, such as the home Page or the legal notice.
- `->description('…')` says what its Pages are for, in a few words. The panel shows it where a new Page may become one of several kinds.
- `->default(…)` on a Field of a Template is what a new Page starts with. A date Field takes `'today'`.

The Sections `termine` and `aktuelles` list the Pages, the events from the next one on:

```php
$termine = array_filter($pages->of(\Site\TerminPage::class), static fn ($termin): bool => !$dates->dayHasPassed($termin->start));
usort($termine, static fn ($a, $b): int => $a->start->raw() <=> $b->start->raw());
```

- `$pages->of()` gives the listed Pages of one Template that exist in the language being rendered, in the order the panel shows them, and with `newestFirst()` by that date across all folders. Drafts and unlisted Pages stay out, of the search too. An unlisted Page, "Nur mit Link" in the panel, is named nowhere, in no menu, list, search or sitemap. A Page that only the menu lacks, such as an imprint, is listed, with `->menuField('imMenue')` for a toggle of the Site's own that the layout reads; what else the templates do with it goes into the toggle's `help()`, which the panel shows where someone chooses. `->search(false)` keeps all its Pages out of the search. Filter in the template, and sort there only when a list needs another order.
- Each entry is that Page, typed as in its own template, and `$termin->url()` links to it.
- A date Field prints in the Page's language. `raw()` is the stored value, for `<time datetime>` and for sorting.
- Leporello renders the list again when one of the Pages changes and when a date it compared passes. You don't clear any cache.
- Leave `data-field` off a listed Page's values: it names Fields of the Page being shown.

### Posts that belong to Pages

To let editors put a post on several Pages, add this Field to `neuigkeit` in `site/schema.php`. Use the Template names the editor can choose from. Leave out `of()` for all Templates or `max()` for any number of Pages.

```php
\Leporello\Schema\Pages::make('gehoertzu', 'Gehört zu')->of('seite')->max(5),
```

On the post, loop over `$page->gehoertzu` for the public Pages in the order chosen. The choice holds for every language. To show the posts on each chosen Page, put this in its template.

```php
<?php foreach ($pages->naming(\Site\NeuigkeitPage::class, $page, 'gehoertzu') as $post): ?>
    <a href="<?= $post->url() ?>"><?= $post->title ?></a>
<?php endforeach ?>
```

The list follows `of()` for language, Status and order. Publishing a post updates every list it joins or leaves.

### A long list, page by page

`->paged(10)` on the Template of the Page that shows the list gives it `/aktuelles/seite-2/` and so on, and `->filteredBy('neuigkeit', 'stufe')` gives each option of that select Field an address such as `/aktuelles/oberstufe/`. Visitors get them from the cache, where `?seite=2` would render anew each time.

```php
$stufe = $page->filter(); // the option, null for all
$liste = $page->paged(array_filter($pages->of(\Site\NeuigkeitPage::class), static fn ($n): bool => $stufe === null || $n->stufe === $stufe));
foreach ($liste->entries as $neuigkeit) { … }
for ($seite = 1; $seite <= $liste->count; $seite++) { … $liste->url($seite) … $liste->number … }
foreach (\Site\NeuigkeitPageStufeOption::cases() as $option) { … $page->filterUrl($option) … $option->label() … }
```

- `$page->filterUrl(null)` leads back to all entries, and `$page->pageNumber()` says which page of the list this is, in the layout too.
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

## Starting a client Site

`leporello new <folder>` starts an empty one (the README's "Starting a Site"). Copy the Section types, parts and templates you want from this starter into it. To begin with a copy of the whole starter instead:

- Put the client's domain first in `hosts` in `site/config.php`, and their mailbox under `smtp`.
- In `composer.json`, the repository points at the Leporello checkout this starter lives in. Leporello isn't on Packagist yet, so name its GitHub repository instead, and require a release:

  ```json
  "repositories": [{ "type": "vcs", "url": "https://github.com/HaukeSchnau/leporello" }],
  "require": { "php": "^8.3", "leporello/cms": "^0.1" }
  ```

- Replace the Tones, fonts, Content, Site Fields and media with the client's, and keep `check` and `build` passing.
- **Importing English texts:** write each Translation as `"title": {"value": "Bread baking class"}` under `translations.en`, without a `source`. Then run `vendor/bin/leporello translations:stamp`, which works out each `source` from the German beside it. It exits with 1 and names each text that translates nothing. Never work out a `source` yourself.
- **Replacing an older website:** collect its addresses before it goes, from its sitemap, its redirects and its server log. Send each one that people still use to its new place in `site/redirects.php`, and `check` names those that lead nowhere:

  ```php
  return [
      '/ueber-uns.html' => 'pg_01MAC…',              // a Page, wherever clients move it
      '/?p=1003' => 'pg_01MAD…#anmeldung',           // an address with a query, and an anchor
      '/wp-content/uploads/plan.pdf' => 'md_01MAE…', // a file of the media library
      '/shop' => 'https://shop.example/',
  ];
  ```

## Moving a website to Leporello

An importer is a script you write for the one website: it reads the old pages and writes `page.json` files. Work in this order.

1. **Start with `leporello new`,** so the hidden `content/.changes/format.json` is there, and declare the Schema the old pages need.
2. **Import the files first:** `vendor/bin/leporello media:import <folder>`. Its JSON lists each file with its `md_` ID, which the Pages name. The bytes decide a file's type, so a JPEG named `.png` goes in as a JPEG. `refused` lists what didn't go in and why. A second run stores nothing twice.
3. **Write the Pages,** one `content/<path>/page.json` each, over the home Page from `new`. Take the format of that file as the pattern. Every Page needs a `pg_` ID and every Section a `se_` ID, a prefix and a ULID. Derive each ID from something that stays, such as the old page's own ID, so the next run writes the same ones: with new IDs, it would delete every Page and create another. `vendor/bin/leporello richtext:from-markdown <file>` prints the rich text for a Markdown file.
4. **Run `vendor/bin/leporello check`** and fix the importer until it lists nothing.
5. **Run `vendor/bin/leporello adopt --all`.** It records every Page and file as it is now, and the history starts there. Plain `adopt` answers `clean` after a first import, because the Change log doesn't know the Pages yet.
6. **After every further import,** run `check` and `adopt --all` again. Without it, a webspace keeps showing the cached old Pages and the search keeps the old words. What someone edited in the panel meanwhile, the import has overwritten, so stop importing once the client edits.
7. **Send the old addresses to their new places** in `site/redirects.php`, as described above, before the first Deploy.

"Rückgängig" can't undo `adopt --all`, since that would delete the Site. To start over before the first Deploy, delete `content/.changes/log/` and run it again.

## The page for paths that lead nowhere

It is the Page at `content/404/`. Create it in the panel with the address `404`, and write what helps a lost visitor. The menu, the search and the sitemap leave it out. Without it, a plain page answers.
