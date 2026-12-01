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

/** The first text node of each recorded site, keyed by site ID. */
function recoveryPropagationTexts(array $row): array
{
    $firstText = function(mixed $value) use (&$firstText): ?string {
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
            if (($text = $firstText($child)) !== null) {
                return $text;
            }
        }

        return null;
    };

    $texts = [];

    foreach (Json::decode($row['snapshotJson'])['sites'] as $site) {
        $texts[(int)$site['siteId']] = $firstText($site['value']);
    }

    ksort($texts);

    return $texts;
}

function recoveryPropagationSave(array $schema, int $entryId, int $siteId, string $text): void
{
    $entry = Entry::find()->id($entryId)->siteId($siteId)->status(null)->one();
    $entry->setFieldValue($schema['field']->handle, VizyFixtureFactory::paragraphDocument($text));
    expect(Craft::$app->getElements()->saveElement($entry))->toBeTrue();
}

it('captures one whole prior state when a multi-site owner is saved', function(string $method, int $savedSiteIndex) {
    $schema = recoveryPropagationSchema($method);
    [$siteA, $siteB] = $schema['sites'];
    $entry = VizyFixtureFactory::entryOnSite(
        $schema['section'],
        $schema['field'],
        $siteA,
        'Recovery propagation',
        VizyFixtureFactory::paragraphDocument('Original'),
    );

    // A new owner has no prior state, so its propagated site saves capture nothing.
    expect(recoveryPropagationRows($entry->id))->toBe([]);

    recoveryPropagationSave($schema, $entry->id, $schema['sites'][$savedSiteIndex]->id, 'Changed');
    $rows = recoveryPropagationRows($entry->id);

    expect($rows)->toHaveCount(1)
        ->and(recoveryPropagationTexts($rows[0]))->toBe([
            (int)$siteA->id => 'Original',
            (int)$siteB->id => 'Original',
        ]);
})->with([
    'not translatable, saved on the primary site' => [Field::TRANSLATION_METHOD_NONE, 0],
    'not translatable, saved on another site' => [Field::TRANSLATION_METHOD_NONE, 1],
    'translated per site, saved on the primary site' => [Field::TRANSLATION_METHOD_SITE, 0],
    'translated per site, saved on another site' => [Field::TRANSLATION_METHOD_SITE, 1],
]);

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
