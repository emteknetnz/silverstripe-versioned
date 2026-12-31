<?php

declare(strict_types=1);

namespace SilverStripe\Versioned\Api;

use SilverStripe\Admin\Api\ApiContext;
use SilverStripe\Admin\Api\Operations\RecordOperationEndState;
use SilverStripe\Admin\Api\Operations\RecordOperationHandler;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

/**
 * The archive operation: removes the record, and what cascades from it, from both stages.
 */
class ArchiveRecordHandler implements RecordOperationHandler, RecordOperationEndState
{
    use Injectable;

    public function handle(ApiContext $context, array $data): array
    {
        $record = $context->getRecord();
        // doArchive() deletes the record, which clears its ID
        $id = (int) $record->ID;
        $record->doArchive();
        return ['id' => $id];
    }

    public function isDone(DataObject $record): bool
    {
        // A batch can archive a record through another one, such as a file through its folder
        return !Versioned::get_versionnumber_by_stage($record::class, Versioned::DRAFT, $record->ID, false)
            && !Versioned::get_versionnumber_by_stage($record::class, Versioned::LIVE, $record->ID, false);
    }
}
