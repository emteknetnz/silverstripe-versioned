<?php

namespace SilverStripe\Versioned\Tests\Api\SharedOperationsTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\HasManyList;
use SilverStripe\Security\Permission;
use SilverStripe\Versioned\Versioned;

/**
 * @method SharedRecord Parent()
 * @method HasManyList<SharedRecord> Children()
 */

class SharedRecord extends DataObject implements TestOnly
{
    private static string $table_name = 'SharedOperationsTest_SharedRecord';

    private static array $db = [
        'Title' => 'Varchar',
    ];

    private static array $summary_fields = ['Title'];

    private static array $has_one = [
        'Parent' => SharedRecord::class,
    ];

    private static array $has_many = [
        'Children' => SharedRecord::class . '.Parent',
    ];

    private static array $cascade_deletes = ['Children'];

    private static array $extensions = [
        Versioned::class,
    ];

    public function getCMSFields()
    {
        return FieldList::create(TextField::create('Title'));
    }

    public function canView($member = null)
    {
        return Permission::check('CMS_ACCESS_CMSMain', 'any', $member);
    }

    public function canEdit($member = null)
    {
        return Permission::check('EDIT_SITECONFIG', 'any', $member);
    }

    public function canCreate($member = null, $context = [])
    {
        return Permission::check('EDIT_SITECONFIG', 'any', $member);
    }

    public function canDelete($member = null)
    {
        return Permission::check('EDIT_SITECONFIG', 'any', $member);
    }
}
