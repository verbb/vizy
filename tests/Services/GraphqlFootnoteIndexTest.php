<?php

declare(strict_types=1);

use verbb\vizy\base\RenderContext;
use verbb\vizy\document\DocumentParser;
use verbb\vizy\document\VizyDocument;
use verbb\vizy\gql\GqlHelpers;
use verbb\vizy\gql\GqlNode;
use verbb\vizy\Vizy;

function footnoteIndexParagraph(string $text, array $uids): array
{
    $content = [['type' => 'text', 'text' => $text]];

    foreach ($uids as $uid) {
        $content[] = ['type' => 'footnoteReference', 'attrs' => ['footnoteUid' => $uid, 'fallbackText' => 'Source']];
    }

    return ['type' => 'paragraph', 'content' => $content];
}

function footnoteIndexItem(mixed $uid, string $text): array
{
    return [
        'type' => 'footnoteItem',
        'attrs' => ['footnoteUid' => $uid],
        'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
    ];
}

function footnoteIndexDocument(array $content, bool $stored = false): VizyDocument
{
    $data = ['type' => 'doc', 'attrs' => ['schemaVersion' => VizyDocument::CURRENT_SCHEMA_VERSION], 'content' => $content];

    // Stored content can hold footnotes the editor no longer saves, such as ones without a UUID.
    return $stored ? VizyDocument::fromCanonicalData($data) : (new DocumentParser())->parse($data);
}

/** @return GqlNode[] */
function footnoteIndexNodes(array $nodes): array
{
    $all = [];

    foreach ($nodes as $node) {
        $all = [...$all, $node, ...footnoteIndexNodes($node->children())];
    }

    return $all;
}

/** GraphQL numbering before the index: count every reference with a string UID up to this one. */
function footnoteIndexExpectedNumber(VizyDocument $document, string $uid): ?int
{
    $number = 0;
    $seen = [];
    $found = null;
    $walk = function(array $nodes) use (&$walk, &$number, &$seen, &$found, $uid): void {
        foreach ($nodes as $node) {
            if ($found !== null || !is_array($node)) {
                continue;
            }

            if (($node['type'] ?? null) === 'footnoteReference' && is_string($reference = $node['attrs']['footnoteUid'] ?? null) && !isset($seen[$reference])) {
                $seen[$reference] = true;
                $number++;

                if ($reference === $uid) {
                    $found = $number;

                    return;
                }
            }

            if (is_array($node['content'] ?? null)) {
                $walk($node['content']);
            }
        }
    };
    $walk($document->toArray()['content'] ?? []);

    return $found;
}

/** GraphQL definitions before the index: the first footnote item with this UID, with its path. */
function footnoteIndexExpectedDefinition(VizyDocument $document, string $uid): ?array
{
    $found = null;
    $walk = function(array $nodes, string $prefix) use (&$walk, &$found, $uid): void {
        foreach ($nodes as $index => $node) {
            if ($found !== null || !is_array($node)) {
                continue;
            }

            $path = "{$prefix}.{$index}";

            if (($node['type'] ?? null) === 'footnoteItem' && ($node['attrs']['footnoteUid'] ?? null) === $uid) {
                $found = [$node, $path];

                return;
            }

            if (is_array($node['content'] ?? null)) {
                $walk($node['content'], "{$path}.content");
            }
        }
    };
    $walk($document->toArray()['content'] ?? [], 'content');

    return $found;
}

it('gives GraphQL footnotes the same numbers and definitions as a walk for each one', function() {
    [$a, $b, $c, $d, $e] = ['aaaaaaaa-1234-4234-8234-123456789012', 'bbbbbbbb-1234-4234-8234-123456789012', 'cccccccc-1234-4234-8234-123456789012', 'dddddddd-1234-4234-8234-123456789012', '12345'];
    $document = footnoteIndexDocument([
        // Items before the first reference, and an item without a UID.
        ['type' => 'footnoteList', 'content' => [footnoteIndexItem($b, 'Early B'), footnoteIndexItem('', 'Empty')]],
        footnoteIndexParagraph('First', [$b, $a]),
        footnoteIndexParagraph('Unnamed', ['']),
        ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [footnoteIndexParagraph('Nested', [$c, $a, $e])]]]],
        footnoteIndexParagraph('Missing', [$d]),
        ['type' => 'footnoteList', 'content' => [
            // A reference inside a definition.
            ['type' => 'footnoteItem', 'attrs' => ['footnoteUid' => $c], 'content' => [footnoteIndexParagraph('Source C', [$d])]],
            footnoteIndexItem($a, 'Source A'),
            footnoteIndexItem($b, 'Source B'),
            footnoteIndexItem($a, 'Second A'),
            footnoteIndexItem($e, 'Source E'),
            footnoteIndexItem(5, 'Number'),
        ]],
    ], true);
    $checked = 0;

    foreach (footnoteIndexNodes(GqlHelpers::queryRootNodes($document)) as $node) {
        if (!in_array($node->type(), ['footnoteReference', 'footnoteItem'], true)) {
            continue;
        }

        $uid = $node->attrs()['footnoteUid'] ?? null;
        $valid = is_string($uid) && $uid !== '';
        $expected = $valid ? footnoteIndexExpectedDefinition($document, $uid) : null;
        $definition = $node->footnoteDefinition();

        expect($node->footnoteNumber())->toBe($valid ? footnoteIndexExpectedNumber($document, $uid) : null)
            ->and($definition?->node())->toBe($expected[0] ?? null)
            ->and($definition?->path())->toBe($expected[1] ?? null);
        $checked++;
    }

    expect($checked)->toBeGreaterThan(10);
});

