<?php

namespace App\Tests;

use App\Service\SettingsService;
use App\Service\ShortcutSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class ShortcutSettingsTest extends DatabaseTestCase
{
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
    }

    public function testQuickDeferDefaultCanBeReboundAndPreservesAnExistingD(): void
    {
        self::assertSame('D', ShortcutSettings::validate([])['review.quick_defer']);
        $legacy = ShortcutSettings::validate(['review.fixed' => 'D']);
        self::assertSame('D', $legacy['review.fixed']);
        self::assertSame('', $legacy['review.quick_defer']);

        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['ui.shortcuts' => json_encode(['review.quick_defer' => 'Shift+D'], JSON_THROW_ON_ERROR)]);
        self::assertSame('Shift+D', self::getContainer()->get(ShortcutSettings::class)->bindings()['review.quick_defer']);
        self::assertStringContainsString('Zurückstellen: Offline/Wartung', $this->request('/review')->getContent());
    }

    public function testDefaultsAndLegacySubmissionsPreserveBindingsAndPasteSetting(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $shortcuts = self::getContainer()->get(ShortcutSettings::class);
        self::assertTrue($settings->isPasteSubmitEnabled());
        self::assertSame(ShortcutSettings::DEFAULTS, $shortcuts->bindings());
        $bindings = ShortcutSettings::validate(['review.fixed' => 'A', 'nav.inventory' => 'Alt+Shift+B']);
        $settings->save(['ui.shortcuts' => json_encode($bindings), 'intake.paste_submit' => '0']);
        self::assertSame(302, $this->request('/settings', 'POST', ['default_payload' => 'MARKER', 'review_timeout_ms' => '45000', '_token' => $this->token()])->getStatusCode());
        self::assertSame($bindings, $shortcuts->bindings());
        self::assertFalse($settings->isPasteSubmitEnabled());
        $html = $this->request('/')->getContent();
        self::assertStringContainsString('data-intake-paste-submit="0"', $html);
        self::assertStringContainsString('"nav.inventory":"Alt+Shift+B"', $html);
        self::assertStringContainsString('"review.fixed":"A"', $html);
        $doc = new \DOMDocument();
        @$doc->loadHTML($this->request('/review')->getContent());
        $hints = (new \DOMXPath($doc))->query('//*[@data-shortcut-hint and not(ancestor::template)]');
        self::assertGreaterThan(0, $hints->length);
        foreach ($hints as $hint) self::assertTrue($hint->hasAttribute('hidden'), 'No-JS Review must not advertise inactive keyboard handlers.');
    }

    public function testPreferenceSaveUsesCsrfAndAtomicallyValidatesAllBindings(): void
    {
        $parameters = ['default_payload' => 'MARKER', 'review_timeout_ms' => '45000', 'paste_submit_present' => '1', 'paste_submit' => '1', 'shortcut_bindings' => ['review.fixed' => 'A', 'nav.inventory' => 'Alt+Shift+B']];
        self::assertSame(403, $this->request('/settings', 'POST', $parameters)->getStatusCode());
        $parameters['_token'] = $this->token();
        self::assertSame(302, $this->request('/settings', 'POST', $parameters)->getStatusCode());
        $settings = self::getContainer()->get(SettingsService::class);
        self::assertTrue($settings->isPasteSubmitEnabled());
        $before = $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM setting ORDER BY id');
        $parameters['default_payload'] = 'SHOULD-NOT-SAVE';
        $parameters['shortcut_bindings']['review.confirmed'] = 'A';
        $response = $this->request('/settings', 'POST', $parameters);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Jedes Tastenkürzel darf nur einmal vergeben werden.', $response->getContent());
        self::assertStringContainsString('value="SHOULD-NOT-SAVE"', $response->getContent());
        $doc = new \DOMDocument();
        @$doc->loadHTML($response->getContent());
        $xpath = new \DOMXPath($doc);
        self::assertSame(2, $xpath->query('//input[@aria-invalid="true"]')->length);
        foreach (['shortcut-review-fixed', 'shortcut-review-confirmed'] as $inputId) {
            self::assertSame('true', $xpath->evaluate('string(//input[@id="'.$inputId.'"]/@aria-invalid)'));
        }
        self::assertSame('Alt+Shift+B', $xpath->evaluate('string(//input[@id="shortcut-nav-inventory"]/@value)'));
        self::assertSame($before, $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM setting ORDER BY id'));
        $parameters['shortcut_bindings'] = ['nav.status' => 'Shift+B'];
        $response = $this->request('/settings', 'POST', $parameters);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Seitenwechsel benötigen eine Tastenkombination mit Ctrl, Alt oder Meta.', $response->getContent());
        self::assertSame($before, $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM setting ORDER BY id'));
        unset($parameters['paste_submit']);
        $parameters['shortcut_bindings'] = ShortcutSettings::DEFAULTS;
        self::assertSame(302, $this->request('/settings', 'POST', $parameters)->getStatusCode());
        self::assertFalse($settings->isPasteSubmitEnabled());
        self::assertSame(ShortcutSettings::DEFAULTS, self::getContainer()->get(ShortcutSettings::class)->bindings());
    }

    public function testOnlyBrowserFreeCtrlShiftLettersAreAccepted(): void
    {
        self::assertSame('Ctrl+Shift+F', ShortcutSettings::validate(['nav.inventory' => 'Ctrl+Shift+f'])['nav.inventory']);
        self::assertSame('Ctrl+Shift+L', ShortcutSettings::validate(['nav.settings' => 'Ctrl+Shift+L'])['nav.settings']);
        foreach (['Ctrl+Shift+B', 'Ctrl+Shift+U', 'Meta+Shift+F', 'Ctrl+Meta+Shift+F'] as $binding) {
            try {
                ShortcutSettings::validate(['nav.inventory' => $binding]);
                self::fail($binding.' must stay reserved.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testMacOsSystemShortcutsAreRejectedInAnyModifierOrder(): void
    {
        // ⌘⇧3/4/5/6 screenshots (⌃ variants copy to clipboard), ⌘Space/⌃Space Spotlight and input
        // source, ⌘Tab app switcher, ⌘Q/⌘W/⌘H/⌘M quit/close/hide/minimise, ⌃⌘Q lock screen.
        $system = ['Meta+Shift+3', 'Shift+Meta+4', 'Meta+Shift+5', 'Meta+Shift+6', 'Ctrl+Meta+Shift+3', 'Meta+Ctrl+Shift+4', 'Ctrl+Shift+Meta+5',
            'Meta+Space', 'Ctrl+Space', 'Meta+Alt+Space', 'Ctrl+Meta+Space', 'Meta+Tab', 'Meta+Shift+Tab', 'Meta+q', 'Meta+Shift+Q', 'Meta+W', 'Meta+Alt+W',
            'Meta+H', 'Meta+Alt+H', 'Meta+M', 'Meta+Alt+M', 'Ctrl+Meta+Q', 'Meta+Ctrl+q', 'Ctrl+Meta+F', 'Meta+Alt+D', 'Meta+Shift+/', 'Meta+.'];
        foreach ($system as $binding) {
            try {
                ShortcutSettings::validate(['nav.inventory' => $binding]);
                self::fail($binding.' is a macOS system shortcut.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Diese Tastenkombination ist unter macOS vom System belegt.', $error->getMessage(), $binding);
            }
        }
        self::assertSame('Shift+Meta+7', ShortcutSettings::validate(['nav.inventory' => 'Meta+Shift+7'])['nav.inventory']);
        self::assertSame('Ctrl+Shift+Meta+2', ShortcutSettings::validate(['nav.inventory' => 'Meta+Ctrl+Shift+2'])['nav.inventory']);
    }

    public function testSavedProfileKeepsValidBindingsWhenOneBecomesInvalid(): void
    {
        // A live profile saved before ⌘⇧3 was reserved: ← skips, Enter marks fixed.
        $live = array_replace(ShortcutSettings::DEFAULTS, ['review.fixed' => 'Enter', 'review.skip' => 'ArrowLeft', 'nav.intake' => 'Shift+Meta+3']);
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['ui.shortcuts' => json_encode($live, JSON_THROW_ON_ERROR)]);
        $shortcuts = self::getContainer()->get(ShortcutSettings::class);

        $expected = array_replace($live, ['nav.intake' => '']);
        self::assertSame($expected, $shortcuts->bindings());
        self::assertSame(['nav.intake' => ['value' => 'Shift+Meta+3', 'reason' => 'Diese Tastenkombination ist unter macOS vom System belegt.']], $shortcuts->invalidBindings());
        self::assertStringContainsString('"review.skip":"ArrowLeft"', $this->request('/review')->getContent());

        $doc = new \DOMDocument();
        @$doc->loadHTML($this->request('/settings')->getContent());
        $xpath = new \DOMXPath($doc);
        $hint = $xpath->query('//*[@data-shortcut-invalid="nav.intake"]');
        self::assertSame(1, $hint->length);
        self::assertStringContainsString('Shift+Meta+3', $hint->item(0)->textContent);
        self::assertStringContainsString('unter macOS vom System belegt', $hint->item(0)->textContent);
        $submitted = [];
        foreach ($xpath->query('//input[starts-with(@name, "shortcut_bindings[")]') as $input) {
            $submitted[substr($input->getAttribute('name'), 18, -1)] = $input->getAttribute('value');
        }
        self::assertSame($expected, $submitted);

        // Saving the form unchanged keeps every valid legacy binding.
        $parameters = ['default_payload' => 'MARKER', 'review_timeout_ms' => '45000', 'shortcut_bindings' => $submitted, '_token' => $this->token()];
        self::assertSame(302, $this->request('/settings', 'POST', $parameters)->getStatusCode());
        self::assertSame($expected, json_decode($settings->getString('ui.shortcuts', '{}'), true, 16, JSON_THROW_ON_ERROR));
        self::assertSame([], $shortcuts->invalidBindings());

        // A new entry of the reserved shortcut is still refused without touching the profile.
        $parameters['shortcut_bindings']['nav.intake'] = 'Meta+Shift+3';
        $response = $this->request('/settings', 'POST', $parameters);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Diese Tastenkombination ist unter macOS vom System belegt.', $response->getContent());
        self::assertSame($expected, $shortcuts->bindings());
    }

    public function testIntakeClipboardControlsUseTheExistingPastePreference(): void
    {
        $html = $this->request('/')->getContent();
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $checkbox = '//input[@type="checkbox" and @data-intake-paste-preference]';
        self::assertSame(1, $xpath->query($checkbox.'[@checked]')->length);
        self::assertSame(1, $xpath->query('//button[@type="button" and @data-intake-clipboard and @hidden]')->length);
        self::assertSame(1, $xpath->query('//input[@id="studio-url" and @required and contains(@aria-describedby, "studio-intake-url-status")]')->length);
        self::assertSame(1, $xpath->query('//*[@id="studio-intake-url-status" and @role="status" and @aria-live="polite"]')->length);
        self::assertStringContainsString('Bei Strg+V sofort absenden', $html);
        self::assertStringContainsString('Leer lassen und Hinzufügen klicken', $html);

        $token = $xpath->evaluate('string('.$checkbox.'/@data-csrf)');
        self::assertNotSame('', $token);
        $route = '/intake/paste-preference';
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['intake.default_payload' => 'EXISTING', 'intake.paste_submit' => '0']);
        self::assertSame(403, $this->request($route, 'POST', ['paste_submit' => '1'])->getStatusCode());
        self::assertSame(400, $this->request($route, 'POST', ['_token' => $token, 'paste_submit' => ['1']])->getStatusCode());
        self::assertFalse($settings->isPasteSubmitEnabled());
        self::assertSame(204, $this->request($route, 'POST', ['_token' => $token, 'paste_submit' => '1'])->getStatusCode());
        self::assertTrue($settings->isPasteSubmitEnabled());
        @$document->loadHTML($this->request('/')->getContent());
        self::assertSame(1, (new \DOMXPath($document))->query($checkbox.'[@checked]')->length);
        self::assertSame(204, $this->request($route, 'POST', ['_token' => $token, 'paste_submit' => '0'])->getStatusCode());
        self::assertFalse($settings->isPasteSubmitEnabled());
        self::assertSame('EXISTING', $settings->getDefaultPayload());
    }

    public static function invalidBindings(): iterable
    {
        yield 'duplicate' => [['review.fixed' => 'Enter']];
        yield 'previous case collision' => [['review.confirmed' => 'ArrowDown']];
        yield 'explicit display collision' => [['review.fixed' => 'M', 'review.menu' => 'M']];
        yield 'duplicate display keys' => [['review.menu' => 'I', 'review.details' => 'I']];
        yield 'manual SQL collision' => [['review.copy' => 'C', 'review.manual_sql' => 'C']];
        yield 'macOS Command+S' => [['review.manual_sql' => 'Meta+S']];
        yield 'duplicate inventory keys' => [['inventory.board' => 'C', 'inventory.copy' => 'C']];
        yield 'context collision' => [['review.fixed' => 'Alt+Shift+B', 'nav.inventory' => 'Alt+Shift+B']];
        yield 'inventory collision' => [['inventory.next' => 'X', 'inventory.select' => 'X']];
        yield 'inventory and navigation collision' => [['inventory.menu' => 'Alt+Shift+2', 'nav.review' => 'Alt+Shift+2']];
        yield 'browser paste' => [['review.fixed' => 'Ctrl+V']];
        yield 'reserved palette' => [['nav.status' => ShortcutSettings::PALETTE_SHORTCUT]];
        yield 'reserved Mac palette' => [['review.menu' => ShortcutSettings::PALETTE_SHORTCUT_MAC]];
        yield 'explicit product collision' => [['nav.status' => 'Alt+Shift+2', 'nav.review' => 'Alt+Shift+2']];
        yield 'browser tab' => [['nav.inventory' => 'Ctrl+Shift+T']];
        yield 'browser responsive design' => [['nav.inventory' => 'Ctrl+Shift+M']];
        yield 'macOS Command+Down' => [['review.back' => 'Meta+ArrowDown']];
        yield 'macOS App Exposé' => [['review.back' => 'Ctrl+ArrowDown']];
        yield 'altgr' => [['nav.inventory' => 'Ctrl+Alt+B']];
        yield 'plain nav' => [['nav.inventory' => 'B']];
        yield 'shift only nav' => [['nav.inventory' => 'Shift+B']];
        yield 'sequence' => [['nav.inventory' => 'G B']];
        yield 'duplicate modifier' => [['nav.inventory' => 'Alt+Alt+B']];
        yield 'unknown action' => [['arbitrary' => 'B']];
        yield 'no assessment reset shortcut' => [['review.reset' => 'Z']];
        yield 'nested value' => [['review.fixed' => ['A']]];
        yield 'explicit null' => [['review.fixed' => null]];
        yield 'not array' => ['invalid'];
    }

    #[DataProvider('invalidBindings')]
    public function testRejectsInvalidConflictingAndReservedBindings(mixed $bindings): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ShortcutSettings::validate($bindings);
    }

    public function testDisabledKeysAndCanonicalModifierOrderAndCorruptSettings(): void
    {
        $bindings = ShortcutSettings::validate(['review.fixed' => '', 'nav.inventory' => 'Shift+Alt+b']);
        self::assertSame('', $bindings['review.fixed']);
        self::assertSame('Alt+Shift+B', $bindings['nav.inventory']);
        foreach (['{"review.fixed":null}', '{broken', '42', '{"nav.inventory":"B"}'] as $corrupt) {
            self::getContainer()->get(SettingsService::class)->save(['ui.shortcuts' => $corrupt]);
            self::assertSame(ShortcutSettings::DEFAULTS, self::getContainer()->get(ShortcutSettings::class)->bindings());
        }
    }

    public function testBothPaletteBindingsArePublishedAndReserved(): void
    {
        $html = $this->request('/')->getContent();
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $config = json_decode($xpath->evaluate('string(//*[@id="studio-shortcuts-config"])'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(ShortcutSettings::DEFAULTS + ShortcutSettings::FIXED_BINDINGS, $config);
        self::assertSame(1, $xpath->query('//button[@data-palette-open and @hidden and @data-shortcut-action="palette.open"]')->length);
        foreach (ShortcutSettings::FIXED_BINDINGS as $binding) {
            try {
                ShortcutSettings::normalize($binding);
                self::fail($binding.' must be reserved for the palette.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('Diese Tastenkombination ist für die Befehlspalette reserviert.', $exception->getMessage());
            }
        }
    }

    public function testSavedBackShortcutIsKeptForReadOnlyNavigation(): void
    {
        self::assertSame('ArrowDown', ShortcutSettings::DEFAULTS['review.back']);
        self::getContainer()->get(SettingsService::class)->save(['ui.shortcuts' => '{"review.back":"B"}']);
        $html = $this->request('/settings')->getContent();
        self::assertStringContainsString('"review.back":"B"', $html);
        self::assertStringContainsString('Vorherigen Fall ansehen', $html);
    }

    public function testNewDisplayDefaultsPreserveOlderCustomBindings(): void
    {
        $legacy = ['review.fixed' => 'm', 'review.confirmed' => 'I', 'review.focus' => 'H'];
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['ui.shortcuts' => json_encode($legacy)]);
        $bindings = self::getContainer()->get(ShortcutSettings::class)->bindings();
        self::assertSame('M', $bindings['review.fixed']);
        self::assertSame('I', $bindings['review.confirmed']);
        self::assertSame('H', $bindings['review.focus']);
        foreach (['review.menu', 'review.details', 'review.controls'] as $action) {
            self::assertSame('', $bindings[$action], 'A new shortcut must not displace a saved binding.');
        }
        self::assertSame('Enter', $bindings['review.skip']);
        self::assertSame($bindings, ShortcutSettings::validate($legacy));
        self::assertSame($bindings, ShortcutSettings::validate($bindings));

        $uncontested = ShortcutSettings::validate(['review.fixed' => 'A']);
        self::assertSame('M', $uncontested['review.menu']);
        self::assertSame('I', $uncontested['review.details']);
        self::assertSame('H', $uncontested['review.controls']);
    }

    public function testCopyShortcutDefaultsToCWithoutDisplacingAnExistingBinding(): void
    {
        self::assertSame('C', ShortcutSettings::validate([])['review.copy']);
        $bindings = ShortcutSettings::validate(['review.fixed' => 'C']);
        self::assertSame('C', $bindings['review.fixed']);
        self::assertSame('', $bindings['review.copy']);
        self::assertSame('C', $bindings['inventory.copy']);
        self::assertSame('Alt+Shift+Y', ShortcutSettings::validate(['review.copy' => 'Alt+Shift+Y'])['review.copy']);
    }

    public function testManualSqlDefaultYieldsToPreviouslySavedReviewShortcut(): void
    {
        self::assertSame('S', ShortcutSettings::validate([])['review.manual_sql']);
        $bindings = ShortcutSettings::validate(['review.menu' => 'S']);
        self::assertSame('S', $bindings['review.menu']);
        self::assertSame('', $bindings['review.manual_sql']);
    }

    public function testSavedReviewAndInventoryBindingsCanShareKeys(): void
    {
        $custom = ['review.back' => 'B', 'inventory.next' => 'ArrowLeft', 'inventory.previous' => '1'];
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['ui.shortcuts' => json_encode($custom)]);
        $bindings = self::getContainer()->get(ShortcutSettings::class)->bindings();
        self::assertSame($custom, array_intersect_key($bindings, $custom));
        self::assertSame('ArrowLeft', $bindings['review.fixed']);
        self::assertSame('B', $bindings['inventory.board']);
        self::assertSame($bindings, ShortcutSettings::validate($bindings));
    }

    public function testProductDefaultsAndExistingShortcutSettingsRemainCompatible(): void
    {
        $groups = ['nav.intake' => 'Alt+Shift+1', 'nav.review' => 'Alt+Shift+2', 'nav.ai' => 'Alt+Shift+3', 'nav.status' => 'Alt+Shift+4'];
        self::assertSame($groups, array_intersect_key(ShortcutSettings::validate([]), $groups));
        self::assertSame(ShortcutSettings::DEFAULTS, ShortcutSettings::validate(ShortcutSettings::DEFAULTS));

        $legacy = ['nav.intake' => '', 'nav.inventory' => 'Alt+Shift+2', 'nav.export' => 'Alt+Shift+4'];
        $bindings = ShortcutSettings::validate($legacy);
        self::assertSame($legacy, array_intersect_key($bindings, $legacy));
        self::assertSame('', $bindings['nav.review']);
        self::assertSame('', $bindings['nav.status']);
        self::assertSame('Alt+Shift+3', $bindings['nav.ai']);
        self::assertSame($bindings, ShortcutSettings::validate($bindings));
    }

    public function testHeaderAndProductShortcutsKeepTheirTargetsWithSavedBindings(): void
    {
        self::getContainer()->get(SettingsService::class)->save(['ui.shortcuts' => json_encode([
            'nav.intake' => 'Alt+Shift+E',
            'nav.review' => 'Alt+Shift+R',
            'nav.ai' => '',
            'nav.statistics' => 'Alt+Shift+S',
        ], JSON_THROW_ON_ERROR)]);
        $document = new \DOMDocument();
        @$document->loadHTML($this->request('/')->getContent());
        $xpath = new \DOMXPath($document);
        foreach ([
            ['//header//a', 'nav.intake', '/', 'Alt+Shift+E'],
            ['//header//a', 'nav.status', '/status', 'Alt+Shift+4'],
            ['//template[@data-shortcut-links]/a', 'nav.review', '/review', ''],
            ['//nav[@class="studio-workspace-nav"]/a', 'nav.ai', '/ai/workflow', ''],
            ['//nav[@class="studio-workspace-nav"]/a', 'nav.statistics', '/statistics', 'Alt+Shift+S'],
        ] as [$links, $action, $href, $binding]) {
            $link = $links.'[@data-shortcut-action="'.$action.'"]';
            self::assertSame($href, $xpath->evaluate('string('.$link.'/@href)'));
            self::assertSame($binding, $xpath->evaluate('string('.$link.'/@aria-keyshortcuts)'));
        }
    }

    private function token(): string
    {
        $html = $this->request('/settings')->getContent();
        $doc = new \DOMDocument();
        @$doc->loadHTML($html);
        return (new \DOMXPath($doc))->evaluate('string(//form[@action="/settings"]//input[@name="_token"]/@value)');
    }

    private function request(string $path, string $method = 'GET', array $parameters = []): Response
    {
        $request = Request::create($path, $method, $parameters);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }
}
