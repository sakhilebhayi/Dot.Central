<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

/** EA-6 (Q-05, O-05, F-07): the scheduled jobs that notify stay on the essential list, the quiet commands run clean, and the repository rules hold. */
class Ea6QualityTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_jobs_that_notify_people_are_on_the_essential_cron_list(): void
    {
        $essential = (array) config('dot_cron.essential');

        $this->assertContains('central:scan-stale-sessions', $essential);
        $this->assertContains('rules:evaluate', $essential);
        $this->assertContains('queue:work', (array) config('dot_cron.always'), 'the worker that sends queued alert email is always on');
    }

    public function test_the_retention_command_is_scheduled_but_does_nothing_until_enabled(): void
    {
        $commands = collect(Schedule::events())->map(fn ($e) => (string) $e->command);

        $this->assertTrue($commands->contains(fn (string $c) => str_contains($c, 'central:prune')));
        $this->assertFalse((bool) config('retention.enabled'));
    }

    public function test_the_commands_with_no_data_run_clean(): void
    {
        $this->artisan('rules:evaluate')->assertExitCode(0);
        $this->artisan('memory:report-incidents')->assertExitCode(0);
        $this->artisan('central:prune')->assertExitCode(0);
    }

    public function test_the_default_agent_model_is_current_and_allowed(): void
    {
        $this->assertSame('claude-sonnet-5-5', config('services.anthropic.model'));
        $this->assertContains(config('services.anthropic.model'), config('services.anthropic.models'));
    }

    public function test_dependabot_and_read_only_workflow_permissions_are_in_place(): void
    {
        $this->assertFileExists(base_path('.github/dependabot.yml'));

        foreach (['ci', 'deploy', 'scheduler-watchdog'] as $workflow) {
            $this->assertMatchesRegularExpression('/^permissions:\s*\n\s+contents: read/m', file_get_contents(base_path(".github/workflows/{$workflow}.yml")), "{$workflow}.yml declares read-only permissions");
        }

        $ci = file_get_contents(base_path('.github/workflows/ci.yml'));
        $this->assertDoesNotMatchRegularExpression('/composer-audit:[\s\S]*?continue-on-error: true/', explode('npm-audit:', $ci)[0], 'composer audit blocks');
    }

    public function test_the_dead_root_files_are_gone(): void
    {
        foreach (['index.html', 'styles.css', 'dot.logos5.png'] as $file) {
            $this->assertFileDoesNotExist(base_path($file));
        }
    }
}
