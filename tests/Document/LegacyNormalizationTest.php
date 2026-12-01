<?php

use craft\helpers\Json;
use verbb\vizy\document\DocumentParser;
use verbb\vizy\legacy\LegacyDocumentConversionException;
use verbb\vizy\legacy\Vizy3DocumentAdapter;
use verbb\vizy\marks\Link;
use Tests\Support\Fixtures\VizyFixtureFactory;
use verbb\vizy\Vizy;

it('normalizes the Vizy 3 content corpus before editor transport', function(array $case) {
    $documents = Vizy::$plugin->getDocuments();
    $source = Json::encode($case['legacy']);
    $document = $documents->normalizeDetached($source, []);
    $expected = (new DocumentParser())->parse([
        'type' => 'doc', 'attrs' => ['schemaVersion' => 2], 'content' => $case['expected'],
    ]);
    expect($document->toArray())->toBe($expected->toArray())
        ->and(Json::encode($case['legacy']))->toBe($source);
    $saved = $documents->serializeValue($document);
    expect($documents->serializeValue($documents->normalizeDetached($saved)))->toBe($saved);
})->with(function() {
    foreach (Json::decode(file_get_contents(dirname(__DIR__) . '/Fixtures/vizy3-normalization.json')) as $case) {
        yield $case['name'] => [$case];
    }
});

it('does not treat associative child objects as sparse node lists', function() {
    expect(fn() => (new Vizy3DocumentAdapter())->convert([
        ['type' => 'paragraph', 'content' => ['named' => ['type' => 'text', 'text' => 'Keep me']]],
    ], []))->toThrow(LegacyDocumentConversionException::class, 'Malformed legacy child content');
});

it('resolves legacy Craft references after semantic link conversion', function() {
    $entry = VizyFixtureFactory::entry('Legacy reference target');
    $references = [
        'https://old.example.test/#entry:' . $entry->id,
        'https://old.example.test/#entry:' . $entry->id . ':url',
        'https://old.example.test/%23entry:' . $entry->id . '@' . $entry->siteId . ':url',
        '{entry:' . $entry->id . ':url||https://old.example.test/}',
    ];
    foreach ($references as $href) {
        $canonical = (new Vizy3DocumentAdapter())->convert([[
            'type' => 'paragraph', 'content' => [[
                'type' => 'text', 'text' => 'Target', 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]],
            ]],
        ]], []);
        $attrs = $canonical['content'][0]['content'][0]['marks'][0]['attrs'];
        expect(Link::resolveHref($attrs, $entry->siteId))->toBe($entry->getUrl());
    }
});

it('normalizes Vizy 3 iframe URLs that browsers accepted', function(string $url, string $expected) {
    $legacy = [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro']]],
        ['type' => 'iframe', 'attrs' => ['url' => $url, 'frameborder' => 0, 'allowfullscreen' => true]],
    ];
    $document = Vizy::$plugin->getDocuments()->normalizeDetached($legacy, []);

    expect($document->toArray()['content'][1])->toBe([
        'type' => 'iframe', 'attrs' => ['url' => $expected, 'frameborder' => 0, 'allowfullscreen' => true],
    ])
        ->and((string)$document->render())->toContain('Intro')->toContain('src="' . $expected . '"');
})->with([
    'protocol-relative' => ['//player.vimeo.com/video/76979871', 'https://player.vimeo.com/video/76979871'],
    'surrounding spaces' => [' https://www.youtube.com/embed/dQw4w9WgXcQ ', 'https://www.youtube.com/embed/dQw4w9WgXcQ'],
    'spaced protocol-relative' => ["\t//player.vimeo.com/video/76979871\n", 'https://player.vimeo.com/video/76979871'],
    'http' => ['http://example.test/embed', 'http://example.test/embed'],
]);

it('keeps Vizy 3 iframes without an http(s) URL as unsupported content', function(mixed $url) {
    $iframe = ['type' => 'iframe', 'attrs' => ['url' => $url, 'frameborder' => 0]];
    $legacy = [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro']]],
        $iframe,
    ];
    $document = Vizy::$plugin->getDocuments()->normalizeDetached($legacy, []);
    $html = (string)$document->render();

    expect($document->toArray()['content'][1])->toBe(['type' => 'vizy3Iframe', 'attrs' => $iframe['attrs']])
        ->and($html)->toContain('Intro')->not->toContain('<iframe')
        ->and((new \verbb\vizy\document\DocumentSerializer())->serialize($document)['content'][1])
        ->toBe(['type' => 'vizy3Iframe', 'attrs' => $iframe['attrs']]);
})->with([
    'scheme-less' => ['www.youtube.com/embed/abc'],
    'script' => ['javascript:alert(1)'],
    'blank' => ['   '],
    'missing' => [null],
]);

it('keeps a Vizy 3 iframe with no attributes as unsupported content', function() {
    $document = Vizy::$plugin->getDocuments()->normalizeDetached([
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro']]],
        ['type' => 'iframe'],
    ], []);

    expect($document->toArray()['content'][1])->toBe(['type' => 'vizy3Iframe'])
        ->and((string)$document->render())->toContain('Intro')->not->toContain('<iframe');
});

it('keeps a Vizy 3 iframe with null attributes as unsupported content', function() {
    $document = Vizy::$plugin->getDocuments()->normalizeDetached([
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro']]],
        ['type' => 'iframe', 'attrs' => null],
    ], []);

    expect($document->toArray()['content'][1]['type'])->toBe('vizy3Iframe')
        ->and((string)$document->render())->toContain('Intro')->not->toContain('<iframe');
});
