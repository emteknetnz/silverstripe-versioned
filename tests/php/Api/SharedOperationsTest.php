<?php

namespace SilverStripe\Versioned\Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Admin\Api\Operations\OperationRegistry;
use SilverStripe\Admin\Api\ResourceRegistry;
use SilverStripe\Admin\Tests\Contract\ApiTestCase;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\SecurityToken;
use SilverStripe\Versioned\Api\ArchiveRecordHandler;
use SilverStripe\Versioned\Api\PublishHandler;
use SilverStripe\Versioned\Api\UnpublishHandler;
use SilverStripe\Versioned\Tests\Api\SharedOperationsTest\PlainRecord;
use SilverStripe\Versioned\Tests\Api\SharedOperationsTest\RefusingRecord;
use SilverStripe\Versioned\Tests\Api\SharedOperationsTest\SharedRecord;
use SilverStripe\Versioned\Tests\Api\SharedOperationsTest\SingleStageRecord;
use SilverStripe\Versioned\Versioned;
use stdClass;

class SharedOperationsTest extends ApiTestCase
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        SharedRecord::class,
        RefusingRecord::class,
        SingleStageRecord::class,
        PlainRecord::class,
    ];

    private const BASE = 'admin/api/shared-test/';

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(ResourceRegistry::class, 'served_classes', [
            ['class' => SharedRecord::class, 'module' => 'shared-test', 'name' => 'records'],
            ['class' => SingleStageRecord::class, 'module' => 'shared-test', 'name' => 'single'],
            ['class' => PlainRecord::class, 'module' => 'shared-test', 'name' => 'plain'],
        ]);
        Config::modify()->set(OperationRegistry::class, 'operations', []);
    }

    private function serveOperations(): void
    {
        $classes = [SharedRecord::class];
        Config::modify()->set(OperationRegistry::class, 'operations', [
            ['name' => 'publish', 'classes' => $classes, 'can' => 'canPublish', 'handler' => PublishHandler::class, 'writes_live' => true],
            ['name' => 'unpublish', 'classes' => $classes, 'can' => 'canUnpublish', 'handler' => UnpublishHandler::class, 'writes_live' => true],
            ['name' => 'archive', 'classes' => $classes, 'can' => 'canDelete', 'handler' => ArchiveRecordHandler::class, 'writes_live' => true],
        ]);
    }

    private function send(string $url, array|object $body, string $schema = 'record'): HTTPResponse
    {
        $this->session()->set(SecurityToken::get_default_name(), 'jig-token');
        return $this->apiRequest('POST', SharedOperationsTest::BASE . $url, $schema, $body, ['X-SecurityID' => 'jig-token'], null, true);
    }

    private function read(string $url, string $schema = 'record'): array
    {
        $response = $this->apiGet(SharedOperationsTest::BASE . $url, $schema);
        $this->assertStatus(200, $response);
        return $this->decode($response);
    }

    private function decode(HTTPResponse $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    private function assertSingleError(int $status, string $code, string $value, HTTPResponse $response): void
    {
        $this->assertStatus($status, $response);
        $errors = $this->decode($response)['errors'];
        $this->assertCount(1, $errors);
        $this->assertSame($code, $errors[0]['code']);
        $this->assertSame($value, $errors[0]['value']);
    }

    private function createRecord(string $title, string $className = SharedRecord::class, array $data = []): int
    {
        $record = $className::create(['Title' => $title] + $data);
        $record->write();
        return $record->ID;
    }

    private function createPublishedRecord(string $title, string $className = SharedRecord::class, array $data = []): int
    {
        $id = $this->createRecord($title, $className, $data);
        $this->storedDraft($id)->publishSingle();
        return $id;
    }

    private function storedDraft(int $id): ?SharedRecord
    {
        return Versioned::get_by_stage(SharedRecord::class, Versioned::DRAFT)->byID($id);
    }

    private function storedLive(int $id): ?SharedRecord
    {
        return Versioned::get_by_stage(SharedRecord::class, Versioned::LIVE)->byID($id);
    }

    private function storedFacts(int $id): array
    {
        $live = $this->storedLive($id);
        return [
            'lastEdited' => $this->storedDraft($id)->LastEdited,
            'lastPublished' => $live?->LastEdited,
            'liveVersion' => $live ? (int) $live->Version : null,
        ];
    }

    public function testPublishWritesTheRecordToTheLiveStageAndAnswersIt(): void
    {
        $this->serveOperations();
        $id = $this->createRecord('Draft');
        $this->actAs('administrator');
        $response = $this->send("records/$id:publish", new stdClass());
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame($id, $body['ID']);
        $this->assertSame('published', $body['meta']['status']);
        $this->assertSame('Draft', $this->storedLive($id)?->Title);
        $facts = $this->storedFacts($id);
        $this->assertNotNull($facts['lastPublished']);
        $this->assertNotNull($facts['liveVersion']);
        $this->assertSame($facts, $body['meta']['versioned']);
    }

    public function testPublishThatTheModelRefusesIsOperationFailed(): void
    {
        $this->serveOperations();
        $id = $this->createRecord('Draft', RefusingRecord::class);
        $this->actAs('administrator');
        $response = $this->send("records/$id:publish", new stdClass());
        $this->assertSingleError(422, 'operation_failed', 'The record could not be published.', $response);
        $this->assertNull($this->storedLive($id));
    }

    public function testUnpublishKeepsTheDraftAndASecondUnpublishIsNotPublished(): void
    {
        $this->serveOperations();
        $id = $this->createPublishedRecord('Live');
        $this->actAs('administrator');
        $response = $this->send("records/$id:unpublish", new stdClass());
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame('draft', $body['meta']['status']);
        $this->assertSame(['lastEdited' => $this->storedDraft($id)->LastEdited, 'lastPublished' => null, 'liveVersion' => null], $body['meta']['versioned']);
        $this->assertNull($this->storedLive($id));
        $this->assertSame('Live', $this->storedDraft($id)->Title);
        $second = $this->send("records/$id:unpublish", new stdClass());
        $this->assertSingleError(422, 'not_published', 'The record is not published.', $second);
        $this->assertNotNull($this->storedDraft($id));
    }

    public function testArchiveRemovesTheRecordFromBothStagesAndAnswersItsID(): void
    {
        $this->serveOperations();
        $first = $this->createPublishedRecord('First');
        $second = $this->createPublishedRecord('Second');
        $this->actAs('administrator');
        $response = $this->send("records/$first:archive", new stdClass(), 'removed-record');
        $this->assertStatus(200, $response);
        $this->assertSame(['id' => $first], $this->decode($response));
        $this->assertNull($this->storedDraft($first));
        $this->assertNull($this->storedLive($first));
        $this->assertNotNull($this->storedDraft($second));
        $this->assertNotNull($this->storedLive($second));
    }

    public static function provideUserWhoseCanMethodSaysNoIsForbidden(): array
    {
        return [
            'publish' => ['operation' => 'publish'],
            'unpublish' => ['operation' => 'unpublish'],
            'archive' => ['operation' => 'archive'],
        ];
    }

    #[DataProvider('provideUserWhoseCanMethodSaysNoIsForbidden')]
    public function testUserWhoseCanMethodSaysNoIsForbidden(string $operation): void
    {
        $this->serveOperations();
        $id = $this->createPublishedRecord('Live');
        $draft = $this->storedDraft($id);
        $draft->Title = 'Changed';
        $draft->write();
        $this->actAs('viewer');
        $this->assertFalse($this->read("records/$id")['meta']['can'][$operation]);
        $response = $this->send("records/$id:$operation", new stdClass());
        $this->assertStatus(403, $response);
        $errors = $this->decode($response)['errors'];
        $this->assertCount(1, $errors);
        $this->assertSame('forbidden', $errors[0]['code']);
        $this->assertSame('Changed', $this->storedDraft($id)?->Title);
        $this->assertSame('Live', $this->storedLive($id)?->Title);
    }

    public function testBatchDoesNotReportTheChildOfARolledBackParentAsDone(): void
    {
        $this->serveOperations();
        $parent = $this->createPublishedRecord('Parent', RefusingRecord::class);
        $child = $this->createPublishedRecord('Child', SharedRecord::class, ['ParentID' => $parent]);
        $this->actAs('administrator');
        $response = $this->send('records:unpublish', ['ids' => [$parent, $child]], 'batch-operation-result');
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertCount(1, $body['errors']);
        $this->assertSame($parent, $body['errors'][0]['id']);
        $this->assertSame('validation_failed', $body['errors'][0]['code']);
        $this->assertSame('The parent refuses.', $body['errors'][0]['value']);
        $this->assertNotNull($this->storedLive($parent));
        $this->assertSame([$child], array_column($body['items'], 'ID'));
        $this->assertSame('draft', $body['items'][0]['meta']['status']);
        $this->assertSame([], $body['removed']);
        $this->assertNull($this->storedLive($child));
        $this->assertNotNull($this->storedDraft($child));
    }

    public static function provideChildThatItsParentTookOffTheLiveStageIsASuccess(): array
    {
        return [
            'parent first' => ['isParentFirst' => true],
            'child first' => ['isParentFirst' => false],
        ];
    }

    #[DataProvider('provideChildThatItsParentTookOffTheLiveStageIsASuccess')]
    public function testChildThatItsParentTookOffTheLiveStageIsASuccess(bool $isParentFirst): void
    {
        $this->serveOperations();
        $parent = $this->createPublishedRecord('Parent');
        $child = $this->createPublishedRecord('Child', SharedRecord::class, ['ParentID' => $parent]);
        $ids = $isParentFirst ? [$parent, $child] : [$child, $parent];
        $this->actAs('administrator');
        $response = $this->send('records:unpublish', ['ids' => $ids], 'batch-operation-result');
        $this->assertStatus(200, $response);
        $body = $this->decode($response);
        $this->assertSame([], $body['errors']);
        $this->assertSame([], $body['removed']);
        $this->assertSame($ids, array_column($body['items'], 'ID'));
        foreach ($body['items'] as $item) {
            $this->assertSame('draft', $item['meta']['status']);
            $this->assertArrayNotHasKey('versioned', $item['meta']);
        }
        $this->assertNull($this->storedLive($parent));
        $this->assertNull($this->storedLive($child));
    }

    public static function provideRecordNamesWhenItWasSavedAndPublished(): array
    {
        return [
            'draft' => [
                'status' => 'draft',
                'lastEdited' => '2026-05-01 10:00:00',
                'lastPublished' => null,
            ],
            'published' => [
                'status' => 'published',
                'lastEdited' => '2026-05-01 10:00:00',
                'lastPublished' => '2026-05-01 10:00:00',
            ],
            'modified' => [
                'status' => 'modified',
                'lastEdited' => '2026-05-02 11:30:00',
                'lastPublished' => '2026-05-01 10:00:00',
            ],
        ];
    }

    #[DataProvider('provideRecordNamesWhenItWasSavedAndPublished')]
    public function testRecordNamesWhenItWasSavedAndPublished(string $status, string $lastEdited, ?string $lastPublished): void
    {
        DBDatetime::set_mock_now('2026-05-01 10:00:00');
        $id = $this->createRecord('Title');
        if ($status !== 'draft') {
            $this->storedDraft($id)->publishSingle();
        }
        if ($status === 'modified') {
            DBDatetime::set_mock_now('2026-05-02 11:30:00');
            $draft = $this->storedDraft($id);
            $draft->Title = 'Changed';
            $draft->write();
        }
        $this->actAs('administrator');
        $meta = $this->read("records/$id")['meta'];
        $this->assertSame($status, $meta['status']);
        $live = $this->storedLive($id);
        $liveVersion = $live ? (int) $live->Version : null;
        $this->assertSame(['lastEdited' => $lastEdited, 'lastPublished' => $lastPublished, 'liveVersion' => $liveVersion], $meta['versioned'] ?? null);
        if ($status === 'modified') {
            $this->assertLessThan((int) $this->storedDraft($id)->Version, $liveVersion);
        }
    }

    public function testListRowHasNoVersionedKey(): void
    {
        $this->createRecord('Draft');
        $this->createPublishedRecord('Published');
        $this->actAs('administrator');
        $items = $this->read('records', 'paged-list')['items'];
        $this->assertCount(2, $items);
        foreach ($items as $item) {
            $this->assertArrayHasKey('status', $item['meta']);
            $this->assertArrayNotHasKey('versioned', $item['meta']);
        }
    }

    public static function provideRecordOfAClassWithNoStagesHasNoVersionedKey(): array
    {
        return [
            'versions only' => [
                'className' => SingleStageRecord::class,
                'resource' => 'single',
            ],
            'not versioned' => [
                'className' => PlainRecord::class,
                'resource' => 'plain',
            ],
        ];
    }

    #[DataProvider('provideRecordOfAClassWithNoStagesHasNoVersionedKey')]
    public function testRecordOfAClassWithNoStagesHasNoVersionedKey(string $className, string $resource): void
    {
        $id = $this->createRecord('Title', $className);
        $this->actAs('administrator');
        $meta = $this->read("$resource/$id")['meta'];
        $this->assertArrayNotHasKey('versioned', $meta);
        $this->assertArrayNotHasKey('status', $meta);
    }

    public function testSchemaOfANewRecordHasNoVersionedKey(): void
    {
        $this->actAs('administrator');
        $answer = $this->read('records/new/schema?context[class]=' . rawurlencode(SharedRecord::class), 'form-schema');
        $this->assertArrayHasKey('meta', $answer);
        $this->assertArrayNotHasKey('versioned', $answer['meta']);
    }
}
