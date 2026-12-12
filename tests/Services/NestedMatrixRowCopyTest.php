<?php

declare(strict_types=1);

use craft\base\Field;
use craft\elements\Entry;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use Tests\Support\WebControllerHarness;
use verbb\vizy\Vizy;

beforeEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

afterEach(function() {
    WebControllerHarness::endWebRequest();
    Vizy::$plugin->getContentBaselines()->clear();
});

/** Save a draft with a Vizy document posted through Craft's request path, as the CP does. */
function nestedCopyPost(Entry $draft, \verbb\vizy\fields\VizyField $field, array $document): void
{
    WebControllerHarness::beginWebRequest(['fields' => [$field->handle => Json::encode($document)]], ensureAdmin: false);

    try {
        $draft->setFieldValuesFromRequest('fields');
        expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    } finally {
        WebControllerHarness::endWebRequest();
    }
}

/**
 * A Matrix Block whose rows have a Vizy field that allows the same Matrix Block, so a row can hold
 * a Block with its own rows.
 */
function nestedCopyFixture(): MatrixSupportFixture
{
    $f = new MatrixSupportFixture(rowVizy: true);
    $f->rowVizy->blockTypePickerGroups = [['name' => 'Content', 'blockTypeUids' => [$f->blockType->uid]]];
    expect(Craft::$app->getFields()->saveField($f->rowVizy))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    expect(Craft::$app->getFields()->saveLayout($f->rowType->getFieldLayout()))->toBeTrue();
    Craft::$app->getEntries()->refreshEntryTypes();

    return $f;
}

/**
 * Matrix rows for `$f->placementUid`. Each row is a label, or [label, inner Block UID, inner rows] to give
 * the row's Vizy field a Matrix Block with its own rows.
 */
function nestedCopyRows(MatrixSupportFixture $f, array $rows): array
{
    $entries = [];

    foreach ($rows as $row) {
        [$label, $innerUid, $innerRows] = is_array($row) ? $row : [$row, null, null];
        $fields = [$f->text->handle => $label];

        if ($innerUid !== null) {
            $fields[$f->rowVizy->handle] = Json::encode([
                'type' => 'doc',
                'attrs' => ['schemaVersion' => 2],
                'content' => [$f->block($innerUid, nestedCopyRows($f, $innerRows))],
            ]);
        }

        $entries[StringHelper::UUID()] = ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => $fields];
    }

    return ['entries' => $entries, 'sortOrder' => array_keys($entries)];
}

/** The rows of the Matrix Block `$innerUid` in the row Vizy field of the first row of Block `$uid`. */
function nestedCopyInnerRows(MatrixSupportFixture $f, Entry $owner, string $uid, string $innerUid): array
{
    if ($owner->getIsRevision()) {
        // The fixture's reload doesn't include revisions, so read the revision as given.
        $outer = $owner->getFieldValue($f->field->handle);
        $row = $outer->blockElement($outer->findBlock($uid))->getFieldValue($f->matrix->handle)->all()[0];
    } else {
        $row = $f->rows($uid, $owner)[0];
    }

    $document = $row->getFieldValue($f->rowVizy->handle);
    $block = $document->findBlock($innerUid);
    expect($block)->not->toBeNull();

    return $document->blockElement($block)->getFieldValue($f->matrix->handle)->all();
}

function nestedCopyLabels(MatrixSupportFixture $f, array $rows): array
{
    return array_map(static fn(Entry $row) => $row->getFieldValue($f->text->handle), $rows);
}

function nestedCopyIds(array $rows): array
{
    return array_map(static fn(Entry $row) => $row->id, $rows);
}

