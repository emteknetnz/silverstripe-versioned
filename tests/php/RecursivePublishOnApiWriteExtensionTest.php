<?php

namespace SilverStripe\Versioned\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Admin\Api\ResourceRegistry;
use SilverStripe\Admin\Tests\Contract\ApiTestCase;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Security\Member;
use SilverStripe\Security\SecurityToken;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\ChangeSet;
use SilverStripe\Versioned\ChangeSetItem;
use SilverStripe\Versioned\Tests\RecursivePublishOnApiWriteExtensionTest\ApiPublishChild;
use SilverStripe\Versioned\Tests\RecursivePublishOnApiWriteExtensionTest\ApiPublishOwner;
use SilverStripe\Versioned\Tests\RecursivePublishOnApiWriteExtensionTest\ApiPublishStaged;
use SilverStripe\Versioned\Tests\RecursivePublishOnApiWriteExtensionTest\ApiPublishVersionsOnly;
use SilverStripe\Versioned\Versioned;

class RecursivePublishOnApiWriteExtensionTest extends ApiTestCase
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        ApiPublishOwner::class,
        ApiPublishChild::class,
        ApiPublishStaged::class,
        ApiPublishVersionsOnly::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $served = Config::inst()->get(ResourceRegistry::class, 'served_classes');
        $served[] = ['class' => ApiPublishOwner::class, 'module' => 'publish-test', 'name' => 'owners'];
        $served[] = ['class' => ApiPublishStaged::class, 'module' => 'publish-test', 'name' => 'staged'];
        $served[] = ['class' => ApiPublishVersionsOnly::class, 'module' => 'publish-test', 'name' => 'versions-only'];
        Config::modify()->set(ResourceRegistry::class, 'served_classes', $served);
    }

    private function send(
        string $method,
        string $url,
        array|object|null $body = null,
        string $schema = 'record',
        bool $writesLive = false
    ): HTTPResponse {
        $this->session()->set(SecurityToken::get_default_name(), 'jig-token');
        return $this->apiRequest($method, $url, $schema, $body, ['X-SecurityID' => 'jig-token'], null, $writesLive);
    }

    private function decode(HTTPResponse $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    private function createOwner(string $title): ApiPublishOwner
    {
        $owner = ApiPublishOwner::create(['Title' => $title]);
        $owner->write();
        return $owner;
    }

    public function testSiteConfigPatchAddsTheChangeSetRowsCms6Adds(): void
    {
        $config = SiteConfig::current_site_config();
        $config->Title = 'Jig site';
        $config->write();
        $this->actAs('editor');
        $editor = Member::get()->find('Email', 'jig-editor@example.com');
        $setsBefore = ChangeSet::get()->count();
        $itemsBefore = ChangeSetItem::get()->count();
        $response = $this->send('PATCH', 'admin/api/siteconfig/site-config', ['Title' => 'Edited site title']);
        $this->assertStatus(200, $response);
        $this->assertSame($setsBefore + 1, ChangeSet::get()->count());
        $this->assertSame($itemsBefore + 1, ChangeSetItem::get()->count());
        $set = ChangeSet::get()->sort('ID', 'DESC')->first();
        $this->assertSame('published', $set->State);
        $this->assertTrue((bool) $set->IsInferred);
        $this->assertSame((int) $editor->ID, (int) $set->PublisherID);
        $this->assertStringContainsString("'Edited site title'", $set->Name);
        $item = ChangeSetItem::get()->sort('ID', 'DESC')->first();
        $this->assertSame((int) $set->ID, (int) $item->ChangeSetID);
        $this->assertSame(SiteConfig::class, $item->ObjectClass);
        $this->assertSame((int) $config->ID, (int) $item->ObjectID);
        $this->assertSame(ChangeSetItem::EXPLICITLY, $item->Added);
    }

    public function testCreateOfAnUnversionedRecordAlsoPublishesIt(): void
    {
        $this->actAs('administrator');
        $setsBefore = ChangeSet::get()->count();
        $itemsBefore = ChangeSetItem::get()->count();
        $response = $this->send('POST', 'admin/api/publish-test/owners', ['Title' => 'New owner']);
        $this->assertStatus(201, $response);
        $this->assertSame($setsBefore + 1, ChangeSet::get()->count());
        $this->assertSame($itemsBefore + 1, ChangeSetItem::get()->count());
        $item = ChangeSetItem::get()->sort('ID', 'DESC')->first();
        $this->assertSame(ApiPublishOwner::class, $item->ObjectClass);
        $this->assertSame((int) $this->decode($response)['ID'], (int) $item->ObjectID);
        $this->assertSame(ChangeSetItem::EXPLICITLY, $item->Added);
        $this->assertSame('published', $item->ChangeSet()->State);
    }

    public function testRecursivePublishPutsAnOwnedVersionedDraftOnTheLiveStage(): void
    {
        $child = ApiPublishChild::create(['Title' => 'Draft child']);
        $child->write();
        $owner = ApiPublishOwner::create(['Title' => 'Owner', 'ChildID' => $child->ID]);
        $owner->write();
        $this->actAs('administrator');
        $response = $this->send(
            'PATCH',
            "admin/api/publish-test/owners/{$owner->ID}",
            ['Title' => 'Owner edited'],
            'record',
            true
        );
        $this->assertStatus(200, $response);
        $liveChild = Versioned::get_by_stage(ApiPublishChild::class, Versioned::LIVE)->byID($child->ID);
        $this->assertSame('Draft child', $liveChild?->Title);
    }

    public static function provideWriteOfAVersionedRecordAddsNoChangeSetRowsAndPublishesNothing(): array
    {
        return [
            'with stages' => [
                'class' => ApiPublishStaged::class,
                'resource' => 'publish-test/staged',
            ],
            'versions only' => [
                'class' => ApiPublishVersionsOnly::class,
                'resource' => 'publish-test/versions-only',
            ],
        ];
    }

    #[DataProvider('provideWriteOfAVersionedRecordAddsNoChangeSetRowsAndPublishesNothing')]
    public function testWriteOfAVersionedRecordAddsNoChangeSetRowsAndPublishesNothing(
        string $class,
        string $resource
    ): void {
        $record = $class::create(['Title' => 'Before']);
        $record->write();
        $this->actAs('administrator');
        $setsBefore = ChangeSet::get()->count();
        $itemsBefore = ChangeSetItem::get()->count();
        $response = $this->send('PATCH', "admin/api/$resource/{$record->ID}", ['Title' => 'After']);
        $this->assertStatus(200, $response);
        $this->assertSame($setsBefore, ChangeSet::get()->count());
        $this->assertSame($itemsBefore, ChangeSetItem::get()->count());
        if ($class === ApiPublishStaged::class) {
            $this->assertNull(Versioned::get_by_stage($class, Versioned::LIVE)->byID($record->ID));
        }
    }

    public function testRefusedWriteAndDeleteOfAnUnversionedRecordAddNoChangeSetRows(): void
    {
        $owner = $this->createOwner('Doomed');
        $this->actAs('administrator');
        $setsBefore = ChangeSet::get()->count();
        $itemsBefore = ChangeSetItem::get()->count();
        $url = "admin/api/publish-test/owners/{$owner->ID}";
        $response = $this->send('PATCH', $url, ['NoSuchField' => 1]);
        $this->assertStatus(422, $response);
        $errors = $this->decode($response)['errors'];
        $this->assertCount(1, $errors);
        $this->assertSame('field_not_writable', $errors[0]['code']);
        $this->assertSame('NoSuchField', $errors[0]['field']);
        $this->assertSame('Doomed', ApiPublishOwner::get()->byID($owner->ID)->Title);
        $this->assertStatus(204, $this->send('DELETE', $url, null, 'error'));
        $this->assertSame($setsBefore, ChangeSet::get()->count());
        $this->assertSame($itemsBefore, ChangeSetItem::get()->count());
    }
}
