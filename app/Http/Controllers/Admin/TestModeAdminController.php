<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Service\TestMode\TestMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin › Test Mode: switch it on or off, the default mailbox of generated applicants, and what the AI review of each
 * application really cost against its size (generated ones by their size; hand-made ones by their files), so the
 * cost of a small, medium or large application can be estimated. Costs are the provider's, in USD (ai_usage_logs).
 */
class TestModeAdminController extends Controller
{
    public const PERIODS = ['7d' => 'Last 7 days', '30d' => 'Last 30 days', 'all' => 'All time'];

    public function index(Request $request)
    {
        $period = array_key_exists($request->query('period'), self::PERIODS) ? $request->query('period') : '30d';
        $from = match ($period) { '7d' => now()->subDays(7), '30d' => now()->subDays(30), default => null };
        $only = $request->query('only') === 'generated' ? 'generated' : 'all';
        $settings = TestMode::settings();
        $ready = Schema::hasTable('ai_usage_logs') && Schema::hasTable('test_mode_applications');

        $bySize = $ready ? $this->bySize($from) : collect();
        $rows = $ready ? $this->applications($from, $only)->paginate(25)->withQueryString() : null;
        $generated = Schema::hasTable('test_mode_applications') ? DB::table('test_mode_applications')->count() : 0;

        if ($ready && $request->query('export') === 'csv') {
            return $this->csv($this->applications($from, $only)->get());
        }

        return view('admin.test_mode.index', compact('settings', 'period', 'only', 'bySize', 'rows', 'generated', 'ready'));
    }

    public function switch(Request $request)
    {
        $data = $request->validate(['enabled' => ['required', 'in:0,1']]);
        $on = $data['enabled'] === '1';
        if ($on && ! TestMode::allowed()) {
            return back()->withErrors(['enabled' => 'This server does not allow Test Mode. Add TEST_MODE_ALLOWED=true to its .env first (then php artisan config:cache).']);
        }
        $admin = Auth::guard('admin')->user();
        TestMode::switchTo($on, (string) ($admin->name ?? $admin->email ?? 'admin'));

        return back()->with('success', $on ? 'Test Mode is on: forms are filled with sample data and teams can generate applications.' : 'Test Mode is off.');
    }

    public function saveSettings(Request $request)
    {
        $data = $request->validate(['email' => ['nullable', 'email', 'max:120']]);
        TestMode::saveEmail($data['email'] ?? null);

        return back()->with('success', 'Test Mode settings saved.');
    }

    /** Averages per size of the generated applications that had an AI review. */
    private function bySize(?\Illuminate\Support\Carbon $from)
    {
        $usage = $this->usageByApplication($from);

        return DB::table('test_mode_applications as t')
            ->joinSub($usage, 'u', 'u.application_id', '=', 't.application_id')
            ->selectRaw('t.profile, count(*) as applications, avg(t.files_count) as files, avg(t.pages_count) as pages, avg(t.text_chars) as chars,
                avg(u.input_tokens) as input_tokens, avg(u.output_tokens) as output_tokens, avg(u.cost) as cost, min(u.cost) as min_cost, max(u.cost) as max_cost, avg(u.runs) as runs')
            ->groupBy('t.profile')
            ->orderByRaw("case t.profile when 'small' then 1 when 'medium' then 2 else 3 end")
            ->get();
    }

    /** One row per application with AI usage: its size, files and the AI cost. */
    private function applications(?\Illuminate\Support\Carbon $from, string $only)
    {
        $usage = $this->usageByApplication($from);
        $query = DB::table('program_applications as a')
            ->joinSub($usage, 'u', 'u.application_id', '=', 'a.id')
            ->leftJoin('test_mode_applications as t', 't.application_id', '=', 'a.id')
            ->leftJoin('programs as p', 'p.id', '=', 'a.program_id')
            ->select('a.id', 'a.startup_name', 'a.program_id', 'p.program_title', 't.profile', 't.files_count', 't.pages_count', 't.text_chars',
                'u.runs', 'u.input_tokens', 'u.output_tokens', 'u.cost', 'u.last_at', 'u.failed')
            // Files of a hand-made application: answer files and required documents
            ->selectRaw('(select count(*) from application_round_responses r where r.application_id = a.id and r.file_path is not null) + (select count(*) from round_required_documents d where d.application_id = a.id) as files_found')
            ->orderByDesc('u.last_at');
        if ($only === 'generated') $query->whereNotNull('t.id');

        return $query;
    }

    private function usageByApplication(?\Illuminate\Support\Carbon $from)
    {
        return DB::table('ai_usage_logs')
            ->whereNotNull('application_id')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->groupBy('application_id')
            ->selectRaw("application_id, count(*) as runs, sum(coalesce(input_tokens, 0)) as input_tokens, sum(coalesce(output_tokens, 0)) as output_tokens,
                sum(coalesce(total_cost, 0)) as cost, max(created_at) as last_at, sum(case when status in ('error', 'failed') then 1 else 0 end) as failed");
    }

    private function csv($rows)
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['application_id', 'business', 'program', 'size', 'files', 'pages', 'text_chars', 'ai_calls', 'input_tokens', 'output_tokens', 'cost_usd', 'last_call']);
        foreach ($rows as $r) {
            fputcsv($out, [$r->id, $this->cell($r->startup_name), $this->cell($r->program_title), $r->profile ?? 'by hand', $r->files_count ?? $r->files_found,
                $r->pages_count, $r->text_chars, $r->runs, $r->input_tokens, $r->output_tokens, number_format((float) $r->cost, 6, '.', ''), $r->last_at]);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="test-mode-ai-cost.csv"']);
    }

    /** Text a spreadsheet would run as a formula is kept as text. */
    private function cell(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
