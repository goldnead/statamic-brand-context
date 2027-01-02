# Changelog

## Unreleased

### Added: brand theme fields (font, radius)
- `settings.identity.font` (or `brand-context.identity.font`): a font family list such as `Georgia` or `Alegreya Sans, Georgia`, put in front of the system stack returned by `BrandIdentity::fontStack()`. Every word must start with a letter (letters, digits, hyphens), so `Source Sans 3` is ignored, as is anything else. No web font is loaded.
- `settings.identity.radius`: corner radius in pixels (`8` or `8px`), read with `BrandIdentity::radius()`, `null` when unset. Colours already exist (`ink`, `accent`, `paper`, `muted`).
- Without these values nothing changes. No migration. `toArray()` is unchanged.

### Changed: multi-brand only, breaking risk
- **`HasBrand` refuses to create a record without a brand.** In multi-brand mode, with no current brand and no brand id on the model, `creating` now throws `NoCurrentBrand` instead of stamping the default brand. Reads are fail closed in that state, so the row used to land where nobody looking at the right brand could see it (unknown token, queue job without payload after `forget()`). Not affected: single-brand installations (always have a current brand), `BrandContext::withoutBrandScope()`, `fail_mode: open`, and models that carry an explicit brand id. Jobs and commands that create branded rows must run inside `BrandContext::runFor()` or set the brand id.
- **`RunsForEachBrand` no longer stops at the first failing brand.** Every brand runs; an exception in one is reported and counted as a failure, the exit code is the first non-zero one, and a summary line says how many brands ran without error and which did not. `--brand=<id>` no longer compares the integer column with a handle string (a type error on Postgres).

### Fixed
- Settings navigation: an addon whose parent entry (or its section) the user hid in their nav preferences is listed on the general settings page again. Before, its settings disappeared from the sidebar altogether.
- `NamespaceSettings::overrides()`: an unreadable settings table no longer leaves a worker on config values for the life of the object. The empty result is not memoized, the next read is tried after 5 seconds, and the error is reported once per object. Before, it was swallowed silently and kept.

