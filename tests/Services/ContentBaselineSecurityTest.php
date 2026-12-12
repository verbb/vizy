<?php

declare(strict_types=1);

use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\elements\conditions\users\UsernameConditionRule;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Matrix;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\document\InvalidDocumentException;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\FieldPlacements;
use verbb\vizy\models\BlockType;
use verbb\vizy\Vizy;

it('uses canonical content rather than an author-controlled draft as the grandfather baseline', function() {
    $field = VizyFixtureFactory::vizyField();
    $canonical = VizyFixtureFactory::entry(
        'Canonical baseline',
        VizyFixtureFactory::paragraphDocument('Canonical content'),
    );
    $canonicalDocument = $canonical->getFieldValue($field->handle)->toArray();
    $draft = Craft::$app->getDrafts()->createDraft(
        $canonical,
        Craft::$app->getUser()->getId(),
        'Untrusted draft baseline',
    );
    $placementUid = FieldPlacements::uid($draft, $field);
    $content = (new Query())
        ->select('content')
        ->from(Table::ELEMENTS_SITES)
        ->where(['elementId' => $draft->id, 'siteId' => $draft->siteId])
        ->scalar();
    $content = is_string($content) ? Json::decode($content) : $content;
    $content[$placementUid] = VizyFixtureFactory::paragraphDocument('Draft-only capability');
    Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS_SITES, ['content' => $content], [
        'elementId' => $draft->id,
        'siteId' => $draft->siteId,
    ])->execute();
    $draft = Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts()->status(null)->one();
    Vizy::$plugin->getContentBaselines()->clear();

    expect(Vizy::$plugin->getContentBaselines()->document($draft, $field)?->toArray())
        ->toBe($canonicalDocument);
});

it('does not grandfather an unpublished draft that has no persisted canonical content', function() {
    $section = VizyFixtureFactory::section();
    $field = VizyFixtureFactory::vizyField();
    $type = Craft::$app->getEntries()->getEntryTypesBySectionId($section->id)[0];
    $draft = new Entry([
        'sectionId' => $section->id,
        'typeId' => $type->id,
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'title' => 'Unpublished draft baseline',
        'slug' => 'unpublished-draft-baseline',
    ]);
    $draft->setAuthorIds([Craft::$app->getUser()->getId()]);
    $draft->setFieldValue($field->handle, VizyFixtureFactory::paragraphDocument('Draft-only content'));
    expect(Craft::$app->getDrafts()->saveElementAsDraft($draft, Craft::$app->getUser()->getId()))->toBeTrue();
    Vizy::$plugin->getContentBaselines()->clear();

    expect($draft->getIsDraft())->toBeTrue()
        ->and(Vizy::$plugin->getContentBaselines()->document($draft, $field))->toBeNull();
});

/**
 * Craft saves a draft's Matrix entries as non-draft elements owned by the draft,
 * so they need the same canonical baseline as the draft itself.
 */
function draftMatrixBaselineFixture(array $rowBodySettings = []): array
{
    $suffix = StringHelper::randomString(6);
    $narrowConfig = draftMatrixNarrowConfig();

    $rowBody = new VizyField([
        'name' => 'Row Body',
        'handle' => 'rowBody' . $suffix,
        'editorConfig' => $narrowConfig,
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
        ...$rowBodySettings,
    ]);
    expect(Craft::$app->getFields()->saveField($rowBody))->toBeTrue();

    $rowType = new EntryType(['name' => "Text {$suffix}", 'handle' => 'text' . $suffix]);
    $rowLayout = new FieldLayout(['type' => Entry::class]);
    $rowTab = new FieldLayoutTab(['name' => 'Content', 'layout' => $rowLayout]);
    $rowTab->setElements([new CustomField($rowBody)]);
    $rowLayout->setTabs([$rowTab]);
    $rowType->setFieldLayout($rowLayout);
    expect(Craft::$app->getEntries()->saveEntryType($rowType))->toBeTrue();

    $builder = new Matrix([
        'name' => 'Builder',
        'handle' => 'builder' . $suffix,
        'viewMode' => Matrix::VIEW_MODE_BLOCKS,
    ]);
    $builder->setEntryTypes([$rowType]);
    expect(Craft::$app->getFields()->saveField($builder))->toBeTrue();

    $owner = VizyFixtureFactory::entry("Draft Matrix baseline {$suffix}");
    $entryType = $owner->getType();
    $entryLayout = $entryType->getFieldLayout();
    $entryTabs = $entryLayout->getTabs();
    $entryTabs[0]->setElements([...$entryTabs[0]->getElements(), new CustomField($builder)]);
    $entryLayout->setTabs($entryTabs);
    $entryType->setFieldLayout($entryLayout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    $owner = Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);

    return compact('narrowConfig', 'rowBody', 'rowType', 'builder', 'owner');
}

