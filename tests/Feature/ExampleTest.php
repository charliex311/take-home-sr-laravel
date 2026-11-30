<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_leads_to_the_generate_page()
    {
        $response = $this->get(route('home'));

        $response->assertRedirect('/generate');
    }
}
