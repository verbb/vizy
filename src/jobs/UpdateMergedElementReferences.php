<?php
namespace verbb\vizy\jobs;

use verbb\vizy\Vizy;
use verbb\vizy\services\MergedElementReferences;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Queue;
use craft\queue\BaseJob;

/**
 * Points Vizy content at the element that prevailed when Craft merged two elements.
 */
class UpdateMergedElementReferences extends BaseJob
{
    // Constants
    // =========================================================================

    /** Seconds a job runs before it carries on in another, well within the queue's time limit. */
    private const TIME_BUDGET = 120;


    // Properties
    // =========================================================================

    public int $mergedElementId;
    public int $prevailingElementId;
    public string $mergedUid;
    public string $prevailingUid;

    /** The last row of stored content already updated, when an earlier job ran out of time. */
    public int $afterRowId = 0;


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        // Get this first, so the job always fails while Vizy is disabled and can be retried.
        $service = Vizy::$plugin->getMergedElementReferences();

        // Craft deletes the merged element once the merge succeeds. If it's still live, the merge didn't go ahead (a
        // queue outside the database keeps the job even if the merge rolls back), or it was restored since.
        if ((new Query())->from(Table::ELEMENTS)->where(['id' => $this->mergedElementId, 'dateDeleted' => null])->exists()) {
            Vizy::info('Left Vizy references to element {id} unchanged, because it hasn’t been merged into element {prevailingId}.', ['id' => $this->mergedElementId, 'prevailingId' => $this->prevailingElementId]);

            return;
        }

        $rewrite = $service->createRewrite($this->mergedElementId, $this->prevailingElementId, $this->mergedUid, $this->prevailingUid);
        $maxId = (int)(new Query())->from(Table::ELEMENTS_SITES)->max('id');
        $start = microtime(true);
        $from = $this->afterRowId;

        while ($from < $maxId) {
            $to = $from + MergedElementReferences::RANGE_SIZE;
            $service->updateRange($rewrite, $from, $to);
            $from = $to;
            $this->setProgress($queue, min(1, $from / max(1, $maxId)));

            if ($from < $maxId && microtime(true) - $start > self::TIME_BUDGET) {
                Queue::push(new self([
                    'mergedElementId' => $this->mergedElementId,
                    'prevailingElementId' => $this->prevailingElementId,
                    'mergedUid' => $this->mergedUid,
                    'prevailingUid' => $this->prevailingUid,
                    'afterRowId' => $from,
                ]));

                return;
            }
        }

        // Rows added since the highest ID was read.
        $service->updateRange($rewrite, max($from, $maxId), null);
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft also asks for this just before running the job, where an error would stop the rest of the queue. Vizy’s
        // translations aren’t available while it’s disabled.
        return Vizy::$plugin ? Craft::t('vizy', 'Updating Vizy references to merged elements') : 'Updating Vizy references to merged elements';
    }
}
