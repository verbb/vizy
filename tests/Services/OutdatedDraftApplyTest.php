<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\services\Drafts;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\WebControllerHarness;
use verbb\vizy\Vizy;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;
use yii\base\Event;

beforeEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

afterEach(function() {
    WebControllerHarness::endWebRequest();
    Vizy::$plugin->getAssetUploads()->resetRequestStateForTesting();
    Vizy::$plugin->getContentBaselines()->clear();
});

/**
 * Its own sections, for pages and for holders whose outer Matrix nests entries with the Vizy
 * field. The Block Type has a label, a Matrix field and, optionally, an Assets field.
 */
function outdatedDraftFixture(bool $withAssets = false): array
{
    $s = StringHelper::randomString(6);
    $layout = static function(string $type, array $elements): FieldLayout {
        $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => $type]);
        $layout->setTabs([new FieldLayoutTab([
            'uid' => StringHelper::UUID(), 'layout' => $layout, 'name' => 'Content', 'elements' => $elements,
        ])]);

        return $layout;
    };
    $fields = Craft::$app->getFields();
    $entries = Craft::$app->getEntries();

    $text = new PlainText(['name' => 'Row text', 'handle' => 'outdatedText' . $s]);
    expect($fields->saveField($text))->toBeTrue();
    $label = new PlainText(['name' => 'Label', 'handle' => 'outdatedLabel' . $s]);
    expect($fields->saveField($label))->toBeTrue();
    $rowType = new EntryType(['name' => 'Outdated row', 'handle' => 'outdatedRow' . $s]);
    $rowType->setFieldLayout($layout(Entry::class, [new CustomField($text)]));
    expect($entries->saveEntryType($rowType))->toBeTrue();
    $matrix = new Matrix(['name' => 'Rows', 'handle' => 'outdatedRows' . $s]);
    $matrix->setEntryTypes([$rowType]);
    expect($fields->saveField($matrix))->toBeTrue();

    $placements = ['label' => new CustomField($label), 'rows' => new CustomField($matrix)];

    if ($withAssets) {
        $placements['files'] = new CustomField(AssetSpikeFixture::assetsField('{id}'));
    }

    foreach ($placements as $placement) {
        $placement->uid = StringHelper::UUID();
    }

    $blockType = new BlockType(['uid' => StringHelper::UUID(), 'name' => 'Outdated block', 'handle' => 'outdatedBlock' . $s]);
    $blockType->setFieldLayout($layout(Block::class, array_values($placements)));
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($blockType))->toBeTrue();
    $vizy = new VizyField([
        'name' => 'Outdated body', 'handle' => 'outdatedBody' . $s, 'editorConfig' => 'standard',
        'rootContentType' => VizyField::ROOT_CONTENT_BLOCKS,
        'blockTypePickerGroups' => [['name' => 'Content', 'blockTypeUids' => [$blockType->uid]]],
    ]);
    expect($fields->saveField($vizy))->toBeTrue();

    $siteSettings = static fn() => array_map(static fn($site) => new Section_SiteSettings([
        'siteId' => $site->id, 'enabledByDefault' => true, 'hasUrls' => false,
    ]), Craft::$app->getSites()->getAllSites());
    $pageType = new EntryType(['name' => 'Outdated page', 'handle' => 'outdatedPage' . $s, 'hasTitleField' => true]);
    $pageType->setFieldLayout($layout(Entry::class, [new EntryTitleField(), new CustomField($vizy)]));
    expect($entries->saveEntryType($pageType))->toBeTrue();
    $pages = new Section(['name' => 'Outdated pages ' . $s, 'handle' => 'outdatedPages' . $s, 'type' => Section::TYPE_CHANNEL]);
    $pages->setEntryTypes([$pageType]);
    $pages->setSiteSettings($siteSettings());
    expect($entries->saveSection($pages))->toBeTrue();

    $nestedType = new EntryType(['name' => 'Outdated nested', 'handle' => 'outdatedNested' . $s, 'hasTitleField' => false]);
    $nestedType->setFieldLayout($layout(Entry::class, [new CustomField($vizy)]));
    expect($entries->saveEntryType($nestedType))->toBeTrue();
    $outer = new Matrix(['name' => 'Outer', 'handle' => 'outdatedOuter' . $s]);
    $outer->setEntryTypes([$nestedType]);
    expect($fields->saveField($outer))->toBeTrue();
    $holderType = new EntryType(['name' => 'Outdated holder', 'handle' => 'outdatedHolder' . $s, 'hasTitleField' => true]);
    $holderType->setFieldLayout($layout(Entry::class, [new EntryTitleField(), new CustomField($outer)]));
    expect($entries->saveEntryType($holderType))->toBeTrue();
    $holders = new Section(['name' => 'Outdated holders ' . $s, 'handle' => 'outdatedHolders' . $s, 'type' => Section::TYPE_CHANNEL]);
    $holders->setEntryTypes([$holderType]);
    $holders->setSiteSettings($siteSettings());
    expect($entries->saveSection($holders))->toBeTrue();
    $fields->refreshFields();

    return [
        'text' => $text, 'rowType' => $rowType, 'matrix' => $matrix, 'blockType' => $blockType, 'vizy' => $vizy,
        'slots' => array_map(static fn(CustomField $placement) => $placement->uid, $placements),
        'pages' => $pages, 'pageType' => $pageType, 'holders' => $holders, 'holderType' => $holderType,
        'outer' => $outer, 'nestedType' => $nestedType,
    ];
}