function draftMatrixNarrowConfig(): string
{
    $handle = 'draft-matrix-' . strtolower(StringHelper::randomString(6));
    Vizy::$plugin->getEditorConfigs()->saveConfig($handle, [
        'label' => 'Paragraphs only',
        'capabilities' => ['nodes' => [], 'marks' => []],
        'toolbar' => [],
        'bubble' => ['enabled' => false, 'items' => []],
    ]);

    return $handle;
}

/**
 * Field layouts keep their own copy of each field, so the row type's layout is
 * resaved to pick up the narrower Editor Config.
 */
function draftMatrixNarrowRowVizy(MatrixSupportFixture $f): void
{
    $f->rowVizy->editorConfig = draftMatrixNarrowConfig();
    expect(Craft::$app->getFields()->saveField($f->rowVizy))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    expect(Craft::$app->getFields()->saveLayout($f->rowType->getFieldLayout()))->toBeTrue();
    Craft::$app->getEntries()->refreshEntryTypes();
}

function draftMatrixActor(): User
{
    $actor = new User([
        'username' => 'draftmatrix' . strtolower(StringHelper::randomString(6)),
        'email' => strtolower(StringHelper::randomString(8)) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($actor))->toBeTrue(json_encode($actor->getErrors()));
    Craft::$app->getUserPermissions()->saveUserPermissions($actor->id, [
        'accessCp',
        'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
    ]);

    return $actor;
}

/** Saves a draft of the canonical entry at essentials, as save-draft does. */
function draftMatrixSaveDraft(array $f, Entry $canonical, array $rows): Entry
{
    $draft = Craft::$app->getDrafts()->createDraft($canonical, Craft::$app->getUser()->getId(), 'Matrix draft');
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f['builder']->handle, draftMatrixRows($f, $rows));
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    return Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts()->status(null)->one();
}

function draftMatrixLiveErrors(Entry $draft): string
{
    Vizy::$plugin->getContentBaselines()->clear();
    $draft = Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts()->provisionalDrafts(null)->status(null)->one();
    $draft->setScenario(Element::SCENARIO_LIVE);
    $draft->validate();

    return json_encode($draft->getErrors());
}

function draftMatrixRows(array $f, array $rows): array
{
    $entries = [];

    foreach ($rows as $uid => $content) {
        $entries['uid:' . $uid] = ['type' => $f['rowType']->handle, 'enabled' => true, 'fields' => [
            $f['rowBody']->handle => Json::encode(['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content]),
        ]];
    }

    return ['entries' => $entries, 'sortOrder' => array_keys($rows)];
}

function draftMatrixHeading(string $text): array
{
    return ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => $text]]];
}

function draftMatrixParagraph(string $text): array
{
    return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
}

