<?php

namespace SilverStripe\Versioned\Tests\RecursivePublishOnApiWriteExtensionTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

class ApiPublishChild extends DataObject implements TestOnly
{
    private static string $table_name = 'ApiPublishChild';

    private static array $db = [
        'Title' => 'Varchar',
    ];

    private static array $extensions = [
        Versioned::class,
    ];
}
