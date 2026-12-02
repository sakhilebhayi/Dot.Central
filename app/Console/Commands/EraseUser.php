<?php

namespace App\Console\Commands;

use App\Actions\Jetstream\DeleteUser;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * EA-6 (D-01): the operator's way to erase a person (a POPIA request) when they cannot do it themselves. It runs the same deletion as
 * the account page, so it refuses while the person owns a company that others use. Nothing is printed about their data.
 */
class EraseUser extends Command
{
    protected $signature = 'central:erase-user {email : The person\'s email address} {--yes : Do not ask for confirmation}';

    protected $description = 'Erase a person from Dot.Central (their company records stay, with their name taken off).';

    public function handle(DeleteUser $deleter): int
    {
        $user = User::where('email', strtolower(trim((string) $this->argument('email'))))->first();

        if ($user === null) {
            $this->error('No person with that email address.');

            return self::FAILURE;
        }

        if (! $this->option('yes') && ! $this->confirm('Erase '.$user->email.' permanently?')) {
            $this->line('Nothing changed.');

            return self::SUCCESS;
        }

        try {
            $deleter->delete($user);
        } catch (ValidationException $e) {
            $this->error($e->errors()['account'][0] ?? 'This person cannot be erased yet.');

            return self::FAILURE;
        }

        $this->info('Erased.');

        return self::SUCCESS;
    }
}
