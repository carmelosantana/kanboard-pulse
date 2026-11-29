<?php
require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Plugin\Loader;
use KanboardTests\units\Base;
use Symfony\Contracts\EventDispatcher\Event;

class HarborTokensTest extends Base
{
    private const KIT_TOKENS = [
        '--accent', '--accent-foreground', '--border', '--muted-foreground',
        '--popover', '--popover-foreground', '--ring', '--tooltip-shadow-color',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokensPath = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokensPath)) {
            $tokens = self::stripComments(file_get_contents($tokensPath));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('/^\s*'.preg_quote($token, '/').'\s*:/m', $tokens, $token);
            }
        }

        $css = $this->css();
        $this->assertDoesNotMatchRegularExpression('/\bvar\(\s*--[\w-]+\s*\)/i', $css);
        $kitTokens = implode('|', array_map(fn ($token) => preg_quote($token, '~'), self::KIT_TOKENS));
        $outsideKitVars = preg_replace(
            '~\bvar\(\s*(?:'.$kitTokens.')\s*,(?:[^()]++|(?&group))*\)(?(DEFINE)(?<group>\((?:[^()]++|(?&group))*\)))~',
            'var()',
            $css
        );
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(/i', $outsideKitVars);
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../Template', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $this->assertDoesNotMatchRegularExpression(
                    '~\bstyle\s*=\s*["\x27](?!--[\w-]+:\s*<\?=)~i',
                    file_get_contents($file->getPathname()),
                    $file->getPathname()
                );
            }
        }
    }

    /** @dataProvider routes */
    public function testAssetsLoadOnlyOnOwnRoutes(string $controller, string $action, string $plugin, bool $expected): void
    {
        (new Loader($this->container))->initializePlugin('Pulse');
        $this->route($controller, $action, $plugin);
        $this->dispatcher->dispatch(new Event(), 'app.bootstrap');

        foreach (['css', 'js'] as $type) {
            $asset = "plugins/Pulse/Assets/$type/pulse.$type";
            $html = $this->container['helper']->hook->asset($type, "template:layout:$type");
            $this->assertSame($expected ? 1 : 0, substr_count($html, $asset), $asset);
        }
    }

    public static function routes(): array
    {
        return [
            'personal heatmap' => ['PulseController', 'index', 'Pulse', true],
            'project heatmap' => ['PulseController', 'project', 'Pulse', true],
            'core dashboard' => ['DashboardController', 'show', '', false],
            'another Pulse controller' => ['OtherController', 'index', 'Pulse', false],
            'another plugin' => ['PulseController', 'index', 'Other', false],
        ];
    }

    public function testPrivatePaletteAliasesKitTokens(): void
    {
        preg_match_all('/(--pulse-empty)\s*:\s*([^;}]+)/', $this->css(), $aliases, PREG_SET_ORDER);
        $this->assertNotEmpty($aliases);
        foreach ($aliases as [, $name, $value]) {
            $this->assertMatchesRegularExpression('/^var\(--[\w-]+,/', $value, $name);
            $token = substr($value, 4, strpos($value, ',') - 4);
            $this->assertContains($token, self::KIT_TOKENS, $name);
        }
    }

    private function route(string $controller, string $action, string $plugin): void
    {
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/index.php', 'SCRIPT_NAME' => '/index.php'],
            compact('controller', 'action', 'plugin'),
            []
        );
        $this->container['router']->dispatch();
    }

    private function css(): string
    {
        return self::stripComments(file_get_contents(__DIR__.'/../Assets/css/pulse.css'));
    }

    private static function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