function outdatedDraftReload(int $id): Entry
{
    return Entry::find()->id($id)->siteId(Craft::$app->getSites()->getPrimarySite()->id)
        ->status(null)->drafts(null)->provisionalDrafts(null)->one();
}

/** The element holding the Vizy field: the page, or the holder's nested entry. */
function outdatedDraftVizyOwner(array $f, Entry $owner, bool $nested): Entry
{
    return $nested ? outdatedDraftReload($owner->getFieldValue($f['outer']->handle)->status(null)->one()->id) : $owner;
}

function outdatedDraftSetBody(array $f, Entry $owner, bool $nested, array $document): void
{
    if (!$nested) {
        $owner->setFieldValue($f['vizy']->handle, $document);

        return;
    }

    $nestedEntry = $owner->getFieldValue($f['outer']->handle)->status(null)->one();
    $owner->setFieldValue($f['outer']->handle, [
        'entries' => [$nestedEntry->id => ['type' => $f['nestedType']->handle, 'fields' => [$f['vizy']->handle => $document]]],
        'sortOrder' => [$nestedEntry->id],
    ]);
}

/**
 * A draft whose Block label is edited, made outdated by a later edit to the same Block on the
 * live entry, as a second author would make. Craft merges the live change into the draft when
 * it's applied, which saves the draft (and its nested entries) again before deleting them.
 */
function outdatedDraft(array $f, bool $nested, string $blockUid, ?int $draftAssetId = null): array
{
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $row = 'new:' . StringHelper::UUID();
    $document = ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [['type' => 'vizyBlock', 'attrs' => [
        'blockUid' => $blockUid, 'blockTypeUid' => $f['blockType']->uid, 'enabled' => true, 'fieldSlots' => [
            $f['slots']['label'] => 'live label',
            $f['slots']['rows'] => ['entries' => [$row => ['type' => $f['rowType']->handle, 'fields' => [$f['text']->handle => 'live row']]], 'sortOrder' => [$row]],
        ],
    ]]]];

    if ($nested) {
        $owner = new Entry(['sectionId' => $f['holders']->id, 'typeId' => $f['holderType']->id, 'siteId' => $siteId, 'title' => 'Outdated holder']);
        $owner->setFieldValue($f['outer']->handle, [
            'entries' => ['new1' => ['type' => $f['nestedType']->handle, 'fields' => [$f['vizy']->handle => $document]]],
            'sortOrder' => ['new1'],
        ]);
    } else {
        $owner = new Entry(['sectionId' => $f['pages']->id, 'typeId' => $f['pageType']->id, 'siteId' => $siteId, 'title' => 'Outdated page']);
        $owner->setFieldValue($f['vizy']->handle, $document);
    }

    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    $canonical = outdatedDraftReload($owner->id);

    $draft = outdatedDraftReload(Craft::$app->getDrafts()->createDraft($canonical, AssetSpikeFixture::ensureAdminUser()->id, 'Outdated draft')->id);
    $body = outdatedDraftVizyOwner($f, $draft, $nested)->getFieldValue($f['vizy']->handle)->toArray();
    $body['content'][0]['attrs']['fieldSlots'][$f['slots']['label']] = 'draft label';

    if ($draftAssetId !== null) {
        $body['content'][0]['attrs']['fieldSlots'][$f['slots']['files']] = [$draftAssetId];
    }

    outdatedDraftSetBody($f, $draft, $nested, $body);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));

    // Craft compares the dates to the second.
    sleep(1);
    $live = outdatedDraftReload($canonical->id);
    $liveBody = outdatedDraftVizyOwner($f, $live, $nested)->getFieldValue($f['vizy']->handle)->toArray();
    $liveBody['content'][0]['attrs']['fieldSlots'][$f['slots']['label']] = 'second author label';
    outdatedDraftSetBody($f, $live, $nested, $liveBody);
    expect(Craft::$app->getElements()->saveElement($live))->toBeTrue(json_encode($live->getErrors()));

    $draft = outdatedDraftReload($draft->id);
    expect(ElementHelper::isOutdated($draft))->toBeTrue();

    return [$canonical, $draft];
}

