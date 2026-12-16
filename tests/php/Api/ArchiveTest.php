<?php

namespace SilverStripe\Versioned\Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Admin\Api\ResourceRegistry;
use SilverStripe\Admin\Tests\Contract\PageApiTestCase;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Versioned\Tests\Api\ArchiveTest\ArchivedNote;
use stdClass;

class ArchiveTest extends PageApiTestCase
{
    protected static $extra_dataobjects = [
        ArchivedNote::class,
    ];

    private const LIST = 'admin/api/versioned/archive';

    private const RESTORE = 'admin/api/versioned/archive:restore';

    private function logInWithPermissions(string $email, array $codes): Member
    {
        $existing = Member::get()->filter('Email', $email)->first();
        if ($existing) {
            $this->logInAs($existing);
            return $existing;
        }
        $group = Group::create(['Title' => "Group of $email"]);
        $group->write();
        foreach ($codes as $code) {
            Permission::grant($group->ID, $code);
        }
        $member = Member::create(['Email' => $email]);
        $member->write();
        $group->Members()->add($member);
        $this->logInAs($member);
        return $member;
    }

    private function logInAsArchivist(): void
    {
        $this->logInWithPermissions('archivist@example.com', ['CMS_ACCESS_ArchiveAdmin', 'CMS_ACCESS_CMSMain']);
    }

    private function createMember(string $firstName, string $surname): Member
    {
        $member = Member::create(['FirstName' => $firstName, 'Surname' => $surname]);
        $member->write();
        return $member;
    }

    /**
     * @return int|string the ID of the archived page
     */
    private function archivePage(string $title, string $now = '', int $parentID = 0, bool $publish = true): int|string
    {
        $page = $publish ? $this->createPublishedPage($title, $parentID) : $this->createPage($title, $parentID);
        $id = $page->ID;
        if ($now !== '') {
            DBDatetime::set_mock_now($now);
        }
        $page->doArchive();
        DBDatetime::clear_mock_now();
        return $id;
    }

    private function readList(string $query = '', string $role = 'administrator'): array
    {
        $this->actAs($role);
        $response = $this->send('GET', ArchiveTest::LIST . $query, null, 'archive-list');
        $this->assertStatus(200, $response);
        return $this->decode($response);
    }

    private function readCounted(string $query = ''): array
    {
        $response = $this->send('GET', ArchiveTest::LIST . $query, null, 'archive-list');
        $this->assertStatus(200, $response);
        return [$this->decode($response), $this->queryCountOf($response)];
    }

    private function restore(array|object $body, string $schema = 'archive-restore'): HTTPResponse
    {
        return $this->send('POST', ArchiveTest::RESTORE, $body, $schema);
    }

    public static function provideArchiveNeedsArchiveAdminAndALogin(): array
    {
        return [
            'editor lists' => [
                'role' => 'editor',
                'method' => 'GET',
                'url' => 'admin/api/versioned/archive',
                'body' => null,
                'status' => 403,
                'code' => 'forbidden',
            ],
            'editor restores' => [
                'role' => 'editor',
                'method' => 'POST',
                'url' => 'admin/api/versioned/archive:restore',
                'body' => ['resource' => 'cms/pages', 'id' => 0],
                'status' => 403,
                'code' => 'forbidden',
            ],
            'anonymous lists' => [
                'role' => 'anonymous',
                'method' => 'GET',
                'url' => 'admin/api/versioned/archive',
                'body' => null,
                'status' => 401,
                'code' => 'unauthenticated',
            ],
        ];
    }

    #[DataProvider('provideArchiveNeedsArchiveAdminAndALogin')]
    public function testArchiveNeedsArchiveAdminAndALogin(string $role, string $method, string $url, ?array $body, int $status, string $code): void
    {
        $id = $this->archivePage('Gone');
        if ($body !== null) {
            $body['id'] = $id;
        }
        $this->actAs($role);
        $this->assertSingleError($status, $code, $this->send($method, $url, $body, 'archive-list'));
        $this->assertNull($this->storedDraft($id));
    }

