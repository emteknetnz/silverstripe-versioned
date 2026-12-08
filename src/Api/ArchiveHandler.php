<?php

namespace SilverStripe\Versioned\Api;

use SilverStripe\Admin\Api\ApiController;
use SilverStripe\Admin\Api\ApiException;
use SilverStripe\Admin\Api\RecordLister;
use SilverStripe\Admin\Api\RecordResolver;
use SilverStripe\Admin\Api\ResourceHandler;
use SilverStripe\Admin\Api\ResourceRegistry;
use SilverStripe\Admin\Api\ServedClass;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;

/**
 * Serves versioned/archive: the records that no stage holds, across every served versioned class.
 * An archived record has no row in a stage, so the record routes of its own resource cannot load it.
 */
class ArchiveHandler implements ResourceHandler
{
    use Injectable;

    public function handleApiRequest(HTTPRequest $request, string $rest, ApiController $controller): HTTPResponse
    {
        $member = Security::getCurrentUser();
        $method = $request->httpMethod();
        $isList = $method === 'GET' && $rest === '';
        $isRestore = $method === 'POST' && $rest === ':restore';
        if (!$isList && !$isRestore) {
            throw RecordResolver::singleton()->createNotFound();
        }
        if (!Permission::checkMember($member, 'CMS_ACCESS_ArchiveAdmin')) {
            throw new ApiException(403, 'forbidden', 'You cannot use the archive.');
        }
        if ($isList) {
            return $controller->jsonSuccess(200, $this->list($request, $member))->addHeader('Cache-Control', 'private');
        }
        return $this->restore($controller->parseJsonBody($request), $member, $controller);
    }

    private function list(HTTPRequest $request, Member $member): array
    {
        [$limit, $offset] = RecordLister::singleton()->readPaging($request);
        $entries = $this->readEntries($member);
        $filter = $request->getVar('filter');
        if ($filter !== null) {
            $address = is_array($filter) && count($filter) === 1 ? ($filter['resource'] ?? null) : null;
            if (!is_string($address) || !isset($entries[$address])) {
                throw new ApiException(400, 'invalid_filter', 'The filter must be filter[resource]=<module>/<resource>.');
            }
            $entries = [$address => $entries[$address]];
        }
        $rows = [];
        foreach ($entries as $address => $entry) {
            $list = Versioned::getArchivedOnly($entry->getClassName());
            if ($entry->getFilter()) {
                $list = $list->filter($entry->getFilter());
            }
            foreach ($list as $record) {
                if (!$entry->isServedClassName($record->ClassName) || !$record->canView($member)) {
                    continue;
                }
                $rows[] = [
                    'className' => $record->ClassName,
                    'id' => $record->ID,
                    'resource' => $address,
                    'title' => (string) $record->getTitle(),
                    'archivedAt' => (string) $record->LastEdited,
                    'archivedBy' => $record->Author()?->getName(),
                    'restoreToRoot' => $this->isParentArchived($record),
                    'can' => ['restore' => (bool) $record->canRestoreToDraft($member)],
                ];
            }
        }
        // The same time sorts by resource and ID so that a page is stable
        usort($rows, fn (array $a, array $b) => [$b['archivedAt'], $a['resource'], $a['id']]
            <=> [$a['archivedAt'], $b['resource'], $b['id']]);
        return [
            'items' => array_slice($rows, $offset, $limit),
            'total' => count($rows),
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    private function restore(array $body, Member $member, ApiController $controller): HTTPResponse
    {
        $address = $body['resource'] ?? null;
        $entries = $this->readEntries($member);
        if (!is_string($address) || !isset($entries[$address])) {
            throw new ApiException(422, 'validation_failed', 'The resource is not a served versioned resource.', 'resource');
        }
        $entry = $entries[$address];
        $id = $body['id'] ?? null;
        $record = null;
        if ((is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]{0,18}$/', (string) $id)) {
            $record = Versioned::get_latest_version($entry->getClassName(), $id);
        }
        if (!$record || !$entry->isServedClassName($record->ClassName) || !$record->canView($member)) {
            throw new ApiException(422, 'validation_failed', 'The id names no record of this resource.', 'id');
        }
        if (!$record->isArchived()) {
            throw new ApiException(409, 'not_archived', 'The record is not archived.');
        }
        if (!$record->canRestoreToDraft($member)) {
            throw new ApiException(403, 'forbidden', 'You cannot restore this record.');
        }
        $movedToRoot = $this->isParentArchived($record);
        if ($record instanceof SiteTree) {
            $record->doRestoreToStage();
        } else {
            $record->writeToStage(Versioned::DRAFT);
        }
        $link = $entry->getLink((string) $record->ID);
        return $controller->jsonSuccess(200, [
            'resource' => $address,
            'id' => $record->ID,
            'movedToRoot' => $movedToRoot,
            'links' => ['self' => $link],
        ])->addHeader('Location', $link);
    }

    /**
     * SiteTree::isParentArchived() is protected, so this repeats its rule.
     */
    private function isParentArchived(DataObject $record): bool
    {
        if (!($record instanceof SiteTree) || !$record->ParentID) {
            return false;
        }
        $parent = Versioned::get_latest_version(SiteTree::class, $record->ParentID);
        return !$parent || !$parent->isOnDraft();
    }

    /**
     * @return array<string, ServedClass> By address, the entries with a staged class whose section the member may use
     */
    private function readEntries(Member $member): array
    {
        $entries = [];
        foreach (ResourceRegistry::singleton()->getServedClasses() as $address => $entry) {
            $singleton = $entry->getClassName()::singleton();
            if ($singleton->hasExtension(Versioned::class) && $singleton->hasStages() && $entry->hasPermission($member)) {
                $entries[$address] = $entry;
            }
        }
        return $entries;
    }
}
