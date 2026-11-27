<?php

declare(strict_types=1);

use craft\base\Element;
use craft\base\Field;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\elements\conditions\users\UsernameConditionRule;
use craft\errors\InvalidElementException;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Matrix;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\helpers\FieldPlacements;
use verbb\vizy\models\BlockType;
use verbb\vizy\Vizy;

/**
 * Draft saves skip Vizy's authoring policy, so every route that turns draft
 * content into canonical content has to apply it: Craft's publishDraft and
 * duplicate paths validate only at essentials.
 */
function promotionFixture(): array
{
    $suffix = StringHelper::randomString(6);
    $narrowConfig = 'promotion-' . strtolower($suffix);
    Vizy::$plugin->getEditorConfigs()->saveConfig($narrowConfig, [
        'label' => 'Paragraphs only',
        'capabilities' => ['nodes' => [], 'marks' => []],
        'toolbar' => [],
        'bubble' => ['enabled' => false, 'items' => []],
    ]);

    $body = new VizyField([
        'name' => 'Promoted Body',
        'handle' => 'promotedBody' . $suffix,
        'editorConfig' => $narrowConfig,
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
    ]);
    expect(Craft::$app->getFields()->saveField($body))->toBeTrue();

    $rowType = new EntryType(['name' => "Promoted Row {$suffix}", 'handle' => 'promotedRow' . $suffix]);
    $rowLayout = new FieldLayout(['type' => Entry::class]);
    $rowTab = new FieldLayoutTab(['name' => 'Content', 'layout' => $rowLayout]);
    $rowTab->setElements([new CustomField($body)]);
    $rowLayout->setTabs([$rowTab]);
    $rowType->setFieldLayout($rowLayout);
    expect(Craft::$app->getEntries()->saveEntryType($rowType))->toBeTrue();

    $builder = new Matrix([
        'name' => 'Promoted Builder',
        'handle' => 'promotedBuilder' . $suffix,
        'viewMode' => Matrix::VIEW_MODE_BLOCKS,
    ]);
    $builder->setEntryTypes([$rowType]);
    expect(Craft::$app->getFields()->saveField($builder))->toBeTrue();

    $owner = VizyFixtureFactory::entry("Promotion {$suffix}");
    $entryType = $owner->getType();
    $entryLayout = $entryType->getFieldLayout();
    $entryTabs = $entryLayout->getTabs();
    $entryTabs[0]->setElements([...$entryTabs[0]->getElements(), new CustomField($body), new CustomField($builder)]);
    $entryLayout->setTabs($entryTabs);
    $entryType->setFieldLayout($entryLayout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    $owner = Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);

    return compact('narrowConfig', 'body', 'rowType', 'builder', 'owner');
}

/** Stores content as if it was saved before the Editor Config was tightened. */
function promotionStore(Entry $entry, VizyField $field, array $content): void
{
    $placementUid = FieldPlacements::uid($entry, $field);
    $stored = (new Query())
        ->select('content')
        ->from(Table::ELEMENTS_SITES)
        ->where(['elementId' => $entry->id, 'siteId' => $entry->siteId])
        ->scalar();
    $stored = is_string($stored) ? Json::decode($stored) : $stored;
    $stored[$placementUid] = Json::encode(promotionDocument($content));
    Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS_SITES, ['content' => $stored], [
        'elementId' => $entry->id,
        'siteId' => $entry->siteId,
    ])->execute();
    Vizy::$plugin->getContentBaselines()->clear();
}

function promotionDocument(array $content): array
{
    return ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content];
}

function promotionHeading(string $text = 'Heading'): array
{
    return ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => $text]]];
}

function promotionParagraph(string $text): array
{
    return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
}

function promotionCanonical(array $f, array $content): Entry
{
    $owner = Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);
    $owner->setFieldValue($f['body']->handle, promotionDocument($content));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    return Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);
}

