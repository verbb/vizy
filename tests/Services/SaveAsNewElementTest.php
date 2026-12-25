<?php

declare(strict_types=1);

use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\Vizy;

// "Save as a new event" in Solspace Calendar, like Craft's older edit forms, posts the
// saved element's form without its ID. Craft gets a new element with no `duplicateOf`,
// holding a document and version tokens that were issued for the original.
function saveAsNewDocument(MatrixSupportFixture $f, Entry $original, bool $postRows = true): array
{
    $document = $original->getFieldValue($f->field->handle)->toArray();
    $document['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($original, $f->field);

    foreach ($document['content'] as $index => $node) {
        if (!$postRows || ($node['type'] ?? null) !== 'vizyBlock' || !isset($node['attrs']['matrixAnchorUid'])) {
            continue;
        }

        $entries = [];
        foreach ($f->rows($node['attrs']['blockUid'], $original) as $row) {
            $fields = [$f->text->handle => $row->getFieldValue($f->text->handle)];
            if ($f->rowVizy) {
                $rowDocument = $row->getFieldValue($f->rowVizy->handle)->toArray();
                $rowDocument['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $f->rowVizy);
                $fields[$f->rowVizy->handle] = Json::encode($rowDocument);
            }
            $entries['uid:' . $row->uid] = ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => $fields];
        }
        $document['content'][$index]['attrs']['fieldSlots'][$f->placementUid] = [
            'entries' => $entries,
            'sortOrder' => array_map(static fn(string $key) => substr($key, 4), array_keys($entries)),
        ];
    }

    return $document;
}

function saveAsNewEntry(MatrixSupportFixture $f, Entry $original, array $document, bool $validate = true): Entry
{
    $copy = new Entry([
        'sectionId' => $original->sectionId, 'typeId' => $original->typeId,
        'siteId' => $original->siteId, 'title' => 'Saved as new',
    ]);
    $copy->setFieldValueFromRequest($f->field->handle, Json::encode($document));
    expect(Craft::$app->getElements()->saveElement($copy, $validate))->toBeTrue(Json::encode($copy->getErrors()));

    return $f->reload($copy);
}

function saveAsNewLabels(MatrixSupportFixture $f, string $blockUid, Entry $owner): array
{
    return array_map(static fn(Entry $row) => $row->getFieldValue($f->text->handle), $f->rows($blockUid, $owner));
}

beforeEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

afterEach(function() {
    AssetSpikeFixture::ensureAdminUser();
});

it('saves an existing element\'s submitted content as a new element', function(bool $validate) {
    $f = new MatrixSupportFixture();
    $uid = StringHelper::UUID();
    $original = $f->save([$f->block($uid)]);
    $document = saveAsNewDocument($f, $original);

    $copy = saveAsNewEntry($f, $original, $document, $validate);

    expect($copy->id)->not->toBe($original->id)
        ->and($copy->getFieldValue($f->field->handle)->findBlock($uid))->not->toBeNull()
        ->and($copy->getFieldValue($f->field->handle)->toArray()['attrs'])->not->toHaveKey('_storageToken');
})->with(['validated' => true, 'not validated' => false]);

it('gives the new element its own Matrix rows', function(bool $postRows, bool $validate) {
    $f = new MatrixSupportFixture();
    $uid = StringHelper::UUID();
    $original = $f->save([$f->block($uid, $f->payload(['One', 'Two']))]);
    $rowIds = array_column($f->rows($uid), 'id');

    $copy = saveAsNewEntry($f, $original, saveAsNewDocument($f, $original, $postRows), $validate);

    expect(saveAsNewLabels($f, $uid, $copy))->toBe(['One', 'Two'])
        ->and(array_intersect(array_column($f->rows($uid, $copy), 'id'), $rowIds))->toBe([])
        ->and($copy->getFieldValue($f->field->handle)->findBlock($uid)->matrixAnchorUid())
        ->not->toBe($f->reload($original)->getFieldValue($f->field->handle)->findBlock($uid)->matrixAnchorUid());

    // Editing the new rows must leave the original's alone.
    $row = $f->rows($uid, $copy)[0];
    $row->setFieldValue($f->text->handle, 'Changed');
    expect(Craft::$app->getElements()->saveElement($row))->toBeTrue()
        ->and(saveAsNewLabels($f, $uid, $copy))->toBe(['Changed', 'Two'])
        ->and(saveAsNewLabels($f, $uid, $original))->toBe(['One', 'Two'])
        ->and(array_column($f->rows($uid, $original), 'id'))->toBe($rowIds);
})->with([
    'posted rows' => [true, true],
    'posted rows, not validated' => [true, false],
    'rows the editor never loaded' => [false, true],
    'rows the editor never loaded, not validated' => [false, false],
]);

it('keeps edits, additions and removals made to the rows before saving as new', function() {
    $f = new MatrixSupportFixture();
    $uid = StringHelper::UUID();
    $original = $f->save([$f->block($uid, $f->payload(['One', 'Two']))]);
    $document = saveAsNewDocument($f, $original);
    $slots = &$document['content'][0]['attrs']['fieldSlots'][$f->placementUid];
    $keys = array_keys($slots['entries']);
    $slots['entries'][$keys[0]]['fields'][$f->text->handle] = 'One edited';
    unset($slots['entries'][$keys[1]]);
    $slots['sortOrder'] = [$slots['sortOrder'][0], $added = StringHelper::UUID()];
    $slots['entries']['uid:' . $added] = ['type' => $f->rowType->handle, 'enabled' => '1', 'fields' => [$f->text->handle => 'Three']];
    unset($slots);

    $copy = saveAsNewEntry($f, $original, $document);

    expect(saveAsNewLabels($f, $uid, $copy))->toBe(['One edited', 'Three'])
        ->and(saveAsNewLabels($f, $uid, $original))->toBe(['One', 'Two']);
});

it('saves Vizy content inside the Matrix rows as new', function(bool $postRows) {
    $f = new MatrixSupportFixture(rowVizy: true);
    $uid = StringHelper::UUID();
    $payload = $f->payload(['One']);
    $payload['entries'][array_key_first($payload['entries'])]['fields'][$f->rowVizy->handle] = Json::encode([
        'type' => 'doc', 'attrs' => ['schemaVersion' => 2],
        'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Row body']]]],
    ]);
    $original = $f->save([$f->block($uid, $payload)]);

    $copy = saveAsNewEntry($f, $original, saveAsNewDocument($f, $original, $postRows));

    expect(Json::encode($f->rows($uid, $copy)[0]->getFieldValue($f->rowVizy->handle)->toArray()))->toContain('Row body');
})->with(['posted rows' => true, 'rows the editor never loaded' => false]);

