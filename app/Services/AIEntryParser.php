<?php

namespace App\Services;

use Anthropic\Client;
use App\Models\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AIEntryParser
{
    public function isConfigured(): bool
    {
        return ! empty(config('services.anthropic.api_key'));
    }

    public function parse(string $text): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('AI parsing is not configured. Set ANTHROPIC_API_KEY in your .env file.');
        }

        $client = new Client(apiKey: config('services.anthropic.api_key'));
        $model = config('services.anthropic.model') ?: 'claude-opus-4-7';

        $systemContext = $this->buildSystemContext();
        $today = Carbon::now()->format('Y-m-d');

        $params = [
            'model' => $model,
            'maxTokens' => 2048,
            'system' => [
                [
                    'type' => 'text',
                    'text' => $systemContext,
                    // The lookup table is the same on every request — caching it lets repeat
                    // calls reuse the warm prefix. Today's date stays out of here on purpose
                    // (it lives in the user message) so the prefix doesn't drift each day.
                    'cache_control' => ['type' => 'ephemeral'],
                ],
            ],
            'tools' => [
                [
                    'name' => 'fill_time_entries',
                    'description' => 'Fill the New Entries table with rows parsed from the user input. Always call this tool exactly once. Use only IDs from the lookup tables in the system prompt.',
                    'input_schema' => [
                        'type' => 'object',
                        'properties' => [
                            'entries' => [
                                'type' => 'array',
                                'description' => 'One entry per row to add to the New Entries table.',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'company_id' => ['type' => 'integer'],
                                        'employee_id' => ['type' => 'integer'],
                                        'project_id' => ['type' => 'integer'],
                                        'task_id' => ['type' => 'integer'],
                                        'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                                        'hours' => ['type' => 'number', 'description' => 'Decimal hours; convert "30 minutes" to 0.5, "an hour and a half" to 1.5.'],
                                        'notes' => ['type' => ['string', 'null']],
                                    ],
                                    'required' => ['company_id', 'employee_id', 'project_id', 'task_id', 'date', 'hours'],
                                ],
                            ],
                            'ambiguities' => [
                                'type' => 'array',
                                'description' => 'Names, projects, tasks, or details from the user input that could not be confidently resolved. One short sentence per issue. Empty array if everything resolved.',
                                'items' => ['type' => 'string'],
                            ],
                        ],
                        'required' => ['entries', 'ambiguities'],
                    ],
                ],
            ],
            'toolChoice' => ['type' => 'tool', 'name' => 'fill_time_entries'],
            'messages' => [
                [
                    'role' => 'user',
                    'content' => "Today's date: {$today}\n\nUser input:\n{$text}",
                ],
            ],
        ];

        // Adaptive thinking is supported on Opus / Sonnet 4.6+; Haiku models don't take it.
        if (! str_contains($model, 'haiku')) {
            $params['thinking'] = ['type' => 'adaptive'];
        }

        $message = $client->messages->create(...$params);

        foreach ($message->content as $block) {
            $type = is_object($block) ? ($block->type ?? null) : ($block['type'] ?? null);
            if ($type !== 'tool_use') {
                continue;
            }
            $name = is_object($block) ? ($block->name ?? null) : ($block['name'] ?? null);
            if ($name !== 'fill_time_entries') {
                continue;
            }
            $input = is_object($block) ? ($block->input ?? null) : ($block['input'] ?? null);
            return [
                'entries' => $this->extract($input, 'entries') ?? [],
                'ambiguities' => $this->extract($input, 'ambiguities') ?? [],
            ];
        }

        throw new RuntimeException('AI did not return a tool call. This is unexpected.');
    }

    private function extract(mixed $input, string $key): mixed
    {
        if (is_object($input)) {
            // SDK may return objects, stdClass, or array-accessible — handle either.
            if (isset($input->$key)) return $this->normalize($input->$key);
            if (method_exists($input, 'toArray')) {
                $arr = $input->toArray();
                return isset($arr[$key]) ? $this->normalize($arr[$key]) : null;
            }
        }
        if (is_array($input)) {
            return isset($input[$key]) ? $this->normalize($input[$key]) : null;
        }
        return null;
    }

    private function normalize(mixed $value): mixed
    {
        if (is_object($value)) {
            return json_decode(json_encode($value), true);
        }
        return $value;
    }

    private function buildSystemContext(): string
    {
        $companies = Company::with(['employees:id,name', 'projects:id,name', 'tasks:id,name'])
            ->orderBy('name')
            ->get();

        $assignments = DB::table('employee_project')
            ->join('employees', 'employees.id', '=', 'employee_project.employee_id')
            ->join('projects', 'projects.id', '=', 'employee_project.project_id')
            ->join('companies', 'companies.id', '=', 'projects.company_id')
            ->orderBy('employees.name')
            ->orderBy('projects.name')
            ->get([
                'employees.name as employee_name',
                'projects.name as project_name',
                'companies.name as company_name',
            ]);

        $lines = [
            'You parse natural-language time-entry descriptions into structured rows for a time-tracking app.',
            '',
            '## Lookup tables (use ONLY these IDs)',
            '',
            '### Companies',
        ];
        foreach ($companies as $c) {
            $lines[] = "- {$c->id}: {$c->name}";
        }

        $lines[] = '';
        $lines[] = '### Employees by company';
        foreach ($companies as $c) {
            $lines[] = "- {$c->name}:";
            foreach ($c->employees as $e) {
                $lines[] = "    - {$e->id}: {$e->name}";
            }
        }

        $lines[] = '';
        $lines[] = '### Projects by company';
        foreach ($companies as $c) {
            $lines[] = "- {$c->name}:";
            foreach ($c->projects as $p) {
                $lines[] = "    - {$p->id}: {$p->name}";
            }
        }

        $lines[] = '';
        $lines[] = '### Tasks by company';
        foreach ($companies as $c) {
            $lines[] = "- {$c->name}:";
            foreach ($c->tasks as $t) {
                $lines[] = "    - {$t->id}: {$t->name}";
            }
        }

        $lines[] = '';
        $lines[] = '### Employee → Project assignments (employee can only log against these projects, scoped by company)';
        foreach ($assignments->groupBy('employee_name') as $employeeName => $rows) {
            $pairs = $rows->map(fn ($r) => "{$r->project_name} ({$r->company_name})")->implode(', ');
            $lines[] = "- {$employeeName}: {$pairs}";
        }

        $lines[] = '';
        $lines[] = '## Rules';
        $lines[] = '- Match names case-insensitively. Prefer the closest match. If something cannot be confidently resolved, list it in `ambiguities` and skip the affected row.';
        $lines[] = '- The selected employee MUST belong to the selected company AND be assigned to the selected project. The selected task MUST belong to the selected company.';
        $lines[] = '- An employee can only have ONE project per date. Multiple tasks for that same project on the same date are allowed.';
        $lines[] = '- Convert relative dates ("yesterday", "last Tuesday") to YYYY-MM-DD using the date supplied in the user message.';
        $lines[] = '- Convert durations to decimal hours: "30 min" → 0.5, "4h" → 4, "an hour and a half" → 1.5.';
        $lines[] = '- Always call the `fill_time_entries` tool exactly once, even if `entries` is empty.';

        return implode("\n", $lines);
    }
}
