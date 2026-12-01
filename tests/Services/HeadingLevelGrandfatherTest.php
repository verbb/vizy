<?php

declare(strict_types=1);

use craft\base\Element;
use craft\elements\Entry;
use craft\helpers\StringHelper;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\Vizy;
use verbb\vizy\document\DocumentParser;
use verbb\vizy\fields\VizyField;

/**
 * An admin can remove a heading level that entries already use. Those headings stay at their level
 * and can still be edited, while new headings at the level are refused.
 */
function headingLevelConfig(array $levels): string
{
    $id = 'grandfather' . strtolower(StringHelper::randomString(8));
    Vizy::$plugin->getEditorConfigs()->saveConfig($id, [
        'label' => 'Grandfathered levels',
        'capabilities' => ['nodes' => ['paragraph', 'heading'], 'marks' => ['bold']],
        'headings' => ['levels' => $levels],
    ]);
    Vizy::$plugin->getEditorManifests()->invalidate();

    return $id;
}

function headingLevelRestrict(string $id, array $levels): void
{
    Vizy::$plugin->getEditorConfigs()->saveConfig($id, [
        'label' => 'Grandfathered levels',
        'capabilities' => ['nodes' => ['paragraph', 'heading'], 'marks' => ['bold']],
        'headings' => ['levels' => $levels],
    ]);
    Vizy::$plugin->getEditorManifests()->invalidate();
}

function headingLevelNode(int $level, string $text, array $marks = []): array
{
    $textNode = ['type' => 'text', 'text' => $text];

    if ($marks) {
        $textNode['marks'] = $marks;
    }

    return ['type' => 'heading', 'attrs' => ['level' => $level], 'content' => [$textNode]];
}

function headingLevelDocument(array $content): array
{
    return ['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content];
}

function headingLevelParagraph(string $text): array
{
    return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
}

afterEach(function() {
    Craft::$app->getUser()->setIdentity(AssetSpikeFixture::ensureAdminUser());
    Vizy::$plugin->getContentBaselines()->clear();
    Vizy::$plugin->getEditorManifests()->invalidate();
});

it('lets authors edit a heading at a level the Editor Config no longer allows', function() {
    $id = headingLevelConfig([2, 3]);
    $field = new VizyField([
        'uid' => StringHelper::UUID(),
        'name' => 'Levels',
        'handle' => 'grandfathered' . StringHelper::randomString(5),
        'editorConfig' => $id,
    ]);
    $parser = new DocumentParser();
    $manifests = Vizy::$plugin->getEditorManifests();
    $baseline = $parser->parse(headingLevelDocument([
        headingLevelNode(1, 'Welcom to our site'),
        headingLevelNode(2, 'Section'),
        headingLevelParagraph('Body text'),
    ]));
    $check = fn(array $content) => array_column($manifests->validateCapabilities($parser->parse(headingLevelDocument($content)), $field, $baseline), 'name');

    // Editing the heading's text or formatting keeps its level.
    expect($check([headingLevelNode(1, 'Welcome to our site'), headingLevelNode(2, 'Section'), headingLevelParagraph('Body text')]))->toBe([])
        ->and($check([headingLevelNode(1, 'Welcome', [['type' => 'bold']]), headingLevelNode(2, 'Section'), headingLevelParagraph('Changed body')]))->toBe([])
        ->and($check([headingLevelParagraph('Intro'), headingLevelNode(2, 'Section'), headingLevelNode(1, 'Moved heading')]))->toBe([]);

    // New headings at the level are still refused.
    expect($check([headingLevelNode(1, 'Welcome'), headingLevelNode(1, 'Second'), headingLevelParagraph('Body text')]))->toBe(['heading1'])
        ->and($check([headingLevelNode(1, 'Welcome'), headingLevelNode(1, 'Section'), headingLevelParagraph('Body text')]))->toBe(['heading1'])
        ->and(array_column($manifests->validateCapabilities($parser->parse(headingLevelDocument([headingLevelNode(1, 'Welcome')])), $field, null), 'name'))->toBe(['heading1'])
        ->and($check([headingLevelNode(4, 'Welcom to our site'), headingLevelNode(2, 'Section')]))->toBe(['heading4']);

    Vizy::$plugin->getEditorConfigs()->removeConfig($id);
});

it('saves an edit to a heading at a level the Editor Config no longer allows and refuses a new one', function() {
    $id = headingLevelConfig([1, 2, 3]);
    $field = new VizyField([
        'name' => 'Grandfathered levels',
        'handle' => 'grandfathered' . StringHelper::randomString(5),
        'editorConfig' => $id,
    ]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue(json_encode($field->getErrors()));
    $site = VizyFixtureFactory::ensureSites(1)[0];
    $section = VizyFixtureFactory::multisiteSection($field, 1, [$site]);
    $owner = VizyFixtureFactory::entryOnSite($section, $field, $site, 'Grandfathered heading', json_encode(headingLevelDocument([
        headingLevelNode(1, 'Welcom to our site'),
        headingLevelParagraph('Body text'),
    ])));
    headingLevelRestrict($id, [2, 3]);
    $save = function(array $content) use ($owner, $field): Entry {
        Vizy::$plugin->getContentBaselines()->clear();
        $entry = Entry::find()->id($owner->id)->siteId($owner->siteId)->status(null)->one();
        $entry->setFieldValue($field->handle, headingLevelDocument($content));
        $entry->setScenario(Element::SCENARIO_LIVE);
        Craft::$app->getElements()->saveElement($entry);

        return $entry;
    };

    $fixed = $save([headingLevelNode(1, 'Welcome to our site'), headingLevelParagraph('Body text')]);
    $stored = Entry::find()->id($owner->id)->siteId($owner->siteId)->status(null)->one()->getFieldValue($field->handle)->toArray();
    expect($fixed->getErrors())->toBe([])
        ->and($stored['content'][0]['attrs']['level'])->toBe(1)
        ->and($stored['content'][0]['content'][0]['text'])->toBe('Welcome to our site');

    $added = $save([headingLevelNode(1, 'Welcome to our site'), headingLevelNode(1, 'Another'), headingLevelParagraph('Body text')]);
    expect(implode(' ', $added->getErrors($field->handle)))->toContain('New or changed node heading1 is not enabled by Editor Config');

    Vizy::$plugin->getEditorConfigs()->removeConfig($id);
});
