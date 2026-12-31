<?php

declare(strict_types=1);

namespace SilverStripe\Versioned\Api;

use SilverStripe\Admin\Api\ApiContext;
use SilverStripe\Admin\Api\ApiException;
use SilverStripe\Admin\Api\Operations\RecordOperationEndState;
use SilverStripe\Admin\Api\Operations\RecordOperationHandler;
use SilverStripe\Admin\Api\Records\RecordRepresenter;
use SilverStripe\Admin\Dev\Sabotage;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

/**
 * The unpublish operation: removes the record from the live stage and keeps the draft.
 */
class UnpublishHandler implements RecordOperationHandler, RecordOperationEndState
{
    use Injectable;

    public function handle(ApiContext $context, array $data): array
    {
        $record = $context->getRecord();
        // doUnpublish() asks the version cache of Versioned, which a rolled back transaction does not clear
        // Jig sabotage switch, removed before the pull requests (see Sabotage)
        if (!Sabotage::isOn('unpublish-trusts-cache')) {
            $record->flushCache();
        }
        if (!$record->doUnpublish()) {
            $message = _t(__CLASS__ . '.NOT_PUBLISHED', 'The record is not published.');
            throw new ApiException(422, 'not_published', $message);
        }
        return RecordRepresenter::singleton()->representWritten($context);
    }

    public function isDone(DataObject $record): bool
    {
        // Not isPublished(), because the version cache outlives a rollback
        return !Versioned::get_versionnumber_by_stage($record::class, Versioned::LIVE, $record->ID, false);
    }
}
