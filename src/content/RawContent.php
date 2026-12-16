<?php
namespace verbb\vizy\content;

use verbb\vizy\Vizy;

use Craft;
use craft\db\Query;

use yii\db\Connection;
use yii\db\Expression;

use InvalidArgumentException;
use RuntimeException;

/**
 * Raw field migration coordinator. Container adapters own their storage grammar.
 * Protocol version 1 uses arrays so independently installed plugins can compose.
 */
final class RawContent
{
    // Properties
    // =========================================================================

    private array $adapters;
    private bool $invalidationScheduled = false;


    // Public Methods
    // =========================================================================

    public function __construct()
    {
        $this->adapters = [];

        foreach (['vizy', 'hyper'] as $handle) {
            $plugin = Craft::$app->getPlugins()->getPlugin($handle);
            $service = $plugin?->getContent();

            if ($service && method_exists($service, 'getRawContentAdapter')) {
                $adapter = $service->getRawContentAdapter();
                $this->registerAdapter($adapter->fieldClass(), $adapter);
            }
        }
    }

    /** Adapters implement fieldClass(), captureSchema($field), and transform($value, $schema, $visit). */
    public function registerAdapter(string $fieldClass, object $adapter): void
    {
        $this->adapters[$fieldClass] = $adapter;
    }

    /** Capture before changing configuration; the returned array is JSON-serialisable. */
    public function captureFieldLocations(string $fieldUid): array
    {
        if ($fieldUid === '') {
            throw new InvalidArgumentException('A source field UID is required.');
        }

        $schemas = [];

        foreach (Craft::$app->getFields()->getAllFields(false) as $field) {
            foreach ($this->adapters as $class => $adapter) {
                if ($field instanceof $class) {
                    $schemas[$field->uid] = ['adapter' => $class, 'schema' => $adapter->captureSchema($field)];

                    break;
                }
            }
        }

        // Limit traversal to containers that can reach this target. A field's
        // own legacy value must not be interpreted while rebuilding its index.
        $reachable = [];

        do {
            $count = count($reachable);

            foreach ($schemas as $uid => $definition) {
                foreach ($definition['schema']['types'] as $placements) {
                    foreach ($placements as $placement) {
                        if ($placement['fieldUid'] === $fieldUid || isset($reachable[$placement['fieldUid']])) {
                            $reachable[$uid] = true;
                        }
                    }
                }
            }
        } while (count($reachable) !== $count);

        $schemas = array_intersect_key($schemas, $reachable);
        $roots = [];

        foreach (Craft::$app->getFields()->getAllLayouts() as $layout) {
            foreach ($layout->getCustomFieldElements() as $placement) {
                $uid = $placement->getFieldUid();

                if ($uid === $fieldUid) {
                    $roots[$placement->uid] = ['fieldUid' => $uid, 'layoutUid' => $layout->uid, 'direct' => true];
                } elseif (isset($schemas[$uid])) {
                    $roots[$placement->uid] = ['fieldUid' => $uid, 'layoutUid' => $layout->uid, 'direct' => false];
                }
            }
        }

        return ['version' => 1, 'fieldUid' => $fieldUid, 'roots' => $roots, 'schemas' => $schemas];
    }

    /** Transform an unsaved container value. Context describes its containing owner, never a synthetic element. */
    public function transformValue(mixed $value, string $containerFieldUid, array $map, callable $transform, array $context = []): array
    {
        $this->_validateMap($map);
        $stats = ['matched' => 0, 'changed' => 0];
        $context += ['elementId' => null, 'siteId' => null, 'rowId' => null, 'path' => [], 'hasDurableOwner' => false];
        $value = $this->_transform($value, $containerFieldUid, $map, $transform, $context, $stats, 0);
        RawJson::encode($value);

        return ['value' => $value] + $stats;
    }

