<?php

namespace Tests\Feature;

use App\Livewire\Profile\DeleteAccountForm;
use App\Models\ControlRoom;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-6 (D-01): a person who signs in through InfoDot can delete their account, and an operator can erase one; neither deletes a company. */
class AccountErasureTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_person_confirms_with_their_email_and_is_deleted_without_a_password(): void
    {
        $user = User::factory()->withPersonalTeam()->create(['email' => 'thandi@example.test']);

        Livewire::actingAs($user)->test(DeleteAccountForm::class)
            ->call('confirm')
            ->set('email', 'wrong@example.test')
            ->call('deleteAccount')
            ->assertHasErrors('email');
        $this->assertNotNull($user->fresh());

        Livewire::actingAs($user)->test(DeleteAccountForm::class)
            ->set('email', 'THANDI@example.test')
            ->call('deleteAccount')
            ->assertRedirect();
        $this->assertNull(User::find($user->id));
    }

    public function test_an_owner_of_a_company_with_control_rooms_cannot_delete_themselves_out_from_under_it(): void
    {
        $owner = User::factory()->withPersonalTeam()->create(['email' => 'owner@example.test']);
        ControlRoom::factory()->for($owner->currentTeam)->create();

        Livewire::actingAs($owner)->test(DeleteAccountForm::class)
            ->set('email', 'owner@example.test')
            ->call('deleteAccount')
            ->assertHasErrors('email');

        $this->assertNotNull($owner->fresh());
        $this->assertSame(1, ControlRoom::where('team_id', $owner->currentTeam->id)->count());
    }

    public function test_the_operator_command_erases_a_person_and_refuses_an_owner_of_a_shared_team(): void
    {
        $plain = User::factory()->withPersonalTeam()->create(['email' => 'plain@example.test']);
        $this->artisan('central:erase-user', ['email' => 'plain@example.test', '--yes' => true])->expectsOutput('Erased.')->assertExitCode(0);
        $this->assertNull(User::find($plain->id));

        $owner = User::factory()->withPersonalTeam()->create(['email' => 'boss@example.test']);
        $member = User::factory()->create();
        $owner->currentTeam->users()->attach($member, ['role' => 'member']);

        $this->artisan('central:erase-user', ['email' => 'boss@example.test', '--yes' => true])->assertExitCode(1);
        $this->assertNotNull($owner->fresh());
        $this->assertInstanceOf(Team::class, $owner->currentTeam->fresh());

        $this->artisan('central:erase-user', ['email' => 'nobody@example.test', '--yes' => true])->assertExitCode(1);
    }
}
