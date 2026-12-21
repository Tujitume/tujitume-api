<?php

namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\Auth\User;
use App\Models\Business\AcceptedBids;
use App\Models\Business\BusinessBids;
use App\Models\Business\Listing;
use App\Models\Capital\CapitalProfile;
use App\Models\Communication\Messages;
use App\Models\Finance\BalanceLog;
use App\Models\Services\ServiceMessages;
use App\Models\Services\Services;
use App\Models\Shared\ErrorLog;

use App\Models\Capital\CapitalOffer;
use App\Models\Finance\Transactions;
use App\Models\Kyc\KycDocument;
use App\Models\Kyc\KycVerification;
use App\Models\Programs\Program;
use App\Models\Milestones\Dispute;
use App\Models\Misc\Event;
use App\Models\Misc\Prospects;
use App\Models\Misc\Reports;
use App\Models\Services\ServiceBooking;
use App\Service\Account\AccountDeletionEligibilityService;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\BulkEmailService;
use App\Service\Notification\EmailLink;
use DB;
use Hash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Mail;
use Response;
use stdClass;

class AdminController extends Controller
{
    // ==================== Login / Logout ====================
    public function login()
    {
        if (Auth::guard('admin')->check()) {
            return redirect()->route('admin.dashboard');
        }
        return view('admin.login');
    }

    public function adminLogin(Request $request)
    {
        try {
            $credentials = $request->validate([
                'email' => 'required|email',
                'password' => 'required|string',
            ]);

            if (Auth::guard('admin')->attempt($credentials)) {
                $request->session()->regenerate();
                return redirect()->route('admin.dashboard');
            }

            return redirect()->back()->with('auth_failed', 'Invalid credentials!');
        } catch (\Exception $e) {
            Session::put('auth_failed', $e->getMessage());
            return redirect()->back();
        }
    }

    public function logout(Request $request)
    {
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('admin.login');
    }

    // ==================== Dashboard ====================
    public function index()
    {
        $artists = User::all();
        $users = [];
        return view('admin.index_admin', compact('artists', 'users'));
    }

    // ==================== Users ====================
    public function users()
    {
        $users = User::all();
        foreach ($users as $user) {
            $user->investedBusiness = DB::table('business_bids')
                ->where('investor_id', $user->id)
                ->join('listings', 'business_bids.business_id', '=', 'listings.id')
                ->select('business_bids.*', 'listings.name')
                ->get();

            $user->activeBusiness = DB::table('business_bids')
                ->where('owner_id', $user->id)
                ->join('listings', 'business_bids.business_id', '=', 'listings.id')
                ->groupBy('business_bids.business_id')
                ->select('business_bids.*', 'listings.name', 'listings.investment_needed', 'listings.category')
                ->get();

            $user->bookedServices = DB::table('service_bookings')
                ->where('booker_id', $user->id)
                ->join('services', 'service_bookings.service_id', '=', 'services.id')
                ->select('service_bookings.*', 'services.name', 'services.price')
                ->get();
        }

        return view('admin.users', compact('users'));
    }

