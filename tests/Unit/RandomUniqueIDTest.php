<?php

declare(strict_types=1);

namespace Tests\Yard\DigiD;

use GoGentoOSS\SAMLBase\Configuration\UniqueID;
use Yard\DigiD\Binding\RandomUniqueID;

class RandomUniqueIDTest extends TestCase
{
    /** @test */
    public function it_can_be_used_as_the_unique_id_service_of_a_binding(): void
    {
        $this->assertInstanceOf(UniqueID::class, new RandomUniqueID());
    }

    /** @test */
    public function it_generates_a_random_id_with_the_prefix(): void
    {
        $generator = new RandomUniqueID();
        $id = $generator->generate();

        $this->assertMatchesRegularExpression('/^SAMLBase[0-9a-f]{64}$/', $id);
        $this->assertSame($id, (string) $generator);
        $this->assertNotSame($id, $generator->generate());
    }

    /** @test */
    public function it_starts_with_an_underscore_without_a_prefix(): void
    {
        $this->assertMatchesRegularExpression('/^_[0-9a-f]{64}$/', (new RandomUniqueID())->generate(''));
    }
}
