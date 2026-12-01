<?php

declare(strict_types=1);

use craft\db\Query;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use verbb\vizy\db\Table;
use verbb\vizy\elements\Block;
use verbb\vizy\migrations\m261202_000000_block_type_handle_index;
use verbb\vizy\models\BlockType;
use verbb\vizy\services\BlockTypes;
use verbb\vizy\Vizy;

function handleIndexType(string $uid, string $handle): BlockType
{
    $type = new BlockType(['uid' => $uid, 'name' => ucfirst($handle), 'handle' => $handle]);
    $layout = new FieldLayout(['uid' => StringHelper::UUID(), 'type' => Block::class]);
    $layout->setTabs([]);
    $type->setFieldLayout($layout);

    return $type;
}

/**
 * Writes one Block Type's incoming config the way a Project Config apply does: one path at a
 * time, through the change handler, without the CP's validation of the whole set.
 */
function applyIncomingHandle(BlockType $type, string $handle): void
{
    $type->handle = $handle;
    Craft::$app->getProjectConfig()->set(
        BlockTypes::PROJECT_CONFIG_PATH . '.' . $type->uid,
        ProjectConfigHelper::packAssociativeArrays($type->toConfig()),
    );
}

function storedHandles(array $types): array
{
    return (new Query())
        ->select(['handle', 'uid'])
        ->from(Table::BLOCK_TYPES)
        ->where(['uid' => array_map(static fn(BlockType $type) => $type->uid, $types)])
        ->orderBy(['handle' => SORT_ASC])
        ->pairs();
}

function handleIndexes(): array
{
    $indexes = [];

    foreach (Craft::$app->getDb()->getSchema()->findIndexes(Table::BLOCK_TYPES) as $index) {
        if ($index['columns'] === ['handle']) {
            $indexes[] = $index['unique'];
        }
    }

    return $indexes;
}

it('applies a deploy that moves or swaps Block Type handles one path at a time', function() {
    $service = Vizy::$plugin->getBlockTypes();
    $suffix = strtolower(StringHelper::randomString(5));
    // The type taking the handle is written before the one giving it up, as when its UID sorts first.
    $taker = handleIndexType(StringHelper::UUID(), "heroNew{$suffix}");
    $giver = handleIndexType(StringHelper::UUID(), "hero{$suffix}");
    $left = handleIndexType(StringHelper::UUID(), "left{$suffix}");
    $right = handleIndexType(StringHelper::UUID(), "right{$suffix}");
    $types = [$taker, $giver, $left, $right];

    foreach ($types as $type) {
        expect($service->saveBlockType($type))->toBeTrue();
    }

    try {
        applyIncomingHandle($taker, "hero{$suffix}");
        applyIncomingHandle($giver, "heroLegacy{$suffix}");
        applyIncomingHandle($left, "right{$suffix}");
        applyIncomingHandle($right, "left{$suffix}");

        // Compared without key order, which follows the database's collation.
        expect(storedHandles($types))->toEqual([
            "hero{$suffix}" => $taker->uid,
            "heroLegacy{$suffix}" => $giver->uid,
            "left{$suffix}" => $right->uid,
            "right{$suffix}" => $left->uid,
        ])
            ->and($service->getBlockTypeByHandle("hero{$suffix}")?->uid)->toBe($taker->uid)
            ->and($service->getBlockTypeByHandle("left{$suffix}")?->uid)->toBe($right->uid);

        // Handles are still unique wherever a Block Type is saved or a deploy is validated.
        $duplicate = handleIndexType(StringHelper::UUID(), "HERO{$suffix}");

        expect($service->saveBlockType($duplicate))->toBeFalse()
            ->and($duplicate->getErrors('handle'))->toContain('Block Type handles must be globally unique.')
            ->and(fn() => $service->preflightExternalSchema([
                $taker->uid => $taker->toConfig(),
                $giver->uid => [...$giver->toConfig(), 'handle' => "hero{$suffix}"],
            ]))->toThrow(RuntimeException::class, 'duplicate identities, handles');
    } finally {
        foreach ($types as $type) {
            $service->deleteBlockType($type, true);
        }
    }
});

it('installs the Block Type handle index as a plain index', function() {
    // The suite's app is installed fresh, so this is what Install.php created.
    expect(handleIndexes())->toBe([false])
        ->and(version_compare(Vizy::$plugin->schemaVersion, '1.0.7', '>'))->toBeTrue();
});

it('replaces the unique Block Type handle index with a plain one, and can run again', function() {
    $migration = new m261202_000000_block_type_handle_index();

    // Installs before this release have the unique index.
    $migration->dropIndexIfExists(Table::BLOCK_TYPES, ['handle']);
    $migration->createIndexIfMissing(Table::BLOCK_TYPES, ['handle'], true);
    expect(handleIndexes())->toBe([true]);

    expect($migration->safeUp())->toBeTrue()
        ->and(handleIndexes())->toBe([false])
        ->and($migration->safeUp())->toBeTrue()
        ->and(handleIndexes())->toBe([false]);
});
