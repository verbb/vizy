<?php

declare(strict_types=1);

use craft\helpers\StringHelper;
use craft\queue\jobs\PropagateElements;
use craft\queue\jobs\ResaveElements;
use Tests\Support\Fixtures\AssetSpikeFixture;
use Tests\Support\Fixtures\MatrixSupportFixture;
use verbb\vizy\elements\MatrixAnchor;
use verbb\vizy\jobs\DeleteOrphanedMatrixAnchors;
use verbb\vizy\jobs\UpdateMergedElementReferences;
use verbb\vizy\Vizy;

// Craft doesn’t load a disabled plugin, so it has no instance or translations.
function whileVizyIsDisabled(Closure $callback): mixed
{
    $plugin = Vizy::$plugin;
    $i18n = Craft::$app->getI18n();
    $translations = $i18n->translations['vizy'];

    Vizy::$plugin = null;
    unset($i18n->translations['vizy']);

    try {
        return $callback();
    } finally {
        Vizy::$plugin = $plugin;
        $i18n->translations['vizy'] = $translations;
    }
}

it('keeps a waiting job without stopping the queue while Vizy is disabled', function(string $jobClass, array $config, string $description) {
    $queue = Craft::$app->getQueue();
    $job = new $jobClass($config);
    $id = $queue->push($job);

    try {
        expect($job->getDescription())->toBe($description);

        whileVizyIsDisabled(function() use ($queue, $id, $description) {
            expect($queue->getJobDetails($id)['job']->getDescription())->toBe($description)
                // An error while Craft names the job is thrown from here, and ends the whole run.
                ->and($queue->executeJob($id))->toBeTrue()
                ->and($queue->isFailed($id))->toBeTrue('The job is kept, so it can be retried once Vizy is enabled.');
        });
    } finally {
        $queue->release($id);
    }
})->with([
    'left-behind anchors' => [DeleteOrphanedMatrixAnchors::class, [], 'Deleting left-behind Vizy Matrix rows'],
    'merged element' => [UpdateMergedElementReferences::class, ['mergedElementId' => 999999, 'prevailingElementId' => 1, 'mergedUid' => 'merged', 'prevailingUid' => 'prevailing'], 'Updating Vizy references to merged elements'],
    // Element 1 is the admin user, so this looks like a merge that didn’t go ahead.
    'element still live' => [UpdateMergedElementReferences::class, ['mergedElementId' => 1, 'prevailingElementId' => 999999, 'mergedUid' => 'merged', 'prevailingUid' => 'prevailing'], 'Updating Vizy references to merged elements'],
]);

it('names its elements for Craft’s own jobs while Vizy is disabled', function(string $elementType, array $names) {
    $getNames = fn(): array => [$elementType::displayName(), $elementType::lowerDisplayName(), $elementType::pluralDisplayName(), $elementType::pluralLowerDisplayName()];

    expect($getNames())->toBe($names)
        ->and(whileVizyIsDisabled($getNames))->toBe($names);
})->with([
    'anchors' => [MatrixAnchor::class, ['Vizy Matrix Anchor', 'Vizy matrix anchor', 'Vizy Matrix Anchors', 'Vizy matrix anchors']],
]);

it('keeps Craft’s own jobs for anchors without stopping the queue while Vizy is disabled', function(string $jobClass) {
    AssetSpikeFixture::ensureAdminUser();
    $f = new MatrixSupportFixture();
    $uid = StringHelper::UUID();
    $owner = $f->save([$f->block($uid, $f->payload(['Row']))]);
    // Anchors can still be loaded without Vizy, so the job has to find one before it fails.
    $anchor = Vizy::$plugin->getAnchors()->getAnchor($owner, $f->field, $uid);
    $queue = Craft::$app->getQueue();
    $id = $queue->push(new $jobClass(['elementType' => MatrixAnchor::class, 'criteria' => ['id' => $anchor->id]]));

    try {
        whileVizyIsDisabled(function() use ($queue, $id) {
            expect($queue->executeJob($id))->toBeTrue()
                ->and($queue->isFailed($id))->toBeTrue('The job is kept, rather than finishing without saving the anchor.');
        });
    } finally {
        $queue->release($id);
    }
})->with([
    'resaved' => [ResaveElements::class],
    'propagated' => [PropagateElements::class],
]);
