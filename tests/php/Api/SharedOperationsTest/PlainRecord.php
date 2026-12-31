<?php

namespace SilverStripe\Versioned\Tests\Api\SharedOperationsTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;

class PlainRecord extends DataObject implements TestOnly
{
    private static string $table_name = 'SharedOperationsTest_PlainRecord';

    private static array $db = [
        'Title' => 'Varchar',
    ];

    public function getCMSFields()
    {
        return FieldList::create(TextField::create('Title'));
    }
}