/** Stores content as if it was saved before the Editor Config was tightened. */
function draftMatrixStore(Entry $entry, VizyField $field, array $content): void
{
    $placementUid = FieldPlacements::uid($entry, $field);
    $stored = (new Query())
        ->select('content')
        ->from(Table::ELEMENTS_SITES)
        ->where(['elementId' => $entry->id, 'siteId' => $entry->siteId])
        ->scalar();
    $stored = is_string($stored) ? Json::decode($stored) : $stored;
    $stored[$placementUid] = Json::encode(['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content]);
    Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS_SITES, ['content' => $stored], [
        'elementId' => $entry->id,
        'siteId' => $entry->siteId,
    ])->execute();
    Vizy::$plugin->getContentBaselines()->clear();
}

/** Mirrors save-draft (essentials) followed by the live validation apply-draft runs. */
function draftMatrixValidateApply(array $f, Entry $canonical, array $rows): string
{
    $draft = Craft::$app->getDrafts()->createDraft($canonical, Craft::$app->getUser()->getId(), 'Matrix draft');
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f['builder']->handle, draftMatrixRows($f, $rows));
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));

    Vizy::$plugin->getContentBaselines()->clear();
    $draft = Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts()->status(null)->one();
    $draft->setScenario(Element::SCENARIO_LIVE);
    $draft->validate();

    return json_encode($draft->getErrors());
}

it('uses the canonical Matrix entry as the baseline for one a draft changed', function() {
    $f = draftMatrixBaselineFixture();
    $uid = StringHelper::UUID();
    $f['owner']->setFieldValue($f['builder']->handle, draftMatrixRows($f, [$uid => [draftMatrixParagraph('Canonical')]]));
    expect(Craft::$app->getElements()->saveElement($f['owner']))->toBeTrue(json_encode($f['owner']->getErrors()));

    expect(draftMatrixValidateApply($f, $f['owner'], [$uid => [draftMatrixHeading('Draft-only heading')]]))
        ->toContain('New or changed node heading is not enabled by Editor Config');
});

it('gives a Matrix entry added in a draft no grandfather baseline', function() {
    $f = draftMatrixBaselineFixture();
    $f['owner']->setFieldValue($f['builder']->handle, draftMatrixRows($f, [StringHelper::UUID() => [draftMatrixParagraph('Canonical')]]));
    expect(Craft::$app->getElements()->saveElement($f['owner']))->toBeTrue(json_encode($f['owner']->getErrors()));
    $existing = Entry::find()->ownerId($f['owner']->id)->fieldId($f['builder']->id)->status(null)->one();

    expect(draftMatrixValidateApply($f, $f['owner'], [
        $existing->uid => [draftMatrixParagraph('Canonical')],
        StringHelper::UUID() => [draftMatrixHeading('New draft row heading')],
    ]))->toContain('New or changed node heading is not enabled by Editor Config');
});

it('keeps grandfathered canonical Matrix entry content valid in a draft', function() {
    $f = draftMatrixBaselineFixture();
    $uid = StringHelper::UUID();
    $f['owner']->setFieldValue($f['builder']->handle, draftMatrixRows($f, [$uid => [draftMatrixParagraph('Existing')]]));
    expect(Craft::$app->getElements()->saveElement($f['owner']))->toBeTrue(json_encode($f['owner']->getErrors()));
    $existing = Entry::find()->ownerId($f['owner']->id)->fieldId($f['builder']->id)->status(null)->one();
    draftMatrixStore($existing, $f['rowBody'], [draftMatrixHeading('Existing heading')]);
    $canonical = Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);

    expect(draftMatrixValidateApply($f, $canonical, [$uid => [
        draftMatrixHeading('Existing heading'),
        draftMatrixParagraph('Added in the draft'),
    ]]))->toBe('[]');
});