it('renders each node’s footnote numbers the same as the whole document', function() {
    $uids = array_map(static fn(int $i): string => sprintf('%08d-1234-4234-8234-123456789012', $i), range(1, 6));
    $document = footnoteIndexDocument([
        footnoteIndexParagraph('One', [$uids[2], $uids[0]]),
        footnoteIndexParagraph('Unnamed', ['']),
        footnoteIndexParagraph('Two', [$uids[1], $uids[2], $uids[3]]),
        footnoteIndexParagraph('Three', [$uids[5], $uids[4]]),
        ['type' => 'footnoteList', 'content' => array_map(static fn(string $uid): array => footnoteIndexItem($uid, "Source {$uid}"), $uids)],
    ], true);
    $renderer = Vizy::$plugin->getRenderer();
    $html = implode('', array_map(static fn(GqlNode $node): string => (string)$renderer->renderNode($document, $node->node()), GqlHelpers::queryRootNodes($document)));

    $context = RenderContext::fromDocument($document);

    // Rendering skips the reference without a UID, unlike GraphQL.
    expect($html)->toBe((string)$renderer->renderDocument($document))
        ->and(array_map(static fn(string $uid): ?int => $context->footnoteNumber($uid), $uids))->toBe([2, 3, 1, 4, 6, 5])
        ->and($context->footnoteNumber(''))->toBeNull();
});

/** Times resolving every footnote through GraphQL and rendering every root node, against one render of the document. */
function footnoteIndexTimings(): array
{
    $footnotes = 300;
    $uids = array_map(static fn(int $i): string => sprintf('%08d-1234-4234-8234-123456789012', $i), range(1, $footnotes));
    $content = [];

    foreach (range(0, 599) as $i) {
        $content[] = footnoteIndexParagraph("Paragraph {$i}", $i % 2 === 0 ? [$uids[intdiv($i, 2)]] : []);
    }

    $content[] = ['type' => 'footnoteList', 'content' => array_map(static fn(string $uid): array => footnoteIndexItem($uid, "Source {$uid}"), $uids)];
    $time = static function(Closure $callback): float {
        $best = INF;

        foreach (range(1, 3) as $run) {
            $start = hrtime(true);
            $callback();
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    return [
        'render' => $time(fn() => (string)Vizy::$plugin->getRenderer()->renderDocument(footnoteIndexDocument($content))),
        'resolve' => $time(function() use ($content, $footnotes): void {
            $document = footnoteIndexDocument($content);
            $references = array_values(array_filter(footnoteIndexNodes(GqlHelpers::queryRootNodes($document)), static fn(GqlNode $node): bool => $node->type() === 'footnoteReference'));
            expect($references)->toHaveCount($footnotes);

            foreach ($references as $reference) {
                $reference->footnoteNumber();
                $reference->footnoteDefinition();
            }
        }),
        'nodes' => $time(function() use ($content): void {
            $document = footnoteIndexDocument($content);

            foreach (GqlHelpers::queryRootNodes($document) as $node) {
                Vizy::$plugin->getRenderer()->renderNode($document, $node->node());
            }
        }),
    ];
}

// Walking the document for each footnote made both several times slower than rendering it once.
it('resolves GraphQL footnotes in long documents without walking the document for each one', function() {
    $timings = footnoteIndexTimings();

    expect($timings['resolve'])->toBeLessThan($timings['render'], json_encode($timings));
});

it('renders each node of a long document without numbering its footnotes again', function() {
    $timings = footnoteIndexTimings();

    expect($timings['nodes'])->toBeLessThan($timings['render'] * 2, json_encode($timings));
});