it('creates drafts of entries with a Matrix Block inside a Matrix row\'s Vizy field, with their own inner rows', function(bool $provisional) {
    $f = nestedCopyFixture();
    $uid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, nestedCopyRows($f, [['Outer', $innerUid, ['Inner A', 'Inner B']]]))]);
    $canonicalInner = nestedCopyInnerRows($f, $owner, $uid, $innerUid);

    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: $provisional);
    $draftInner = nestedCopyInnerRows($f, $draft, $uid, $innerUid);

    expect(nestedCopyLabels($f, $draftInner))->toBe(['Inner A', 'Inner B'])
        ->and(array_intersect(nestedCopyIds($draftInner), nestedCopyIds($canonicalInner)))->toBe([])
        ->and(nestedCopyLabels($f, nestedCopyInnerRows($f, $owner, $uid, $innerUid)))->toBe(['Inner A', 'Inner B']);
})->with(['saved draft' => false, 'provisional draft' => true]);

it('duplicates entries with a Matrix Block inside a Matrix row\'s Vizy field', function() {
    $f = nestedCopyFixture();
    $uid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, nestedCopyRows($f, [['Outer', $innerUid, ['Inner A']]]))]);
    $canonicalInner = nestedCopyInnerRows($f, $owner, $uid, $innerUid);

    $duplicate = Craft::$app->getElements()->duplicateElement($owner);
    $duplicate = $f->reload($duplicate);
    $document = $duplicate->getFieldValue($f->field->handle);
    $duplicateUid = $document->blocks(null)[0]->uid();
    $row = $f->rows($duplicateUid, $duplicate)[0];
    $innerDocument = $row->getFieldValue($f->rowVizy->handle);
    $innerBlock = $innerDocument->blocks(null)[0];
    $duplicateInner = $innerDocument->blockElement($innerBlock)->getFieldValue($f->matrix->handle)->all();

    expect(nestedCopyLabels($f, $duplicateInner))->toBe(['Inner A'])
        ->and(array_intersect(nestedCopyIds($duplicateInner), nestedCopyIds($canonicalInner)))->toBe([]);
});

it('publishes a draft that adds a Matrix Block inside a Matrix row\'s Vizy field', function() {
    $f = nestedCopyFixture();
    $uid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, nestedCopyRows($f, ['Outer']))]);
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId());
    $row = $f->rows($uid, $draft)[0];

    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => ['uid:' . $row->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => 'Outer',
            $f->rowVizy->handle => Json::encode([
                'type' => 'doc',
                'attrs' => ['schemaVersion' => 2],
                'content' => [$f->block($innerUid, nestedCopyRows($f, ['Draft inner']))],
            ]),
        ]]],
        'sortOrder' => [$row->uid],
    ];
    $draft->setFieldValue($f->field->handle, $document);
    expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));

    $applied = Craft::$app->getDrafts()->applyDraft($f->reload($draft));

    expect(nestedCopyLabels($f, nestedCopyInnerRows($f, $f->reload($applied), $uid, $innerUid)))->toBe(['Draft inner']);
});

it('saves new entries with a Matrix Block inside a Matrix row\'s Vizy field in a versioned section', function() {
    $f = nestedCopyFixture();
    $section = $f->owner->getSection();
    $section->enableVersioning = true;
    expect(Craft::$app->getEntries()->saveSection($section))->toBeTrue();
    $uid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();

    $entry = new Entry([
        'sectionId' => $section->id,
        'typeId' => $f->owner->typeId,
        'siteId' => $f->owner->siteId,
        'title' => 'Versioned nested rows',
    ]);
    $entry->setFieldValue($f->field->handle, [
        'type' => 'doc',
        'attrs' => ['schemaVersion' => 2],
        'content' => [$f->block($uid, nestedCopyRows($f, [['Outer', $innerUid, ['Inner A']]]))],
    ]);

    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue(json_encode($entry->getErrors()));

    $revision = Entry::find()->revisionOf($entry->id)->status(null)->one();

    expect($revision)->not->toBeNull()
        ->and(nestedCopyLabels($f, nestedCopyInnerRows($f, $f->reload($entry), $uid, $innerUid)))->toBe(['Inner A'])
        ->and(nestedCopyLabels($f, nestedCopyInnerRows($f, $revision, $uid, $innerUid)))->toBe(['Inner A']);
});

