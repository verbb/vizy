<?php

declare(strict_types=1);

use Tests\Support\Fixtures\VizyFixtureFactory;
use Tests\Support\Performance\QueryProfiler;

it('resolves repeated semantic links once per render rather than per span', function() {
    $field = VizyFixtureFactory::vizyField();
    $entry = VizyFixtureFactory::entry('Repeated links');
    $mark = ['type' => 'link', 'attrs' => ['type' => 'entry', 'targetUid' => $entry->uid, 'siteMode' => 'current']];
    $json = json_decode(VizyFixtureFactory::paragraphDocument('Repeated links'), true);
    $json['content'] = array_fill(0, 100, [
        'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Link', 'marks' => [$mark]]],
    ]);
    $document = $field->normalizeValue($json, $entry);
    $html = '';
    $profile = QueryProfiler::profile(static function() use ($document, &$html): string {
        return $html = (string)$document->render();
    });
    fwrite(STDERR, "\nRepeated link profile: " . json_encode($profile) . "\n");
    expect($profile['queries'])->toBeLessThanOrEqual(5);
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $links = $dom->getElementsByTagName('a');
    expect($links->length)->toBe(100);
    foreach ($links as $link) {
        expect($link->getAttribute('href'))->toBe($entry->getUrl())
            ->and($link->textContent)->toBe('Link');
    }
    // A second render must re-resolve; preview placeholders or elements may have changed.
    $nextHtml = '';
    $next = QueryProfiler::profile(static function() use ($document, &$nextHtml): string {
        return $nextHtml = (string)$document->render();
    });
    expect($nextHtml)->toBe($html);
    expect($next['queries'])->toBeGreaterThan(0)->toBeLessThanOrEqual(5);
})->group('perf');

it('resolves repeated Vizy 3 url+ref links once per render rather than per span', function() {
    $field = VizyFixtureFactory::vizyField();
    $entry = VizyFixtureFactory::entry('Repeated legacy links');
    // The shape the Vizy 3 upgrade keeps for element links: a URL carrying its ref tag.
    $value = 'https://example.test/page#entry:' . $entry->id . '@' . $entry->siteId . ':url';
    $mark = ['type' => 'link', 'attrs' => ['type' => 'url', 'value' => $value, 'siteMode' => 'current', 'newWindow' => false]];
    $json = json_decode(VizyFixtureFactory::paragraphDocument('Repeated legacy links'), true);
    $json['content'] = array_fill(0, 100, [
        'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Link', 'marks' => [$mark]]],
    ]);
    $document = $field->normalizeValue($json, $entry);
    $html = '';
    $profile = QueryProfiler::profile(static function() use ($document, &$html): string {
        return $html = (string)$document->render();
    });
    expect($profile['queries'])->toBeLessThanOrEqual(5);
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $links = $dom->getElementsByTagName('a');
    expect($links->length)->toBe(100);
    foreach ($links as $link) {
        expect($link->getAttribute('href'))->toBe($entry->getUrl());
    }
    // A second render must re-resolve; the element's URL may have changed.
    $next = QueryProfiler::profile(static fn(): string => (string)$document->render());
    expect($next['queries'])->toBeGreaterThan(0)->toBeLessThanOrEqual(5);
});
