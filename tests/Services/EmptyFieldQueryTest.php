<?php

declare(strict_types=1);

use craft\behaviors\CustomFieldBehavior;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Json;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\Vizy;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\helpers\FieldPlacements;

/**
 * Craft's `:empty:` and `:notempty:` and the "is empty" and "has a value" filters only treat a
 * stored NULL as empty, so a field cleared of all content must store NULL, as Craft's own fields
 * do, to agree with `isEmpty()`.
 */
function emptyFieldEntry(string $title, ?string $document = null): Entry
{
    $field = VizyFixtureFactory::vizyField();
    CustomFieldBehavior::$fieldHandles[$field->handle] = true;

    return VizyFixtureFactory::entry($title, $document ?? VizyFixtureFactory::paragraphDocument('Hello'));
}

function emptyFieldSave(Entry $entry, mixed $value): Entry
{
    $field = VizyFixtureFactory::vizyField();
    Vizy::$plugin->getContentBaselines()->clear();
    $entry = Entry::find()->id($entry->id)->siteId($entry->siteId)->status(null)->one();
    $entry->setFieldValue($field->handle, $value);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue(json_encode($entry->getErrors()));

    return Entry::find()->id($entry->id)->siteId($entry->siteId)->status(null)->one();
}

function emptyFieldStored(Entry $entry): mixed
{
    $content = (new Query())
        ->select('content')
        ->from(Table::ELEMENTS_SITES)
        ->where(['elementId' => $entry->id, 'siteId' => $entry->siteId])
        ->scalar();
    $content = is_string($content) ? Json::decode($content) : ($content ?? []);

    return $content[FieldPlacements::uid($entry, VizyFixtureFactory::vizyField())] ?? null;
}

function emptyFieldMatches(Entry $entry, string $param): bool
{
    $handle = VizyFixtureFactory::vizyField()->handle;

    return Entry::find()->id($entry->id)->siteId($entry->siteId)->status(null)->$handle($param)->exists();
}

it('stores a cleared field as null so :empty: agrees with isEmpty()', function(mixed $cleared) {
    $field = VizyFixtureFactory::vizyField();
    $entry = emptyFieldSave(emptyFieldEntry('Cleared Vizy field'), $cleared);

    expect($entry->getFieldValue($field->handle)->isEmpty())->toBeTrue()
        ->and(emptyFieldStored($entry))->toBeNull()
        ->and(emptyFieldMatches($entry, ':empty:'))->toBeTrue()
        ->and(emptyFieldMatches($entry, ':notempty:'))->toBeFalse();
})->with([
    'null' => [null],
    'an empty content list' => [['type' => 'doc', 'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION], 'content' => []]],
    'the control panel’s cleared editor' => [['type' => 'doc', 'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION]]],
]);

it('keeps an entry whose field was never filled empty when only its title changes', function() {
    $field = VizyFixtureFactory::vizyField();
    $entry = emptyFieldEntry('Untouched Vizy field', Json::encode(['type' => 'doc', 'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION], 'content' => []]));
    expect(emptyFieldMatches($entry, ':empty:'))->toBeTrue();

    Vizy::$plugin->getContentBaselines()->clear();
    $entry = Entry::find()->id($entry->id)->siteId($entry->siteId)->status(null)->one();
    $entry->title = 'Retitled Vizy field';
    // The control panel posts the untouched editor's empty document with every save.
    $entry->setFieldValue($field->handle, ['type' => 'doc', 'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION]]);
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue(json_encode($entry->getErrors()));

    expect(emptyFieldStored($entry))->toBeNull()
        ->and(emptyFieldMatches($entry, ':empty:'))->toBeTrue()
        ->and($entry->getFieldValue($field->handle)->isEmpty())->toBeTrue();
});

it('still stores content and authored blank paragraphs', function() {
    $withText = emptyFieldEntry('Vizy field with text');
    expect(emptyFieldStored($withText))->not->toBeNull()
        ->and(emptyFieldMatches($withText, ':notempty:'))->toBeTrue()
        ->and(emptyFieldMatches($withText, ':empty:'))->toBeFalse();

    $blank = emptyFieldSave(emptyFieldEntry('Vizy field with a blank paragraph'), [
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [['type' => 'paragraph']],
    ]);
    $stored = emptyFieldStored($blank);
    $stored = is_string($stored) ? Json::decode($stored) : $stored;

    expect($stored['content'] ?? null)->toBe([['type' => 'paragraph']])
        ->and(emptyFieldMatches($blank, ':notempty:'))->toBeTrue();
});