    // ==================== KYC review ====================
    public function kycIndex(Request $request)
    {
        $status = $request->query('status', 'submitted');
        abort_unless(in_array($status, ['submitted', 'verified', 'all'], true), 404);

        $query = KycVerification::query()
            ->with([
                'user',
                'organization',
                'entrepreneurDetails',
                'serviceProviderDetails',
                'organizationDetails',
                'people.documents',
                'documents',
            ])
            ->withCount(['documents', 'people'])
            ->whereIn('status', ['submitted', 'verified']);

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $kycVerifications = $query
            ->orderByDesc($status === 'verified' ? 'reviewed_at' : 'submitted_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $counts = KycVerification::query()
            ->whereIn('status', ['submitted', 'verified'])
            ->selectRaw("SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END) as submitted")
            ->selectRaw("SUM(CASE WHEN status = 'verified' THEN 1 ELSE 0 END) as verified")
            ->first();

        return view('admin.kyc.index', compact('kycVerifications', 'status', 'counts'));
    }

    public function verifyKyc(KycVerification $kyc)
    {
        if ($kyc->status !== 'submitted') {
            return back()->with('error', 'Only submitted KYC records can be verified.');
        }

        $user = $kyc->user;

        $kyc->update([
            'status' => 'verified',
            'reviewed_at' => now(),
            'rejection_reason' => null,
        ]);

        if ($user) {
            $this->notification->create(
                $user->id,
                null,
                'Your KYC verification was successful. You can now continue using your verified account.',
                'dashboard',
                'kyc'
            );
        }

        if ($user?->email) {
            $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''))
                ?: ($user->display_name ?: 'there');

            // What verification unlocks, and where to go next, depends on who was verified
            [$intro, $next, $linkKey, $linkLabel] = match (true) {
                (int) $user->user_type_id === 2 => [
                    'Your identity has been confirmed.',
                    'You can now invest in businesses on Tujitume. Your business matches show the ones that fit what you look for.',
                    'dashboard.investor.suggestionListing', 'View Business Matches',
                ],
                default => match ($kyc->verification_type) {
                'entrepreneur' => [
                    'Your identity has been confirmed.',
                    'The next step is to list your first business on Tujitume, so it is ready when you want to apply for funding.',
                    'dashboard.entrepreneur.myBusinesses.create', 'List Your First Business',
                ],
                'service_provider' => [
                    'Your identity has been confirmed.',
                    'You can now list your services and start receiving bookings and program work.',
                    'overview/account', 'Open My Account',
                ],
                default => [
                    'Your organization has been verified.',
                    'You can now publish programs and fund applicants on Tujitume.',
                    'dashboard.programOrg.programsDiscover', 'View My Programs',
                ],
                },
            };

            $details = match ($kyc->verification_type) {
                'entrepreneur' => $kyc->entrepreneurDetails,
                'service_provider' => $kyc->serviceProviderDetails,
                default => $kyc->organizationDetails,
            };

            $this->emailService->send(
                'You are verified on Tujitume',
                'kyc.verified',
                [
                    'name' => $name,
                    'legalName' => $details?->legal_name ?: $name,
                    'verificationType' => (int) $user->user_type_id === 2 ? 'Investor' : ucfirst(str_replace('_', ' ', $kyc->verification_type)),
                    'verifiedAt' => now()->format('j M Y'),
                    'intro' => $intro,
                    'next' => $next,
                    'action_url' => EmailLink::url($linkKey, $user),
                    'action_label' => $linkLabel,
                ],
                $user->email
            );
        }

