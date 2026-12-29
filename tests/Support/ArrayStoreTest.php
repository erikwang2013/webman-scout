<?php

namespace Erikwang2013\WebmanScout\Tests\Support;

use Erikwang2013\WebmanScout\Support\ArrayStore;
use PHPUnit\Framework\TestCase;

class ArrayStoreTest extends TestCase
{
    protected function setUp(): void
    {
        ArrayStore::instance()->flush();
    }

    protected function tearDown(): void
    {
        ArrayStore::instance()->flush();
    }

    public function testStoreEvictsOldestEntryWhenCapIsReached(): void
    {
        $store = ArrayStore::instance();

        for ($i = 1; $i <= 1001; $i++) {
            $store->put('k'.$i, $i, 3600);
        }

        $this->assertNull($store->get('k1'));
        $this->assertSame(2, $store->get('k2'));
        $this->assertSame(1001, $store->get('k1001'));
    }

    public function testUpdatingExistingKeyDoesNotEvict(): void
    {
        $store = ArrayStore::instance();

        for ($i = 1; $i <= 1000; $i++) {
            $store->put('k'.$i, $i, 3600);
        }
        $store->put('k1', 'updated', 3600);

        $this->assertSame('updated', $store->get('k1'));
        $this->assertSame(2, $store->get('k2'));
    }
}
