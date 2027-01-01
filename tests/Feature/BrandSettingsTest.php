<?php

use Goldnead\BrandContext\Http\Controllers\Cp\BrandSettingsController;
use Goldnead\BrandContext\Http\Requests\UpdateBrandSettingsRequest;
use Goldnead\BrandContext\Models\Brand;
use Goldnead\BrandContext\Models\BrandSetting;
use Goldnead\BrandContext\ServiceProvider;
use Goldnead\BrandContext\Settings\NavPlacement;
use Goldnead\BrandContext\Settings\SettingsManager;
use Goldnead\BrandContext\Settings\SettingsRegistry;
use Goldnead\BrandContext\Tests\Fixtures\BrokenAddonSettings;
use Goldnead\BrandContext\Tests\Fixtures\FakeAddonSettings;
use Goldnead\BrandContext\Tests\Fixtures\FakeUser;
use Goldnead\BrandContext\Tests\Fixtures\LateAddonSettings;
use Goldnead\BrandContext\Tests\Fixtures\NavParentAddonSettings;
use Goldnead\BrandContext\Tests\Fixtures\OrderedAddonSettings;
use Goldnead\BrandContext\Tests\TestCase;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Statamic\CP\Navigation\NavItem;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Preference;
use Statamic\Facades\User as StatamicUser;

/**
 * The settings layer.
 *
 * The properties asserted here are the ones the three per-addon versions each
 * promised separately, plus the one none of them could: that two brands do not
 * share a value, and that switching brand actually moves the live config.
 */
beforeEach(function () {
    // The packaged config, as a host's `config/widgets.php` would have it.
    // Captured as the baseline the first time the manager applies, so it has to
    // be in place before anything else happens.
    config()->set('widgets', [
        'label' => 'packaged',
        'withdrawal_text' => null,
        'retention' => ['days' => 30],
        'enabled' => true,
        'redact_keys' => ['authorization'],
        'retry_on_status' => [500, 502, 504],
        'strategy' => 'exponential',
    ]);

    $registry = app(SettingsRegistry::class);
    $registry->flush();
    $registry->register(FakeAddonSettings::class);

    $this->settings = app(SettingsManager::class);
});

it('follows the config file when nothing is stored', function () {
    $this->settings->apply(force: true);

    expect(config('widgets.retention.days'))->toBe(30)
        ->and($this->settings->for('widgets')->get('retention.days'))->toBe(30);

    expect(BrandSetting::query()->count())->toBe(0);
});

it('puts a stored override onto the live config', function () {
    $this->settings->for('widgets')->save(['retention.days' => 7]);

    expect(config('widgets.retention.days'))->toBe(7);

    // And it survives a fresh apply, which is what every other process does.
    $this->settings->apply(force: true);

    expect(config('widgets.retention.days'))->toBe(7);
});

it('deletes the row instead of pinning a value equal to the packaged default', function () {
    $scope = $this->settings->for('widgets');

    $scope->save(['retention.days' => 7]);
    expect(BrandSetting::query()->where('key', 'retention.days')->count())->toBe(1);

    $scope->save(['retention.days' => 30]);

    expect(BrandSetting::query()->where('key', 'retention.days')->count())->toBe(0)
        ->and(config('widgets.retention.days'))->toBe(30);
});

it('keeps an override when the same value is saved twice in a later process', function () {
    // Gemeldet am 07.09.2026 an `statamic-offers`, `seller.contact`: einen Wert
    // ueberschreiben, speichern, dasselbe Formular ein zweites Mal speichern —
    // und die Zeile war weg, der Wert zurueck auf der Paketvorgabe. Ohne Fehler,
    // ohne Meldung.
    //
    // Der zweite Speichervorgang faellt in einen anderen Prozess als der erste,
    // und genau da sass es: die Baseline wurde erst beim ersten Zugriff
    // eingesammelt, und der erste Zugriff war `packagedDefault()` waehrend des
    // Speicherns. Zu dem Zeitpunkt hatte `apply()` aus `app->booted()` die
    // Ueberschreibung laengst auf die Config gelegt. Die Baseline hielt also die
    // Ueberschreibung fuer die Paketvorgabe, der Vergleich traf zu, und die Zeile
    // wurde als "entspricht ohnehin dem Default" geloescht.
    //
    // Ein Test in EINEM Prozess sieht das nie: dort wird die Baseline beim ersten
    // Speichern noch von der sauberen Config genommen.

    // Prozess 1: der Betreiber ueberschreibt einen Wert.
    $this->settings->for('widgets')->save(['label' => 'widerruf@nordlicht.example']);

    expect(BrandSetting::query()->where('key', 'label')->count())->toBe(1);

    // Prozess 2: frischer Boot. Die Config steht wieder auf den Werten der
    // Dateien, der Manager kennt noch keine Baseline, und `apply()` legt die
    // gespeicherte Ueberschreibung darueber — vor allem anderen.
    config()->set('widgets.label', 'packaged');
    app()->forgetInstance('brand-context.settings');
    app()->forgetInstance(SettingsManager::class);

    $settings = app(SettingsManager::class);
    $settings->apply(force: true);

    expect(config('widgets.label'))->toBe('widerruf@nordlicht.example');

    // Zweites Speichern desselben Werts. Nichts hat sich geaendert, also darf
    // sich auch nichts aendern.
    $settings->for('widgets')->save(['label' => 'widerruf@nordlicht.example']);

    expect(BrandSetting::query()->where('key', 'label')->count())->toBe(1)
        ->and(config('widgets.label'))->toBe('widerruf@nordlicht.example');

    // Und die Paketvorgabe ist immer noch die Paketvorgabe: "zurueck auf
    // Standard" muss weiter erreichbar bleiben, sonst haette der Fix nur die
    // Verwechslung in die andere Richtung gedreht.
    $settings->for('widgets')->save(['label' => 'packaged']);

    expect(BrandSetting::query()->where('key', 'label')->count())->toBe(0)
        ->and(config('widgets.label'))->toBe('packaged');
});

it('keeps false, zero and the empty list apart from unset', function () {
    $scope = $this->settings->for('widgets');

    $scope->save(['enabled' => false, 'redact_keys' => []]);

    expect(config('widgets.enabled'))->toBeFalse()
        ->and(config('widgets.redact_keys'))->toBe([])
        ->and(BrandSetting::query()->count())->toBe(2);

    // Null is a real value for a nullable field, and storing it must not be
    // read back as "no override".
    $scope->save(['retention.days' => null]);

    expect(config('widgets.retention.days'))->toBeNull()
        ->and(BrandSetting::query()->where('key', 'retention.days')->count())->toBe(1);
});

it('types a value on the way in, whichever write path it came from', function () {
    // Straight to the store, past the Control Panel controller — a console
    // command, a data migration, a call through the BrandSettings facade. The
    // coercion used to live in the controller alone, so every one of these
    // paths could store a string where an integer belongs. A "30" there never
    // equals the packaged 30, so the row could never be deleted, and every
    // reader of config() got a string where the code expects a number.
    $scope = $this->settings->for('widgets');

    $scope->save(['retention.days' => '7', 'enabled' => '0', 'label' => 123]);

    expect(config('widgets.retention.days'))->toBe(7)
        ->and(config('widgets.enabled'))->toBeFalse()
        ->and(config('widgets.label'))->toBe('123');

    // And the typed value is now comparable to the packaged default, so
    // "back to default" reaches the delete branch.
    $scope->save(['retention.days' => '30']);

    expect(BrandSetting::query()->where('key', 'retention.days')->count())->toBe(0);
});

