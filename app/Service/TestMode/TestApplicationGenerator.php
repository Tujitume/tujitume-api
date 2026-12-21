<?php

namespace App\Service\TestMode;

use App\Http\Controllers\Program\ProgramApplicationController;
use App\Http\Controllers\Program\Rounds\ProgramRoundController;
use App\Http\Controllers\Program\Rounds\RoundDocumentController;
use App\Http\Controllers\Program\Rounds\RoundQuestionController;
use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\RoundCustomQuestion;
use App\Models\TestMode\TestModeApplication;
use App\Service\Misc\ErrorLogService;
use App\Service\Program\RoundMatchScore;
use App\Service\TestData\RealisticAnswers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test Mode: complete applications made in bulk, each one through the SAME code a real applicant's submission runs
 * (ProgramApplicationController::store_application for round 1, the answer upload + round submit for later rounds),
 * signed in as a real applicant account (TestApplicants). So the match score, knockouts, coach routing, notifications,
 * emails, file storage and the AI review (real cost) all happen exactly as in production.
 *
 * Sizes (config test_mode.profiles): small = short answers and one-page files; medium; large = long answers, several
 * files per question, 12-30 page documents. "mixed" draws a size per application.
 */
class TestApplicationGenerator
{
    private const MIXED = ['small' => 40, 'medium' => 40, 'large' => 20];

    /**
     * True only while this generator submits as one of its test applicants (set in code, never by a request): the
     * program's minimum match score does not stop a test application, so a round can be filled whatever its rules.
     */
    public static bool $submitting = false;

    public function __construct(private User $actor, private string $batch)
    {
    }

    /**
     * Round 1: `$count` new applications from accounts of the `$email` mailbox.
     *
     * @return array{applications: array<int, array>, errors: string[], accounts_created: int}
     */
    public function firstRound(ProgramRound $round, int $count, string $email, string $profile, string $password): array
    {
        $program = $round->program;
        $applicants = new TestApplicants($email, $program, $password, $this->actor->phone ?: null);
        $out = ['applications' => [], 'errors' => [], 'accounts_created' => 0];

        for ($i = 1; $i <= $count; $i++) {
            $size = $this->size($profile);
            $business = new TestBusiness((float) $program->funding_per_business, (int) config("test_mode.profiles.{$size}.paragraphs", 2));
            try {
                $account = $applicants->next($business);
            } catch (ValidationException $e) {
                $out['errors'][] = "Application {$i}: ".collect($e->errors())->flatten()->first();
                break;
            }
            $out['accounts_created'] += $account['created'] ? 1 : 0;
            $user = $account['user'];

            // A refusal because of weak answers (match score below the program's minimum) is tried once more with good answers
            $result = $this->applyOnce($program, $round, $user, $business, $size, false);
            if (! $result['ok'] && $result['retry']) {
                $result = $this->applyOnce($program, $round, $user, $business, $size, true);
            }
            if ($result['ok']) {
                $out['applications'][] = $result['application'];
            } else {
                $out['errors'][] = "Application {$i} ({$user->email}): {$result['error']}";
                // Nothing in the program yet (closed, round not open, not published): the next ones would fail the same way
                if ($result['stop']) break;
            }
        }

        return $out;
    }

