<?php

declare(strict_types=1);

use craft\behaviors\CustomFieldBehavior;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\enums\CmsEdition;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\document\DocumentParser;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\Block;
use verbb\vizy\models\BlockType;
use verbb\vizy\services\AssetFinalizationException;
use verbb\vizy\Vizy;

function assetUploadTestContext(string $label): array
{
    $assetField = AssetSpikeFixture::assetsField('{id}');
    CustomFieldBehavior::$fieldHandles[$assetField->handle] = true;
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $layout->setTabs([new FieldLayoutTab([
        'layout' => $layout,
        'name' => 'Assets',
        'elements' => [[
            'type' => CustomField::class,
            'fieldUid' => $assetField->uid,
        ]],
    ])]);
    $type = new BlockType([
        'uid' => StringHelper::UUID(),
        'name' => "Asset {$label}",
        'handle' => 'asset' . $label . StringHelper::randomString(5),
    ]);
    $type->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);
    $field = VizyFixtureFactory::vizyField();
    // Shared fixture field layouts may cache an older Field instance; keep both
    // the service field and any layout-held copies aligned before validation.
    $field->richTextOnly = false;
    $field->blockTypePickerGroups = [['name' => 'Assets', 'blockTypeUids' => [$type->uid]]];
    expect(Craft::$app->getFields()->saveField($field, false))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    $field = Craft::$app->getFields()->getFieldByUid($field->uid);
    expect($field)->toBeInstanceOf(\verbb\vizy\fields\VizyField::class);

    $owner = VizyFixtureFactory::entry("Asset {$label} owner");
    syncVizyPickerGroupsOnOwner($owner, $field);

    return [
        'assetField' => $assetField,
        'type' => $type,
        'placementUid' => $type->getFieldLayout()->getCustomFieldElements()[0]->uid,
        'owner' => $owner,
        'field' => $field,
    ];
}

/** Ensure Entry layout-held Vizy field copies see the same allowed Block Types. */
function syncVizyPickerGroupsOnOwner(\craft\elements\Entry $owner, \verbb\vizy\fields\VizyField $field): void
{
    foreach ($owner->getFieldLayout()?->getCustomFieldElements() ?? [] as $placement) {
        $layoutField = $placement->getField();
        if ($layoutField instanceof \verbb\vizy\fields\VizyField && $layoutField->uid === $field->uid) {
            $layoutField->richTextOnly = $field->richTextOnly;
            $layoutField->blockTypePickerGroups = $field->blockTypePickerGroups;
        }
    }
}

function assetPlacementDocument(array $context, int $assetId, string $blockUid): VizyDocument
{
    return (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'vizyBlock',
            'attrs' => [
                'blockUid' => $blockUid,
                'blockTypeUid' => $context['type']->uid,
                'enabled' => true,
                'fieldSlots' => [$context['placementUid'] => [$assetId]],
            ],
        ]],
    ], $context['owner'], $context['field']);
}

it('recovers a legacy upload batch only when its field has one unambiguous placement', function() {
    AssetSpikeFixture::ensureAdminUser();
    $context = assetUploadTestContext('LegacyPlacement');
    $asset = AssetSpikeFixture::createTempAsset('legacy-placement.txt', 'Legacy placement');
    $document = assetPlacementDocument($context, $asset->id, 'legacy-placement-block');
    $context['owner']->setFieldValue($context['field']->handle, $document);
    $uploads = Vizy::$plugin->getAssetUploads();
    $uploads->setMoveAssetHandlerForTesting(static fn(): bool => false);
    try {
        \Tests\Support\WebControllerHarness::withWebRequest([], 'elements/save', function() use ($context) {
            expect(Craft::$app->getElements()->saveElement($context['owner'], true, false))->toBeTrue(json_encode($context['owner']->getErrors()));
        });
        $result = $uploads->resultForOwner($context['owner'], $context['field']);
        $batch = \verbb\vizy\records\AssetUploadBatch::findOne($result['batchId']);
        $batch->ownerPlacementUid = null;
        expect($batch->save(false))->toBeTrue();
        expect($uploads->resultForDocument($document)['batchId'])->toBe((int)$batch->id);
        $uploads->setMoveAssetHandlerForTesting(null);
        expect($uploads->retryBatch((int)$batch->id)['status'])->toBe('complete')
            ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($asset->id)))->toBeFalse();
    } finally {
        $uploads->resetRequestStateForTesting();
    }
});

it('finalizes the exact canonical Assets placement snapshot durably with public Craft APIs', function() {
    $assetField = AssetSpikeFixture::assetsField('{id}');
    CustomFieldBehavior::$fieldHandles[$assetField->handle] = true;
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $layout->setTabs([new FieldLayoutTab([
        'layout' => $layout,
        'name' => 'Assets',
        'elements' => [[
            'type' => CustomField::class,
            'fieldUid' => $assetField->uid,
        ]],
    ])]);
    $type = new BlockType([
        'uid' => StringHelper::UUID(),
        'name' => 'Asset Block',
        'handle' => 'assetBlock' . StringHelper::randomString(5),
    ]);
    $type->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);
    $placementUid = $type->getFieldLayout()->getCustomFieldElements()[0]->uid;

    $owner = VizyFixtureFactory::entry('Production Asset owner');
    $temp = AssetSpikeFixture::createTempAsset('production-finalize.txt', 'body');
    $vizyField = VizyFixtureFactory::vizyField();
    $vizyField->blockTypePickerGroups = [[
        'name' => 'Assets',
        'blockTypeUids' => [$type->uid],
    ]];
    expect(Craft::$app->getFields()->saveField($vizyField))->toBeTrue();
    syncVizyPickerGroupsOnOwner($owner, $vizyField);
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'vizyBlock',
            'attrs' => [
                'blockUid' => 'asset-production-block',
                'blockTypeUid' => $type->uid,
                'enabled' => true,
                'fieldSlots' => [$placementUid => [$temp->id]],
            ],
        ]],
    ], $owner, $vizyField);

    $owner->setFieldValue($vizyField->handle, $document);
    $saved = Craft::$app->getElements()->saveElement($owner, false);
    expect($saved)->toBeTrue(json_encode($owner->getErrors()));
    $result = Vizy::$plugin->getAssetUploads()->resultForOwner($owner, $vizyField);
    $reloaded = Craft::$app->getAssets()->getAssetById($temp->id);
    $status = Vizy::$plugin->getAssetUploads()->statusForOwner($owner, $vizyField);

    expect($result['status'])->toBe('complete')
        ->and($result['batchId'])->toBeInt()
        ->and($result['attempts'])->toBe(1)
        ->and(AssetSpikeFixture::isTempAsset($reloaded))->toBeFalse()
        ->and($reloaded->getUrl())->toBeNull()
        ->and($reloaded->folderPath)->toContain((string)$owner->id)
        ->and($status[0]['status'])->toBe('complete');

    $retry = Vizy::$plugin->getAssetUploads()->retryBatch($result['batchId']);
    expect($retry['status'])->toBe('complete')
        ->and($retry['attempts'])->toBe(1);

    // Once the file is in place, saving the same content has nothing to register.
    $repeat = Vizy::$plugin->getAssetUploads()->finalizeDocument(
        $owner->getFieldValue($vizyField->handle)
    );
    expect($repeat['status'])->toBe('complete')
        ->and($repeat['batchId'])->toBeNull()
        ->and(Vizy::$plugin->getAssetUploads()->statusForOwner($owner, $vizyField))->toHaveCount(1);
});