    /** Write mode requires the caller's transaction; inspection never writes. */
    public function modifyFieldValues(array $map, callable $transform, array $options = []): array
    {
        $this->_validateMap($map);
        $db = $options['db'] ?? Craft::$app->getDb();
        $dryRun = $options['dryRun'] ?? false;

        if (!$db instanceof Connection || (!$dryRun && !$db->getTransaction()?->getIsActive())) {
            throw new RuntimeException('Raw content writes require an active transaction on the supplied database connection.');
        }

        $batchSize = $options['batchSize'] ?? 100;

        if (!is_int($batchSize) || $batchSize < 1 || $batchSize > 1000) {
            throw new InvalidArgumentException('batchSize must be between 1 and 1000.');
        }

        $result = ['rows' => 0, 'matched' => 0, 'wouldModify' => 0, 'modified' => 0, 'lastRowId' => 0];

        if ($map['roots'] === []) {
            return $result;
        }

        $after = $options['afterRowId'] ?? 0;

        while (true) {
            $query = (new Query())->select(['s.id', 's.elementId', 's.siteId', 's.content', 'e.type', 'e.enabled', 'e.dateDeleted', 'e.draftId', 'e.revisionId'])
                ->from(['s' => '{{%elements_sites}}'])->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[s.elementId]]')
                ->where(['>', 's.id', $after])->andWhere(['not', ['s.content' => null]])->orderBy(['s.id' => SORT_ASC])->limit($batchSize);

            foreach (['elementIds' => 's.elementId', 'siteIds' => 's.siteId'] as $option => $column) {
                if (array_key_exists($option, $options) && $options[$option] !== null) {
                    $query->andWhere([$column => $options[$option]]);
                }
            }

            foreach (['includeDrafts' => 'e.draftId', 'includeRevisions' => 'e.revisionId', 'includeTrashed' => 'e.dateDeleted'] as $option => $column) {
                if (($options[$option] ?? true) === false) {
                    $query->andWhere([$column => null]);
                }
            }

            if (($options['includeDisabled'] ?? true) === false) {
                $query->andWhere(['e.enabled' => true, 's.enabled' => true]);
            }

            $rows = $query->all($db);

            if (!$rows) {
                break;
            }

            foreach ($rows as $row) {
                $after = (int)$row['id'];
                $result['lastRowId'] = $after;
                $content = is_string($row['content']) ? RawJson::decode($row['content']) : $row['content'];

                if ($content instanceof \stdClass) {
                    $content = (array)$content;
                }

                if (!is_array($content)) {
                    throw new RuntimeException("Malformed element content at row {$after}.");
                }

                $before = $content;

                foreach ($map['roots'] as $placementUid => $root) {
                    if (!array_key_exists($placementUid, $content)) {
                        continue;
                    }

                    $context = ['rowId' => $after, 'elementId' => (int)$row['elementId'], 'siteId' => (int)$row['siteId'],
                        'elementType' => $row['type'], 'enabled' => (bool)$row['enabled'], 'trashed' => $row['dateDeleted'] !== null,
                        'draftId' => $row['draftId'], 'revisionId' => $row['revisionId'], 'rootFieldUid' => $root['fieldUid'],
                        'rootPlacementUid' => $placementUid, 'rootLayoutUid' => $root['layoutUid'], 'path' => [$placementUid], 'hasDurableOwner' => false];

                    if ($root['direct'] ?? false) {
                        $context += ['fieldUid' => $map['fieldUid'], 'placementUid' => $placementUid, 'layoutUid' => $root['layoutUid']];
                        $stats = ['matched' => 1, 'changed' => 0];
                        $rootChange = $this->_normaliseChange($content[$placementUid], $transform($content[$placementUid], $context), $stats);

                        if ($rootChange['action'] === 'remove') {
                            unset($content[$placementUid]);
                        } else {
                            $content[$placementUid] = $rootChange['value'];
                        }

                        $change = ['value' => $content[$placementUid] ?? null] + $stats;
                    } else {
                        $change = $this->transformValue($content[$placementUid], $root['fieldUid'], $map, $transform, $context);
                        $content[$placementUid] = $change['value'];
                    }

                    $result['matched'] += $change['matched'];
                    $result['wouldModify'] += $change['changed'];
                }

                if (RawJson::same($before, $content)) {
                    continue;
                }

                $result['rows']++;

                if ($dryRun) {
                    continue;
                }

                // Lock and compare after transformation, before updating the entire row.
                $current = $db->createCommand('SELECT [[content]] FROM {{%elements_sites}} WHERE [[id]] = :id FOR UPDATE', [':id' => $after])->queryScalar();
                $current = is_string($current) ? RawJson::decode($current) : $current;

                if (!RawJson::same($current, $before)) {
                    throw new RuntimeException("Content changed concurrently at row {$after}.");
                }

                $db->createCommand()->update('{{%elements_sites}}', ['content' => new Expression(':rawContent', [':rawContent' => RawJson::encode(is_string($row['content']) ? RawJson::preserve($row['content'], $content) : $content)])], ['id' => $after])->execute();
                $result['modified']++;
                // Raw writes bypass element events, so Matrix anchor reference checks must read this element again.
                Vizy::$plugin->getAnchors()->markReferenceElementsWritten([$row['elementId']]);
                $this->invalidateAfterCommit($db);
            }
        }

