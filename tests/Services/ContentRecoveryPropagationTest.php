<?php

declare(strict_types=1);

use craft\base\Field;
use craft\behaviors\CustomFieldBehavior;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\db\Table as VizyTable;
use verbb\vizy\fields\VizyField;

/**
 * A rich-text Vizy field in its own two-site section, so the shared fixture entry types
 * stay untouched. Built once per translation method: every new Vizy field adds to what
 * other tests in the suite traverse.
 *
 * @return array{field:VizyField,section:craft\models\Section,sites:array}
 */
function recoveryPropagationSchema(string $method): array
{
    static $schemas = [];

    if (isset($schemas[$method])) {
        return $schemas[$method];
    }

    $sites = VizyFixtureFactory::ensureSites(2);

    // The shared fixture field isn't translatable, so only per-site translation needs its own field.
    if ($method === Field::TRANSLATION_METHOD_NONE) {
        $field = VizyFixtureFactory::vizyField();
    } else {
        $field = new VizyField([
            'name' => 'Recovery propagation',
            'handle' => 'recoveryPropagation' . StringHelper::randomString(6),
            'editorMode' => VizyField::MODE_RICH_TEXT,
            'translationMethod' => $method,
        ]);
        expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
        $field = Craft::$app->getFields()->getFieldByUid($field->uid);
        CustomFieldBehavior::$fieldHandles[$field->handle] = true;
    }

    expect($field->translationMethod)->toBe($method);

    return $schemas[$method] = [
        'field' => $field,
        'section' => VizyFixtureFactory::multisiteSection($field, 2, $sites),
        'sites' => $sites,
    ];
}

function recoveryPropagationRows(int $ownerId): array
{
    return (new Query())->from(VizyTable::CONTENT_RECOVERY)
        ->where(['ownerId' => $ownerId, 'reason' => 'owner-save'])
        ->orderBy(['id' => SORT_ASC])
        ->all();
}

function recoveryPropagationFirstText(mixed $value): ?string
{
    if (is_string($value) && str_starts_with(ltrim($value), '{')) {
        $value = Json::decode($value);
    }

    if (!is_array($value)) {
        return null;
    }

    if (($value['type'] ?? null) === 'text' && is_string($value['text'] ?? null)) {
        return $value['text'];
    }

    foreach ($value as $child) {
        if (($text = recoveryPropagationFirstText($child)) !== null) {
            return $text;
        }
    }

    return null;
}

/** The first text node of each recorded site, keyed by site ID. */
function recoveryPropagationTexts(array $row): array
{
    $texts = [];

    foreach (Json::decode($row['snapshotJson'])['sites'] as $site) {
        $texts[(int)$site['siteId']] = recoveryPropagationFirstText($site['value']);
    }

    ksort($texts);

    return $texts;
}

/** The first text node each site stores now, keyed by site ID. */
function recoveryPropagationCurrent(array $schema, int $entryId): array
{
    $texts = [];

    foreach ($schema['sites'] as $site) {
        $entry = Entry::find()->id($entryId)->siteId($site->id)->status(null)->one();
        $texts[(int)$site->id] = recoveryPropagationFirstText($entry->getFieldValue($schema['field']->handle)->toArray());
    }

    return $texts;
}

function recoveryPropagationSave(array $schema, int $entryId, int $siteId, string $text, bool $propagate = true): void
{
    $entry = Entry::find()->id($entryId)->siteId($siteId)->status(null)->one();
    $entry->setFieldValue($schema['field']->handle, VizyFixtureFactory::paragraphDocument($text));
    expect(Craft::$app->getElements()->saveElement($entry, true, $propagate))->toBeTrue();
}

/** An entry whose two sites hold different content, and the ID of its last recovery row. */
function recoveryPropagationEntry(array $schema, string $title): array
{
    [$siteA, $siteB] = $schema['sites'];
    $entry = VizyFixtureFactory::entryOnSite(
        $schema['section'],
        $schema['field'],
        $siteA,
        $title,
        VizyFixtureFactory::paragraphDocument('Original A'),
    );

    // A new owner has no prior state, so its propagated site saves capture nothing.
    expect(recoveryPropagationRows($entry->id))->toBe([]);

    recoveryPropagationSave($schema, $entry->id, $siteB->id, 'Original B', false);
    expect(recoveryPropagationCurrent($schema, $entry->id))->toBe([
        (int)$siteA->id => 'Original A',
        (int)$siteB->id => 'Original B',
    ]);

    return [$entry, (int)(new Query())->from(VizyTable::CONTENT_RECOVERY)->where(['ownerId' => $entry->id])->max('id')];
}

function recoveryPropagationRowsAfter(int $ownerId, int $afterId): array
{
    return array_values(array_filter(
        recoveryPropagationRows($ownerId),
        static fn(array $row): bool => (int)$row['id'] > $afterId,
    ));
}

