<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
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
function forkedRowsPost(Entry $draft, \verbb\vizy\fields\VizyField $field, array $document): void
{
    WebControllerHarness::beginWebRequest(['fields' => [$field->handle => Json::encode($document)]], ensureAdmin: false);

    try {
        $draft->setFieldValuesFromRequest('fields');
        expect(Craft::$app->getElements()->saveElement($draft))->toBeTrue(json_encode($draft->getErrors()));
    } finally {
        WebControllerHarness::endWebRequest();
    }
}

function forkedRowsDocument(string $text): string
{
    return Json::encode([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => 2],
        'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
    ]);
}

/** A canonical entry with one Block whose Matrix has the given rows, each with a label and a row Vizy body. */
function forkedRowsCanonical(MatrixSupportFixture $f, string $uid, array $labels): Entry
{
    $entries = [];

    foreach ($labels as $label) {
        $entries[StringHelper::UUID()] = ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => $label,
            $f->rowVizy->handle => forkedRowsDocument("{$label} body"),
        ]];
    }

    return $f->save([$f->block($uid, ['entries' => $entries, 'sortOrder' => array_keys($entries)])]);
}

/**
 * Fork a provisional draft and save the Matrix as the CP posts it before the draft exists: keyed by the
 * canonical rows' UIDs, with only the fields the form sent.
 */
function forkedRowsPostToNewDraft(MatrixSupportFixture $f, Entry $canonical, string $uid, array $posted): Entry
{
    $canonicalRows = $f->rows($uid, $canonical);
    $draft = Craft::$app->getDrafts()->createDraft($canonical, Craft::$app->getUser()->getId(), provisional: true);
    $entries = [];

    foreach ($canonicalRows as $index => $row) {
        $entries['uid:' . $row->uid] = ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => $posted[$index] ?? $row->getFieldValue($f->text->handle),
        ]];
    }

    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => $entries,
        'sortOrder' => array_map(static fn(Entry $row) => $row->uid, $canonicalRows),
    ];
    forkedRowsPost($draft, $f->field, $document);

    return $f->reload($draft);
}

function forkedRowsValues(MatrixSupportFixture $f, string $uid, Entry $owner): array
{
    return array_map(static fn(Entry $row) => [
        $row->getFieldValue($f->text->handle),
        $row->getFieldValue($f->rowVizy->handle)->toArray()['content'][0]['content'][0]['text'] ?? null,
    ], $f->rows($uid, $owner));
}

it('keeps fields the CP did not post on Matrix rows edited before the draft existed', function() {
    $f = new MatrixSupportFixture(rowVizy: true);
    $uid = StringHelper::UUID();
    $canonical = forkedRowsCanonical($f, $uid, ['Row 1', 'Row 2', 'Row 3']);
    $canonicalUids = array_map(static fn(Entry $row) => $row->uid, $f->rows($uid, $canonical));

    $draft = forkedRowsPostToNewDraft($f, $canonical, $uid, [1 => 'Row 2 edited']);
    $draftRows = $f->rows($uid, $draft);

    expect(forkedRowsValues($f, $uid, $draft))->toBe([
        ['Row 1', 'Row 1 body'],
        ['Row 2 edited', 'Row 2 body'],
        ['Row 3', 'Row 3 body'],
    ])
        // The copies take the posted UIDs, so the editor's later posts and the rows' content versions still match.
        ->and(array_map(static fn(Entry $row) => $row->uid, $draftRows))->toBe($canonicalUids);

    $applied = Craft::$app->getDrafts()->applyDraft($draft);

    expect(forkedRowsValues($f, $uid, $f->reload($applied)))->toBe([
        ['Row 1', 'Row 1 body'],
        ['Row 2 edited', 'Row 2 body'],
        ['Row 3', 'Row 3 body'],
    ]);
});

it('still adds new rows and drops removed ones when the draft is forked by the edit', function() {
    $f = new MatrixSupportFixture(rowVizy: true);
    $uid = StringHelper::UUID();
    $canonical = forkedRowsCanonical($f, $uid, ['Row 1', 'Row 2']);
    $canonicalRows = $f->rows($uid, $canonical);
    $draft = Craft::$app->getDrafts()->createDraft($canonical, Craft::$app->getUser()->getId(), provisional: true);
    $newUid = StringHelper::UUID();

    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => [
            'uid:' . $canonicalRows[1]->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [$f->text->handle => 'Row 2']],
            'uid:' . $newUid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [$f->text->handle => 'Row new']],
        ],
        'sortOrder' => [$canonicalRows[1]->uid, $newUid],
    ];
    forkedRowsPost($draft, $f->field, $document);

    expect(forkedRowsValues($f, $uid, $f->reload($draft)))->toBe([
        ['Row 2', 'Row 2 body'],
        ['Row new', null],
    ]);
});