/** Mirrors save-draft and GraphQL draft saves, which run at essentials. */
function promotionDraft(Entry $canonical, string $handle, mixed $value, bool $provisional = false): Entry
{
    $draft = Craft::$app->getDrafts()->createDraft($canonical, Craft::$app->getUser()->getId(), provisional: $provisional);
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($handle, $value);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    return Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts()->provisionalDrafts(null)->status(null)->one();
}

function promotionStored(Entry $entry, VizyField $field): string
{
    $entry = Craft::$app->getElements()->getElementById($entry->id, Entry::class, $entry->siteId);

    return Json::encode($entry->getFieldValue($field->handle)->toArray());
}

function promotionRows(array $f, array $rows): array
{
    $entries = [];

    foreach ($rows as $uid => $content) {
        $entries['uid:' . $uid] = ['type' => $f['rowType']->handle, 'enabled' => true, 'fields' => [
            $f['body']->handle => Json::encode(promotionDocument($content)),
        ]];
    }

    return ['entries' => $entries, 'sortOrder' => array_keys($rows)];
}

/** The stored Vizy content of an entry's Matrix entries. */
function promotionStoredRows(array $f, Entry $entry): string
{
    $rows = Entry::find()->ownerId($entry->id)->fieldId($f['builder']->id)->siteId($entry->siteId)->status(null)->all();

    return Json::encode(array_map(fn(Entry $row) => $row->getFieldValue($f['body']->handle)->toArray(), $rows));
}

