<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\GeminiClient;
use App\Services\SupportHelpService;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

class SupportAiEval extends Command
{
    protected $signature = 'support:ai-eval
        {--list : List the synthetic cases without calling Gemini}
        {--run : Send the synthetic cases to both Gemini profiles}
        {--case= : Measure a single case by its ID}
        {--repeat=1 : Times to run each case per model, from 1 to 3}
        {--candidate-thinking=MEDIUM : Reasoning for the candidate, LOW, MEDIUM or HIGH}';

    protected $description = 'Compare support Gemini profiles on synthetic Yemeni Arabic conversations';

    private const PROFILES = [
        'baseline' => ['model' => 'gemini-3.1-flash-lite', 'thinking' => null],
        'candidate' => ['model' => 'gemini-3.8-flash', 'thinking' => 'MEDIUM'],
    ];

    public function handle(SupportHelpService $support, GeminiClient $gemini): int
    {
        $cases = json_decode(file_get_contents(resource_path('evals/support_assistant.ar.json')), true, flags: JSON_THROW_ON_ERROR);
        $selected = $this->option('case');
        if ($selected !== null) {
            $cases = array_filter($cases, fn (array $case): bool => $case['id'] === $selected);
        }
        if ($cases === []) {
            $this->error('Unknown eval case. Use --list to see case IDs.');
            return self::INVALID;
        }
        $repeats = (string) $this->option('repeat');
        if (!in_array($repeats, ['1', '2', '3'], true)) {
            $this->error('Choose --repeat=1, 2 or 3.');
            return self::INVALID;
        }
        $level = strtoupper((string) $this->option('candidate-thinking'));
        if (!in_array($level, ['LOW', 'MEDIUM', 'HIGH'], true)) {
            $this->error('Choose LOW, MEDIUM or HIGH for --candidate-thinking.');
            return self::INVALID;
        }
        $profiles = self::PROFILES;
        $profiles['candidate']['thinking'] = $level;
        $run = $this->option('run') && !$this->option('list');
        $this->emit([
            'type' => 'plan',
            'network' => $run,
            'profiles' => $profiles,
            'case_count' => count($cases),
            'repeats' => (int) $repeats,
            'max_requests_with_retries' => $run ? 4 * count($cases) * (int) $repeats : 0,
        ]);
        foreach ($cases as $case) {
            $this->emit(['type' => 'case'] + $case);
        }
        if (!$run) return self::SUCCESS;

        $sqlite = config('database.connections.sqlite');
        if (DB::getDefaultConnection() !== 'sqlite' || ($sqlite['driver'] ?? null) !== 'sqlite'
            || ($sqlite['database'] ?? null) !== ':memory:' || !empty($sqlite['url'])) {
            $this->error('Live evaluation requires DB_CONNECTION=sqlite DB_DATABASE=:memory: and an empty DB_URL.');
            return self::INVALID;
        }
        if (!$gemini->available()) {
            $this->error('Gemini is disabled or its existing key is unavailable.');
            return self::FAILURE;
        }

        $database = 'support_ai_eval';
        $original = [
            'database.default' => DB::getDefaultConnection(),
            'database.connections.'.$database => config('database.connections.'.$database),
            'gemini.support_model' => config('gemini.support_model'),
            'gemini.support_thinking_level' => config('gemini.support_thinking_level'),
        ];
        config(['database.connections.'.$database => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::setDefaultConnection($database);
        try {
            DB::connection($database)->getSchemaBuilder()->create('ai_daily_usage', function (Blueprint $table): void {
                $table->date('day')->primary();
                $table->unsignedInteger('request_count')->default(0);
            });
            return $this->compare($support, array_values($cases), (int) $repeats, $profiles);
        } finally {
            DB::purge($database);
            config($original);
        }
    }

    private function compare(SupportHelpService $support, array $cases, int $repeats, array $modelProfiles): int
    {
        $user = (new User)->forceFill(['broker_enrolled_at' => now()]);
        $results = [];
        for ($repeat = 1; $repeat <= $repeats; $repeat++) {
            foreach ($cases as $index => $case) {
                $jpeg = ($case['screenshot'] ?? false) ? file_get_contents(resource_path('evals/returned-listing.jpg')) : null;
                $profiles = ($repeat + $index) % 2 === 1 ? $modelProfiles : array_reverse($modelProfiles, true);
                foreach ($profiles as $name => $profile) {
                    config(['gemini.support_model' => $profile['model'], 'gemini.support_thinking_level' => $profile['thinking']]);
                    $start = hrtime(true);
                    $reply = $support->askModel($user, $case['question'], $case['context'], $jpeg);
                    $elapsedMs = (int) round((hrtime(true) - $start) / 1_000_000);
                    $matched = $reply !== null
                        && in_array($reply['state'], $case['states'], true)
                        && in_array($reply['topic'], $case['topics'], true);
                    $result = [
                        'profile' => $name,
                        'case_id' => $case['id'],
                        'repeat' => $repeat,
                        'elapsed_ms' => $elapsedMs,
                        'expected_state_and_topic' => $matched,
                        'reply' => $reply,
                    ];
                    $results[$name][] = $result;
                    $this->emit(['type' => 'answer'] + $result);
                }
            }
        }
        $incomplete = false;
        foreach ($results as $name => $answers) {
            $latencies = array_column($answers, 'elapsed_ms');
            sort($latencies, SORT_NUMERIC);
            $unavailable = count(array_filter($answers, fn (array $answer): bool => $answer['reply'] === null));
            $incomplete = $incomplete || $unavailable > 0;
            $this->emit([
                'type' => 'summary',
                'profile' => $name,
                'responses' => count($answers),
                'unavailable' => $unavailable,
                'state_and_topic_matches' => count(array_filter(array_column($answers, 'expected_state_and_topic'))),
                'p50_ms' => $latencies[(int) ceil(0.5 * count($latencies)) - 1],
                'p95_ms' => $latencies[(int) ceil(0.95 * count($latencies)) - 1],
                'human_review' => 'Score intent and use of history, product facts, and next step against each case. Reject invented fees, deadlines, account status, or actions.',
            ]);
        }
        return $incomplete ? self::FAILURE : self::SUCCESS;
    }

    private function emit(array $value): void
    {
        $this->output->writeln(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }
}
