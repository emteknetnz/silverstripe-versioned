<?php

namespace SilverStripe\Versioned\Tests\RecursivePublishOnApiWriteExtensionTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;

/**
 * @method ApiPublishChild Child()
 */
class ApiPublishOwner extends DataObject implements TestOnly
{
    private static string $table_name = 'ApiPublishOwner';

    private static array $db = [
        'Title' => 'Varchar',
    ];

    private static array $has_one = [
        'Child' => ApiPublishChild::class,
    ];

    private static array $owns = [
        'Child',
    ];

    public function getCMSFields()
    {
        return FieldList::create(TextField::create('Title'));
    }

    public function canView($member = null)
    {
        return true;
    }

    public function canEdit($member = null)
    {
        return true;
    }

    public function canCreate($member = null, $context = [])
    {
        return true;
    }

    public function canDelete($member = null)
    {
        return true;
    }
}
