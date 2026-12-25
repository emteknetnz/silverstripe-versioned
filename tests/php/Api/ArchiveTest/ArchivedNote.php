<?php

namespace SilverStripe\Versioned\Tests\Api\ArchiveTest;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;

class ArchivedNote extends DataObject implements TestOnly
{
    private static string $table_name = 'ArchiveTest_ArchivedNote';

    private static array $db = [
        'Title' => 'Varchar',
    ];

    private static array $extensions = [
        Versioned::class,
    ];
}