    public function testArchiveListShowsArchivedPagesOnlyWithTheItemShape(): void
    {
        $wendy = $this->createMember('Wendy', 'Writer');
        $archie = $this->createMember('Archie', 'Vist');
        $this->logInAs($wendy);
        $page = $this->createPublishedPage('Gone');
        $id = $page->ID;
        $this->logInAs($archie);
        DBDatetime::set_mock_now('2026-01-10 10:00:00');
        $page->doArchive();
        DBDatetime::clear_mock_now();
        $this->logOut();
        $this->createPage('Draft');
        $this->createPublishedPage('Live');
        $body = $this->readList();
        $this->assertSame(1, $body['total']);
        $this->assertCount(1, $body['items']);
        $item = $body['items'][0];
        $keys = array_keys($item);
        sort($keys);
        $this->assertSame(['archivedAt', 'archivedBy', 'can', 'className', 'id', 'resource', 'restoreToRoot', 'title'], $keys);
        $this->assertSame(\Page::class, $item['className']);
        $this->assertIsInt($item['id']);
        $this->assertEquals($id, $item['id']);
        $this->assertSame('cms/pages', $item['resource']);
        $this->assertSame('Gone', $item['title']);
        $this->assertSame('2026-01-10 10:00:00', $item['archivedAt']);
        $this->assertSame('Archie Vist', $item['archivedBy']);
        $this->assertFalse($item['restoreToRoot']);
        $this->assertSame(['restore' => true], $item['can']);
    }

    public function testArchiveListIsNewestFirstAcrossServedVersionedClassesAndFiltersByResource(): void
    {
        $served = Config::inst()->get(ResourceRegistry::class, 'served_classes');
        $served[] = ['class' => ArchivedNote::class, 'module' => 'archive-test', 'name' => 'notes'];
        Config::modify()->set(ResourceRegistry::class, 'served_classes', $served);
        $this->archivePage('Old', '2026-01-10 10:00:00');
        $note = ArchivedNote::create(['Title' => 'Middle']);
        $note->write();
        $note->publishRecursive();
        DBDatetime::set_mock_now('2026-01-10 10:30:00');
        $note->doArchive();
        DBDatetime::clear_mock_now();
        $this->archivePage('New', '2026-01-10 11:00:00');
        $all = $this->readList();
        $this->assertSame(3, $all['total']);
        $this->assertSame(['New', 'Middle', 'Old'], array_column($all['items'], 'title'));
        $this->assertSame(['cms/pages', 'archive-test/notes', 'cms/pages'], array_column($all['items'], 'resource'));
        $this->assertSame(ArchivedNote::class, $all['items'][1]['className']);
        $pages = $this->readList('?filter[resource]=cms/pages');
        $this->assertSame(2, $pages['total']);
        $this->assertSame(['New', 'Old'], array_column($pages['items'], 'title'));
        $notes = $this->readList('?filter[resource]=archive-test/notes');
        $this->assertSame(1, $notes['total']);
        $this->assertSame(['Middle'], array_column($notes['items'], 'title'));
    }

    public static function provideInvalidArchiveFilterIsRefused(): array
    {
        return [
            'served but not versioned' => ['query' => 'filter[resource]=framework/members'],
            'unknown resource' => ['query' => 'filter[resource]=cms/nope'],
        ];
    }

    #[DataProvider('provideInvalidArchiveFilterIsRefused')]
    public function testInvalidArchiveFilterIsRefused(string $query): void
    {
        $this->actAs('administrator');
        $this->assertSingleError(400, 'invalid_filter', $this->send('GET', ArchiveTest::LIST . '?' . $query, null, 'archive-list'));
    }

