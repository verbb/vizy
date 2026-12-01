<?php

namespace craft\ckeditor {
    use Craft;
    use craft\base\ElementInterface;
    use craft\elements\Asset;
    use craft\fields\PlainText;
    use craft\helpers\HtmlPurifier;
    use craft\helpers\StringHelper;
    use HTMLPurifier_Config;

    if (!class_exists(Field::class)) {
        // CKEditor isn't installed in the test app. Like craftcms/html-field 3.6, this stand-in
        // stores HTML through HTML Purifier with html-field's default config, then turns site
        // and volume URLs into reference tags.
        class Field extends PlainText
        {
            public bool $purifyHtml = true;

            public function normalizeValue(mixed $value, ?ElementInterface $element = null): mixed
            {
                return is_string($value) && $value !== '' ? $value : null;
            }

            public function serializeValue(mixed $value, ?ElementInterface $element): mixed
            {
                if (!is_string($value) || $value === '') {
                    return null;
                }

                if ($this->purifyHtml) {
                    $config = HTMLPurifier_Config::createDefault();
                    $config->autoFinalize = false;

                    foreach ([
                        'Attr.AllowedFrameTargets' => ['_blank'],
                        'Attr.EnableID' => true,
                        'HTML.SafeIframe' => true,
                        'URI.SafeIframeRegexp' => '%^(https?:)?//(www\.youtube(-nocookie)?\.com/embed/|player\.vimeo\.com/video/)%',
                    ] as $option => $setting) {
                        $config->set($option, $setting);
                    }

                    $value = HtmlPurifier::process($value, $config);
                }

                return $this->_swapElementUrls($value);
            }

            /**
             * html-field 3.6's `serializeValue()` swap, which runs whether or not Purify HTML is on.
             * An `href` or `src` starting with a site or volume base URL, without a query string,
             * becomes `{entry:12@1:url||URL}` or `{asset:5:url||URL}` when it matches an element.
             */
            private function _swapElementUrls(string $value): string
            {
                $baseUrls = [];
                $siteIds = [];
                $volumeIds = [];

                foreach (Craft::$app->getSites()->getAllSites(false) as $site) {
                    if ($site->hasUrls && ($baseUrl = $site->getBaseUrl())) {
                        $baseUrls[] = StringHelper::ensureRight($baseUrl, '/');
                        $siteIds[] = $site->id;
                        $volumeIds[] = null;
                    }
                }

                foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
                    $fs = $volume->getFs();

                    if ($fs->hasUrls && ($baseUrl = $fs->getRootUrl())) {
                        $baseUrls[] = StringHelper::ensureRight($baseUrl, '/');
                        $siteIds[] = null;
                        $volumeIds[] = $volume->id;
                    }
                }

                $lengths = array_map('strlen', $baseUrls);
                array_multisort($lengths, SORT_DESC, SORT_NUMERIC, $baseUrls, $siteIds, $volumeIds);

                return preg_replace_callback('/(href=|src=)([\'"])((?:\/|http).*?)\2/', function(array $matches) use ($baseUrls, $siteIds, $volumeIds): string {
                    $url = $matches[3];

                    foreach ($baseUrls as $key => $baseUrl) {
                        if (!StringHelper::startsWith($url, $baseUrl)) {
                            continue;
                        }

                        if (!empty(parse_url($url, PHP_URL_QUERY))) {
                            break;
                        }

                        $uri = StringHelper::removeLeft(preg_replace('/\?.*/', '', $url), $baseUrl);

                        if ($siteIds[$key] !== null) {
                            if ($element = Craft::$app->getElements()->getElementByUri($uri, $siteIds[$key], true)) {
                                $url = sprintf('{%s:%s@%s:url||%s}', $element::refHandle(), $element->id, $siteIds[$key], $url);
                                break;
                            }
                        } else {
                            $folderPath = dirname($uri);
                            $assetId = Asset::find()
                                ->volumeId($volumeIds[$key])
                                ->filename(basename($uri))
                                ->folderPath($folderPath !== '.' ? $folderPath : '')
                                ->select(['elements.id'])
                                ->scalar();

                            if ($assetId) {
                                $url = sprintf('{asset:%s:url||%s}', $assetId, $url);
                                break;
                            }
                        }
                    }

                    return $matches[1] . $matches[2] . $url . $matches[2];
                }, $value);
            }
        }
    }
}

namespace craft\redactor {
    use craft\fields\PlainText;

    if (!class_exists(Field::class)) {
        class Field extends PlainText
        {
        }
    }
}

namespace {
    use craft\db\Query;
    use craft\fieldlayoutelements\CustomField;
    use craft\fields\PlainText;
    use craft\helpers\FileHelper;
    use craft\helpers\Json;
    use craft\helpers\StringHelper;
    use craft\models\FieldLayout;
    use craft\models\FieldLayoutTab;
    use Tests\Support\Fixtures\VizyFixtureFactory;
    use verbb\vizy\Vizy;
    use verbb\vizy\db\Table as VizyTable;
    use verbb\vizy\fields\VizyField;
    use verbb\vizy\models\BlockType;

    function richTextConversionFixture(string $html, string $fieldClass = craft\ckeditor\Field::class): array
    {
        $suffix = StringHelper::randomString(8);
        $field = new $fieldClass(['name' => 'Legacy body', 'handle' => 'legacyBody' . $suffix]);
        expect(Craft::$app->fields->saveField($field))->toBeTrue();
        $owner = VizyFixtureFactory::entry('Rich-text conversion');
        $layout = $owner->getFieldLayout();
        $tab = $layout->getTabs()[0];
        $placement = new CustomField($field, ['uid' => StringHelper::UUID()]);
        $tab->setElements([...$tab->getElements(), $placement]);
        expect(Craft::$app->fields->saveLayout($layout))->toBeTrue();
        $where = ['elementId' => $owner->id, 'siteId' => $owner->siteId];
        $content = (new Query())->select('content')->from('{{%elements_sites}}')->where($where)->scalar();
        $content = is_string($content) ? Json::decode($content) : (array)$content;
        $content[$placement->uid] = $html;
        Craft::$app->db->createCommand()->update('{{%elements_sites}}', [
            'content' => new yii\db\JsonExpression($content),
        ], $where)->execute();

        return compact('field', 'owner', 'layout', 'placement');
    }