it('deduplicates repeated references to one private-volume Asset', function() {
    $context = assetUploadTestContext('DuplicateRefs');
    $temp = AssetSpikeFixture::createTempAsset('duplicate-refs.txt', 'duplicate');
    $array = assetPlacementDocument($context, (int)$temp->id, 'duplicate-refs-block')->toArray();
    $array['content'][0]['attrs']['fieldSlots'][$context['placementUid']] = [$temp->id, $temp->id];
    $document = (new DocumentParser())->parse($array, $context['owner'], $context['field']);
    $context['field']->blockTypePickerGroups = [[
        'name' => 'Assets',
        'blockTypeUids' => [$context['type']->uid],
    ]];
    syncVizyPickerGroupsOnOwner($context['owner'], $context['field']);
    $context['owner']->setFieldValue($context['field']->handle, $document);

    expect(Craft::$app->getElements()->saveElement($context['owner'], false))->toBeTrue();
    $result = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
    $batch = \verbb\vizy\records\AssetUploadBatch::findOne($result['batchId']);
    $work = json_decode($batch->workJson, true, 512, JSON_THROW_ON_ERROR);

    expect($result['status'])->toBe('complete')
        ->and($work)->toHaveCount(1)
        ->and($work[0]['sources'])->toHaveCount(1)
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeFalse();
});

it('fails conflicting destinations closed without dropping either reference', function() {
    $fieldA = AssetSpikeFixture::assetsField('conflict-a/{id}');
    $fieldB = AssetSpikeFixture::assetsField('conflict-b/{id}');
    foreach ([$fieldA, $fieldB] as $assetField) {
        CustomFieldBehavior::$fieldHandles[$assetField->handle] = true;
    }
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $layout->setTabs([new FieldLayoutTab([
        'layout' => $layout,
        'name' => 'Conflicts',
        'elements' => array_map(static fn($assetField) => [
            'type' => CustomField::class,
            'fieldUid' => $assetField->uid,
        ], [$fieldA, $fieldB]),
    ])]);
    $type = new BlockType([
        'uid' => StringHelper::UUID(),
        'name' => 'Asset conflict',
        'handle' => 'assetConflict' . StringHelper::randomString(5),
    ]);
    $type->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    $type = Vizy::$plugin->getBlockTypes()->getBlockTypeByUid($type->uid);
    $placements = $type->getFieldLayout()->getCustomFieldElements();
    $owner = VizyFixtureFactory::entry('Asset conflict owner');
    $vizyField = VizyFixtureFactory::vizyField();
    $vizyField->blockTypePickerGroups = [['name' => 'Assets', 'blockTypeUids' => [$type->uid]]];
    expect(Craft::$app->getFields()->saveField($vizyField, false))->toBeTrue();
    syncVizyPickerGroupsOnOwner($owner, $vizyField);
    $temp = AssetSpikeFixture::createTempAsset('conflict.txt', 'conflict');
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'vizyBlock',
            'attrs' => [
                'blockUid' => 'conflicting-destination-block',
                'blockTypeUid' => $type->uid,
                'enabled' => true,
                'fieldSlots' => [
                    $placements[0]->uid => [$temp->id],
                    $placements[1]->uid => [$temp->id],
                ],
            ],
        ]],
    ], $owner, $vizyField);
    $owner->setFieldValue($vizyField->handle, $document);

    try {
        Craft::$app->getElements()->saveElement($owner, false);
        $thrown = null;
    } catch (AssetFinalizationException $exception) {
        $thrown = $exception;
    }
    $result = Vizy::$plugin->getAssetUploads()->resultForOwner($owner, $vizyField);
    $persisted = Craft::$app->getElements()->getElementById($owner->id, $owner::class, $owner->siteId)
        ->getFieldValue($vizyField->handle)
        ->findBlock('conflicting-destination-block');

    expect($thrown)->toBeInstanceOf(AssetFinalizationException::class)
        ->and($result['status'])->toBe('failed')
        ->and(implode(' ', $result['errors']))->toContain('conflicting destination policies')
        ->and($persisted->rawFieldValue($placements[0]->uid))->toBe([$temp->id])
        ->and($persisted->rawFieldValue($placements[1]->uid))->toBe([$temp->id])
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeTrue();
});