it('copies Matrix Blocks nested three Matrix rows deep into a draft', function() {
    $f = nestedCopyFixture();
    $uid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();
    $deepUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, nestedCopyRows($f, [['Outer', $innerUid, [['Inner', $deepUid, ['Deep A']]]]]))]);

    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId());
    $innerRow = nestedCopyInnerRows($f, $draft, $uid, $innerUid)[0];
    $deepDocument = $innerRow->getFieldValue($f->rowVizy->handle);
    $deepRows = $deepDocument->blockElement($deepDocument->findBlock($deepUid))->getFieldValue($f->matrix->handle)->all();
    $canonicalInnerRow = nestedCopyInnerRows($f, $owner, $uid, $innerUid)[0];
    $canonicalDeepDocument = $canonicalInnerRow->getFieldValue($f->rowVizy->handle);
    $canonicalDeepRows = $canonicalDeepDocument->blockElement($canonicalDeepDocument->findBlock($deepUid))->getFieldValue($f->matrix->handle)->all();

    expect(nestedCopyLabels($f, $deepRows))->toBe(['Deep A'])
        ->and(array_intersect(nestedCopyIds($deepRows), nestedCopyIds($canonicalDeepRows)))->toBe([]);
});

it('saves the CP\'s first post of a row whose Vizy field holds a Matrix Block when it forks the draft', function() {
    $f = nestedCopyFixture();
    $uid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, nestedCopyRows($f, [['Outer', $innerUid, ['Inner A']]]))]);
    $row = $f->rows($uid, $owner)[0];
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true);

    // The form was rendered from the canonical entry: the row's Vizy content names the canonical row's inner anchor.
    $body = $row->getFieldValue($f->rowVizy->handle)->toArray();
    $body['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $f->rowVizy);
    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => ['uid:' . $row->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => 'Outer edited',
            $f->rowVizy->handle => Json::encode($body),
        ]]],
        'sortOrder' => [$row->uid],
    ];
    nestedCopyPost($draft, $f->field, $document);
    $draft = $f->reload($draft);

    expect(nestedCopyLabels($f, $f->rows($uid, $draft)))->toBe(['Outer edited'])
        ->and(nestedCopyLabels($f, nestedCopyInnerRows($f, $draft, $uid, $innerUid)))->toBe(['Inner A'])
        ->and(nestedCopyLabels($f, nestedCopyInnerRows($f, $owner, $uid, $innerUid)))->toBe(['Inner A']);
});

it('saves a later post of a row whose Vizy field holds a Matrix Block when the draft was forked earlier', function() {
    $f = nestedCopyFixture();
    $uid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, nestedCopyRows($f, [['Outer', $innerUid, ['Inner A']]]))]);
    $row = $f->rows($uid, $owner)[0];
    // A title edit forks the draft first, so this post is the page's second, in a later request.
    $draft = $f->reload(Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true));

    $body = $row->getFieldValue($f->rowVizy->handle)->toArray();
    $body['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $f->rowVizy);
    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => ['uid:' . $row->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => 'Outer edited',
            $f->rowVizy->handle => Json::encode($body),
        ]]],
        'sortOrder' => [$row->uid],
    ];
    nestedCopyPost($draft, $f->field, $document);
    $draft = $f->reload($draft);

    expect(nestedCopyLabels($f, $f->rows($uid, $draft)))->toBe(['Outer edited'])
        ->and(nestedCopyLabels($f, nestedCopyInnerRows($f, $draft, $uid, $innerUid)))->toBe(['Inner A'])
        ->and(nestedCopyLabels($f, nestedCopyInnerRows($f, $owner, $uid, $innerUid)))->toBe(['Inner A']);
});

/** A stored Vizy document with one paragraph. */
function nestedCopyText(string $text): string
{
    return Json::encode([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => 2],
        'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
    ]);
}

function nestedCopyBody(Entry $row, \verbb\vizy\fields\VizyField $field): ?string
{
    return $row->getFieldValue($field->handle)->toArray()['content'][0]['content'][0]['text'] ?? null;
}