function promotionNewEntry(array $f, string $title, array $values, ?int $siteId = null): Entry
{
    $entry = new Entry([
        'sectionId' => $f['owner']->sectionId ?? $f['section']->id,
        'typeId' => $f['owner']->typeId ?? Craft::$app->getEntries()->getEntryTypesBySectionId($f['section']->id)[0]->id,
        'siteId' => $siteId ?? $f['owner']->siteId,
        'title' => $title,
    ]);
    $entry->setScenario(Element::SCENARIO_ESSENTIALS);
    $entry->setFieldValues($values);
    expect(Craft::$app->getDrafts()->saveElementAsDraft($entry, Craft::$app->getUser()->getId()))->toBeTrue(json_encode($entry->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    return Entry::find()->id($entry->id)->siteId($entry->siteId)->drafts()->status(null)->one();
}

/** Saves a draft's copy in another site at essentials, as an author switching sites does. */
function promotionSiteDraft(Entry $draft, int $siteId, string $handle, array $content): void
{
    $siteDraft = Entry::find()->id($draft->id)->siteId($siteId)->drafts()->provisionalDrafts(null)->status(null)->one();
    expect($siteDraft)->not->toBeNull();
    $siteDraft->setScenario(Element::SCENARIO_ESSENTIALS);
    $siteDraft->setFieldValue($handle, promotionDocument($content));
    expect(Craft::$app->getElements()->saveElement($siteDraft))->toBeTrue(json_encode($siteDraft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();
}

/** A section in two sites whose Vizy field is translated per site. */
function promotionMultisiteFixture(): array
{
    $sites = VizyFixtureFactory::ensureSites(2);
    $suffix = StringHelper::randomString(6);
    $narrowConfig = 'promotion-sites-' . strtolower($suffix);
    Vizy::$plugin->getEditorConfigs()->saveConfig($narrowConfig, [
        'label' => 'Paragraphs only',
        'capabilities' => ['nodes' => [], 'marks' => []],
        'toolbar' => [],
        'bubble' => ['enabled' => false, 'items' => []],
    ]);

    $body = new VizyField([
        'name' => 'Promoted Site Body',
        'handle' => 'promotedSiteBody' . $suffix,
        'editorConfig' => $narrowConfig,
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
        'translationMethod' => Field::TRANSLATION_METHOD_SITE,
    ]);
    expect(Craft::$app->getFields()->saveField($body))->toBeTrue();
    $section = VizyFixtureFactory::multisiteSection($body, 2, $sites);

    return compact('body', 'section', 'sites');
}

/** Block Types gated to one username each, allowed in a top-level Vizy field. */
function promotionGatedFixture(string $allowedUsername): array
{
    $suffix = StringHelper::randomString(6);
    $types = [];
    $conditions = [];

    foreach (['allowed' => $allowedUsername, 'denied' => 'nobody' . strtolower($suffix)] as $key => $username) {
        $type = new BlockType([
            'uid' => StringHelper::UUID(),
            'name' => "Gated {$key}",
            'handle' => 'gated' . ucfirst($key) . $suffix,
        ]);
        $type->setFieldLayout(new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]));
        expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();

        $condition = User::createCondition();
        $rule = new UsernameConditionRule();
        $rule->value = $username;
        $condition->setConditionRules([$rule]);
        $types[$key] = $type;
        $conditions[$type->uid] = ['userCondition' => $condition->getConfig()];
    }

    $body = new VizyField([
        'name' => 'Gated Body',
        'handle' => 'gatedBody' . $suffix,
        'editorConfig' => 'standard',
        'rootContentType' => VizyField::ROOT_CONTENT_RICH,
        'blockTypePickerGroups' => [['name' => 'Gated', 'blockTypeUids' => array_column($types, 'uid')]],
        'blockTypeAvailabilityConditions' => $conditions,
    ]);
    expect(Craft::$app->getFields()->saveField($body))->toBeTrue();
    (new ReflectionMethod(Vizy::$plugin->getBlockTypes(), '_resetCache'))
        ->invoke(Vizy::$plugin->getBlockTypes());

    $owner = VizyFixtureFactory::entry("Gated promotion {$suffix}");
    $entryType = $owner->getType();
    $entryLayout = $entryType->getFieldLayout();
    $entryTabs = $entryLayout->getTabs();
    $entryTabs[0]->setElements([...$entryTabs[0]->getElements(), new CustomField($body)]);
    $entryLayout->setTabs($entryTabs);
    $entryType->setFieldLayout($entryLayout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    $owner = Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);

    return compact('types', 'body', 'owner');
}

function promotionUser(): User
{
    $user = new User([
        'username' => 'promotion' . strtolower(StringHelper::randomString(6)),
        'email' => strtolower(StringHelper::randomString(8)) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue(json_encode($user->getErrors()));

    return $user;
}

/** A draft created by the given user, saved at essentials. */
function promotionDraftBy(User $creator, Entry $canonical, string $handle, mixed $value): Entry
{
    $draft = Craft::$app->getDrafts()->createDraft($canonical, $creator->id);
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($handle, $value);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    return Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts()->status(null)->one();
}

function promotionBlock(BlockType $type): array
{
    return [
        'type' => 'vizyBlock',
        'attrs' => ['blockUid' => StringHelper::UUID(), 'blockTypeUid' => $type->uid, 'enabled' => true, 'fieldSlots' => []],
    ];
}

afterEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

it('rejects applying a draft without live validation when it adds disabled nodes', function() {
    $f = promotionFixture();
    $canonical = promotionCanonical($f, [promotionParagraph('Canonical')]);
    $draft = promotionDraft($canonical, $f['body']->handle, promotionDocument([promotionHeading('Draft heading')]));

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))
        ->toThrow(InvalidElementException::class);
    expect(promotionStored($canonical, $f['body']))->not->toContain('Draft heading');
});

it('rejects duplicating a provisional draft into a new entry when it adds disabled nodes', function() {
    $f = promotionFixture();
    $canonical = promotionCanonical($f, [promotionParagraph('Canonical')]);
    $draft = promotionDraft($canonical, $f['body']->handle, promotionDocument([promotionHeading('Duplicated heading')]), true);

    $entries = Entry::find()->sectionId($canonical->sectionId)->status(null)->count();

    // The same call ElementsController::actionDuplicate() makes without asUnpublishedDraft.
    expect(fn() => Craft::$app->getElements()->duplicateElement($draft, ['isProvisionalDraft' => false, 'draftId' => null]))
        ->toThrow(InvalidElementException::class);
    expect(Entry::find()->sectionId($canonical->sectionId)->status(null)->count())->toBe($entries);
});

it('rejects publishing an unpublished draft when it adds disabled nodes', function() {
    $f = promotionFixture();
    $create = function(string $title, array $content) use ($f): Entry {
        $entry = new Entry([
            'sectionId' => $f['owner']->sectionId,
            'typeId' => $f['owner']->typeId,
            'siteId' => $f['owner']->siteId,
            'title' => $title,
        ]);
        $entry->setScenario(Element::SCENARIO_ESSENTIALS);
        $entry->setFieldValue($f['body']->handle, promotionDocument($content));
        expect(Craft::$app->getDrafts()->saveElementAsDraft($entry, Craft::$app->getUser()->getId()))->toBeTrue();
        Vizy::$plugin->getContentBaselines()->clear();

        return Entry::find()->id($entry->id)->siteId($entry->siteId)->drafts()->status(null)->one();
    };

    $allowed = Craft::$app->getDrafts()->applyDraft($create('Allowed new entry', [promotionParagraph('Allowed')]));
    expect($allowed->getIsDraft())->toBeFalse();

    $draft = $create('Forbidden new entry', [promotionHeading('Unpublished heading')]);
    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))
        ->toThrow(InvalidElementException::class);
});