it('lets a list of integers return to its packaged default', function () {
    // A textarea hands back strings. Stored as `["500","502","504"]` they
    // never equal a packaged `[500, 502, 504]`, so the row could never be
    // deleted: the field stayed pinned forever, a later release could not move
    // it, and a reader doing in_array($code, …, true) silently stopped
    // matching. Found in webhook-manager's retry status list, 06.09.2026.
    $scope = $this->settings->for('widgets');

    $scope->save(['retry_on_status' => ['500', '502', '504']]);

    expect(config('widgets.retry_on_status'))->toBe([500, 502, 504])
        ->and(BrandSetting::query()->where('key', 'retry_on_status')->count())->toBe(0);
});

it('refuses a select value that is not one of the offered options', function () {
    $user = new FakeUser('admin', 'admin@example.com', null, ['manage widget settings']);

    $ok = settingsRequest(['namespace' => 'widgets', 'settings' => ['strategy' => 'fixed']], $user);
    $bad = settingsRequest(['namespace' => 'widgets', 'settings' => ['strategy' => 'sha257']], $user);

    // Offered as a plain string this field renders as a free-text box and the
    // first typo reaches the code that consumes it. The rule closes the set.
    expect(validatorFor($ok)->passes())->toBeTrue()
        ->and(validatorFor($bad)->passes())->toBeFalse();
});

it('reads select options written either way round', function () {
    // The map spelling, as the contract documents it.
    expect(SettingsRegistry::normaliseOptions(['new' => 'Neu', 'won' => 'Gewonnen']))
        ->toBe([
            ['value' => 'new', 'label' => 'Neu'],
            ['value' => 'won', 'label' => 'Gewonnen'],
        ]);

    // The list spelling, which is what Statamic's own Select takes and what
    // leadhub and webhook-manager wrote on the first day this existed. Read as
    // a map it would offer the allowed values as [0, 1] and the validation
    // would refuse every real answer — nobody could save the field at all,
    // and the message would blame the value rather than the misread contract.
    expect(SettingsRegistry::normaliseOptions([
        ['value' => 'new', 'label' => 'Neu'],
        ['value' => 'won'],
    ]))->toBe([
        ['value' => 'new', 'label' => 'Neu'],
        ['value' => 'won', 'label' => 'won'],
    ]);
});

it('ignores a key the addon does not offer', function () {
    $this->settings->for('widgets')->save(['secret.token' => 'nope']);

    expect(BrandSetting::query()->count())->toBe(0)
        ->and(config('widgets.secret.token'))->toBeNull();
});

it('does not let a row left over from an older release reach the config', function () {
    // A field that existed in a previous version of the addon and no longer
    // does. The row survives an upgrade; the value must not.
    BrandSetting::query()->create([
        'brand_id' => app('brand-context')->currentId(),
        'namespace' => 'widgets',
        'key' => 'removed_in_v2',
        'value' => 'ghost',
    ]);

    $this->settings->forget('widgets');
    $this->settings->apply(force: true);

    expect(config('widgets.removed_in_v2'))->toBeNull();
});

it('keeps two brands apart and moves the config when the brand changes', function () {
    $this->enableMultiBrand();

    $default = Brand::default();
    $other = Brand::query()->create(['handle' => 'second', 'name' => 'Second']);

    $manager = app('brand-context');
    $settings = $this->settings;

    // Without the listener the manager never hears about a switch, so wire it
    // the way the service provider does at boot.
    $manager->onBrandChanged(fn () => $settings->brandChanged());

    $manager->setCurrent($default);
    $settings->apply(force: true);
    $settings->for('widgets')->save(['label' => 'first brand']);

    $manager->setCurrent($other);

    // The other brand has stored nothing, so it sees the packaged value — not
    // the first brand's. This is the assertion the per-addon tables could not
    // make at all: they have no brand column, so both brands read one row.
    expect(config('widgets.label'))->toBe('packaged');

    $settings->for('widgets')->save(['label' => 'second brand']);
    expect(config('widgets.label'))->toBe('second brand');

    $manager->setCurrent($default);
    expect(config('widgets.label'))->toBe('first brand');

    expect(BrandSetting::query()->acrossBrands()->count())->toBe(2);
});

it('restores the previous brand config after runFor', function () {
    $this->enableMultiBrand();

    $default = Brand::default();
    $other = Brand::query()->create(['handle' => 'second', 'name' => 'Second']);

    $manager = app('brand-context');
    $settings = $this->settings;
    $manager->onBrandChanged(fn () => $settings->brandChanged());

    $manager->setCurrent($default);
    $settings->apply(force: true);
    $settings->for('widgets')->save(['label' => 'first brand']);

    $manager->runFor($other, function () use ($settings) {
        $settings->for('widgets')->save(['label' => 'second brand']);
        expect(config('widgets.label'))->toBe('second brand');
    });

    // The whole point: what runs after the callback must not still be holding
    // the callback's brand.
    expect(config('widgets.label'))->toBe('first brand');
});

it('applies an addon that registered after the first apply', function () {
    // Ein Addon, das sich spaet anmeldet: ein `bootAddon()`, das nach `booted`
    // laeuft, ein zur Laufzeit eingeschaltetes Addon, ein Octane-Arbeiter auf
    // einem anders gebooteten Container. Die Zeile liegt in der Tabelle, das
    // Speichern hat gemeldet, dass es geklappt hat — und `config()` antwortet
    // fuer den Rest des Prozesses mit der Paketvorgabe.
    //
    // **Dieser Test hat die Lage zwei Tage lang nicht geprueft, sondern
    // umgangen.** Er rief `apply()` selbst ein zweites Mal auf und belegte
    // damit nur, dass ein zweites `apply()` den Nachzuegler mitnimmt. Sein
    // eigener Kommentar benannte woertlich, was er nicht prueft: auf einer
    // Einmarken-Installation wechselt die Marke nie, also stoesst nichts je ein
    // zweites `apply()` an. Gemessen am 07.09.2026 im Playground: sieben von
    // zwoelf gespeicherten Werten kamen an.
    //
    // Deshalb hier die echte Reihenfolge des Betriebs: die Zeilen liegen in der
    // Datenbank, die Provider booten nacheinander, `apply()` laeuft aus
    // `app->booted()` **einmal**, und danach meldet sich noch ein Addon an.
    config()->set('latecomer', ['flag' => false]);

    BrandSetting::query()->create([
        'brand_id' => app('brand-context')->currentId(),
        'namespace' => 'latecomer',
        'key' => 'flag',
        'value' => true,
    ]);

    $this->settings->apply();

    app(SettingsRegistry::class)->register(LateAddonSettings::class);

    // Kein zweites `apply()`. Die Anmeldung selbst holt nach, was sie verpasst
    // hat.
    expect(config('latecomer.flag'))->toBeTrue();

    // Und der naechste `apply()` — der in einer Anfrage durchaus kommt — nimmt
    // es nicht wieder weg. Die Liste der angewandten Namensraeume muss den
    // Nachzuegler kennen, sonst faellt der billige Ausstieg auseinander.
    $this->settings->apply();

    expect(config('latecomer.flag'))->toBeTrue();
});

it('does not poison the cache when multi-brand runs without a resolved brand', function () {
    // A console command that never set a brand. The manager used to ask
    // currentId(), which falls back to the default brand — while BrandScope
    // asks hasCurrent(), which is false, and fails closed. So the manager
    // believed it was serving brand 1, got no rows, and wrote that empty
    // result into the cache under brand 1's key, forever. The next request
    // that really had brand 1 current then ran on packaged defaults.
    $this->enableMultiBrand();

    $default = Brand::default();
    $manager = app('brand-context');
    $settings = $this->settings;
    $manager->onBrandChanged(fn () => $settings->brandChanged());

    $manager->setCurrent($default);
    $settings->apply(force: true);
    $settings->for('widgets')->save(['label' => 'stored']);

    // Now drop the brand, the way a console process has it.
    $manager->forget();

    expect($manager->hasCurrent())->toBeFalse()
        ->and(config('widgets.label'))->toBe('packaged');

    // And the brand's own settings are still intact when it comes back.
    $manager->setCurrent($default);

    expect(config('widgets.label'))->toBe('stored');
});

