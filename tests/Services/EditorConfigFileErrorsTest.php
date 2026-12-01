<?php

declare(strict_types=1);

use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use verbb\vizy\fields\VizyField;
use verbb\vizy\services\EditorConfigs;
use verbb\vizy\Vizy;
use yii\log\Logger;

/**
 * Writes the given `config/vizy/*.json` files, reloads the configs and hands the callback the
 * warnings logged while loading, keyed by file ID. Files are removed afterwards.
 */
function withEditorConfigFiles(array $files, Closure $callback): void
{
    $service = Vizy::$plugin->getEditorConfigs();
    $dir = Craft::$app->getPath()->getConfigPath() . DIRECTORY_SEPARATOR . EditorConfigs::FILE_CONFIG_DIR;
    FileHelper::createDirectory($dir);
    $logger = Craft::getLogger();
    $flushInterval = $logger->flushInterval;
    // Keep every message in memory so the slice below can't miss a flushed warning.
    $logger->flushInterval = 0;
    $paths = [];

    foreach ($files as $id => $config) {
        $paths[$id] = $dir . DIRECTORY_SEPARATOR . $id . '.json';
        file_put_contents($paths[$id], Json::encode($config));
    }

    $logged = count($logger->messages);

    try {
        $service->invalidate();
        $service->getAllConfigs();
        $warnings = [];

        foreach (array_slice($logger->messages, $logged) as $message) {
            foreach (array_keys($files) as $id) {
                if ($message[1] === Logger::LEVEL_WARNING && str_contains((string)$message[0], $id)) {
                    $warnings[$id][] = (string)$message[0];
                }
            }
        }

        $callback($service, $warnings);
    } finally {
        foreach ($paths as $path) {
            @unlink($path);
        }

        $logger->flushInterval = $flushInterval;
        $service->invalidate();
    }
}

it('drops only an invalid icon from a Vizy 4 config file and keeps its other settings', function() {
    $id = 'badicon' . strtolower(StringHelper::randomString(6));

    withEditorConfigFiles([
        $id => [
            'label' => 'Notes',
            'capabilities' => ['nodes' => [], 'marks' => ['bold', 'italic'], 'extensions' => ['characterCount']],
            'extensionOptions' => ['characterCount' => ['limit' => 500]],
            'toolbar' => ['bold', 'italic'],
            'gutterInsert' => false,
            'slashInsert' => false,
            'icons' => ['bold' => 'no-such-icon', 'italic' => 'star-solid'],
        ],
    ], function(EditorConfigs $service, array $warnings) use ($id) {
        $config = $service->getConfig($id);

        expect($config)->not->toBeNull()
            ->and($config['gutterInsert'])->toBeFalse()
            ->and($config['slashInsert'])->toBeFalse()
            ->and($config['capabilities']['marks'])->toBe(['bold', 'italic'])
            ->and($config['capabilities']['extensions'])->toBe(['characterCount'])
            ->and($config['extensionOptions']['characterCount']['limit'])->toBe(500)
            ->and($config['icons'])->toBe(['italic' => 'star-solid'])
            ->and($config['diagnostics'])->toBe([['code' => 'missingIcon', 'control' => 'bold', 'icon' => 'no-such-icon']])
            ->and($warnings[$id] ?? [])->toHaveCount(1)
            ->and($warnings[$id][0])->toContain('no-such-icon');
    });
});

it('loads a Vizy 4 config file without its icons when they can’t be read at all', function() {
    $id = 'badicons' . strtolower(StringHelper::randomString(6));

    withEditorConfigFiles([
        $id => [
            'capabilities' => ['nodes' => [], 'marks' => ['bold'], 'extensions' => ['characterCount']],
            'toolbar' => ['bold'],
            'gutterInsert' => false,
            'icons' => ['bold' => 5],
        ],
    ], function(EditorConfigs $service, array $warnings) use ($id) {
        $config = $service->getConfig($id);

        expect($config)->not->toBeNull()
            ->and($config['gutterInsert'])->toBeFalse()
            ->and($config['capabilities']['extensions'])->toBe(['characterCount'])
            ->and($config['icons'])->toBe([])
            ->and($warnings[$id] ?? [])->toHaveCount(1)
            ->and($warnings[$id][0])->toContain('without its icons');
    });
});

