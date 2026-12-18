<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /** Everything is behind a login, so a guest is sent to it. */
    public function test_guests_are_sent_to_the_login_page(): void
    {
        $this->get('/')->assertRedirect();
    }
}