    /**
     * Later rounds: the generated applications that advanced into `$round` and wait for their submission are filled in
     * and submitted by their own applicant (answers, files, required documents).
     *
     * @return array{applications: array<int, array>, errors: string[], waiting: int}
     */
    public function laterRound(ProgramRound $round, int $count): array
    {
        $generated = TestModeApplication::where('program_id', $round->program_id)->pluck('profile', 'application_id');
        $waiting = ProgramApplication::where('current_round_id', $round->id)
            ->whereIn('id', $generated->keys())
            ->whereNotIn('round_status', ['submitted', 'not_selected'])
            ->orderBy('id')->limit($count)->get();
        $out = ['applications' => [], 'errors' => [], 'waiting' => $waiting->count()];

        foreach ($waiting as $application) {
            $size = (string) ($generated[$application->id] ?? 'medium');
            $user = User::find($application->user_id);
            if (! $user) {
                $out['errors'][] = "Application {$application->id}: its applicant account no longer exists.";
                continue;
            }
            $business = new TestBusiness((float) $application->total_amount_requested, (int) config("test_mode.profiles.{$size}.paragraphs", 2));
            $business->name = (string) $application->startup_name;
            $docs = new TestDocuments($business);
            try {
                $response = $this->as($user, function () use ($round, $application, $business, $docs, $size) {
                    // As the round page does it: each answer saved on its own (files with their question), each required
                    // document uploaded, then the round submitted with nothing more in it
                    $realistic = new RealisticAnswers((int) $application->id);
                    foreach ($this->questions($round) as $question) {
                        $url = "/api/v1/programs/applications/{$application->id}/rounds/{$round->id}/answer";
                        if ($this->canonical($question->question_type) === 'file_upload') {
                            $files = $this->filesFor($question, $docs, $size);
                            if (! $files) continue;
                            $save = $this->request($url, ['question_id' => $question->id], array_filter(['file' => $files[0], 'files' => array_slice($files, 1)]));
                        } else {
                            $save = $this->request($url, ['question_id' => $question->id, 'response' => $this->answer($question, $business, $realistic)], []);
                        }
                        $r = app(RoundQuestionController::class)->submitAnswer($save, $application->id, $round->id);
                        if ($r->getStatusCode() >= 300) return $r;
                    }
                    [$documents, $documentFiles] = $this->documents($round, $docs, $size);
                    foreach ($documents as $i => $document) {
                        $upload = $this->request("/api/v1/programs/applications/{$application->id}/rounds/{$round->id}/documents", ['document_type' => $document['document_type']], ['file' => $documentFiles[$i]['file']]);
                        $r = app(RoundDocumentController::class)->store($upload, $application->id, $round->id);
                        if ($r->getStatusCode() >= 300) return $r;
                    }

                    return app(ProgramRoundController::class)->submitRound($this->request("/api/v1/programs/applications/{$application->id}/current-round/submit", [], []), $application->id);
                });
                if ($response->getStatusCode() < 300) {
                    TestModeApplication::where('application_id', $application->id)->increment('files_count', $docs->totals['files']);
                    TestModeApplication::where('application_id', $application->id)->increment('pages_count', $docs->totals['pages']);
                    TestModeApplication::where('application_id', $application->id)->increment('text_chars', $docs->totals['chars']);
                    $out['applications'][] = $this->summary($application->fresh(), $size, $user, $docs->totals);
                } else {
                    $out['errors'][] = "Application {$application->id}: ".$this->message($response);
                }
            } catch (\Throwable $e) {
                ErrorLogService::report($e, ['application_id' => $application->id, 'test_mode' => true]);
                $out['errors'][] = "Application {$application->id}: ".$e->getMessage();
            } finally {
                $docs->cleanup();
            }
        }

        return $out;
    }

