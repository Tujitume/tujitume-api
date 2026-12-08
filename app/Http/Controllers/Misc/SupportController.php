<?php

namespace App\Http\Controllers\Misc;


use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Models\Business\Listing;
use App\Models\DemoRequest;
use App\Models\Misc\Prospects;
use App\Service\Account\MarketingSubscription;
use App\Models\Misc\Reports;
use App\Models\Services\Services;
use App\Service\Misc\ErrorLogService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class SupportController extends Controller
{
    public function newsletterSubscribe(string $email)
    {
        return response()->json(['message' => 'Use the marketing subscription form and its separate consent choice.'], 410);
    }

    public function subscribeMarketing(Request $request, MarketingSubscription $marketing)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'accept_marketing' => ['required', 'accepted'], 'consent_locale' => ['nullable', 'in:en,sw']]);
        $token = $marketing->recordOptIn($data['email'], $data['consent_locale'] ?? 'en', auth('sanctum')->id());
        $marketing->sendConfirmation($data['email'], $token);

        return response()->json(['message' => 'Check your email to confirm your subscription. The email also has an unsubscribe link.'], 201);
    }

    public function showMarketingConfirmation(string $token)
    {
        return view('marketing.confirm', ['token' => $token]);
    }

    public function confirmMarketing(string $token, MarketingSubscription $marketing)
    {
        if (! $marketing->confirm($token)) {
            return response('This confirmation link has expired or was already withdrawn.', 410);
        }

        return response('Your Tujitume email subscription is confirmed.', 200);
    }

    public function showMarketingUnsubscribe(string $token)
    {
        return view('marketing.unsubscribe', ['token' => $token]);
    }

    public function unsubscribeMarketing(string $token, MarketingSubscription $marketing)
    {
        if (! $marketing->withdraw($token)) {
            return response('This unsubscribe link has expired or was already used.', 410);
        }

        return response('You have unsubscribed from Tujitume news and promotional emails.', 200);
    }

    public function reportListing(Request $request)
    {
        $uploadedFiles = [];

        DB::beginTransaction();
        try {
            $validated = $request->validate([
                'listing_id' => 'required|integer',
                'type'       => 'required|in:1,2',
                'category'   => 'required|string|max:255',
                'details'    => 'required|string|max:2000',
                'document'   => 'nullable|file|mimes:pdf,docx|max:5120',
            ]);

            $listing = $validated['type'] == 1
                ? Listing::findOrFail($validated['listing_id'])
                : Services::findOrFail($validated['listing_id']);

            $user = Auth::user();

            $report = Reports::create([
                'user_id'      => $user->id,
                'listing_id'   => $validated['listing_id'],
                'listing_name' => $listing->name,
                'owner_id'     => $listing->user_id,
                'type'         => $validated['type'],
                'category'     => $validated['category'],
                'details'      => $validated['details'],
                'document'     => null,
            ]);

            if ($request->hasFile('document')) {
                $path            = $this->fileUpload->saveFile($request->file('document'), 'files/reports/' . $report->id);
                $uploadedFiles[] = $path;
                $report->update(['document' => $path]);
            }

            DB::commit();

            $this->emailService->send(
                'Report Submitted',
                'report_mail',
                ['listing_name' => $listing->name, 'category' => $validated['category'], 'id' => $report->id],
                $user->email,
            );

            return response()->json(['status' => 200, 'message' => 'Report submitted successfully.'], 200);

        } catch (Exception $e) {
            DB::rollBack();
            foreach ($uploadedFiles as $file) {
                if ($file && file_exists(public_path($file))) unlink(public_path($file));
            }
            ErrorLogService::report($e, ['input' => $request->except(['password', 'token'])]);
            return response()->json([
                'message' => 'Something went wrong, please try again later.'
            ], 500);
        }
    }

    // The landing-page request form is handled by DemoRequestController::store.
}