/** A row's Vizy content as the CP posts it, naming the row it was rendered from. */
function nestedCopyPostedBody(Entry $row, \verbb\vizy\fields\VizyField $field): array
{
    $body = $row->getFieldValue($field->handle)->toArray();
    $body['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $field);

    return $body;
}

/** Matrix rows as the CP posts them, keyed by the UIDs of the rows the form was rendered from. */
function nestedCopyPosted(\craft\models\EntryType $type, array $rows, callable $fields): array
{
    $entries = [];

    foreach ($rows as $index => $row) {
        $entries['uid:' . $row->uid] = ['type' => $type->handle, 'enabled' => '1', 'fields' => $fields($row, $index)];
    }

    return ['entries' => $entries, 'sortOrder' => array_map(static fn(Entry $row) => $row->uid, $rows)];
}

function nestedCopyPostRows(MatrixSupportFixture $f, Entry $draft, array $posted): Entry
{
    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = $posted;
    nestedCopyPost($draft, $f->field, $document);

    return $f->reload($draft);
}

/** An entry whose row holds a Matrix Block with inner rows that each have a label and Vizy text. */
function nestedCopyInnerBodies(MatrixSupportFixture $f, string $uid, string $innerUid, array $labels): Entry
{
    $rows = nestedCopyRows($f, $labels);

    foreach ($labels as $index => $label) {
        $rows['entries'][$rows['sortOrder'][$index]]['fields'][$f->rowVizy->handle] = nestedCopyText("{$label} body");
    }

    $outer = nestedCopyRows($f, ['Outer']);
    $outer['entries'][$outer['sortOrder'][0]]['fields'][$f->rowVizy->handle] = Json::encode([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => 2],
        'content' => [$f->block($innerUid, $rows)],
    ]);

    return $f->save([$f->block($uid, $outer)]);
}

it('keeps fields the CP did not post on inner rows edited before the page is reloaded', function(bool $laterRequest) {
    $f = nestedCopyFixture();
    $uid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();
    $owner = nestedCopyInnerBodies($f, $uid, $innerUid, ['Inner A', 'Inner B']);
    $row = $f->rows($uid, $owner)[0];
    $inner = nestedCopyInnerRows($f, $owner, $uid, $innerUid);
    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true);
    $values = fn(Entry $entry) => array_map(
        fn(Entry $item) => [$item->getFieldValue($f->text->handle), nestedCopyBody($item, $f->rowVizy)],
        nestedCopyInnerRows($f, $entry, $uid, $innerUid),
    );

    foreach ($laterRequest ? ['Inner B first', 'Inner B edited'] : ['Inner B edited'] as $label) {
        $body = nestedCopyPostedBody($row, $f->rowVizy);
        $body['content'][0]['attrs']['fieldSlots'][$f->placementUid] = nestedCopyPosted($f->rowType, $inner, fn(Entry $item, int $index) => [
            $f->text->handle => $index === 1 ? $label : $item->getFieldValue($f->text->handle),
        ]);
        $draft = nestedCopyPostRows($f, $draft, nestedCopyPosted($f->rowType, [$row], fn() => [
            $f->text->handle => 'Outer',
            $f->rowVizy->handle => Json::encode($body),
        ]));
    }

    expect($values($draft))->toBe([['Inner A', 'Inner A body'], ['Inner B edited', 'Inner B body']])
        ->and($values($owner))->toBe([['Inner A', 'Inner A body'], ['Inner B', 'Inner B body']]);

    $draftUids = array_map(fn(Entry $item) => $item->uid, nestedCopyInnerRows($f, $draft, $uid, $innerUid));
    $applied = $f->reload(Craft::$app->getDrafts()->applyDraft($draft));

    // Published rows still get their own identities.
    expect($values($applied))->toBe([['Inner A', 'Inner A body'], ['Inner B edited', 'Inner B body']])
        ->and(array_intersect($draftUids, array_map(fn(Entry $item) => $item->uid, nestedCopyInnerRows($f, $applied, $uid, $innerUid))))->toBe([]);
})->with(['first edit' => false, 'second edit' => true]);