it('leaves a runtime config change alone when the brand switches', function () {
    // The first version reset the whole config root on every apply, which also
    // threw away anything the host had set at runtime: a feature flag, a
    // middleware, a feature-flag package. Silently, and on every iteration of
    // a RunsForEachBrand loop inside a queue worker. Measured in
    // statamic-leadhub on 06.09.2026, where it turned 20 of that addon's own
    // tests red for no reason of its own.
    $this->enableMultiBrand();

    $default = Brand::default();
    $other = Brand::query()->create(['handle' => 'second', 'name' => 'Second']);

    $manager = app('brand-context');
    $settings = $this->settings;
    $manager->onBrandChanged(fn () => $settings->brandChanged());

    $manager->setCurrent($default);
    $settings->apply(force: true);

    // Not a setting this layer offers — nobody's business but the host's.
    config()->set('widgets.runtime_flag', true);

    $manager->setCurrent($other);
    expect(config('widgets.runtime_flag'))->toBeTrue();

    $manager->setCurrent($default);
    expect(config('widgets.runtime_flag'))->toBeTrue();
});

it('takes back its own override when the brand no longer has one', function () {
    // The other half of the same change: undoing key by key must still undo.
    $this->enableMultiBrand();

    $default = Brand::default();
    $other = Brand::query()->create(['handle' => 'second', 'name' => 'Second']);

    $manager = app('brand-context');
    $settings = $this->settings;
    $manager->onBrandChanged(fn () => $settings->brandChanged());

    $manager->setCurrent($default);
    $settings->apply(force: true);
    $settings->for('widgets')->save(['label' => 'first brand']);

    $manager->setCurrent($other);

    expect(config('widgets.label'))->toBe('packaged');
});

it('still draws the screen on an install whose migrations never ran', function () {
    // The likeliest first impression on a standalone install of one addon:
    // installed from the Marketplace, `php artisan migrate` not run yet.
    // `BrandManager::default()` throws there — correctly, it is the honest
    // answer to "which brand is this" — but the settings screen must not pass
    // that on as a 500. Reading needs no brand at all.
    //
    // The block runs on a second, empty in-memory SQLite connection without
    // migrations (see `withUnmigratedDatabase()`), not after a `Schema::dropIfExists()`
    // on the real one: that DDL commits implicitly under MySQL and would leak
    // into the following tests.
    $this->withUnmigratedDatabase(function () {
        // Ein Prozess, der nie eine Marke aufloesen konnte — nicht einer, dem eine
        // schon aufgeloeste unter den Fuessen weggeloescht wurde. Der Unterschied
        // ist nicht kosmetisch: `BrandManager` merkt sich die Standardmarke
        // absichtlich fuer den Prozess, und `forget()` raeumt nur die *aktuelle*
        // Marke weg. Stand hier vorher `app('brand-context')->forget()`, hing der
        // Test daran, ob beim Booten schon jemand `default()` gefragt hatte: unter
        // der In-Memory-SQLite steht die Datenbank zu dem Zeitpunkt noch nicht,
        // unter MySQL schon. Derselbe Test war deshalb auf dem einen Treiber gruen
        // und auf dem anderen rot, und was er dort meldete, war nicht der Defekt,
        // den er sucht.
        app()->forgetInstance('brand-context');
        app()->forgetInstance('brand-context.settings');

        $controller = app(BrandSettingsController::class);

        // As an Inertia visit, so the response is JSON. Rendering the first visit
        // would need the application's root Blade view, which the testbench
        // skeleton has no reason to ship.
        $request = Request::create('/cp/brand-settings', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $request->setUserResolver(fn () => new FakeUser('admin', 'admin@example.com', null, ['manage widget settings']));

        $props = $controller->index($request)->toResponse($request)->getData(true)['props'];

        expect($props['brand'])->toBeNull()
            ->and($props['writable'])->toBeFalse()
            ->and($props['multiBrand'])->toBeFalse()
            // And it still shows what the config files say, so the page is worth
            // opening rather than merely not broken.
            ->and($props['sections'][0]['values']['label'])->toBe('packaged');
    });
});

it('refuses two addons claiming the same namespace', function () {
    // Zwei Pakete, die `automations` beanspruchen, wuerden sich gegenseitig in
    // die Zeilen schreiben, und wer zuletzt bootet, gewinnt still. Der zweite
    // wird deshalb nicht uebernommen — aber er nimmt auch nicht den ersten mit.
    $registry = app(SettingsRegistry::class);

    $other = new class extends FakeAddonSettings {};

    $registry->register($other::class);

    expect($registry->provider('widgets'))->toBe(FakeAddonSettings::class)
        ->and($registry->failures()[0]['reason'])->toContain('already registered');
});

it('refuses a class that does not implement the contract', function () {
    app(SettingsRegistry::class)->register(stdClass::class);

    expect(app(SettingsRegistry::class)->failures()[0]['reason'])
        ->toContain('must implement');
});

it('keeps the installation up when an addon registers itself wrongly', function () {
    // Am 07.09.2026 lag der Playground mehrfach vollstaendig auf HTTP 500, jedes
    // Mal weil ein Nachbar-Addon sich fehlerhaft anmeldete: fehlender Import,
    // undefinierte Methode, eine Klasse, die den Vertrag nicht erfuellt
    // (`Goldnead\Notifications\Settings`, zwanzig Minuten). Die Registry warf
    // beim Booten, und damit war das ganze Control Panel weg — auch fuer die
    // Addons, die nichts dafuer konnten. Nach dem Veroeffentlichen ist das die
    // lahmgelegte Installation eines Kunden.
    $registry = app(SettingsRegistry::class);

    // Ein fehlender Import sieht so aus: der Klassenname existiert nicht.
    $registry->register('Goldnead\Nachbar\Settings');
    $registry->register(stdClass::class);

    // Die Installation steht, und das Addon, das sich sauber angemeldet hat,
    // arbeitet weiter.
    expect($registry->has('widgets'))->toBeTrue();

    $this->settings->for('widgets')->save(['label' => 'immer noch da']);

    expect(config('widgets.label'))->toBe('immer noch da');
});

it('leaves out a boolean field whose packaged default is not a boolean, and says so', function () {
    // Gemessen an `statamic-preference-center`: dessen `sources.*` stehen in
    // der Config auf dem String `'auto'`. Als `boolean` deklariert weist
    // `UpdateBrandSettingsRequest` genau diesen Vorgabewert ab — auf einer
    // frischen Installation ist damit der GANZE Abschnitt unspeicherbar, bis
    // jemand jedes betroffene Feld von Hand anfasst.
    Log::spy();

    config()->set('latecomer', ['flag' => true, 'source' => 'auto']);

    $registry = app(SettingsRegistry::class);
    $registry->register(LateAddonSettings::class);

    // Das kaputte Feld faellt weg, das gesunde daneben bleibt.
    expect(array_keys($registry->fields('latecomer')))->toBe(['flag']);

    // Und es faellt nicht still weg.
    $failure = collect($registry->failures())->firstWhere('addon', 'latecomer');

    expect($failure['reason'])->toContain('[source]')
        ->and($failure['reason'])->toContain('string')
        ->and($failure['reason'])->toContain('select');

    // Der Abschnitt ist damit wieder speicherbar: die Regeln kennen nur noch
    // Felder, deren Vorgabewert die Validierung auch passieren kann.
    $user = new FakeUser('admin', 'admin@example.com', null, ['manage latecomer settings']);
    $request = settingsRequest(['namespace' => 'latecomer', 'settings' => ['flag' => true]], $user);

    expect(validatorFor($request)->passes())->toBeTrue();
});

it('keeps a boolean field whose packaged default the validation would accept', function () {
    // Genau die Werte, die Laravels `boolean`-Regel durchlaesst — sonst waere
    // die Wache strenger als das, wogegen sie schuetzt.
    foreach ([true, false, 1, 0, '1', '0', null] as $default) {
        app(SettingsRegistry::class)->flush();
        config()->set('latecomer', ['flag' => true, 'source' => $default]);

        $registry = app(SettingsRegistry::class);
        $registry->register(LateAddonSettings::class);

        expect(array_keys($registry->fields('latecomer')))
            ->toBe(['flag', 'source'], 'Vorgabe: '.var_export($default, true));
    }
});

it('keeps the installation up even with app.debug on', function () {
    // Die erste Fassung warf bei `APP_DEBUG`, damit ein Addon-Entwickler seinen
    // Fehler sofort sieht. Der Playground faehrt genau so, und dort arbeiten
    // acht Trupps gleichzeitig — der Ausnahmezweig war also in der Umgebung
    // scharf, in der der Schaden am groessten ist.
    config()->set('app.debug', true);

    $registry = app(SettingsRegistry::class);
    $registry->register('Goldnead\Nachbar\Settings');

    expect($registry->has('widgets'))->toBeTrue()
        ->and($registry->failures())->toHaveCount(1);
});

it('names an addon that could not register instead of leaving a hole', function () {
    // Die Gegenrichtung, und sie ist der eigentliche Punkt: ein Fehler, der
    // schweigt, ist keine Loesung. Wer das Werfen abschaltet, muss den Ausfall
    // sichtbar machen — sonst fehlt der Abschnitt einfach, und niemand merkt es.
    Log::spy();

    $registry = app(SettingsRegistry::class);
    $registry->register('Goldnead\Nachbar\Settings');

    // Im Log, mit Ursache.
    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message) => str_contains($message, 'Goldnead\Nachbar\Settings')
            && str_contains($message, 'must implement'))
        ->once();

    // Und auf der Seite selbst.
    $request = Request::create('/cp/brand-settings', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
    $request->setUserResolver(fn () => new FakeUser('admin', 'admin@example.com', null, ['manage widget settings']));

    $props = app(BrandSettingsController::class)->index($request)->toResponse($request)->getData(true)['props'];

    expect($props['failures'])->toHaveCount(1)
        ->and($props['failures'][0]['addon'])->toBe('Goldnead\Nachbar\Settings')
        ->and($props['failures'][0]['reason'])->toContain('must implement');
});

