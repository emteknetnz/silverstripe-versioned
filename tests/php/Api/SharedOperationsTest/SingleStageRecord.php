<?php

namespace SilverStripe\Versioned\Tests\Api\SharedOperationsTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

class SingleStageRecord extends DataObject implements TestOnly
{
    private static string $table_name = 'SharedOperationsTest_SingleStageRecord';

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
}