it('discards registered Asset work when the outer transaction rolls back', function() {
    $context = assetUploadTestContext('Rollback');
    $temp = AssetSpikeFixture::createTempAsset('rollback.txt', 'rollback');
    $document = assetPlacementDocument($context, (int)$temp->id, 'rollback-block');
    $before = (int)\verbb\vizy\records\AssetUploadBatch::find()->count();

    $transaction = Craft::$app->getDb()->beginTransaction();
    Vizy::$plugin->getAssetUploads()->defer($context['owner'], $context['field'], $document);
    $transaction->rollBack();

    $reloaded = Craft::$app->getAssets()->getAssetById($temp->id);
    expect(AssetSpikeFixture::isTempAsset($reloaded))->toBeTrue()
        ->and(\verbb\vizy\records\AssetUploadBatch::find()->count())->toBe($before)
        ->and(Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']))->toBeNull();
});

it('moves files only after the real outer owner transaction commits', function() {
    $context = assetUploadTestContext('OuterCommit');
    $temp = AssetSpikeFixture::createTempAsset('outer-commit.txt', 'commit');
    $document = assetPlacementDocument($context, (int)$temp->id, 'outer-commit-block');
    $context['field']->blockTypePickerGroups = [[
        'name' => 'Assets',
        'blockTypeUids' => [$context['type']->uid],
    ]];
    syncVizyPickerGroupsOnOwner($context['owner'], $context['field']);
    $context['owner']->setFieldValue($context['field']->handle, $document);

    $transaction = Craft::$app->getDb()->beginTransaction();
    expect(Craft::$app->getElements()->saveElement($context['owner'], false))->toBeTrue();
    $pending = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
    expect(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeTrue()
        ->and($pending['status'])->toBe('pending')
        ->and($pending['batchId'])->toBeNull()
        ->and($pending['deferredReason'])->toBe('awaitingOwnerTransactionCommit');
    $transaction->commit();

    $result = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
    expect($result['status'])->toBe('complete')
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeFalse();
});

it('performs no move or batch write when real owner validation fails', function() {
    $context = assetUploadTestContext('ValidationFailure');
    $allowed = $context['field']->blockTypePickerGroups;
    // Force a root Block Type policy failure: empty allowed list on the layout
    // field copy used during Entry validation.
    $context['field']->blockTypePickerGroups = [];
    syncVizyPickerGroupsOnOwner($context['owner'], $context['field']);
    $temp = AssetSpikeFixture::createTempAsset('validation-failure.txt', 'invalid');
    $document = assetPlacementDocument($context, (int)$temp->id, 'invalid-block');
    $context['owner']->setFieldValue($context['field']->handle, $document);
    $before = (int)\verbb\vizy\records\AssetUploadBatch::find()->count();

    expect(Craft::$app->getElements()->saveElement($context['owner'], true, false))->toBeFalse()
        ->and($context['owner']->hasErrors($context['field']->handle))->toBeTrue()
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeTrue()
        ->and(\verbb\vizy\records\AssetUploadBatch::find()->count())->toBe($before);

    // Restore shared field/layout copies so later suite tests are not poisoned.
    $context['field']->blockTypePickerGroups = $allowed;
    syncVizyPickerGroupsOnOwner($context['owner'], $context['field']);
})->group('slow');

it('reports draft work as pending and revisions as explicitly non-finalizable', function() {
    $context = assetUploadTestContext('Derivatives');
    $temp = AssetSpikeFixture::createTempAsset('derivative.txt', 'derivative');

    $draft = clone $context['owner'];
    $draft->draftId = 987654;
    $draftContext = [...$context, 'owner' => $draft];
    $draftResult = Vizy::$plugin->getAssetUploads()->finalizeDocument(
        assetPlacementDocument($draftContext, (int)$temp->id, 'draft-block')
    );

    $revision = clone $context['owner'];
    $revision->revisionId = 987655;
    $revisionContext = [...$context, 'owner' => $revision];
    $revisionResult = Vizy::$plugin->getAssetUploads()->finalizeDocument(
        assetPlacementDocument($revisionContext, (int)$temp->id, 'revision-block')
    );

    expect($draftResult['status'])->toBe('pending')
        ->and($draftResult['batchId'])->toBeInt()
        ->and($draftResult['deferredReason'])->toBe('draftDeferredUntilCanonicalPublish')
        ->and($revisionResult['status'])->toBe('nonFinalizable')
        ->and($revisionResult['deferredReason'])->toBe('revisionAssetsNeverFinalize')
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeTrue();

    $bootstrapStatus = Vizy::$plugin->getEditorAcknowledgements()->initialFinalization(
        assetPlacementDocument($draftContext, (int)$temp->id, 'draft-block'),
        'deferred-draft-editor',
    );
    expect($bootstrapStatus['finalizationStatus'])->toBe('pending')
        ->and($bootstrapStatus['finalizationDeferredReason'])->toBe('draftDeferredUntilCanonicalPublish')
        ->and($bootstrapStatus['retryToken'])->toBeNull();
});

it('does not defer drafts that only reference existing Assets in an allowed location', function(bool $restricted, bool $inAllowedFolder) {
    $context = assetUploadTestContext('ExistingDraft');
    $asset = AssetSpikeFixture::createTempAsset('existing-draft.txt', 'existing draft');
    $volume = AssetSpikeFixture::volume();
    $folder = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id);
    $draft = clone $context['owner'];
    $draft->draftId = 987656;
    if ($restricted) {
        $field = $context['type']->getFieldLayout()->getCustomFieldElements()[0]->getField();
        $field->restrictLocation = true;
        $field->restrictedLocationSource = 'volume:' . $volume->uid;
        $field->restrictedLocationSubpath = 'existing-draft/{id}';
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        if ($inAllowedFolder) {
            $folder = Craft::$app->getAssets()->getFolderById($field->resolveDynamicPathToFolderId($draft));
        }
    }
    expect(Craft::$app->getAssets()->moveAsset($asset, $folder))->toBeTrue();
    $batchCount = (int)(new \craft\db\Query())->from(\verbb\vizy\db\Table::ASSET_UPLOAD_BATCHES)->count();

    $result = Vizy::$plugin->getAssetUploads()->finalizeDocument(
        assetPlacementDocument([...$context, 'owner' => $draft], (int)$asset->id, 'existing-draft-block')
    );
    $newBatches = (int)(new \craft\db\Query())->from(\verbb\vizy\db\Table::ASSET_UPLOAD_BATCHES)->count() - $batchCount;

    if ($inAllowedFolder) {
        expect($result['status'])->toBe('complete')
            ->and($result['batchId'])->toBeNull()
            ->and($result['deferredReason'])->toBeNull()
            ->and($newBatches)->toBe(0);
    } else {
        expect($result['status'])->toBe('pending')
            ->and($result['deferredReason'])->toBe('draftDeferredUntilCanonicalPublish')
            ->and($newBatches)->toBe(1);
    }
    expect(Craft::$app->getAssets()->getAssetById($asset->id)->folderId)->toBe($folder->id);
})->with([
    'unrestricted' => [false, true],
    'restricted in allowed folder' => [true, true],
    'restricted outside allowed folder' => [true, false],
]);

it('fails semantic Image finalization closed and ignores malicious JSON destinations', function() {
    $context = assetUploadTestContext('Semantic');
    $temp = AssetSpikeFixture::createTempAsset('semantic.txt', 'semantic');
    $maliciousVolumeUid = StringHelper::UUID();
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'image',
            'attrs' => [
                'assetUid' => $temp->uid,
                'destinationPolicy' => [
                    'volumeUid' => $maliciousVolumeUid,
                    'subpath' => '../../attacker-controlled',
                ],
            ],
        ]],
    ], $context['owner'], $context['field']);
    $context['owner']->setFieldValue($context['field']->handle, $document);

    try {
        Craft::$app->getElements()->saveElement($context['owner'], false);
        $thrown = null;
    } catch (AssetFinalizationException $exception) {
        $thrown = $exception;
    }

    $result = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
    expect($thrown)->toBeInstanceOf(AssetFinalizationException::class)
        ->and($result['status'])->toBe('failed')
        ->and(implode(' ', $result['errors']))->toContain('semanticImagePolicyPending')
        ->and(implode(' ', $result['errors']))->not->toContain($maliciousVolumeUid)
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeTrue();
});

it('rejects stale retries when the trusted destination policy changes', function() {
    $context = assetUploadTestContext('Stale');
    $temp = AssetSpikeFixture::createTempAsset('stale.txt', 'stale');
    $globalField = Craft::$app->getFields()->getFieldByUid($context['assetField']->uid);
    $layoutField = $context['type']->getFieldLayout()->getCustomFieldElements()[0]->getField();
    $validSource = $globalField->defaultUploadLocationSource;
    $globalField->defaultUploadLocationSource = 'volume:' . StringHelper::UUID();
    $layoutField->defaultUploadLocationSource = $globalField->defaultUploadLocationSource;
    expect(Craft::$app->getFields()->saveField($globalField, false))->toBeTrue();

    $document = assetPlacementDocument($context, (int)$temp->id, 'stale-block');
    $context['owner']->setFieldValue($context['field']->handle, $document);
    try {
        Craft::$app->getElements()->saveElement($context['owner'], false);
    } catch (AssetFinalizationException) {
    }
    $failed = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
    expect($failed['status'])->toBe('failed');

    $globalField->defaultUploadLocationSource = $validSource;
    $layoutField->defaultUploadLocationSource = $validSource;
    expect(Craft::$app->getFields()->saveField($globalField, false))->toBeTrue();
    $retry = Vizy::$plugin->getAssetUploads()->retryBatch($failed['batchId']);

    expect($retry['status'])->toBe('failed')
        ->and(implode(' ', $retry['errors']))->toContain('staleSnapshot')
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeTrue();
});

