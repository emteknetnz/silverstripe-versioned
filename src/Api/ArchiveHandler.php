<?php

declare(strict_types=1);

namespace SilverStripe\Versioned\Api;

use SilverStripe\Admin\Api\ApiController;
use SilverStripe\Admin\Api\ApiException;
use SilverStripe\Admin\Api\Records\RecordLister;
use SilverStripe\Admin\Api\ResourceHandler;
use SilverStripe\Admin\Api\ResourceRegistry;
use SilverStripe\Admin\Api\ServedClass;
use SilverStripe\Admin\Dev\Sabotage;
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
            throw $controller->createNotFound();
        }
        if (!Permission::checkMember($member, 'CMS_ACCESS_ArchiveAdmin')) {
            throw new ApiException(403, 'forbidden', _t(__CLASS__ . '.FORBIDDEN', 'You cannot use the archive.'));
        }
        if ($isList) {
            return $this->createJsonResponse($this->list($request, $member))->addHeader('Cache-Control', 'private');
        }
        return $this->restore($controller->parseJsonBody($request), $member, $controller);
    }

    /**
     * @return array{items: array, total: int, limit: int, offset: int}
     */
    private function list(HTTPRequest $request, Member $member): array
    {
        [$limit, $offset] = RecordLister::singleton()->readPaging($request);
        $entries = $this->readEntries($member);
        $filter = $request->getVar('filter');
        if ($filter !== null) {
            $address = is_array($filter) && count($filter) === 1 ? ($filter['resource'] ?? null) : null;
            if (!is_string($address) || !isset($entries[$address])) {
                throw new ApiException(
                    400,
                    'invalid_filter',
                    _t(__CLASS__ . '.INVALID_FILTER', 'The filter must be filter[resource]=<module>/<resource> of a versioned resource.')
                );
            }
            $entries = [$address => $entries[$address]];
        }
        $found = [];
        foreach ($entries as $address => $entry) {
            /** @var class-string<DataObject> $class */
            $class = $entry->getClassName();
            foreach (Versioned::getArchivedOnly($class) as $record) {
                if ($entry->isServedClassName($record->ClassName) && $record->canView($member)) {
                    $found[] = [$address, $record];
                }
            }
        }
        // The same time sorts by resource and ID so that a page is stable
        usort($found, fn (array $a, array $b) => [$b[1]->LastEdited, $a[0], $a[1]->ID] <=> [$a[1]->LastEdited, $b[0], $b[1]->ID]);
        $page = array_slice($found, $offset, $limit);
        $authors = $this->readAuthors(array_map(fn (array $row) => $row[1], $page));
        $draftParentIDs = $this->readDraftParentIDs(array_map(fn (array $row) => $row[1], $page));
        $items = [];
        foreach ($page as [$address, $record]) {
            $items[] = [
                'className' => $record->ClassName,
                'id' => $record->ID,
                'resource' => $address,
                'title' => (string) $record->getTitle(),
                'archivedAt' => (string) $record->LastEdited,
                'archivedBy' => $authors[$record->AuthorID] ?? null,
                'restoreToRoot' => $this->isParentArchived($record, $draftParentIDs),
                'can' => ['restore' => (bool) $record->canRestoreToDraft($member)],
            ];
        }
        return ['items' => $items, 'total' => count($found), 'limit' => $limit, 'offset' => $offset];
    }

    private function restore(array $body, Member $member, ApiController $controller): HTTPResponse
    {
        $address = $body['resource'] ?? null;
        $entries = $this->readEntries($member);
        if (!is_string($address) || !isset($entries[$address])) {
            throw new ApiException(
                422,
                'validation_failed',
                _t(__CLASS__ . '.INVALID_RESOURCE', 'The resource is not a served versioned resource.'),
                'resource'
            );
        }
        $entry = $entries[$address];
        $id = $body['id'] ?? null;
        $record = null;
        if ((is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]{0,18}$/', (string) $id)) {
            $record = Versioned::get_latest_version($entry->getClassName(), $id);
        }
        if (!$record || !$entry->isServedClassName($record->ClassName) || !$record->canView($member)) {
            throw new ApiException(
                422,
                'validation_failed',
                _t(__CLASS__ . '.INVALID_ID', 'The id names no record of this resource.'),
                'id'
            );
        }
        if (!$record->isArchived()) {
            throw new ApiException(409, 'not_archived', _t(__CLASS__ . '.NOT_ARCHIVED', 'The record is not archived.'));
        }
        // Jig sabotage switch, removed before the pull requests (see Sabotage)
        if (!Sabotage::isOn('restore-skips-check') && !$record->canRestoreToDraft($member)) {
            throw new ApiException(403, 'forbidden', _t(__CLASS__ . '.FORBIDDEN_RESTORE', 'You cannot restore this record.'));
        }
        $movedToRoot = $this->isParentArchived($record, $this->readDraftParentIDs([$record]));
        if ($record instanceof SiteTree) {
            $record->doRestoreToStage();
        } else {
            $record->writeToStage(Versioned::DRAFT);
        }
        $link = $entry->getLink((string) $record->ID);
        return $this->createJsonResponse([
            'resource' => $address,
            'id' => $record->ID,
            'movedToRoot' => $movedToRoot,
            'links' => ['self' => $link],
        ])->addHeader('Location', $link)->addHeader('Cache-Control', 'no-store');
    }

    private function createJsonResponse(array $data): HTTPResponse
    {
        return HTTPResponse::create(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200)
            ->addHeader('Content-Type', 'application/json');
    }

    /**
     * @param DataObject[] $records
     * @return array<int, string> Author names by member ID, from one query
     */
    private function readAuthors(array $records): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (DataObject $record) => $record->AuthorID, $records))));
        $names = [];
        // Always one query, so the shape of the work does not depend on whether a page has an author
        foreach (Member::get()->filter('ID', $ids ?: [0]) as $author) {
            $names[$author->ID] = $author->getName();
        }
        return $names;
    }

    /**
     * @param DataObject[] $records
     * @return string[] The IDs of the parents of the pages that have a row in the draft stage, from one query
     */
    private function readDraftParentIDs(array $records): array
    {
        $ids = [];
        foreach ($records as $record) {
            if ($record instanceof SiteTree && $record->ParentID) {
                $ids[] = $record->ParentID;
            }
        }
        if (!$ids) {
            return [];
        }
        return array_map('strval', Versioned::get_by_stage(SiteTree::class, Versioned::DRAFT)->filter('ID', array_unique($ids))->column('ID'));
    }

    /**
     * SiteTree::isParentArchived() is protected, so this repeats its rule: the parent has no row in the draft stage.
     *
     * @param string[] $draftParentIDs From readDraftParentIDs()
     */
    private function isParentArchived(DataObject $record, array $draftParentIDs): bool
    {
        return $record instanceof SiteTree && $record->ParentID && !in_array((string) $record->ParentID, $draftParentIDs, true);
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