it('drops an addon whose field list throws, rather than showing it empty', function () {
    // `settingsGroups()` laeuft aus `applyNamespace()` und damit aus
    // `app->booted()`. Eine Absicherung allein in `register()` haette diesen
    // Weg offen gelassen: das Addon meldet sich sauber an und faellt erst beim
    // Aufzaehlen seiner Felder auseinander — mit demselben Ergebnis, einer
    // Installation auf 500.
    Log::spy();

    config()->set('kaputt', ['flag' => false]);

    $registry = app(SettingsRegistry::class);
    $registry->register(BrokenAddonSettings::class);

    $this->settings->apply(force: true);

    // Die Anmeldung faellt ganz weg statt halb zu stehen: ein registriertes
    // Addon mit null Feldern waere ein leerer Abschnitt, den niemand als Fehler
    // liest.
    expect($registry->has('kaputt'))->toBeFalse()
        ->and(config('widgets.label'))->toBe('packaged');

    $request = Request::create('/cp/brand-settings', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
    $request->setUserResolver(fn () => new FakeUser('admin', 'admin@example.com', null, ['manage widget settings']));

    $props = app(BrandSettingsController::class)->index($request)->toResponse($request)->getData(true)['props'];

    expect(Arr::pluck($props['sections'], 'namespace'))->toBe(['widgets'])
        ->and($props['failures'][0]['addon'])->toBe('kaputt')
        ->and($props['failures'][0]['reason'])->toContain('Goldnead\Kaputt\Fields');
});

/**
 * Authorisation, at the request boundary rather than at the model.
 *
 * Called directly with a user resolver rather than over HTTP, which is how the
 * membership screen next door is tested: the Statamic Control Panel routes do
 * not boot in this testbench, and a test that skipped the check to get a
 * response would be asserting nothing about the thing it names.
 */
function settingsRequest(array $payload, ?FakeUser $user): UpdateBrandSettingsRequest
{
    $request = UpdateBrandSettingsRequest::create('/cp/brand-settings', 'PATCH', $payload);
    $request->setContainer(app());
    $request->setUserResolver(fn () => $user);

    return $request;
}

/**
 * A validator over only the keys a payload actually carries.
 *
 * The real rules require every field to be `present`, because the screen posts
 * a whole section at a time. A test about one field's rule would otherwise
 * fail on the absence of the other five and prove nothing about the rule it
 * names.
 */
function validatorFor(UpdateBrandSettingsRequest $request): Validator
{
    $payload = $request->all();
    $rules = collect($request->rules())
        ->filter(fn ($rule, $key) => Arr::has($payload, str_replace('\\.', '.', $key)))
        ->all();

    return validator($payload, $rules);
}

it('lets somebody with the addon permission write that addon', function () {
    $user = new FakeUser('admin', 'admin@example.com', null, ['manage widget settings']);

    expect(settingsRequest(['namespace' => 'widgets', 'settings' => ['label' => 'x']], $user)->authorize())
        ->toBeTrue();
});

it('refuses a namespace the user has no permission for', function () {
    // Holding one addon's permission must not open another's. This is the
    // whole reason the request takes one namespace and checks the permission
    // that namespace declared, rather than a single page-level right.
    $user = new FakeUser('half', 'half@example.com', null, ['manage something else settings']);

    expect(settingsRequest(['namespace' => 'widgets', 'settings' => ['label' => 'x']], $user)->authorize())
        ->toBeFalse();
});

it('refuses a namespace nobody registered, rather than validating it', function () {
    // A payload naming an unregistered namespace has no permission attached to
    // it. Falling through to the rules would answer "the settings field is
    // required", which reads as a form bug instead of the refusal it is.
    $user = new FakeUser('admin', 'admin@example.com', null, ['manage widget settings']);

    expect(settingsRequest(['namespace' => 'invented', 'settings' => ['label' => 'x']], $user)->authorize())
        ->toBeFalse();
});

it('refuses when nobody is signed in', function () {
    expect(settingsRequest(['namespace' => 'widgets', 'settings' => ['label' => 'x']], null)->authorize())
        ->toBeFalse();
});

it('reports the permission the addon declared, not one derived from the namespace', function () {
    // `manage widget settings`, singular — the addons that shipped a screen
    // before this layer use names that a derived `manage widgets settings`
    // would silently stop matching.
    expect(app(SettingsRegistry::class)->permission('widgets'))->toBe('manage widget settings');
});

it('carries a legal text past the 255-character ceiling that string has', function () {
    // Der Fall, fuer den es `text` gibt: `offers.withdrawal.text` ist eine
    // Widerrufsbelehrung. Als `string` waere sie bei 255 Zeichen abgeschnitten
    // gewesen, also haette sie in die `.env` gemusst — wo sie niemand pflegt
    // und wo sie nicht je Marke stehen kann.
    $user = new FakeUser('admin', 'admin@example.com', null, ['manage widget settings']);
    $lang = str_repeat('Sie haben das Recht, binnen 14 Tagen zu widerrufen. ', 20);

    expect(mb_strlen($lang))->toBeGreaterThan(255);

    $request = settingsRequest([
        'namespace' => 'widgets',
        'settings' => ['withdrawal_text' => $lang],
    ], $user);

    expect(validatorFor($request)->passes())->toBeTrue();
});

it('still refuses a legal text that has stopped being a setting', function () {
    // Viertausend Zeichen lassen Platz fuer eine Belehrung. Was laenger ist,
    // ist ein Dokument und gehoert an eine andere Stelle — dieselbe Zahl und
    // dieselbe Begruendung wie beim Einwilligungstext in `statamic-payments`.
    $user = new FakeUser('admin', 'admin@example.com', null, ['manage widget settings']);

    $request = settingsRequest([
        'namespace' => 'widgets',
        'settings' => ['withdrawal_text' => str_repeat('x', 4001)],
    ], $user);

    expect(validatorFor($request)->passes())->toBeFalse();
});

it('stores a text as the string it is', function () {
    // Kein eigener Speichertyp: `text` unterscheidet sich von `string` nur in
    // der Laengengrenze und im Eingabefeld. Ein zweiter Typ im Speicher waere
    // eine Unterscheidung ohne Unterschied.
    $this->settings->apply(force: true);
    $this->settings->for('widgets')->save(['withdrawal_text' => "Zeile eins\nZeile zwei"]);

    expect(config('widgets.withdrawal_text'))->toBe("Zeile eins\nZeile zwei");
});

/**
 * Der Wachhund gegen ein Addon, das seine Config zu spaet zusammenfuehrt.
 *
 * Gemessen am 08.09.2026 an `statamic-lead-magnets` (`ad6bd81`) und
 * `statamic-marketing`: beide hingen ihr `mergeConfigFrom` in `bootAddon()`,
 * und Statamic ruft das aus einem eigenen, spaeteren `app->booted()`-Rueckruf
 * als diese Schicht. Der Root war im Moment der Baseline leer, das `??=` hat
 * diese Leere fuer den Prozess eingefroren, und danach entsprach kein
 * gespeicherter Wert je seinem Paket-Default — keine Zeile in `brand_settings`
 * wurde je geloescht, jede Einstellung war festgenagelt, ohne Fehler und ohne
 * Meldung.
 */
it('does not freeze an empty config root as the baseline', function () {
    Log::spy();

    // `latecomer` bekommt hier absichtlich keine Config: das ist das Addon,
    // dessen Merge noch aussteht.
    expect(config('latecomer'))->toBeNull();

    app(SettingsRegistry::class)->register(LateAddonSettings::class);
    $this->settings->apply(force: true);

    // Jetzt erst laeuft das `bootAddon()` des Addons und fuehrt die Paketwerte
    // zusammen.
    config()->set('latecomer', ['flag' => false, 'source' => true]);

    // Nichts wurde festgenagelt, also kommt die Baseline jetzt zustande — und
    // `packagedDefault()` kann wieder antworten. Vor dieser Wache blieb hier
    // fuer immer `null` stehen.
    expect($this->settings->packagedDefault('latecomer', 'flag'))->toBeFalse()
        ->and($this->settings->packagedDefault('latecomer', 'source'))->toBeTrue();
});

it('warns exactly once about a config root that was empty when it applied', function () {
    Log::spy();

    app(SettingsRegistry::class)->register(LateAddonSettings::class);

    // Zweimal anwenden, wie es ein Markenwechsel tut. Eine Warnung, die in
    // einer Schleife steht, liest niemand.
    $this->settings->apply(force: true);
    $this->settings->apply(force: true);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []) => str_contains($message, 'register()')
            && ($context['namespace'] ?? null) === 'latecomer'
            && ($context['config_root'] ?? null) === 'latecomer')
        ->once();

    // Und genau eine insgesamt: `widgets` steht rechtzeitig da und taucht
    // deshalb gar nicht erst auf. Eine Wache, die auch den korrekten Fall
    // meldet, ist in einer Woche Rauschen.
    Log::shouldHaveReceived('warning')->once();
});

