<?php

declare(strict_types=1);

use craft\elements\Entry;
use Tests\Support\Types\StyledNote;
use verbb\vizy\base\RenderContext;
use verbb\vizy\document\DocumentParser;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\events\RegisterExtensionsEvent;
use verbb\vizy\fields\VizyField;
use verbb\vizy\gql\GqlMark;
use verbb\vizy\helpers\SafeHtml;
use verbb\vizy\marks\Link;
use verbb\vizy\services\Extensions;
use verbb\vizy\Vizy;
use yii\base\Event;

it('rejects javascript and data URIs via HTMLPurifier AttrDef', function() {
    expect(SafeHtml::sanitizeUri('javascript:alert(1)'))->toBeNull()
        ->and(SafeHtml::sanitizeUri('data:text/html,<script>'))->toBeNull()
        ->and(SafeHtml::sanitizeUri('https://example.com/ok'))->toBe('https://example.com/ok')
        ->and(SafeHtml::sanitizeUri('mailto:hi@example.com'))->toBe('mailto:hi@example.com');
});

it('caches the HTMLPurifier URI definition in the Craft runtime path instead of vendor', function() {
    // Read-only vendor folders on some hosts made render fail when the cache went there (#397).
    $cachePath = Craft::$app->getRuntimePath() . '/URI';
    craft\helpers\FileHelper::removeDirectory($cachePath);

    expect(SafeHtml::sanitizeUri('https://example.com/ok'))->toBe('https://example.com/ok')
        ->and(glob($cachePath . '/*.ser'))->not->toBeEmpty();
});

it('purifies hostile mediaEmbed stored HTML instead of emitting it raw', function() {
    Vizy::$plugin->getExtensions()->reset();

    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'mediaEmbed',
            'attrs' => [
                // Unknown provider so rebuild skips; stored HTML is the payload under test.
                'url' => 'https://example.com/unknown-provider',
                'data' => [
                    'html' => '<script>alert(1)</script>'
                        . '<iframe src="https://evil.example/embed"></iframe>'
                        . '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>',
                ],
            ],
        ]],
    ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

    $html = (string)$document->render();

    expect($html)->not->toContain('<script')
        ->and($html)->not->toContain('evil.example')
        ->and($html)->toContain('youtube.com/embed/dQw4w9WgXcQ');
});

it('does not emit javascript: link href from semantic url values', function() {
    Vizy::$plugin->getExtensions()->reset();

    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'paragraph',
            'content' => [[
                'type' => 'text',
                'text' => 'Click',
                'marks' => [[
                    'type' => 'link',
                    'attrs' => [
                        'type' => 'url',
                        'value' => 'javascript:alert(1)',
                        'siteMode' => 'current',
                        'newWindow' => false,
                    ],
                ]],
            ]],
        ]],
    ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

    $html = (string)$document->render();

    expect($html)->toContain('Click')
        ->and($html)->not->toContain('javascript:')
        ->and($html)->not->toMatch('/<a\b/i');
});

