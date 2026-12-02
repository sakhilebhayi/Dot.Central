<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\AgentSkill;
use App\Models\AgentUsageLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Basic CRUD for AI agents — team-scoped, matching ControlRoomController's
 * established convention exactly (plain controller, no Livewire; Livewire
 * is reserved for the chat screen itself, see AgentChat).
 */
class AgentController extends Controller
{
    /**
     * The Agents landing. Agent is team-scoped (HasTeamScope), AgentSkill is shared (no owner column), and
     * Conversation, Message and AgentUsageLog carry the per-user scopes, so those three figures are the signed-in
     * person's own and the page says so.
     */
    public function hub(): View
    {
        return view('dashboard', [
            'totalAgents' => Agent::count(),
            'activeAgents' => Agent::where('is_active', true)->count(),
            'totalConversations' => Conversation::count(),
            'totalMessages' => Message::count(),
            'totalTokens' => AgentUsageLog::selectRaw('COALESCE(SUM(tokens_input + tokens_output), 0) as total')->value('total') ?? 0,
            'totalSkills' => AgentSkill::count(),
            'agents' => Agent::withCount('conversations')->latest()->get(),
            'skills' => AgentSkill::withCount('agents')->get(),
        ]);
    }

    public function index(Request $request): View
    {
        $agents = $request->user()->currentTeam
            ? $request->user()->currentTeam->agents()->withCount('conversations')->latest()->get()
            : collect();

        return view('agents.index', compact('agents'));
    }

    public function create(): View
    {
        $this->authorize('create', Agent::class);

        $skills = AgentSkill::orderBy('name')->get();
        $knowledge = auth()->user()->currentTeam
            ? auth()->user()->currentTeam->agentKnowledge()->latest()->get()
            : collect();

        return view('agents.create', compact('skills', 'knowledge'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Agent::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'system_prompt' => ['required', 'string'],
            'model' => ['nullable', 'string', Rule::in(self::models())],
            'skills' => ['nullable', 'array'],
            'skills.*' => ['integer', 'exists:agent_skills,id'],
            'knowledge' => ['nullable', 'array'],
            'knowledge.*' => ['integer', Rule::exists('agent_knowledge', 'id')->where('team_id', self::teamId($request))],
        ]);

        abort_unless($request->user()->currentTeam, 403, 'You need a team before creating an agent.');

        $agent = $request->user()->currentTeam->agents()->create([
            'name' => $validated['name'],
            'slug' => Str::slug($validated['name']).'-'.Str::random(6),
            'description' => $validated['description'] ?? null,
            'system_prompt' => $validated['system_prompt'],
            'model' => $validated['model'] ?? config('services.anthropic.model'),
        ]);

        $agent->skills()->sync($validated['skills'] ?? []);
        $agent->knowledge()->sync($validated['knowledge'] ?? []);

        return redirect()->route('agents.show', $agent);
    }

    public function show(Request $request, Agent $agent): View
    {
        $this->authorize('view', $agent);

        $agent->load('skills');
        $conversations = $agent->conversations()->where('user_id', $request->user()->id)->latest()->get();

        return view('agents.show', compact('agent', 'conversations'));
    }

    public function edit(Agent $agent): View
    {
        $this->authorize('update', $agent);

        $agent->load('skills', 'knowledge');
        $skills = AgentSkill::orderBy('name')->get();
        $knowledge = auth()->user()->currentTeam
            ? auth()->user()->currentTeam->agentKnowledge()->latest()->get()
            : collect();

        return view('agents.edit', compact('agent', 'skills', 'knowledge'));
    }

    public function update(Request $request, Agent $agent): RedirectResponse
    {
        $this->authorize('update', $agent);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'system_prompt' => ['required', 'string'],
            'model' => ['nullable', 'string', Rule::in(self::models())],
            'is_active' => ['sometimes', 'boolean'],
            'skills' => ['nullable', 'array'],
            'skills.*' => ['integer', 'exists:agent_skills,id'],
            'knowledge' => ['nullable', 'array'],
            'knowledge.*' => ['integer', Rule::exists('agent_knowledge', 'id')->where('team_id', self::teamId($request))],
        ]);

        $agent->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'system_prompt' => $validated['system_prompt'],
            'model' => $validated['model'] ?? config('services.anthropic.model'),
            'is_active' => $request->boolean('is_active'),
        ]);

        $agent->skills()->sync($validated['skills'] ?? []);
        $agent->knowledge()->sync($validated['knowledge'] ?? []);

        return redirect()->route('agents.show', $agent);
    }

    /**
     * Models an agent may run on (EA-3): the configured default plus the allow-list, never a free-text id.
     *
     * @return list<string>
     */
    public static function models(): array
    {
        return array_values(array_unique(array_filter([
            (string) config('services.anthropic.model'),
            ...(array) config('services.anthropic.models', []),
        ])));
    }

    private static function teamId(Request $request): int
    {
        $team = $request->user()?->currentTeam;

        return $team instanceof Team ? (int) $team->id : 0;
    }
}