    public function testArchiveListPagesAndLeavesOutPagesTheUserCannotView(): void
    {
        $this->archivePage('A', '2026-01-10 10:00:00');
        $this->archivePage('B', '2026-01-10 10:01:00');
        $this->archivePage('C', '2026-01-10 10:02:00');
        $hidden = $this->createPage('Hidden', 0, \Page::class, ['CanViewType' => 'OnlyTheseUsers']);
        $hidden->publishRecursive();
        DBDatetime::set_mock_now('2026-01-10 10:03:00');
        $hidden->doArchive();
        DBDatetime::clear_mock_now();
        $paged = $this->readList('?limit=2&offset=1');
        $this->assertSame(4, $paged['total']);
        $this->assertSame(2, $paged['limit']);
        $this->assertSame(1, $paged['offset']);
        $this->assertSame(['C', 'B'], array_column($paged['items'], 'title'));
        $this->logInAsArchivist();
        $response = $this->send('GET', ArchiveTest::LIST, null, 'archive-list');
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame(3, $body['total']);
        $this->assertSame(['C', 'B', 'A'], array_column($body['items'], 'title'));
        foreach ($body['items'] as $item) {
            $this->assertFalse($item['can']['restore']);
        }
    }

    public static function provideArchiveListRunsTheSameNumberOfQueriesForTwoPagesAndForTen(): array
    {
        return [
            'administrator' => ['role' => 'administrator'],
            'archivist' => ['role' => 'archivist'],
        ];
    }

    #[DataProvider('provideArchiveListRunsTheSameNumberOfQueriesForTwoPagesAndForTen')]
    public function testArchiveListRunsTheSameNumberOfQueriesForTwoPagesAndForTen(string $role): void
    {
        $archive = function (int $from, int $to): void {
            for ($number = $from; $number < $to; $number++) {
                $this->archivePage("Row $number");
            }
        };
        $login = function () use ($role): void {
            // With SITETREE_EDIT_ALL, canRestoreToDraft() answers without the permission checker, which reads a stage
            // table that has no row for an archived page and so repeats its queries for every page
            $role === 'archivist'
                ? $this->logInWithPermissions('restorer@example.com', ['CMS_ACCESS_ArchiveAdmin', 'CMS_ACCESS_CMSMain', 'SITETREE_EDIT_ALL'])
                : $this->actAs($role);
        };
        $archive(0, 2);
        $login();
        $this->readCounted('?limit=50');
        [$small, $smallCount] = $this->readCounted('?limit=50');
        $archive(2, 10);
        $login();
        $this->readCounted('?limit=50');
        [$large, $largeCount] = $this->readCounted('?limit=50');
        $this->assertCount(2, $small['items']);
        $this->assertCount(10, $large['items']);
        $this->assertGreaterThan(0, $smallCount);
        $this->assertSame($smallCount, $largeCount);
    }

    public function testRestoreWritesTheArchivedPageToTheDraftStageOnly(): void
    {
        $id = $this->archivePage('Gone');
        $this->actAs('administrator');
        $response = $this->restore(['resource' => 'cms/pages', 'id' => $id]);
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $keys = array_keys($body);
        sort($keys);
        $this->assertSame(['id', 'links', 'movedToRoot', 'resource'], $keys);
        $this->assertSame('cms/pages', $body['resource']);
        $this->assertIsInt($body['id']);
        $this->assertEquals($id, $body['id']);
        $this->assertFalse($body['movedToRoot']);
        $this->assertSame(['self'], array_keys($body['links']));
        $this->assertStringEndsWith('admin/api/cms/pages/' . $id, $body['links']['self']);
        $this->assertSame($body['links']['self'], $response->getHeader('Location'));
        $this->assertSame('Gone', $this->storedDraft($id)->Title);
        $this->assertNull($this->storedLive($id));
        $read = $this->send('GET', $this->pageUrl($id));
        $this->assertStatus(200, $read);
        $this->assertSame('draft', $this->decode($read)['meta']['status']);
    }

    public function testPageWhoseParentIsArchivedRestoresToTheRoot(): void
    {
        $top = $this->createPublishedPage('Top');
        $child = $this->createPublishedPage('Child', $top->ID);
        $childID = $child->ID;
        $top->doArchive();
        $this->archivePage('Solo');
        $body = $this->readList();
        $byTitle = array_column($body['items'], 'restoreToRoot', 'title');
        $this->assertEquals(['Child' => true, 'Top' => false, 'Solo' => false], $byTitle + ['Child' => null, 'Top' => null, 'Solo' => null]);
        $response = $this->restore(['resource' => 'cms/pages', 'id' => $childID]);
        $this->assertStatus(200, $response);
        $this->assertTrue($this->decode($response)['movedToRoot']);
        $this->assertSame('0', (string) $this->storedDraft($childID)->ParentID);
    }