it('reports an unavailable extension in a Vizy 4 config file as missing, as Project Config does', function() {
    $id = 'badext' . strtolower(StringHelper::randomString(6));

    withEditorConfigFiles([
        $id => [
            'capabilities' => ['nodes' => [], 'marks' => ['bold'], 'extensions' => ['characterCount', 'noSuchExtension']],
            'toolbar' => ['bold'],
            'slashInsert' => false,
        ],
    ], function(EditorConfigs $service, array $warnings) use ($id) {
        $config = $service->getConfig($id);

        expect($config)->not->toBeNull()
            ->and($config['slashInsert'])->toBeFalse()
            ->and($config['capabilities']['extensions'])->toBe(['characterCount'])
            ->and($config['diagnostics'])->toBe([['code' => 'missingExtension', 'kind' => 'extension', 'name' => 'noSuchExtension']])
            ->and($warnings[$id] ?? [])->toHaveCount(1)
            ->and($warnings[$id][0])->toContain('noSuchExtension');
    });
});

it('logs a Vizy 4 config file that loads with only its content settings', function() {
    $id = 'badkey' . strtolower(StringHelper::randomString(6));

    // Other invalid values still go through the converter, which keeps the content settings.
    withEditorConfigFiles([
        $id => [
            'capabilities' => ['nodes' => [], 'marks' => ['bold', 'italic']],
            'toolbar' => ['bold', 'italic'],
            'slashinsert' => false,
        ],
    ], function(EditorConfigs $service, array $warnings) use ($id) {
        $config = $service->getConfig($id);

        expect($config)->not->toBeNull()
            ->and($config['capabilities']['marks'])->toBe(['bold', 'italic'])
            ->and($config['toolbar'])->toBe(['bold', 'italic'])
            ->and($warnings[$id] ?? [])->toHaveCount(1)
            ->and($warnings[$id][0])->toContain('only its content settings')
            ->and($warnings[$id][0])->toContain('slashinsert');
    });
});

it('still skips a Vizy 4 config file whose content settings are invalid, and loads Vizy 3 files', function() {
    $id = 'badmark' . strtolower(StringHelper::randomString(6));
    $legacyId = 'legacyfile' . strtolower(StringHelper::randomString(6));

    withEditorConfigFiles([
        $id => [
            'capabilities' => ['nodes' => [], 'marks' => ['bold', 'noSuchMark']],
            'toolbar' => ['bold'],
            'icons' => ['bold' => 'no-such-icon'],
        ],
        // Vizy 3 files still go through the converter.
        $legacyId => ['buttons' => ['bold', 'italic']],
    ], function(EditorConfigs $service, array $warnings) use ($id, $legacyId) {
        $field = new VizyField(['name' => 'Body', 'handle' => 'body', 'editorConfig' => $id]);
        $legacy = $service->getConfig($legacyId);

        expect($service->getConfig($id))->toBeNull()
            ->and($field->getEditorConfigDiagnostics())->toBe([['code' => 'missingEditorConfig', 'id' => $id]])
            ->and($warnings[$id] ?? [])->toHaveCount(1)
            ->and($warnings[$id][0])->toContain('could not be loaded')
            ->and($legacy)->not->toBeNull()
            ->and($legacy['toolbar'])->toContain('bold', 'italic')
            ->and($warnings[$legacyId] ?? [])->toBe([]);
    });
});

it('loads the documented file example as written', function() {
    $id = 'docsexample' . strtolower(StringHelper::randomString(6));
    $docs = (string)file_get_contents(dirname(__DIR__, 2) . '/docs/feature-tour/editor-configs.md');

    expect(preg_match('/Create `config\/vizy\/minimal\.json`:\s*```json\s*(\{.*?\})\s*```/s', $docs, $match))->toBe(1);

    $example = Json::decode($match[1]);

    withEditorConfigFiles([$id => $example], function(EditorConfigs $service, array $warnings) use ($id, $example) {
        $config = $service->getConfig($id);

        expect($config)->not->toBeNull()
            ->and($config['icons'])->toBe($example['icons'])
            ->and($config['diagnostics'])->toBe([])
            ->and($warnings[$id] ?? [])->toBe([]);
    });
});