        return $result;
    }

    /** Copies a field into paired placements while leaving every source value untouched. */
    public function copyFieldValues(array $map, array $placementMap, callable $transform, array $options = []): array
    {
        $this->_validateMap($map);

        foreach ($placementMap as $sourcePlacementUid => $destinationPlacementUid) {
            if (!is_string($sourcePlacementUid) || $sourcePlacementUid === '' || !is_string($destinationPlacementUid) || $destinationPlacementUid === '') {
                throw new InvalidArgumentException('Field copy placement maps must pair non-empty placement UUIDs.');
            }
        }

        $db = $options['db'] ?? Craft::$app->getDb();
        $dryRun = $options['dryRun'] ?? false;
        $overwrite = $options['overwrite'] ?? false;
        $skipConflicts = $options['skipConflicts'] ?? false;
        $skipEmptySources = $options['skipEmptySources'] ?? false;
        $onConflict = $options['onConflict'] ?? null;

        if (!$db instanceof Connection || (!$dryRun && !$db->getTransaction()?->getIsActive())) {
            throw new RuntimeException('Raw content writes require an active transaction on the supplied database connection.');
        }

        if ($onConflict !== null && !is_callable($onConflict)) {
            throw new InvalidArgumentException('onConflict must be callable.');
        }

        $batchSize = $options['batchSize'] ?? 100;

        if (!is_int($batchSize) || $batchSize < 1 || $batchSize > 1000) {
            throw new InvalidArgumentException('batchSize must be between 1 and 1000.');
        }

        $result = [
            'rows' => 0,
            'matched' => 0,
            'copied' => 0,
            'alreadyCopied' => 0,
            'skippedExisting' => 0,
            'skippedEmpty' => 0,
            'modified' => 0,
            'lastRowId' => 0,
        ];

        if ($map['roots'] === []) {
            return $result;
        }

        $after = $options['afterRowId'] ?? 0;

        while (true) {
            $query = (new Query())->select(['s.id', 's.elementId', 's.siteId', 's.content', 'e.type', 'e.enabled', 'e.dateDeleted', 'e.draftId', 'e.revisionId'])
                ->from(['s' => '{{%elements_sites}}'])->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[s.elementId]]')
                ->where(['>', 's.id', $after])->andWhere(['not', ['s.content' => null]])->orderBy(['s.id' => SORT_ASC])->limit($batchSize);

            foreach (['elementIds' => 's.elementId', 'siteIds' => 's.siteId'] as $option => $column) {
                if (array_key_exists($option, $options) && $options[$option] !== null) {
                    $query->andWhere([$column => $options[$option]]);
                }
            }

            foreach (['includeDrafts' => 'e.draftId', 'includeRevisions' => 'e.revisionId', 'includeTrashed' => 'e.dateDeleted'] as $option => $column) {
                if (($options[$option] ?? true) === false) {
                    $query->andWhere([$column => null]);
                }
            }

            if (($options['includeDisabled'] ?? true) === false) {
                $query->andWhere(['e.enabled' => true, 's.enabled' => true]);
            }

            $rows = $query->all($db);

            if (!$rows) {
                break;
            }

            foreach ($rows as $row) {
                $after = (int)$row['id'];
                $result['lastRowId'] = $after;
                $content = is_string($row['content']) ? RawJson::decode($row['content']) : $row['content'];

                if ($content instanceof \stdClass) {
                    $content = (array)$content;
                }

                if (!is_array($content)) {
                    throw new RuntimeException("Malformed element content at row {$after}.");
                }

                $before = $content;

                foreach ($map['roots'] as $placementUid => $root) {
                    if (!array_key_exists($placementUid, $content)) {
                        continue;
                    }

                    $context = [
                        'rowId' => $after,
                        'elementId' => (int)$row['elementId'],
                        'siteId' => (int)$row['siteId'],
                        'elementType' => $row['type'],
                        'enabled' => (bool)$row['enabled'],
                        'trashed' => $row['dateDeleted'] !== null,
                        'draftId' => $row['draftId'],
                        'revisionId' => $row['revisionId'],
                        'rootFieldUid' => $root['fieldUid'],
                        'rootPlacementUid' => $placementUid,
                        'rootLayoutUid' => $root['layoutUid'],
                        'path' => [$placementUid],
                        'hasDurableOwner' => false,
                    ];

                    if ($root['direct'] ?? false) {
                        $destinationPlacementUid = $placementMap[$placementUid] ?? null;

                        if ($destinationPlacementUid === null) {
                            throw new RuntimeException("No destination placement was prepared for source placement {$placementUid}.");
                        }

                        $context += [
                            'fieldUid' => $map['fieldUid'],
                            'placementUid' => $placementUid,
                            'destinationPlacementUid' => $destinationPlacementUid,
                            'layoutUid' => $root['layoutUid'],
                        ];
                        $result['matched']++;

                        if ($skipEmptySources && $this->_vacantCopyValue($content[$placementUid])) {
                            $result['skippedEmpty']++;

                            continue;
                        }

                        $replacement = $transform($content[$placementUid], $context);

                        if (array_key_exists($destinationPlacementUid, $content)) {
                            if (RawJson::same($content[$destinationPlacementUid], $replacement)) {
                                $result['alreadyCopied']++;

                                continue;
                            }

                            if (!$overwrite && !$this->_vacantCopyValue($content[$destinationPlacementUid])) {
                                if (!$skipConflicts) {
                                    throw new RuntimeException('The destination field contains content that differs from the planned conversion. Its source was not changed.');
                                }

                                $result['skippedExisting']++;

                                if ($onConflict !== null) {
                                    $onConflict($content[$placementUid], $content[$destinationPlacementUid], $replacement, $context);
                                }

                                continue;
                            }
                        }

                        $content[$destinationPlacementUid] = $replacement;
                        $result['copied']++;
                    } else {
                        $content[$placementUid] = $this->_copy(
                            $content[$placementUid],
                            $root['fieldUid'],
                            $map,
                            $placementMap,
                            $transform,
                            $context,
                            $result,
                            $overwrite,
                            $skipConflicts,
                            $skipEmptySources,
                            $onConflict,
                            0,
                        );
                    }
                }

                if (RawJson::same($before, $content)) {
                    continue;
                }

                $result['rows']++;

                if ($dryRun) {
                    continue;
                }

                $current = $db->createCommand('SELECT [[content]] FROM {{%elements_sites}} WHERE [[id]] = :id FOR UPDATE', [':id' => $after])->queryScalar();
                $current = is_string($current) ? RawJson::decode($current) : $current;

                if (!RawJson::same($current, $before)) {
                    throw new RuntimeException("Content changed concurrently at row {$after}.");
                }

                $db->createCommand()->update('{{%elements_sites}}', [
                    'content' => new Expression(':rawContent', [
                        ':rawContent' => RawJson::encode(is_string($row['content']) ? RawJson::preserve($row['content'], $content) : $content),
                    ]),
                ], ['id' => $after])->execute();
                $result['modified']++;
                // Raw writes bypass element events, so Matrix anchor reference checks must read this element again.
                Vizy::$plugin->getAnchors()->markReferenceElementsWritten([$row['elementId']]);
                $this->invalidateAfterCommit($db);
            }
        }

        return $result;
    }


    /** @internal Called by content writers only after a successful database update. */
    public function invalidateAfterCommit(Connection $db): void
    {
        if (!$db->getTransaction()?->getIsActive()) {
            throw new RuntimeException('Cache invalidation requires the writer transaction.');
        }

        if ($this->invalidationScheduled) {
            return;
        }

        $this->invalidationScheduled = true;
        $commit = $rollback = null;
        $cleanup = function() use ($db, &$commit, &$rollback): void {
            $db->off(Connection::EVENT_COMMIT_TRANSACTION, $commit);
            $db->off(Connection::EVENT_ROLLBACK_TRANSACTION, $rollback);
            $this->invalidationScheduled = false;
        };
        $commit = function() use ($cleanup): void {
            $cleanup();
            Craft::$app->getElements()->invalidateAllCaches();
        };
        $rollback = function() use ($cleanup): void {
            $cleanup();
        };
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, $commit);
        $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, $rollback);
    }


    // Private Methods
    // =========================================================================

    private function _validateMap(array $map): void
    {
        if (($map['version'] ?? null) !== 1 || !is_string($map['fieldUid'] ?? null) || !is_array($map['schemas'] ?? null) || !is_array($map['roots'] ?? null)) {
            throw new InvalidArgumentException('Unsupported or incomplete raw content location map.');
        }
    }

    private function _copy(
        mixed $value,
        string $fieldUid,
        array $map,
        array $placementMap,
        callable $transform,
        array $context,
        array &$stats,
        bool $overwrite,
        bool $skipConflicts,
        bool $skipEmptySources,
        ?callable $onConflict,
        int $depth,
    ): mixed {
        if ($depth > 64) {
            throw new RuntimeException('Embedded content exceeds the migration traversal depth limit.');
        }

        $definition = $map['schemas'][$fieldUid] ?? null;

        if (!$definition) {
            return $value;
        }

        $adapter = $this->adapters[$definition['adapter']] ?? null;

        if (!$adapter || !method_exists($adapter, 'copy')) {
            throw new RuntimeException('A containing field does not support non-destructive field copies: ' . $definition['adapter']);
        }

        return $adapter->copy($value, $definition['schema'], function(mixed $raw, array $placement, array $segment) use (
            $fieldUid,
            $map,
            $placementMap,
            $transform,
            $context,
            &$stats,
            $overwrite,
            $skipConflicts,
            $skipEmptySources,
            $onConflict,
            $depth,
        ): array {
            $segment += [
                'containerFieldUid' => $fieldUid,
                'fieldUid' => $placement['fieldUid'],
                'layoutUid' => $placement['layoutUid'],
            ];
            $childContext = array_replace($context, [
                'containerFieldUid' => $fieldUid,
                'fieldUid' => $placement['fieldUid'],
                'placementUid' => $placement['placementUid'],
                'layoutUid' => $placement['layoutUid'],
                'path' => [...$context['path'], $segment],
                'hasDurableOwner' => false,
            ]);

            if ($placement['fieldUid'] !== $map['fieldUid']) {
                $nested = $this->_copy(
                    $raw,
                    $placement['fieldUid'],
                    $map,
                    $placementMap,
                    $transform,
                    $childContext,
                    $stats,
                    $overwrite,
                    $skipConflicts,
                    $skipEmptySources,
                    $onConflict,
                    $depth + 1,
                );

                return RawJson::same($nested, $raw)
                    ? ['action' => 'unchanged']
                    : ['action' => 'replace', 'value' => $nested];
            }

            $destinationPlacementUid = $placementMap[$placement['placementUid']] ?? null;

            if ($destinationPlacementUid === null) {
                throw new RuntimeException("No destination placement was prepared for source placement {$placement['placementUid']}.");
            }

            $childContext['destinationPlacementUid'] = $destinationPlacementUid;
            $fieldSlots = $segment['fieldSlots'] ?? [];
            $stats['matched']++;

            if ($skipEmptySources && $this->_vacantCopyValue($raw)) {
                $stats['skippedEmpty']++;

                return ['action' => 'unchanged'];
            }

            $replacement = $transform($raw, $childContext);

            if (array_key_exists($destinationPlacementUid, $fieldSlots)) {
                if (RawJson::same($fieldSlots[$destinationPlacementUid], $replacement)) {
                    $stats['alreadyCopied']++;

                    return ['action' => 'unchanged'];
                }

                if (!$overwrite && !$this->_vacantCopyValue($fieldSlots[$destinationPlacementUid])) {
                    if (!$skipConflicts) {
                        throw new RuntimeException('The destination field contains content that differs from the planned conversion. Its source was not changed.');
                    }

                    $stats['skippedExisting']++;

                    if ($onConflict !== null) {
                        $onConflict($raw, $fieldSlots[$destinationPlacementUid], $replacement, $childContext);
                    }

                    return ['action' => 'unchanged'];
                }
            }

            $stats['copied']++;

            return [
                'action' => 'copy',
                'placementUid' => $destinationPlacementUid,
                'value' => $replacement,
            ];
        });
    }

    private function _vacantCopyValue(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    private function _transform(mixed $value, string $fieldUid, array $map, callable $transform, array $context, array &$stats, int $depth): mixed
    {
        if ($depth > 64) {
            throw new RuntimeException('Embedded content exceeds the migration traversal depth limit.');
        }

        $definition = $map['schemas'][$fieldUid] ?? null;

        if (!$definition) {
            return $value;
        }

        $adapter = $this->adapters[$definition['adapter']] ?? null;

        if (!$adapter) {
            throw new RuntimeException('Required raw content adapter is unavailable: ' . $definition['adapter']);
        }

        return $adapter->transform($value, $definition['schema'], function(mixed $raw, array $placement, array $segment) use ($fieldUid, $map, $transform, $context, &$stats, $depth): array {
            $segment += ['containerFieldUid' => $fieldUid, 'fieldUid' => $placement['fieldUid'], 'layoutUid' => $placement['layoutUid']];
            $childContext = array_replace($context, ['containerFieldUid' => $fieldUid, 'fieldUid' => $placement['fieldUid'],
                'placementUid' => $placement['placementUid'], 'layoutUid' => $placement['layoutUid'],
                'path' => [...$context['path'], $segment], 'hasDurableOwner' => false]);
            $nested = $raw;

            if ($placement['fieldUid'] !== $map['fieldUid']) {
                $nested = $this->_transform($raw, $placement['fieldUid'], $map, $transform, $childContext, $stats, $depth + 1);

                return ['action' => 'replace', 'value' => $nested];
            }

            $stats['matched']++;

            return $this->_normaliseChange($nested, $transform($nested, $childContext), $stats);
        });
    }

    private function _normaliseChange(mixed $value, mixed $change, array &$stats): array
    {
        if (!is_array($change) || !in_array($change['action'] ?? null, ['unchanged', 'replace', 'remove'], true)
            || ($change['action'] === 'replace' && !array_key_exists('value', $change))) {
            throw new InvalidArgumentException('Return Change::unchanged(), Change::replace($value), or Change::remove().');
        }

        if ($change['action'] === 'unchanged') {
            return ['action' => 'replace', 'value' => $value];
        }

        if ($change['action'] === 'remove') {
            $stats['changed']++;

            return $change;
        }

        if (!RawJson::same($change['value'], $value)) {
            $stats['changed']++;
        }

        return $change;
    }
}
