<?php

declare(strict_types=1);

use craft\base\Element;
use craft\elements\Entry;
use craft\elements\User;
use craft\errors\InvalidElementException;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\Vizy;
use verbb\vizy\document\InvalidDocumentException;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\elements\Block;
use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;

/**
 * Craft copies a non-translatable Vizy field to every site the owner is in, and
 * each copy is checked again on save. A link to an entry that only exists in the
 * site being saved must not block those copies, while new links the author
 * can't use are still refused.
 */
function multisiteReferenceFixture(string $translationMethod = VizyField::TRANSLATION_METHOD_NONE): array
{
    [$siteA, $siteB] = VizyFixtureFactory::ensureSites(2);
    $field = new VizyField([
        'name' => 'Multisite references',
        'handle' => 'multisiteReferences' . StringHelper::randomString(6),
        'editorConfig' => 'standard',
        'translationMethod' => $translationMethod,
    ]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue(json_encode($field->getErrors()));
    $section = VizyFixtureFactory::multisiteSection($field, 2, [$siteA, $siteB]);
    $owner = VizyFixtureFactory::entryOnSite($section, $field, $siteA, 'Multisite reference owner', VizyFixtureFactory::paragraphDocument('Intro'));
    $target = VizyFixtureFactory::entryInSiteOnlySection($siteA, 'Regional news');
    Vizy::$plugin->getContentBaselines()->clear();

    return compact('siteA', 'siteB', 'field', 'section', 'owner', 'target');
}

function multisiteReferenceDocument(array $linkAttrs, string $text = 'regional news'): array
{
    return [
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => 'Read the '],
                ['type' => 'text', 'text' => $text, 'marks' => [['type' => 'link', 'attrs' => $linkAttrs]]],
            ],
        ]],
    ];
}

function multisiteReferenceEntryLink(Entry $target, string $siteMode = 'current', ?Site $site = null): array
{
    return [
        'type' => 'entry',
        'targetUid' => $target->uid,
        'siteMode' => $siteMode,
        'siteUid' => $site?->uid,
        'value' => null,
        'suffix' => null,
        'newWindow' => false,
    ];
}

function multisiteReferenceOwner(array $f, int $siteId): Entry
{
    return Entry::find()->id($f['owner']->id)->siteId($siteId)->status(null)->one();
}

/** Mirrors the control panel's elements/save, which validates every site of a multi-site entry. */
function multisiteReferenceCpSave(Entry $entry): bool
{
    $entry->setScenario(Element::SCENARIO_LIVE);
    $saved = Craft::$app->getElements()->saveElement($entry, crossSiteValidate: true);
    Vizy::$plugin->getContentBaselines()->clear();

    return $saved;
}

/** Mirrors elements/save-draft followed by elements/apply-draft. */
function multisiteReferenceCpApplyDraft(Entry $canonical, string $handle, array $document): Entry
{
    $draft = Craft::$app->getDrafts()->createDraft($canonical, Craft::$app->getUser()->getId(), provisional: true);
    $draft->setScenario(Element::SCENARIO_ESSENTIALS);
    $draft->setFieldValue($handle, $document);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    $draft = Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts()->provisionalDrafts(null)->status(null)->one();
    $draft->setScenario(Element::SCENARIO_LIVE);
    expect(Craft::$app->getElements()->saveElement($draft, crossSiteValidate: true))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();

    return Craft::$app->getDrafts()->applyDraft($draft);
}