it('rejects applying a draft without live validation when its new Matrix entry adds disabled nodes', function() {
    $f = promotionFixture();
    $canonical = promotionCanonical($f, [promotionParagraph('Canonical')]);
    $draft = promotionDraft($canonical, $f['body']->handle, promotionDocument([promotionParagraph('Draft paragraph')]));
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f['builder']->handle, promotionRows($f, [StringHelper::UUID() => [promotionHeading('Nested draft heading')]]));
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();
    $draft = Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts()->status(null)->one();

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))
        ->toThrow(InvalidElementException::class);

    // The canonical's own content was written before the Matrix entry failed,
    // so the rollback must also leave no baseline from it behind.
    expect(promotionStoredRows($f, $canonical))->toBe('[]')
        ->and(promotionStored($canonical, $f['body']))->not->toContain('Draft paragraph')
        ->and(Json::encode(Vizy::$plugin->getContentBaselines()->document($canonical, $f['body'])?->toArray()))->not->toContain('Draft paragraph');
});

it('rejects applying a draft that changes a canonical Matrix entry to add disabled nodes', function() {
    $f = promotionFixture();
    $uid = StringHelper::UUID();
    $owner = Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);
    $owner->setFieldValue($f['builder']->handle, promotionRows($f, [$uid => [promotionParagraph('Canonical row')]]));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    $draft = promotionDraft($owner, $f['builder']->handle, promotionRows($f, [$uid => [promotionHeading('Changed row heading')]]));

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))
        ->toThrow(InvalidElementException::class);
    expect(promotionStoredRows($f, $owner))->toContain('Canonical row')
        ->not->toContain('Changed row heading');
});

it('rejects duplicating a draft whose new Matrix entry adds disabled nodes', function() {
    $f = promotionFixture();
    $canonical = promotionCanonical($f, [promotionParagraph('Canonical')]);
    $draft = promotionDraft($canonical, $f['builder']->handle, promotionRows($f, [
        StringHelper::UUID() => [promotionHeading('Duplicated row heading')],
    ]), true);
    $entries = Entry::find()->sectionId($canonical->sectionId)->status(null)->count();

    expect(fn() => Craft::$app->getElements()->duplicateElement($draft, ['isProvisionalDraft' => false, 'draftId' => null]))
        ->toThrow(InvalidElementException::class);
    expect(Entry::find()->sectionId($canonical->sectionId)->status(null)->count())->toBe($entries);
});