    public static function provideRestoreRefusals(): array
    {
        return [
            'not archived' => [
                'body' => ['resource' => 'cms/pages', 'id' => '{here}'],
                'status' => 409,
                'code' => 'not_archived',
                'field' => null,
            ],
            'unknown resource' => [
                'body' => ['resource' => 'cms/nope', 'id' => '{gone}'],
                'status' => 422,
                'code' => 'validation_failed',
                'field' => 'resource',
            ],
            'resource not versioned' => [
                'body' => ['resource' => 'framework/members', 'id' => '{gone}'],
                'status' => 422,
                'code' => 'validation_failed',
                'field' => 'resource',
            ],
            'missing resource' => [
                'body' => ['id' => '{gone}'],
                'status' => 422,
                'code' => 'validation_failed',
                'field' => 'resource',
            ],
            'id not a number' => [
                'body' => ['resource' => 'cms/pages', 'id' => 'abc'],
                'status' => 422,
                'code' => 'validation_failed',
                'field' => 'id',
            ],
            'id of no record' => [
                'body' => ['resource' => 'cms/pages', 'id' => 999999],
                'status' => 422,
                'code' => 'validation_failed',
                'field' => 'id',
            ],
        ];
    }

    #[DataProvider('provideRestoreRefusals')]
    public function testRestoreRefusals(array $body, int $status, string $code, ?string $field): void
    {
        $goneID = $this->archivePage('Gone');
        $here = $this->createPage('Here');
        $body = array_map(fn ($value) => match ($value) {
            '{gone}' => $goneID,
            '{here}' => $here->ID,
            default => $value,
        }, $body);
        $this->actAs('administrator');
        $this->assertSingleError($status, $code, $this->restore($body), $field);
        $this->assertNull($this->storedDraft($goneID));
        $this->assertSame('Here', $this->storedDraft($here->ID)->Title);
    }

    public function testMemberWithoutEditAllCannotRestoreAPage(): void
    {
        $id = $this->archivePage('Gone');
        $this->logInAsArchivist();
        $list = $this->send('GET', ArchiveTest::LIST, null, 'archive-list');
        $this->assertStatus(200, $list);
        $body = $this->decode($list);
        $this->assertSame('Gone', $body['items'][0]['title']);
        $this->assertFalse($body['items'][0]['can']['restore']);
        $this->assertSingleError(403, 'forbidden', $this->restore(['resource' => 'cms/pages', 'id' => $id]));
        $this->assertNull($this->storedDraft($id));
    }

    public static function provideOtherPathsBelowTheArchiveAreNotFound(): array
    {
        return [
            'item' => ['method' => 'GET', 'url' => 'admin/api/versioned/archive/{id}', 'body' => null],
            'other action' => ['method' => 'POST', 'url' => 'admin/api/versioned/archive:purge', 'body' => new stdClass()],
            'other method' => ['method' => 'PATCH', 'url' => 'admin/api/versioned/archive', 'body' => new stdClass()],
        ];
    }

    #[DataProvider('provideOtherPathsBelowTheArchiveAreNotFound')]
    public function testOtherPathsBelowTheArchiveAreNotFound(string $method, string $url, ?object $body): void
    {
        $id = $this->archivePage('Gone');
        $this->actAs('administrator');
        $this->assertSingleError(404, 'not_found', $this->send($method, str_replace('{id}', (string) $id, $url), $body, 'archive-list'));
    }

    public function testRestoreWithoutTheCsrfTokenIsRefused(): void
    {
        $id = $this->archivePage('Gone');
        $this->actAs('administrator');
        $response = $this->apiRequest('POST', ArchiveTest::RESTORE, 'archive-restore', ['resource' => 'cms/pages', 'id' => $id]);
        $this->assertSingleError(403, 'invalid_csrf_token', $response);
        $this->assertNull($this->storedDraft($id));
    }
}