it('copies Matrix rows inside a hosted Vizy field', function(bool $validate) {
    $f = new MatrixSupportFixture();
    $uid = StringHelper::UUID();
    $original = $f->save([$f->hostedBlock(StringHelper::UUID(), [$f->block($uid, $f->payload(['Hosted']))])]);

    $copy = saveAsNewEntry($f, $original, saveAsNewDocument($f, $original, false), $validate);

    $labels = static function(Entry $owner) use ($f, $uid): array {
        $document = $f->reload($owner)->getFieldValue($f->field->handle);
        foreach (verbb\vizy\document\DocumentWalk::blocks($document) as $block) {
            if ($block->uid() === $uid) {
                $rows = $block->document()->blockElement($block)->getFieldValue($f->matrix->handle)->all();
                return array_map(static fn(Entry $row) => [$row->id, $row->getFieldValue($f->text->handle)], $rows);
            }
        }
        return [];
    };
    expect(array_column($labels($copy), 1))->toBe(['Hosted'])
        ->and($labels($copy)[0][0])->not->toBe($labels($original)[0][0]);
})->with(['validated' => true, 'not validated' => false]);

it('saves as new on every site', function(bool $postRows) {
    $sites = VizyFixtureFactory::ensureSites(2);
    $f = new MatrixSupportFixture();
    $uid = StringHelper::UUID();
    $original = $f->save([$f->block($uid, $f->payload(['One', 'Two']))]);

    $copy = saveAsNewEntry($f, $original, saveAsNewDocument($f, $original, $postRows));

    foreach ($sites as $site) {
        $localized = Entry::find()->id($copy->id)->siteId($site->id)->status(null)->one();
        expect($localized)->not->toBeNull()
            ->and(saveAsNewLabels($f, $uid, $localized))->toBe(['One', 'Two']);
    }
    expect(saveAsNewLabels($f, $uid, $original))->toBe(['One', 'Two']);
})->with(['posted rows' => true, 'rows the editor never loaded' => false]);