it('rejects publishing an unpublished draft whose Matrix entry adds disabled nodes', function() {
    $f = promotionFixture();
    $draft = promotionNewEntry($f, 'Unpublished Matrix entry', [
        $f['body']->handle => promotionDocument([promotionParagraph('Allowed')]),
        $f['builder']->handle => promotionRows($f, [StringHelper::UUID() => [promotionHeading('Unpublished row heading')]]),
    ]);

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))
        ->toThrow(InvalidElementException::class);
    expect(Entry::find()->id($draft->id)->drafts()->status(null)->exists())->toBeTrue();

    $allowed = promotionNewEntry($f, 'Unpublished allowed Matrix entry', [
        $f['builder']->handle => promotionRows($f, [StringHelper::UUID() => [promotionParagraph('Allowed row')]]),
    ]);
    expect(Craft::$app->getDrafts()->applyDraft($allowed)->getIsDraft())->toBeFalse();
});

it('still saves a draft when Craft publishes a new nested entry created under it', function() {
    $f = promotionFixture();
    $canonical = promotionCanonical($f, [promotionParagraph('Canonical')]);
    $draft = Craft::$app->getDrafts()->createDraft($canonical, Craft::$app->getUser()->getId());

    // A nested entry created in a slideout starts as an unpublished draft owned
    // by the draft, and Craft publishes it in place when the draft is saved.
    $nested = new Entry(['siteId' => $draft->siteId, 'typeId' => $f['rowType']->id, 'fieldId' => $f['builder']->id]);
    $nested->setOwner($draft);
    $nested->setScenario(Element::SCENARIO_ESSENTIALS);
    $nested->setFieldValue($f['body']->handle, promotionDocument([promotionHeading('Slideout heading')]));
    expect(Craft::$app->getDrafts()->saveElementAsDraft($nested, Craft::$app->getUser()->getId(), markAsSaved: false))->toBeTrue();
    Vizy::$plugin->getContentBaselines()->clear();

    $draft = Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts()->status(null)->one();
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($f['builder']->handle, [
        'entries' => [$nested->id => ['type' => $f['rowType']->handle, 'enabled' => true, 'fields' => [
            $f['body']->handle => Json::encode(promotionDocument([promotionHeading('Slideout heading')])),
        ]]],
        'sortOrder' => [$nested->id],
    ]);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    expect(Entry::find()->id($nested->id)->status(null)->exists())->toBeTrue();
    Vizy::$plugin->getContentBaselines()->clear();

    // Publishing the draft still applies the policy to that entry.
    $draft = Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts()->status(null)->one();
    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))
        ->toThrow(InvalidElementException::class);
});

it('rejects applying a draft whose other-site content adds disabled nodes', function() {
    $f = promotionMultisiteFixture();
    [$siteA, $siteB] = $f['sites'];
    $entry = new Entry([
        'sectionId' => $f['section']->id,
        'typeId' => Craft::$app->getEntries()->getEntryTypesBySectionId($f['section']->id)[0]->id,
        'siteId' => $siteA->id,
        'title' => 'Multisite promotion',
        'slug' => 'multisite-promotion-' . strtolower(StringHelper::randomString(6)),
    ]);
    $entry->setFieldValue($f['body']->handle, promotionDocument([promotionParagraph('Canonical')]));
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue(json_encode($entry->getErrors()));
    $siteContent = fn() => promotionStored(Entry::find()->id($entry->id)->siteId($siteB->id)->status(null)->one(), $f['body']);

    // Other-site content that keeps to the policy still publishes.
    $draft = Craft::$app->getDrafts()->createDraft($entry, Craft::$app->getUser()->getId());
    promotionSiteDraft($draft, $siteB->id, $f['body']->handle, [promotionParagraph('Other-site paragraph')]);
    Craft::$app->getDrafts()->applyDraft(Entry::find()->id($draft->id)->siteId($siteA->id)->drafts()->status(null)->one());
    expect($siteContent())->toContain('Other-site paragraph');

    $draft = Craft::$app->getDrafts()->createDraft(Entry::find()->id($entry->id)->siteId($siteA->id)->one(), Craft::$app->getUser()->getId());
    promotionSiteDraft($draft, $siteB->id, $f['body']->handle, [promotionHeading('Other-site heading')]);
    $draft = Entry::find()->id($draft->id)->siteId($siteA->id)->drafts()->status(null)->one();

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))
        ->toThrow(InvalidElementException::class);
    expect(json_encode($draft->getErrors()))->toContain('is not enabled by Editor Config')
        ->and($siteContent())->not->toContain('Other-site heading');
});

