<?php

namespace Tests\Flow\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Flow\Support\FlowClock;
use Tests\Flow\Support\LiprSimulator;
use Tests\Flow\Support\LiprStub;
use Tests\Flow\Support\MailRecorder;
use Tests\Flow\Support\Refs;

class FlowSimulatorController
{
    /** Commands the simulator route may run (state-changing scheduler work only). Not ai-reviews:work: it sleeps for real. */
    public const COMMANDS = [
        'update:program-status', 'ai-reviews:sweep', 'schedule:run', 'queue:work',
        'subscriptions:remind-ending', 'commercial:task', 'flow:tick', 'flow:verify',
    ];

    public function file(string $path)
    {
        $disk = Storage::disk('s3');
        abort_unless($disk->exists($path), 404);

        return response()->file($disk->path($path));
    }

    public function status()
    {
        return response()->json([
            'sandbox' => true,
            'now' => now()->toIso8601String(),
            'd0' => FlowClock::d0()->toIso8601String(),
            'clock' => FlowClock::state(),
            'lipr_stub' => ['url' => LiprStub::url(), 'healthy' => LiprStub::healthy(), 'requests' => LiprStub::count()],
            'mail_sent' => count(MailRecorder::all()),
            'refs' => count(Refs::all()),
        ]);
    }

    public function clock(Request $request)
    {
        $data = $request->validate([
            'set' => ['nullable', 'string'], 'advance' => ['nullable', 'string'], 'reset' => ['nullable', 'boolean'], 'frozen' => ['nullable', 'boolean'],
        ]);
        if ($data['reset'] ?? false) {
            FlowClock::reset();
        } elseif (! empty($data['set'])) {
            FlowClock::set($data['set'], (bool) ($data['frozen'] ?? false));
        } elseif (! empty($data['advance'])) {
            FlowClock::advance($data['advance'], array_key_exists('frozen', $data) ? (bool) $data['frozen'] : null);
        }

        return response()->json(['now' => (FlowClock::current() ?? now())->toIso8601String(), 'clock' => FlowClock::state()]);
    }

    public function liprRequests()
    {
        return response()->json(['requests' => LiprStub::requests(), 'outcomes' => LiprStub::outcomes()]);
    }

    public function liprCallback(Request $request)
    {
        $data = $request->validate([
            'reference' => ['nullable', 'string'], 'outcome' => ['required', 'in:success,failed,timeout'],
            'duplicate' => ['nullable', 'boolean'], 'path' => ['nullable', 'string'],
        ]);
        $target = ! empty($data['reference']) ? LiprStub::find($data['reference']) : LiprSimulator::latestPending($data['path'] ?? null);
        abort_unless($target, 404, 'No LIPR request found to answer.');
        $results = app(LiprSimulator::class)->respond($target, $data['outcome'], (bool) ($data['duplicate'] ?? false), 'http');

        return response()->json(['request' => $target, 'callbacks' => $results]);
    }

    public function mail()
    {
        return response()->json(['mail' => MailRecorder::all()]);
    }

    public function refs()
    {
        return response()->json(['refs' => Refs::all()]);
    }

    public function command(Request $request)
    {
        $data = $request->validate(['command' => ['required', 'string']]);
        $name = strtok($data['command'], ' ');
        abort_unless(in_array($name, self::COMMANDS, true), 422, 'Command not allowed in the sandbox: '.$name);
        $code = Artisan::call($data['command'] === 'queue:work' ? 'queue:work --stop-when-empty' : $data['command']);

        return response()->json(['command' => $data['command'], 'exit_code' => $code, 'output' => Artisan::output()]);
    }
}