it('records a mid-batch move failure and resumes without duplicate or lost references', function() {
    $context = assetUploadTestContext('MidBatch');
    $first = AssetSpikeFixture::createTempAsset('mid-batch-first.txt', 'first');
    $second = AssetSpikeFixture::createTempAsset('mid-batch-second.txt', 'second');
    $array = assetPlacementDocument($context, (int)$first->id, 'mid-batch-block')->toArray();
    $array['content'][0]['attrs']['fieldSlots'][$context['placementUid']] = [$first->id, $second->id];
    $document = (new DocumentParser())->parse($array, $context['owner'], $context['field']);
    $context['field']->blockTypePickerGroups = [[
        'name' => 'Assets',
        'blockTypeUids' => [$context['type']->uid],
    ]];
    syncVizyPickerGroupsOnOwner($context['owner'], $context['field']);
    $context['owner']->setFieldValue($context['field']->handle, $document);

    $moves = 0;
    Vizy::$plugin->getAssetUploads()->setMoveAssetHandlerForTesting(
        function($asset, $folder) use (&$moves): bool {
            $moves++;
            if ($moves === 2) {
                throw new RuntimeException('injected second Asset move failure');
            }
            return Craft::$app->getAssets()->moveAsset($asset, $folder);
        },
    );
    try {
        Craft::$app->getElements()->saveElement($context['owner'], false);
    } catch (AssetFinalizationException) {
    } finally {
        Vizy::$plugin->getAssetUploads()->setMoveAssetHandlerForTesting(null);
    }
    $failed = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
    $persisted = Craft::$app->getElements()
        ->getElementById($context['owner']->id, $context['owner']::class, $context['owner']->siteId)
        ->getFieldValue($context['field']->handle)
        ->findBlock('mid-batch-block');

    expect($failed['status'])->toBe('failed')
        ->and($failed['attempts'])->toBe(1)
        ->and(implode(' ', $failed['errors']))->toContain('injected second Asset move failure')
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($first->id)))->toBeFalse()
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($second->id)))->toBeTrue()
        ->and($persisted->rawFieldValue($context['placementUid']))->toBe([$first->id, $second->id]);

    $complete = Vizy::$plugin->getAssetUploads()->retryBatch($failed['batchId']);
    expect($complete['status'])->toBe('complete')
        ->and($complete['attempts'])->toBe(2)
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($first->id)))->toBeFalse()
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($second->id)))->toBeFalse();
});

it('converges equivalent registrations on one durable batch', function() {
    $context = assetUploadTestContext('Concurrent');
    $temp = AssetSpikeFixture::createTempAsset('equivalent-registration.txt', 'same');
    $document = assetPlacementDocument($context, (int)$temp->id, 'equivalent-registration-block');
    $before = (int)\verbb\vizy\records\AssetUploadBatch::find()->count();
    $context['field']->blockTypePickerGroups = [[
        'name' => 'Assets',
        'blockTypeUids' => [$context['type']->uid],
    ]];
    syncVizyPickerGroupsOnOwner($context['owner'], $context['field']);
    $context['owner']->setFieldValue($context['field']->handle, $document);

    $transaction = Craft::$app->getDb()->beginTransaction();
    expect(Craft::$app->getElements()->saveElement($context['owner'], false))->toBeTrue();
    Vizy::$plugin->getAssetUploads()->defer($context['owner'], $context['field'], $document);
    $transaction->commit();

    $result = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
    expect($result['status'])->toBe('complete')
        ->and(\verbb\vizy\records\AssetUploadBatch::find()->count())->toBe($before + 1)
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeFalse();
});

it('finalizes after a new owner gains identity and when a named draft is published', function() {
    $context = assetUploadTestContext('Publish');
    $section = VizyFixtureFactory::section();
    $entryType = Craft::$app->getEntries()->getEntryTypesBySectionId($section->id)[0];
    $site = Craft::$app->getSites()->getPrimarySite();
    $newOwner = new \craft\elements\Entry([
        'sectionId' => $section->id,
        'typeId' => $entryType->id,
        'siteId' => $site->id,
        'title' => 'New Asset owner',
        'slug' => 'new-asset-owner-' . StringHelper::randomString(6),
        'enabled' => true,
    ]);
    syncVizyPickerGroupsOnOwner($newOwner, $context['field']);
    $newTemp = AssetSpikeFixture::createTempAsset('new-owner.txt', 'new');
    $newContext = [...$context, 'owner' => $newOwner];
    $newOwner->setFieldValue(
        $context['field']->handle,
        assetPlacementDocument($newContext, (int)$newTemp->id, 'new-owner-block'),
    );
    expect(Craft::$app->getElements()->saveElement($newOwner, false))->toBeTrue()
        ->and($newOwner->id)->toBeGreaterThan(0)
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($newTemp->id)))->toBeFalse();
    $newOwner = Craft::$app->getElements()->getElementById($newOwner->id, $newOwner::class, $newOwner->siteId);

    $draftBase = VizyFixtureFactory::entry('Asset draft base');
    syncVizyPickerGroupsOnOwner($draftBase, $context['field']);
    $draftTemp = AssetSpikeFixture::createTempAsset('named-draft.txt', 'draft');
    $draft = Craft::$app->getDrafts()->createDraft(
        $draftBase,
        AssetSpikeFixture::ensureAdminUser()->id,
        'Asset named draft',
    );
    syncVizyPickerGroupsOnOwner($draft, $context['field']);
    $draftContext = [...$context, 'owner' => $draft];
    $draft->setFieldValue(
        $context['field']->handle,
        assetPlacementDocument($draftContext, (int)$draftTemp->id, 'draft-publish-block'),
    );
    expect(Craft::$app->getElements()->saveElement($draft, false, false))->toBeTrue();
    $draftResult = Vizy::$plugin->getAssetUploads()->resultForOwner($draft, $context['field']);
    expect($draftResult['status'])->toBe('pending')
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($draftTemp->id)))->toBeTrue();

    $published = Craft::$app->getDrafts()->applyDraft($draft);
    $publishedResult = Vizy::$plugin->getAssetUploads()->resultForOwner($published, $context['field']);
    expect($publishedResult['status'])->toBe('complete')
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($draftTemp->id)))->toBeFalse();
});

it('fails distinct multisite destination contexts before moving a shared Asset', function() {
    $context = assetUploadTestContext('MultisiteConflict');
    [$siteA, $siteB] = VizyFixtureFactory::ensureSites(2);
    $assetField = Craft::$app->getFields()->getFieldByUid($context['assetField']->uid);
    $assetField->defaultUploadLocationSubpath = '{site.handle}/{id}';
    expect(Craft::$app->getFields()->saveField($assetField, false))->toBeTrue();
    $context['type']->getFieldLayout()->getCustomFieldElements()[0]->getField()
        ->defaultUploadLocationSubpath = '{site.handle}/{id}';

    $ownerA = $context['owner'];
    $ownerA->siteId = $siteA->id;
    $ownerB = clone $ownerA;
    $ownerB->siteId = $siteB->id;
    $temp = AssetSpikeFixture::createTempAsset('multisite-conflict.txt', 'conflict');
    $documentA = assetPlacementDocument([...$context, 'owner' => $ownerA], (int)$temp->id, 'multisite-conflict-block');
    $documentB = assetPlacementDocument([...$context, 'owner' => $ownerB], (int)$temp->id, 'multisite-conflict-block');

    $transaction = Craft::$app->getDb()->beginTransaction();
    Vizy::$plugin->getAssetUploads()->defer($ownerA, $context['field'], $documentA);
    Vizy::$plugin->getAssetUploads()->defer($ownerB, $context['field'], $documentB);
    try {
        $transaction->commit();
    } catch (AssetFinalizationException) {
    }

    $resultA = Vizy::$plugin->getAssetUploads()->resultForOwner($ownerA, $context['field']);
    $resultB = Vizy::$plugin->getAssetUploads()->resultForOwner($ownerB, $context['field']);
    expect($resultA['status'])->toBe('failed')
        ->and($resultB['status'])->toBe('failed')
        ->and(implode(' ', $resultA['errors']))->toContain('conflicting multisite destination contexts')
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeTrue();
});