function multisiteReferenceAuthor(array $f): User
{
    $author = new User([
        'username' => 'multisiteref' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();

    // Craft only saves permissions it has registered, and it registered them before the test sites existed.
    $permissions = Craft::$app->getUserPermissions();

    foreach (['_allPermissions', '_allPermissionNames'] as $property) {
        (new ReflectionProperty($permissions, $property))->setValue($permissions, null);
    }

    $section = $f['section'];
    $permissions->saveUserPermissions($author->id, [
        'accessCp',
        "editSite:{$f['siteA']->uid}",
        "editSite:{$f['siteB']->uid}",
        "viewEntries:$section->uid",
        "saveEntries:$section->uid",
        "viewPeerEntries:$section->uid",
        "savePeerEntries:$section->uid",
    ]);

    return User::find()->id($author->id)->one();
}

beforeEach(function() {
    Craft::$app->getUser()->setIdentity(AssetSpikeFixture::ensureAdminUser());
});

afterEach(function() {
    Craft::$app->getUser()->setIdentity(AssetSpikeFixture::ensureAdminUser());
    Vizy::$plugin->getContentBaselines()->clear();
});

it('saves a link to an entry in one site only in a field copied to other sites', function(Closure $link) {
    $f = multisiteReferenceFixture();
    $document = multisiteReferenceDocument($link($f));

    $owner = multisiteReferenceOwner($f, $f['siteA']->id);
    $owner->setFieldValue($f['field']->handle, $document);
    expect(multisiteReferenceCpSave($owner))->toBeTrue(json_encode($owner->getErrors()));

    $copy = multisiteReferenceOwner($f, $f['siteB']->id)->getFieldValue($f['field']->handle);
    expect(json_encode($copy->toArray()))->toContain('regional news');

    // A new entry is copied to every site as it's created.
    $entry = new Entry([
        'sectionId' => $f['section']->id,
        'typeId' => $f['owner']->typeId,
        'siteId' => $f['siteA']->id,
        'title' => 'New multisite owner',
        'slug' => 'multisite-owner-' . strtolower(StringHelper::randomString(6)),
    ]);
    $entry->setFieldValue($f['field']->handle, $document);
    expect(multisiteReferenceCpSave($entry))->toBeTrue(json_encode($entry->getErrors()));
})->with([
    'an Entry link following the site' => [fn(array $f) => multisiteReferenceEntryLink($f['target'])],
    'the control panel’s fixed-site link' => [fn(array $f) => [
        'type' => 'url',
        'value' => $f['target']->getUrl() . '#entry:' . $f['target']->id,
        'siteMode' => 'fixed',
        'siteUid' => $f['siteA']->uid,
        'newWindow' => false,
    ]],
    'a Vizy 3 entry link' => [fn(array $f) => [
        'type' => 'url',
        'value' => $f['target']->getUrl() . '#entry:' . $f['target']->id,
        'newWindow' => false,
    ]],
    'a reference tag' => [fn(array $f) => [
        'type' => 'url',
        'value' => '{entry:' . $f['target']->id . ':url}',
        'newWindow' => false,
    ]],
]);

it('renders the link in its own site and plain text where the entry is missing', function() {
    $f = multisiteReferenceFixture();
    $owner = multisiteReferenceOwner($f, $f['siteA']->id);
    $owner->setFieldValue($f['field']->handle, multisiteReferenceDocument(multisiteReferenceEntryLink($f['target'])));
    expect(multisiteReferenceCpSave($owner))->toBeTrue(json_encode($owner->getErrors()));

    $htmlA = (string)multisiteReferenceOwner($f, $f['siteA']->id)->getFieldValue($f['field']->handle)->render();
    $htmlB = (string)multisiteReferenceOwner($f, $f['siteB']->id)->getFieldValue($f['field']->handle)->render();

    expect($htmlA)->toContain('>regional news</a>')
        ->and($htmlB)->toContain('regional news')
        ->and($htmlB)->not->toContain('</a>');
});

it('applies drafts and publishes new entries that link to an entry in one site only', function() {
    $f = multisiteReferenceFixture();
    $document = multisiteReferenceDocument(multisiteReferenceEntryLink($f['target']));

    $canonical = multisiteReferenceCpApplyDraft(multisiteReferenceOwner($f, $f['siteA']->id), $f['field']->handle, $document);
    expect(json_encode($canonical->getFieldValue($f['field']->handle)->toArray()))->toContain($f['target']->uid);

    // The control panel creates a new entry as an unpublished draft and publishes it.
    $entry = new Entry([
        'sectionId' => $f['section']->id,
        'typeId' => $f['owner']->typeId,
        'siteId' => $f['siteA']->id,
        'title' => 'Unpublished multisite owner',
        'slug' => 'multisite-owner-' . strtolower(StringHelper::randomString(6)),
    ]);
    $entry->setScenario(Element::SCENARIO_ESSENTIALS);
    $entry->setFieldValue($f['field']->handle, $document);
    expect(Craft::$app->getDrafts()->saveElementAsDraft($entry, Craft::$app->getUser()->getId()))->toBeTrue(json_encode($entry->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();
    $draft = Entry::find()->id($entry->id)->siteId($f['siteA']->id)->drafts()->status(null)->one();
    $draft->setScenario(Element::SCENARIO_LIVE);
    $draft->propagateRequired = true;
    expect(Craft::$app->getElements()->saveElement($draft, crossSiteValidate: true))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();
    $draft->propagateRequired = false;

    expect(Craft::$app->getDrafts()->applyDraft($draft)->getIsDraft())->toBeFalse();
});

it('creates entries with a translatable field linking to an entry in one site only', function() {
    $f = multisiteReferenceFixture(VizyField::TRANSLATION_METHOD_SITE);
    $entry = new Entry([
        'sectionId' => $f['section']->id,
        'typeId' => $f['owner']->typeId,
        'siteId' => $f['siteA']->id,
        'title' => 'Translatable multisite owner',
        'slug' => 'multisite-owner-' . strtolower(StringHelper::randomString(6)),
    ]);
    $entry->setFieldValue($f['field']->handle, multisiteReferenceDocument(multisiteReferenceEntryLink($f['target'])));

    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue(json_encode($entry->getErrors()));
});

it('still refuses a new link to an entry the author can’t view in a multi-site field', function() {
    $f = multisiteReferenceFixture();
    $document = multisiteReferenceDocument(multisiteReferenceEntryLink($f['target']));
    Craft::$app->getUser()->setIdentity(multisiteReferenceAuthor($f));

    $owner = multisiteReferenceOwner($f, $f['siteA']->id);
    $owner->setFieldValue($f['field']->handle, $document);
    expect(multisiteReferenceCpSave($owner))->toBeFalse()
        ->and(json_encode($owner->getErrors()))->toContain('unavailable for this field or user');

    // Saving without validation still fails closed when the content row is written.
    $owner = multisiteReferenceOwner($f, $f['siteA']->id);
    $owner->setFieldValue($f['field']->handle, $document);
    expect(fn() => Craft::$app->getElements()->saveElement($owner, false))
        ->toThrow(InvalidDocumentException::class, 'unavailable for this field or user');

    expect(json_encode(multisiteReferenceOwner($f, $f['siteB']->id)->getFieldValue($f['field']->handle)->toArray()))
        ->not->toContain($f['target']->uid);
});

it('still refuses new links to a site the entry isn’t in', function(Closure $link) {
    $f = multisiteReferenceFixture();
    $owner = multisiteReferenceOwner($f, $f['siteA']->id);
    $owner->setFieldValue($f['field']->handle, multisiteReferenceDocument($link($f)));

    expect(multisiteReferenceCpSave($owner))->toBeFalse()
        ->and(json_encode($owner->getErrors()))->toContain('unavailable for this field or user');

    // The other site's copy is checked against the site it names too.
    $owner = multisiteReferenceOwner($f, $f['siteA']->id);
    $owner->setFieldValue($f['field']->handle, multisiteReferenceDocument($link($f)));
    expect(fn() => Craft::$app->getElements()->saveElement($owner, false))
        ->toThrow(InvalidDocumentException::class, 'unavailable for this field or user');
})->with([
    'an Entry link fixed to the other site' => [fn(array $f) => multisiteReferenceEntryLink($f['target'], 'fixed', $f['siteB'])],
    'a Vizy 3 entry link naming the other site' => [fn(array $f) => [
        'type' => 'url',
        'value' => '#entry:' . $f['target']->id . '@' . $f['siteB']->id,
        'newWindow' => false,
    ]],
    'a URL link fixed to the other site' => [fn(array $f) => [
        'type' => 'url',
        'value' => '#entry:' . $f['target']->id,
        'siteMode' => 'fixed',
        'siteUid' => $f['siteB']->uid,
        'newWindow' => false,
    ]],
]);

it('still refuses a new link to a trashed entry in a multi-site field', function() {
    $f = multisiteReferenceFixture();
    expect(Craft::$app->getElements()->deleteElement($f['target']))->toBeTrue();
    $owner = multisiteReferenceOwner($f, $f['siteA']->id);
    $owner->setFieldValue($f['field']->handle, multisiteReferenceDocument(multisiteReferenceEntryLink($f['target'])));

    expect(multisiteReferenceCpSave($owner))->toBeFalse()
        ->and(json_encode($owner->getErrors()))->toContain('unavailable for this field or user');
});

/** The multi-site fixture with a Block Type whose Vizy field is nested in the copied field. */
function multisiteReferenceNestedFixture(): array
{
    [$siteA, $siteB] = VizyFixtureFactory::ensureSites(2);
    $suffix = StringHelper::randomString(6);
    $nested = new VizyField([
        'name' => 'Nested references',
        'handle' => 'nestedReferences' . $suffix,
        'editorConfig' => 'standard',
    ]);
    expect(Craft::$app->getFields()->saveField($nested))->toBeTrue(json_encode($nested->getErrors()));

    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $tab = new FieldLayoutTab(['uid' => StringHelper::UUID(), 'name' => 'Content', 'layout' => $layout]);
    $placement = new CustomField($nested);
    $placement->uid = StringHelper::UUID();
    $tab->setElements([$placement]);
    $layout->setTabs([$tab]);
    $type = new BlockType(['uid' => StringHelper::UUID(), 'name' => 'Nested links', 'handle' => 'nestedLinks' . $suffix]);
    $type->setFieldLayout($layout);
    expect(Vizy::$plugin->getBlockTypes()->saveBlockType($type))->toBeTrue();

    $field = new VizyField([
        'name' => 'Multisite Blocks',
        'handle' => 'multisiteBlocks' . $suffix,
        'editorConfig' => 'standard',
        'richTextOnly' => false,
        'blockTypePickerGroups' => [['name' => 'Content', 'blockTypeUids' => [$type->uid]]],
    ]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue(json_encode($field->getErrors()));
    $section = VizyFixtureFactory::multisiteSection($field, 2, [$siteA, $siteB]);
    $owner = VizyFixtureFactory::entryOnSite($section, $field, $siteA, 'Nested reference owner', VizyFixtureFactory::paragraphDocument('Intro'));
    $target = VizyFixtureFactory::entryInSiteOnlySection($siteA, 'Nested regional news');
    Vizy::$plugin->getContentBaselines()->clear();

    return compact('siteA', 'siteB', 'field', 'section', 'owner', 'target', 'type') + ['placementUid' => $placement->uid];
}

function multisiteReferenceBlockDocument(array $f, array $linkAttrs): array
{
    return [
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'vizyBlock',
            'attrs' => [
                'blockUid' => StringHelper::UUID(),
                'blockTypeUid' => $f['type']->uid,
                'enabled' => true,
                'fieldSlots' => [$f['placementUid'] => multisiteReferenceDocument($linkAttrs)],
            ],
        ]],
    ];
}

it('saves, applies and publishes a link in a nested field to an entry in one site only', function() {
    $f = multisiteReferenceNestedFixture();
    $document = fn() => multisiteReferenceBlockDocument($f, multisiteReferenceEntryLink($f['target']));

    $owner = multisiteReferenceOwner($f, $f['siteA']->id);
    $owner->setFieldValue($f['field']->handle, $document());
    expect(multisiteReferenceCpSave($owner))->toBeTrue(json_encode($owner->getErrors()));

    $canonical = multisiteReferenceCpApplyDraft(multisiteReferenceOwner($f, $f['siteA']->id), $f['field']->handle, $document());
    expect(json_encode($canonical->getFieldValue($f['field']->handle)->toArray()))->toContain($f['target']->uid);

    $entry = new Entry([
        'sectionId' => $f['section']->id,
        'typeId' => $f['owner']->typeId,
        'siteId' => $f['siteA']->id,
        'title' => 'Unpublished nested owner',
        'slug' => 'nested-owner-' . strtolower(StringHelper::randomString(6)),
    ]);
    $entry->setScenario(Element::SCENARIO_ESSENTIALS);
    $entry->setFieldValue($f['field']->handle, $document());
    expect(Craft::$app->getDrafts()->saveElementAsDraft($entry, Craft::$app->getUser()->getId()))->toBeTrue(json_encode($entry->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();
    $draft = Entry::find()->id($entry->id)->siteId($f['siteA']->id)->drafts()->status(null)->one();
    $draft->setScenario(Element::SCENARIO_LIVE);
    $draft->propagateRequired = true;
    expect(Craft::$app->getElements()->saveElement($draft, crossSiteValidate: true))->toBeTrue(json_encode($draft->getErrors()));
    Vizy::$plugin->getContentBaselines()->clear();
    $draft->propagateRequired = false;

    expect(Craft::$app->getDrafts()->applyDraft($draft)->getIsDraft())->toBeFalse();
});

it('still refuses an unavailable link in a nested field', function(string $case) {
    $f = multisiteReferenceNestedFixture();

    if ($case === 'author') {
        Craft::$app->getUser()->setIdentity(multisiteReferenceAuthor($f));
        $link = multisiteReferenceEntryLink($f['target']);
    } else {
        $link = multisiteReferenceEntryLink($f['target'], 'fixed', $f['siteB']);
    }

    $owner = multisiteReferenceOwner($f, $f['siteA']->id);
    $owner->setFieldValue($f['field']->handle, multisiteReferenceBlockDocument($f, $link));

    expect(multisiteReferenceCpSave($owner))->toBeFalse()
        ->and(json_encode($owner->getErrors()))->toContain('unavailable for this field or user');
})->with(['author', 'fixed to the other site']);

it('refuses a slug reference that is another entry the author can’t view in the other site', function() {
    $f = multisiteReferenceFixture();
    $handle = 'slugRefs' . StringHelper::randomString(6);
    $entryType = new EntryType(['name' => 'Slug refs ' . $handle, 'handle' => $handle, 'hasTitleField' => true]);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    $section = new Section([
        'name' => 'Slug refs ' . $handle,
        'handle' => $handle,
        'type' => Section::TYPE_CHANNEL,
        'propagationMethod' => Section::PROPAGATION_METHOD_NONE,
        'enableVersioning' => false,
    ]);
    $section->setEntryTypes([$entryType]);
    $section->setSiteSettings(array_map(static fn(Site $site) => new Section_SiteSettings([
        'siteId' => $site->id,
        'enabledByDefault' => true,
        'hasUrls' => true,
        'uriFormat' => $handle . '/{slug}',
        'template' => '',
    ]), [$f['siteA'], $f['siteB']]));
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue(json_encode($section->getErrors()));

    $author = multisiteReferenceAuthor($f);
    $permissions = Craft::$app->getUserPermissions();
    $permissions->saveUserPermissions($author->id, [
        ...$permissions->getPermissionsByUserId($author->id),
        "viewEntries:$section->uid",
    ]);
    $slugEntry = function(Site $site, int $authorId) use ($section, $entryType): Entry {
        $entry = new Entry(['sectionId' => $section->id, 'typeId' => $entryType->id, 'siteId' => $site->id, 'title' => 'Launch', 'slug' => 'launch']);
        $entry->setAuthorIds([$authorId]);
        expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue(json_encode($entry->getErrors()));

        return $entry;
    };
    // The author's own entry on site 1, and another author's entry with the same slug on site 2.
    $slugEntry($f['siteA'], $author->id);
    $slugEntry($f['siteB'], AssetSpikeFixture::ensureAdminUser()->id);

    Craft::$app->getUser()->setIdentity(User::find()->id($author->id)->one());
    $owner = multisiteReferenceOwner($f, $f['siteA']->id);
    $owner->setFieldValue($f['field']->handle, multisiteReferenceDocument([
        'type' => 'url',
        'value' => '{entry:' . $handle . '/launch:url}',
        'newWindow' => false,
    ]));

    expect(fn() => Craft::$app->getElements()->saveElement($owner))
        ->toThrow(InvalidDocumentException::class, 'unavailable for this field or user');
});