it('keeps inner row fields the author can\'t edit, and ignores values posted for them', function() {
    $admin = AssetSpikeFixture::ensureAdminUser();
    $f = nestedCopyFixture();
    $condition = \craft\elements\User::createCondition();
    $rule = new \craft\elements\conditions\users\AdminConditionRule();
    $rule->value = true;
    $condition->setConditionRules([$rule]);
    $f->rowType->getFieldLayout()->getCustomFieldElements()[0]->setEditCondition($condition);
    expect(Craft::$app->getEntries()->saveEntryType($f->rowType))->toBeTrue();
    $uid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();
    $owner = nestedCopyInnerBodies($f, $uid, $innerUid, ['Locked']);
    $section = Craft::$app->getEntries()->getSectionById($owner->sectionId);
    $author = new \craft\elements\User([
        'username' => 'nestedcopy' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();
    Craft::$app->getUserPermissions()->saveUserPermissions($author->id, [
        'accessCp',
        'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
        "viewEntries:$section->uid",
        "viewPeerEntries:$section->uid",
        "saveEntries:$section->uid",
        "savePeerEntries:$section->uid",
    ]);
    $row = $f->rows($uid, $owner)[0];
    $inner = nestedCopyInnerRows($f, $owner, $uid, $innerUid);
    Craft::$app->getUser()->setIdentity($author);

    try {
        $draft = Craft::$app->getDrafts()->createDraft($f->reload($owner), $author->id, provisional: true);
        $body = nestedCopyPostedBody($row, $f->rowVizy);
        $body['content'][0]['attrs']['fieldSlots'][$f->placementUid] = nestedCopyPosted($f->rowType, $inner, function(Entry $item) use ($f) {
            $innerBody = nestedCopyPostedBody($item, $f->rowVizy);
            $innerBody['content'][0]['content'][0]['text'] = 'Edited body';

            return [$f->text->handle => 'Forged', $f->rowVizy->handle => Json::encode($innerBody)];
        });
        $draft = nestedCopyPostRows($f, $draft, nestedCopyPosted($f->rowType, [$row], fn() => [$f->rowVizy->handle => Json::encode($body)]));
    } finally {
        Craft::$app->getUser()->setIdentity($admin);
    }

    $saved = nestedCopyInnerRows($f, $draft, $uid, $innerUid)[0];

    expect($saved->getFieldValue($f->text->handle))->toBe('Locked')
        ->and(nestedCopyBody($saved, $f->rowVizy))->toBe('Edited body')
        ->and(nestedCopyLabels($f, $f->rows($uid, $draft)))->toBe(['Outer']);
})->skip(fn() => version_compare(Craft::$app->getVersion(), '5.12.0', '<'), 'Craft applies field conditions to posted nested entries from 5.12.');

it('saves rows nested three Matrix rows deep, edited before the page is reloaded', function() {
    $f = nestedCopyFixture();
    $uid = StringHelper::UUID();
    $innerUid = StringHelper::UUID();
    $deepUid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, nestedCopyRows($f, [['Outer', $innerUid, [['Inner', $deepUid, ['Deep A', 'Deep B']]]]]))]);
    $row = $f->rows($uid, $owner)[0];
    $inner = nestedCopyInnerRows($f, $owner, $uid, $innerUid)[0];
    $deep = function(Entry $innerRow) use ($f, $deepUid): array {
        $document = $innerRow->getFieldValue($f->rowVizy->handle);

        return $document->blockElement($document->findBlock($deepUid))->getFieldValue($f->matrix->handle)->all();
    };
    $deepRows = $deep($inner);
    $draft = $f->reload(Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true));

    $innerBody = nestedCopyPostedBody($inner, $f->rowVizy);
    $innerBody['content'][0]['attrs']['fieldSlots'][$f->placementUid] = nestedCopyPosted($f->rowType, $deepRows, fn(Entry $item, int $index) => [
        $f->text->handle => $index === 1 ? 'Deep B edited' : 'Deep A',
    ]);
    $body = nestedCopyPostedBody($row, $f->rowVizy);
    $body['content'][0]['attrs']['fieldSlots'][$f->placementUid] = nestedCopyPosted($f->rowType, [$inner], fn() => [
        $f->text->handle => 'Inner',
        $f->rowVizy->handle => Json::encode($innerBody),
    ]);
    $draft = nestedCopyPostRows($f, $draft, nestedCopyPosted($f->rowType, [$row], fn() => [
        $f->text->handle => 'Outer',
        $f->rowVizy->handle => Json::encode($body),
    ]));

    expect(nestedCopyLabels($f, $deep(nestedCopyInnerRows($f, $draft, $uid, $innerUid)[0])))->toBe(['Deep A', 'Deep B edited'])
        ->and(nestedCopyLabels($f, $deep(nestedCopyInnerRows($f, $owner, $uid, $innerUid)[0])))->toBe(['Deep A', 'Deep B']);
});