it('enforces real actor volume permission before resolving or moving the trusted path', function() {
    $context = assetUploadTestContext('RestrictedActor');
    $temp = AssetSpikeFixture::createTempAsset('restricted-actor.txt', 'restricted');
    $admin = AssetSpikeFixture::ensureAdminUser();
    $actor = assetUploadTestActor(AssetSpikeFixture::volume(), false);
    // Isolate destination permission: this user is allowed to access the source upload.
    $temp->uploaderId = $actor->id;
    expect(Craft::$app->getElements()->saveElement($temp))->toBeTrue();
    Craft::$app->getUser()->setIdentity($actor);

    $context['field']->blockTypePickerGroups = [[
        'name' => 'Assets',
        'blockTypeUids' => [$context['type']->uid],
    ]];
    syncVizyPickerGroupsOnOwner($context['owner'], $context['field']);
    $context['owner']->setFieldValue(
        $context['field']->handle,
        assetPlacementDocument($context, (int)$temp->id, 'restricted-actor-block'),
    );
    try {
        Craft::$app->getElements()->saveElement($context['owner'], false);
    } catch (AssetFinalizationException) {
    } finally {
        Craft::$app->getUser()->setIdentity($admin);
    }

    $result = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
    expect($actor->can('saveAssets:' . AssetSpikeFixture::volume()->uid))->toBeFalse()
        ->and($result['status'])->toBe('failed')
        ->and(implode(' ', $result['errors']))->toContain('cannot save Assets')
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($temp->id)))->toBeTrue();
})->group('slow');

it('does not require upload permission to retain an existing Asset in an allowed location', function(bool $restricted) {
    $context = assetUploadTestContext('ReadOnlyReference');
    $asset = AssetSpikeFixture::createTempAsset('existing-reference.txt', 'existing reference');
    $admin = AssetSpikeFixture::ensureAdminUser();
    $volume = AssetSpikeFixture::volume();
    $folder = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id);
    if ($restricted) {
        $field = $context['type']->getFieldLayout()->getCustomFieldElements()[0]->getField();
        $field->restrictLocation = true;
        $field->restrictedLocationSource = 'volume:' . $volume->uid;
        $field->restrictedLocationSubpath = 'retained/{id}';
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        $folder = Craft::$app->getAssets()->getFolderById($field->resolveDynamicPathToFolderId($context['owner']));
    }
    expect(Craft::$app->getAssets()->moveAsset($asset, $folder))->toBeTrue();
    $actor = assetUploadTestActor($volume, false);
    Craft::$app->getUser()->setIdentity($actor);

    try {
        expect(Craft::$app->getElements()->canView($asset, $actor))->toBeTrue()
            ->and($actor->can("saveAssets:$volume->uid"))->toBeFalse();
        $context['owner']->setFieldValue($context['field']->handle, assetPlacementDocument($context, (int)$asset->id, 'existing-reference'));
        expect(Craft::$app->getElements()->saveElement($context['owner'], false))->toBeTrue();
        $result = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
        expect($result['status'])->toBe('complete')
            ->and(Craft::$app->getAssets()->getAssetById($asset->id)->folderId)->toBe($folder->id);
    } finally {
        Craft::$app->getUser()->setIdentity($admin);
    }
})->with(['unrestricted' => [false], 'restricted' => [true]]);

it('checks temporary Asset ownership as well as destination upload permission', function(bool $ownUpload) {
    $context = assetUploadTestContext('PeerTemporary');
    $asset = AssetSpikeFixture::createTempAsset('peer-temporary.txt', 'private upload');
    $admin = AssetSpikeFixture::ensureAdminUser();
    $asset->uploaderId = $admin->id;
    expect(Craft::$app->getElements()->saveElement($asset))->toBeTrue();
    $originalFolderId = $asset->folderId;
    $volume = AssetSpikeFixture::volume();
    $actor = assetUploadTestActor($volume, true);
    if ($ownUpload) {
        $asset->uploaderId = $actor->id;
        expect(Craft::$app->getElements()->saveElement($asset))->toBeTrue();
    }
    Craft::$app->getUser()->setIdentity($actor);

    try {
        expect(Craft::$app->getElements()->canView($asset, $actor))->toBe($ownUpload)
            ->and($actor->can("saveAssets:$volume->uid"))->toBeTrue();
        $context['owner']->setFieldValue($context['field']->handle, assetPlacementDocument($context, (int)$asset->id, 'peer-temporary'));
        try {
            Craft::$app->getElements()->saveElement($context['owner'], false);
        } catch (AssetFinalizationException) {
        }
        $result = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
        $reloaded = Craft::$app->getAssets()->getAssetById($asset->id);
        expect($result['status'])->toBe($ownUpload ? 'complete' : 'failed')
            ->and(AssetSpikeFixture::isTempAsset($reloaded))->toBe(!$ownUpload);
        if (!$ownUpload) {
            expect($reloaded->folderId)->toBe($originalFolderId);
        } else {
            expect($reloaded->getFs()->read($reloaded->getPath()))->toBe('private upload');
        }
    } finally {
        Craft::$app->getUser()->setIdentity($admin);
    }
})->with(['own upload' => [true], 'another users upload' => [false]]);

it('requires source Asset permission before enforcing a restricted destination', function() {
    $context = assetUploadTestContext('PeerRestricted');
    $asset = AssetSpikeFixture::createTempAsset('peer-restricted.txt', 'peer content');
    $admin = AssetSpikeFixture::ensureAdminUser();
    $volume = AssetSpikeFixture::volume();
    $folder = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id);
    $asset->uploaderId = $admin->id;
    expect(Craft::$app->getAssets()->moveAsset($asset, $folder))->toBeTrue();
    $field = $context['type']->getFieldLayout()->getCustomFieldElements()[0]->getField();
    $field->restrictLocation = true;
    $field->restrictedLocationSource = 'volume:' . $volume->uid;
    $field->restrictedLocationSubpath = 'restricted/{id}';
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $actor = assetUploadTestActor($volume, true);
    Craft::$app->getUser()->setIdentity($actor);

    try {
        expect(Craft::$app->getElements()->canView($asset, $actor))->toBeTrue()
            ->and(Craft::$app->getElements()->canSave($asset, $actor))->toBeFalse();
        $context['owner']->setFieldValue($context['field']->handle, assetPlacementDocument($context, (int)$asset->id, 'peer-restricted'));
        try {
            Craft::$app->getElements()->saveElement($context['owner'], false);
        } catch (AssetFinalizationException) {
        }
        $result = Vizy::$plugin->getAssetUploads()->resultForOwner($context['owner'], $context['field']);
        expect($result['status'])->toBe('failed')
            ->and(implode(' ', $result['errors']))->toContain('source volume')
            ->and(Craft::$app->getAssets()->getAssetById($asset->id)->folderId)->toBe($folder->id);

        // A permission change permits retry of the same snapshot, preserving the file.
        Craft::$app->getUser()->setIdentity($admin);
        $retry = Vizy::$plugin->getAssetUploads()->retryBatch($result['batchId']);
        $reloaded = Craft::$app->getAssets()->getAssetById($asset->id);
        expect($retry['status'])->toBe('complete')
            ->and($reloaded->folderPath)->toBe('restricted/' . $context['owner']->id . '/')
            ->and($reloaded->getFs()->read($reloaded->getPath()))->toBe('peer content');
    } finally {
        Craft::$app->getUser()->setIdentity($admin);
    }
});

