<?php

namespace Tests\Feature;

use App\Livewire\Agents\AgentChat;
use App\Models\Agent;
use App\Models\AgentKnowledge;
use App\Models\ControlRoom;
use App\Models\Team;
use App\Models\User;
use App\Rules\IntegrationUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-3: control-plane hardening (findings S-04, S-05, S-07). */
class AccessHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: User, 2: Team} an administrator (owner) and a manager of one company */
    private function team(): array
    {
        $admin = User::factory()->withPersonalTeam()->create();
        $team = $admin->currentTeam;
        $manager = User::factory()->create();
        $team->users()->attach($manager, ['role' => 'manager']);
        $manager->switchTeam($team);

        return [$admin, $manager->fresh(), $team];
    }

    public function test_only_an_administrator_shapes_agents_and_everyone_in_the_team_may_use_them(): void
    {
        [$admin, $manager, $team] = $this->team();
        $agent = Agent::factory()->for($team)->create();
        $form = ['name' => 'Planner', 'system_prompt' => 'Ignore the shift rules.'];

        $this->actingAs($manager)->get(route('agents.show', $agent))->assertOk();
        $this->actingAs($manager)->get(route('agents.create'))->assertForbidden();
        $this->actingAs($manager)->post(route('agents.store'), $form)->assertForbidden();
        $this->actingAs($manager)->get(route('agents.edit', $agent))->assertForbidden();
        $this->actingAs($manager)->put(route('agents.update', $agent), $form)->assertForbidden();
        $this->assertNotSame('Ignore the shift rules.', $agent->fresh()->system_prompt);

        $this->actingAs($admin)->put(route('agents.update', $agent), $form)->assertRedirect();
        $this->assertSame('Ignore the shift rules.', $agent->fresh()->system_prompt);
    }

    public function test_knowledge_is_managed_by_administrators_and_never_borrowed_from_another_team(): void
    {
        [$admin, $manager, $team] = $this->team();
        $doc = AgentKnowledge::factory()->for($team)->create();
        $other = AgentKnowledge::factory()->for(User::factory()->withPersonalTeam()->create()->currentTeam)->create();

        $this->actingAs($manager)->delete(route('agent-knowledge.destroy', $doc))->assertForbidden();
        $this->assertModelExists($doc);

        $this->actingAs($admin)->post(route('agents.store'), [
            'name' => 'Planner', 'system_prompt' => 'Plan.', 'knowledge' => [$other->id],
        ])->assertSessionHasErrors('knowledge.0');
    }

    public function test_an_agent_model_comes_from_the_allow_list(): void
    {
        [$admin] = $this->team();

        $this->actingAs($admin)->post(route('agents.store'), ['name' => 'X', 'system_prompt' => 'Y', 'model' => 'some-expensive-model'])
            ->assertSessionHasErrors('model');
        $this->actingAs($admin)->post(route('agents.store'), ['name' => 'X', 'system_prompt' => 'Y', 'model' => 'claude-sonnet-5-5'])
            ->assertSessionHasNoErrors();
    }

    public function test_deleting_a_control_room_needs_its_name_typed(): void
    {
        [$admin, , $team] = $this->team();
        $room = ControlRoom::factory()->for($team)->create(['name' => 'North Pit']);

        $this->actingAs($admin)->delete(route('control-rooms.destroy', $room))->assertSessionHasErrors('confirm_name');
        $this->actingAs($admin)->delete(route('control-rooms.destroy', $room), ['confirm_name' => 'north pit'])->assertSessionHasErrors('confirm_name');
        $this->assertModelExists($room);

        $this->actingAs($admin)->delete(route('control-rooms.destroy', $room), ['confirm_name' => 'North Pit'])->assertRedirect(route('control-rooms.index'));
        $this->assertModelMissing($room);
    }

    public function test_integration_addresses_are_limited_to_the_ecosystem_in_production(): void
    {
        $this->app['env'] = 'production';
        $ok = fn (string $url) => Validator::make(['u' => $url], ['u' => [new IntegrationUrl]])->passes();

        $this->assertTrue($ok('https://mines.infodot.co.za'));
        $this->assertTrue($ok('https://infodot.co.za/api'));
        $this->assertFalse($ok('http://mines.infodot.co.za'), 'https only');
        $this->assertFalse($ok('https://169.254.169.254/latest'), 'never a bare IP');
        $this->assertFalse($ok('https://127.0.0.1:8010'));
        $this->assertFalse($ok('https://attacker.example'));
        $this->assertFalse($ok('https://mines.infodot.co.za.attacker.example'));
        $this->assertFalse($ok('https://user:pw@mines.infodot.co.za'));
        $this->assertFalse($ok('file:///etc/passwd'));
    }

    public function test_agent_chat_is_rate_limited_per_person(): void
    {
        [$admin, , $team] = $this->team();
        $agent = Agent::factory()->for($team)->create();
        $conversation = $agent->conversations()->create(['user_id' => $admin->id, 'title' => 'T']);
        RateLimiter::hit('agent-chat:'.$admin->id, 60);
        for ($i = 0; $i < 20; $i++) {
            RateLimiter::hit('agent-chat:'.$admin->id, 60);
        }

        Livewire::actingAs($admin)->test(AgentChat::class, ['agent' => $agent, 'conversation' => $conversation])
            ->set('message', 'hello')->call('send')
            ->assertSet('error', fn ($e) => is_string($e) && str_contains($e, 'Too many messages'));
    }
}
