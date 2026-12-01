<?php

declare(strict_types=1);

use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Json;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\Vizy;
use verbb\vizy\helpers\FieldPlacements;

/**
 * Before 4.2, a list item that started with a block was stored with the whole item wrapped in one
 * paragraph, which the editor could only show as unsupported content.
 */
function listItemHealStored(Entry $entry): array
{
    $content = (new Query())
        ->select('content')
        ->from(Table::ELEMENTS_SITES)
        ->where(['elementId' => $entry->id, 'siteId' => $entry->siteId])
        ->scalar();
    $content = is_string($content) ? Json::decode($content) : $content;
    $value = $content[FieldPlacements::uid($entry, VizyFixtureFactory::vizyField())];

    return is_string($value) ? Json::decode($value) : $value;
}

it('stores the unlocked shape the next time a damaged list item is saved', function() {
    $field = VizyFixtureFactory::vizyField();
    $entry = VizyFixtureFactory::entry('Damaged list item');
    $damaged = [
        'type' => 'doc',
        'attrs' => ['schemaVersion' => 2],
        'content' => [['type' => 'bulletList', 'content' => [
            ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'One']]]]],
            ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [
                ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Two']]],
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Body']]],
            ]]]],
        ]]],
    ];

    // Write the damaged shape as an earlier release stored it.
    $placement = FieldPlacements::uid($entry, $field);
    $row = (new Query())->select('content')->from(Table::ELEMENTS_SITES)
        ->where(['elementId' => $entry->id, 'siteId' => $entry->siteId])->scalar();
    $row = is_string($row) ? Json::decode($row) : $row;
    $row[$placement] = Json::encode($damaged);
    Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS_SITES, ['content' => $row], [
        'elementId' => $entry->id,
        'siteId' => $entry->siteId,
    ])->execute();
    Vizy::$plugin->getContentBaselines()->clear();
    expect(listItemHealStored($entry)['content'][0]['content'][1]['content'][0]['content'][0]['type'])->toBe('heading');

    // The control panel posts the document the editor loaded.
    $loaded = Entry::find()->id($entry->id)->siteId($entry->siteId)->status(null)->one();
    $loaded->setFieldValue($field->handle, $loaded->getFieldValue($field->handle)->toArray());
    $loaded->setScenario(Element::SCENARIO_LIVE);
    expect(Craft::$app->getElements()->saveElement($loaded))->toBeTrue(json_encode($loaded->getErrors()));

    $item = listItemHealStored($entry)['content'][0]['content'][1];
    expect(array_column($item['content'], 'type'))->toBe(['paragraph', 'heading', 'paragraph'])
        ->and($item['content'][0])->toBe(['type' => 'paragraph'])
        ->and($item['content'][1]['content'][0]['text'])->toBe('Two');
});