it('saves Vizy content in the element\'s own Matrix field as new', function() {
    $f = new MatrixSupportFixture(rowVizy: true);
    $entryType = $f->owner->getType();
    $layout = $entryType->getFieldLayout();
    $tabs = $layout->getTabs();
    $tabs[0]->setElements([...$tabs[0]->getElements(), new CustomField($f->matrix)]);
    $layout->setTabs($tabs);
    $entryType->setFieldLayout($layout);
    expect(Craft::$app->getEntries()->saveEntryType($entryType))->toBeTrue();
    Craft::$app->getFields()->refreshFields();

    $body = ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Native row body']]],
    ]];
    $rows = static fn(string $uid, array $document) => ['entries' => ['uid:' . $uid => [
        'type' => $f->rowType->handle, 'enabled' => '1',
        'fields' => [$f->text->handle => 'Native', $f->rowVizy->handle => Json::encode($document)],
    ]], 'sortOrder' => [$uid]];
    $original = $f->reload();
    $original->setFieldValueFromRequest($f->matrix->handle, $rows(StringHelper::UUID(), $body));
    expect(Craft::$app->getElements()->saveElement($original))->toBeTrue();
    $row = $f->reload($original)->getFieldValue($f->matrix->handle)->one();
    $body['attrs']['_storageToken'] = Vizy::$plugin->getContentVersions()->issue($row, $f->rowVizy);

    $copy = new Entry([
        'sectionId' => $original->sectionId, 'typeId' => $original->typeId, 'siteId' => $original->siteId, 'title' => 'Saved as new',
    ]);
    $copy->setFieldValueFromRequest($f->matrix->handle, $rows($row->uid, $body));
    expect(Craft::$app->getElements()->saveElement($copy))->toBeTrue(Json::encode($copy->getErrors()));

    $copied = $f->reload($copy)->getFieldValue($f->matrix->handle)->one();
    expect($copied->id)->not->toBe($row->id)
        ->and(Json::encode($copied->getFieldValue($f->rowVizy->handle)->toArray()))->toContain('Native row body');
});

it('saves as new after the original changed, without touching the newer content', function() {
    $f = new MatrixSupportFixture();
    $uid = StringHelper::UUID();
    $original = $f->save([$f->block($uid, $f->payload(['Opened']))]);
    $document = saveAsNewDocument($f, $original);
    $f->save([$f->block($uid, $f->payload(['Newer']))], $original);

    $copy = saveAsNewEntry($f, $original, $document);

    expect(saveAsNewLabels($f, $uid, $copy))->toBe(['Opened'])
        ->and(saveAsNewLabels($f, $uid, $original))->toBe(['Newer']);
});

it('still rejects another element\'s version when saving an element that already exists', function() {
    $f = new MatrixSupportFixture();
    $original = $f->save([$f->block(StringHelper::UUID())]);
    $other = saveAsNewEntry($f, $original, ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => []]);
    $other->setFieldValueFromRequest($f->field->handle, Json::encode(saveAsNewDocument($f, $original)));

    expect(fn() => Craft::$app->getElements()->saveElement($other, false))
        ->toThrow(RuntimeException::class, 'belongs to another owner');
});

it('still rejects another element\'s version when publishing a draft in place', function() {
    $f = new MatrixSupportFixture();
    $original = $f->save([$f->block(StringHelper::UUID())]);
    $draft = new Entry([
        'sectionId' => $original->sectionId, 'typeId' => $original->typeId, 'siteId' => $original->siteId, 'title' => 'Draft',
    ]);
    expect(Craft::$app->getDrafts()->saveElementAsDraft($draft, Craft::$app->getUser()->getId(), markAsSaved: false))->toBeTrue();
    $draft->setFieldValueFromRequest($f->field->handle, Json::encode(saveAsNewDocument($f, $original)));

    expect(fn() => Craft::$app->getDrafts()->applyDraft($draft))
        ->toThrow(RuntimeException::class, 'belongs to another owner');
});

it('does not copy rows from an element the author cannot view', function() {
    $f = new MatrixSupportFixture();
    $uid = StringHelper::UUID();
    $original = $f->save([$f->block($uid, $f->payload(['Private']))]);
    $document = saveAsNewDocument($f, $original, false);
    $suffix = StringHelper::randomString(6);
    $author = new User(['username' => 'saveasnew' . $suffix, 'email' => "saveasnew{$suffix}@example.test", 'active' => true]);
    expect(Craft::$app->getElements()->saveElement($author, false))->toBeTrue();
    Craft::$app->getUser()->setIdentity($author);

    expect(fn() => saveAsNewEntry($f, $original, $document, false))
        ->toThrow(RuntimeException::class, 'could not be resolved');
});