it('keeps fields the CP did not post on entries of a Matrix field in a row, edited before the page is reloaded', function(bool $withBody) {
    $f = new MatrixSupportFixture(nested: true, nestedVizy: true);
    $uid = StringHelper::UUID();
    $nested = [];

    foreach (['Nested A', 'Nested B'] as $label) {
        $nested[StringHelper::UUID()] = ['type' => $f->innerType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => $label,
            $f->innerVizy->handle => nestedCopyText("{$label} body"),
        ]];
    }

    $rows = nestedCopyRows($f, ['Outer']);
    $rows['entries'][$rows['sortOrder'][0]]['fields'][$f->nestedMatrix->handle] = [
        'entries' => array_combine(array_map(static fn(string $key) => "uid:{$key}", array_keys($nested)), $nested),
        'sortOrder' => array_keys($nested),
    ];
    $owner = $f->save([$f->block($uid, $rows)]);
    $row = $f->rows($uid, $owner)[0];
    $nestedRows = fn(Entry $entry) => $f->rows($uid, $entry)[0]->getFieldValue($f->nestedMatrix->handle)->all();
    $values = fn(Entry $entry) => array_map(
        fn(Entry $item) => [$item->getFieldValue($f->text->handle), nestedCopyBody($item, $f->innerVizy)],
        $nestedRows($entry),
    );
    $canonical = $nestedRows($owner);
    $draft = $f->reload(Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true));

    $draft = nestedCopyPostRows($f, $draft, nestedCopyPosted($f->rowType, [$row], fn() => [
        $f->text->handle => 'Outer',
        $f->nestedMatrix->handle => nestedCopyPosted($f->innerType, $canonical, fn(Entry $item, int $index) => array_filter([
            $f->text->handle => $index === 1 ? 'Nested B edited' : 'Nested A',
            $f->innerVizy->handle => $withBody ? Json::encode(nestedCopyPostedBody($item, $f->innerVizy)) : null,
        ])),
    ]));

    expect($values($draft))->toBe([['Nested A', 'Nested A body'], ['Nested B edited', 'Nested B body']])
        ->and($values($owner))->toBe([['Nested A', 'Nested A body'], ['Nested B', 'Nested B body']])
        ->and($values($f->reload(Craft::$app->getDrafts()->applyDraft($draft))))->toBe([['Nested A', 'Nested A body'], ['Nested B edited', 'Nested B body']]);
})->with(['without their Vizy content' => false, 'with their Vizy content' => true]);

/**
 * An entry with a Matrix Block whose row has two entries in its own Matrix field. The first is enabled,
 * and its Vizy field holds a Matrix Block with the row "Deep" when `$deep` is set. The second is disabled.
 */