it('uses the canonical row as the baseline for a Vizy Matrix row on a draft anchor', function() {
    $f = new MatrixSupportFixture(rowVizy: true);
    draftMatrixNarrowRowVizy($f);
    $uid = StringHelper::UUID();
    $paragraphs = static fn(string $text): array => ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [draftMatrixParagraph($text)]];
    $rowUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, ['entries' => [$rowUid => ['type' => $f->rowType->handle, 'fields' => [
        $f->text->handle => 'Label',
        $f->rowVizy->handle => Json::encode($paragraphs('Canonical row')),
    ]]], 'sortOrder' => [$rowUid]])]);
    $row = $f->rows($uid)[0];
    $canonicalDocument = $row->getFieldValue($f->rowVizy->handle)->toArray();

    // What the editor posts on the first autosave: the saved row UIDs and tokens,
    // plus a row that only exists in the draft.
    $changed = $paragraphs('Draft row');
    $changed['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $f->rowVizy);
    $newUid = StringHelper::UUID();
    $document = $owner->getFieldValue($f->field->handle)->toArray();
    $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($owner, $f->field);
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => [
            'uid:' . $row->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
                $f->text->handle => 'Label',
                $f->rowVizy->handle => Json::encode($changed),
            ]],
            'uid:' . $newUid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
                $f->text->handle => 'Label',
                $f->rowVizy->handle => Json::encode([
                    'type' => 'doc',
                    'attrs' => ['schemaVersion' => 2],
                    'content' => [draftMatrixHeading('Draft-only heading')],
                ]),
            ]],
        ],
        'sortOrder' => [$row->uid, $newUid],
    ];
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true);
    $draft->setCanonical($owner);
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f->field->handle, $document);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));

    $draftRows = $f->rows($uid, $f->reload($draft));
    Vizy::$plugin->getContentBaselines()->clear();
    expect($draftRows)->toHaveCount(2)
        ->and($draftRows[0]->id)->not->toBe($row->id)
        ->and(Vizy::$plugin->getContentBaselines()->document($draftRows[0], $f->rowVizy)?->toArray())->toBe($canonicalDocument)
        // A row that only exists in the draft is trusted only as far as the
        // published rows of the same field, which hold no heading.
        ->and(Vizy::$plugin->getContentBaselines()->document($draftRows[1], $f->rowVizy)?->toArray())->toBe($canonicalDocument);

    // What apply-draft checks before publishing.
    $draftRows[1]->setScenario(Element::SCENARIO_LIVE);
    $draftRows[1]->validate();
    expect(draftMatrixLiveErrors($draft))->toContain('Validation errors found in one nested entry')
        ->and(json_encode($draftRows[1]->getErrors()))->toContain('New or changed node heading is not enabled by Editor Config');
});

it('trusts a nested draft of a changed Matrix entry only as far as the canonical entry', function() {
    $f = draftMatrixBaselineFixture();
    $uid = StringHelper::UUID();
    $f['owner']->setFieldValue($f['builder']->handle, draftMatrixRows($f, [$uid => [draftMatrixParagraph('Canonical')]]));
    expect(Craft::$app->getElements()->saveElement($f['owner']))->toBeTrue(json_encode($f['owner']->getErrors()));
    $canonicalRow = Entry::find()->ownerId($f['owner']->id)->fieldId($f['builder']->id)->status(null)->one();
    $canonicalDocument = $canonicalRow->getFieldValue($f['rowBody']->handle)->toArray();

    $draft = draftMatrixSaveDraft($f, $f['owner'], [$uid => [draftMatrixHeading('Draft-time heading')]]);
    $changed = Entry::find()->ownerId($draft->id)->fieldId($f['builder']->id)->status(null)->one();
    expect($changed->id)->not->toBe($canonicalRow->id)
        ->and($changed->getIsDerivative())->toBeTrue()
        ->and($changed->getPrimaryOwnerId())->toBe($draft->id);

    // Editing that entry in a slideout makes a provisional draft of it.
    $nestedDraft = Craft::$app->getDrafts()->createDraft($changed, Craft::$app->getUser()->getId(), provisional: true);
    Vizy::$plugin->getContentBaselines()->clear();

    expect(Vizy::$plugin->getContentBaselines()->document($nestedDraft, $f['rowBody'])?->toArray())->toBe($canonicalDocument);
});