it('never takes an already applied override as the packaged default', function () {
    // Der Preis einer offenen Baseline, und er muss bezahlt bleiben: war der
    // Root beim ersten Anwenden leer, liegt beim naechsten Anwenden die eigene
    // Ueberschreibung auf der Config. Sie dort als Paketvorgabe einzusammeln
    // waere der `statamic-offers`-Fehler vom 07.09.2026 — der Betreiber
    // speichert denselben Wert ein zweites Mal, die Zeile wird als
    // "entspricht ohnehin dem Default" geloescht, und der Wert faellt still auf
    // die Paketvorgabe zurueck. Festgenagelt ist schlimm, den Wert des
    // Betreibers zu verlieren ist schlimmer.
    Log::spy();

    // Die Zeile liegt vor der Anmeldung in der Tabelle, wie auf jeder
    // Installation, die die Einstellung schon einmal gesetzt hat. Anders herum
    // holt die Anmeldung selbst ({@see SettingsRegistry::catchUp()}) einen
    // leeren Stand ab und merkt ihn sich fuer den Rest des Tests.
    BrandSetting::query()->create([
        'brand_id' => app('brand-context')->currentId(),
        'namespace' => 'latecomer',
        'key' => 'flag',
        'value' => true,
    ]);

    app(SettingsRegistry::class)->register(LateAddonSettings::class);

    $this->settings->apply(force: true);

    expect(config('latecomer.flag'))->toBeTrue();

    // Das verspaetete `mergeConfigFrom` legt die Paketwerte unter das, was
    // schon dasteht: die Ueberschreibung bleibt oben.
    config()->set('latecomer.source', true);

    $this->settings->apply(force: true);

    expect($this->settings->packagedDefault('latecomer', 'flag'))->toBeNull()
        ->and(config('latecomer.flag'))->toBeTrue();
});

/**
 * Die Tabs, ihre Reihenfolge und der Sprung aus der Seitenleiste.
 *
 * Seit dem 22.09.2026 ist die Seite eine Tableiste statt einer Bahn von rund
 * neunzig Feldgruppen, und in der Seitenleiste steht ein Eintrag je Addon, der
 * auf `?section=<namensraum>` zeigt. Was hier geprueft wird, ist die Haelfte,
 * die im Browser nicht zu sehen ist: welcher Tab aufgeht, wenn die Seite
 * ankommt, und was passiert, wenn die URL etwas verlangt, das es nicht gibt
 * oder das der Angemeldete nicht darf.
 */
function settingsScreen(array $query = [], array $permissions = ['manage widget settings']): array
{
    $request = Request::create('/cp/brand-settings', 'GET', $query, server: ['HTTP_X_INERTIA' => 'true']);
    $request->setUserResolver(fn () => new FakeUser('admin', 'admin@example.com', null, $permissions));

    return app(BrandSettingsController::class)->index($request)->toResponse($request)->getData(true)['props'];
}

it('opens the tab the URL names', function () {
    // `statamic-automations` hat seinen Settings-Kindeintrag 2026 entfernt,
    // weil ein Menuepunkt, der nur weiterleitet, als Bug gemeldet wurde. Ein
    // Eintrag je Addon ist nur dann nicht derselbe Bug, wenn er den Tab
    // mitbringt, den er verspricht.
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(OrderedAddonSettings::class);

    $props = settingsScreen(
        ['section' => 'zeppelin'],
        ['manage widget settings', 'manage zeppelin settings'],
    );

    expect($props['initialSection'])->toBe('zeppelin');
});