it('rejects publishing an unpublished draft whose other-site content adds disabled nodes', function() {
    $f = promotionMultisiteFixture();
    [$siteA, $siteB] = $f['sites'];
    $draft = promotionNewEntry($f, 'Unpublished multisite', [
        $f['body']->handle => promotionDocument([promotionParagraph('Primary site')]),
    ], $siteA->id);
    promotionSiteDraft($draft, $siteB->id, $f['body']->handle, [promotionHeading('Other-site heading')]);
    $draft = Entry::find()->id($draft->id)->siteId($siteA->id)->drafts()->status(null)->one();

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))
        ->toThrow(InvalidElementException::class);
    expect(json_encode($draft->getErrors()))->toContain('is not enabled by Editor Config')
        ->and(Entry::find()->id($draft->id)->siteId($siteA->id)->drafts()->status(null)->exists())->toBeTrue();

    promotionSiteDraft($draft, $siteB->id, $f['body']->handle, [promotionParagraph('Other-site paragraph')]);
    $draft = Entry::find()->id($draft->id)->siteId($siteA->id)->drafts()->status(null)->one();
    expect(Craft::$app->getDrafts()->applyDraft($draft)->getIsDraft())->toBeFalse();
});

it('judges Block Type availability as the draft creator when a draft is published without a user', function() {
    $creator = AssetSpikeFixture::ensureAdminUser();
    $f = promotionGatedFixture($creator->username);
    $owner = Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);
    $owner->setFieldValue($f['body']->handle, promotionDocument([promotionParagraph('Canonical')]));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));

    $allowed = promotionDraft($owner, $f['body']->handle, promotionDocument([promotionBlock($f['types']['allowed'])]));
    $denied = promotionDraft($owner, $f['body']->handle, promotionDocument([promotionBlock($f['types']['denied'])]));
    $orphan = Craft::$app->getDrafts()->createDraft($owner);
    $orphan->setScenario(Element::SCENARIO_ESSENTIALS);
    $orphan->setFieldValue($f['body']->handle, promotionDocument([promotionBlock($f['types']['allowed'])]));
    expect(Craft::$app->getElements()->saveElement($orphan))->toBeTrue(json_encode($orphan->getErrors()));
    $orphan = Entry::find()->id($orphan->id)->siteId($orphan->siteId)->drafts()->status(null)->one();
    Vizy::$plugin->getContentBaselines()->clear();

    // What a queue job, console command or GraphQL token publishing a draft looks like.
    Craft::$app->getUser()->setIdentity(null);

    expect(promotionStored(Craft::$app->getDrafts()->applyDraft($allowed), $f['body']))->toContain($f['types']['allowed']->uid);
    expect(fn() => Craft::$app->getDrafts()->applyDraft($denied))
        ->toThrow(InvalidElementException::class);
    expect(json_encode($denied->getErrors()))->toContain('is not available for this entry or user');

    // A draft with no creator falls back to the current user, and fails closed without one.
    expect(fn() => Craft::$app->getDrafts()->applyDraft($orphan))
        ->toThrow(InvalidElementException::class);
    AssetSpikeFixture::ensureAdminUser();
    expect(promotionStored(Craft::$app->getDrafts()->applyDraft($orphan), $f['body']))->toContain($f['types']['allowed']->uid);
});

