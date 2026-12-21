<?php

namespace SilverStripe\Versioned\Tests\RecursivePublishOnApiWriteExtensionTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

class ApiPublishVersionsOnly extends DataObject implements TestOnly
{
    private static string $table_name = 'ApiPublishVersionsOnly';

    private static array $db = [
        'Title' => 'Varchar',
    ];

    private static array $extensions = [
        Versioned::class . '.versioned',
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
