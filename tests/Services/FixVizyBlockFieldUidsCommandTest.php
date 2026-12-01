<?php

declare(strict_types=1);

use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\console\controllers\ContentController;
use verbb\vizy\fields\VizyField;
use verbb\vizy\Vizy;

/**
 * Promotes a Vizy 3 field with one Plain Text placement, and stores the given bare Vizy 3 Block
 * field values on a new entry, as an upgraded site holds them until the entry is next saved.
 */
function vizy3BlockFieldUidsFixture(callable $blockFields): array
{
    $suffix = StringHelper::randomString(6);
    $fieldUid = StringHelper::UUID();
    $innerFieldUid = StringHelper::UUID();
    $legacyTypeId = 'type-' . StringHelper::randomString(10);
    $layoutUid = StringHelper::UUID();
    $placementUid = StringHelper::UUID();
    $innerHandle = 'heading' . $suffix;
    $projectConfig = Craft::$app->getProjectConfig();
    $projectConfig->set("fields.{$innerFieldUid}", [
        'type' => craft\fields\PlainText::class,
        'name' => 'Heading',
        'handle' => $innerHandle,
        'translationMethod' => 'none',
        'translationKeyFormat' => null,
        'instructions' => null,
        'settings' => [],
    ]);
    $projectConfig->set("fields.{$fieldUid}", [
        'type' => VizyField::class,
        'name' => 'Body',
        'handle' => 'body' . $suffix,
        'translationMethod' => 'none',
        'translationKeyFormat' => null,
        'instructions' => null,
        'settings' => [
            'editorMode' => VizyField::MODE_COMBINED,
            'vizyConfig' => 'standard',
            'fieldData' => [[
                'name' => 'Content',
                'blockTypes' => [[
                    'id' => $legacyTypeId,
                    'name' => 'Card',
                    'handle' => 'card' . $suffix,
                    'enabled' => true,
                    'layoutUid' => $layoutUid,
                    'layoutConfig' => [
                        'uid' => $layoutUid,
                        'tabs' => [[
                            'uid' => StringHelper::UUID(),
                            'name' => 'Content',
                            'elements' => [[
                                'type' => craft\fieldlayoutelements\CustomField::class,
                                'uid' => $placementUid,
                                'fieldUid' => $innerFieldUid,
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ],
    ]);
    Craft::$app->getFields()->refreshFields();

    $orchestrator = Vizy::$plugin->getPromotionOrchestrator();
    $plan = $orchestrator->analyze();
    expect($plan['status'])->toBe('ready', Json::encode($plan['diagnostics'] ?? []));
    $promoted = $orchestrator->apply($plan, ['complete' => true, 'jobs' => []]);
    expect($promoted['status'])->toBe('complete', Json::encode($promoted));

    /** @var VizyField $field */
    $field = Craft::$app->getFields()->getFieldByUid($fieldUid);
    $section = VizyFixtureFactory::multisiteSection($field, 1);
    $site = Craft::$app->getSites()->getPrimarySite();
    craft\behaviors\CustomFieldBehavior::$fieldHandles[$field->handle] = true;
    $owner = VizyFixtureFactory::entryOnSite($section, $field, $site, 'Stale UID owner ' . $suffix, VizyFixtureFactory::paragraphDocument('placeholder'));
    $ownerPlacementUid = null;

    foreach (Craft::$app->getEntries()->getEntryTypeById($owner->typeId)->getFieldLayout()->getCustomFieldElements() as $placement) {
        if ($placement->getField()->uid === $field->uid) {
            $ownerPlacementUid = $placement->uid;
        }
    }

    $legacy = [[
        'type' => 'vizyBlock',
        'attrs' => [
            'id' => 'stale-block-' . $suffix,
            'enabled' => true,
            'values' => [
                'type' => $legacyTypeId,
                'content' => ['fields' => $blockFields(compact('innerHandle', 'innerFieldUid', 'placementUid'))],
            ],
        ],
    ]];
    $row = (new Query())->select(['id', 'content'])->from('{{%elements_sites}}')
        ->where(['elementId' => $owner->id, 'siteId' => $owner->siteId])->one();
    $siteContent = is_string($row['content']) ? Json::decode($row['content']) : (array)$row['content'];
    $siteContent[$ownerPlacementUid] = Json::encode($legacy);
    Craft::$app->getDb()->createCommand()
        ->update('{{%elements_sites}}', ['content' => $siteContent], ['id' => (int)$row['id']])
        ->execute();

    return compact('field', 'owner', 'ownerPlacementUid', 'innerHandle', 'innerFieldUid', 'placementUid') + ['rowId' => (int)$row['id']];
}

function vizy3BlockFieldUidsStored(array $fixture): array
{
    $content = (new Query())->select('content')->from('{{%elements_sites}}')->where(['id' => $fixture['rowId']])->scalar();
    $content = is_string($content) ? Json::decode($content) : (array)$content;

    return Json::decode($content[$fixture['ownerPlacementUid']])[0]['attrs']['values']['content']['fields'];
}

function vizy3BlockFieldUidsLoad(array $fixture): mixed
{
    $owner = Entry::find()->id($fixture['owner']->id)->siteId($fixture['owner']->siteId)->status(null)->one();

    return $owner->getFieldValue($fixture['field']->handle)->toArray()['content'][0]['attrs']['fieldSlots'] ?? null;
}

/**
 * Runs the command with its output captured, answering each field prompt with `$answer`
 * when it's one of the offered handles, and no answer otherwise.
 */
function runFixVizyBlockFieldUids(?string $answer): string
{
    $controller = new class('content', Vizy::$plugin) extends ContentController {
        public string $output = '';
        public ?string $answer = null;

        public function stdout($string)
        {
            $this->output .= $string;

            return strlen($string);
        }

        public function select($prompt, $options = [], $default = null)
        {
            return $this->answer !== null && isset($options[$this->answer]) ? $this->answer : $default;
        }
    };
    $controller->answer = $answer;

    expect($controller->actionFixVizyBlockFieldUids())->toBe(0);

    return $controller->output;
}

it('repairs a Vizy 3 Block value keyed by a stale UID so the upgraded content loads', function() {
    $staleUid = StringHelper::UUID();
    $fixture = vizy3BlockFieldUidsFixture(fn(array $ids): array => [$staleUid => 'Saved under a stale UID']);

    expect(fn() => vizy3BlockFieldUidsLoad($fixture))->toThrow(Exception::class, "No explicit placement mapping exists for '{$staleUid}'");

    $output = runFixVizyBlockFieldUids($fixture['innerHandle']);

    expect($output)->toContain('Unable to find field for content: content.0.attrs.values.content.fields.' . $staleUid)
        ->toContain('[UPDATED] Element #' . $fixture['owner']->id)
        ->and(vizy3BlockFieldUidsStored($fixture))->toBe([$fixture['innerHandle'] => 'Saved under a stale UID'])
        ->and(vizy3BlockFieldUidsLoad($fixture))->toBe([$fixture['placementUid'] => 'Saved under a stale UID']);
});

it('repairs a Vizy 3 Block value keyed by the placed field’s own UID', function() {
    $fixture = vizy3BlockFieldUidsFixture(fn(array $ids): array => [$ids['innerFieldUid'] => 'Saved under the field UID']);

    expect(fn() => vizy3BlockFieldUidsLoad($fixture))->toThrow(Exception::class, 'No explicit placement mapping exists');

    runFixVizyBlockFieldUids($fixture['innerHandle']);

    expect(vizy3BlockFieldUidsStored($fixture))->toBe([$fixture['innerHandle'] => 'Saved under the field UID'])
        ->and(vizy3BlockFieldUidsLoad($fixture))->toBe([$fixture['placementUid'] => 'Saved under the field UID']);
});

it('reports Vizy 3 Block values it leaves unchanged', function() {
    $staleUid = StringHelper::UUID();
    $fixture = vizy3BlockFieldUidsFixture(fn(array $ids): array => [$staleUid => 'Unanswered']);
    $before = vizy3BlockFieldUidsStored($fixture);

    // Without an answer, as in a non-interactive run, nothing changes and the value is reported.
    $output = runFixVizyBlockFieldUids(null);

    expect($output)->toContain("Skipped content.0.attrs.values.content.fields.{$staleUid}, because no field was chosen for it.")
        ->not->toContain('[UPDATED] Element #' . $fixture['owner']->id . ':')
        ->and(vizy3BlockFieldUidsStored($fixture))->toBe($before);
});

it('never overwrites a Vizy 3 Block value the chosen field already holds', function() {
    $staleUid = StringHelper::UUID();
    $fixture = vizy3BlockFieldUidsFixture(fn(array $ids): array => [
        $ids['placementUid'] => 'Current heading',
        $staleUid => 'Older heading',
    ]);
    $before = vizy3BlockFieldUidsStored($fixture);

    $output = runFixVizyBlockFieldUids($fixture['innerHandle']);

    expect($output)->toContain("Skipped content.0.attrs.values.content.fields.{$staleUid}, because the Block already has a value for “{$fixture['innerHandle']}”.")
        ->and(vizy3BlockFieldUidsStored($fixture))->toBe($before);
});

it('leaves Vizy 3 Block values under accepted keys alone', function() {
    $fixture = vizy3BlockFieldUidsFixture(fn(array $ids): array => [$ids['innerHandle'] => 'Handle value']);
    $before = vizy3BlockFieldUidsStored($fixture);

    $output = runFixVizyBlockFieldUids($fixture['innerHandle']);

    expect($output)->not->toContain('content.0.attrs.values.content.fields.' . $fixture['innerHandle'])
        ->and(vizy3BlockFieldUidsStored($fixture))->toBe($before)
        ->and(vizy3BlockFieldUidsLoad($fixture))->toBe([$fixture['placementUid'] => 'Handle value']);
});

it('fills an empty value the chosen field already holds', function(string $emptyKey, mixed $empty) {
    $staleUid = StringHelper::UUID();
    $fixture = vizy3BlockFieldUidsFixture(fn(array $ids): array => [
        ($emptyKey === 'handle' ? $ids['innerHandle'] : $ids['placementUid']) => $empty,
        $staleUid => 'Real value',
    ]);

    expect(fn() => vizy3BlockFieldUidsLoad($fixture))->toThrow(Exception::class, 'No explicit placement mapping exists');

    runFixVizyBlockFieldUids($fixture['innerHandle']);

    expect(vizy3BlockFieldUidsStored($fixture))->toBe([$fixture['innerHandle'] => 'Real value'])
        ->and(vizy3BlockFieldUidsLoad($fixture))->toBe([$fixture['placementUid'] => 'Real value']);
})->with([
    'null under the handle' => ['handle', null],
    'empty string under the handle' => ['handle', ''],
    'empty string under the placement UID' => ['placement', ''],
]);
