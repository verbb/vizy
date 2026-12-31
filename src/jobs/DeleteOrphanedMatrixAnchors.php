<?php
namespace verbb\vizy\jobs;

use verbb\vizy\Vizy;
use verbb\vizy\services\Anchors;

use Craft;
use craft\helpers\Queue;
use craft\queue\BaseJob;

/**
 * Deletes Matrix anchors and rows left behind when their owner was removed without element events.
 */
class DeleteOrphanedMatrixAnchors extends BaseJob
{
    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        try {
            // Stop starting batches well within the queue's time limit.
            $result = Vizy::$plugin->getAnchors()->deleteOrphanedAnchors(timeBudget: 120);
        } finally {
            Craft::$app->getCache()->delete(Anchors::ORPHANS_QUEUED_CACHE_KEY);
        }

        // Each run is limited, so carry on in another job.
        if ($result['more'] && Craft::$app->getCache()->add(Anchors::ORPHANS_QUEUED_CACHE_KEY, true, 86400)) {
            Queue::push(new self());
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft also asks for this just before running the job, where an error would stop the rest of the queue. Vizy’s
        // translations aren’t available while it’s disabled.
        return Vizy::$plugin ? Craft::t('vizy', 'Deleting left-behind Vizy Matrix rows') : 'Deleting left-behind Vizy Matrix rows';
    }
}