function nestedCopyEntries(MatrixSupportFixture $f, bool $deep): Entry
{
    $f->innerVizy->blockTypePickerGroups = [['name' => 'Content', 'blockTypeUids' => [$f->blockType->uid]]];
    expect(Craft::$app->getFields()->saveField($f->innerVizy))->toBeTrue();
    Craft::$app->getFields()->refreshFields();
    expect(Craft::$app->getFields()->saveLayout($f->innerType->getFieldLayout()))->toBeTrue();
    Craft::$app->getEntries()->refreshEntryTypes();

    $body = $deep
        ? Json::encode(['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [$f->block(StringHelper::UUID(), nestedCopyRows($f, ['Deep']))]])
        : nestedCopyText('Body');
    $nested = [
        StringHelper::UUID() => ['type' => $f->innerType->handle, 'enabled' => '1', 'fields' => [$f->text->handle => 'Nested', $f->innerVizy->handle => $body]],
        StringHelper::UUID() => ['type' => $f->innerType->handle, 'enabled' => '', 'fields' => [$f->text->handle => 'Disabled']],
    ];
    $rows = nestedCopyRows($f, ['Outer']);
    $rows['entries'][$rows['sortOrder'][0]]['fields'][$f->nestedMatrix->handle] = [
        'entries' => array_combine(array_map(static fn(string $key) => "uid:{$key}", array_keys($nested)), $nested),
        'sortOrder' => array_keys($nested),
    ];

    return $f->save([$f->block(StringHelper::UUID(), $rows)]);
}

/** The entries in the Matrix field of the first row of an entry's first Block, as stored. */
function nestedCopyEntryRows(MatrixSupportFixture $f, Entry $owner): array
{
    $document = $owner->getFieldValue($f->field->handle);
    $row = $document->blockElement($document->blocks(null)[0])->getFieldValue($f->matrix->handle)->all()[0];

    return Entry::find()->ownerId($row->id)->fieldId($f->nestedMatrix->id)->siteId($row->siteId)->status(null)
        ->revisions($owner->getIsRevision() ? null : false)->orderBy(['sortOrder' => SORT_ASC])->all();
}

/** Each entry's label, whether it's enabled, and the labels of the Matrix rows in its Vizy field. */
function nestedCopyEntryState(MatrixSupportFixture $f, Entry $owner): array
{
    return array_map(static function(Entry $entry) use ($f): array {
        $document = $entry->getFieldValue($f->innerVizy->handle);
        $block = $document?->blocks(null)[0] ?? null;

        return [
            $entry->getFieldValue($f->text->handle),
            $entry->enabled,
            $block ? nestedCopyLabels($f, $document->blockElement($block)->getFieldValue($f->matrix->handle)->all()) : [],
        ];
    }, nestedCopyEntryRows($f, $owner));
}

it('copies a Matrix Block in the Vizy field of an entry in a row\'s own Matrix field, and disabled entries', function(string $copy, bool $deep) {
    $f = new MatrixSupportFixture(nested: true, nestedVizy: true);
    $owner = nestedCopyEntries($f, $deep);
    $expected = [['Nested', true, $deep ? ['Deep'] : []], ['Disabled', false, []]];
    expect(nestedCopyEntryState($f, $owner))->toBe($expected);

    if ($copy === 'duplicate') {
        $target = $f->reload(Craft::$app->getElements()->duplicateElement($owner));
    } elseif (str_contains($copy, 'revision')) {
        $revisionId = Craft::$app->getRevisions()->createRevision($owner, Craft::$app->getUser()->getId(), force: true);
        $target = Entry::find()->id($revisionId)->revisions()->status(null)->one();
    } else {
        $target = $f->reload(Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId()));
    }

    expect(nestedCopyEntryState($f, $target))->toBe($expected)
        ->and(array_intersect(nestedCopyIds(nestedCopyEntryRows($f, $target)), nestedCopyIds(nestedCopyEntryRows($f, $owner))))->toBe([]);

    if ($copy === 'published draft') {
        expect(nestedCopyEntryState($f, $f->reload(Craft::$app->getDrafts()->applyDraft($target))))->toBe($expected);
    }

    if ($copy === 'restored revision') {
        $changed = $f->save([$f->block($owner->getFieldValue($f->field->handle)->blocks(null)[0]->uid(), nestedCopyRows($f, ['Replaced']))], $f->reload($owner));
        expect(nestedCopyEntryState($f, $changed))->toBe([]);
        Craft::$app->getRevisions()->revertToRevision($target, Craft::$app->getUser()->getId());
    }

    expect(nestedCopyEntryState($f, $f->reload($owner)))->toBe($expected);
})->with(['draft', 'published draft', 'duplicate', 'revision', 'restored revision'])->with(['with a Matrix Block' => true, 'without one' => false]);

it('copies each site\'s content of entries in a row\'s own Matrix field', function(string $copy, bool $deep) {
    [$siteA, $siteB] = VizyFixtureFactory::ensureSites(2);
    $f = new MatrixSupportFixture(nested: true, nestedVizy: true, fieldTranslationMethod: Field::TRANSLATION_METHOD_NONE);
    $owner = nestedCopyEntries($f, $deep);
    $onSite = static fn(Entry $entry, int $siteId): Entry => Entry::find()->id($entry->id)->siteId($siteId)->status(null)->drafts(null)->provisionalDrafts(null)->one();
    $translated = nestedCopyEntryRows($f, $onSite($owner, $siteB->id))[0];
    $translated->setFieldValue($f->text->handle, 'Nested B');
    expect(Craft::$app->getElements()->saveElement($translated, propagate: false))->toBeTrue();

    $state = static fn(Entry $entry): array => [nestedCopyEntryState($f, $onSite($entry, $siteA->id)), nestedCopyEntryState($f, $onSite($entry, $siteB->id))];
    $expected = [
        [['Nested', true, $deep ? ['Deep'] : []], ['Disabled', false, []]],
        [['Nested B', true, $deep ? ['Deep'] : []], ['Disabled', false, []]],
    ];
    expect($state($owner))->toBe($expected);
    $owner = $f->reload($owner);

    if ($copy === 'duplicate') {
        expect($state(Craft::$app->getElements()->duplicateElement($owner)))->toBe($expected);

        return;
    }

    $draft = Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId());
    expect($state($draft))->toBe($expected)
        ->and($state(Craft::$app->getDrafts()->applyDraft($f->reload($draft))))->toBe($expected);
})->with(['draft', 'duplicate'])->with(['with a Matrix Block' => true, 'without one' => false]);

