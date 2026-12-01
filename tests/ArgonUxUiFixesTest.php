<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{AiConnectionStore, CaseEmailQueue, ReportRoundCatalog, UiTranslator};
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class ArgonUxUiFixesTest extends DatabaseTestCase
{
    protected function usesGermanCopy(): bool
    {
        return false;
    }

    public function testAboutAndIntakeColorsUseThemeTokensWithReadableContrast(): void
    {
        foreach (['studio-settings', 'studio-utilities', 'studio'] as $file) {
            $css = $this->source("public/css/$file.css");
            $selectors = 'about-[\w-]+|settings-docs|key-hint|help-icon|details-fields\s+label|entry-url';
            preg_match_all('/^[^{}\r\n]*\.studio-(?:'.$selectors.')\b[^{}\r\n]*\{([^{}]*)\}/m', $css, $rules);
            self::assertNotEmpty($rules[0], $file);
            foreach ($rules[1] as $declarations) {
                self::assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b/i', $declarations);
            }
        }

        $settings = $this->source('public/css/studio-settings.css');
        $about = $this->source('public/css/studio-about.css');
        $studio = $this->source('public/css/studio.css');
        $tokens = $this->source('public/css/tokens.css');
        self::assertSame(1, preg_match('/^\.studio-about-identity,\s*[^{}]+\{([^{}]*)\}/m', $about, $card));
        // The standalone About page has no utility dialog to supply --settings-panel.
        self::assertSame(1, preg_match('/\bbackground:\s*var\(--settings-panel,\s*var\((--[\w-]+)\)\);/', $card[1], $surface));
        $aboutSurface = $surface[1];
        $textStyles = [
            [$settings, '.studio-about-lead', '--c-text', $aboutSurface],
            [$settings, '.studio-about-history-entries p', '--c-muted', $aboutSurface],
            [$settings, '.studio-about-support a', '--c-accent', '--c-raised'],
            [$settings, '.studio-about-support a:hover', '--c-accent', '--c-hover'],
            [$studio, '.studio-key-hint kbd', '--c-text', '--c-panel'],
            [$studio, '.studio-help-icon:hover', '--c-accent', '--c-hover'],
            [$studio, '.studio-details-fields label', '--c-text', '--c-panel'],
            [$studio, '.studio-entry-url', '--c-muted', '--c-panel'],
        ];
        foreach ($textStyles as [$css, $selector, $color, $surface]) {
            self::assertStringContainsString("color: var($color);", $this->rule($css, $selector));
            $text = $this->themeColors($tokens, $color);
            $background = $this->themeColors($tokens, $surface);
            foreach ($text as $theme => $hex) {
                $luminances = [$this->luminance($hex), $this->luminance($background[$theme])];
                $ratio = (max($luminances) + 0.05) / (min($luminances) + 0.05);
                self::assertGreaterThanOrEqual(4.5, $ratio, "$selector ($theme)");
            }
        }
    }

    public function testAiComponentsUseStudioDesignTokens(): void
    {
        $css = $this->source('public/css/ai-settings.css');
        foreach ([
            '.ai-card' => ['--r-card', '--c-panel', '--c-line'],
            '.ai-button' => ['--h-control', '--r-control'],
            '.ai-pill' => ['--h-badge', '--r-badge', '--c-line'],
            '.ai-heading h1' => ['--fs-title'],
        ] as $selector => $tokens) {
            $rule = $this->rule($css, $selector);
            foreach ($tokens as $token) {
                self::assertStringContainsString("var($token)", $rule, $selector);
            }
        }
    }

    public function testWorkflowKeyboardGuardAllowsMainAndResultsFocus(): void
    {
        $js = $this->source('public/js/disclosure-workflow.js');
        self::assertMatchesRegularExpression('/const workflow = [^;]+;\s+if \(!workflow\) return;/', $js);
        self::assertStringContainsString('target !== workflow && target !== results', $js);
        self::assertStringContainsString("key === 'enter' && !event.repeat", $js);
    }

    public function testExistingAiRoutesSelectTheMatchingAreaAndTab(): void
    {
        $t = (new UiTranslator('en'))->trans(...);
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $activeWorkspace = 'ai';
        foreach ([
            'workflow' => ['report', '/ai/workflow'],
            'contacts' => ['report', '/ai/contact-queue'],
            'rounds' => ['report', '/ai?filter=open#ai-rounds-heading'],
            'models' => ['ai', '/ai/models'],
            'costs' => ['ai', '/ai/costs'],
            'workflow-rules' => ['ai', '/settings/ai/workflow-rules'],
            'usage' => ['ai', '/ai/usage'],
            'profiles' => ['ai', '/settings/ai'],
            'overview' => ['ai', '/ai'],
            'gmail-follow-up' => ['drafts', '/ai/gmail-follow-up'],
        ] as $workspaceSection => [$area, $path]) {
            require __DIR__.'/../templates/studio/workspace-navigation.php';
            self::assertSame($area, $workspaceGroup, $path);
            self::assertSame($path, $workspaceTabs[$workspaceSection][0]);
        }
    }

    public function testCatalogIndicatesLoadingAndReportsFailure(): void
    {
        $js = $this->source('public/js/ai-model-routes.js');
        self::assertStringContainsString('new URLSearchParams(window.location.search)', $js);
        self::assertStringContainsString("params.delete('page')", $js);
        self::assertStringContainsString("setAttribute('aria-busy', String(loading))", $js);
        self::assertStringContainsString('catalogLoading.hidden = !loading', $js);
        self::assertStringContainsString('setLoading(true)', $js);
        self::assertStringContainsString('setLoading(false)', $js);
        self::assertStringContainsString('if (!response.ok)', $js);
        self::assertStringContainsString('if (!request.signal.aborted) catalogError.hidden = false', $js);

        $catalog = $this->source('templates/studio/ai-model-catalog.php');
        self::assertMatchesRegularExpression('/<div role="status">\s*<p\b[^>]*data-catalog-loading=/', $catalog);
        self::assertMatchesRegularExpression('/<div\b(?=[^>]*id="catalog-results")(?=[^>]*aria-busy="false")[^>]*>/', $catalog);
        self::assertMatchesRegularExpression('/<p\b(?=[^>]*data-catalog-error)(?=[^>]*role="alert")(?=[^>]*data-tone="error")[^>]*>/', $catalog);
    }

    public function testCatalogPaginationKeepsTheOpenRoleEditorAndFilters(): void
    {
        $accounts = self::getContainer()->get(AiConnectionStore::class);
        $models = array_map(static fn (int $n): string => sprintf('fixture-glm-%02d', $n), range(1, 41));
        $accounts->connect('zaicoding', 'argon-catalog-fixture-key', models: $models, confirmSubscription:true);
        $session = new Session(new MockArraySessionStorage());
        $load = static function (string $path) use ($session): \DOMXPath {
            $request = Request::create($path);
            $request->setSession($session);
            $response = self::$kernel->handle($request);
            self::$kernel->terminate($request, $response);
            self::assertSame(200, $response->getStatusCode(), $path);
            $document = new \DOMDocument();
            @$document->loadHTML($response->getContent());

            return new \DOMXPath($document);
        };

        $filters = ['q' => 'fixture-glm', 'subscription' => '1', 'role' => 'reviewer', 'provider' => 'zaicoding', 'profile' => 'fixture-profile'];
        $page = $load('/ai/models?'.http_build_query($filters + ['page' => 2]));
        $links = $page->query('//*[@id="catalog-zaicoding"]//nav//a/@href');
        self::assertSame(2, $links->length);
        foreach ([1, 3] as $index => $targetPage) {
            $href = $links->item($index)->nodeValue;
            parse_str(parse_url($href, PHP_URL_QUERY), $params);
            self::assertEquals($filters + ['page' => (string) $targetPage], $params);
            self::assertSame('catalog-zaicoding', parse_url($href, PHP_URL_FRAGMENT));

            $target = $load($href);
            self::assertSame(1, $target->query('//td[@class="model-route-editor"]//form[contains(@action, "role=reviewer") and input[@name="action" and @value="select"]]')->length);
            self::assertSame($models[($targetPage - 1) * 20], $target->evaluate('string((//*[@data-catalog-model])[1]/@data-catalog-model)'));
        }
    }

    public function testPromptSuggestionUsesTheSmallStudioButton(): void
    {
        $prompt = $this->source('templates/studio/ai-model-prompt.php');
        self::assertMatchesRegularExpression('/<button\b(?=[^>]*type="button")(?=[^>]*class="lbb-btn lbb-btn--small")[^>]*data-style-example=/', $prompt);
    }

    public function testErrorNoticesUseTheErrorTone(): void
    {
        foreach (['contact-worklist' => 'ai-notice', 'prepare-email' => 'email-notice'] as $template => $class) {
            $source = $this->source("templates/studio/$template.php");
            preg_match_all('/<(?:p|div)\b(?=[^>]*class="'.$class.'")(?=[^>]*role="alert")[^>]*>/', $source, $alerts);
            self::assertCount(2, $alerts[0]);
            foreach ($alerts[0] as $alert) {
                self::assertStringContainsString('data-tone="error"', $alert);
            }
        }
        foreach (['ai-settings', 'email-preparation'] as $file) {
            $selector = ':is(.ai-notice, .email-notice):is([data-tone="error"], [role="alert"])';
            $rule = $this->rule($this->source("public/css/$file.css"), $selector);
            self::assertStringContainsString('border-color: var(--c-err);', $rule);
            self::assertMatchesRegularExpression('/(?<![\w-])color: var\(--c-err\);/', $rule);
        }
        $settings = $this->source('templates/studio/ai-settings.php');
        self::assertMatchesRegularExpression('/<p\b(?=[^>]*id="ai-blocks-error")(?=[^>]*data-tone="error")(?![^>]*\brole=)[^>]*>/', $settings);
    }

    public function testQueueUsesTheRequestLocaleForSubscriptionLabels(): void
    {
        $path = APP_TEST_ROOT.'/argon-catalog.json';
        file_put_contents($path, json_encode([
            'parallel' => 1, 'budgetMicroUsd' => 0,
            'connections' => [
                'fixture' => [
                    'protocol' => 'chat-completions', 'enabled' => true, 'endpoint' => 'https://example.org/api/chat',
                    'billing' => 'subscription', 'host' => 'example.org', 'region' => 'EU', 'parallel' => 1,
                ],
            ],
            'profiles' => [
                'fixture' => [
                    'connection' => 'fixture', 'model' => 'fixture-editor', 'origin' => 'Test',
                    'roles' => ['writer', 'reviewer'], 'context' => 8192, 'output' => 512,
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $container = self::getContainer();
        $container->set(ReportRoundCatalog::class, new ReportRoundCatalog($path));
        $queue = $container->get(CaseEmailQueue::class);
        $requests = $container->get(RequestStack::class);
        foreach (['de' => 'Abo', 'en' => 'Plan'] as $locale => $suffix) {
            $request = Request::create('/');
            $request->cookies->set(UiTranslator::COOKIE_NAME, $locale);
            $requests->push($request);
            try {
                $choices = $queue->writerChoices();
                $label = 'fixture-editor · example.org · '.$suffix;
                self::assertSame([$label], array_column($choices['options'], 'label'));
                self::assertSame([$label], array_column($choices['reviewers'], 'label'));
            } finally {
                $requests->pop();
            }
        }
    }

    private function source(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__).'/'.$path);
        self::assertIsString($contents);
        return $contents;
    }

    private function rule(string $css, string $selector): string
    {
        self::assertSame(1, preg_match('/^\h*'.preg_quote($selector, '/').'\s*\{([^{}]*)\}/m', $css, $match), $selector);
        return $match[1];
    }

    /** @return array{light: string, dark: string} */
    private function themeColors(string $css, string $token): array
    {
        self::assertSame(1, preg_match('/'.preg_quote($token, '/').': light-dark\(#([\da-f]{6}), #([\da-f]{6})\)/', $css, $match), $token);
        return ['light' => $match[1], 'dark' => $match[2]];
    }

    private function luminance(string $hex): float
    {
        $linear = array_map(static function (string $channel): float {
            $srgb = hexdec($channel) / 255;
            return $srgb <= 0.04045 ? $srgb / 12.92 : (($srgb + 0.055) / 1.055) ** 2.4;
        }, str_split($hex, 2));

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }
}
