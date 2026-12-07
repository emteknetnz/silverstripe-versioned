<?php

namespace SilverStripe\Versioned\Api;

use SilverStripe\Admin\Api\ApiContext;
use SilverStripe\Admin\Api\ApiException;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Versioned\ChangeSet;

/**
 * Action publish: publishes every item of an open set and closes it.
 */
class PublishChangeSetHandler
{
    use Injectable;

    public function handle(ApiContext $context, array $data): void
    {
        $set = $context->getRecord();
        if ($set->State !== ChangeSet::STATE_OPEN) {
            throw new ApiException(422, 'not_open', 'The change set is not open.');
        }
        $set->sync();
        if (!$set->hasChanges()) {
            throw new ApiException(422, 'no_changes', 'The change set has no changes to publish.');
        }
        $set->publish(true);
    }
}