function assetUploadTestActor(\craft\models\Volume $volume, bool $canUpload): \craft\elements\User
{
    Craft::$app->setEdition(CmsEdition::Pro);
    $suffix = StringHelper::randomString(8);
    $actor = new \craft\elements\User([
        'username' => 'assetAudit' . $suffix,
        'email' => 'assetAudit' . $suffix . '@example.test',
        'admin' => false,
        'active' => true,
        'pending' => false,
    ]);
    $actor->newPassword = 'Password1!';
    expect(Craft::$app->getElements()->saveElement($actor))->toBeTrue();
    $permissions = ['accessCp', "viewAssets:$volume->uid", "viewPeerAssets:$volume->uid"];
    foreach (Craft::$app->getSites()->getAllSites() as $site) {
        $permissions[] = "editSite:$site->uid";
    }
    if ($canUpload) {
        $permissions[] = "saveAssets:$volume->uid";
    }
    Craft::$app->getUserPermissions()->saveUserPermissions($actor->id, $permissions);
    return $actor;
}

/**
 * A non-admin user who can edit the shared test section's entries and drafts, with
 * Asset access to the given volume. None of these users can view another user's
 * temporary uploads, which Craft only allows for admins.
 */
function draftUploadActor(\craft\models\Volume $volume, bool $canUpload = true): \craft\elements\User
{
    Craft::$app->setEdition(CmsEdition::Pro);
    $suffix = StringHelper::randomString(8);
    $actor = new \craft\elements\User([
        'username' => 'draftUpload' . $suffix,
        'email' => 'draftUpload' . $suffix . '@example.test',
        'admin' => false,
        'active' => true,
        'pending' => false,
    ]);
    $actor->newPassword = 'Password1!';
    expect(Craft::$app->getElements()->saveElement($actor))->toBeTrue();

    // Craft only saves permissions it has registered, and earlier tests can add sites.
    $permissions = Craft::$app->getUserPermissions();

    foreach (['_allPermissions', '_allPermissionNames'] as $property) {
        (new ReflectionProperty($permissions, $property))->setValue($permissions, null);
    }

    $section = VizyFixtureFactory::section();
    $names = [
        'accessCp',
        "viewAssets:$volume->uid",
        "viewPeerAssets:$volume->uid",
        "viewEntries:$section->uid",
        "createEntries:$section->uid",
        "saveEntries:$section->uid",
        "viewPeerEntries:$section->uid",
        "savePeerEntries:$section->uid",
        "viewPeerEntryDrafts:$section->uid",
        "savePeerEntryDrafts:$section->uid",
        ...array_map(static fn($site) => "editSite:$site->uid", Craft::$app->getSites()->getAllSites()),
    ];

    if ($canUpload) {
        $names[] = "saveAssets:$volume->uid";
    }

    $permissions->saveUserPermissions($actor->id, $names);

    return \craft\elements\User::find()->id($actor->id)->one();
}

/** A temporary upload in the shared spike volume that Craft attributes to the given user. */
function draftUploadTempAsset(string $name, \craft\elements\User $uploader): \craft\elements\Asset
{
    $asset = AssetSpikeFixture::createTempAsset($name, 'upload by ' . $uploader->username);
    $asset->uploaderId = $uploader->id;
    expect(Craft::$app->getElements()->saveElement($asset))->toBeTrue();

    return Craft::$app->getAssets()->getAssetById($asset->id);
}

/**
 * Runs a step as the given user (or no user) the way each entry point does: a control
 * panel web request, a console command, or a Craft MCP tool call.
 */
function draftUploadAs(string $channel, ?\craft\elements\User $user, callable $step): mixed
{
    try {
        if ($channel === 'control panel') {
            return \Tests\Support\WebControllerHarness::withWebRequest([], 'elements/save', static function() use ($user, $step) {
                Craft::$app->getUser()->setIdentity($user);

                return $step();
            }, false);
        }

        Craft::$app->getUser()->setIdentity($user);

        if ($channel !== 'MCP') {
            return $step();
        }

        $controller = Craft::$app->controller;
        Craft::$app->controller = new \craft\controllers\McpController('mcp', Craft::$app);

        try {
            return $step();
        } finally {
            Craft::$app->controller = $controller;
        }
    } finally {
        AssetSpikeFixture::ensureAdminUser();
    }
}

/** Saves a draft of the owner holding the Asset in a Block, as the given user. */
function draftUploadSaveDraft(string $channel, array $context, \craft\elements\Entry $canonical, ?\craft\elements\User $author, int $assetId): \craft\elements\Entry
{
    $draft = Craft::$app->getDrafts()->createDraft(
        $canonical,
        $author?->id ?? AssetSpikeFixture::ensureAdminUser()->id,
        'Upload draft ' . StringHelper::randomString(4),
    );
    syncVizyPickerGroupsOnOwner($draft, $context['field']);
    $document = assetPlacementDocument([...$context, 'owner' => $draft], $assetId, 'draft-upload-' . StringHelper::randomString(6));

    draftUploadAs($channel, $author, static function() use ($channel, $context, $draft, $document, $author) {
        if ($channel === 'MCP') {
            Craft::$app->get('mcp')->getElementAdapterRegistry()->find('entries')
                ->update($draft, [], [$context['field']->handle => $document->toArray()], $author);

            return;
        }

        $draft->setFieldValue($context['field']->handle, $document);

        try {
            expect(Craft::$app->getElements()->saveElement($draft, false, false))->toBeTrue(json_encode($draft->getErrors()));
        } catch (AssetFinalizationException) {
        }
    });

    return \craft\elements\Entry::find()->id($draft->id)->drafts()->provisionalDrafts(null)->siteId($draft->siteId)->status(null)->one();
}

/** Applies the draft as the given user and returns the upload result for the canonical owner. */
function draftUploadApply(string $channel, array $context, \craft\elements\Entry $draft, ?\craft\elements\User $publisher): array
{
    $canonicalId = $draft->getCanonicalId();

    draftUploadAs($channel, $publisher, static function() use ($channel, $draft) {
        try {
            if ($channel === 'MCP') {
                (new \craft\mcp\CapabilityContainer())->get(\craft\mcp\capabilities\Drafts::class)
                    ->apply(\craft\elements\Entry::class, $draft->id, siteId: $draft->siteId);
            } else {
                Craft::$app->getDrafts()->applyDraft($draft);
            }
        } catch (AssetFinalizationException) {
            // Console requests report failed uploads after the publish commits.
        }
    });

    $canonical = \craft\elements\Entry::find()->id($canonicalId)->siteId($draft->siteId)->status(null)->one();

    return Vizy::$plugin->getAssetUploads()->resultForOwner($canonical, $context['field'])
        ?? ['status' => 'none', 'errors' => []];
}

function draftUploadSkipWithoutMcp(string $channel): void
{
    if ($channel === 'MCP' && !class_exists(\craft\mcp\capabilities\Drafts::class)) {
        test()->markTestSkipped('Craft’s MCP tools need Craft 5.12 or later.');
    }
}