it('falls back to the first tab instead of erroring on a section nobody registered', function () {
    // Ein Lesezeichen auf ein deinstalliertes Addon, ein Tippfehler, eine alte
    // Mail. Eine Einstellungsseite, die dafuer 404 antwortet, ist schlimmer
    // als eine, die auf dem falschen Tab aufgeht.
    expect(settingsScreen(['section' => 'gibt-es-nicht'])['initialSection'])->toBe('widgets');

    // Und ohne jeden Parameter, was der Aufruf aus dem Lesezeichen von frueher
    // ist.
    expect(settingsScreen()['initialSection'])->toBe('widgets');
});

it('refuses to open a tab the user may not manage', function () {
    // Sonst waere `?section=` eine URL, die entscheidet, was ein Bildschirm
    // zeigt, unabhaengig davon, was der Angemeldete sehen darf. Der Abschnitt
    // ist ohnehin nicht da — der Anfangswert darf ihn also auch nicht nennen,
    // sonst steht die Seite leer unter einer Leiste ohne den genannten Tab.
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(OrderedAddonSettings::class);

    $props = settingsScreen(['section' => 'zeppelin'], ['manage widget settings']);

    expect(Arr::pluck($props['sections'], 'namespace'))->toBe(['widgets'])
        ->and($props['initialSection'])->toBe('widgets');
});

it('leaves a user with no permission at all without tabs rather than with empty ones', function () {
    $props = settingsScreen([], ['manage something else settings']);

    expect($props['sections'])->toBe([])
        ->and($props['initialSection'])->toBeNull();
});

it('survives a section parameter that is not a string', function () {
    // `?section[]=widgets`. `in_array` auf einem Array waere kein Fehler,
    // sondern ein stiller Nichttreffer — geprueft wird es trotzdem, weil der
    // Wert aus der Adresszeile kommt und dort alles stehen kann.
    expect(settingsScreen(['section' => ['widgets']])['initialSection'])->toBe('widgets');
});

it('puts the tabs in the order the addons asked for, not the order they booted', function () {
    // `widgets` meldet sich zuerst an und sagt nichts, `zeppelin` danach und
    // bittet um Platz 10. Ohne bewusste Reihenfolge waere die Leiste die
    // Bootreihenfolge: auf zwei Installationen dieselben Addons, zwei
    // verschiedene Leisten.
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(OrderedAddonSettings::class);

    $props = settingsScreen([], ['manage widget settings', 'manage zeppelin settings']);

    expect(Arr::pluck($props['sections'], 'namespace'))->toBe(['zeppelin', 'widgets'])
        ->and($props['initialSection'])->toBe('zeppelin');
});

it('breaks a tie alphabetically, because twenty-two addons all say the same thing', function () {
    // Keines der zweiundzwanzig Addons nennt heute eine Reihenfolge. Ohne
    // Tiebreak waere die ganze Leiste Bootreihenfolge, und die Vorgabe waere
    // eine Zahl ohne Wirkung.
    config()->set('latecomer', ['flag' => true, 'source' => true]);
    app(SettingsRegistry::class)->register(LateAddonSettings::class);

    $props = settingsScreen([], ['manage widget settings', 'manage latecomer settings']);

    expect(Arr::pluck($props['sections'], 'namespace'))->toBe(['latecomer', 'widgets']);
});

it('takes an addon that declares neither an order nor an icon', function () {
    // Die harte Vorgabe des Tickets: zweiundzwanzig Addons erfuellen
    // `ProvidesSettings` und kennen die beiden neuen Methoden nicht. Keines
    // von ihnen darf angefasst werden muessen — und ein Interface mit
    // Pflichtmethoden waere am Tag des Updates ein Fatal beim Booten auf allen
    // zweiundzwanzig gewesen.
    $registry = app(SettingsRegistry::class);

    expect(method_exists(FakeAddonSettings::class, 'settingsOrder'))->toBeFalse()
        ->and(method_exists(FakeAddonSettings::class, 'settingsIcon'))->toBeFalse()
        ->and($registry->order('widgets'))->toBe(SettingsRegistry::DEFAULT_ORDER)
        ->and($registry->icon('widgets'))->toBe(SettingsRegistry::DEFAULT_ICON)
        // Und die Seite steht, mit allem, was sie vorher hatte.
        ->and($registry->failures())->toBe([])
        ->and(Arr::pluck(settingsScreen()['sections'], 'namespace'))->toBe(['widgets']);
});

it('reads an order and an icon from an addon that does declare them', function () {
    config()->set('zeppelin', ['label' => 'packaged']);

    $registry = app(SettingsRegistry::class);
    $registry->register(OrderedAddonSettings::class);

    expect($registry->order('zeppelin'))->toBe(10)
        ->and($registry->icon('zeppelin'))->toBe('lightning-bolt');
});

it('keeps the section when an addon falls over on the optional half', function () {
    // Die Gegenrichtung zu `settingsGroups()`: ohne Feldliste ist ein
    // Abschnitt nicht bedienbar und faellt zu Recht weg. Eine Reihenfolge ist
    // Ausstattung — wer daran scheitert, bekommt den Vorgabewert und behaelt
    // seinen Abschnitt. Ihn wegen einer Zahl zu verlieren waere die haertere
    // Strafe fuer den kleineren Fehler.
    Log::spy();

    config()->set('wackelig', ['label' => 'packaged']);

    $wackelig = new class extends OrderedAddonSettings
    {
        public static function settingsNamespace(): string
        {
            return 'wackelig';
        }

        public static function settingsConfigPath(): string
        {
            return 'wackelig';
        }

        public static function settingsPermission(): string
        {
            return 'manage wackelig settings';
        }

        public static function settingsOrder(): int
        {
            throw new RuntimeException('Class "Goldnead\Wackelig\Reihenfolge" not found');
        }
    };

    $registry = app(SettingsRegistry::class);
    $registry->register($wackelig::class);

    expect($registry->order('wackelig'))->toBe(SettingsRegistry::DEFAULT_ORDER)
        ->and($registry->has('wackelig'))->toBeTrue();

    $props = settingsScreen([], ['manage widget settings', 'manage wackelig settings']);

    // Der Abschnitt steht, der Ausfall steht daneben. Ein Fehler, der
    // schweigt, waere hier so wenig eine Loesung wie beim Anmelden.
    expect(Arr::pluck($props['sections'], 'namespace'))->toBe(['wackelig', 'widgets'])
        ->and($props['failures'][0]['addon'])->toBe('wackelig')
        ->and($props['failures'][0]['reason'])->toContain('settingsOrder()');
});

/**
 * Die Eintraege in der Seitenleiste.
 *
 * Gebaut in {@see ServiceProvider::registerSettingsScreen()},
 * einer je angemeldetem Addon, und zwar hier statt in den zweiundzwanzig
 * fremden ServiceProvidern: der Link ist fuer alle derselbe bis auf den
 * Namensraum, und wer sich angemeldet hat, weiss nur dieses Paket.
 *
 * Geprueft wird der echte Rueckruf, nicht eine Nachbildung davon. Statamic
 * bootet in dieser Testumgebung nicht ({@see TestCase}),
 * deshalb laeuft `Nav::build()` nicht — aber die Erweiterungen, die dieses
 * Paket angemeldet hat, liegen auf der Nav-Instanz und lassen sich einzeln
 * aufrufen. Was fehlt, ist alles, was Statamic selbst dazutut.
 *
 * @return array<int, NavItem>
 */
