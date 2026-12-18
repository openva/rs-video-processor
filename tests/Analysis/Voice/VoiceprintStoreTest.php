<?php

namespace RichmondSunlight\VideoProcessor\Tests\Analysis\Voice;

use PHPUnit\Framework\TestCase;
use RichmondSunlight\VideoProcessor\Analysis\Voice\VoiceprintStore;
use RichmondSunlight\VideoProcessor\Tests\Support\TestDatabaseFactory;

class VoiceprintStoreTest extends TestCase
{
    private function store(): VoiceprintStore
    {
        $pdo = TestDatabaseFactory::create();
        TestDatabaseFactory::addPipelineTables($pdo);

        return new VoiceprintStore($pdo);
    }

    public function testOfficialsNegativeIdsRoundTrip(): void
    {
        $store = $this->store();
        $v = [0.6, 0.8, 0.0];
        $w = [0.0, 0.28, 0.96];
        $store->replaceAll([-101 => $v, 7 => $w], [-101 => 40, 7 => 25], [-101 => 3, 7 => 2], '2026-12-17 10:00:00');
        $loaded = $store->load();
        $this->assertSame([-101, 7], array_keys($loaded));
        foreach ([[-101, $v], [7, $w]] as [$id, $expected]) {
            foreach ($expected as $k => $x) {
                $this->assertEqualsWithDelta($x, $loaded[$id][$k], 1e-6);
            }
        }
        $this->assertSame('2026-12-17 10:00:00', $store->lastBuilt());
    }

    public function testReplaceAllDropsPeopleNoLongerBuilt(): void
    {
        $store = $this->store();
        $store->replaceAll([7 => [1.0], 8 => [1.0]], [7 => 20, 8 => 20], [7 => 1, 8 => 1], '2026-12-16 10:00:00');
        $store->replaceAll([8 => [1.0]], [8 => 20], [8 => 1], '2026-12-17 10:00:00');
        $this->assertSame([8], array_keys($store->load()));
    }

    public function testNothingBuiltYet(): void
    {
        $this->assertSame([], $this->store()->load());
        $this->assertNull($this->store()->lastBuilt());
    }
}
