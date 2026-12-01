<?php

declare(strict_types=1);

use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\ReadOnlyProjectConfigData;
use verbb\vizy\legacy\ManualEditorConfigMigrator;
use verbb\vizy\services\EditorConfigs;
use verbb\vizy\Vizy;

it('preserves legacy filenames and default file selections without changing their files', function(string $filename, string $selection) {
    $configs = Vizy::$plugin->getEditorConfigs();
    $dir = Craft::$app->getPath()->getConfigPath() . '/vizy';
    FileHelper::createDirectory($dir);
    $path = $dir . '/' . $filename;
    $contents = Json::encode(['buttons' => ['italic', 'h1', 'blockquote'], 'formatting' => ['h1', 'blockquote']]);
    file_put_contents($path, $contents);

    try {
        $configs->invalidate();
        $plan = (new ManualEditorConfigMigrator())->plan(['vizyConfig' => $selection], StringHelper::UUID());
        $id = $plan['editorConfig'];
        $config = $configs->getConfig($id);
        expect($plan['diagnostics'])->toBe([])
            ->and($id)->toMatch('/^[a-z][a-z0-9_-]*$/')
            ->and($config)->not->toBeNull()
            ->and($config['source'])->toBe(EditorConfigs::SOURCE_FILE)
            ->and($config['filename'])->toBe($filename)
            ->and($config['capabilities']['marks'])->toContain('italic', 'bold', 'underline', 'strike', 'textStyle')
            ->and($config['capabilities']['nodes'])->toContain('heading', 'blockquote')
            ->and($config['headings']['levels'])->toBe([1, 2, 3, 4, 5, 6])
            ->and($configs->fileContents($id))->toBe($contents)
            ->and(file_get_contents($path))->toBe($contents);
        expect(fn() => $configs->saveConfig($id, $configs->authorablePayload($config)))
            ->toThrow(RuntimeException::class, 'owned by a file');
    } finally {
        unlink($path);
        $configs->invalidate();
    }
})->with([
    'ordinary selection' => ['extended.json', 'extended.json'],
    'uppercase' => ['Extended.json', 'Extended.json'],
    'spaces' => ['Extended Editor.json', 'Extended Editor.json'],
    'dots' => ['extended.editor.json', 'extended.editor.json'],
    'numeric' => ['123.json', '123.json'],
    'implicit Default.json' => ['Default.json', ''],
    'explicit Default.json' => ['Default.json', 'Default.json'],
    'built-in ID collision' => ['standard.json', 'standard.json'],
]);

it('blocks ambiguous Project Config collisions without replacing either config', function() {
    $configs = Vizy::$plugin->getEditorConfigs();
    $dir = Craft::$app->getPath()->getConfigPath() . '/vizy';
    FileHelper::createDirectory($dir);
    $id = 'collision-' . strtolower(StringHelper::randomString(6));
    $configs->saveConfig($id, ['label' => 'Existing', 'capabilities' => ['marks' => ['bold']], 'toolbar' => ['bold']]);
    $files = [$id . '.json' => 'italic', ucfirst($id) . ' Editor.json' => 'underline'];

    try {
        foreach ($files as $filename => $mark) {
            file_put_contents($dir . '/' . $filename, Json::encode(['buttons' => [$mark]]));
        }
        $configs->invalidate();
        foreach ($files as $filename => $mark) {
            $plan = (new ManualEditorConfigMigrator())->plan(['vizyConfig' => $filename], StringHelper::UUID());
            if ($filename === $id . '.json') {
                expect($plan['diagnostics'][0]['code'])->toBe('fileEditorConfigUnavailable')
                    ->and($plan['mint'])->toBeNull();
                continue;
            }
            expect($configs->getConfig($plan['editorConfig'])['capabilities']['marks'])->toContain($mark, 'bold', 'textStyle')
                ->and($configs->getConfig($plan['editorConfig'])['filename'])->toBe($filename);
        }
        expect($configs->getFileConfigId('Extended.json'))->not->toBe($configs->getFileConfigId('extended.json'))
            ->and($configs->getConfig($id)['capabilities']['marks'])->toBe(['bold'])
            ->and($configs->fileOwnsId($id))->toBeTrue();
    } finally {
        foreach ($files as $filename => $mark) {
            unlink($dir . '/' . $filename);
        }
        $configs->invalidate();
        $configs->removeConfig($id);
    }
});