/** Applies the freshly loaded draft, in a control panel request or not, counting Craft's after-apply events. */
function outdatedDraftApply(Entry $draft, bool $webRequest): array
{
    $afterApply = 0;
    $handler = static function() use (&$afterApply) {
        $afterApply++;
    };
    Event::on(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, $handler);

    try {
        $apply = static fn() => Craft::$app->getDrafts()->applyDraft($draft);
        $published = $webRequest ? WebControllerHarness::withWebRequest([], 'elements/apply-draft', $apply) : $apply();
    } finally {
        Event::off(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, $handler);
    }

    return [$published, $afterApply];
}

it('applies an outdated draft whose Block holds a Matrix field without failing after the publish commits', function(bool $nested, bool $webRequest) {
    $f = outdatedDraftFixture();
    $blockUid = StringHelper::UUID();
    [$canonical, $draft] = outdatedDraft($f, $nested, $blockUid);

    [$published, $afterApply] = outdatedDraftApply($draft, $webRequest);
    $document = outdatedDraftVizyOwner($f, outdatedDraftReload($canonical->id), $nested)->getFieldValue($f['vizy']->handle);
    $block = $document->findBlock($blockUid);
    $rows = $document->blockElement($block)->getFieldValue($f['matrix']->handle)->status(null)->all();

    expect($published->id)->toBe($canonical->id)
        ->and($afterApply)->toBe(1)
        ->and($block->rawFieldValue($f['slots']['label']))->toBe('draft label')
        ->and(array_map(static fn(Entry $row) => $row->getFieldValue($f['text']->handle), $rows))->toBe(['live row'])
        ->and(Entry::find()->id($draft->id)->drafts()->status(null)->exists())->toBeFalse();
})->with(['top-level entry' => [false], 'nested entry' => [true]])->with(['console' => [false], 'control panel' => [true]]);

it('finalizes the published entry’s uploads when an outdated draft with a Matrix field and an upload in its Block is applied', function(bool $nested) {
    $f = outdatedDraftFixture(true);
    $blockUid = StringHelper::UUID();
    $upload = AssetSpikeFixture::createTempAsset('outdated-draft.txt', 'outdated draft upload');
    [$canonical, $draft] = outdatedDraft($f, $nested, $blockUid, (int)$upload->id);

    [, $afterApply] = outdatedDraftApply($draft, true);
    $owner = outdatedDraftVizyOwner($f, outdatedDraftReload($canonical->id), $nested);
    $result = Vizy::$plugin->getAssetUploads()->resultForOwner($owner, $f['vizy']);
    $reloaded = Craft::$app->getAssets()->getAssetById($upload->id);

    expect($afterApply)->toBe(1)
        ->and($result['status'] ?? null)->toBe('complete')
        ->and(AssetSpikeFixture::isTempAsset($reloaded))->toBeFalse();

    // A draft's nested entries aren't drafts themselves, so their uploads are already moved
    // when the draft is saved. A top-level draft's uploads wait for the publish.
    if (!$nested) {
        expect($reloaded->folderPath)->toBe($owner->id . '/');
    }
})->with(['top-level entry' => [false], 'nested entry' => [true]]);

it('applies an outdated draft with a Matrix field in its Block from the open editor and acknowledges the save', function(bool $nested) {
    $f = outdatedDraftFixture();
    $blockUid = StringHelper::UUID();
    [$canonical, $draft] = outdatedDraft($f, $nested, $blockUid);

    // The draft's open editor posts its metadata with Apply draft, so Craft's merge of the live
    // changes saves the editor's owner (the draft, or its nested entry) just before deleting it.
    $context = Vizy::$plugin->getEditorContexts()->issue(outdatedDraftVizyOwner($f, $draft, $nested), $f['vizy']);
    $body = ['vizyTransport' => WebControllerHarness::transportMetadata('outdated-editor', $f['vizy']->uid, $context['token'], 1, 1, 'save')];

    [$published, $response] = WebControllerHarness::withWebRequest($body, 'elements/apply-draft', static function() use ($draft) {
        $published = Craft::$app->getDrafts()->applyDraft($draft);
        $response = new \craft\web\Response();
        $response->format = \yii\web\Response::FORMAT_JSON;
        $response->data = ['success' => true, 'element' => ['id' => $published->id]];
        Vizy::$plugin->getEditorAcknowledgements()->augmentResponse(new Event(['sender' => $response]));

        return [$published, $response->data];
    });
    $block = outdatedDraftVizyOwner($f, outdatedDraftReload($canonical->id), $nested)->getFieldValue($f['vizy']->handle)->findBlock($blockUid);

    expect($published->id)->toBe($canonical->id)
        ->and($response['success'])->toBeTrue()
        ->and($block->rawFieldValue($f['slots']['label']))->toBe('draft label')
        ->and(Entry::find()->id($draft->id)->drafts()->status(null)->exists())->toBeFalse();
})->with(['top-level entry' => [false], 'nested entry' => [true]]);