    /** @return array{ok:bool, retry:bool, stop:bool, error:?string, application:?array} */
    private function applyOnce(Program $program, ProgramRound $round, User $user, TestBusiness $business, string $size, bool $goodOnly): array
    {
        $docs = new TestDocuments($business);
        try {
            $realistic = new RealisticAnswers(random_int(1, 9999));
            $realistic->alwaysGood = $goodOnly;
            [$params, $files] = $this->firstRoundPayload($program, $round, $user, $business, $docs, $size, $realistic);
            $request = $this->request("/api/v1/programs/{$program->id}/applications", $params, $files);
            $response = $this->as($user, fn () => app(ProgramApplicationController::class)->store_application($request, $program));
            $status = $response->getStatusCode();
            if ($status === 201) {
                $data = $response instanceof JsonResponse ? $response->getData(true) : [];
                $application = ProgramApplication::find($data['data']['id'] ?? null);
                if (! $application) return ['ok' => false, 'retry' => false, 'stop' => false, 'error' => 'The application was not saved.', 'application' => null];
                TestModeApplication::create([
                    'application_id' => $application->id, 'user_id' => $user->id, 'program_id' => $program->id, 'round_id' => $round->id,
                    'profile' => $size, 'files_count' => $docs->totals['files'], 'pages_count' => $docs->totals['pages'],
                    'text_chars' => $docs->totals['chars'] + $this->answerChars($params), 'batch' => $this->batch, 'created_by' => $this->actor->id,
                ]);

                return ['ok' => true, 'retry' => false, 'stop' => false, 'error' => null, 'application' => $this->summary($application, $size, $user, $docs->totals)];
            }
            $body = $response instanceof JsonResponse ? $response->getData(true) : [];

            return [
                'ok' => false,
                'retry' => ! $goodOnly && $status === 422 && isset($body['errors']['match_score']),
                // The program itself refuses (closed, no open round): every next one would be refused too
                'stop' => $status === 422 && ! isset($body['errors']) && ! isset($body['missing_question_ids']),
                'error' => $this->message($response),
                'application' => null,
            ];
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['round_id' => $round->id, 'test_mode' => true]);

            return ['ok' => false, 'retry' => false, 'stop' => false, 'error' => $e->getMessage(), 'application' => null];
        } finally {
            $docs->cleanup();
        }
    }

    /** @return array{0: array, 1: array} the form fields and the files, as the app's apply form sends them */
    private function firstRoundPayload(Program $program, ProgramRound $round, User $user, TestBusiness $business, TestDocuments $docs, string $size, RealisticAnswers $realistic): array
    {
        $profile = (array) config("test_mode.profiles.{$size}");
        $params = [
            'startup_name' => $business->name,
            'contact_person_name' => trim($user->first_name.' '.$user->last_name) ?: $business->founder,
            'contact_person_email' => $user->email,
            'sector' => $business->sector,
            'headquarters_location' => $business->county.', Kenya',
            'total_amount_requested' => (string) $business->requested,
            'stage' => $business->stage,
            'revenue_last_12_months' => (string) $business->revenue12,
            'team_experience_avg_years' => (string) $business->years,
            'traction_kpis' => $business->traction(),
            // The apply form's terms box (required since the application terms change): the test account accepts, as a person does
            'accept_application_terms' => '1',
            'consent_locale' => 'en',
        ];
        $files = [];
        if (($profile['deck'] ?? 0) > 0) $files['pitch_deck_file'] = $docs->pdf('Pitch deck', (int) $profile['deck']);
        if (($profile['plan'] ?? 0) > 0) $files['business_plan_file'] = $docs->pdf('Business plan', (int) $profile['plan']);

        $answers = [];
        foreach ($this->questions($round) as $question) {
            $index = count($answers);
            if ($this->canonical($question->question_type) === 'file_upload') {
                $made = $this->filesFor($question, $docs, $size);
                if (! $made) continue;
                $answers[] = ['question_id' => $question->id];
                $files['round_answers'][$index]['files'] = $made;
                continue;
            }
            $answers[] = ['question_id' => $question->id, 'response' => $this->answer($question, $business, $realistic)];
        }
        if ($answers) $params['round_answers'] = $answers;

        [$documents, $documentFiles] = $this->documents($round, $docs, $size);
        if ($documents) {
            $params['round_documents'] = $documents;
            $files['round_documents'] = $documentFiles;
        }

        return [$params, $files];
    }

    /** @return \Illuminate\Support\Collection<int, RoundCustomQuestion> */
    private function questions(ProgramRound $round)
    {
        return RoundCustomQuestion::where('round_id', $round->id)->orderBy('display_order')->orderBy('id')->get();
    }

    /** @return array{0: array, 1: array} required documents of the round: their types and one PDF each */
    private function documents(ProgramRound $round, TestDocuments $docs, string $size): array
    {
        $documents = [];
        $files = [];
        foreach ((array) ($round->required_documents ?? []) as $doc) {
            $type = is_array($doc) ? (string) ($doc['type'] ?? $doc['label'] ?? '') : (string) $doc;
            if ($type === '') continue;
            $documents[] = ['document_type' => $type];
            $files[] = ['file' => $docs->pdf($type, $this->pages($size))];
        }

        return [$documents, $files];
    }

    /** @return UploadedFile[] files a file question accepts: as many as the size allows (within the question's limit) */
    private function filesFor(RoundCustomQuestion $question, TestDocuments $docs, string $size): array
    {
        $rules = app(RoundMatchScore::class);
        // The same options the upload is checked against (categories live in their own column now, older ones in the options)
        $options = array_values(array_filter(array_merge((array) ($question->options ?? []), (array) ($question->file_category ?? [])), fn ($o) => ! is_array($o)));
        $max = $rules->maxFilesFor((array) ($question->options ?? []));
        $count = max(1, min($max, (int) config("test_mode.profiles.{$size}.files_per_question", 1)));
        $label = (string) $question->question_text;

        // The first kind of file the question's own rule accepts (the rule the real upload is checked with)
        $accepts = fn (string $name, string $mime) => $rules->fileMatchesQuestionOptions(UploadedFile::fake()->create($name, 1, $mime), $options);
        $kind = match (true) {
            $accepts('probe.pdf', 'application/pdf') => 'pdf',
            $accepts('probe.csv', 'text/csv') => 'csv',
            $accepts('probe.jpg', 'image/jpeg') => 'photo',
            default => null, // video or audio only: nothing a generator can make
        };
        if ($kind === null) return [];

        $files = [];
        for ($i = 1; $i <= $count; $i++) {
            $files[] = match ($kind) {
                'csv' => $docs->csv($label, $size === 'large' ? 120 : ($size === 'medium' ? 40 : 10)),
                'photo' => $docs->photo($label),
                default => $docs->pdf($label.($count > 1 ? " part {$i}" : ''), $this->pages($size)),
            };
        }

        return $files;
    }

    private function pages(string $size): int
    {
        [$min, $max] = (array) config("test_mode.profiles.{$size}.pages", [1, 1]);

        return random_int((int) $min, (int) max($min, $max));
    }

    /** One answer as the app sends it: a string (structured answers JSON-encoded). */
    private function answer(RoundCustomQuestion $question, TestBusiness $business, RealisticAnswers $realistic): string
    {
        $type = $this->canonical($question->question_type);
        $text = (string) $question->question_text;
        $options = array_values(array_filter(array_map(fn ($o) => is_array($o) ? (string) ($o['value'] ?? $o['label'] ?? '') : (string) $o, (array) ($question->options ?? []))));

        switch ($type) {
            case 'knockout':
            case 'knockout_yes_no':
                // Most applicants pass the eligibility questions; about one in ten fails one
                $fail = strtolower(trim((string) $question->knockout_fail_value));
                if ($fail !== '' && random_int(1, 100) <= 10) return (string) $question->knockout_fail_value;
                if (in_array($fail, ['no', 'false', '0'], true)) return 'Yes';
                if (in_array($fail, ['yes', 'true', '1'], true)) return 'No';
                $choices = array_values(array_filter($options, fn ($o) => strtolower($o) !== $fail && ! str_contains($o, ':')));

                return $choices[0] ?? 'Yes';
            case 'short_answer':
            case 'long_text':
            case 'paragraph':
                // What the question is about decides (a name, an email or a phone asked as text), otherwise prose by size
                $kind = \App\Service\AiReview\ScoreGuard::kind($text);
                if (in_array($kind, ['email', 'phone', 'name'], true)) return (string) $realistic->forQuestion($question, $business->name, $business->founder, $business->sector, $business->county)['response'];

                return $business->answer($text, $type === 'short_answer');
            case 'address':
                return random_int(1, 400).' '.['Moi Avenue', 'Kenyatta Road', 'Oginga Odinga Street', 'Ronald Ngala Street'][random_int(0, 3)].', '.$business->county.', Kenya';
            case 'time':
                return sprintf('%02d:%02d', random_int(8, 17), [0, 15, 30, 45][random_int(0, 3)]);
            case 'datetime':
                return now()->addDays(random_int(3, 30))->setTime(random_int(8, 17), 0)->format('Y-m-d\TH:i');
            case 'video_link':
                return 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
            case 'matrix':
                $rows = array_values(array_map(fn ($o) => substr($o, 4), array_filter($options, fn ($o) => str_starts_with($o, 'row:'))));
                $cols = array_values(array_map(fn ($o) => substr($o, 4), array_filter($options, fn ($o) => str_starts_with($o, 'col:'))));
                $value = [];
                foreach ($rows as $row) if ($cols) $value[$row] = $cols[array_rand($cols)];

                return json_encode($value ?: ['Overall' => 'Good']);
            case 'budget_breakdown':
                $total = max(1000, $business->requested);

                return json_encode([
                    ['item' => 'Equipment', 'amount' => (int) round($total * 0.4)],
                    ['item' => 'Stock and materials', 'amount' => (int) round($total * 0.35)],
                    ['item' => 'Training and staff', 'amount' => $total - (int) round($total * 0.4) - (int) round($total * 0.35)],
                ]);
        }

        // Everything else follows the question's own setup (choices, numbers, dates, phone, email, location, ranking ...)
        return (string) ($realistic->forQuestion($question, $business->name, $business->founder, $business->sector, $business->county)['response'] ?? 'Yes');
    }

    private function canonical(?string $type): string
    {
        return [
            'long_answer' => 'long_text', 'checkboxes' => 'checkbox', 'rating_scale' => 'rating', 'phone_number' => 'phone',
            'url_website' => 'url', 'date_time' => 'datetime', 'currency_money' => 'currency', 'matrix_grid' => 'matrix',
        ][(string) $type] ?? (string) $type;
    }

    private function answerChars(array $params): int
    {
        $chars = strlen((string) ($params['traction_kpis'] ?? ''));
        foreach ((array) ($params['round_answers'] ?? []) as $a) $chars += strlen((string) ($a['response'] ?? ''));

        return $chars;
    }

    private function size(string $profile): string
    {
        if (in_array($profile, TestMode::PROFILES, true)) return $profile;
        $roll = random_int(1, 100);
        foreach (self::MIXED as $size => $weight) {
            if ($roll <= $weight) return $size;
            $roll -= $weight;
        }

        return 'medium';
    }

    /** A request as the app's form would send it (multipart: fields + files), answered as JSON. */
    private function request(string $uri, array $params, array $files): Request
    {
        $request = Request::create($uri, 'POST', $params, [], $files, ['HTTP_ACCEPT' => 'application/json']);
        $request->setUserResolver(fn () => Auth::guard('sanctum')->user());

        return $request;
    }

    /** Runs `$work` signed in as `$user` (the applicant), then signs the program team member back in. */
    private function as(User $user, callable $work): Response
    {
        $sanctum = Auth::guard('sanctum');
        $web = Auth::guard('web');
        $previous = $sanctum->user();
        // A refusal can return with its transaction still open (the request would roll it back at its end): roll it back
        // here, or the next applications would be written inside it and lost
        $level = DB::transactionLevel();
        $sanctum->setUser($user);
        $web->setUser($user);
        $submitting = self::$submitting;
        self::$submitting = true;
        try {
            return $work();
        } finally {
            self::$submitting = $submitting;
            while (DB::transactionLevel() > $level) DB::rollBack();
            $previous ? $sanctum->setUser($previous) : $sanctum->forgetUser();
            $previous ? $web->setUser($previous) : $web->forgetUser();
        }
    }

    private function message(Response $response): string
    {
        $body = $response instanceof JsonResponse ? $response->getData(true) : [];
        $errors = collect($body['errors'] ?? $body['validation_errors'] ?? [])->flatten()->filter(fn ($v) => is_string($v))->take(2)->implode(' ');

        return trim(($body['message'] ?? $body['error'] ?? 'Refused ('.$response->getStatusCode().')').($errors !== '' && ($body['message'] ?? '') !== $errors ? ' '.$errors : ''));
    }

    private function summary(ProgramApplication $application, string $size, User $user, array $totals): array
    {
        return [
            'id' => $application->id,
            'startup_name' => $application->startup_name,
            'applicant_email' => $user->email,
            'size' => $size,
            'files' => $totals['files'],
            'pages' => $totals['pages'],
            'status' => $application->status,
            'round_status' => $application->round_status,
            'knockout_status' => $application->knockout_status,
            'match_score' => $application->match_score,
        ];
    }
}