it('blocks malformed manual configs before planning writes', function(string $json, string $code) {
    $before = Craft::$app->getProjectConfig()->get(EditorConfigs::PROJECT_CONFIG_PATH);
    $plan = (new ManualEditorConfigMigrator())->plan([
        'configSelectionMode' => 'manual',
        'manualConfig' => $json,
    ], StringHelper::UUID());
    expect($plan['mint'])->toBeNull()
        ->and($plan['diagnostics'][0]['code'])->toBe($code)
        ->and(Craft::$app->getProjectConfig()->get(EditorConfigs::PROJECT_CONFIG_PATH))->toBe($before);
})->with([
    'empty' => ['', 'manualEditorConfigEmpty'],
    'invalid JSON' => ['{"buttons":', 'manualEditorConfigInvalidJson'],
    'list' => ['["bold"]', 'manualEditorConfigInvalidShape'],
    'scalar' => ['true', 'manualEditorConfigInvalidShape'],
]);

it('requires admin changes only when a manual config needs to be created', function() {
    $general = Craft::$app->getConfig()->getGeneral();
    $before = $general->allowAdminChanges;
    $migrator = new ManualEditorConfigMigrator();
    $settings = ['configSelectionMode' => 'manual', 'manualConfig' => Json::encode([
        'label' => 'Read-only migration ' . StringHelper::randomString(8),
        'buttons' => ['underline', 'h6'],
    ])];
    $id = null;
    try {
        $general->allowAdminChanges = false;
        $blocked = $migrator->plan($settings, StringHelper::UUID());
        expect($blocked['diagnostics'][0]['code'])->toBe('manualEditorConfigRequiresAdminChanges')
            ->and($blocked['mint'])->toBeNull();
        $general->allowAdminChanges = true;
        $planned = $migrator->plan($settings, StringHelper::UUID());
        $migrator->applyMints([['editorConfigMint' => $planned['mint']]]);
        $id = $planned['editorConfig'];
        $general->allowAdminChanges = false;
        $existing = $migrator->plan($settings, StringHelper::UUID());
        expect($existing['diagnostics'])->toBe([])
            ->and($existing['mint'])->toBeNull()
            ->and($existing['editorConfig'])->toBe($id);
    } finally {
        $general->allowAdminChanges = true;
        if ($id !== null) Vizy::$plugin->getEditorConfigs()->removeConfig($id);
        $general->allowAdminChanges = $before;
    }
});

it('reuses a manual config from the incoming YAML when a deploy has admin changes off', function() {
    $general = Craft::$app->getConfig()->getGeneral();
    $projectConfig = Craft::$app->getProjectConfig();
    $configs = Vizy::$plugin->getEditorConfigs();
    $before = [$general->allowAdminChanges, $projectConfig->readOnly];
    $external = new ReflectionProperty($projectConfig, '_externalConfig');
    $migrator = new ManualEditorConfigMigrator();
    $settings = ['configSelectionMode' => 'manual', 'manualConfig' => Json::encode([
        'label' => 'Deployed migration ' . StringHelper::randomString(8),
        'buttons' => ['underline', 'h5'],
    ])];
    $path = EditorConfigs::PROJECT_CONFIG_PATH;
    $id = null;
    try {
        // Mint where admin changes are allowed, as the dev upgrade does, then keep only the
        // committed YAML copy so the loaded config matches a production database.
        $minted = $migrator->plan($settings, StringHelper::UUID());
        $migrator->applyMints([['editorConfigMint' => $minted['mint']]]);
        $id = $minted['editorConfig'];
        $yamlValue = $projectConfig->get("{$path}.{$id}");
        $configs->removeConfig($id);
        $incoming = $projectConfig->get();
        $incoming['plugins']['vizy']['editorConfigs'][$id] = $yamlValue;
        $external->setValue($projectConfig, new ReadOnlyProjectConfigData($incoming, $projectConfig));
        expect($configs->getConfig($id))->toBeNull()
            ->and($projectConfig->get("{$path}.{$id}", true))->toBe($yamlValue);

        // Project Config stays read-only unless `craft up` lifts it for pending YAML.
        $general->allowAdminChanges = false;
        $projectConfig->readOnly = true;
        $readOnly = $migrator->plan($settings, StringHelper::UUID());
        expect($readOnly['diagnostics'][0]['code'])->toBe('manualEditorConfigRequiresAdminChanges')
            ->and($readOnly['mint'])->toBeNull();

        $projectConfig->readOnly = false;
        $deployed = $migrator->plan($settings, StringHelper::UUID());
        expect($deployed['diagnostics'])->toBe([])
            ->and($deployed['editorConfig'])->toBe($id)
            ->and($deployed['mint']['id'] ?? null)->toBe($id);

        // The write matches the YAML, so applying it afterwards has nothing to change.
        $migrator->applyMints([['editorConfigMint' => $deployed['mint']]]);
        expect($projectConfig->get("{$path}.{$id}"))->toBe($yamlValue)
            ->and($configs->getConfig($id))->not->toBeNull();

        // A config the YAML doesn't hold still has to be created where admin changes are allowed.
        $other = $migrator->plan(['configSelectionMode' => 'manual', 'manualConfig' => Json::encode([
            'label' => 'Undeployed migration ' . StringHelper::randomString(8),
            'buttons' => ['underline', 'h5'],
        ])], StringHelper::UUID());
        expect($other['diagnostics'][0]['code'])->toBe('manualEditorConfigRequiresAdminChanges')
            ->and($other['mint'])->toBeNull();
    } finally {
        $external->setValue($projectConfig, null);
        $projectConfig->readOnly = false;
        $general->allowAdminChanges = true;
        if ($id !== null && $configs->getConfig($id) !== null) $configs->removeConfig($id);
        [$general->allowAdminChanges, $projectConfig->readOnly] = $before;
    }
});

