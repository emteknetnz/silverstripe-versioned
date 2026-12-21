<?php

declare(strict_types=1);

namespace SilverStripe\Versioned;

use SilverStripe\Admin\Api\Records\RecordWriter;
use SilverStripe\Core\Extension;
use SilverStripe\ORM\DataObject;

/**
 * Publishes a record that is not versioned, and the versioned records it owns, when the API writes it, as
 * RecursivePublishableHandler does for a save in the CMS. It runs inside the write's transaction, after the live table
 * guard's check, because a recursive publish is a publish.
 *
 * @extends Extension<RecordWriter>
 */
class RecursivePublishOnApiWriteExtension extends Extension
{
    /**
     * @param string[] $keys The sent API keys
     */
    protected function onAfterWriteInTransaction(DataObject $record, array $keys): void
    {
        // A versioned record has an explicit publish already
        if (!$record->hasExtension(Versioned::class)) {
            /** @var RecursivePublishable|DataObject $record */
            $record->publishRecursive();
        }
    }
}