    function outboundVizyConversionFixture(
        string|array $html,
        bool $withBlock = false,
        bool $withDestination = true,
        string $destinationClass = PlainText::class,
    ): array {
        $suffix = StringHelper::randomString(8);
        $field = new VizyField([
            'name' => 'Vizy body',
            'handle' => 'vizyBody' . $suffix,
            'editorMode' => VizyField::MODE_RICH_TEXT,
        ]);
        expect(Craft::$app->fields->saveField($field))->toBeTrue();
        $owner = VizyFixtureFactory::entry('Outbound Vizy conversion');
        $layout = $owner->getFieldLayout();
        $tab = $layout->getTabs()[0];
        $placement = new CustomField($field, ['uid' => StringHelper::UUID()]);
        $destinationField = null;
        $destinationPlacement = null;
        $elements = [...$tab->getElements(), $placement];

        if ($withDestination) {
            $destinationField = new $destinationClass([
                'name' => 'Converted body',
                'handle' => 'convertedBody' . $suffix,
                'multiline' => true,
            ]);
            expect(Craft::$app->getFields()->saveField($destinationField))->toBeTrue();
            $destinationPlacement = new CustomField($destinationField, ['uid' => StringHelper::UUID()]);
            $elements[] = $destinationPlacement;
        }

        $tab->setElements($elements);
        expect(Craft::$app->fields->saveLayout($layout))->toBeTrue();
        // A document array stores nodes that the field's default Editor Config can't import.
        $document = is_array($html) ? $html : Vizy::$plugin->getHtmlImporter()->convert($html, $field)->document()->toArray();

        if ($withBlock) {
            // This row outlives the test, and whole-site content scans reject a
            // document whose Block Type does not exist, so it needs a real one.
            $blockType = new BlockType(['name' => 'Discarded block', 'handle' => 'discardedBlock' . $suffix]);
            expect(Vizy::$plugin->getBlockTypes()->saveBlockType($blockType))->toBeTrue();
            $document['content'][] = [
                'type' => 'vizyBlock',
                'attrs' => [
                    'blockUid' => StringHelper::UUID(),
                    'blockTypeUid' => $blockType->uid,
                    'enabled' => true,
                    'fieldSlots' => ['discarded' => 'Block data'],
                ],
            ];
        }

        $where = ['elementId' => $owner->id, 'siteId' => $owner->siteId];
        $content = (new Query())->select('content')->from('{{%elements_sites}}')->where($where)->scalar();
        $content = is_string($content) ? Json::decode($content) : (array)$content;
        $content[$placement->uid] = Json::encode($document);
        Craft::$app->db->createCommand()->update('{{%elements_sites}}', [
            'content' => new yii\db\JsonExpression($content),
        ], $where)->execute();

        return compact('field', 'owner', 'layout', 'placement', 'document', 'destinationField', 'destinationPlacement');
    }

    function outboundHtmlDocument(array $content): array
    {
        return [
            'type' => 'doc',
            'attrs' => ['schemaVersion' => verbb\vizy\document\VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => $content,
        ];
    }

    /**
     * Runs the per-value review an analysis does for an HTML destination, and returns the
     * diagnostic codes. CKEditor isn't installed here, so the analysis can't pick it itself.
     */
    function outboundHtmlDiagnostics(array $document, bool $purifyHtml = true): array
    {
        return outboundHtmlReview($document, $purifyHtml)['codes'];
    }

    /**
     * Returns the diagnostic codes and the value the CKEditor stand-in would store.
     */
    function outboundHtmlReview(array $document, bool $purifyHtml = true): array
    {
        $fixture = outboundVizyConversionFixture($document, false, false);
        $service = Vizy::$plugin->getRichTextConversions();
        $call = static fn(string $method, mixed ...$args): mixed => (new ReflectionMethod($service, $method))->invoke($service, ...$args);
        $vizyDocument = Vizy::$plugin->getDocuments()->normalizeValue(Json::encode($document), $fixture['owner'], $fixture['field']);
        $destination = new craft\ckeditor\Field(['purifyHtml' => $purifyHtml]);
        $portableHtml = Vizy::$plugin->getRenderer()->renderPortableDocument($vizyDocument);
        $destinationValue = $call('_outboundValue', $vizyDocument, $fixture['owner'], $destination, 'ckeditor');
        $assessment = $call(
            '_outboundAssessment',
            $vizyDocument->toArray(),
            'ckeditor',
            $portableHtml,
            $destinationValue,
            verbb\vizy\base\RenderContext::fromDocument($vizyDocument),
        );

        return [
            'codes' => array_column($assessment['diagnostics'], 'code'),
            'notices' => array_column($assessment['notices'] ?? [], 'code'),
            'value' => $destinationValue,
        ];
    }

    /**
     * Saves a real PNG asset in a new public volume, so Craft can build its URL and transforms.
     */
    function outboundTestAsset(): craft\elements\Asset
    {
        Tests\Support\Fixtures\AssetSpikeFixture::ensureAdminUser();
        $suffix = StringHelper::randomString(8);
        $root = sys_get_temp_dir() . '/vizy-outbound-images/' . $suffix;
        FileHelper::createDirectory($root);
        $fs = new craft\fs\Local([
            'name' => 'Outbound photos ' . $suffix, 'handle' => 'outboundPhotos' . $suffix,
            'path' => $root, 'hasUrls' => true, 'url' => 'https://example.test/outbound-' . $suffix . '/',
        ]);
        expect(Craft::$app->getFs()->saveFilesystem($fs))->toBeTrue();
        $volume = new craft\models\Volume([
            'name' => 'Outbound photos ' . $suffix, 'handle' => 'outboundPhotos' . $suffix,
            'fsHandle' => $fs->handle,
        ]);
        expect(Craft::$app->getVolumes()->saveVolume($volume))->toBeTrue();
        $temp = Craft::$app->getPath()->getTempPath() . '/' . $suffix . '.png';
        file_put_contents($temp, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $asset = new craft\elements\Asset([
            'tempFilePath' => $temp, 'filename' => $suffix . '.png',
            'newFolderId' => Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id)->id,
            'scenario' => craft\elements\Asset::SCENARIO_CREATE,
        ]);
        expect(Craft::$app->getElements()->saveElement($asset))->toBeTrue();

        return $asset;
    }

    /**
     * Runs a callback with clean site URLs, as most production sites have.
     */
    function withCleanSiteUrls(callable $callback): mixed
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $omitScriptName = $general->omitScriptNameInUrls;
        $general->omitScriptNameInUrls = true;

        try {
            return $callback();
        } finally {
            $general->omitScriptNameInUrls = $omitScriptName;
        }
    }

    it('builds a read-only CKEditor conversion plan from persisted field placements', function() {
        $fixture = richTextConversionFixture('<p>Hello <strong>world</strong>.</p>');
        $before = (new Query())->select('content')->from('{{%elements_sites}}')->where([
            'elementId' => $fixture['owner']->id,
            'siteId' => $fixture['owner']->siteId,
        ])->scalar();

        $plan = Vizy::$plugin->getRichTextConversions()->analyze($fixture['field']->handle);

        expect($plan['status'])->toBe('ready')
            ->and($plan['safeToApply'])->toBeFalse()
            ->and($plan['source']['type'])->toBe('craft\\ckeditor\\Field')
            ->and($plan['target']['editorConfig'])->toBe('standard')
            ->and($plan['content']['occurrences'])->toBe(1)
            ->and($plan['content']['populated'])->toBe(1)
            ->and($plan['content']['lossless'])->toBe(1)
            ->and($plan['content']['lossy'])->toBe(0)
            ->and($plan['content']['siteIds'])->toBe([$fixture['owner']->siteId])
            ->and($plan['locationMap']['roots'][$fixture['placement']->uid]['direct'])->toBeTrue()
            ->and($plan['planHash'])->toHaveLength(64);

        $after = (new Query())->select('content')->from('{{%elements_sites}}')->where([
            'elementId' => $fixture['owner']->id,
            'siteId' => $fixture['owner']->siteId,
        ])->scalar();
        expect($after)->toBe($before);
    });