it('trusts a row carried over from another draft only as far as that draft is trusted', function() {
    $f = new MatrixSupportFixture(rowVizy: true);
    $uid = StringHelper::UUID();
    $paragraphs = static fn(string $text): array => ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [draftMatrixParagraph($text)]];
    $rowUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, ['entries' => [$rowUid => ['type' => $f->rowType->handle, 'fields' => [
        $f->text->handle => 'Label',
        $f->rowVizy->handle => Json::encode($paragraphs('Canonical row')),
    ]]], 'sortOrder' => [$rowUid]])]);
    $row = $f->rows($uid)[0];
    $canonicalDocument = $row->getFieldValue($f->rowVizy->handle)->toArray();

    // Each draft saves the row under its saved UID, as the editor posts it.
    $saveDraft = function(array $content) use ($f, $owner, $row): Entry {
        $changed = ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content];
        $changed['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $f->rowVizy);
        $document = $owner->getFieldValue($f->field->handle)->toArray();
        $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($owner, $f->field);
        $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
            'entries' => ['uid:' . $row->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
                $f->text->handle => 'Label',
                $f->rowVizy->handle => Json::encode($changed),
            ]]],
            'sortOrder' => [$row->uid],
        ];
        $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId());
        $draft->setCanonical($owner);
        $draft->setScenario(Element::SCENARIO_ESSENTIALS);
        $draft->setFieldValue($f->field->handle, $document);
        expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));

        return $f->reload($draft);
    };

    // The first draft's row holds content no one validated.
    $source = $saveDraft([draftMatrixHeading('Source draft heading')]);
    $target = $saveDraft([draftMatrixParagraph('Target draft')]);
    $targetRow = $f->rows($uid, $target)[0];

    // Craft's draft-to-draft duplication gives the new draft that draft as its source.
    $target->duplicateOf = $source;
    $targetRow->getOwner()->setParentOwner($target);
    Vizy::$plugin->getContentBaselines()->clear();

    expect($targetRow->uid)->toBe($row->uid)
        ->and(Vizy::$plugin->getAnchors()->getSourceRow($targetRow)?->id)->toBe($f->rows($uid, $source)[0]->id)
        ->and(Vizy::$plugin->getContentBaselines()->document($targetRow, $f->rowVizy)?->toArray())->toBe($canonicalDocument);
});

it('checks stored content in a native Matrix entry inside a Vizy Matrix row of a draft as new', function() {
    $f = new MatrixSupportFixture(nested: true);
    $innerBody = new VizyField([
        'name' => 'Inner Body',
        'handle' => 'innerBody' . StringHelper::randomString(6),
        'editorConfig' => draftMatrixNarrowConfig(),
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
    ]);
    expect(Craft::$app->getFields()->saveField($innerBody))->toBeTrue();
    $innerType = $f->nestedMatrix->getEntryTypes()[0];
    $innerLayout = $innerType->getFieldLayout();
    $innerTabs = $innerLayout->getTabs();
    $innerTabs[0]->setElements([...$innerTabs[0]->getElements(), new CustomField($innerBody)]);
    $innerLayout->setTabs($innerTabs);
    $innerType->setFieldLayout($innerLayout);
    expect(Craft::$app->getEntries()->saveEntryType($innerType))->toBeTrue();
    Craft::$app->getFields()->refreshFields();

    $uid = StringHelper::UUID();
    $rowUid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, ['entries' => [$rowUid => ['type' => $f->rowType->handle, 'fields' => [
        $f->text->handle => 'Row',
        $f->nestedMatrix->handle => ['entries' => ['uid:' . $innerUid => ['type' => $innerType->handle, 'fields' => [
            $f->text->handle => 'Inner',
            $innerBody->handle => Json::encode(['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [draftMatrixParagraph('Inner')]]),
        ]]], 'sortOrder' => [$innerUid]],
    ]]], 'sortOrder' => [$rowUid]])]);
    $inner = $f->rows($uid)[0]->getFieldValue($f->nestedMatrix->handle)->status(null)->one();
    draftMatrixStore($inner, $innerBody, [draftMatrixHeading('Inner heading')]);

    // The draft's copies of the row's own Matrix entries keep their UIDs, so
    // posted edits reach them, but they aren't trusted through those UIDs, and
    // their stored content is checked as if it were new.
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), 'Nested draft');
    $draftInner = $f->rows($uid, $f->reload($draft))[0]->getFieldValue($f->nestedMatrix->handle)->status(null)->one();

    expect($draftInner->uid)->toBe($inner->uid)
        ->and($draftInner->id)->not->toBe($inner->id)
        ->and($draftInner->getIsDerivative())->toBeFalse()
        ->and(draftMatrixLiveErrors($draft))->toContain('Validation errors found in one nested entry');
});