function settingsNavItems(FakeUser $user, ?Closure $prepare = null): array
{
    // `cp_route()` braucht beides, und ohne Statamics Boot steht keins davon.
    config()->set('statamic.cp.enabled', true);
    config()->set('statamic.cp.route', 'cp');

    // `NavItem::url()` fragt unterwegs Statamics Dateisystem-Manager, und der
    // kennt die Platte `standard` nur, weil Statamics eigener
    // FilesystemServiceProvider sie anlegt. Der laeuft hier nicht.
    config()->set('filesystems.disks.standard', ['driver' => 'local', 'root' => base_path()]);

    // Kinder bekommen ihre Kennung aus dem Anzeigenamen, und die Umschrift
    // liest diesen Schalter aus Statamics Config, die hier nicht geladen ist.
    config()->set('statamic.system.ascii_replace_extra_symbols', false);

    Route::get('/cp/brand-settings', fn () => '')
        ->name('statamic.cp.brand-context.settings.index');

    StatamicUser::swap(new class($user)
    {
        public function __construct(protected FakeUser $user) {}

        public function current(): FakeUser
        {
            return $this->user;
        }
    });

    $nav = Nav::getFacadeRoot();

    // Die Eintraege der Addons stehen vor dem Rueckruf dieses Pakets, wie sie
    // es in Statamic tun: der Rueckruf wird erst nach dem Booten angemeldet.
    if ($prepare !== null) {
        $prepare($nav);
    }

    $extensions = (new ReflectionProperty($nav, 'extensions'))->getValue($nav);

    foreach ($extensions as $extension) {
        $extension($nav);
    }

    return $nav->items();
}

it('folds every addon without a nav of its own into one general entry', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(OrderedAddonSettings::class);

    $items = settingsNavItems(new FakeUser('admin', 'admin@example.com', null, [
        'manage widget settings',
        'manage zeppelin settings',
    ]));

    // Ein Eintrag fuer alle, nicht einer je Addon: bei zwanzig Addons war die
    // Sektion "Settings" sonst eine Liste aus zwanzig Zeilen.
    expect(array_map(fn ($item) => $item->display(), $items))->toBe(['Addon Suite'])
        ->and($items[0]->section())->toBe('Settings')
        ->and($items[0]->url())->not->toContain('section=');
});

it('shows the general entry to a user who manages only an addon without a nav', function () {
    $items = settingsNavItems(new FakeUser('halb', 'halb@example.com', null, ['manage widget settings']));

    expect(array_map(fn ($item) => $item->display(), $items))->toBe(['Addon Suite']);
});

it('leaves the general entry out when every permitted addon has its own nav', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);

    // Zeppelin hat eine eigene Nav, Widgets darf der Benutzer nicht: nichts
    // bleibt fuer die allgemeine Seite uebrig.
    $items = settingsNavItems(new FakeUser('nur', 'nur@example.com', null, ['manage zeppelin settings']), function ($nav) {
        $nav->create('Zeppelin')->section('Tools')->url('/cp/zeppelin');
    });

    expect(array_map(fn ($item) => $item->display(), $items))->toBe(['Zeppelin']);
});

it('hangs the settings of an addon with its own nav as a child under that entry', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);

    $items = settingsNavItems(new FakeUser('admin', 'admin@example.com', null, [
        'manage widget settings',
        'manage zeppelin settings',
    ]), function ($nav) {
        $nav->create('Zeppelin')->section('Tools')->url('/cp/zeppelin');
    });

    $byName = [];
    foreach ($items as $item) {
        $byName[$item->display()] = $item;
    }

    // Kein eigener Eintrag mehr in "Settings" fuer Zeppelin, nur der eine
    // allgemeine fuer Widgets.
    expect(array_keys($byName))->toBe(['Zeppelin', 'Addon Suite'])
        ->and($byName['Addon Suite']->section())->toBe('Settings');

    $children = collect($byName['Zeppelin']->children())->values();

    expect($children)->toHaveCount(1)
        ->and($children[0]->display())->toBe('Settings')
        ->and($children[0]->url())->toContain('section=zeppelin')
        ->and(app(NavPlacement::class)->isViaParent('zeppelin'))->toBeTrue()
        ->and(app(NavPlacement::class)->isViaParent('widgets'))->toBeFalse();
});

it('falls back to the general page when the user hid the parent entry in the nav preferences', function (array $preferences) {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);
    Preference::partialMock()->shouldReceive('get')->with('nav')->andReturn($preferences);

    $items = settingsNavItems(new FakeUser('admin', 'admin@example.com', null, ['manage zeppelin settings']), function ($nav) {
        $nav->create('Zeppelin')->section('Tools')->url('/cp/zeppelin');
    });

    expect(array_map(fn ($item) => $item->display(), $items))->toBe(['Zeppelin', 'Addon Suite'])
        ->and(app(NavPlacement::class)->isViaParent('zeppelin'))->toBeFalse();
})->with([
    'item hidden' => [['sections' => ['tools' => ['items' => ['tools::zeppelin' => '@hide']]]]],
    'section hidden' => [['sections' => ['tools' => '@hide']]],
]);

it('keeps the children the parent entry already had, whether list or closure', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);

    $items = settingsNavItems(new FakeUser('admin', 'admin@example.com', null, ['manage zeppelin settings']), function ($nav) {
        $nav->create('Zeppelin')->section('Tools')->url('/cp/zeppelin')->children([
            'Flights' => '/cp/zeppelin/flights',
        ]);
    });

    $zeppelin = collect($items)->first(fn ($item) => $item->display() === 'Zeppelin');
    expect(collect($zeppelin->children())->map->display()->all())->toBe(['Flights', 'Settings']);
});

it('keeps the children of a parent entry that gives them as a closure', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);

    $items = settingsNavItems(new FakeUser('admin', 'admin@example.com', null, ['manage zeppelin settings']), function ($nav) {
        $nav->create('Zeppelin')->section('Tools')->url('/cp/zeppelin')->children(fn () => [
            'Flights' => '/cp/zeppelin/flights',
        ]);
    });

    $zeppelin = collect($items)->first(fn ($item) => $item->display() === 'Zeppelin');

    // Hier aufgeloest und nicht eingewickelt: ein ungeloestes Closure macht
    // Statamic zufolge jeden Eltern-Eintrag aktiv, dessen Kind dieselbe Route hat.
    expect(is_callable($zeppelin->children()))->toBeFalse()
        ->and(collect($zeppelin->children())->map->display()->all())->toBe(['Flights', 'Settings']);
});

it('marks only the settings child of the addon whose page is open as active', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);

    $items = settingsNavItems(new FakeUser('admin', 'admin@example.com', null, ['manage zeppelin settings']), function ($nav) {
        $nav->create('Zeppelin')->section('Tools')->url('/cp/zeppelin');
    });

    $child = collect($items[0]->children())->first();

    // Alle diese Unterpunkte teilen eine Route, Statamic vergleicht ohne Query.
    $request = Request::create('/cp/brand-settings', 'GET', ['section' => 'zeppelin']);
    $request->setRouteResolver(fn () => app('router')->getRoutes()->getByName('statamic.cp.brand-context.settings.index'));
    app()->instance('request', $request);
    expect($child->isActive())->toBeTrue();

    $request = Request::create('/cp/brand-settings', 'GET', ['section' => 'leadhub']);
    $request->setRouteResolver(fn () => app('router')->getRoutes()->getByName('statamic.cp.brand-context.settings.index'));
    app()->instance('request', $request);
    expect($child->isActive())->toBeFalse();
});

