<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\Pulse\Plugin;

// The wave contract's rules for mcp-tools.json. McpServer drops the whole manifest on a structural mistake.
class McpManifestTest extends Base
{
    private function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    public function testVersionAndHandlersMatchThePlugin(): void
    {
        $manifest = $this->manifest();
        $plugin = new Plugin($this->container);
        $this->assertSame('Pulse', $manifest['plugin']);
        $this->assertSame($plugin->getPluginVersion(), $manifest['version']);

        $declared = [];
        foreach ($manifest['tools'] as $tool) {
            array_push($declared, ...array_column($tool['actions'], 'handler'));
        }
        $handlers = $plugin->getMcpHandlers();
        $this->assertSame($declared, array_keys($handlers));
        $this->assertContainsOnlyInstancesOf(\Closure::class, $handlers);
    }

    public function testDescriptionsFitTheContract(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $this->assertMatchesRegularExpression('/^pulse_[a-z_]+$/D', $tool['name']);
            $this->assertLessThanOrEqual(32, strlen($tool['name']));
            $this->assertNotSame('', $tool['title']);
            $this->assertStringNotContainsString('_', $tool['title']);
            $this->assertLessThanOrEqual(64, mb_strlen($tool['title']));

            $text = $tool['description'];
            $this->assertStringContainsString('Pulse', $text);
            $this->assertStringNotContainsString('—', $text);
            $this->assertGreaterThanOrEqual(200, strlen($text));
            $this->assertLessThanOrEqual(600, strlen($text));
            $sentences = preg_split('/(?<=\.)\s+/', $text);
            $this->assertGreaterThanOrEqual(2, count($sentences));
            $this->assertLessThanOrEqual(5, count($sentences));
            $this->assertLessThan(250, strlen($sentences[0]));

            $used = [];
            foreach ($tool['actions'] as $action) {
                $this->assertStringContainsStringIgnoringCase($action['name'], $text);
                array_push($used, ...$action['params']['required'], ...$action['params']['optional']);
            }
            $this->assertEqualsCanonicalizing(array_values(array_unique($used)), array_keys($tool['argumentSchemas']));
            foreach ($tool['argumentSchemas'] as $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''));
            }
            // McpServer adds "Used by …" to each argument; leave it plenty of room below 5,000 bytes.
            $this->assertLessThan(3500, strlen(json_encode($tool['argumentSchemas'])));
        }
    }

    public function testReadToolIsOpenToReadOnlyTokens(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $this->assertTrue($tool['readTokens']);
            $this->assertSame(['readOnlyHint' => true], $tool['annotations']);
        }
    }
}