    it('reports representative lossy HTML without changing source content', function() {
        $fixture = richTextConversionFixture('<marquee class="legacy">Keep this text</marquee>');
        $plan = Vizy::$plugin->getRichTextConversions()->analyze($fixture['field']->uid);

        expect($plan['status'])->toBe('requires-review')
            ->and($plan['content']['lossy'])->toBe(1)
            ->and($plan['content']['diagnosticCounts'])->not->toBeEmpty()
            ->and($plan['content']['samples'])->toHaveCount(1)
            ->and($plan['content']['samples'][0]['preview'])->toContain('Keep this text')
            ->and($plan['content']['samples'][0]['sourcePreview'])->toContain('<marquee')
            ->and($plan['content']['samples'][0]['destinationPreview'])->toContain('Keep this text')
            ->and($plan['content']['samples'][0]['elementLabel'])->toBe('Untitled entry')
            ->and($plan['content']['samples'][0]['elementUrl'])->toBeString()
            ->and($plan['content']['samples'][0]['siteName'])->toBe('Plugin Tests')
            ->and($plan['content']['samples'][0]['lossless'])->toBeFalse();
    });

    it('recognises Redactor fields through the same conversion plan', function() {
        $fixture = richTextConversionFixture('<p>Redactor content</p>', craft\redactor\Field::class);
        $plan = Vizy::$plugin->getRichTextConversions()->analyze($fixture['field']->handle);

        expect($plan['status'])->toBe('ready')
            ->and($plan['source']['type'])->toBe('craft\\redactor\\Field')
            ->and($plan['source']['editor'])->toBe('Redactor')
            ->and($plan['content']['lossless'])->toBe(1);
    });

    it('groups available source fields for the control-panel migration workflow', function() {
        $ckeditor = richTextConversionFixture('<p>CKEditor content</p>');
        $redactor = richTextConversionFixture('<p>Redactor content</p>', craft\redactor\Field::class);

        $sources = Vizy::$plugin->getRichTextConversions()->getSources();
        $ckeditorUids = array_column($sources['ckeditor']['fields'], 'uid');
        $redactorUids = array_column($sources['redactor']['fields'], 'uid');

        expect($sources['ckeditor']['type'])->toBe('craft\\ckeditor\\Field')
            ->and($sources['redactor']['type'])->toBe('craft\\redactor\\Field')
            ->and($ckeditorUids)->toContain($ckeditor['field']->uid)
            ->and($redactorUids)->toContain($redactor['field']->uid)
            ->and($sources['ckeditor']['fieldOptions'])->toContain([
                'label' => $ckeditor['field']->name . ' (' . $ckeditor['field']->handle . ')',
                'value' => $ckeditor['field']->uid,
            ])
            ->and($sources['redactor']['fieldOptions'])->toContain([
                'label' => $redactor['field']->name . ' (' . $redactor['field']->handle . ')',
                'value' => $redactor['field']->uid,
            ]);
    });

    it('compiles both control-panel migration screens', function() {
        $view = Craft::$app->getView();
        $templateMode = $view->getTemplateMode();
        $view->setTemplateMode(craft\web\View::TEMPLATE_MODE_CP);

        try {
            $toVizy = $view->getTwig()->load('vizy/settings/migrations/to-vizy');
            $fromVizy = $view->getTwig()->load('vizy/settings/migrations/from-vizy');
        } finally {
            $view->setTemplateMode($templateMode);
        }

        // Exporting a Twig wrapper traverses the entire Craft application graph,
        // even for this successful negated assertion. Check the compiled type.
        expect($toVizy instanceof \Twig\TemplateWrapper)->toBeTrue()
            ->and($fromVizy instanceof \Twig\TemplateWrapper)->toBeTrue();
    });

    it('converts content, checkpoints source HTML, and generates a deployable migration', function() {
        $sourceHtml = '<p>Deployable <strong>content</strong>.</p>';
        $fixture = richTextConversionFixture($sourceHtml);
        $migrator = Craft::$app->getContentMigrator();
        $originalMigrationPath = $migrator->migrationPath;
        $migrationPath = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . 'vizy-rich-text-' . StringHelper::randomString(12);
        FileHelper::createDirectory($migrationPath);
        $migrator->migrationPath = $migrationPath;

        try {
            $result = Vizy::$plugin->getRichTextConversions()->convert($fixture['field']->handle);
            $generatedPath = $migrationPath . DIRECTORY_SEPARATOR . $result['migrationName'] . '.php';
            $generated = file_get_contents($generatedPath);
        } finally {
            $migrator->migrationPath = $originalMigrationPath;
            FileHelper::removeDirectory($migrationPath);
        }

        $convertedField = Craft::$app->getFields()->getFieldByUid($fixture['field']->uid);
        $rawContent = (new Query())->select('content')->from('{{%elements_sites}}')->where([
            'elementId' => $fixture['owner']->id,
            'siteId' => $fixture['owner']->siteId,
        ])->scalar();
        $rawContent = is_string($rawContent) ? Json::decode($rawContent) : (array)$rawContent;
        $canonical = $rawContent[$fixture['placement']->uid];
        $checkpoint = (new Query())->from(VizyTable::CONTENT_RECOVERY)->where([
            'ownerId' => $fixture['owner']->id,
            'fieldUid' => $fixture['field']->uid,
        ])->one();
        $checkpointSnapshot = $checkpoint ? Json::decode($checkpoint['snapshotJson']) : null;
        $analysis = $result['analysis'];
        $replay = Craft::$app->db->transaction(fn(): array => Vizy::$plugin->getRichTextConversions()->apply([
            'version' => 1,
            'fieldUid' => $analysis['source']['fieldUid'],
            'sourceType' => $analysis['source']['type'],
            'editorConfig' => $analysis['target']['editorConfig'],
            'editorConfigHash' => $analysis['target']['editorConfigHash'],
            'locationMapHash' => $analysis['locationMapHash'],
            'locationMap' => $analysis['locationMap'],
            'planHash' => $analysis['planHash'],
            'strict' => true,
        ]));

        expect($convertedField)->toBeInstanceOf(VizyField::class)
            ->and($result['strict'])->toBeTrue()
            ->and($generated)->toContain('BaseRichTextFieldConversionMigration')
            ->and($generated)->toContain($result['analysis']['planHash'])
            ->and($generated)->not->toContain($sourceHtml)
            ->and(Vizy::$plugin->getDocuments()->normalizeDetached($canonical)->toArray()['type'])->toBe('doc')
            ->and($checkpoint)->not->toBeFalse()
            ->and($checkpoint['reason'])->toBe('rich-text-conversion:' . $result['analysis']['planHash'])
            ->and($checkpointSnapshot['sites'][0]['value'])->toBe($sourceHtml)
            ->and($replay['converted'])->toBe(0)
            ->and($replay['alreadyCanonical'])->toBe(1)
            ->and($replay['checkpoints'])->toBe(0);
    });