it('falls back to the general entry when the parent entry does not exist', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);

    // Keine Nav von Zeppelin unter dem genannten Namen (Addon-Nav fehlt oder
    // liegt in einer anderen Sektion).
    $items = settingsNavItems(new FakeUser('admin', 'admin@example.com', null, ['manage zeppelin settings']), function ($nav) {
        $nav->create('Zeppelin')->section('Content')->url('/cp/zeppelin');
    });

    expect(array_map(fn ($item) => $item->display(), $items))->toBe(['Zeppelin', 'Addon Suite'])
        ->and($items[0]->children())->toBeNull()
        ->and(app(NavPlacement::class)->isViaParent('zeppelin'))->toBeFalse();
});

it('falls back to the general entry when the user may not see the parent entry', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);

    $items = settingsNavItems(new FakeUser('admin', 'admin@example.com', null, ['manage zeppelin settings']), function ($nav) {
        $nav->create('Zeppelin')->section('Tools')->url('/cp/zeppelin')->can('view zeppelin');
    });

    // Das Kind wuerde mit dem Eltern-Eintrag verschwinden: Zeppelin waere
    // nirgends erreichbar.
    expect(array_map(fn ($item) => $item->display(), $items))->toBe(['Zeppelin', 'Addon Suite'])
        ->and($items[0]->children())->toBeNull()
        ->and(app(NavPlacement::class)->isViaParent('zeppelin'))->toBeFalse();
});

it('ignores a settingsNavParent() that is not two non-empty strings', function () {
    config()->set('zeppelin', ['label' => 'packaged']);

    $kaputt = new class extends OrderedAddonSettings
    {
        public static function settingsNavParent(): array
        {
            return ['Tools'];
        }
    };

    $registry = app(SettingsRegistry::class);
    $registry->register($kaputt::class);

    expect($registry->navParent('zeppelin'))->toBeNull()
        ->and($registry->navParent('widgets'))->toBeNull();

    $registry->flush();
    $registry->register(NavParentAddonSettings::class);

    expect($registry->navParent('zeppelin'))->toBe(['Tools', 'Zeppelin']);
});

it('leaves the sidebar alone when the user may manage nothing', function () {
    $items = settingsNavItems(new FakeUser('niemand', 'niemand@example.com', null, []));

    expect($items)->toBe([]);
});

it('names the entry and the tab by settingsTitle() when an addon declares one', function () {
    // Bis 25.09.2026 war der Addon-Name der einzige Weg, den Eintrag zu
    // benennen. statamic-inbox uebersetzte deshalb "Inbox" global mit
    // "Postfach-Einstellungen", und in der Addon-Liste von Statamic hiess das
    // Addon dann so. Ein eigener Titel trennt beides.
    config()->set('zeppelin', ['label' => 'packaged']);

    $titled = new class extends OrderedAddonSettings
    {
        public static function settingsTitle(): string
        {
            return 'Luftschiff-Einstellungen';
        }
    };

    $registry = app(SettingsRegistry::class);
    $registry->register($titled::class);

    // Before the sidebar: settingsNavItems() replaces the route list.
    $tabs = Arr::pluck(settingsScreen([], ['manage widget settings', 'manage zeppelin settings'])['sections'], 'title');

    $items = settingsNavItems(new FakeUser('admin', 'admin@example.com', null, [
        'manage widget settings',
        'manage zeppelin settings',
    ]));

    expect($registry->title('zeppelin'))->toBe('Luftschiff-Einstellungen')
        ->and($registry->title('widgets'))->toBe('Widgets')
        ->and(array_map(fn ($item) => $item->display(), $items))->toBe(['Addon Suite'])
        ->and($tabs)->toBe(['Luftschiff-Einstellungen', 'Widgets']);
});

/**
 * Die Seite selbst: ein Addon mit eigener Nav zeigt nur sich, ohne Tableiste,
 * die allgemeine Seite zeigt nur die anderen.
 */
it('shows only the addon of its own nav when the URL names it', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);
    app(NavPlacement::class)->remember('zeppelin', true);
    app(NavPlacement::class)->remember('widgets', false);

    $props = settingsScreen(['section' => 'zeppelin'], ['manage widget settings', 'manage zeppelin settings']);

    expect(Arr::pluck($props['sections'], 'namespace'))->toBe(['zeppelin'])
        ->and($props['initialSection'])->toBe('zeppelin')
        ->and($props['pageTitle'])->toBe('Zeppelin');
});

it('keeps the addons with their own nav off the general page', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);
    app(NavPlacement::class)->remember('zeppelin', true);
    app(NavPlacement::class)->remember('widgets', false);

    $props = settingsScreen([], ['manage widget settings', 'manage zeppelin settings']);

    expect(Arr::pluck($props['sections'], 'namespace'))->toBe(['widgets'])
        ->and($props['pageTitle'])->toBeNull();

    // Auch mit einer URL, die ein Addon der allgemeinen Seite nennt.
    $props = settingsScreen(['section' => 'widgets'], ['manage widget settings', 'manage zeppelin settings']);

    expect(Arr::pluck($props['sections'], 'namespace'))->toBe(['widgets'])
        ->and($props['initialSection'])->toBe('widgets')
        ->and($props['pageTitle'])->toBeNull();
});

it('puts an addon on the general page when its parent entry could not be placed', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);
    app(NavPlacement::class)->remember('zeppelin', false);
    app(NavPlacement::class)->remember('widgets', false);

    $props = settingsScreen(['section' => 'zeppelin'], ['manage widget settings', 'manage zeppelin settings']);

    // Nie ein Addon unerreichbar: ohne Eltern-Eintrag ist es ein Tab der
    // allgemeinen Seite, und die URL oeffnet ihn.
    expect(Arr::pluck($props['sections'], 'namespace'))->toBe(['zeppelin', 'widgets'])
        ->and($props['initialSection'])->toBe('zeppelin')
        ->and($props['pageTitle'])->toBeNull();
});

it('does not show a single-addon page for an addon the user may not manage', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);
    app(NavPlacement::class)->remember('zeppelin', true);
    app(NavPlacement::class)->remember('widgets', false);

    $props = settingsScreen(['section' => 'zeppelin'], ['manage widget settings']);

    expect(Arr::pluck($props['sections'], 'namespace'))->toBe(['widgets'])
        ->and($props['pageTitle'])->toBeNull();
});

it('marks the general entry active only on the general page, never beside a single-addon child', function () {
    config()->set('zeppelin', ['label' => 'packaged']);
    app(SettingsRegistry::class)->register(NavParentAddonSettings::class);

    $items = settingsNavItems(new FakeUser('admin', 'admin@example.com', null, [
        'manage widget settings', 'manage zeppelin settings',
    ]), function ($nav) {
        $nav->create('Zeppelin')->section('Tools')->url('/cp/zeppelin');
    });

    $suite = collect($items)->first(fn ($item) => $item->display() === 'Addon Suite');
    $parent = collect($items)->first(fn ($item) => $item->display() === 'Zeppelin');

    $at = function (array $query) {
        $request = Request::create('/cp/brand-settings', 'GET', $query);
        $request->setRouteResolver(fn () => app('router')->getRoutes()->getByName('statamic.cp.brand-context.settings.index'));
        app()->instance('request', $request);
    };

    // Allgemeine Seite: nur der Suite-Eintrag, das Kind nicht.
    $at([]);
    expect($suite->isActive())->toBeTrue()
        ->and(collect($parent->children())->first()->isActive())->toBeFalse();

    $at(['section' => 'widgets']);
    expect($suite->isActive())->toBeTrue();

    // Einzelseite: nur das Kind.
    $at(['section' => 'zeppelin']);
    expect($suite->isActive())->toBeFalse()
        ->and(collect($parent->children())->first()->isActive())->toBeTrue();
});