it('still publishes drafts and duplicates that keep grandfathered canonical content', function() {
    $f = promotionFixture();
    $canonical = promotionCanonical($f, [promotionParagraph('Existing')]);
    promotionStore($canonical, $f['body'], [promotionHeading('Existing heading')]);
    $canonical = Craft::$app->getElements()->getElementById($canonical->id, Entry::class, $canonical->siteId);

    $draft = promotionDraft($canonical, $f['body']->handle, promotionDocument([
        promotionHeading('Existing heading'),
        promotionParagraph('Added in the draft'),
    ]));
    $published = Craft::$app->getDrafts()->applyDraft($draft);
    expect(promotionStored($published, $f['body']))->toContain('Added in the draft');

    Craft::$app->getRevisions()->createRevision($published, force: true);
    $duplicate = Craft::$app->getElements()->duplicateElement($published);
    expect(promotionStored($duplicate, $f['body']))->toContain('Existing heading');
});

it('accepts a Block Type the publishing user can use when the draft creator cannot', function() {
    $editor = AssetSpikeFixture::ensureAdminUser();
    $creator = promotionUser();
    $f = promotionGatedFixture($editor->username);
    $owner = Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);
    $owner->setFieldValue($f['body']->handle, promotionDocument([promotionParagraph('Canonical')]));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));

    $applied = promotionDraftBy($creator, $owner, $f['body']->handle, promotionDocument([promotionBlock($f['types']['allowed'])]));
    $unattended = promotionDraftBy($creator, $owner, $f['body']->handle, promotionDocument([promotionBlock($f['types']['allowed'])]));

    // An editor who can use the Block Type applies the draft, as in the control panel.
    expect(promotionStored(Craft::$app->getDrafts()->applyDraft($applied), $f['body']))->toContain($f['types']['allowed']->uid);

    // Published with no user, only the creator counts, and the creator can't use it.
    Craft::$app->getUser()->setIdentity(null);
    expect(fn() => Craft::$app->getDrafts()->applyDraft($unattended))
        ->toThrow(InvalidElementException::class);
    expect(json_encode($unattended->getErrors()))->toContain('is not available for this entry or user');
});

it('trusts the published content for later saves in the same request after a draft is applied', function() {
    $creator = AssetSpikeFixture::ensureAdminUser();
    $f = promotionGatedFixture($creator->username);
    $owner = Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);
    $owner->setFieldValue($f['body']->handle, promotionDocument([promotionParagraph('Canonical')]));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    $draft = promotionDraft($owner, $f['body']->handle, promotionDocument([promotionBlock($f['types']['allowed'])]));

    // A job that publishes a draft and then resaves the entry, with no user.
    Craft::$app->getUser()->setIdentity(null);
    Craft::$app->getDrafts()->applyDraft($draft);
    $canonical = Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);

    expect(Craft::$app->getElements()->saveElement($canonical))->toBeTrue(json_encode($canonical->getErrors()));
});

it('keeps baselines from a draft applied inside an outer transaction that rolls back', function() {
    $creator = AssetSpikeFixture::ensureAdminUser();
    $f = promotionGatedFixture($creator->username);
    $owner = Craft::$app->getElements()->getElementById($f['owner']->id, Entry::class, $f['owner']->siteId);
    $owner->setFieldValue($f['body']->handle, promotionDocument([promotionParagraph('Canonical')]));
    expect(Craft::$app->getElements()->saveElement($owner))->toBeTrue(json_encode($owner->getErrors()));
    $draft = promotionDraft($owner, $f['body']->handle, promotionDocument([promotionBlock($f['types']['allowed'])]));
    $baselines = Vizy::$plugin->getContentBaselines();

    Craft::$app->getUser()->setIdentity(null);
    $transaction = Craft::$app->getDb()->beginTransaction();

    try {
        Craft::$app->getDrafts()->applyDraft($draft);
        // A later read inside the same outer transaction.
        $baselines->document(Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId), $f['body']);
    } finally {
        $transaction->rollBack();
    }

    $canonical = Craft::$app->getElements()->getElementById($owner->id, Entry::class, $owner->siteId);

    expect(json_encode($canonical->getFieldValue($f['body']->handle)->toArray()))->not->toContain('vizyBlock')
        ->and(json_encode($baselines->document($canonical, $f['body'])?->toArray()))->not->toContain('vizyBlock');
});
