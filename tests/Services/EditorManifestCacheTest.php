<?php

declare(strict_types=1);

use verbb\vizy\fields\VizyField;
use verbb\vizy\models\BlockType;
use verbb\vizy\services\BlockTypes;
use verbb\vizy\services\Icons;
use verbb\vizy\Vizy;

/**
 * Runs the callback against an in-memory Block Type catalogue and an Icons service that records
 * icon lookups. A single lookup scans the whole catalogue of about 2,000 icons.
 */
function withCountedManifestCatalogue(array $types, Closure $callback): void
{
    $plugin = Vizy::$plugin;
    $originalTypes = $plugin->getBlockTypes();
    $originalIcons = $plugin->getIcons();
    $catalogue = new BlockTypes();
    (new ReflectionProperty($catalogue, 'all'))->setValue($catalogue, $types);
    (new ReflectionProperty($catalogue, 'byUid'))->setValue($catalogue, array_column(
        array_map(static fn(BlockType $type) => ['uid' => $type->uid, 'type' => $type], $types),
        'type',
        'uid',
    ));
    $icons = new class() extends Icons {
        public array $singleLookups = [];
        public array $batchLookups = [];

        public function getIconForValue($value)
        {
            $this->singleLookups[] = $value;

            return parent::getIconForValue($value);
        }

        public function getSvgsForValues(array $values): array
        {
            $this->batchLookups[] = $values;

            return parent::getSvgsForValues($values);
        }

        public function reset(): void
        {
            $this->singleLookups = [];
            $this->batchLookups = [];
        }
    };

    $plugin->set('blockTypes', $catalogue);
    $plugin->set('icons', $icons);
    $plugin->getEditorManifests()->invalidate();

    try {
        $callback($icons);
    } finally {
        $plugin->set('blockTypes', $originalTypes);
        $plugin->set('icons', $originalIcons);
        $plugin->getEditorManifests()->invalidate();
    }
}

function manifestCacheBlockType(string $uid, string $handle, string $icon): BlockType
{
    $type = new BlockType();
    $type->uid = $uid;
    $type->name = ucfirst($handle);
    $type->handle = $handle;
    $type->icon = $icon;
    $type->color = '#336699';

    return $type;
}

it('answers a repeated manifest build from its memo without resolving Block Type icons again', function() {
    $types = [
        manifestCacheBlockType('aaaaaaaa-0000-4000-8000-000000000001', 'cacheHero', 'star-solid'),
        manifestCacheBlockType('aaaaaaaa-0000-4000-8000-000000000002', 'cacheQuote', 'heart-solid'),
        manifestCacheBlockType('aaaaaaaa-0000-4000-8000-000000000003', 'cacheGallery', 'image-solid'),
    ];
    $field = new VizyField([
        'uid' => 'aaaaaaaa-1111-4000-8000-000000000001',
        'name' => 'Cache',
        'handle' => 'cacheBody',
        'blockTypePickerGroups' => [[
            'name' => 'Blocks',
            'blockTypeUids' => array_map(static fn(BlockType $type) => $type->uid, $types),
            'disabledBlockTypeUids' => [],
        ]],
    ]);

    withCountedManifestCatalogue($types, function(Icons $icons) use ($field, $types) {
        $manifests = Vizy::$plugin->getEditorManifests();
        $blockIcons = ['star-solid', 'heart-solid', 'image-solid'];
        // Toolbar glyphs are looked up too, so only lookups of the Block Type icons count here.
        $blockBatches = static fn() => array_values(array_filter(
            $icons->batchLookups,
            static fn(array $values) => array_intersect($values, $blockIcons) !== [],
        ));
        $first = $manifests->build($field);
        $missSingles = array_values(array_intersect($icons->singleLookups, $blockIcons));
        $missBatches = $blockBatches();

        $icons->reset();
        $second = $manifests->build($field);
        $hitSingles = array_values(array_intersect($icons->singleLookups, $blockIcons));

        // A hit looks nothing up. A miss resolves the Block Type and insertion icons in one batch.
        expect($hitSingles)->toBe([])
            ->and($blockBatches())->toBe([])
            ->and($missSingles)->toBe([])
            ->and($missBatches)->toHaveCount(1)
            ->and($missBatches[0])->toEqualCanonicalizing($blockIcons)
            ->and($second)->toBe($first)
            ->and($first['blockTypes'][$types[0]->uid]['iconSvg'])->toBe($icons->getSvgForValue('star-solid'))
            ->and(array_column(array_filter($first['insertionItems'], static fn(array $item) => $item['kind'] === 'block'), 'icon'))
            ->toBe(array_map(static fn(BlockType $type) => $icons->blockTypeInsertionIcon($type->icon, $type->color), $types));

        // The memo still follows a Block Type that changes, even without an invalidation.
        $icons->reset();
        $types[1]->icon = 'bell-solid';
        $types[2]->name = 'Renamed gallery';
        $third = $manifests->build($field);
        $blockItems = array_values(array_filter($third['insertionItems'], static fn(array $item) => $item['kind'] === 'block'));

        expect($third['schemaRevision'])->not->toBe($first['schemaRevision'])
            ->and($third['blockTypes'][$types[1]->uid]['iconSvg'])->toBe($icons->getSvgForValue('bell-solid'))
            ->and($third['blockTypes'][$types[2]->uid]['name'])->toBe('Renamed gallery')
            ->and($blockItems[1]['icon']['name'])->toBe('bell-solid')
            ->and($blockItems[2]['label'])->toBe('Renamed gallery');
    });
});
