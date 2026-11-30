<?php

namespace Tests\Feature;

use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PagesTest extends TestCase
{
    public function test_public_pages_render_expected_inertia_components(): void
    {
        $pages = [
            '/' => 'Home',
            '/play' => 'Play',
            '/game/solo' => 'Game/Solo',
            '/multiplayer' => 'Multiplayer',
            '/duel' => 'Duel/Index',
            '/race' => 'Race/Index',
            '/grand-prix' => 'GrandPrix/Index',
        ];

        foreach ($pages as $url => $component) {
            $this->get($url)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component($component));
        }
    }
}
