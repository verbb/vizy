<?php

declare(strict_types=1);

use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\document\DocumentParser;
use verbb\vizy\document\DocumentSerializer;
use verbb\vizy\legacy\LegacyDocumentConversionException;
use verbb\vizy\legacy\Vizy3DocumentAdapter;
use verbb\vizy\Vizy;

function legacyMigrationParagraph(string $text): array
{
    return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
}

function legacyMigrationBlock(string $id, string $type, array $fields = [], array $values = []): array
{
    return ['type' => 'vizyBlock', 'attrs' => [
        'id' => $id,
        'enabled' => true,
        'collapsed' => null,
        'values' => ['type' => $type, 'content' => ['fields' => $fields]] + $values,
    ]];
}

function legacyMigrationMap(): array
{
    return ['type-card' => ['blockTypeUid' => StringHelper::UUID(), 'placementUids' => ['heading' => StringHelper::UUID()]]];
}

/** The warnings logged while `$callback` runs. */
function legacyMigrationWarnings(callable $callback): array
{
    $logged = count(Craft::getLogger()->messages);
    $callback();

    return array_values(array_filter(
        array_map(static fn(array $message) => (string)$message[0], array_slice(Craft::getLogger()->messages, $logged)),
        static fn(string $message) => str_contains($message, 'Vizy 3 block'),
    ));
}

it('keeps Vizy 3 Blocks of a removed Block Type as unsupported content without failing the field', function() {
    $map = legacyMigrationMap();
    $removed = legacyMigrationBlock('removed', 'type-removed', ['quote' => 'Kept']);
    $legacy = [legacyMigrationParagraph('Before'), $removed, legacyMigrationBlock('card', 'type-card', ['heading' => 'Title'])];
    $converted = null;
    $warnings = legacyMigrationWarnings(function() use ($legacy, $map, &$converted) {
        $converted = (new Vizy3DocumentAdapter())->convert($legacy, $map, 'the “body” field');
    });

    expect($warnings)->toBe(['Preserved Vizy 3 block at content.1 in the “body” field as unsupported content, because its Block Type “type-removed” was removed before the upgrade.'])
        ->and($converted['content'][1])->toBe(['type' => 'vizy3Block', 'attrs' => $removed['attrs']]);

    $document = (new DocumentParser())->parse($converted);

    expect((string)$document->render())->toContain('Before')->not->toContain('Kept')
        ->and(array_map(static fn($block) => $block->uid(), $document->blocks(null)))->toBe(['card'])
        ->and((new DocumentSerializer())->serialize($document)['content'][1])->toBe($converted['content'][1]);
});

it('keeps a Vizy 3 Block with a value for a removed field, and the value', function() {
    $map = legacyMigrationMap();
    $stale = StringHelper::UUID();
    $legacy = [legacyMigrationBlock('card', 'type-card', ['heading' => 'Title', $stale => 'Old subtitle', 'removedEmpty' => ''])];
    $converted = null;
    $warnings = legacyMigrationWarnings(function() use ($legacy, $map, &$converted) {
        $converted = (new Vizy3DocumentAdapter())->convert($legacy, $map);
    });

    expect($warnings)->toBe(["Kept the value of Vizy 3 block field “{$stale}” at content.0 without a field, because its Block Type “type-card” had no such field when it was upgraded."]);

    $document = (new DocumentParser())->parse($converted);

    expect($document->blocks()[0]->rawFieldValues())->toBe([$map['type-card']['placementUids']['heading'] => 'Title', $stale => 'Old subtitle'])
        ->and((new DocumentSerializer())->serialize($document)['content'])->toBe($converted['content']);
});

it('gives Vizy 3 Blocks that share an ID their own stable IDs', function() {
    $map = legacyMigrationMap();
    $legacy = [
        legacyMigrationBlock('shared', 'type-card', ['heading' => 'One']),
        legacyMigrationBlock('shared', 'type-card', ['heading' => 'Two']),
        ['type' => 'blockquote', 'content' => [legacyMigrationBlock('shared', 'type-card', ['heading' => 'Three'])]],
    ];
    $convert = static fn() => (new DocumentParser())->parse((new Vizy3DocumentAdapter())->convert($legacy, $map));
    $uids = static fn($document) => array_map(static fn($block) => $block->uid(), $document->blocks());
    $document = $convert();

    expect($uids($document))->toHaveCount(3)
        ->and($uids($document)[0])->toBe('shared')
        ->and(array_unique($uids($document)))->toHaveCount(3)
        ->and($uids($convert()))->toBe($uids($document))
        ->and(array_map(static fn($block) => $block->rawFieldValue($map['type-card']['placementUids']['heading']), $document->blocks()))->toBe(['One', 'Two', 'Three']);
});

it('keeps a repeated Vizy 3 Block that shares Matrix rows with the first as unsupported content', function() {
    $anchor = ['matrixAnchorUid' => StringHelper::UUID()];
    $legacy = [
        legacyMigrationBlock('shared', 'type-card', [], $anchor),
        legacyMigrationBlock('shared', 'type-card', [], $anchor),
    ];
    $converted = null;
    $warnings = legacyMigrationWarnings(function() use ($legacy, &$converted) {
        $converted = (new Vizy3DocumentAdapter())->convert($legacy, legacyMigrationMap());
    });

    expect($warnings)->toBe(['Preserved Vizy 3 block at content.1 as unsupported content, because it shares its ID “shared” and Matrix rows with an earlier block.'])
        ->and($converted['content'][0]['attrs']['matrixAnchorUid'])->toBe($anchor['matrixAnchorUid'])
        ->and($converted['content'][1])->toBe(['type' => 'vizy3Block', 'attrs' => $legacy[1]['attrs']]);
});

it('still refuses Vizy 4 Blocks in a bare node list', function() {
    expect(fn() => (new Vizy3DocumentAdapter())->convert([['type' => 'vizyBlock', 'attrs' => [
        'blockUid' => StringHelper::UUID(), 'blockTypeUid' => StringHelper::UUID(), 'enabled' => true, 'fieldSlots' => [],
    ]]], legacyMigrationMap()))->toThrow(LegacyDocumentConversionException::class, 'missing instance ID');
});

it('saves an edited field that still has Vizy 3 Blocks of a removed Block Type', function() {
    $entry = VizyFixtureFactory::entry('Removed legacy Block owner');
    $field = VizyFixtureFactory::vizyField();
    $bare = [legacyMigrationParagraph('Before'), legacyMigrationBlock('removed', 'type-removed', ['quote' => 'Kept', 'cite' => null])];
    $baseline = Vizy::$plugin->getDocuments()->normalizeDetached($bare, []);

    // The editor sends the placeholder's original node back without its null attributes.
    $posted = $baseline->toArray();
    unset($posted['content'][1]['attrs']['collapsed']);
    $posted['content'][0] = legacyMigrationParagraph('Edited');
    $candidate = (new DocumentParser())->parse(Json::decode(Json::encode($posted)), $entry, $field);

    expect(Vizy::$plugin->getEditorManifests()->validateCapabilities($candidate, $field, $baseline))->toBe([]);
});