### Fixed: `GuardSetup` showed the setup screen to a signed-in user the route's own `can:` check refuses
The middleware stands ahead of `SubstituteBindings`, and the kernel runs `Authorize` (`can:`) behind it. On a database whose tables were missing, a Control Panel user without the permission for the page therefore got the setup screen, with the table names, instead of the refusal. The route's own `can:` checks now run first, after the login check and only when the screen is about to be shown. Routes without a `can:` and installs with all tables present are unchanged. No migration, no new config key. Limits: a `can:` whose arguments name a route parameter (`can:update,post`) is not replayed, because before `SubstituteBindings` the parameter is still the URL's string; and a `can:` inside a custom middleware group is not looked into (the Control Panel's own groups are replayed as before).

## 1.27.1 — 2026-11-16

### Fixed: the `MailPreview` tests read the output by string, which broke on libxml 2.14 and later
CI had been red since 28.10.2026 on three `MailPreview` tests. The runners (ubuntu-26.04) build PHP against libxml 2.15.2; local machines and the
production container run 2.9.14. Checked by running the unchanged `MailPreview` on both: no fetch gets through on either (about 60 vectors: `src`,
`srcset`, `lowsrc`, `background`, `url()`, `@import`, `image-set()`, escapes, `<picture>`, `<svg>`, frames, forms, raw text elements). What differs is how
the parser reads odd markup, which the tests had pinned to 2.9:

- `<scr<script>ipt>` is one inert element named `scr<script` in libxml 2.14+ (a browser reads it the same way), so the string `<script` appears in the
  output without a script element. The test now looks at element names.
- `<picture><source …><img src>` keeps the `img` in 2.14+, where 2.9 dropped it. The source is blocked and counted either way; the test now accepts both.
- A style attribute whose value contains its own double quotes (`@\69mport "…"`) was never a well-formed attribute; 2.15 turns the pieces into attribute
  names. The test now escapes the value.

### Fixed: `@import"…"` without a space was not cut by the first layer (all libxml versions)

`prepare()` cut `@import` only when whitespace followed it; CSS allows `@import"https://…";` and `@import'…';`. The text stayed in the prepared
HTML. The frame's CSP (`default-src 'none'`) still blocked the fetch, so nothing loaded in the preview, but the first layer is meant to hold alone.
It now cuts the import whatever follows the keyword.

## 1.27.0 — 2026-11-16

### Added: `GuardSetup` middleware (`brand.setup-guard`), the setup screen for CP detail pages

A listing guards a missing table with `Setup::guard()` and shows a sentence instead of an HTTP 500. A detail route that takes its model by type
hint (`edit(Funnel $funnel)`) never got that: `SubstituteBindings` runs the query before the method begins, and the query is what throws.
`GuardSetup::using(Setup::class, 'Funnels', 'funnels', 'funnel_steps')` is the middleware string for such a route. It asks the addon's own
`Setup::guard()` first, so the detail page shows the same screen as the listing and the reason still goes to the log. The package registers it
ahead of `SubstituteBindings` in the kernel's middleware priority, which is what a route-level middleware needs to run before the binding.

- On a migrated install it costs one table check and nothing else. Only when a table is missing does it act, and then, in the Control Panel, it
  first runs what its position makes the request skip: what follows `SubstituteBindings` in the `statamic.cp` group, then the whole
  `statamic.cp.authenticated` group (only those the route itself carries). So the login check, locale, permissions and the shared navigation are in place, a stranger gets the login
  redirect instead of the table names, and the guard writes no log line for anonymous requests.
- Known limit: the route's own `can:` middleware runs after the binding, so a user who may open the Control Panel but not this page sees the setup
  screen (and the table names) on an unmigrated install, where the listing would have said 403.
- The tables passed to `using()` are the check; the addon's `guard()` decides what the screen is. List the tables the page's query touches.
- It renders nothing itself. The screen, its translations and the log line stay in the addon.
- If the kernel's priority list cannot take it ahead of `SubstituteBindings` (a custom HTTP kernel), the provider reports it (and throws in `local` and `testing`).
- A database that is down is still a 500: that is an outage, not an unfinished setup.
- A setup class without a public static `guard()` throws `InvalidArgumentException` on the first request, not a silent pass.

## 1.26.0 — 2026-10-21

### Added: `PersonSources::describe()`, which sources did not speak

`describe($key, $user)` returns the person and `missing`: the sources this user may not read and the ones that failed. A copy that is silent about a
part reads as "she has no access" where the truth is "not read"; a screen can now say so. `state()` is unchanged.

### Known limits of the dry run for a known person

- What a purchase after a mail gives her counts for the steps of the purchase's own way (the product and what it hands on), not for the
  steps that follow the same mail on the automation's own line, which are planned alongside it.
- The actions chosen after a marketing mail that an earlier unsubscribe silences stay on the way as lines.
- Two mails of one object with the same subject and no step share an action key; an action chosen for one applies to both.

## 1.25.0 — 2026-10-21

### Added: a real person for the dry run ("as it is for person X"), read only

`Contracts\ProvidesSimPersons` and `Simulation\PersonSources` (a singleton): a place that knows part of a real person registers itself in
`boot()`. The CRM finds her (`searchPersons()`, `identifyPerson()`) and says what it knows (`contact.tags`, `contact.status`, whether she asked
not to be written to); the access addon says which access she holds; the automations addon which automations she has been through
(`personFacet(identity)`). `PersonSources::search($query, $user)` and `state($key, $user)` put a `SimPerson` together in memory. Each source is
guarded by its own right for the signed-in user (what she may not read from one addon is left out, the rest still comes), a source that fails costs
only its own part and is logged with its name and the exception class, never with what it was asked about. Nothing is written or kept.
A person who already asked not to be written to has her marketing mails silenced from the start of the way.

## 1.24.0 — 2026-10-21

### Added: what the test person does, what she was given, and why

- `SimAction` (buy, click, unsubscribe) and `SimPerson::known(actions: …)`: what the operator lets the person do after a mail,
  tied to the mail by `Simulator::mailKey($owner, $meta, $label)` (the object and its step, or its subject). A purchase is
  handed to the product on the map (a line "buys: …" and the product's own answer), a click is a line, an unsubscribe silences
  the effects whose `meta.marketing` is true after it (they become a "stop" line), on whatever branch they stand. Nothing is
  bought, clicked or unsubscribed; at most 12 actions, the delay at most a year.
- The person's state follows her along the way: an `Effect::access()` with `meta.slug` is held by what comes after it, and she
  has "run" an automation once she is in it (`SimPerson::hasAccess()`, `hasRun()` answer for the next provider).
- Every entry of `timeline()` carries `why`: the cards it was reached through (with the event or the connection's label) and the
  decisions taken, oldest first, at most six. Input edges may carry a `label`.

## 1.23.0 — 2026-10-21

### Added: the mail of the dry run, made safe to look at

- `Simulation\MailPreview::prepare($html)` takes a mail apart so that looking at it does nothing: scripts, frames, objects, event
  attributes, `<base>`, meta refresh and every element's source are removed (a blocked image keeps its address in
  `data-sim-src`), a link keeps its text and its address (`data-sim-href`) but points nowhere (`href="#"`), CSS is cut of `url()` and
  `@import`, and CSS written to hide a fetch (escapes, comments in a function name, `image-set()`, `src()`) is dropped instead of
  matched. Control characters are taken out of an address before its scheme is read. The links come back as data, the blocked
  images as a count.
- `MailPreview::frame($prepared)` wraps the result as a whole document with a Content-Security-Policy that allows nothing but inline
  styles and data images, to be shown in an iframe with an empty `sandbox`.
- `MapObjectRegistry::mailPreview($type, $id, $meta, $person)`: asks a provider's optional
  `mailPreview(string $id, array $meta, SimPerson $person): ?array` (`subject`, `html`, `from`) and cleans whatever it hands over.
  `Simulator::timeline()` entries now carry `owner` (`type:id`), so a screen can ask the owner of a mail for it.

## 1.22.0 — 2026-10-21

### Added: the dry run for one known person

- `Simulator::starts($nodes, $edges)`: where a way can begin on the map (every object nothing points at, with the event
  its provider names; an object with no entry but a connection leading on begins with `started`).
- `Simulator::timeline($nodes, $edges, $start, $person, $user)`: what happens to one known person from one start, every
  effect in the order it happens with the day it falls on. A known person has an answer for every condition, so there is
  no fork after a mail and the providers decide instead of branching; what a provider cannot decide it says as
  "effect unknown". A provider that forks anyway shows its alternatives in the one line.
- `Effect::DECISION` (`Effect::decision($question, $answer, $children)`): the way a known person took at a question, and why.

## 1.21.0 — 2026-10-21

### Added: dry run ("Probelauf") planner on the map

`Goldnead\BrandContext\Simulation\Simulator::tree($nodes, $edges, $person, $user)` plans the tree of every way
through a map without doing anything: no mail, no job, no event, no write. It starts at the objects nothing
points at, asks the owning addon what it would do, hands events on along the map's connections, adds the fork
after every mail (opened, clicked, bought, nothing), merges alternatives that lead to the same place and caps
the tree (400 nodes, "n more ways"). Cards no path reaches are reported in `stats.unreached`. A hand-drawn note
and a `waits_for` line are not ways a person can take and are not followed; a call that names its receiver is
followed even when the map does not show the receiver (`meta.off_map`); a loop of calls begins where its own
provider says it begins and stops at the second visit.

Two optional provider halves, found with `method_exists` like `details()`, so no existing provider changes:

- `paths(string $id): list<SimEvent>`: where a path can begin at the object (`ProvidesMapPaths`).
- `react(string $id, SimEvent $event, SimPerson $person, CarbonImmutable $at): list<Effect>`
  (`ProvidesMapSimulation`), with `simulationAuthorized(string $id, $user): bool`. A provider with `react()` but
  without `simulationAuthorized()` is refused, as with `details()`.

New value objects `SimEvent`, `SimPerson` (made-up or a read-only copy of a real person's state; unknown means
"fork at every condition"), `Effect`. `MapObjectRegistry` gained `paths()`, `react()`, `canReact()` and
`simulationAllowed()`.

## 1.20.0 — 2026-10-21

### Added: optional `details()` on map providers

`MapObjectRegistry::details($type, $id, $period)` asks a provider for richer panel content (facts and
short lists, e.g. a course's lessons or an automation's mails). The provider adds a public
`details(string $id, MapPeriod $period): ?array` without touching the interface; the registry finds it with
`method_exists`, cleans the blocks (known kinds only, at most 12 list items, safe links) and answers null for
providers without it, unknown ids or failures. No change for existing providers.

`MapObjectRegistry::detailsAllowed($type, $id, $user)` asks the provider's optional
`detailsAuthorized(string $id, $user): bool`. A provider that has `details()` but no
`detailsAuthorized()` is refused, so reading details is never open by default.

### Fixed: the map's period wording is translated

`MapPeriod::label()` ("last 30 days") now comes from `brand-context::messages.map_period_days`, with a German
line ("letzte 30 Tage"), instead of an untranslated JSON key.

## 1.19.0 — 2026-10-20

### Added: `ProvidesMapConnections`, connection rules and audit on the registry

The map can now write a real connection, not only draw one. `ProvidesMapConnections` documents five
public methods an addon adds to its existing map provider: `connectionRules()`,
`connectionAuthorized()`, `connectionPreview()`, `connect()` and `disconnect()`, all with plain
array signatures. The registry finds them with `method_exists`, so an addon does not reference the
interface and keeps running against an older brand-context.

`MapObjectRegistry` gains `connectionRules()` (collected per provider, a failing provider costs only
its own rules, the first rule per from, to and kind wins), `ruleFor()`, `previewConnection()` and
`applyConnection()` (rule, permission, preview, write, audit, and an `undo` payload). Every connect
and disconnect is audited with who, when, what, before and after: through `statamic-activity` when
installed, otherwise to the log. A failing audit never rolls the write back. No change for existing
providers.

`previewConnection()` now takes the user and refuses with `AuthorizationException` like the write
does. `applyConnection()` takes the `before` the user confirmed and throws `ConnectionConflict` (a
`DomainException`, nothing written) when the field has changed since. A disconnect may return
`restore` (what it removed); the undo carries it back into `connect()` so the exact thing returns.
`MapEdge` gains `ownerType` (the provider that derived it) so the map offers "release" only to the
owner of the line. The audit keeps only the user id (no email, no name): into `statamic-activity`
with a real `Identity` as actor, or, when that is not installed or keeps nothing, into the new
`map_connection_audits` table (run `php artisan migrate`).

**Merge order of the map stack:** brand-context (this) first, then the funnels map part 1, then the
addons (lead-magnets, offers, automations, products, marketing), funnels last. The addons need this
release (>= 1.19) for connections; they check `method_exists` and show no connection handles on an
older brand-context.

## 1.18.0 — 2026-10-19

### Added: `ProvidesMapEdges` and `MapEdge`

The map can now draw connections, not only objects. A provider that also implements
`ProvidesMapEdges` returns the edges it can derive from its own fields (`from`, `to`, `kind`,
`label`, `derivedFrom`, optional `dashed` and `toLabel` for a target that no longer exists).
`MapObjectRegistry::edges()` collects them from every provider, de-duplicates by key and isolates a
failing provider. Edges are computed, never stored. No change for existing providers.

`MapObject` gains an optional last argument `problems` (list of strings): broken references the
object itself carries, which the map shows as a red mark on the card.

## 1.17.0 — 2026-10-18

### Added: `ProvidesMapObjects` and `MapObjectRegistry`

A shared contract so a map (the funnels map view) can point at objects in other addons without
knowing them: `type()`, `typeLabel()`, `objects()`, `find()`, `metric()`. Value objects
`MapObject`, `MapMetric` (value, what is counted, period), `MapPeriod`, `MapLookup`
(found / missing / unavailable). Providers register in `boot()`; a provider that throws is
logged and costs only its own card. No change for existing addons.

## 1.16.0 — 2026-10-17

### Changed: settings in the sidebar, next to the addon's own navigation

Instead of one entry per addon in the "Settings" section (about 25) and a tab bar with as many tabs:

- An addon with its own Control Panel navigation names it through the optional
  `settingsNavParent()` (`[section, name]` of its `Nav::extend()` entry) and gets a sub-item
  ("Einstellungen") under that entry. The page behind it (`?section=<namespace>`) shows only that
  addon, without a tab bar, titled with the addon's name.
- All other addons share one general page, "Addon-Suite": a single entry under "Settings", tabs
  only for those addons.
- Fallback: if the parent entry cannot be found at run time, or the user may not see it, the addon
  appears on the general page instead. Never an addon without access.
- The `Nav::extend()` callback is registered from `booted()`, so the addons' own entries come
  before it.
- `SettingsRegistry::navParent()`, `Settings\NavPlacement`. No interface break: the method is
  documented, not declared.

### Known limitation

- A navigation entry the user hides through their own nav preferences also hides the settings
  sub-item below it, and the addon is then not listed on the general page either. The settings
  stay reachable through `?section=<namespace>`.

### Upgrading

- No migration, no new config key. Addons that declare `settingsNavParent()` need this version for
  the sub-item; older versions ignore the method.

### Build

- CP bundle rebuilt against statamic/cms 6.36.0.

## 1.15.1 — 2026-09-25

### Docs

- README: the settings layer and its optional methods (`settingsTitle()`, `settingsOrder()`,
  `settingsIcon()`) with their defaults. No code change.

## 1.15.0 — 2026-09-25

### Added

- Optional `settingsTitle()` on a settings provider names its sidebar entry and tab. Without it the addon's name is used, as before. Until now the name was the only way, so an addon that wanted "Postfach-Einstellungen" there translated its own name globally, which renamed it in Statamic's addon list too.

## 1.14.0 — 2026-09-22

### Added: eine weiche Kante an der Tableiste, damit Scrollen keine Vermutung bleibt

Die Scroll-Huelle von weiter unten behob die Erreichbarkeit, nicht die Auffindbarkeit: der
Scrollbalken ist ein unsichtbarer Overlay, bis man scrollt, und nichts sagte einer Person, die nie
scrollt, dass da noch mehr Addons stehen. Zwei unabhaengige Pruefungen haben dieselbe Restluecke
gemeldet.

Am jeweiligen Rand der Huelle liegt jetzt ein weicher Farbverlauf, nur sichtbar auf der Seite, auf
der wirklich noch etwas liegt, und weg, sobald das Ende erreicht ist — eine Kante, die nie
verschwindet, wuerde luegen, dass die Liste weitergeht. `aria-hidden` und `pointer-events: none`,
damit sie nie zum Treffer wird, den der Tab darunter haben sollte. Die Farbe ist
`var(--theme-color-content-bg)` (derselbe Wert, den `bg-content-bg` aufloest), kein Hex-Wert, das
traegt Hell und Dunkel gleichermassen mit.

Als reines CSS in einem komponenten-gebundenen `<style>`-Block umgesetzt, nicht als
Tailwind-Utility-Klassen: dieses Addon hat keinen eigenen Tailwind-Build (kein
`@import "tailwindcss"`, kein Plugin in `vite.config.js`) und traegt nur, was Statamics eigenes
CP-Bundle zufaellig schon mitbringt. Eine neue Utility-Klasse wie `from-content-bg` waere lautlos
leer geblieben. Plain CSS im `<style>`-Block der SFC umgeht das: Vite kompiliert es unabhaengig
davon, was ein Tailwind-Scanner sieht oder nicht.

Dieselbe Kante, dieselbe Begruendung, baugleich (nicht geteilt) in `statamic-flow-canvas`s
`NodeLibrary.vue` gebaut: dieses Addon haengt von jenem Paket nicht ab, um eine Komponente darueber
zu teilen, und `NodeLibrary.vue` hat dasselbe Problem mit dem Tailwind-Scanning seiner
konsumierenden Hosts (siehe dortiges CHANGELOG).

### Added: ein Tab je Addon, und in der Seitenleiste ein Eintrag, der ihn oeffnet

Am 22.09.2026 gezaehlt: **22 Addons** melden Einstellungen an, zusammen rund **90 Feldgruppen**,
alle untereinander auf einer einzigen scrollenden Seite. Das ist kein Schoenheitsfehler. Bei
neunzig Gruppen ist eine Einstellung nicht auffindbar, und das Versprechen der ganzen Schicht —
ein Ort statt zweiundzwanzig — haelt nur, wenn ein Ort auch eine Sache auf einmal heisst.

Die Seite ist jetzt eine Tableiste, ein Tab je Addon, aus Statamics eigenen `Tabs`, `TabList`,
`TabTrigger` und `TabContent`. Nicht `PublishTabs`: das haengt an der Blueprint-Semantik eines
Publish-Formulars, und die gibt es hier nicht.

In der Seitenleiste steht statt des einen Sammeleintrags „Addon-Einstellungen" **ein Eintrag je
Addon**, nach dem Addon benannt, auf `?section=<namensraum>` zeigend. Der Controller liest den
Parameter und reicht ihn als Anfangswert durch; ein unbekannter Namensraum, einer ohne
Berechtigung und ein fehlender Parameter fallen auf den ersten Tab zurueck, ohne Fehler.

**Das ist die Haelfte, an der es haengt.** `statamic-automations` hatte seinen eigenen
Settings-Kindeintrag entfernt, weil ein Menuepunkt, der nur weiterleitet, als Bug gemeldet wurde.
Dieses Ticket dreht das um, und es ist nur dann kein Rueckfall, wenn der Eintrag mit geoeffnetem
Tab landet statt oben auf der Sammelseite. Ohne die Vorwahl waere der Eintrag derselbe Bug von
damals.

**Kein einziges der 22 Addons muss angefasst werden.** Die beiden neuen Angaben — wo der Tab
sitzt (`settingsOrder()`, Vorgabe 100) und welches Symbol der Seitenleisten-Eintrag traegt
(`settingsIcon()`, Vorgabe `sliders-horizontal`) — stehen bewusst **nicht** in
`ProvidesSettings`. Ein PHP-Interface kennt keine Vorgabewerte: dort deklariert waeren sie am Tag
des Updates ein Fatal beim Booten auf allen zweiundzwanzig gewesen, im Control Panel, wegen einer
Tab-Reihenfolge. Die Registry fragt mit `method_exists()` und faellt zurueck. Wer die Signaturen
vom Compiler geprueft haben will, deklariert zusaetzlich `DescribesSettingsScreen`; noetig ist es
nicht. Und wer an der optionalen Haelfte scheitert, verliert seinen Abschnitt nicht — anders als
bei einer kaputten Feldliste, ohne die der Abschnitt nicht bedienbar waere.

Die Reihenfolge ist `settingsOrder()` und bei Gleichstand der Namensraum, also alphabetisch.
Vorher war es die Reihenfolge, in der die Provider zufaellig gebootet haben: auf zwei
Installationen dieselben Addons und zwei verschiedene Leisten, und beim Suchen half keine von
beiden.

Nebenbei: die Adresszeile folgt dem offenen Tab (`history.replaceState`, kein Inertia-Besuch).
Ohne das landet, wer `payments` aus der Seitenleiste oeffnet, auf `invoices` wechselt und
speichert, wieder auf `payments` — und der Speichervorgang sieht aus, als waere er nicht
passiert.

**Die Tableiste scrollt, statt ueber den Rand zu laufen.** Statamics `TabList` ist eine reine
Flex-Reihe ohne `overflow-x` und ohne `flex-wrap`. Im laufenden Playground bei 1920px gemessen:
22 Tabs brauchen **2191px**, die Spalte ist **1368px** breit, und der letzte Tab
(„Webhook Manager") endete bei 2559 gegen ein Listenende bei 1736 — rund ein Viertel der Addons
war nicht anklickbar. Die Leiste sitzt jetzt in einer `-mx-1 px-1 overflow-x-auto`-Huelle,
dieselbe wie in `statamic-flow-canvas` (61f7701).

Gescrollt und nicht umgebrochen, und das ist gemessen: mit `flex-wrap: wrap` entstehen bei diesen
Addon-Namen **drei** Zeilen, und Statamics `TabsIndicator` ist absolut zur Liste positioniert —
er folgt der Spalte des aktiven Tabs, nicht seiner Zeile. Im Bild stand der Unterstrich unter
„Statamic ToC" in Zeile 3, waehrend „Activity" in Zeile 1 aktiv war.

Dazu gehoert, dass der offene Tab in den sichtbaren Ausschnitt geholt wird. Ohne das waere die
Huelle schlimmer als der Ueberlauf: wer in der Seitenleiste auf das letzte Addon klickt, bekaeme
den richtigen Inhalt unter einer Leiste, die ganz links steht. Belegt bei
`?section=webhook-manager`: `scrollLeft` 823 von 823, aktiver Tab sichtbar, Indikator darunter.

Volle Seitenbreite wurde geprueft und **verworfen**: die Spalte waechst bei 1920px auf hoechstens
1622px, die Leiste braucht 2191px. Vollbreite haette den Ueberlauf nicht behoben, nur verkleinert
— und haette jede Beschreibungszeile auf einer Seite verlaengert, die fast nur aus Fliesstext
besteht.

Und die Abschnittsueberschrift faellt weg, solange eine Tableiste da ist, die den Addon-Namen
schon traegt. Die Config-Zeile und der Speichern-Knopf bleiben. Auf einer Installation mit einem
einzigen Addon gibt es keine Leiste, dort bleibt die Ueberschrift.

### Fixed: die Einstellungsseite war auf jeder Site weiss, die das CP-Bundle nie veroeffentlicht hat

Dieses Paket erweitert Illuminates `ServiceProvider`, nicht Statamics `AddonServiceProvider`.
Damit greift keine Addon-Konvention, und `statamic:install` — der Composer-Hook, der auf jeder
Site die CP-Assets aller Addons veroeffentlicht — hat `resources/dist/build` nie mitgenommen.
`public/vendor/statamic-brand-context/` existierte auf `staging.adriangoldner.com` nie, die
Vite-Anmeldung stieg wegen des fehlenden Manifests (richtig) aus, das Bundle wurde nie geladen,
und `/cp/brand-settings` blieb weiss mit `Couldn't find Inertia component for the
[brand-context::Settings] page` in der Browserkonsole. Der Provider haengt sich jetzt selbst in
`Statamic::afterInstalled()` und veroeffentlicht `brand-context-cp`.

### Fixed: ein einziger Wert in der falschen Form nahm die Seite aller Addons mit

Ein Addon darf einen Wert als `list` deklarieren, dessen Config auf einer Site eine Zuordnung
traegt (`entitlements.manual.subject_types` war `{"App\Models\User": "Mitglied"}`). Im Browser
kam dort ein Objekt an, `join()` gibt es darauf nicht, der Fehler flog aus dem Setup der Seite,
und alle Abschnitte aller Addons blieben leer. Dieselbe Falle wie bei `select` in 1.12.x. Eine
Zuordnung wird jetzt ueber ihre Schluessel gelesen, die Seite steht.

## 1.13.1 — 2026-09-08

### Fixed: an addon that merges its config too late no longer pins every setting for good

**Nothing to do on an installation whose addons are in order. Everything to do on one whose
addons are not, because until now it could not tell.** The settings layer takes the package
values of a namespace as its baseline the first time it applies, and that runs from
`app->booted()`. Statamic calls `bootAddon()` from a *later* `app->booted()` callback of its own.
An addon that merges its own config there — `mergeConfigFrom` in `bootAddon()` instead of
`register()` — is not in the config at that moment, and a `??=` froze that emptiness for the rest
of the process.

What it cost was silent, and worse than a red test: `packagedDefault()` then answers `null` for
every key of that namespace, no stored value ever equals its packaged default, no row in
`brand_settings` is ever deleted. Every setting stays pinned to its value and the installation is
frozen against future package updates, without an error and without a message. Measured on
2026-09-08 in `statamic-lead-magnets` and `statamic-marketing`; both are repaired at their own
end.

Two things changed here. An empty config root is no longer memoised, so a later, correct call can
still set the baseline — for an addon that merges in `register()` nothing changes at all, its
first call already sees the full root. And the layer says once per namespace and process, at
warning level with the namespace and the config root, what the caller has to do. Once, not on
every access: a warning inside a loop is one nobody reads.

A root this layer has already written onto is still never re-read — neither the override written
while applying nor the file value the store puts back by hand when it deletes a row. A fresh
snapshot of such a root would record this layer's own write as the packaged default, which is
exactly the data loss repaired in 1.13.0: pinned is bad, losing the entered value is worse.

Which means an installation that has already lived with the fault does not repair itself in the
process it is in. A namespace that both found an empty root and had a stored value to write was
written to in the same breath, so it behaves exactly as before — only now it says so once in the
log. Repair the addon and restart, and the root is filled before the capture. A namespace with
nothing stored yet repairs itself in the same process.

### Fixed: the test suite did not isolate its tests under MySQL

Nothing an installation can see, and the reason the release is worth reading anyway: the suite
that guards all of the above was not measuring what it claimed on the engine most installations
run on.

The package's own test case created a dummy table in `setUp()` and dropped it again in
`tearDown()`. Under MySQL, DDL commits implicitly — so each of those two statements ended the
transaction `RefreshDatabase` had just opened, and the rollback afterwards had nothing left to
roll back. A single test that stored one settings row left that row in the database, and every
test after it met it. On SQLite, which rolls DDL back like anything else, the same suite was
green, which is exactly why this could sit there unseen. The table is now created once with the
migrations and never dropped between tests, so no test issues DDL inside its own transaction.

One test was reading the wrong signal on top of that: it simulated an installation whose
migrations never ran by deleting the brands, but left the manager holding the default brand it
had already resolved — `BrandManager` caches that for the process on purpose, and `forget()`
clears only the *current* brand. Whether that cache was warm depended on the driver, so the same
test was green on one and red on the other. It now starts from a manager that has resolved
nothing, which is what the scenario actually is.

The full suite is green under both drivers: 164 tests on SQLite, 145 on MySQL.

## 1.13.0 — 2026-09-07

**Anyone coming from 1.12.0 reads the first three sections.** In 1.12.0 part of the stored
settings did not apply, stored values could disappear, and on an installation with an up-to-date
Statamic 6 the settings layer could not be installed at all.

### Fixed: the settings of addons booted later did not apply

**This affects every installation on 1.12.0 that runs more than a handful of the suite's addons,
and it cannot be seen from outside.** The operator enters his value, the page shows it after a
reload, the row stands in `brand_settings` — and `config()` answers with the package default for
the rest of the process. An invoice then carries the seller details from the package instead of
the ones that were entered.

The cause lies in the order. `SettingsManager::apply()` runs from `app->booted()` and exactly
once, so that every addon has had its `boot()` beforehand. Whatever registers after that was not
present when the values were applied, and nothing makes up for it: `brandChanged()` only bites on
a brand switch, and in single-brand operation the brand never changes.

Measured on 2026-09-07 in the playground with 22 registered namespaces and
`BRAND_CONTEXT_MULTI_BRAND=false`: of twelve stored values, seven arrived. The five that did not
arrive belonged to `automations`, `invoices`, `notifications`, `payments` and `webhook-manager` —
the addons that registered last. Which ones it hits depends on the provider order of the
particular installation; that it hits some depends on nothing.

It is fixed in one place: a registration that comes after the first `apply()` applies its own
values itself (`SettingsRegistry::register()` → `SettingsManager::applyLate()`). Once per late
addon, not once per boot cycle. The reason for `app->booted()` stays untouched, the first
`apply()` still waits for every addon's `boot()`. After the repair, twelve of twelve bite in the
same playground.

The test that covered this area since 1.12.0 called `apply()` a second time itself and thereby
only showed that a second `apply()` takes the latecomer along. It now reproduces the order of
real operation and runs without that second `apply()`.

### Fixed: saving the same value a second time deleted the override

**This is silent data loss, and it affects every installation on 1.12.0.** Anyone who changed a
value on the settings page, saved it, and then saved a second time without touching it again lost
the override. The row in `brand_settings` was deleted, the interface showed the package default
again afterwards, and nobody got a message. Two saves one after the other are the normal case,
not the special one: it is enough to add a second field in the same section.

The cause: only what deviates from the package default is stored, and that comparison value was
collected on first access. But when saving, the first access was `packagedDefault()` itself, and
by then the first pass's override had long been lying on the live config. So the value compared
itself against itself, counted as "equal to the default" and was cleared away. The comparison
value is now held in `applyNamespace()` before anything is written over it, and therefore comes
from the package file again.

The deletion stays: a value that is expressly reset to the package default still deletes its row.
Only the yardstick is the right one again.

**Check after the update:** lost values do not come back on their own. If you set settings between
09-06 and today, look at the page to see whether they are still there.

### Fixed: on an up-to-date Statamic 6 the layer could not be installed

`inertiajs/inertia-laravel` was pinned to `^2.0`. `statamic/cms` v6.31 allows Inertia 3, and on an
installation set up that way Composer no longer found a solution. The boundary now stands at
`^2.0 || ^3.0`, verified against Inertia 3.3.3 and Statamic 6.31.0. Because the settings pages of
the whole suite hang on this package, **no** addon of the family had a settings page there
otherwise.

### Fixed: one faulty addon took the whole settings page down with it

The field lists on the page come from foreign code. Up to 1.12.0 an error in a single addon was
enough to leave the page empty for all the others, and in the playground the installation stood
still for twenty minutes for eight crews because of it.

- **A faulty registration no longer throws.** It is logged, the addon is skipped, and the failure
  stands at the top of the page with the class name and the reason. All four paths into foreign
  code are secured — `register()`, `configPath()`, `permission()` and `groups()` — because they
  all run from `app->booted()`. Nothing is thrown even with `APP_DEBUG=true`: the playground runs
  that way, and there that was exactly the failure.
- **One error boundary per section.** An error while rendering a section stays inside that
  section, goes to the console and leaves the name of the addon that caused it in that place. How
  far the boundary reaches is stated in the component: it catches errors from child components,
  not those from `Settings.vue`'s own render. That has been measured, not claimed.
- **A `boolean` field with a non-boolean package default** made the whole section unsavable
  (`preference-center`, `sources.*` stood at `"auto"`). It is now skipped field by field and
  named, instead of being silently bent to `true`. A third state belongs declared as a `select`.
- **A select carries a string.** For options that look numeric, `select` returned a different type
  than the field had declared.
- **The select's placeholder** now reads `Choose...` with three dots, because that is exactly the
  string Statamic translates. The version with the ellipsis character stood in English on a German
  page.

### New: `text` as a fieldtype for multi-line prose

With its 255 limit, `string` carries no legal text. `text` is the same stored type, not a second
one in storage; exactly two things differ: the input field is a textarea over six rows without
monospace, and the length limit is 4000 instead of 255, changeable per field with `max`. Anything
longer than four thousand characters is no longer a settings value but a document.

`statamic-offers` hangs on it: without this type a withdrawal notice (Widerrufsbelehrung) would
have to go into the `.env`, where nobody maintains it and where it cannot stand per brand, or it
would be cut off on saving.

### New: `BrandIdentity` — one source for what a brand looks like

Everything a buyer holds after the purchase — confirmation mail, invoice mail, invoice — looked
like nothing, while the sales page was designed. The obvious repair would have transcribed the
colours three times; then there are three sources that drift apart. So there is one, and it
stands in this package: `BrandIdentity` with `paper()`, `ink()`, `muted()`, `accent()`,
`fontStack()`, `logoPath()`, `logoSvg()` and `name()`.

**No new table.** The values lie in `Brand::$settings['identity']`, the JSON field the model has
anyway. Order: brand beats config beats default, and an empty value counts as an answer nowhere.

The rules all have the same reason, namely that a mail and an invoice must load nothing when they
are displayed:

- **The logo is a file path, never a URL.** Mail programs block remote images, a logo over
  `https://` is an empty box the first time it is opened, and an invoice has to stay readable for
  ten years. `https://`, `http://`, `//` and `data:` are refused, not passed through. A path into
  nothing counts as none.
- **No web font.** DejaVu Sans is on the list because the PHP print engines bring it with them and
  lose the umlauts without it.
- **Colours are checked before they go into a `style="…"`.** A typo should not make an invoice
  unreadable, and an unchecked value inserted there would be a way to write foreign CSS into a
  mail.
- **Light, not dark.** An invoice gets printed, and a full-area tint costs toner and legibility
  there. `paper()` is the ground, `ink()` the type; the brand carries through the logo, the rules
  and `accent()`.

Two bugs in it were fixed in the same version, both visible only in the picture:

- **The font list broke inside the `<style>` block.** Blade outputs `{{ }}` HTML-escaped. In a
  `style="…"` attribute that is harmless, in a `<style>` block it is not: there it read literally
  `&quot;Segoe UI&quot;`, CSS took the whole declaration to be invalid and threw it away. The
  family names now stand unquoted, which CSS permits and which works in both contexts.
- **The muted tone was not legible on a white ground.** `muted` stood at `#98a5bb`, the tone of
  the sales page, where it sits on a dark ground. On white it reaches 2.5:1. Now `#5b6880`, the
  same blue one step deeper, 5.6:1. Calculated, not estimated.

### Fixed: a wordmark somebody wrote down beats the derived brand name

The suite shop's order confirmation carried "Default" instead of "adriangoldner.dev": that is what
the brand row is called in the database, and its name was inserted as the wordmark — so it beat
the expressly written `config('brand-context.identity.name')`. The rule that was missing before:
what somebody has written down wins against what we have derived. `brands.name` is a derivation
and slips to the end of the chain; `settings.identity.name` on the brand is written down and
still beats the config.

**Anyone who relied on `brands.name` determining the brand name now sees the value from the
config.** Whoever wants to keep the name of the database row enters it under
`settings.identity.name` on the brand.

### Changed: brand affiliation is a field on the user, and the page of its own is gone

Adrian while going through the demo: *"I do not even understand what is being defined there."*
Rightly so. The screen under **Users → Brand affiliation** always referred to the brand in the
switcher, therefore showed exactly one button per user and thus looked like a permission switch.
It was neither the one nor the other: the assignment decides **in which brands somebody is
offered as the person responsible**, and `brand_user` has been a real n:m table from the start.
Both are readable from a multi-select field on the user and were not readable on a page that could
only ever name one brand.

- **New: the field "Brands"** in the Statamic user form. Labelled by effect: *"In which brands
  does this person appear as the person responsible? Empty = in all."* The second sentence is the
  transition rule, which previously stood only on the removed page.
- **The value is not stored on the user.** A Statamic user is not necessarily a database row —
  under the file driver it is `users/<id>.yaml` — and that is exactly why `brand_user` has no
  foreign key. The field hangs on four points: `UserBlueprintFound` puts it into the form, a
  `User::computed()` callback reads it out of `brand_user`, `UserSaving` takes the submitted value
  back off the user and `UserSaved` writes it as rows. Both drivers are in the test: under the
  file driver a leak would be a line in the YAML, under the eloquent driver a column that does not
  exist.
- **Only from the second brand on.** With exactly one brand, "assigned to the only brand" and
  "assigned nowhere" say the same thing; a field with one option would be noise on every user
  form.
- **Removed:** the page (`resources/js/pages/Users.vue`), its routes (`routes/cp.php`), the
  `BrandUserController`, the nav item and the permission `manage brand members`. The user form is
  already secured by Statamic's `edit users`; a second permission on the same form would only have
  made it unclear which one applies.
- **Unchanged:** `brand_user`, `BrandMembership`, the `BrandMembers` facade and the transition
  rule ("a user with no assignment at all counts as a member of every brand"). Only the interface
  has moved; after an assignment through the field, `statamic-leadhub` sees exactly the same list
  in its assignee pickers as it did before through the page.

### Fixed: the user store was built one boot phase too early

`User::computed()` resolves the users repository, and under the file driver that is a singleton
around `Stache::store('users')`. Called in `boot()` — that is, before Statamic has registered that
store — it kept a `null` store for the whole process, and every `User::all()` after that died in
the query builder. The registration now lies in `booted()`. The test cases deliberately list our
own provider **before** Statamic's, because the defect is invisible in the reverse order.

### A small thing

`developer-url` in `composer.json` points at `adriangoldner.dev` instead of `gldnr.studio`, in the
Statamic CP as on Packagist.

### What is dropped in this version

Collected here so that nobody misses it:

- the permission `manage brand members`,
- the named CP route `brand-context.users.index` and the remaining routes from `routes/cp.php`,
- the class `Http\Controllers\Cp\BrandUserController`,
- the nav item **Users → Brand affiliation**.

Anyone calling one of these places in their own code, `route('brand-context.users.index')` in
particular, gets an error afterwards. No addon in this family does; this was checked across every
repository under `projects/statamic-*`.

Unchanged and expressly unaffected: `brand_user`, `BrandMembership`, the `BrandMembers` facade,
`Contracts\ProvidesSettings` and the transition rule. That is why this is a minor version and not
a major one: what has gone is interface, not the package's programmatic contract.

## 1.12.0 — 2026-09-06

### New: a shared settings layer for the addon suite

An addon fulfils `Contracts\ProvidesSettings` — four static methods: namespace, config root,
permission, field list — and registers with `Settings\SettingsRegistry` in its `boot()`.
Everything else is provided by this package: the screen under *Settings → Addon Settings*, the
validation, the storage and the brand dimension.

Before this, `automations`, `leadhub` and `webhook-manager` had built the same mechanism three
times independently, around 3,260 lines in total — and **none of the three tables had a
`brand_id`**, so on a multi-brand installation two brands shared one setting.

- **`brand_settings`** (`brand_id`, `namespace`, `key`, `value`), one key per row. Not the JSON
  blob `brands.settings`: with sixteen writers, two simultaneous saves overwrite each other
  completely, and the loser does not notice. `brands.settings.mail` stays untouched.
- **Overrides only.** Nothing is stored but what somebody has changed; a value set back to the
  package default deletes the row. So a package update still moves the defaults.
- **Fieldtypes** `string`, `integer`, `boolean`, `list` (with `items` for the element type) and
  `select` (with `options`, in both common notations).
- **`Facades\BrandSettings`** as the explicit reader. Existing code has to change nothing: the
  overrides lie on the live config, `config('addon.x')` still answers correctly.
- **`BrandManager::onBrandChanged()`** — a hook through which something can learn that the current
  brand has changed. The layer hangs on it to pull the config along.
- The CP screen and the JS bundle now load in single-brand operation too. The brand switcher stays
  reserved for multi-brand operation (`brandContextMultiBrand`). The bundle is registered only
  when its manifest is published — otherwise an update without `vendor:publish` would have
  answered every CP page with a 500.

**Requirement for the addons:** `automations`, `leadhub` and `webhook-manager` require `^1.12` in
their coming versions. This version has to be published before them.

## 1.11.1 — 2026-09-03

### Fixed: notice and error as an `Alert`, a quieter row button

The notice about the transition rule and the error banner sat as text on bare grey. Both are now
an `Alert`, the notice with `heading` and `text` separated — read as one paragraph, the transition
rule lost its own line.

The row button was bound to `danger` through `:variant`. Red stays reserved for the confirm
dialog, the way core keeps it.

## 1.11.0 — 2026-08-25

### Fixed

- **A multi-brand installation served an empty website, silently.** The brand was only ever
  resolved for Control Panel requests: `SetBrandFromSession` was wired into the `statamic.cp`
  group and nowhere else. A visitor has no session to read a brand from, so nothing set one — and
  the scope fails closed by design. Every public page rendered, every scoped query returned
  nothing, and not one error, exception or log line was written. Nothing looked broken; the site
  simply had no content.

  That shape is why it survived: "no content" and "correctly no content" are indistinguishable
  from the outside. It took inventorying an installation with 17 rows in the table and an empty
  calendar feed to see it.

  New middleware `SetBrandForSite`, wired into the website group ahead of `SubstituteBindings` for
  the same reason the CP one is. It answers "which brand is this request?" in order:

  1. `brand-context.sites` — one Statamic site per brand, the tidiest arrangement.
  2. `brand-context.hosts` — several domains on one site. The port is ignored and a leading `www.`
     resolves to the same brand, so a visitor typing it cannot land on another company's content.
  3. `brand-context.paths` — several brands on one domain, told apart by the first path segment.
     This is what an agency reaches for before it buys the second domain. Only the first segment is
     read: a brand owns a prefix, not a scattering of URLs.
  4. `?brand=` — **off by default** (`allow_query_override`). On a scoped public page that is a way
     to read another brand's data by guessing a handle.
  5. the default brand — **and it says so in the log, once per request.** A misconfigured site now
     hears about it instead of quietly serving the wrong brand. If even the default names no brand,
     nothing is served and that is an `error`: showing one brand's data to another's visitors is
     worse than showing none.

  Single-brand installations are untouched, and the middleware never throws — asking Statamic which
  site is answering can fail for reasons unrelated to brands, and the thing deciding which rows a
  visitor sees must not be the thing that takes the page down.

### Added

- Config keys `sites`, `hosts`, `paths` and `allow_query_override`.
- Alias `brand.site`, for wiring it onto individual routes.

## 1.9.2 — 2026-08-13
### Fixed

- **The `Looping` callback said one thing and did another.** 1.9.1 moved the multi-brand check
  into the callbacks and wrote that down; this one had kept it. Nothing observable followed from
  it — `forget()` in single-brand mode changes nothing `current()` answers — but a comment that
  claims more than the code holds is worse than no comment. The cost of registering the payload
  hook on every boot is now named in the same place.


## 1.9.1 — 2026-08-13
### Fixed

- **The payload hook no longer captures the container it was born in.** `Queue::createPayloadUsing()`
  collects into a static array, so a process that boots the application more than once — Octane, and
  every test that builds a fresh one — ends up with several callbacks. The 1.9.0 callback closed over
  the `BrandManager` it was constructed with, so an older one could answer for an application that no
  longer exists and put its brand on a job the current one had deliberately left alone. The callback
  now asks the current container at call time and closes over nothing, which makes the duplicates
  harmless instead of dangerous.

  A one-shot registration guard was tried first and is the wrong answer, written down here so it is
  not tried again: Laravel empties that array between tests, so the guard left every test after the
  first with no hook at all. The last test in `tests/Queue/BrandOnQueueTest.php` is the one that
  catches it, because it runs against the fifth application of the process.


## 1.9.0 — 2026-08-13
### Added

- **The brand travels with the job** — `Queue\BrandOnQueue`, wired by the service
  provider under multi-brand. The brand current at dispatch is written into the queue payload
  and set again while the job runs.

  This is a defect fix wearing a feature's clothes. A queue worker has no request behind it, so
  no brand was ever current, and fail-closed made that "no rows" rather than "all rows": a
  queued job ran to completion having seen nothing at all. Successfully. Measured on a live
  install on 13.08.2026 — `statamic-marketing`'s campaign fan-out could not see the campaign it
  had been handed the handle of, so the campaign sat in `sending` for ever, with no exception, no
  `failed_jobs` row and no log line. Every queued job in every sibling addon had the same hole.

  What the rule says:

  - A job pushed with **no** current brand carries no key and runs exactly as before. `currentId()`
    is deliberately not used to build the payload — it answers with the default brand when nothing
    is set, and a job widening from "no brand" to "the default brand" is the one outcome worse than
    doing nothing.
  - The previous brand is **restored**, not forgotten. On `sync` a job runs inside the request that
    dispatched it, and a `forget()` at the end would take the brand away from the rest of that
    request. Hence a stack, and hence `JobProcessed` + `JobExceptionOccurred` as the two mutually
    exclusive ends of a job — listening to `JobFailed` as well would pop it twice.
  - A brand deleted between push and run leaves the job with no brand and one warning.
  - Single-brand installs are untouched: the hook is not registered at all.

  `BrandContext::runFor()` inside a job still wins, and is still right wherever the job knows
  better than its dispatcher — a command looping over every brand, for instance.


## 1.8.0 — 2026-08-12
### Added

- **Sender identity per brand** — `Contracts\SenderIdentityResolver`, `Sending\SenderIdentity`,
  `Sending\BrandSenderIdentity`, `Sending\BrandMailer` and `Sending\SaidRecently`. They answer
  "who does brand N send as, and over which transport", read out of `brands.settings.mail`
  (`from_address`, `from_name`, `mailer`, `locale`), and put the answer on the message rather than
  into the config.

  **They are not new code.** Until today they were four byte-identical copies in four namespaces —
  `statamic-marketing`, `-notifications`, `-preference-center` and `-automations` each grew their own
  on 12.08.2026, and by the evening they had already drifted: the marketing copy still accepted "a
  brand transport with no from-address", the pair a relay verifying sending domains per account
  refuses or silently rewrites. Which address a brand sends under is a property of the brand, so it
  belongs here, and the strictest of the four readings is the one that moved.

  What the rule says, in full:

  - A brand with no `settings.mail` **changes nothing** — the configured transport, whatever From
    the mailable settles on, the app locale. That is every single-brand install, and it is covered
    by a test in every one of the four addons as well as here.
  - A brand that fills in `from_name` or `mailer` but no `from_address` **sends nothing**, loudly.
    (Those three keys are what counts as declaring a sender; a `locale` or a host's own key under
    `settings.mail` does not.) So does a brand naming a `mailer` that `config/mail.php` does not
    define — caught at resolution rather than
    at the send, because a digest stamps `digested_at` before the mail leaves.
  - Nothing is ever written to `mail.from.*`. Laravel burns that value into the cached mailer
    instance on first resolution (`alwaysFrom`), so an override escapes its own `finally` and leaves
    the first brand's address standing for the rest of the process.
  - Refusal is a return value, never an exception: a fan-out has to carry on with the brands that
    are fine.

  `SenderIdentityResolver` is bound to `BrandSenderIdentity`. An addon that sends mail extends the
  interface in its own namespace and binds its own default, so a host can answer the question
  differently for marketing post than for transactional post; rebinding the contract here changes it
  for everything that has not been rebound individually.

  A package with a configured default transport of its own overrides
  `BrandMailer::transport()` — the one hook, and it exists because
  `marketing.sending.mailer` predates all of this and may not quietly stop working.

## 1.7.0 — 2026-08-01
### Added

- **PHPStan (Larastan) at level 5**, with `phpstan-baseline.neon` committed. The baseline holds the
  eight findings that already existed; new code has to pass without adding to it. `composer analyse`,
  and a CI step next to Pint.
- **A Vitest suite for the two Vue components** — the only part of the package no PHP test can
  reach, and one of them (`BrandSwitcher`) renders on every single Control Panel page. Thirteen
  tests, run in CI. The one that earns its keep covers the teleport fallback: the switcher is placed
  by querying core's own header markup, and if that markup ever changes the fallback is the only
  thing standing between a multi-brand user and no way to change brand.
- **`SECURITY.md`** with a private reporting address, and a support-policy sentence in the README.

### Fixed

- **The brand switcher read its config through four different code paths**, three of which do not
  exist in Statamic 6. They could not all be right, and the wrong ones turned "the data never
  arrived" into a switcher that is quietly absent. It now reads `config.get('brandContext')` from
  `@statamic/cms/api` — the one supported path — and logs an actionable error when it comes back
  empty.
- **The switcher's two remaining strings were English literals inside `__()`.** `Switch brand` and
  `Brand` now resolve through `brand-context::messages`, so a German Control Panel gets German.

### Changed

- `extra.statamic.developer-url` points at `https://gldnr.studio`, matching the rest of the addon
  family.
- `.gitattributes` also export-ignores `phpstan.neon`, `phpstan-baseline.neon`, `addon-lint.json`
  and `vitest.config.js`.
- CI checks out with `persist-credentials: false` and installs Node dependencies with `npm ci`
  rather than `npm install`.

## 1.6.0 — 2026-07-31

The release that makes this package installable by someone who is not its author. Six sibling addons
hard-require it, and Composer ignores a dependency's own `repositories` block, so until this package
resolves from Packagist with a licence behind its licence field, none of them can be installed at all.
Everything below follows from that, plus the first pass of the Statamic Addon Studio standards.

### Added — the things a published package needs

- **`LICENSE.md`.** `composer.json` has declared MIT since the first tag with no licence text behind it.
- **CI.** The package every sibling depends on had none. `.github/workflows/tests.yml` runs the suite
  across PHP 8.2–8.4 × Laravel 11–12 plus a `prefer-lowest` cell, runs the identical suite against a
  real MySQL 8 service, checks formatting, and rebuilds `resources/dist` to fail on a stale bundle.
  That last job matters here: the built CP bundle is committed because consumers install with
  Composer and have no Node toolchain, so nothing else would have caught a source change that never
  reached the bundle.
- **`pint.json`** and `composer lint` / `lint:test`. Formatting is now checked, never auto-committed
  onto a branch.
- **`.gitattributes`.** The 66-test suite, the MySQL config, the Vite sources and the CI definitions
  no longer travel to every site that installs the package.
- **README Install and Requirements sections**, the publish-tag table, and the note that
  `npm install` needs `composer install` first because `@statamic/cms` resolves from `vendor/`.

### Fixed — the declared Laravel range was never installable

`laravel/framework` was declared as `^11.0|^12.0|^13.0`. Statamic 6 requires `^12.40.0 || ^13.0`, so
the Laravel 11 half of that promise could never resolve on a Statamic 6 site, and by now every
Laravel 11 release carries a security advisory that Composer blocks by default anyway. The constraint
is now `^12.40|^13.0`, and `orchestra/testbench` drops `^8.0|^9.0` for the same reason: those target
Laravel 10 and 11.

The first CI run this package ever had is what surfaced it — every Laravel 11 cell failed at
dependency resolution while every Laravel 12 cell passed. That is precisely the class of untrue
support claim a single-combination test run cannot see.

The second run found the rest of the same class:

- `pestphp/pest` and `pestphp/pest-plugin-laravel` were pinned to `^2.0|^3.0`, neither of which
  supports Laravel 13. They now allow `^3.0|^4.0|^5.0`; the suite runs unchanged on Pest 5.
- `pixelfear/composer-dist-plugin` arrives with the lowest `statamic/cms` versions and was not in
  `config.allow-plugins`, so a `prefer-lowest` install aborted. It is allowed now.
- Laravel 13 requires PHP ^8.3, so the PHP 8.2 × Laravel 13 cell is excluded from the matrix rather
  than left to fail.

### Fixed — `inertiajs/inertia-laravel` was never declared

`Http/Controllers/Cp/BrandUserController` imports `Inertia\Inertia` and the package only ever got it
transitively through `statamic/cms`. It is now a real `require` at `^2.0`, matching what Statamic 6
itself requires.

### Fixed — the Vite hot file pointed somewhere Vite never writes

The provider told Statamic to look for the dev-server hot file at
`public_path('vendor/statamic-brand-context/hot')` while Vite writes it next to the bundle it builds.
The two never met, so `npm run dev` silently did nothing and every CP change needed a full rebuild.
Both sides now agree on `resources/dist/hot`, and that path is git-ignored — a committed hot file
points an installed site's Control Panel at a dev server that does not exist.

### Changed — removing a user from a brand is confirmed

Assigning stays a single click; removing now asks first, the same asymmetry core applies to every
destructive action. Losing brand access is not recoverable from this screen: the user drops out of
every brand-scoped listing, and if it was their only membership they fall back to counting as a
member of *every* brand, which is a different state than they were in before.

### Changed — the Brand Members screen is actually translatable

Every string on it was an English literal passed to `__()`, so a German Control Panel rendered the
whole screen in English. They are now `brand-context::messages.*` keys with both `en` and `de`
translations. The screen also has an empty state instead of an empty bordered card.

### Changed — the middleware fallback is no longer silent

`insertBeforeBindings()` falls back to appending when `SubstituteBindings` is not in the group. That
fallback reintroduces exactly the bug the method exists to prevent — the brand resolves after
route-model binding, so every bound CP route in every dependent addon 404s. It now throws in `local`
and `testing` and reports in production, rather than looking like a bug in whichever addon notices
first.

### Notes

- Suite: **66 passed (170 assertions)**, unchanged. This release adds no behaviour to test beyond the
  CP screen, which has no test harness of its own yet — see below.
- Known gaps, deliberately not addressed here: `BrandSwitcher.vue` still teleports into the CP header
  by querying `header > div:last-of-type` and still probes three `Statamic.$config` shapes, of which
  at most one is real; the Brand Members controller still loads every CP user with no pagination or
  search; there are no Vue component tests and no listing screenshots.

## 1.5.1 — 2026-07-28

### Added — the suite can finally be run against MySQL

This package was the last one in the family with no way to run its tests against the engine its users run. That is the wrong way round. It owns `brands` — the table every sibling's `brand_id` migration reads, backfills from and constrains against — and `brand_user`, whose unique spans a column narrowed to 191 characters for byte-budget reasons SQLite cannot express at all. The foundation of the family was the one part of it never measured on the real thing.

`phpunit.mysql.xml` runs the identical suite against a real server: `DB_DRIVER=mysql`, with the usual `DB_HOST`/`DB_PORT`/`DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD`. `tests/TestCase::testingConnection()` is the switch, matching the siblings exactly. The default is unchanged in every respect — in-memory SQLite, no setup, nothing to install in CI.

### Added — the migrations are finally tested against a database with data in it

The same sweep that produced the file above, prompted by `statamic-marketing` 1.6.4, looked across all eight addons for a check that runs a migration against tables that already hold rows. It found none. Every migration in every addon had only ever met tables the test created moments earlier, which is the one shape a migration can never be wrong about.

It matters more here than in any sibling, and not because of what could break in this package. `brands` is where four other addons read their tenant from: they backfill their rows onto whatever `is_default` returns and constrain against ids that have to still be there. A migration here that loses a brand, renames one, or lets two share a handle does not show up as a failure in this package. It shows up in four others, as rows attached to a brand that no longer means what they were attached to.

`tests/Migrations/` names no migration. It walks `database/migrations/`, seeds a fresh generation of brands and memberships into every table that already exists before each file runs, and applies them one at a time — so a migration added years from now is covered the day it lands. `tests/Fixtures/released-migrations/` holds the sets as published in 1.4.0 (`brands` alone) and 1.5.0, and the suite installs each, fills it and upgrades forward.

Every check is behavioural. "The migration ran" and "the constraint is there" are not the same statement, and neither is "an index named `brand_user_unique` exists" the same as "this table cannot record the same membership twice" — a unique constrains no NULL on either engine, which is how the same defect has now reached production in two siblings. So nothing here asserts an exit code or an index name. It writes the row the constraint is supposed to refuse and requires the database to refuse it, and it writes the counterpart too: the same user in a *different* brand must still be accepted, which is what a unique rebuilt over `user_id` alone would break while passing everything else.

One case pins something this package has always relied on without ever checking: `create_brands_table` inserts the default brand with `insertOrIgnore`, so re-migrating a populated database must leave that brand with the same id, exactly one row carrying `is_default`, and the handle still unclaimable. Every sibling's backfill resolves its tenant through those three facts.

### Notes

- Suite: **66 passed (170 assertions)** on SQLite, baseline 62. Green against MySQL 8.0 as well, through `phpunit.mysql.xml`, including the new `Migrations` suite.
- `phpunit.xml` gained the `<php>` block the siblings carry (`APP_ENV`, `DB_CONNECTION=testing`, `QUEUE_CONNECTION=sync`) so a developer's real `.env` cannot reach the suite. It was already all three; now it says so.

## 1.5.0 — 2026-07-28

### Added — brand membership for Control Panel users

Everything this package isolates so far is an Eloquent model, reached through
`HasBrand` and a global scope. A Statamic user is not one of those. There is no
`brand_id` on it, no membership table, no role per brand — and with the file
users repository it is not a database row at all, so there is nothing for a
scope to filter.

That wall was hit while building task assignment in LeadHub 1.7.0. The decision
there was "assignees are the CP users of the respective brand", and it could not
be built: what shipped is a list of everyone who may see LeadHub, across all
brands. The work itself is isolated — tasks, filters and "my tasks" do not cross
the tenant boundary, and that is asserted — but the list of names is too wide.
The next addon to ask "who from this brand" for a team notification or an
approval would have hit exactly the same wall, which is why the answer belongs
here rather than in any one addon.

**A user may belong to several brands**, so the assignment lives in its own
table (`brand_user`) rather than in a column on the user. The single-brand case
is one row; the reverse modelling could not express the other case without a
later migration.

**The user side carries no foreign key.** `user_id` is a `varchar(191)` holding
`$user->id()` — a uuid under the file driver, a numeric key under the eloquent
one. A foreign key to `users` would make the addon uninstallable on exactly the
installs Statamic ships by default. The id is the one thing both drivers agree
on, and it is the same key `goldnead/statamic-identity-contracts` already
stringifies as `Identity::$userId`; `attach()` accepts an `Identity` for that
reason. Everything above the table goes through `Statamic\Facades\User`, so
neither this package nor its consumers ever learn which driver an install uses.

#### How a consumer uses it

```php
use Goldnead\BrandContext\Facades\BrandMembers;

$assignees = BrandMembers::usersOf()                     // current brand
    ->filter(fn ($user) => $user->can('view leadhub'))   // your permission
    ->map(fn ($user) => ['value' => (string) $user->id(), 'label' => $user->email()]);
```

Membership is brand affiliation, never authorisation: the permission check stays
in the consuming addon, the brand affiliation comes from here. The reverse
question is `BrandMembers::brandsOf($user)`, the predicate is
`BrandMembers::includes($user, $brand)`, and writes are `attach()` / `detach()`.

#### One rule that had to be surprising

**A user with no membership at all counts as a member of every brand.**

Every install upgrading into this feature starts with an empty table. Filtering
strictly would empty every assignee dropdown, every team notification and every
approval list on the day of the upgrade — and it would look like a permissions
bug, not like a feature: the names are gone, nobody knows why, and the fix is
invisible. So nothing changes until somebody deliberately assigns a user. The
*first* assignment for a user is what narrows them down, and it narrows them
everywhere at once. Removing their last assignment puts them back everywhere;
there is deliberately no way to say "member of nothing", which is what revoking
a permission is for.

Because a rule like that decays in one direction — "counts everywhere" quietly
becoming "may do anything" — it is stated where it is read rather than only
here: in the README, in the PHPDoc of the class a consumer calls, and on the
Control Panel screen itself. `BrandMembershipTransitionTest` pins each of its
edges, including the one that matters most: an unassigned user still cannot see
another brand's **records**. The rule is about people, never about data, and the
fail-closed scope is untouched by it.

The raw rows are reachable through `assignedUserIdsOf()` / `assignedBrandIdsOf()`,
which deliberately do *not* apply the rule and are named so they cannot be
mistaken for the member list.

#### Where the boundary is, and where it deliberately is not

`brand_user` is the only table in this package with a `brand_id` that does **not**
use `HasBrand`, and that omission is the considered part of the design. Under
the global scope, "which brands does this user belong to" could only ever return
the current brand — the wrong answer with no error — and in a console run or a
queue worker, where no brand is current, the fail-closed scope would read zero
membership rows and the transition rule would turn that into "everybody belongs
everywhere". Ambient scoping would invert the boundary in precisely the contexts
that have no session to notice.

So the isolation is explicit instead of ambient: every read names the brand id it
means. For the same reason the API refuses to guess — with multi-brand on and no
current brand it throws rather than falling back to the default brand, because
falling back would answer a question about brand B with brand A's memberships.

That this holds is a test, not a screenshot: a membership of one brand is neither
visible nor effective in another, deleting from one brand leaves the other's row
alone, and the Control Panel endpoint writes to the current brand while ignoring
any brand the request names.

#### Control Panel

**Users → Brand Members**, visible only in multi-brand mode (a single-brand
install has one brand and everybody is in it). Assign and remove per user; the
screen always acts on the brand in the switcher, which is why it has no brand
field to tamper with. Rejections are shown — inline at the row and in a summary
above it — following the pattern marketing 1.5.3 established, so a refused
action never reads as a dead button. Guarded by a new `manage brand members`
permission.

### Also in this release

- **`tests/Unit/IndexKeyLengthTest.php`**, adopted from notifications 1.0.4 —
  it compiles the addon's own migrations through Laravel's MySQL grammar in
  pretend mode and measures every index without a server. brand-context acquired
  the same exposure the moment it gained a unique over a string user id: under
  utf8mb4 a `varchar(255)` costs 1020 bytes in an index and InnoDB allows 3072,
  and SQLite has none of that arithmetic to fail on. `user_id` is capped at 191
  for that reason — 772 bytes for the whole key, with room to spare.
- The same test asserts that both columns of `brand_user_unique` are NOT NULL. A
  unique index does not constrain NULLs, so a nullable `user_id` would let the
  index sit there enforcing nothing — a defect that has already shipped twice in
  this family (notifications, automations). Here the unique *is* the membership,
  so it would have permitted unlimited duplicates.

### Notes

- Suite: **62 passed (143 assertions)**, up from 32.
- Not included on purpose: the consumption side in LeadHub. This release ends at
  the API.

## 1.4.0 — 2026-07-27

### Added — deriving the brand from a public token

The third and last execution class that never passed through `SetBrandFromSession`: confirmation links, unsubscribe links (including RFC 8058 one-click, which mail providers call themselves) and open/click tracking. A mail client arrives with no session, so no brand is current, the fail-closed scope hides the very record the token points at, and the link 404s. Tracking is the quiet one — the pixel returns 200 and stores nothing, so campaign statistics sit at 0 % forever and nothing looks broken.

The brand cannot come from the session here, so it comes from the token:

```php
Route::get('/confirm/{token}', ConfirmController::class)
    ->middleware(SetBrandFromRouteValue::class.':'.Subscription::class.',token,token');
```

Or directly:

```php
$brand = BrandContext::brandForUnique(Subscription::class, 'token', $token);
```

Three properties make this a fix rather than a hole in the isolation:

**The column must be unique across all brands.** That is the entire safety argument: one token, one record, one brand. When two records answer, `brandForUnique()` throws `AmbiguousBrandRecord` instead of picking one, because picking one means serving brand A's visitor a record of brand B. A column that is unique only *per brand* must never be passed.

**The negative path is untouched.** No record, no brand, no abort — the scope stays closed and the controller returns exactly what it returned before. An unknown token and another brand's token are indistinguishable, because both do nothing.

**The brand is always set explicitly, never inherited.** The manager is a singleton. In a long-lived process (Octane, a worker serving requests) a request with an unknown token would otherwise run under the previous visitor's brand. The middleware therefore forgets as deliberately as it sets. This was found by a test, not by reasoning — the first implementation leaked.

Single-brand installs pass straight through, as always.

## 1.3.0 — 2026-07-27

### Added — `RunsForEachBrand` for artisan commands

A console run has no session, so no brand is current. With multi-brand on, the global scope then fails closed and every query returns nothing — a scheduled command reports "0 processed" and looks perfectly healthy while doing nothing at all.

That failure mode is silent, survives indefinitely, and the hub QA run found it in four separate commands across three addons (digests, automation delays, webhook retries, webhook health). The trait supplies one implementation instead of four:

```php
use RunsForEachBrand;

protected $signature = 'automations:run-due {--brand= : Restrict to one brand}';

public function handle(): int
{
    return $this->forEachBrand(fn () => $this->process());
}
```

Single-brand installs are unaffected — the callback runs once, in the ambient context, with no brand switching at all.

### Notes

- Suite: **24 passed (42 assertions)**, including the scheduler case (no current brand, every brand walked) and the `--brand` restriction.

## 1.2.2 — 2026-07-27

### Fixed — the brand was resolved after route-model binding, so bound routes 404'd

- **`SetBrandFromSession` ran at the end of the `statamic.cp` stack, behind `SubstituteBindings`.** Route-model binding resolves `{webhook}`, `{delivery}`, `{automation}` and friends through the query builder; with no brand current at that moment the fail-closed scope hid the record, the lookup found nothing and the request died as a 404. Every edit, delete, toggle and detail page in every addon with bound models was unreachable under multi-brand.
- `pushMiddlewareToGroup` always appends, which is how it ended up there. The group is now rebuilt with the middleware spliced in directly before `SubstituteBindings`, falling back to appending when that middleware is absent.
- **The isolation is unchanged**, and that was verified rather than assumed: with the owning brand active the bound route answers 200, and the same record requested under a different brand still answers 404.

### Also in this release

- **`loadViewsFrom` no longer registers a directory that does not exist** (from 2026-07-25, previously untagged). The addon ships no Blade views, so the stale registration made a consumer's `php artisan view:cache` — part of a deploy `optimize` — fail with "directory does not exist".

### Notes

- The binding fix was found in the hub QA run, where two addons independently reported every detail page as 404.
- Suite: **20 passed (33 assertions)**.