it('finalizes the draft author’s own temporary upload when another user applies the draft', function(string $channel) {
    draftUploadSkipWithoutMcp($channel);
    $context = assetUploadTestContext('PeerPublish');
    $volume = AssetSpikeFixture::volume();
    $author = draftUploadActor($volume);
    $publisher = draftUploadActor($volume);
    $upload = draftUploadTempAsset('peer-publish.txt', $author);

    expect(Craft::$app->getElements()->canView($upload, $author))->toBeTrue()
        ->and(Craft::$app->getElements()->canView($upload, $publisher))->toBeFalse();

    $draft = draftUploadSaveDraft($channel, $context, $context['owner'], $author, (int)$upload->id);
    $draftResult = Vizy::$plugin->getAssetUploads()->statusForOwner($draft, $context['field']);
    expect($draftResult[0]['status'] ?? null)->toBe('pending');

    $result = draftUploadApply($channel, $context, $draft, $publisher);
    $reloaded = Craft::$app->getAssets()->getAssetById($upload->id);

    expect($result['status'])->toBe('complete', implode("\n", $result['errors']))
        ->and(AssetSpikeFixture::isTempAsset($reloaded))->toBeFalse()
        ->and($reloaded->folderPath)->toBe($context['owner']->id . '/')
        ->and($reloaded->getFs()->read($reloaded->getPath()))->toBe('upload by ' . $author->username);
})->with(['control panel', 'console', 'MCP']);

it('still refuses another user’s temporary upload placed in a draft', function(string $channel, string $publishedBy) {
    draftUploadSkipWithoutMcp($channel);
    $context = assetUploadTestContext('PeerClaim');
    $volume = AssetSpikeFixture::volume();
    $uploader = draftUploadActor($volume);
    $claimant = draftUploadActor($volume);
    $publisher = draftUploadActor($volume);
    $upload = draftUploadTempAsset('peer-claim.txt', $uploader);
    $originalFolderId = $upload->folderId;

    expect(Craft::$app->getElements()->canView($upload, $claimant))->toBeFalse();

    $draft = draftUploadSaveDraft($channel, $context, $context['owner'], $claimant, (int)$upload->id);
    $result = draftUploadApply($channel, $context, $draft, $publishedBy === 'claimant' ? $claimant : $publisher);
    $reloaded = Craft::$app->getAssets()->getAssetById($upload->id);

    expect($result['status'])->toBe('failed')
        ->and(implode(' ', $result['errors']))->toContain('cannot access this temporary Asset')
        ->and(AssetSpikeFixture::isTempAsset($reloaded))->toBeTrue()
        ->and($reloaded->folderId)->toBe($originalFolderId);
})->with(['control panel', 'console', 'MCP'])->with(['claimant', 'another user']);

it('does not treat a draft saved without a user as checking its temporary uploads', function() {
    $context = assetUploadTestContext('NoUserDraft');
    $volume = AssetSpikeFixture::volume();
    $uploader = draftUploadActor($volume);
    $publisher = draftUploadActor($volume);
    $upload = draftUploadTempAsset('no-user-draft.txt', $uploader);

    $draft = draftUploadSaveDraft('console', $context, $context['owner'], null, (int)$upload->id);
    $result = draftUploadApply('control panel', $context, $draft, $publisher);

    expect($result['status'])->toBe('failed')
        ->and(implode(' ', $result['errors']))->toContain('cannot access this temporary Asset')
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($upload->id)))->toBeTrue();
});

it('still requires the publisher’s upload permission for a draft author’s upload, and keeps the check for retries', function() {
    $context = assetUploadTestContext('PeerPermission');
    $volume = AssetSpikeFixture::volume();
    $author = draftUploadActor($volume);
    $publisher = draftUploadActor($volume, false);
    $upload = draftUploadTempAsset('peer-permission.txt', $author);

    $draft = draftUploadSaveDraft('control panel', $context, $context['owner'], $author, (int)$upload->id);
    $result = draftUploadApply('control panel', $context, $draft, $publisher);

    expect($result['status'])->toBe('failed')
        ->and(implode(' ', $result['errors']))->toContain('cannot save Assets')
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($upload->id)))->toBeTrue();

    // Once the publisher can upload to the volume, retrying the publish's batch finishes it.
    $permissions = Craft::$app->getUserPermissions();
    $permissions->saveUserPermissions($publisher->id, [
        ...$permissions->getPermissionsByUserId($publisher->id),
        "saveAssets:$volume->uid",
    ]);
    $publisher = \craft\elements\User::find()->id($publisher->id)->one();
    $retry = draftUploadAs('control panel', $publisher, static fn() => Vizy::$plugin->getAssetUploads()->retryBatch($result['batchId']));

    expect($retry['status'])->toBe('complete', implode("\n", $retry['errors']))
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($upload->id)))->toBeFalse();
});

it('finalizes the draft author’s upload after another user edits and applies the draft', function() {
    $context = assetUploadTestContext('PeerEdit');
    $volume = AssetSpikeFixture::volume();
    $author = draftUploadActor($volume);
    $publisher = draftUploadActor($volume);
    $upload = draftUploadTempAsset('peer-edit.txt', $author);

    $draft = draftUploadSaveDraft('control panel', $context, $context['owner'], $author, (int)$upload->id);

    // The publisher adds a paragraph to the draft before applying it.
    $edited = $draft->getFieldValue($context['field']->handle)->toArray();
    $edited['content'][] = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Edited by the publisher']]];
    draftUploadAs('control panel', $publisher, static function() use ($draft, $context, $edited) {
        $draft->setFieldValue($context['field']->handle, (new DocumentParser())->parse($edited, $draft, $context['field']));
        expect(Craft::$app->getElements()->saveElement($draft, false, false))->toBeTrue(json_encode($draft->getErrors()));
    });
    $draft = \craft\elements\Entry::find()->id($draft->id)->drafts()->siteId($draft->siteId)->status(null)->one();
    expect(Vizy::$plugin->getAssetUploads()->statusForOwner($draft, $context['field']))->toHaveCount(2);

    $result = draftUploadApply('control panel', $context, $draft, $publisher);

    expect($result['status'])->toBe('complete', implode("\n", $result['errors']))
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($upload->id)))->toBeFalse();
});

it('finalizes the author’s upload when another user publishes their new entry draft', function() {
    $context = assetUploadTestContext('PeerUnpublished');
    $volume = AssetSpikeFixture::volume();
    $author = draftUploadActor($volume);
    $publisher = draftUploadActor($volume);
    $upload = draftUploadTempAsset('peer-unpublished.txt', $author);
    $section = VizyFixtureFactory::section();
    $entry = new \craft\elements\Entry([
        'sectionId' => $section->id,
        'typeId' => Craft::$app->getEntries()->getEntryTypesBySectionId($section->id)[0]->id,
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'title' => 'Unpublished upload owner',
        'slug' => 'unpublished-upload-' . StringHelper::randomString(6),
    ]);
    syncVizyPickerGroupsOnOwner($entry, $context['field']);

    $draft = draftUploadAs('control panel', $author, static function() use ($entry, $context, $upload, $author) {
        $entry->setFieldValue(
            $context['field']->handle,
            assetPlacementDocument([...$context, 'owner' => $entry], (int)$upload->id, 'unpublished-upload'),
        );
        expect(Craft::$app->getDrafts()->saveElementAsDraft($entry, $author->id, markAsSaved: true))->toBeTrue(json_encode($entry->getErrors()));

        return \craft\elements\Entry::find()->id($entry->id)->drafts()->siteId($entry->siteId)->status(null)->one();
    });
    expect($draft->getCanonicalId())->toBe($draft->id)
        ->and(AssetSpikeFixture::isTempAsset(Craft::$app->getAssets()->getAssetById($upload->id)))->toBeTrue();

    $result = draftUploadApply('control panel', $context, $draft, $publisher);
    $reloaded = Craft::$app->getAssets()->getAssetById($upload->id);

    expect($result['status'])->toBe('complete', implode("\n", $result['errors']))
        ->and(AssetSpikeFixture::isTempAsset($reloaded))->toBeFalse()
        ->and($reloaded->folderPath)->toBe($draft->id . '/');
});