it('uses the editor config the incoming YAML assigns to a field when its conversion has changed since', function() {
    $general = Craft::$app->getConfig()->getGeneral();
    $projectConfig = Craft::$app->getProjectConfig();
    $configs = Vizy::$plugin->getEditorConfigs();
    $before = [$general->allowAdminChanges, $projectConfig->readOnly];
    $external = new ReflectionProperty($projectConfig, '_externalConfig');
    $migrator = new ManualEditorConfigMigrator();
    $decoded = ['label' => 'Earlier conversion ' . StringHelper::randomString(8), 'buttons' => ['formatting', 'bold']];
    $settings = ['configSelectionMode' => 'manual', 'manualConfig' => Json::encode($decoded)];
    $fieldUid = StringHelper::UUID();
    $id = 'imported-' . strtolower(StringHelper::randomString(12));
    $path = EditorConfigs::PROJECT_CONFIG_PATH;

    try {
        // Another environment ran the upgrade on an earlier Vizy, which converted this config
        // differently, and committed the config it minted with the field that uses it.
        $earlier = $migrator->toAuthorablePayload($decoded, $fieldUid);
        $earlier['toolbar'] = ['formatting', 'bold'];
        unset($earlier['dropdowns']);
        $configs->saveConfig($id, $earlier);
        $yamlValue = $projectConfig->get("{$path}.{$id}");
        $configs->removeConfig($id);
        $incoming = $projectConfig->get();
        $incoming['plugins']['vizy']['editorConfigs'][$id] = $yamlValue;
        $incoming['fields'][$fieldUid] = ['type' => verbb\vizy\fields\VizyField::class, 'settings' => ['editorConfig' => $id]];
        $external->setValue($projectConfig, new ReadOnlyProjectConfigData($incoming, $projectConfig));

        $general->allowAdminChanges = false;
        $plan = $migrator->plan($settings, $fieldUid);
        expect($plan['diagnostics'])->toBe([])
            ->and($plan['editorConfig'])->toBe($id)
            ->and($plan['mint']['id'] ?? null)->toBe($id);

        // The write matches the YAML, so applying it afterwards has nothing to change.
        $migrator->applyMints([['editorConfigMint' => $plan['mint']]]);
        expect($projectConfig->get("{$path}.{$id}"))->toBe($yamlValue);

        // Another field the YAML doesn't assign still needs admin changes.
        $other = $migrator->plan($settings, StringHelper::UUID());
        expect($other['diagnostics'][0]['code'])->toBe('manualEditorConfigRequiresAdminChanges');
    } finally {
        $external->setValue($projectConfig, null);
        $projectConfig->readOnly = false;
        $general->allowAdminChanges = true;
        if ($configs->getConfig($id) !== null) $configs->removeConfig($id);
        [$general->allowAdminChanges, $projectConfig->readOnly] = $before;
    }
});
