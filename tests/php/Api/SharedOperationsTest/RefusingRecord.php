<?php

namespace SilverStripe\Versioned\Tests\Api\SharedOperationsTest;

use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\TestOnly;

class RefusingRecord extends SharedRecord implements TestOnly
{
    private static string $table_name = 'SharedOperationsTest_RefusingRecord';

    public function publishRecursive(): bool
    {
        return false;
    }

    protected function onAfterUnpublish(): void
    {
        // Puts "no live row" of each child in the version cache of Versioned, which a rollback does not clear
        foreach ($this->Children() as $child) {
            $child->isPublished();
        }
        throw new ValidationException('The parent refuses.');
    }
}