it('accepts the CP\'s first post of Matrix rows with their Vizy content when it forks the draft', function() {
    $f = new MatrixSupportFixture(rowVizy: true);
    $uid = StringHelper::UUID();
    $canonical = forkedRowsCanonical($f, $uid, ['Row 1', 'Row 2']);
    $canonicalRows = $f->rows($uid, $canonical);
    $draft = Craft::$app->getDrafts()->createDraft($canonical, Craft::$app->getUser()->getId(), provisional: true);
    $entries = [];

    // The form was rendered from the canonical entry, so each row's Vizy content carries a version for the canonical row.
    foreach ($canonicalRows as $index => $row) {
        $body = $row->getFieldValue($f->rowVizy->handle)->toArray();
        $body['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $f->rowVizy);

        if ($index === 1) {
            $body['content'][0]['content'][0]['text'] = 'Row 2 body edited';
        }

        $entries['uid:' . $row->uid] = ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => $row->getFieldValue($f->text->handle),
            $f->rowVizy->handle => Json::encode($body),
        ]];
    }

    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => $entries,
        'sortOrder' => array_map(static fn(Entry $row) => $row->uid, $canonicalRows),
    ];
    forkedRowsPost($draft, $f->field, $document);
    $draft = $f->reload($draft);

    expect(forkedRowsValues($f, $uid, $draft))->toBe([
        ['Row 1', 'Row 1 body'],
        ['Row 2', 'Row 2 body edited'],
    ]);
});

it('copies Matrix row fields the current user can\'t edit into drafts', function() {
    $admin = AssetSpikeFixture::ensureAdminUser();
    $f = new MatrixSupportFixture();
    $condition = \craft\elements\User::createCondition();
    $rule = new \craft\elements\conditions\users\AdminConditionRule();
    $rule->value = true;
    $condition->setConditionRules([$rule]);
    $f->rowType->getFieldLayout()->getCustomFieldElements()[0]->setEditCondition($condition);
    expect(Craft::$app->getEntries()->saveEntryType($f->rowType))->toBeTrue();
    $uid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, $f->payload(['Locked row']))]);
    $author = new \craft\elements\User([
        'username' => 'rowcopy' . StringHelper::randomString(6),
        'email' => StringHelper::randomString(8) . '@example.test',
        'active' => true,
        'pending' => false,
    ]);
    expect(Craft::$app->getElements()->saveElement($author))->toBeTrue();
    Craft::$app->getUser()->setIdentity($author);

    try {
        $draft = Craft::$app->getDrafts()->createDraft($f->reload($owner), $author->id, provisional: true);
    } finally {
        Craft::$app->getUser()->setIdentity($admin);
    }

    expect(array_map(fn(Entry $row) => $row->getFieldValue($f->text->handle), $f->rows($uid, $draft)))->toBe(['Locked row']);
});

it('keeps unposted fields on a second Matrix edit in a later request', function() {
    $f = new MatrixSupportFixture(rowVizy: true);
    $uid = StringHelper::UUID();
    $canonical = forkedRowsCanonical($f, $uid, ['Row 1', 'Row 2']);
    $draft = forkedRowsPostToNewDraft($f, $canonical, $uid, [0 => 'Row 1 edited']);

    // Until the page is reloaded, the editor still posts the canonical rows' UIDs.
    $canonicalRows = $f->rows($uid, $canonical);
    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $document['content'][0]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => [
            'uid:' . $canonicalRows[0]->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [$f->text->handle => 'Row 1 edited']],
            'uid:' . $canonicalRows[1]->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [$f->text->handle => 'Row 2 edited']],
        ],
        'sortOrder' => array_map(static fn(Entry $row) => $row->uid, $canonicalRows),
    ];
    forkedRowsPost($draft, $f->field, $document);

    expect(forkedRowsValues($f, $uid, $f->reload($draft)))->toBe([
        ['Row 1 edited', 'Row 1 body'],
        ['Row 2 edited', 'Row 2 body'],
    ]);
});

it('keeps unposted fields when another Block\'s Matrix is edited after the draft was forked', function(bool $titleFirst) {
    $f = new MatrixSupportFixture(rowVizy: true);
    $uidA = StringHelper::UUID();
    $uidB = StringHelper::UUID();
    $rows = function(array $labels) use ($f): array {
        $entries = [];

        foreach ($labels as $label) {
            $entries[StringHelper::UUID()] = ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
                $f->text->handle => $label,
                $f->rowVizy->handle => forkedRowsDocument("{$label} body"),
            ]];
        }

        return ['entries' => $entries, 'sortOrder' => array_keys($entries)];
    };
    $canonical = $f->save([$f->block($uidA, $rows(['A1'])), $f->block($uidB, $rows(['B1']))]);
    $canonicalB = $f->rows($uidB, $canonical);

    if ($titleFirst) {
        // A title edit forks the draft without posting any Matrix rows.
        $draft = Craft::$app->getDrafts()->createDraft($canonical, Craft::$app->getUser()->getId(), provisional: true);
    } else {
        // Block A's Matrix edit forks the draft.
        $draft = forkedRowsPostToNewDraft($f, $canonical, $uidA, [0 => 'A1 edited']);
    }

    $draft = $f->reload($draft);
    $document = $draft->getFieldValue($f->field->handle)->toArray();
    $document['content'][1]['attrs']['fieldSlots'][$f->placementUid] = [
        'entries' => ['uid:' . $canonicalB[0]->uid => ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [
            $f->text->handle => 'B1 edited',
        ]]],
        'sortOrder' => [$canonicalB[0]->uid],
    ];
    forkedRowsPost($draft, $f->field, $document);
    $draft = $f->reload($draft);

    expect(forkedRowsValues($f, $uidB, $draft))->toBe([['B1 edited', 'B1 body']])
        ->and(forkedRowsValues($f, $uidA, $draft))->toBe([[$titleFirst ? 'A1' : 'A1 edited', 'A1 body']]);
})->with(['Matrix edit first' => false, 'title edit first' => true]);
