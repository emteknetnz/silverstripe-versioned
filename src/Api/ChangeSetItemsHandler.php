<?php

namespace SilverStripe\Versioned\Api;

use SilverStripe\Admin\Api\ApiContext;
use SilverStripe\Admin\Api\ResourceRegistry;
use SilverStripe\Admin\Api\SubResourceListHandler;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\RequestHandler;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\ChangeSet;

/**
 * Lists the items of a change set, each as a reference to a record that its own resource serves.
 */
class ChangeSetItemsHandler implements SubResourceListHandler
{
    public function appliesTo(DataObject $record): bool
    {
        return $record instanceof ChangeSet;
    }

    /**
     * @return array{items: array, total: int}
     */
    public function listSubResource(HTTPRequest $request, ApiContext $context, RequestHandler $controller): array
    {
        $set = $context->getRecord();
        // sync() returns early unless the set is open
        $set->sync();
        $items = [];
        foreach ($set->Changes()->sort('ID') as $item) {
            $items[] = [
                'ID' => (int) $item->ID,
                'Title' => $item->getTitle(),
                'ChangeType' => $item->getChangeType(),
                'Added' => $item->Added,
                'object' => [
                    'className' => $item->ObjectClass,
                    'id' => (int) $item->ObjectID,
                    'resource' => $this->findResource($item->ObjectClass),
                ],
                'referencedBy' => array_map('intval', $item->ReferencedBy()->sort('ID')->column('ID')),
            ];
        }
        return ['items' => $items, 'total' => count($items)];
    }

    private function findResource(string $className): ?string
    {
        foreach (ResourceRegistry::singleton()->getServedClasses() as $entry) {
            if ($entry->isServedClassName($className)) {
                return $entry->getAddress();
            }
        }
        return null;
    }
}