it('checks references in a Matrix entry that only exists in a draft against the current author', function() {
    $f = draftMatrixBaselineFixture(['editorConfig' => 'standard']);
    $target = VizyFixtureFactory::entry('Private draft link target');
    $link = ['type' => 'paragraph', 'content' => [[
        'type' => 'text',
        'text' => 'Private entry',
        'marks' => [['type' => 'link', 'attrs' => ['type' => 'entry', 'targetUid' => $target->uid]]],
    ]]];
    $uid = StringHelper::UUID();
    $draft = draftMatrixSaveDraft($f, $f['owner'], [$uid => [$link]]);

    // A second author who can't view the link target edits the entry.
    Craft::$app->getUser()->setIdentity(draftMatrixActor());

    try {
        $draft->setScenario(Element::SCENARIO_ESSENTIALS);
        $draft->setFieldValue($f['builder']->handle, draftMatrixRows($f, [$uid => [$link, draftMatrixParagraph('Second author')]]));

        expect(fn() => Craft::$app->getElements()->saveElement($draft))
            ->toThrow(InvalidDocumentException::class);
    } finally {
        AssetSpikeFixture::ensureAdminUser();
    }
});

it('checks user-gated Block Types added to a draft Matrix entry against the current user', function() {
    $admin = AssetSpikeFixture::ensureAdminUser();
    $type = new BlockType([
        'uid' => StringHelper::UUID(),
        'name' => 'Admin card',
        'handle' => 'adminCard' . StringHelper::randomString(6),
    ]);
    $type->setFieldLayout(new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]));
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();
    $condition = User::createCondition();
    $rule = new UsernameConditionRule();
    $rule->value = $admin->username;
    $condition->setConditionRules([$rule]);
    $f = draftMatrixBaselineFixture([
        'editorConfig' => 'standard',
        'blockTypePickerGroups' => [['name' => 'Cards', 'blockTypeUids' => [$type->uid]]],
        'blockTypeAvailabilityConditions' => [$type->uid => ['userCondition' => $condition->getConfig()]],
    ]);
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))
        ->invoke(Vizy::$plugin->getBlockTypes());
    $block = ['type' => 'vizyBlock', 'attrs' => [
        'blockUid' => StringHelper::UUID(),
        'blockTypeUid' => $type->uid,
        'enabled' => true,
        'fieldSlots' => [],
    ]];
    $draft = draftMatrixSaveDraft($f, $f['owner'], [StringHelper::UUID() => [$block]]);
    expect(draftMatrixLiveErrors($draft))->toBe('[]');

    Craft::$app->getUser()->setIdentity(draftMatrixActor());

    try {
        expect(draftMatrixLiveErrors($draft))->toContain('is not available for this entry or user');
    } finally {
        AssetSpikeFixture::ensureAdminUser();
    }
});

/**
 * A canonical entry whose Vizy Matrix row holds a heading saved before the
 * row field's Editor Config was narrowed.
 */
