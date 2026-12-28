# Leporello

Leporello is a flat-file PHP CMS for small-business websites. It renders static pages, keeps its schema in code, and treats every edit as a change set. This glossary is the shared language for the people, agents and code that build it.

## Content

**Site**:
One client's website: its **Schema**, its templates, its **Content** and its **Change log**.
_Avoid_: project, installation

**Schema**:
The code that declares every **Template**, **Section type** and **Field** a **Site** may hold. It is the single source for the panel, validation and assistant tools.
_Avoid_: blueprint, model

**Page**:
One addressable document of a **Site**, built from one **Template**.
_Avoid_: entry, node, document

**Area**:
A **Template** whose **Pages** people work with by the dozen, such as news or events. The panel gives them a list of their own under the name the **Schema** says, and leaves them out of "Seiten".
_Avoid_: collection, section, module, content type

**Access**:
What an account may change, by its role, and so what of it it may read before that is online. It is decided in one place for the panel, the website's button and an **Assistant**.
_Avoid_: permission, ACL, policy

**Right**:
What a route of the panel's API asks of whoever calls it, such as that they may change the record in its address. Every route names one.
_Avoid_: scope, guard, middleware

**Place**:
Where a **Page** stands among the Pages of its folder, as an editor arranged them. Menus and lists follow it. A Page its **Template** lists by a date has none.
_Avoid_: position, sort order, weight

**Status**:
Who sees a **Page**: `listed` (public), `unlisted` (public for whoever has its link, named nowhere) or `draft` (not public). The panel never asks for it by a name of its own: it says whether the Page is online, and "Nur mit Link" is a setting.
_Avoid_: visibility (in code), state, published flag

**Template**:
A kind of **Page** declared in the **Schema**, with its own **Fields**. It may also say where its Pages lie, that a **Site** has one at most, and that they are listed by a date.
_Avoid_: page type, blueprint

**Field**:
A named, typed value on a **Page**, a **Section** or the **Site**.
_Avoid_: property, attribute

**Site Fields**:
The **Fields** that belong to the **Site** and to no **Page**, such as its phone number. The panel calls them what the **Schema** says, or "Auf allen Seiten".
_Avoid_: globals, settings, options

**Content**:
The **Pages** of a **Site** with the values of their **Fields**, and its **Site Fields**.
_Avoid_: data, entries

**Section**:
One part of a **Page**'s body. It belongs to one **Section type** and carries a **Variant** and a **Tone**.
_Avoid_: block, module, component, row

**Section type**:
One entry of the **Kit**, declared in the **Schema** with its own **Fields** and **Variants**.
_Avoid_: block type, component

**Feed**:
A **Page** in a second format for programs, such as the calendar at `/termine.ics` or the news as RSS at `/aktuelles.xml`. Its **Template** has a file for it, and it lives and moves with its Page.
_Avoid_: representation, output format, endpoint

**List path**:
An address below a **Page** where it shows another part of its list: a numbered page, `/aktuelles/seite-2/`, or the entries that chose one option, `/aktuelles/oberstufe/`. It is no Page of its own.
_Avoid_: pagination URL, route, archive, subpage

**Embed**:
An element placed inside the rich text of a **Section**, such as an image, a notice, a button or a download. It is declared in the **Schema** and has **Fields**, but no **Variant** or **Tone**.
_Avoid_: block, inline block, widget

**Field type**:
The kind of value a **Field** holds. Sites use a fixed core set, plus custom types that a **Site** declares as a named value shape.
_Avoid_: input type, control

**Media library**:
Every file of a **Site** that its **Content** refers to by ID: images, PDFs, sound and films, each with a title, a caption and other **Fields** of its own. The same bytes are in it once. The panel shows it as two lists, "Fotos" and "Dokumente", and never says Mediathek.
_Avoid_: assets, uploads folder, gallery

**Kind**:
What a file in the **Media library** is to a person: an image, a PDF, sound or a film. A file **Field** names the kinds it takes, and a new version of a file keeps its kind.
_Avoid_: format, MIME type, category

**Kit**:
The set of **Section types** a **Site**'s design offers. Clients compose pages only from the kit.
_Avoid_: library, component set, Baukasten (in code)

**Part**:
A function that several templates of a **Site** share, with the styles of what it prints. It sees only what its caller passes, and clients never see it in the panel.
_Avoid_: component, partial, snippet, block

