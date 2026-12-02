<?php

namespace Tests\Feature\Seguridad;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NoIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_las_respuestas_piden_no_indexar(): void
    {
        $response = $this->get('/login');

        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        $response->assertSee('<meta name="robots" content="noindex, nofollow, noarchive">', false);
    }
}
