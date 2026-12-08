<?php

namespace SilverStripe\Versioned\Api;

use SilverStripe\Admin\Api\ApiContext;
use SilverStripe\Admin\Api\ResourceRegistry;
use SilverStripe\Admin\Api\SubResourceListHandler;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\RequestHandler;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\ChangeSet;
use SilverStripe\Versioned\ChangeSetItem;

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
     * Reads write nothing: items the set has not stored yet are computed, with a null ID.
     *
     * @return array{items: array, total: int, meta: array{synced: bool}}
     */
    public function listSubResource(HTTPRequest $request, ApiContext $context, RequestHandler $controller): array
    {
        $set = $context->getRecord();
        $isOpen = $set->State === ChangeSet::STATE_OPEN;
        $implicit = $isOpen ? $set->calculateImplicit() : [];
        $items = [];
        $stored = [];
        foreach ($set->Changes()->sort('ID') as $item) {
            $key = $item->ObjectClass . '.' . $item->ObjectID;
            if ($isOpen && $item->Added === ChangeSetItem::IMPLICITLY) {
                // A stored implicit item that no explicit item owns any more is left out
                if (!isset($implicit[$key])) {
                    continue;
                }
                $stored[$key] = true;
            }
            $items[] = $this->representItem($item, (int) $item->ID, array_map(
                'intval',
                $item->ReferencedBy()->sort('ID')->column('ID')
            ));
        }
        $synced = true;
        if ($isOpen) {
            $synced = $set->isSynced();
            foreach ($implicit as $key => $props) {
                if (isset($stored[$props['ObjectClass'] . '.' . $props['ObjectID']])) {
                    continue;
                }
                $item = ChangeSetItem::create([
                    'ObjectID' => $props['ObjectID'],
                    'ObjectClass' => $props['ObjectClass'],
                    'ChangeSetID' => $set->ID,
                ]);
                $item->Added = ChangeSetItem::IMPLICITLY;
                $items[] = $this->representItem($item, null, array_map('intval', $props['ReferencedBy']));
            }
        }
        return ['items' => $items, 'total' => count($items), 'meta' => ['synced' => $synced]];
    }

    private function representItem(ChangeSetItem $item, ?int $id, array $referencedBy): array
    {
        return [
            'ID' => $id,
            'Title' => $item->getTitle(),
            'ChangeType' => $item->getChangeType(),
            'Added' => $item->Added,
            'object' => [
                'className' => $item->ObjectClass,
                'id' => (int) $item->ObjectID,
                'resource' => $this->findResource($item->ObjectClass),
            ],
            'referencedBy' => $referencedBy,
        ];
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
