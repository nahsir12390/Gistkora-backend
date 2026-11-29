<?php

namespace Tests\Unit;

use App\Modules\Dating\DiscoveryCursor;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DiscoveryCursorTest extends TestCase
{
    public function test_cursor_round_trips_and_is_bound_to_the_requester(): void
    {
        $codec = app(DiscoveryCursor::class);
        $cursor = $codec->encode(40, 12, 90);

        $this->assertSame(12, $codec->decode(40, $cursor)['score']);
        $this->assertSame(90, $codec->decode(40, $cursor)['id']);
        $this->expectException(ValidationException::class);
        $codec->decode(41, $cursor);
    }

    public function test_old_cursor_is_rejected_after_ranking_configuration_changes(): void
    {
        $codec = app(DiscoveryCursor::class);
        $cursor = $codec->encode(40, 12, 90);
        config(['dating.weights.same_intention' => config('dating.weights.same_intention') + 1]);

        $this->expectException(ValidationException::class);
        $codec->decode(40, $cursor);
    }
}
