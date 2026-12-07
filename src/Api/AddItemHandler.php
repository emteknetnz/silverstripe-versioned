<?php

namespace SilverStripe\Versioned\Api;

use SilverStripe\Admin\Api\ApiContext;
use SilverStripe\Admin\Api\ApiException;
use SilverStripe\Admin\Api\ResourceRegistry;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

/**
 * Action add-item: adds the record at a served address to the set as an explicit item, through ChangeSet::addObject().
 */
class AddItemHandler
{
    use Injectable;

    public function handle(ApiContext $context, array $data): void
    {
        $resource = $data['resource'] ?? null;
        $parts = is_string($resource) ? explode('/', $resource) : [];
        $entry = count($parts) === 2 ? ResourceRegistry::singleton()->findByAddress($parts[0], $parts[1]) : null;
        if (!$entry || $entry->isContextOnly() || $entry->isSingleton()) {
            throw new ApiException(422, 'validation_failed', 'The resource is not a served address.', 'resource');
        }
        $className = $entry->getClassName();
        if (!DataObject::singleton($className)->hasExtension(Versioned::class)) {
            throw new ApiException(422, 'not_versioned', 'The records of this resource are not versioned.', 'resource');
        }
        $id = $data['id'] ?? null;
        $record = (is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]*$/', (string) $id)
            ? DataObject::get($className)->byID((string) $id)
            : null;
        $member = $context->getMember();
        if (!$record || !$entry->isServedClassName($record->ClassName) || !$entry->hasPermission($member) || !$record->canView($member)) {
            throw new ApiException(422, 'validation_failed', 'The record does not exist or you cannot view it.', 'id');
        }
        $context->getRecord()->addObject($record);
    }
}