    it('converts a field that is also placed in a Block Type and still detects placement changes', function() {
        $fixture = richTextConversionFixture('<p>Hello</p>');
        $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => verbb\vizy\elements\Block::class]);
        $layout->setTabs([new FieldLayoutTab([
            'layout' => $layout,
            'name' => 'Content',
            'elements' => [['type' => CustomField::class, 'fieldUid' => $fixture['field']->uid]],
        ])]);
        $blockType = new BlockType(['name' => 'Text block', 'handle' => 'textBlock' . StringHelper::randomString(8)]);
        $blockType->setFieldLayout($layout);
        expect(Vizy::$plugin->getBlockTypes()->saveBlockType($blockType))->toBeTrue();
        $migrator = Craft::$app->getContentMigrator();
        $originalMigrationPath = $migrator->migrationPath;
        $migrationPath = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . 'vizy-rich-text-' . StringHelper::randomString(12);
        FileHelper::createDirectory($migrationPath);
        $migrator->migrationPath = $migrationPath;

        try {
            $result = Vizy::$plugin->getRichTextConversions()->convert($fixture['field']->handle);
            $analysis = $result['analysis'];
            $applyPlan = [
                'version' => 1,
                'fieldUid' => $analysis['source']['fieldUid'],
                'sourceType' => $analysis['source']['type'],
                'editorConfig' => $analysis['target']['editorConfig'],
                'editorConfigHash' => $analysis['target']['editorConfigHash'],
                'locationMapHash' => $analysis['locationMapHash'],
                'locationMap' => $analysis['locationMap'],
                'planHash' => $analysis['planHash'],
                'strict' => true,
            ];
            // Replaying the migration, as another environment does after Project Config, still matches.
            $replay = Craft::$app->db->transaction(fn(): array => Vizy::$plugin->getRichTextConversions()->apply($applyPlan));
            $rawContent = (new Query())->select('content')->from('{{%elements_sites}}')->where([
                'elementId' => $fixture['owner']->id,
                'siteId' => $fixture['owner']->siteId,
            ])->scalar();
            $rawContent = is_string($rawContent) ? Json::decode($rawContent) : (array)$rawContent;

            expect(Craft::$app->getFields()->getFieldByUid($fixture['field']->uid))->toBeInstanceOf(VizyField::class)
                ->and(Vizy::$plugin->getDocuments()->normalizeDetached($rawContent[$fixture['placement']->uid])->toArray()['type'])->toBe('doc')
                ->and($replay['alreadyCanonical'])->toBe(1);

            // A real placement change after the plan is still refused.
            $blockType = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($blockType->uid);
            $emptyLayout = new FieldLayout(['uid' => $blockType->getFieldLayout()->uid, 'type' => verbb\vizy\elements\Block::class]);
            $emptyLayout->setTabs([new FieldLayoutTab(['layout' => $emptyLayout, 'name' => 'Content', 'elements' => []])]);
            $blockType->setFieldLayout($emptyLayout);
            expect(Vizy::$plugin->getBlockTypes()->saveBlockType($blockType))->toBeTrue();
            expect(fn() => Craft::$app->db->transaction(fn(): array => Vizy::$plugin->getRichTextConversions()->apply($applyPlan)))
                ->toThrow(RuntimeException::class, 'The planned field placements have changed');
        } finally {
            $migrator->migrationPath = $originalMigrationPath;
            FileHelper::removeDirectory($migrationPath);
            $savedBlockType = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($blockType->uid);

            if ($savedBlockType) {
                Vizy::$plugin->getBlockTypes()->deleteBlockType($savedBlockType, true);
            }
        }
    });

    it('requires explicit acceptance before generating a lossy migration', function() {
        $fixture = richTextConversionFixture('<marquee>Legacy</marquee>');

        expect(fn() => Vizy::$plugin->getRichTextConversions()->convert($fixture['field']->handle))
            ->toThrow(RuntimeException::class, 'rerun with --allowLossy');
        expect(Craft::$app->getFields()->getFieldByUid($fixture['field']->uid))->toBeInstanceOf(craft\ckeditor\Field::class);
    });

    it('refuses non-rich-text fields and unknown editor configs', function() {
        $field = new PlainText(['name' => 'Plain', 'handle' => 'plain' . StringHelper::randomString(8)]);
        expect(Craft::$app->fields->saveField($field))->toBeTrue();
        expect(fn() => Vizy::$plugin->getRichTextConversions()->analyze($field->handle))
            ->toThrow(InvalidArgumentException::class, 'not a CKEditor or Redactor field');

        $fixture = richTextConversionFixture('<p>Valid</p>');
        expect(fn() => Vizy::$plugin->getRichTextConversions()->analyze($fixture['field']->handle, 'missing'))
            ->toThrow(InvalidArgumentException::class, 'Unknown Vizy Editor Config');
    });

    it('analyses outbound plain text conversion and reports discarded formatting and Blocks', function() {
        $fixture = outboundVizyConversionFixture('<p>Hello <strong>world</strong>.</p>', true);
        $plan = Vizy::$plugin->getRichTextConversions()->analyzeFromVizy(
            $fixture['field']->handle,
            $fixture['destinationField']->handle,
        );

        expect($plan['direction'])->toBe('from-vizy')
            ->and($plan['status'])->toBe('changes')
            ->and($plan['sourcePreserved'])->toBeTrue()
            ->and($plan['target']['type'])->toBe(PlainText::class)
            ->and($plan['target']['fieldUid'])->toBe($fixture['destinationField']->uid)
            ->and($plan['scope']['includedLayouts'])->toHaveCount(1)
            ->and($plan['scope']['placementMap'])->toBe([
                $fixture['placement']->uid => $fixture['destinationPlacement']->uid,
            ])
            ->and($plan['content']['lossy'])->toBe(1)
            ->and($plan['content']['diagnosticCounts'])->toHaveKeys([
                'formatting-discarded',
                'vizy-blocks-discarded',
            ])
            ->and($plan['content']['blockTypeCounts'])->toHaveCount(1)
            ->and($plan['content']['blockTypeCounts'][0]['count'])->toBe(1)
            ->and($plan['content']['samples'])->toHaveCount(1)
            ->and($plan['content']['samples'][0]['lossless'])->toBeFalse()
            ->and($plan['content']['samples'][0]['elementLabel'])->toBe('Untitled entry')
            ->and($plan['content']['samples'][0]['elementUrl'])->toBeString()
            ->and($plan['content']['samples'][0]['siteName'])->toBe('Plugin Tests');
    });

    it('separates table cells when copying Vizy content to Plain Text', function() {
        $fixture = outboundVizyConversionFixture('<table><tbody><tr><th>Name</th><th>Email</th></tr><tr><td>Jo Smith</td><td>jo@example.com</td></tr></tbody></table>');
        $plan = Vizy::$plugin->getRichTextConversions()->analyzeFromVizy(
            $fixture['field']->handle,
            $fixture['destinationField']->handle,
        );

        expect($plan['content']['diagnosticCounts'])->toHaveKey('structure-flattened')
            ->and($plan['content']['samples'][0]['destinationPreview'])->toBe("Name | Email\nJo Smith | jo@example.com");
    });

    it('numbers footnotes when copying Vizy content to Plain Text', function() {
        $first = '12345678-1234-4234-8234-123456789012';
        $second = '12345678-1234-4234-8234-123456789013';
        $item = static fn(string $uid, string $text): array => [
            'type' => 'footnoteItem',
            'attrs' => ['footnoteUid' => $uid],
            'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
        ];
        $fixture = outboundVizyConversionFixture([
            'type' => 'doc',
            'attrs' => ['schemaVersion' => verbb\vizy\document\VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => 'Vizy is great'],
                        ['type' => 'footnoteReference', 'attrs' => ['footnoteUid' => $first, 'fallbackText' => 'See the docs.']],
                        ['type' => 'text', 'text' => '. More text'],
                        ['type' => 'footnoteReference', 'attrs' => ['footnoteUid' => $second, 'fallbackText' => 'Second note here.']],
                        ['type' => 'text', 'text' => '.'],
                    ],
                ],
                [
                    'type' => 'footnoteList',
                    'content' => [$item($first, 'See the docs.'), $item($second, 'Second note here.')],
                ],
            ],
        ]);
        $plan = Vizy::$plugin->getRichTextConversions()->analyzeFromVizy(
            $fixture['field']->handle,
            $fixture['destinationField']->handle,
        );

        expect($plan['content']['samples'][0]['destinationPreview'])
            ->toBe("Vizy is great[1]. More text[2].\n1. See the docs.\n2. Second note here.");
    });

    it('copies the final image transform URL rather than the temporary one', function() {
        Tests\Support\Fixtures\AssetSpikeFixture::ensureAdminUser();
        $suffix = StringHelper::randomString(8);
        $root = sys_get_temp_dir() . '/vizy-portable-images/' . $suffix;
        FileHelper::createDirectory($root);
        $fs = new craft\fs\Local([
            'name' => 'Portable photos ' . $suffix, 'handle' => 'portablePhotos' . $suffix,
            'path' => $root, 'hasUrls' => true, 'url' => 'https://example.test/portable/',
        ]);
        expect(Craft::$app->getFs()->saveFilesystem($fs))->toBeTrue();
        $volume = new craft\models\Volume([
            'name' => 'Portable photos ' . $suffix, 'handle' => 'portablePhotos' . $suffix,
            'fsHandle' => $fs->handle,
        ]);
        expect(Craft::$app->getVolumes()->saveVolume($volume))->toBeTrue();

        // Craft only transforms manipulable images, so this needs a real PNG.
        $temp = Craft::$app->getPath()->getTempPath() . '/' . $suffix . '.png';
        file_put_contents($temp, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $asset = new craft\elements\Asset([
            'tempFilePath' => $temp, 'filename' => $suffix . '.png',
            'newFolderId' => Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id)->id,
            'scenario' => craft\elements\Asset::SCENARIO_CREATE,
        ]);
        expect(Craft::$app->getElements()->saveElement($asset))->toBeTrue();
        $transform = new craft\models\ImageTransform(['name' => 'Portable ' . $suffix, 'handle' => 'portable' . $suffix, 'width' => 10, 'height' => 10]);
        expect(Craft::$app->getImageTransforms()->saveTransform($transform))->toBeTrue();
        $transform = Craft::$app->getImageTransforms()->getTransformByHandle($transform->handle);
        $field = new VizyField(['name' => 'Portable images', 'handle' => 'portableImages' . $suffix, 'defaultTransform' => $transform->uid]);
        $document = (new verbb\vizy\document\DocumentParser())->parse([
            'type' => 'doc',
            'attrs' => ['schemaVersion' => verbb\vizy\document\VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => [['type' => 'image', 'attrs' => ['assetUid' => $asset->uid]]],
        ], null, $field);

        // A page render may still use Craft's temporary URL, which generates the transform on request.
        expect((string)$document->render())->toContain('generate-transform');

        $portable = Vizy::$plugin->getRenderer()->renderPortableDocument($document);
        $finalUrl = $asset->getUrl($transform->handle);

        expect($portable)->not->toContain('generate-transform')
            ->and($finalUrl)->toStartWith('https://example.test/portable/')
            ->and($portable)->toContain('src="' . $finalUrl . '"');
    });

    it('keeps common Vizy content lossless when the destination purifies HTML', function() {
        $text = static fn(string $text, array $marks = []): array => ['type' => 'text', 'text' => $text] + ($marks ? ['marks' => $marks] : []);
        $paragraph = static fn(array ...$inline): array => ['type' => 'paragraph', 'content' => $inline];
        $cell = static fn(string $type, string $value, array $attrs = []): array => [
            'type' => $type,
            'attrs' => $attrs + ['colspan' => 1, 'rowspan' => 1, 'colwidth' => null],
            'content' => [$paragraph($text($value))],
        ];

        expect(outboundHtmlDiagnostics(outboundHtmlDocument([
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [$text('Heading')]],
            $paragraph(
                $text('Bold', [['type' => 'bold']]),
                $text(' and '),
                $text('italic', [['type' => 'italic']]),
                ['type' => 'hardBreak'],
                $text('A new-window link', [['type' => 'link', 'attrs' => ['type' => 'url', 'value' => 'https://example.com/page', 'newWindow' => true]]]),
                $text(' '),
                ['type' => 'emoji', 'attrs' => ['name' => 'smile', 'emoji' => '😄']],
            ),
            ['type' => 'paragraph', 'attrs' => ['textAlign' => 'center'], 'content' => [$text('Centred & “quoted”')]],
            ['type' => 'paragraph'],
            ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [$paragraph($text('Item'))]]]],
            ['type' => 'blockquote', 'content' => [$paragraph($text('Quote'))]],
            ['type' => 'codeBlock', 'attrs' => ['language' => 'php'], 'content' => [$text('echo 1;')]],
            ['type' => 'horizontalRule'],
            ['type' => 'iframe', 'attrs' => ['url' => 'https://www.youtube.com/embed/dQw4w9WgXcQ', 'width' => '560', 'height' => '315']],
            ['type' => 'table', 'content' => [
                ['type' => 'tableRow', 'content' => [$cell('tableHeader', 'Spanning header', ['colspan' => 2])]],
                ['type' => 'tableRow', 'content' => [$cell('tableCell', 'A'), $cell('tableCell', 'B')]],
            ]],
        ])))->toBe([]);
    });

    it('keeps element links and asset images lossless when the destination turns their URLs into references', function() {
        $target = VizyFixtureFactory::entry('Linked entry ' . StringHelper::randomString(6));
        $asset = outboundTestAsset();
        $review = withCleanSiteUrls(static fn(): array => outboundHtmlReview(outboundHtmlDocument([
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Entry', 'marks' => [['type' => 'link', 'attrs' => [
                'type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current',
            ]]]]]],
            ['type' => 'image', 'attrs' => ['assetUid' => $asset->uid]],
        ])));

        expect($review['value'])->toContain('href="{entry:' . $target->id . '@' . $target->siteId . ':url||')
            ->and($review['value'])->toContain('src="{asset:' . $asset->id . ':url||' . $asset->getUrl() . '}"')
            ->and($review['codes'])->toBe([]);
    });

    it('reports Vizy content that the destination purifies away', function(array $content) {
        $document = outboundHtmlDocument([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro']]], ...$content]);

        expect(outboundHtmlDiagnostics($document))->toBe(['destination-changed'])
            ->and(outboundHtmlDiagnostics($document, false))->toBe([]);
    })->with([
        'an embed the destination does not allow' => [[
            ['type' => 'iframe', 'attrs' => ['url' => 'https://www.google.com/maps/embed?pb=!1m18', 'width' => '600', 'height' => '450']],
        ]],
        'details' => [[
            ['type' => 'details', 'content' => [
                ['type' => 'detailsSummary', 'content' => [['type' => 'text', 'text' => 'Question']]],
                ['type' => 'detailsContent', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Answer']]]]],
            ]],
        ]],
        'a task list' => [[
            ['type' => 'taskList', 'content' => [
                ['type' => 'taskItem', 'attrs' => ['checked' => true], 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Done']]]]],
            ]],
        ]],
        'layout columns' => [[
            ['type' => 'layout', 'attrs' => ['layoutUid' => 'f074-layout', 'stack' => 'small'], 'content' => [
                ['type' => 'column', 'attrs' => ['columnUid' => 'f074-column-a', 'span' => 4], 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Narrow']]]]],
                ['type' => 'column', 'attrs' => ['columnUid' => 'f074-column-b', 'span' => 8], 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Wide']]]]],
            ]],
        ]],
        'ruby text' => [[
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => '漢字', 'marks' => [['type' => 'rubyText', 'attrs' => ['rt' => 'かんじ']]]],
                ['type' => 'text', 'text' => 'です'],
            ]],
        ]],
    ]);

    it('refuses a strict copy when the destination would purify content away', function() {
        $fixture = outboundVizyConversionFixture(outboundHtmlDocument([
            ['type' => 'iframe', 'attrs' => ['url' => 'https://www.google.com/maps/embed?pb=!1m18', 'width' => '600', 'height' => '450']],
        ]), false, true, craft\ckeditor\Field::class);
        $service = Vizy::$plugin->getRichTextConversions();
        $call = static fn(string $method, mixed ...$args): mixed => (new ReflectionMethod($service, $method))->invoke($service, ...$args);
        $placementMap = [$fixture['placement']->uid => $fixture['destinationPlacement']->uid];
        $sourceLocationMap = $call('_filterLocationMap', Vizy::$plugin->getContent()->captureFieldLocations($fixture['field']->uid), $placementMap);
        $destinationLocationMap = $call('_filterLocationMap', Vizy::$plugin->getContent()->captureFieldLocations($fixture['destinationField']->uid), array_flip($placementMap));
        $plan = [
            'version' => 3,
            'sourceFieldUid' => $fixture['field']->uid,
            'destinationFieldUid' => $fixture['destinationField']->uid,
            'sourceSettings' => $fixture['field']->getSettings(),
            'sourceSettingsHash' => hash('sha256', Json::encode($fixture['field']->getSettings())),
            'targetId' => 'ckeditor',
            'targetType' => craft\ckeditor\Field::class,
            'targetSettings' => $fixture['destinationField']->getSettings(),
            'targetSettingsHash' => hash('sha256', Json::encode($fixture['destinationField']->getSettings())),
            'sourceLocationMapHash' => hash('sha256', Json::encode($sourceLocationMap)),
            'destinationLocationMapHash' => hash('sha256', Json::encode($destinationLocationMap)),
            'sourceLocationMap' => $sourceLocationMap,
            'placementMap' => $placementMap,
            'planHash' => 'f074',
            'strict' => true,
        ];

        expect(fn() => Craft::$app->db->transaction(fn(): array => $service->applyFromVizy($plan)))
            ->toThrow(RuntimeException::class, 'not accepted by the reviewed lossless plan');

        $plan['strict'] = false;
        $result = Craft::$app->db->transaction(fn(): array => $service->applyFromVizy($plan));

        expect($result['lossy'])->toBe(1)
            ->and($result['diagnosticCounts'])->toBe(['destination-changed' => 1])
            ->and($result['summary']['copied'])->toBe(1);
    });

    it('notes that element links become fixed URLs without making the copy lossy', function(array $content) {
        $fixture = outboundVizyConversionFixture(outboundHtmlDocument($content), false, false);
        $service = Vizy::$plugin->getRichTextConversions();
        $assess = static fn(string $targetId): array => (new ReflectionMethod($service, '_outboundAssessment'))
            ->invoke($service, Vizy::$plugin->getDocuments()->normalizeValue(Json::encode(outboundHtmlDocument($content)), $fixture['owner'], $fixture['field'])->toArray(), $targetId);
        $ckeditor = $assess('ckeditor');
        $plainText = $assess('plain-text');

        expect($ckeditor['diagnostics'])->toBe([])
            ->and(array_column($ckeditor['notices'] ?? [], 'code'))->toBe(['element-links-fixed'])
            ->and($plainText['notices'] ?? [])->toBe([]);
    })->with([
        'an entry link' => [[
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Entry', 'marks' => [['type' => 'link', 'attrs' => [
                'type' => 'entry', 'targetUid' => '12345678-1234-4234-8234-123456789012', 'siteMode' => 'current',
            ]]]]]],
        ]],
        'an upgraded Vizy 3 reference' => [[
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Asset', 'marks' => [['type' => 'link', 'attrs' => ['type' => 'url', 'value' => '{asset:12@1:url}']]]]]],
        ]],
        'a linked image' => [[
            ['type' => 'image', 'attrs' => ['assetUid' => '12345678-1234-4234-8234-123456789013', 'link' => [
                'type' => 'category', 'targetUid' => '12345678-1234-4234-8234-123456789012', 'siteMode' => 'current',
            ]]],
        ]],
    ]);

    it('notes element links only when the destination keeps them as URLs', function() {
        $target = VizyFixtureFactory::entry('Linked entry ' . StringHelper::randomString(6));
        $document = outboundHtmlDocument([
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Entry', 'marks' => [['type' => 'link', 'attrs' => [
                'type' => 'entry', 'targetUid' => $target->uid, 'siteMode' => 'current',
            ]]]]]],
        ]);

        // With clean URLs the destination stores a reference tag, which follows later URL changes.
        $clean = withCleanSiteUrls(static fn(): array => outboundHtmlReview($document));

        // A URL with a query string, such as `index.php?p=…`, stays a plain URL.
        $query = outboundHtmlReview($document);

        expect($clean['value'])->toContain('{entry:' . $target->id . '@')
            ->and($clean['notices'])->toBe([])
            ->and($query['value'])->not->toContain('{entry:')
            ->and($query['value'])->toContain('?p=')
            ->and($query['notices'])->toBe(['element-links-fixed'])
            ->and($query['codes'])->toBe([]);
    });

    it('has no element link notice for URL links', function() {
        $content = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Site', 'marks' => [['type' => 'link', 'attrs' => ['type' => 'url', 'value' => 'https://example.com']]]]]]];
        $fixture = outboundVizyConversionFixture(outboundHtmlDocument($content));
        $service = Vizy::$plugin->getRichTextConversions();
        $document = Vizy::$plugin->getDocuments()->normalizeValue(Json::encode(outboundHtmlDocument($content)), $fixture['owner'], $fixture['field']);
        $plan = $service->analyzeFromVizy($fixture['field']->handle, $fixture['destinationField']->handle);

        expect((new ReflectionMethod($service, '_outboundAssessment'))->invoke($service, $document->toArray(), 'ckeditor')['notices'] ?? null)->toBe([])
            ->and($plan['content']['noticeCounts'] ?? null)->toBe([]);
    });

    it('leaves image transforms for later when analysing a Plain Text copy', function() {
        $asset = outboundTestAsset();
        $transform = new craft\models\ImageTransform(['name' => 'Plain ' . $asset->filename, 'handle' => 'plain' . StringHelper::randomString(8), 'width' => 10, 'height' => 10]);
        expect(Craft::$app->getImageTransforms()->saveTransform($transform))->toBeTrue();
        $transform = Craft::$app->getImageTransforms()->getTransformByHandle($transform->handle);
        $fixture = outboundVizyConversionFixture(outboundHtmlDocument([
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Photo']]],
            ['type' => 'image', 'attrs' => ['assetUid' => $asset->uid]],
        ]));
        $fixture['field']->defaultTransform = $transform->uid;
        expect(Craft::$app->getFields()->saveField($fixture['field']))->toBeTrue();

        $plan = Vizy::$plugin->getRichTextConversions()->analyzeFromVizy(
            $fixture['field']->handle,
            $fixture['destinationField']->handle,
        );

        // Plain Text discards images, so the analysis shouldn't generate their transforms.
        expect($plan['content']['samples'][0]['destinationPreview'])->toBe('Photo')
            ->and($asset->getUrl($transform->handle))->toContain('generate-transform');
    });

    it('includes soft-deleted owners in outbound analysis', function() {
        $fixture = outboundVizyConversionFixture('<p>Retained trashed content.</p>');
        expect(Craft::$app->getElements()->deleteElement($fixture['owner']))->toBeTrue();

        $plan = Vizy::$plugin->getRichTextConversions()->analyzeFromVizy(
            $fixture['field']->handle,
            $fixture['destinationField']->handle,
        );

        expect($plan['status'])->toBe('ready')
            ->and($plan['content']['populated'])->toBe(1)
            ->and($plan['content']['failures'])->toBe(0)
            ->and($plan['content']['samples'])->toBeEmpty()
            ->and($plan['content']['samplesTruncated'])->toBeFalse();
    });

    it('copies Vizy content to a separate multiline Plain Text field and preserves the source', function() {
        $fixture = outboundVizyConversionFixture('<p>Hello <strong>world</strong>.</p>');
        $migrator = Craft::$app->getContentMigrator();
        $originalMigrationPath = $migrator->migrationPath;
        $migrationPath = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . 'vizy-outbound-' . StringHelper::randomString(12);
        FileHelper::createDirectory($migrationPath);
        $migrator->migrationPath = $migrationPath;

        try {
            $result = Vizy::$plugin->getRichTextConversions()->convertFromVizy(
                $fixture['field']->handle,
                $fixture['destinationField']->handle,
                25,
                true,
            );
            $generatedPath = $migrationPath . DIRECTORY_SEPARATOR . $result['migrationName'] . '.php';
            $generated = file_get_contents($generatedPath);
        } finally {
            $migrator->migrationPath = $originalMigrationPath;
            FileHelper::removeDirectory($migrationPath);
        }

        $sourceField = Craft::$app->getFields()->getFieldByUid($fixture['field']->uid);
        $destinationField = Craft::$app->getFields()->getFieldByUid($result['destinationFieldUid']);
        $layout = Craft::$app->getFields()->getLayoutById($fixture['layout']->id);
        $destinationPlacement = null;

        foreach ($layout->getCustomFieldElements() as $placement) {
            if ($placement->getFieldUid() === $result['destinationFieldUid']) {
                $destinationPlacement = $placement;
                break;
            }
        }

        $rawContent = (new Query())->select('content')->from('{{%elements_sites}}')->where([
            'elementId' => $fixture['owner']->id,
            'siteId' => $fixture['owner']->siteId,
        ])->scalar();
        $rawContent = is_string($rawContent) ? Json::decode($rawContent) : (array)$rawContent;
        $checkpoint = (new Query())->from(VizyTable::CONTENT_RECOVERY)->where([
            'ownerId' => $fixture['owner']->id,
            'fieldUid' => $fixture['field']->uid,
        ])->one();

        expect($sourceField)->toBeInstanceOf(VizyField::class)
            ->and($destinationField)->toBeInstanceOf(PlainText::class)
            ->and($destinationField->uid)->toBe($fixture['destinationField']->uid)
            ->and($destinationField->multiline)->toBeTrue()
            ->and($destinationPlacement)->not->toBeNull()
            ->and($rawContent[$fixture['placement']->uid])->toBe(Json::encode($fixture['document']))
            ->and($rawContent[$destinationPlacement->uid])->toBe('Hello world.')
            ->and($generated)->toContain('BaseVizyFieldConversionMigration')
            ->and($generated)->toContain($fixture['field']->uid)
            ->and($generated)->toContain($destinationField->uid)
            ->and($generated)->not->toContain('Hello world.')
            ->and($checkpoint)->toBeNull()
            ->and($result['sourcePreserved'])->toBeTrue()
            ->and($result['copy']['summary']['copied'])->toBe(1)
            ->and($result['copy']['summary']['skippedExisting'])->toBe(0);
    });

    it('reports and skips divergent destination content during an outbound migration', function() {
        $fixture = outboundVizyConversionFixture('<p>Original Vizy content.</p>');
        $where = [
            'elementId' => $fixture['owner']->id,
            'siteId' => $fixture['owner']->siteId,
        ];
        $before = (new Query())->select('content')->from('{{%elements_sites}}')->where($where)->scalar();
        $content = is_string($before) ? Json::decode($before) : (array)$before;
        $content[$fixture['destinationPlacement']->uid] = 'Existing destination content';
        Craft::$app->db->createCommand()->update('{{%elements_sites}}', [
            'content' => new yii\db\JsonExpression($content),
        ], $where)->execute();

        $plan = Vizy::$plugin->getRichTextConversions()->analyzeFromVizy(
            $fixture['field']->handle,
            $fixture['destinationField']->handle,
        );

        expect($plan['safeToCopy'])->toBeTrue()
            ->and($plan['content']['willCopy'])->toBe(0)
            ->and($plan['content']['skippedExisting'])->toBe(1)
            ->and($plan['content']['conflictSamples'])->toHaveCount(1)
            ->and($plan['content']['conflictSamples'][0]['elementLabel'])->toBe('Untitled entry');

        $migrator = Craft::$app->getContentMigrator();
        $originalMigrationPath = $migrator->migrationPath;
        $migrationPath = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . 'vizy-outbound-skip-' . StringHelper::randomString(12);
        FileHelper::createDirectory($migrationPath);
        $migrator->migrationPath = $migrationPath;

        try {
            $result = Vizy::$plugin->getRichTextConversions()->convertFromVizy(
                $fixture['field']->handle,
                $fixture['destinationField']->handle,
                25,
                true,
            );
        } finally {
            $migrator->migrationPath = $originalMigrationPath;
            FileHelper::removeDirectory($migrationPath);
        }

        $after = (new Query())->select('content')->from('{{%elements_sites}}')->where($where)->scalar();
        $after = is_string($after) ? Json::decode($after) : (array)$after;

        expect($result['copy']['summary']['copied'])->toBe(0)
            ->and($result['copy']['summary']['skippedExisting'])->toBe(1)
            ->and($result['copy']['summary']['failures'])->toBe(0)
            ->and($result['copy']['skippedSamples'])->toHaveCount(1)
            ->and($after[$fixture['placement']->uid])->toBe(Json::encode($fixture['document']))
            ->and($after[$fixture['destinationPlacement']->uid])->toBe('Existing destination content');
    });

    it('refuses to overwrite divergent destination content during an outbound copy', function() {
        $fixture = outboundVizyConversionFixture('<p>Original Vizy content.</p>');
        $destinationField = new PlainText([
            'name' => 'Existing destination',
            'handle' => 'existingDestination' . StringHelper::randomString(8),
            'multiline' => true,
        ]);
        expect(Craft::$app->getFields()->saveField($destinationField))->toBeTrue();

        $layout = Craft::$app->getFields()->getLayoutById($fixture['layout']->id);
        $tab = $layout->getTabs()[0];
        $destinationPlacement = new CustomField($destinationField, ['uid' => StringHelper::UUID()]);
        $tab->setElements([...$tab->getElements(), $destinationPlacement]);
        expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();

        $where = [
            'elementId' => $fixture['owner']->id,
            'siteId' => $fixture['owner']->siteId,
        ];
        $before = (new Query())->select('content')->from('{{%elements_sites}}')->where($where)->scalar();
        $content = is_string($before) ? Json::decode($before) : (array)$before;
        $content[$destinationPlacement->uid] = 'Existing destination content';
        Craft::$app->db->createCommand()->update('{{%elements_sites}}', [
            'content' => new yii\db\JsonExpression($content),
        ], $where)->execute();
        $sourceMap = Vizy::$plugin->getContent()->captureFieldLocations($fixture['field']->uid);

        expect(fn() => Craft::$app->db->transaction(fn(): array => Vizy::$plugin->getContent()->copyFieldValues(
            $sourceMap,
            [$fixture['placement']->uid => $destinationPlacement->uid],
            static fn(): string => 'Converted destination content',
            ['db' => Craft::$app->db],
        )))->toThrow(RuntimeException::class, 'destination field contains content that differs');

        $after = (new Query())->select('content')->from('{{%elements_sites}}')->where($where)->scalar();
        $after = is_string($after) ? Json::decode($after) : (array)$after;

        expect($after[$fixture['placement']->uid])->toBe(Json::encode($fixture['document']))
            ->and($after[$destinationPlacement->uid])->toBe('Existing destination content');
    });

    it('populates an empty destination value during an outbound copy', function() {
        $fixture = outboundVizyConversionFixture('<p>Original Vizy content.</p>');
        $destinationField = new PlainText([
            'name' => 'Empty destination',
            'handle' => 'emptyDestination' . StringHelper::randomString(8),
            'multiline' => true,
        ]);
        expect(Craft::$app->getFields()->saveField($destinationField))->toBeTrue();

        $layout = Craft::$app->getFields()->getLayoutById($fixture['layout']->id);
        $tab = $layout->getTabs()[0];
        $destinationPlacement = new CustomField($destinationField, ['uid' => StringHelper::UUID()]);
        $tab->setElements([...$tab->getElements(), $destinationPlacement]);
        expect(Craft::$app->getFields()->saveLayout($layout))->toBeTrue();

        $where = [
            'elementId' => $fixture['owner']->id,
            'siteId' => $fixture['owner']->siteId,
        ];
        $content = (new Query())->select('content')->from('{{%elements_sites}}')->where($where)->scalar();
        $content = is_string($content) ? Json::decode($content) : (array)$content;
        $content[$destinationPlacement->uid] = '';
        Craft::$app->db->createCommand()->update('{{%elements_sites}}', [
            'content' => new yii\db\JsonExpression($content),
        ], $where)->execute();
        $sourceMap = Vizy::$plugin->getContent()->captureFieldLocations($fixture['field']->uid);

        $result = Craft::$app->db->transaction(fn(): array => Vizy::$plugin->getContent()->copyFieldValues(
            $sourceMap,
            [$fixture['placement']->uid => $destinationPlacement->uid],
            static fn(): string => 'Converted destination content',
            ['db' => Craft::$app->db],
        ));
        $after = (new Query())->select('content')->from('{{%elements_sites}}')->where($where)->scalar();
        $after = is_string($after) ? Json::decode($after) : (array)$after;

        expect($result['copied'])->toBe(1)
            ->and($after[$fixture['placement']->uid])->toBe(Json::encode($fixture['document']))
            ->and($after[$destinationPlacement->uid])->toBe('Converted destination content');
    });

    it('requires explicit acceptance for lossy outbound conversion', function() {
        $fixture = outboundVizyConversionFixture('<p><strong>Formatted</strong></p>');

        expect(fn() => Vizy::$plugin->getRichTextConversions()->convertFromVizy(
            $fixture['field']->handle,
            $fixture['destinationField']->handle,
        ))
            ->toThrow(RuntimeException::class, 'explicitly accept');
        expect(Craft::$app->getFields()->getFieldByUid($fixture['field']->uid))->toBeInstanceOf(VizyField::class);
    });

    it('skips source-only layouts and blocks when no paired layout remains', function() {
        $fixture = outboundVizyConversionFixture('<p>Unpaired content.</p>', false, false);
        $destinationField = new PlainText([
            'name' => 'Unplaced destination',
            'handle' => 'unplacedDestination' . StringHelper::randomString(8),
            'multiline' => true,
        ]);
        expect(Craft::$app->getFields()->saveField($destinationField))->toBeTrue();

        $plan = Vizy::$plugin->getRichTextConversions()->analyzeFromVizy(
            $fixture['field']->handle,
            $destinationField->handle,
        );

        expect($plan['status'])->toBe('blocked')
            ->and($plan['safeToCopy'])->toBeFalse()
            ->and($plan['scope']['includedLayouts'])->toBeEmpty()
            ->and($plan['scope']['skippedLayouts'])->not->toBeEmpty()
            ->and($plan['content']['occurrences'])->toBe(0);
    });

    it('reports additional source-only layouts without expanding the copy scope', function() {
        $fixture = outboundVizyConversionFixture('<p>Paired content.</p>');
        $sourceOnlyLayout = new FieldLayout(['type' => craft\elements\Entry::class]);
        $sourceOnlyLayout->setTabs([
            new FieldLayoutTab([
                'layout' => $sourceOnlyLayout,
                'name' => 'Content',
                'elements' => [
                    new CustomField($fixture['field'], ['uid' => StringHelper::UUID()]),
                ],
            ]),
        ]);
        expect(Craft::$app->getFields()->saveLayout($sourceOnlyLayout))->toBeTrue();

        $plan = Vizy::$plugin->getRichTextConversions()->analyzeFromVizy(
            $fixture['field']->handle,
            $fixture['destinationField']->handle,
        );

        expect($plan['status'])->toBe('ready')
            ->and($plan['scope']['includedLayouts'])->toHaveCount(1)
            ->and($plan['scope']['skippedLayouts'])->not->toBeEmpty()
            ->and($plan['scope']['skippedLayouts'][0]['reason'])->toBe('Entries using this layout will be skipped because the destination field has not been added to it.')
            ->and($plan['content']['occurrences'])->toBe(1);
    });
}