**Crop**:
A shape the **Site**'s design cuts photos to, such as 3:2 on its cards. The **Schema** declares it once, with another shape for phones if need be; an image Field says which ones its photo is cut to, templates name it, and the panel shows those beside the photo.
_Avoid_: thumbnail, format, aspect ratio (as a noun for it)

**Focus**:
What of a photo stays visible wherever it is cut: a point, or the whole photo, with its edges' colours going on around it. It belongs to the photo, not to a place that shows it. The panel asks "Was immer zu sehen sein soll" and offers "Ganzes Foto zeigen".
_Avoid_: focal point, hotspot, anchor

**Entry**:
A list item or an **Embed** that only lists a file of the **Media library**: a **Field** it requires leads to the file, and besides it holds only short values such as a name. Deleting the file takes it along.
_Avoid_: reference, usage

**Asset**:
A file of a **Site**'s design that ships with its code, such as a font, an icon or a logo. A photo or a PDF that a client may replace is Content and lives in the media library.
_Avoid_: media, resource

**Variant**:
One of the fixed layouts a **Section type** offers.
_Avoid_: style, layout option

**Tone**:
One of the fixed background treatments from the **Site**'s palette. A **Section** has one of its own, or takes the one of its **Page** when its **Section type** offers none.
_Avoid_: color, theme

**Named colour**:
A colour or a gradient the **Site**'s design declares under a name, beside its **Tones**. Stylesheets use it, and a colour **Field** may offer it.
_Avoid_: swatch, token, variable

**Hidden Field**:
A **Field** that does not show at the moment, because another **Field** beside it holds a value at which it is not needed. It keeps its value. A hidden **Section** is something else: an editor hid it.
_Avoid_: conditional field, disabled field, dependent field

**Translation**:
A **Field** value in a language other than the **Site**'s source language. It records which source text it was made from. A whole list is one where each language has a list of its own.
_Avoid_: localization, locale copy

**Stale translation**:
A **Translation** whose source text has changed since it was made.
_Avoid_: outdated, out of sync

## Editing

**Change set**:
A group of **Field** changes, each with its value before and after, that is previewed, published, scheduled and reverted as one unit.
_Avoid_: draft, revision, commit, diff

**Proposal**:
A **Change set** that an **Assistant** authored and a person has not yet accepted.
_Avoid_: suggestion, pending edit

**Fact**:
A day, a time, a price, a phone number, an email address, a street or a name in a text, the same in every spelling.
_Avoid_: entity, token

**Leftover**:
A place that still gives a **Fact** as it was before a **Publish** put another in its place.
_Avoid_: stale value, inconsistency

**Assistant token**:
The credential an **Assistant** uses on behalf of one person. It can read and create **Proposals**, and may **Publish** only when that person allows it.
_Avoid_: API key, MCP key

**Change log**:
The ordered record of every **Change set** a **Site** has applied. History and time travel read it.
_Avoid_: history file, audit log, journal

**Version**:
What a **Page** or a file held after one entry of the **Change log**. The panel calls the list of them "Verlauf". Bringing one back makes it the person's draft.
_Avoid_: revision, snapshot, backup

**Trash**:
The deleted **Pages** and files that the **Change log** can still bring back. The panel calls it "Papierkorb", and shows each person the drafts they discarded there as well.
_Avoid_: recycle bin, archive, deleted items

**Publish**:
Apply a **Change set** to the live **Site**.
_Avoid_: save, deploy, go live

**Submission**:
What a visitor sent through a form on the **Site**. It is personal data, never **Content**, and is deleted when its retention period ends.
_Avoid_: message, entry, lead

**Surface**:
One way of editing the same **Content** in the panel: Formular (the fields card), Auf der Seite (the page canvas) or Abschnitte (the outline rail).
_Avoid_: mode, view, editor

**Assistant**:
A client's own AI chat assistant that edits a **Site** through its MCP server.
_Avoid_: agent, bot, AI, LLM

## Operations

**Export**:
Render every **Page** of a **Site** to static files.
_Avoid_: build, generate

**Deploy**:
Upload a **Site**'s code to its host. A deploy never touches **Content** or the **Change log**.
_Avoid_: publish, release

**Snapshot**:
A **Site**'s **Content** at one moment: its **Pages**, the pending **Change sets**, the **Change log** and the records of the **Media library**, without the files' bytes, accounts or **Submissions**.
_Avoid_: dump, export