it('keeps SMS links next to tel links without allowing other schemes', function() {
    Vizy::$plugin->getExtensions()->reset();

    expect(SafeHtml::sanitizeUri('sms:+15551234567'))->toBe('sms:+15551234567')
        ->and(SafeHtml::sanitizeUri('SMS:+1 (555) 123-4567'))->toBe('sms:+15551234567')
        ->and(SafeHtml::sanitizeUri('sms:+15551234567,+15557654321'))->toBe('sms:+15551234567,+15557654321')
        ->and(SafeHtml::sanitizeUri('sms:+15551234567?body=Hello%20there'))->toBe('sms:+15551234567?body=Hello%20there')
        // Digits in an iOS `&body=`, a `;` parameter or another query parameter never join the number.
        ->and(SafeHtml::sanitizeUri('sms:+15551234567&body=Code 42'))->toBe('sms:+15551234567?body=Code%2042')
        ->and(SafeHtml::sanitizeUri('sms:5551234;phone-context=+1'))->toBe('sms:5551234')
        ->and(SafeHtml::sanitizeUri('sms:+15551234567;x=1,+15557654321&body=Hi'))->toBe('sms:+15551234567,+15557654321?body=Hi')
        ->and(SafeHtml::sanitizeUri('sms:+15551234567?body=Call%20555&to=9'))->toBe('sms:+15551234567?body=Call%20555')
        ->and(SafeHtml::sanitizeUri('sms:+15551234567&subject=7'))->toBe('sms:+15551234567')
        // A literal plus in the body stays a plus rather than becoming a space.
        ->and(SafeHtml::sanitizeUri('sms:+1555?body=1+1%3D2'))->toBe('sms:+1555?body=1%2B1%3D2')
        ->and(SafeHtml::sanitizeUri('sms:+15551234567', SafeHtml::RESOURCE_SCHEMES))->toBeNull()
        ->and(SafeHtml::sanitizeUri('tel:+15551234567'))->toBe('tel:+15551234567')
        // Vizy must not register `sms` globally, which would allow it in every other purifier config.
        ->and(HTMLPurifier_URISchemeRegistry::instance()->getScheme('sms', HTMLPurifier_Config::createDefault(), new HTMLPurifier_Context()))->toBeNull();

    $link = static fn(string $type, string $value) => ['type' => 'link', 'attrs' => ['type' => $type, 'value' => $value]];
    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Text us', 'marks' => [$link('sms', '+15551234567')]]]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Call us', 'marks' => [$link('tel', '+15551234567')]]]],
        ],
    ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

    expect((string)$document->render())->toBe('<p><a href="sms:+15551234567">Text us</a></p><p><a href="tel:+15551234567">Call us</a></p>')
        ->and(GqlMark::fromRaw($link('sms', '+15551234567'))->linkUrl())->toBe('sms:+15551234567')
        ->and(GqlMark::fromRaw($link('tel', '+15551234567'))->linkUrl())->toBe('tel:+15551234567')
        // Vizy 3 links keep the SMS href as stored.
        ->and(Link::resolveHref(['href' => 'sms:+15551234567']))->toBe('sms:+15551234567');
});

it('omits iframe when src fails URI sanitize', function() {
    $attrs = \verbb\vizy\nodes\Iframe::resolveAttrs([
        'url' => 'javascript:alert(1)',
        'frameborder' => 0,
    ], RenderContext::empty());

    expect($attrs)->not->toHaveKey('src')
        ->and(\verbb\vizy\nodes\Iframe::tagForAttrs($attrs))->toBeNull();
});

it('resolves safe semantic https links for href', function() {
    $href = Link::resolveHref([
        'type' => 'url',
        'value' => 'https://example.com/path',
        'siteMode' => 'current',
    ]);

    expect($href)->toBe('https://example.com/path');
});

it('rejects unsafe image src and strips event-handler attrs on emit', function() {
    Vizy::$plugin->getExtensions()->reset();

    // Image forbids persisted src — exercise Image::renderOccurrenceHtml +
    // paragraph default-tag filterEmitAttrs directly.
    $img = \verbb\vizy\nodes\Image::renderOccurrenceHtml('', [
        'src' => 'javascript:alert(1)',
        'alt' => 'x',
        'onerror' => 'alert(1)',
    ], \verbb\vizy\base\RenderContext::empty());

    expect($img)->not->toContain('javascript:')
        ->and($img)->not->toContain('onerror');

    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'paragraph',
            'attrs' => [
                'onclick' => 'alert(1)',
                'class' => 'keep-me',
            ],
            'content' => [
                ['type' => 'text', 'text' => 'Safe'],
            ],
        ]],
    ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

    $html = (string)$document->render();

    expect($html)->not->toContain('onclick')
        ->and($html)->toContain('keep-me')
        ->and($html)->toContain('Safe');
});

it('filters emit attrs via SafeHtml before tag paint', function() {
    expect(SafeHtml::filterEmitAttrs([
        'class' => 'ok',
        'onclick' => 'alert(1)',
        'srcdoc' => '<script>',
        'nested' => ['no' => 'arrays'],
        'width' => 10,
        'enabled' => true,
    ]))->toBe([
        'class' => 'ok',
        'width' => 10,
        'enabled' => true,
    ]);
});