        return back()->with('success', 'KYC record marked as verified.');
    }

    public function rejectKyc(Request $request, KycVerification $kyc)
    {
        if ($kyc->status !== 'submitted') {
            return back()->with('error', 'Only submitted KYC records can be rejected.');
        }

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:2000'],
        ]);

        $kyc->update([
            'status' => 'rejected',
            'reviewed_at' => now(),
            'rejection_reason' => $validated['rejection_reason'],
        ]);

        // The person is told why, in the app and by email, with a link back to their own form to fix it and resubmit
        $user = $kyc->user;
        if ($user) {
            $link = \App\Services\Kyc\KycService::formLink($user);
            $this->notification->create(
                $user->id,
                null,
                'Your verification needs changes: '.$validated['rejection_reason'],
                $link,
                'kyc'
            );

            if ($user->email) {
                $name = trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: 'there');
                $this->emailService->send(
                    'Your Tujitume verification needs changes',
                    'kyc.rejected',
                    [
                        'name' => $name,
                        'reason' => $validated['rejection_reason'],
                        'action_url' => \App\Service\Notification\EmailLink::url($link, $user),
                        'action_label' => 'Update My Verification',
                    ],
                    $user->email
                );
            }
        }

        return back()->with('success', 'KYC record rejected and the reason saved.');
    }

    public function downloadKycDocument(KycDocument $document)
    {
        $disk = Storage::disk($document->disk);
        abort_unless($disk->exists($document->path), 404, 'KYC document not found.');

        return $disk->download($document->path, $document->original_filename, [
            'Content-Type' => $document->mime_type,
        ]);
    }

    public function listings_active()
    {
        $acceptedBids = AcceptedBids::groupBy('business_id')->latest()->get();

        $businesses = new stdClass; $i=0;$j=0;
        foreach($acceptedBids as $aBid){
            $row = DB::table('listings')
                ->where('listings.id',$aBid->business_id)
                ->join('users', 'listings.user_id', '=', 'users.id')
                ->select('listings.*', 'users.*')
                ->get();
            // ->join('milestones', 'listings.id', '=', 'milestones.listings_id')

            if(isset($row[0])){
//                $investors = $acceptedBids->groupBy('investor_id')
//                    ->where('business_id',$aBid->business_id)->unique()->count();
//                $row->count =$investors;
                $businesses->$i = $row;
                $i++;
                $j++;
            }
        }
        $count = $j;
        //return $businesses;

        return view('admin.listings_active',compact('businesses','count'));
    }


    public function services_active()
    {
        $acceptedBids = ServiceBooking::groupBy('service_id')->latest()->get();

        $businesses = new stdClass; $i=0;$j=0;
        foreach($acceptedBids as $booking){
            $row = DB::table('services')
                ->where('services.id',$booking->service_id)
                ->join('users', 'services.user_id', '=', 'users.id')
                ->select('services.*', 'users.*')
                ->get();


            //return $row[0];
            if(isset($row[0])){
                $businesses->$i = $row;$i++;
                $j++;
            }

        }
        $count = $j;
        //return $count;
        //return $businesses;

        return view('admin.services_active',compact('businesses', 'count'));
    }


    public function deleteUser(Request $request, $id)
    {
        $user = User::with('balance')->find($id);
        if (! $user) {
            return $this->deleteUserResult($request, 'This user no longer exists.', 404);
        }
        $type = $user->user_type_id;

//        if($id != Auth::id()){
//            return response(['message' => 'Unauthorized.'],401);
//        }

        if($user->balance?->balance > 0){
            return $this->deleteUserResult($request, 'Account deletion not allowed. Account has available balance.', 400);
        }

        //deletion eligibility checks
        $checker = new AccountDeletionEligibilityService($user);

        if( !$checker->isDeletable() ){
            return $this->deleteUserResult($request, 'Account deletion is not allowed', 400, $checker->preventingReason());
        }

        \Illuminate\Support\Facades\DB::beginTransaction();
        try{

            //Balance logs
            BalanceLog::where('changed_by', $user->id)->delete();

            if($type == 1){
                // Delete all investor files & active investment
                BusinessBids::where('investor_id', $id)->delete();
                AcceptedBids::where('investor_id', $id)->delete();

                ServiceBooking::where('booker_id', $id)->delete();
                ServiceMessages::where('to_id', $id)->orWhere('from_id', $id)->delete();

                if ($user->id_passport) {
                    $filePath = public_path($user->id_passport);
                    if (file_exists($filePath)) {
                        unlink($filePath);
                    }
                }

                if ($user->pin) {
                    $filePath = public_path($user->pin);
                    if (file_exists($filePath)) {
                        unlink($filePath);
                    }
                }

            }
            else if($type == 4){
                // Delete program resources owned by the organization account.

                $programs = Program::where('user_id', $id)->get();
                foreach ($programs as $program) {
                    $program->delete();
                }

                ServiceBooking::where('booker_id', $id)->delete();
                ServiceMessages::where('to_id', $id)->orWhere('from_id', $id)->delete();
            }
            else if($type == 3){
                // Delete all Capital owner files & Capital profile
                $cap = CapitalProfile::where('user_id', $id)->first();
                if($cap && $cap->document){
                    $filePath = public_path($cap->document);
                    if (file_exists($filePath)) {
                        unlink($filePath);
                    }
                }
                $cap?->delete();
                $capitals = CapitalOffer::where('user_id', $id)->get();
                foreach ($capitals as $capital) {
                    $filePath = public_path($capital->offer_brief_pdf);
                    if (file_exists($filePath)) {
                        unlink($filePath);
                    }
                    $capital->delete();
                }

                ServiceBooking::where('booker_id', $id)->delete();
                ServiceMessages::where('to_id', $id)->orWhere('from_id', $id)->delete();
            }
            else if($type == 4 || $type == 5){
                //Delete Business owner documents
                ServiceBooking::where('booker_id', $id)->delete();
                ServiceMessages::where('to_id', $id)->orWhere('from_id', $id)->delete();
                Messages::where('to_id', $id)->orWhere('from_id', $id)->delete();

                $listings = Listing::where('user_id', $id)->get();
                $services = Services::where('user_id', $id)->get();
                foreach ($listings as $listing) {
                    $pin = public_path($listing->pin);
                    $identification = public_path($listing->identification);
                    $document = public_path($listing->document);
                    $video = public_path($listing->video);

                    if (file_exists($pin)) { unlink($pin); }
                    if (file_exists($video)) { unlink($video); }
                    if (file_exists($document)) { unlink($document); }
                    if (file_exists($identification)) { unlink($identification); }

                    $listing->delete();
                }
                BusinessBids::where('owner_id', $id)->delete();
                AcceptedBids::where('owner_id', $id)
                    ->whereNotIn('status', ['Confirmed', 'awaiting_payment', 'under_verification'])
                    ->delete();

                foreach ($services as $service) {
                    $pin = public_path($service->pin);
                    $identification = public_path($service->identification);
                    $document = public_path($service->document);
                    $video = public_path($service->video);

                    if (file_exists($pin)) { unlink($pin); }
                    if (file_exists($video)) { unlink($video); }
                    if (file_exists($document)) { unlink($document); }
                    if (file_exists($identification)) { unlink($identification); }

                    $service->delete();
                }
                ServiceBooking::where('service_owner_id', $id)->delete();
            }

            User::where('id',$id)->delete();
            DB::commit();
            return $this->deleteUserResult($request, 'Account removed. All documents deleted.', 200);
        }
        catch (\Throwable $e) {
            DB::rollBack();

            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            return $this->deleteUserResult($request, 'Something went wrong, please try again later.', 500);
        }
    }

    /** The admin Users page gets a redirect with a message; a JSON caller gets the same message as JSON. */
    private function deleteUserResult(Request $request, string $message, int $status, array $reasons = [])
    {
        if ($request->expectsJson()) {
            return response()->json($reasons ? ['message' => $message, 'reasons' => $reasons] : ['message' => $message], $status);
        }
        $why = implode(' ', array_filter(array_map(fn ($r) => is_array($r) ? ($r['message'] ?? null) : $r, $reasons)));

        return redirect()->route('users')->with($status === 200 ? 'success' : 'error', $why ? "$message: $why" : $message);
    }

    // ==================== Disputes ====================
    public function disputes()
    {
        $disputes = Dispute::latest()->get();
        foreach ($disputes as $disp) {
             $opened_by = User::select('first_name', 'last_name', 'email')->find($disp->user_id);
             if($opened_by){
                $disp->user = $opened_by;
             }
        }
        return view('admin.disputes', compact('disputes'));
    }

    public function removeDispute(Dispute $dispute)
    {
        try {
            $dispute->delete();
            return back()->with('success', "Deleted!");
        } catch (\Exception $e) {
            return back()->with('error', 'Something went wrong, please try again later.');
        }
    }

    // ==================== Events ====================
    public function events()
    {
        $events = Event::latest()->get();
        return view('admin.events.index', compact('events'));
    }

    public function toggleEvent(Event $event)
    {
        try {
            $event->update(['active' => !$event->active]);
            return back()->with('success', "Event Updated.");
        } catch (\Exception $e) {
            return back()->with('error', 'Something went wrong, please try again later.');
        }
    }

    public function milestones()
    {
        return view('admin.milestones.index');
    }

    // ==================== Transactions ====================
    public function transactions()
    {
        $transactions = Transactions::with('user')->latest()->paginate(15);
        return view('admin.transactions', compact('transactions'));
    }

    // ==================== Programs / Capitals / Prospects ====================
    public function programs()
    {
        $programs = Program::latest()->get();
        return view('admin.program.index', compact('programs'));
    }

    public function capitals()
    {
        $capitals = CapitalOffer::latest()->get();
        return view('admin.capital.index', compact('capitals'));
    }

    public function prospects()
    {
        $prospects = Prospects::whereNotNull('consent_at')->whereNotNull('confirmed_at')->whereNull('withdrawn_at')->latest()->get();
        return view('admin.prospects', compact('prospects'));
    }

    // ==================== Reports ====================
    public function reports()
    {
        $reports = DB::table('reports')
            ->select('*', DB::raw('count(*) as total'))
            ->groupBy('listing_id')
            ->orderBy('total', 'DESC')
            ->get();
        return view('admin.reports', compact('reports'));
    }

    public function otherReports(Reports $report)
    {
        try {
            $reports = Reports::where('listing_id', $report->listing_id)->get();
            return response()->json(['reports' => $reports, 'status' => 200]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    public function reportDownload(Reports $report)
    {
        try {
            $file = $report->document;
            if (!$file || !file_exists(public_path($file))) {
                return response('404');
            }
            return response()->download(public_path($file));
        } catch (\Exception $e) {
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    // ==================== Password Reset ====================
    public function forgot($remail)
    {
        return view('admin.forgot_password', compact('remail'));
    }

    public function sendResetEmail(Request $request)
    {
        try {
            $validated = $request->validate(['email' => 'required|email']);
            $info = ['Name' => 'Dele', 'email' => $validated['email']];
            Mail::send('admin.mail', $info, function ($msg) use ($validated) {
                $msg->to($validated['email']);
                $msg->subject('Test Mail');
            });
            return back()->with('success', 'Check your email');
        } catch (\Exception $e) {
            Session::put('exception', $e->getMessage());
            return back();
        }
    }

    public function reset(Request $request, $remail)
    {
        try {
            $validated = $request->validate([
                'password' => 'required|string|confirmed|min:6'
            ]);

            $passwordHash = Hash::make($validated['password']);
            $update = DB::table('admin')->where('email', $remail)->limit(1)->update(['password' => $passwordHash]);

            if ($update) {
                Session::put('reset', 'Password reset success!');
                return redirect()->route('admin.login');
            }

            return back()->with('wrong_pwd', 'Password reset failed, try again');
        } catch (\Exception $e) {
            Session::put('exception', $e->getMessage());
            return back();
        }
    }

    // ==================== Bulk Email ====================
    public function bulkEmails()
    {
        return view('admin.bulk_email_import');
    }

    public function bulkRegisterEmails(Request $request, BulkEmailService $bulkEmails)
    {
        $validated = $request->validate([
            'file' => 'required|file|mimes:csv,xlsx,txt,xls|max:10240',
            'subject' => 'nullable|string|max:255',
        ]);

        $subject = $validated['subject'] ?? 'Onboarding request to Tujitume';
        $view = 'admin.email_templates.bulk_register_request';

        $fileType = $request->file('file')->getClientOriginalExtension() === 'csv' ? 'csv' : 'excel';
        $result = $bulkEmails->extractEmails($request->file('file')->getRealPath(), $fileType);
        $validEmails = $result['valid_emails'];

        if (!empty($validEmails)) {
            $bulkEmails->send($subject, $view, [], $validEmails);
        }

        $message = count($validEmails) > 0
            ? count($validEmails) . " emails sent successfully."
            : "No valid emails found to send.";

        return back()->with(['success' => $message, 'importErrors' => $result['errors']]);
    }

    // ==================== Utilities ====================
    public function clean($string)
    {
        $string = str_replace(' ', '', $string);
        return preg_replace('/[^A-Za-z0-9\-]/', '', $string);
    }


    public function searchInAdmin(Request $request)
    {
        try {
            $searchText = trim($request->text);
            $users = User::where('first_name', 'like', "%{$searchText}%")
                ->orWhere('last_name', 'like', "%{$searchText}%")
                ->orWhere('email', 'like', "%{$searchText}%")
                ->orWhere('website', 'like', "%{$searchText}%")
                ->get();

            foreach ($users as $user) {
                $user->investedBusiness = DB::table('business_bids')
                    ->where('investor_id', $user->id)
                    ->join('listings', 'business_bids.business_id', '=', 'listings.id')
                    ->select('business_bids.*', 'listings.name')
                    ->get();

                $user->activeBusiness = DB::table('business_bids')
                    ->where('owner_id', $user->id)
                    ->join('listings', 'business_bids.business_id', '=', 'listings.id')
                    ->groupBy('business_bids.business_id')
                    ->select('business_bids.*', 'listings.name', 'listings.investment_needed', 'listings.category')
                    ->get();

                $user->bookedServices = DB::table('service_bookings')
                    ->where('booker_id', $user->id)
                    ->join('services', 'service_bookings.service_id', '=', 'services.id')
                    ->select('service_bookings.*', 'services.name', 'services.price')
                    ->get();
            }

            return view('admin.users', compact('users'));
        } catch (\Exception $e) {
            return back()->with('error', 'Something went wrong, please try again later.');
        }
    }

    // ==================== Error Logs ====================
    public function errorLogs(Request $request)
    {
        $query = ErrorLog::query()->latest();

        if ($request->search) {
            $query->where(function ($q) use ($request) {
                $q->where('message', 'LIKE', "%{$request->search}%")
                    ->orWhere('type', 'LIKE', "%{$request->search}%")
                    ->orWhere('file', 'LIKE', "%{$request->search}%");
            });
        }

        if ($request->type) {
            $query->where('type', $request->type);
        }

        $logs = $query->paginate(20);
        return view('admin.error_logs', compact('logs'));
    }
}
