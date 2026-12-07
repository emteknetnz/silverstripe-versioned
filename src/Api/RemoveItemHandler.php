<?php

namespace SilverStripe\Versioned\Api;

use SilverStripe\Admin\Api\ApiContext;
use SilverStripe\Admin\Api\ApiException;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Versioned\ChangeSetItem;

/**
 * Action remove-item: removes an explicit item and the implicit items only it owned, through ChangeSet::removeObject().
 */
class RemoveItemHandler
{
    use Injectable;

    public function handle(ApiContext $context, array $data): void
    {
        $set = $context->getRecord();
        $id = $data['item'] ?? null;
        $item = (is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]*$/', (string) $id)
            ? $set->Changes()->filter(['ID' => (string) $id, 'Added' => ChangeSetItem::EXPLICITLY])->first()
            : null;
        if (!$item) {
            throw new ApiException(422, 'validation_failed', 'The item is not an explicit item of this set.', 'item');
        }
        // removeObject() reads only the ID and the base class, and the record may be gone from draft
        $object = $item->ObjectClass::create();
        $object->ID = $item->ObjectID;
        $set->removeObject($object);
    }
}