**Backup**:
A complete copy of a **Site** away from its host, one per night: a **Snapshot**, every file of the **Media library** with its old versions, and accounts, **Submissions** and settings under a seal. A restore needs it, the **Site**'s code and the **Backup key**.
_Avoid_: snapshot, mirror, archive

**Backup key**:
The private key that alone opens the accounts and **Submissions** in a **Backup**. Its owner keeps it away from the host and from the machine that fetches the backups.
_Avoid_: password, backup token

**Fleet**:
Your control plane over every client **Site**: versions, backups, updates and scheduled triggers.
_Avoid_: dashboard, manager

## The panel's words

What the people who edit a **Site** read. A Site's own words come first: a school has "Nachrichten", an "Anmeldung", a "Mediothek" and an administration, so the panel uses none of those for a part of itself. It says "du", and names a thing by what a person wants with it.

**Bereich**: an **Area**, always under the name the Schema gives it, such as "Nachrichten" or "Termine".

**Seiten**: the **Pages** of no Area. "Startseite" is the home Page whatever its title.

**Dokumente**, **Fotos**: the **Media library** by **Kind**. The whole of it is "Fotos und Dateien".
_Avoid_: Medien, Assets

**Anfragen**: the **Submissions** of the Site's forms.
_Avoid_: Nachrichten, Posteingang

**Entwurf**: what someone changed or started and nobody else sees online yet: an editing **Change set**. "Noch nicht online" is the heading over all of them.
_Avoid_: Änderungssatz, Version

**Entwurf übernehmen**: make a colleague's draft one's own, to finish or publish (**Takeover** in code). The colleague is told.
_Avoid_: sperren, entsperren, since nobody is ever locked out

**Schritt zurück**: one step back in the draft. Nothing online changes.
_Avoid_: rückgängig

**Letzte Änderung zurücknehmen**: undo what the last **Publish** put online, at once. In the "Verlauf" it is **Diese Änderung zurücknehmen**, for any entry of the **Change log**. **Diese Fassung zurückholen** brings a whole **Version** back into the draft.
_Avoid_: Veröffentlichung zurücknehmen, which sounds as if the Page went offline

**Später veröffentlichen**: give a draft a time to go online by itself. What waits for its time is "geplant".
_Avoid_: einplanen, which sounds like the calendar

**Zurückgehalten**: what is planned and won't go online, or didn't, because whoever planned it may no longer change all of it. "Freigeben" lets it go on.
_Avoid_: blockiert, gesperrt, abgelehnt, since nobody decided against it

**Rückgängig**: only inside a message, and takes back what the message says.

**Fassung**: what a Page or file held at one time, a **Version**.
_Avoid_: Stand

**Jemandem zeigen**: let someone see a draft: one press copies a preview link, and who is on the team finds it on the start page without one.

**Team**: the accounts. "Team und Zugang" is the place for everything about people and settings, "Dein Zugang" for an editor.
_Avoid_: Konten, Benutzer, Verwaltung

**Blatt**: what an admin prints for someone who is invited, forgot their password or lost their phone, with a one-time link as a QR code. Whoever may never have seen one reads "ein QR-Code auf Papier" or "ein Blatt mit einem QR-Code" instead.
_Avoid_: Einladungslink, Token

**Die ganze Website bearbeiten**, **Zugänge verwalten**, **Nur Nachrichten und Termine bearbeiten**: what an editor, an admin and someone with the role `areas` may do. The last one names the Site's **Areas** in their order. "Rechte ändern" is the button that gives someone another of the three.
_Avoid_: Rolle, Redaktion, Admin, Inhalte bearbeiten, which says nothing beside the other two

**Zugang beenden**, **Wieder zulassen**: disabling an account and enabling it.
_Avoid_: sperren, freischalten, löschen, since everything the person did stays

**Zweiter Nachweis**: the second factor, where the panel needs one word. Otherwise it says what a person sees: "Gesicht, Fingerabdruck oder PIN" and "Code vom Handy", six digits from an app.
_Avoid_: zweiter Faktor, Authenticator-App as if everyone had one, Passkey without an explanation, Anmeldung alone, which a school's visitors look for too

**KI-Assistenten**: **Assistants**.
_Avoid_: Assistenten alone, who are people

**Technik**: the screen that says whether everything is all right, from the doctor check, the backups and the Site's warnings.

**Website-Betreuung**: whoever looks after the Site, and in the history what came from the CLI or `adopt`.
_Avoid_: Technik, Bestand
_Avoid_: Server