it('saves a Matrix Block in the Vizy field of an entry in a row\'s own Matrix field, edited before the page is reloaded', function() {
    $f = new MatrixSupportFixture(nested: true, nestedVizy: true);
    $owner = nestedCopyEntries($f, true);
    $uid = $owner->getFieldValue($f->field->handle)->blocks(null)[0]->uid();
    $row = $f->rows($uid, $owner)[0];
    $entries = nestedCopyEntryRows($f, $owner);
    $document = $entries[0]->getFieldValue($f->innerVizy->handle);
    $deepRows = $document->blockElement($document->blocks(null)[0])->getFieldValue($f->matrix->handle)->all();
    $draft = $f->reload(Craft::$app->getDrafts()->createDraft($owner, Craft::$app->getUser()->getId(), provisional: true));

    $body = nestedCopyPostedBody($entries[0], $f->innerVizy);
    $body['content'][0]['attrs']['fieldSlots'][$f->placementUid] = nestedCopyPosted($f->rowType, $deepRows, fn() => [$f->text->handle => 'Deep edited']);
    $posted = nestedCopyPosted($f->innerType, $entries, fn(Entry $item, int $index) => $index === 0
        ? [$f->text->handle => 'Nested', $f->innerVizy->handle => Json::encode($body)]
        : [$f->text->handle => 'Disabled']);
    $posted['entries']['uid:' . $entries[1]->uid]['enabled'] = '';
    $draft = nestedCopyPostRows($f, $draft, nestedCopyPosted($f->rowType, [$row], fn() => [
        $f->text->handle => 'Outer',
        $f->nestedMatrix->handle => $posted,
    ]));
    $edited = [['Nested', true, ['Deep edited']], ['Disabled', false, []]];

    expect(nestedCopyEntryState($f, $draft))->toBe($edited)
        ->and(nestedCopyEntryState($f, $f->reload($owner)))->toBe([['Nested', true, ['Deep']], ['Disabled', false, []]])
        ->and(nestedCopyEntryState($f, $f->reload(Craft::$app->getDrafts()->applyDraft($draft))))->toBe($edited);
});
