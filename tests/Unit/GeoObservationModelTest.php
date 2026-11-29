<?php

namespace Tests\Unit;

use App\Models\GeoObservation;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Tests\TestCase;

class GeoObservationModelTest extends TestCase
{
    public function test_geo_query_relation_does_not_shadow_eloquent_query_builder(): void
    {
        self::assertInstanceOf(BelongsTo::class, (new GeoObservation)->geoQuery());
        self::assertNotNull(GeoObservation::query());
    }
}
