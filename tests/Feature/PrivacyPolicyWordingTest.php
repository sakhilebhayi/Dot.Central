<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Privacy Policy matches what the platform does (owner's approval, 2026-12-29). */
class PrivacyPolicyWordingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_policy_says_what_is_kept_and_what_is_switched_off(): void
    {
        // No number of days while the clean-ups are paused (owner, 2026-12-29).
        $this->get(route('policy.show'))->assertOk()
            ->assertSee('Information about operators:', false)
            ->assertSee('Your employer, the company that uses Dot.Central, decides what is recorded', false)
            ->assertSee('They are switched off.', false)
            ->assertSee('Other Dot platforms we exchange data with', false)
            ->assertSee('you must hand it to someone else first', false)
            ->assertDontSee('salted hash')
            ->assertDontSee('powered by Anthropic Claude')
            ->assertDontSee('routing conversations to Claude');

        $this->assertDoesNotMatchRegularExpression('/\d+ (days|months|years)/', (string) file_get_contents(resource_path('markdown/policy.md')));
    }
}