function draftMatrixGrandfatheredRow(): array
{
    // Narrow the row field first, then store the heading directly, as content
    // saved before the config was tightened would be.
    $f = new MatrixSupportFixture(rowVizy: true);
    draftMatrixNarrowRowVizy($f);
    $uid = StringHelper::UUID();
    $rowUid = StringHelper::UUID();
    $heading = ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [draftMatrixHeading('Grandfathered row heading')]];
    $owner = $f->save([$f->block($uid, ['entries' => [$rowUid => ['type' => $f->rowType->handle, 'fields' => [
        $f->text->handle => 'Label',
        $f->rowVizy->handle => Json::encode(['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [draftMatrixParagraph('Row')]]),
    ]]], 'sortOrder' => [$rowUid]])]);
    draftMatrixStore($f->rows($uid)[0], $f->rowVizy, $heading['content']);
    expect($f->rows($uid)[0]->getFieldValue($f->rowVizy->handle)->toArray())->toBe($heading);

    return [$f, $uid, $f->reload($owner), $heading];
}

it('keeps grandfathered content in an unchanged Vizy Matrix row when a title-only draft is applied', function() {
    [$f, $uid, $owner, $heading] = draftMatrixGrandfatheredRow();
    $row = $f->rows($uid)[0];

    // The control panel's autosave posts only the fields the author changed.
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true);
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->title = 'Retitled';
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    $draftRow = $f->rows($uid, $f->reload($draft))[0];

    // Vizy copies the rows into the draft under their saved UIDs, which the editor keeps posting.
    expect($draftRow->uid)->toBe($row->uid);

    expect(draftMatrixLiveErrors($draft))->toBe('[]');
    $applied = Craft::$app->getDrafts()->applyDraft($f->reload($draft));
    expect($applied->getIsDraft())->toBeFalse()
        ->and($f->rows($uid, $f->reload($applied))[0]->getFieldValue($f->rowVizy->handle)->toArray())->toBe($heading);
});

it('still checks content added to a Vizy Matrix row Vizy copied into a draft', function() {
    [$f, $uid, $owner, $heading] = draftMatrixGrandfatheredRow();
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true);
    $draftRow = $f->rows($uid, $f->reload($draft))[0];
    draftMatrixStore($draftRow, $f->rowVizy, [...$heading['content'], draftMatrixHeading('Draft-time heading')]);

    $draftRow = $f->rows($uid, $f->reload($draft))[0];
    $draftRow->setScenario(Element::SCENARIO_LIVE);
    $draftRow->validate();

    expect(draftMatrixLiveErrors($draft))->toContain('Validation errors found in one nested entry')
        ->and(json_encode($draftRow->getErrors()))->toContain('New or changed node heading is not enabled by Editor Config');
});

it('trusts a Vizy Matrix row added in a draft only with content already published in that field', function() {
    [$f, $uid, $owner, $heading] = draftMatrixGrandfatheredRow();
    $row = $f->rows($uid)[0];
    $post = static function(array $content) use ($f, $owner, $row, $heading): string {
        $saved = $heading;
        $saved['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $f->rowVizy);
        $newUid = StringHelper::UUID();
        $document = $owner->getFieldValue($f->field->handle)->toArray();
        $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($owner, $f->field);
        $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
            'entries' => [
                'uid:' . $row->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
                    $f->text->handle => 'Label',
                    $f->rowVizy->handle => Json::encode($saved),
                ]],
                'uid:' . $newUid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
                    $f->text->handle => 'Label',
                    $f->rowVizy->handle => Json::encode(['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content]),
                ]],
            ],
            'sortOrder' => [$row->uid, $newUid],
        ];
        $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), 'Added row ' . $newUid);
        $draft->setCanonical($owner);
        $draft->setScenario(Element::SCENARIO_ESSENTIALS);
        $draft->setFieldValue($f->field->handle, $document);
        expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));

        return draftMatrixLiveErrors($draft);
    };

    // The published heading can be reused, as it could be by copying the row.
    expect($post($heading['content']))->toBe('[]');
    // Anything else is still new.
    expect($post([draftMatrixHeading('Another heading')]))->toContain('Validation errors found in one nested entry');
});

