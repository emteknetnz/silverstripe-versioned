<?php

declare(strict_types=1);

namespace SilverStripe\Versioned\Api;

use SilverStripe\Admin\Api\ApiContext;
use SilverStripe\Admin\Api\ApiException;
use SilverStripe\Admin\Api\Operations\RecordOperationHandler;
use SilverStripe\Admin\Api\Records\RecordRepresenter;
use SilverStripe\Core\Injector\Injectable;

/**
 * The publish operation: writes the record and the records it owns to the live stage.
 */
class PublishHandler implements RecordOperationHandler
{
    use Injectable;

    public function handle(ApiContext $context, array $data): array
    {
        if (!$context->getRecord()->publishRecursive()) {
            $message = _t(__CLASS__ . '.FAILED', 'The record could not be published.');
            throw new ApiException(422, 'operation_failed', $message);
        }
        return RecordRepresenter::singleton()->representWritten($context);
    }
}