it('captures one whole prior state when a multi-site owner is saved', function(string $method, int $savedSiteIndex) {
    $schema = recoveryPropagationSchema($method);
    [$siteA, $siteB] = $schema['sites'];
    [$entry, $lastId] = recoveryPropagationEntry($schema, 'Recovery propagation');
    $savedSite = $schema['sites'][$savedSiteIndex];

    recoveryPropagationSave($schema, $entry->id, $savedSite->id, 'Changed');
    $rows = recoveryPropagationRowsAfter($entry->id, $lastId);

    // Each site's own earlier content is in the one record.
    expect($rows)->toHaveCount(1)
        ->and(recoveryPropagationTexts($rows[0]))->toBe([
            (int)$siteA->id => 'Original A',
            (int)$siteB->id => 'Original B',
        ]);

    // A per-site translation keeps the other site's content, and a shared one takes the change.
    $current = [(int)$siteA->id => 'Original A', (int)$siteB->id => 'Original B'];

    foreach ($current as $siteId => $text) {
        if ($siteId === (int)$savedSite->id || $method === Field::TRANSLATION_METHOD_NONE) {
            $current[$siteId] = 'Changed';
        }
    }

    expect(recoveryPropagationCurrent($schema, $entry->id))->toBe($current);
})->with([
    'not translatable, saved on the primary site' => [Field::TRANSLATION_METHOD_NONE, 0],
    'not translatable, saved on another site' => [Field::TRANSLATION_METHOD_NONE, 1],
    'translated per site, saved on the primary site' => [Field::TRANSLATION_METHOD_SITE, 0],
    'translated per site, saved on another site' => [Field::TRANSLATION_METHOD_SITE, 1],
]);

it('updates search on every restored site', function() {
    $field = new VizyField([
        'name' => 'Recovery search',
        'handle' => 'recoverSearch' . StringHelper::randomString(6),
        'editorMode' => VizyField::MODE_RICH_TEXT,
        'searchable' => true,
    ]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    CustomFieldBehavior::$fieldHandles[$field->handle] = true;
    $sites = VizyFixtureFactory::ensureSites(2);
    $section = VizyFixtureFactory::multisiteSection($field, 2, $sites);
    $entry = VizyFixtureFactory::entryOnSite($section, $field, $sites[0], 'Recovery search', VizyFixtureFactory::paragraphDocument('Apricot'));
    $entry->setFieldValue($field->handle, VizyFixtureFactory::paragraphDocument('Quince'));
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();

    $matches = static fn($site, $word) => Entry::find()->id($entry->id)->siteId($site->id)->search($word)->exists();
    foreach ($sites as $site) {
        expect($matches($site, 'Quince'))->toBeTrue()->and($matches($site, 'Apricot'))->toBeFalse();
    }

    $recovery = \verbb\vizy\Vizy::$plugin->getContentRecovery();
    $recovery->restore((int)$recovery->records($entry->id)[0]['id']);
    foreach ($sites as $site) {
        expect($matches($site, 'Quince'))->toBeFalse()->and($matches($site, 'Apricot'))->toBeTrue();
    }
});

it('captures one whole prior state when Craft propagates an owner without saving it', function() {
    $schema = recoveryPropagationSchema(Field::TRANSLATION_METHOD_NONE);
    [$siteA, $siteB] = $schema['sites'];
    [$entry, $lastId] = recoveryPropagationEntry($schema, 'Recovery propagate only');

    // A changed value pushed to another site without saving the source site.
    $source = Entry::find()->id($entry->id)->siteId($siteA->id)->status(null)->one();
    $source->setFieldValue($schema['field']->handle, VizyFixtureFactory::paragraphDocument('Propagated'));
    Craft::$app->getElements()->propagateElement($source, $siteB->id);
    $rows = recoveryPropagationRowsAfter($entry->id, $lastId);

    expect($rows)->toHaveCount(1)
        ->and(recoveryPropagationTexts($rows[0]))->toBe([
            (int)$siteA->id => 'Original A',
            (int)$siteB->id => 'Original B',
        ])
        ->and(recoveryPropagationCurrent($schema, $entry->id))->toBe([
            (int)$siteA->id => 'Original A',
            (int)$siteB->id => 'Propagated',
        ]);
});

it('keeps one whole prior state per save within automatic retention on multiple sites', function() {
    $schema = recoveryPropagationSchema(Field::TRANSLATION_METHOD_NONE);
    [$siteA, $siteB] = $schema['sites'];
    $entry = VizyFixtureFactory::entryOnSite(
        $schema['section'],
        $schema['field'],
        $siteA,
        'Recovery retention',
        VizyFixtureFactory::paragraphDocument('Revision 0'),
    );

    foreach (range(1, 12) as $index) {
        recoveryPropagationSave($schema, $entry->id, $siteA->id, "Revision {$index}");
    }

    // Retention counts rows, so each kept row must be one real earlier state:
    // the ten saves before the latest, the same on every site.
    $texts = array_map(recoveryPropagationTexts(...), recoveryPropagationRows($entry->id));

    expect($texts)->toBe(array_map(
        static fn(int $index): array => [(int)$siteA->id => "Revision {$index}", (int)$siteB->id => "Revision {$index}"],
        range(2, 11),
    ));
});

it('can undo recovery when one site had a cleared placement', function() {
    $schema = recoveryPropagationSchema(Field::TRANSLATION_METHOD_SITE);
    [$siteA, $siteB] = $schema['sites'];
    [$entry] = recoveryPropagationEntry($schema, 'Return to cleared content');
    $entry = Entry::find()->id($entry->id)->siteId($siteA->id)->one();
    $entry->setFieldValue($schema['field']->handle, null);
    expect(Craft::$app->getElements()->saveElement($entry, true, false))->toBeTrue();

    $recovery = \verbb\vizy\Vizy::$plugin->getContentRecovery();
    $recovery->restore((int)$recovery->records($entry->id)[0]['id']);
    expect(recoveryPropagationCurrent($schema, $entry->id)[$siteA->id])->toBe('Original A');
    $recovery->restore((int)$recovery->records($entry->id)[0]['id']);
    expect(recoveryPropagationCurrent($schema, $entry->id))->toBe([
        (int)$siteA->id => null,
        (int)$siteB->id => 'Original B',
    ]);
});