it('trusts content in a disabled Vizy Matrix row for a row copied into a draft', function() {
    $f = new MatrixSupportFixture(rowVizy: true);
    draftMatrixNarrowRowVizy($f);
    $uid = StringHelper::UUID();
    $rowUid = StringHelper::UUID();
    $disabledUid = StringHelper::UUID();
    $paragraph = Json::encode(['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [draftMatrixParagraph('Row')]]);
    $owner = $f->save([$f->block($uid, ['entries' => [
        $rowUid => ['type' => $f->rowType->handle, 'fields' => [$f->text->handle => 'Label', $f->rowVizy->handle => $paragraph]],
        $disabledUid => ['type' => $f->rowType->handle, 'fields' => [$f->text->handle => 'Hidden', $f->rowVizy->handle => $paragraph]],
    ], 'sortOrder' => [$rowUid, $disabledUid]])]);
    [, $disabled] = $f->rows($uid);
    $hidden = [draftMatrixHeading('Hidden heading')];
    draftMatrixStore($disabled, $f->rowVizy, $hidden);
    Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS, ['enabled' => false], ['id' => $disabled->id])->execute();
    expect(Entry::find()->id($disabled->id)->status(null)->one()->enabled)->toBeFalse();

    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true);
    $draftRow = $f->rows($uid, $f->reload($draft))[0];
    draftMatrixStore($draftRow, $f->rowVizy, $hidden);

    // Disabled rows get the field's policy when they're saved, so their content is as trusted as an enabled row's.
    expect(draftMatrixLiveErrors($draft))->toBe('[]');
    draftMatrixStore($draftRow, $f->rowVizy, [...$hidden, draftMatrixHeading('Another heading')]);
    expect(draftMatrixLiveErrors($draft))->toContain('Validation errors found in one nested entry');
});

it('keeps grandfathered content in a Vizy Matrix row the editor re-posts under its saved UID', function() {
    [$f, $uid, $owner, $heading] = draftMatrixGrandfatheredRow();
    $row = $f->rows($uid)[0];

    // The editor posts the saved row UIDs and tokens with the unchanged row content.
    $posted = $heading;
    $posted['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $f->rowVizy);
    $document = $owner->getFieldValue($f->field->handle)->toArray();
    $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($owner, $f->field);
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => ['uid:' . $row->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => 'Label',
            $f->rowVizy->handle => Json::encode($posted),
        ]]],
        'sortOrder' => [$row->uid],
    ];
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true);
    $draft->setCanonical($owner);
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f->field->handle, $document);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    expect($f->rows($uid, $f->reload($draft))[0]->uid)->toBe($row->uid);

    expect(draftMatrixLiveErrors($draft))->toBe('[]');
    expect(Craft::$app->getDrafts()->applyDraft($f->reload($draft))->getIsDraft())->toBeFalse();
});

it('trusts a row copied into a draft as far as every published row in its field', function() {
    $f = new MatrixSupportFixture(rowVizy: true);
    draftMatrixNarrowRowVizy($f);
    $uid = StringHelper::UUID();
    $paragraph = Json::encode(['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [draftMatrixParagraph('Row')]]);
    $firstUid = StringHelper::UUID();
    $secondUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, ['entries' => [
        $firstUid => ['type' => $f->rowType->handle, 'fields' => [$f->text->handle => 'First', $f->rowVizy->handle => $paragraph]],
        $secondUid => ['type' => $f->rowType->handle, 'fields' => [$f->text->handle => 'Second', $f->rowVizy->handle => $paragraph]],
    ], 'sortOrder' => [$firstUid, $secondUid]])]);
    [$first, $second] = $f->rows($uid);
    draftMatrixStore($first, $f->rowVizy, [draftMatrixHeading('First heading')]);
    draftMatrixStore($second, $f->rowVizy, [draftMatrixHeading('Second heading')]);

    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true);
    [$draftFirst] = $f->rows($uid, $f->reload($draft));
    $baseline = Vizy::$plugin->getContentBaselines()->document($draftFirst, $f->rowVizy)?->toArray();

    expect($draftFirst->uid)->toBe($first->uid)
        ->and(json_encode($baseline))->toContain('First heading')
        ->and(json_encode($baseline))->toContain('Second heading')
        ->and(draftMatrixLiveErrors($draft))->toBe('[]');

    draftMatrixStore($draftFirst, $f->rowVizy, [draftMatrixHeading('First heading'), draftMatrixHeading('Third heading')]);
    expect(draftMatrixLiveErrors($draft))->toContain('Validation errors found in one nested entry');
});