it('rejects malformed attribute names that break out of HTML attribute syntax', function() {
    // Yii encodes values, not names — a key with quotes/spaces/`=` must never reach emit.
    $malformed = '" onmouseover="alert(1)';
    expect(SafeHtml::isSafeEmitAttrName($malformed))->toBeFalse()
        ->and(SafeHtml::isSafeEmitAttrName(' onclick'))->toBeFalse()
        ->and(SafeHtml::isSafeEmitAttrName('ONCLICK'))->toBeFalse()
        ->and(SafeHtml::isSafeEmitAttrName('data-foo'))->toBeTrue()
        ->and(SafeHtml::isSafeEmitAttrName('class'))->toBeTrue();

    Vizy::$plugin->getExtensions()->reset();

    $document = (new DocumentParser())->parse([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [[
            'type' => 'paragraph',
            'attrs' => [
                $malformed => 'x',
                'class' => 'keep-me',
            ],
            'content' => [
                ['type' => 'text', 'text' => 'Safe'],
            ],
        ]],
    ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

    $html = (string)$document->render();

    expect($html)->not->toContain('onmouseover')
        ->and($html)->not->toContain('alert(1)')
        ->and($html)->toContain('keep-me')
        ->and($html)->toContain('Safe');
});

it('does not output an inline style stored on a built-in node or mark', function(string $type, array $node, string $expected) {
    Vizy::$plugin->getExtensions()->reset();

    // Go through the field's request handling, as a control panel save does.
    $field = new VizyField(['name' => 'Body', 'handle' => 'body']);
    $value = $field->normalizeValue(json_encode([
        'type' => 'doc',
        'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
        'content' => [$node],
    ]), new Entry(['title' => 'Owner']));

    expect(json_encode($value->toArray()))->toContain('example-style')
        ->and((string)$value->render())->toBe($expected)
        ->and((string)Vizy::$plugin->getRenderer()->renderNode($value, $node))->toBe($expected);
})->with([
    'paragraph' => ['paragraph', [
        'type' => 'paragraph',
        'attrs' => ['style' => '--example-style: 1', 'class' => 'lead'],
        'content' => [['type' => 'text', 'text' => 'Text']],
    ], '<p class="lead">Text</p>'],
    'other letter case' => ['paragraph', [
        'type' => 'paragraph',
        'attrs' => ['STYLE' => '--example-style: 1'],
        'content' => [['type' => 'text', 'text' => 'Text']],
    ], '<p>Text</p>'],
    'mark' => ['bold', [
        'type' => 'paragraph',
        'content' => [['type' => 'text', 'text' => 'Text', 'marks' => [
            ['type' => 'bold', 'attrs' => ['style' => '--example-style: 1', 'class' => 'strong']],
        ]]],
    ], '<p><strong class="strong">Text</strong></p>'],
]);

it('keeps the inline styles Vizy and custom types set themselves', function() {
    Vizy::$plugin->getExtensions()->reset();

    $handler = function(RegisterExtensionsEvent $event) {
        $event->nodes[] = StyledNote::class;
    };
    Event::on(Extensions::class, Extensions::EVENT_REGISTER_EXTENSIONS, $handler);

    try {
        $text = static fn(array $marks = []) => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Text', 'marks' => $marks]]];
        $document = (new DocumentParser())->parse([
            'type' => 'doc',
            'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION],
            'content' => [
                $text([['type' => 'textStyle', 'attrs' => ['color' => '#ff0000']]]),
                ['type' => 'styledNote', 'attrs' => ['style' => 'color: green'], 'content' => [$text()]],
            ],
        ], new Entry(['title' => 'Owner']), new VizyField(['name' => 'Body', 'handle' => 'body']));

        expect((string)$document->render())
            ->toContain('<span style="color: #ff0000;">Text</span>')
            ->toContain('<aside style="color: green;"><p>Text</p></aside>');
    } finally {
        Event::off(Extensions::class, Extensions::EVENT_REGISTER_EXTENSIONS, $handler);
        Vizy::$plugin->getExtensions()->reset();
    }
});
