<?php

declare(strict_types=1);

use craft\helpers\StringHelper;
use verbb\vizy\Vizy;
use verbb\vizy\document\DocumentParser;
use verbb\vizy\fields\VizyField;

/**
 * The editor leaves null attributes out of the documents it saves, while Vizy 3 stored every
 * attribute a node declared. Unsupported content has to match its stored copy either way, or
 * nothing else in the field can be saved.
 */
it('recognises unchanged unsupported content when the editor drops its null attributes', function() {
    $field = new VizyField([
        'uid' => StringHelper::UUID(),
        'name' => 'Unsupported',
        'handle' => 'unsupported' . StringHelper::randomString(5),
        'editorConfig' => 'standard',
    ]);
    $parser = new DocumentParser();
    $document = fn(array $content) => $parser->parse(['type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $content]);
    $paragraph = fn(string $text) => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
    $marked = fn(array $attrs) => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Marked', 'marks' => [['type' => 'legacyMark', 'attrs' => $attrs]]]]];
    $baseline = $document([
        $paragraph('Intro'),
        ['type' => 'vizy3Image', 'attrs' => ['id' => null, 'src' => 'https://example.test/logo.png', 'alt' => 'Logo', 'title' => null, 'transform' => '']],
        ['type' => 'legacyWidget', 'attrs' => ['extra' => null], 'content' => [['type' => 'legacyItem', 'attrs' => ['name' => 'One', 'note' => null]]]],
        $marked(['name' => 'kept', 'note' => null]),
    ]);
    $check = fn(array $content) => array_column(Vizy::$plugin->getEditorManifests()->validateCapabilities($document($content), $field, $baseline), 'name');

    $image = ['type' => 'vizy3Image', 'attrs' => ['src' => 'https://example.test/logo.png', 'alt' => 'Logo', 'transform' => '']];
    $widget = ['type' => 'legacyWidget', 'content' => [['type' => 'legacyItem', 'attrs' => ['name' => 'One']]]];

    expect($check([$paragraph('Edited intro'), $image, $widget, $marked(['name' => 'kept'])]))->toBe([]);

    // Changed, added and repeated content is still refused.
    expect($check([['type' => 'vizy3Image', 'attrs' => ['src' => 'https://example.test/other.png', 'alt' => 'Logo', 'transform' => '']]]))->toBe(['vizy3Image'])
        ->and($check([['type' => 'vizy3Image', 'attrs' => ['src' => 'https://example.test/logo.png', 'alt' => 'Logo', 'title' => 'Added', 'transform' => '']]]))->toBe(['vizy3Image'])
        ->and($check([$image, $image]))->toBe(['vizy3Image'])
        ->and($check([['type' => 'legacyWidget', 'content' => [['type' => 'legacyItem', 'attrs' => ['name' => 'Two']]]]]))->toBe(['legacyWidget'])
        ->and($check([$marked(['name' => 'changed'])]))->toBe(['legacyMark']);
});