/**
 * Queries Vizy's upload finalization runs for the owner, apart from its save: a canonical
 * owner's registration flushed at the outer commit, or a draft's finalization.
 */
function assetUploadBudgetQueries(array $context, \craft\elements\Entry $owner, VizyDocument $document): int
{
    return \Tests\Support\Performance\QueryProfiler::profile(static function() use ($context, $owner, $document) {
        if ($owner->getIsDraft()) {
            return Vizy::$plugin->getAssetUploads()->finalizeDocument($document);
        }

        $transaction = Craft::$app->getDb()->beginTransaction();
        Vizy::$plugin->getAssetUploads()->defer($owner, $context['field'], $document);
        $transaction->commit();

        return Vizy::$plugin->getAssetUploads()->resultForOwner($owner, $context['field']);
    })['queries'];
}

it('looks up the Assets in a document a fixed number of times, however many images and Block Assets it has', function() {
    $context = assetUploadTestContext('Budget');
    $root = Craft::$app->getAssets()->getRootFolderByVolumeId(AssetSpikeFixture::volume()->id);
    $assets = [];

    for ($i = 0; $i < 6; $i++) {
        $asset = AssetSpikeFixture::createTempAsset("budget-{$i}.txt", "budget {$i}");
        expect(Craft::$app->getAssets()->moveAsset($asset, $root))->toBeTrue();
        $assets[] = $asset;
    }

    // Existing Assets that can stay where they are, each referenced many times.
    $document = static function(\craft\elements\Entry $owner, int $images, int $blocks) use ($context, $assets): VizyDocument {
        $content = [];

        for ($i = 0; $i < $blocks; $i++) {
            $content[] = ['type' => 'vizyBlock', 'attrs' => [
                'blockUid' => "budget-block-{$i}",
                'blockTypeUid' => $context['type']->uid,
                'enabled' => true,
                'fieldSlots' => [$context['placementUid'] => [$assets[$i % count($assets)]->id]],
            ]];
        }

        for ($i = 0; $i < $images; $i++) {
            $content[] = ['type' => 'image', 'attrs' => ['assetUid' => $assets[$i % count($assets)]->uid]];
        }

        return (new DocumentParser())->parse([
            'type' => 'doc',
            'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => $content,
        ], $owner, $context['field']);
    };

    $owner = $context['owner'];
    $draft = clone $owner;
    $draft->draftId = 987658;
    [$siteA, $siteB] = VizyFixtureFactory::ensureSites(2);
    $otherSite = clone $owner;
    $otherSite->siteId = $owner->siteId === $siteA->id ? $siteB->id : $siteA->id;
    $batches = (int)\verbb\vizy\records\AssetUploadBatch::find()->count();

    $canonicalSmall = assetUploadBudgetQueries($context, $owner, $document($owner, 1, 1));
    $canonicalLarge = assetUploadBudgetQueries($context, $owner, $document($owner, 40, 20));
    $draftSmall = assetUploadBudgetQueries($context, $draft, $document($draft, 1, 1));
    $draftLarge = assetUploadBudgetQueries($context, $draft, $document($draft, 40, 20));

    // Two sites' registrations in one transaction share the lookups that don't depend on the site.
    $twoSites = \Tests\Support\Performance\QueryProfiler::profile(static function() use ($context, $owner, $otherSite, $document) {
        $transaction = Craft::$app->getDb()->beginTransaction();
        Vizy::$plugin->getAssetUploads()->defer($owner, $context['field'], $document($owner, 40, 20));
        Vizy::$plugin->getAssetUploads()->defer($otherSite, $context['field'], $document($otherSite, 40, 20));
        $transaction->commit();
    })['queries'];

    expect($canonicalLarge)->toBe($canonicalSmall)
        ->and($canonicalSmall)->toBeLessThanOrEqual(4)
        ->and($draftLarge)->toBe($draftSmall)
        ->and($draftSmall)->toBeLessThanOrEqual(4)
        ->and($twoSites)->toBeLessThanOrEqual($canonicalLarge + 2)
        // Assets that can stay where they are still register no batch (#394).
        ->and(Vizy::$plugin->getAssetUploads()->resultForOwner($owner, $context['field']))->toMatchArray(['status' => 'complete', 'batchId' => null])
        ->and((int)\verbb\vizy\records\AssetUploadBatch::find()->count())->toBe($batches);
});

it('does not let an admin’s edit of a draft vouch for another user’s temporary upload in it', function() {
    $context = assetUploadTestContext('AdminEdit');
    $volume = AssetSpikeFixture::volume();
    $uploader = draftUploadActor($volume);
    $claimant = draftUploadActor($volume);
    $publisher = draftUploadActor($volume);
    $admin = AssetSpikeFixture::ensureAdminUser();
    $upload = draftUploadTempAsset('admin-edit.txt', $uploader);
    $originalFolderId = $upload->folderId;

    // A user puts someone else's upload into their own draft, which flags nothing.
    $draft = draftUploadSaveDraft('control panel', $context, $context['owner'], $claimant, (int)$upload->id);

    // An admin, who can view every upload, then fixes something else in that draft.
    $edited = $draft->getFieldValue($context['field']->handle)->toArray();
    $edited['content'][] = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Edited by an admin']]];
    draftUploadAs('control panel', $admin, static function() use ($draft, $context, $edited) {
        $draft->setFieldValue($context['field']->handle, (new DocumentParser())->parse($edited, $draft, $context['field']));
        expect(Craft::$app->getElements()->saveElement($draft, false, false))->toBeTrue(json_encode($draft->getErrors()));
    });
    $draft = \craft\elements\Entry::find()->id($draft->id)->drafts()->siteId($draft->siteId)->status(null)->one();

    $result = draftUploadApply('control panel', $context, $draft, $publisher);
    $reloaded = Craft::$app->getAssets()->getAssetById($upload->id);

    expect($result['status'])->toBe('failed')
        ->and(implode(' ', $result['errors']))->toContain('cannot access this temporary Asset')
        ->and(AssetSpikeFixture::isTempAsset($reloaded))->toBeTrue()
        ->and($reloaded->folderId)->toBe($originalFolderId);
});

it('finalizes an admin author’s own temporary upload when a non-admin applies the draft', function() {
    $context = assetUploadTestContext('AdminAuthor');
    $publisher = draftUploadActor(AssetSpikeFixture::volume());
    $admin = AssetSpikeFixture::ensureAdminUser();
    $upload = draftUploadTempAsset('admin-author.txt', $admin);

    expect(Craft::$app->getElements()->canView($upload, $publisher))->toBeFalse();

    $draft = draftUploadSaveDraft('control panel', $context, $context['owner'], $admin, (int)$upload->id);
    $result = draftUploadApply('control panel', $context, $draft, $publisher);
    $reloaded = Craft::$app->getAssets()->getAssetById($upload->id);

    expect($result['status'])->toBe('complete', implode("\n", $result['errors']))
        ->and(AssetSpikeFixture::isTempAsset($reloaded))->toBeFalse()
        ->and($reloaded->folderPath)->toBe($context['owner']->id . '/');
});
