<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\Auth\User;
use App\Http\Resources\User\UserResource;

use App\Models\EmailVerificationCode;
use App\Service\Account\DeviceVerificationService;
use App\Service\Account\RegisterService;
use App\Service\Account\SignInGate;
use App\Service\Account\SignInHandoff;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailBrand;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Mail;

class AuthController extends Controller
{
    public function sendEmailVerification(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'first_name' => 'sometimes|nullable|string|max:255',
            'last_name' => 'sometimes|nullable|string|max:255',
            'dob' => 'sometimes|nullable|date',
            'gender' => 'sometimes|nullable|in:Male,Female,Other',
        ]);

        $email = $request->email;

        // The business registration form sends profile details with the OTP request.
        // DOB and gender must match, and either name matching is enough to flag a possible duplicate.
        if ($request->filled(['first_name', 'last_name', 'dob', 'gender'])) {
            $dobInput = $request->input('dob');
            $dob = preg_match('/^\d{2}-\d{2}-\d{4}$/', $dobInput)
                ? \Carbon\Carbon::createFromFormat('!d-m-Y', $dobInput)
                : \Carbon\Carbon::parse($dobInput);
            $dobFormats = array_unique([
                $dob->format('Y-m-d'),
                $dob->format('d-m-Y'),
                $dob->format('m-d-Y'),
            ]);

            $similarUser = User::query()
                ->whereRaw('LOWER(TRIM(gender)) = ?', [strtolower(trim($request->input('gender')))])
                ->whereIn('dob', $dobFormats)
                ->where(function ($query) use ($request) {
                    $query->whereRaw('LOWER(TRIM(first_name)) = ?', [strtolower(trim($request->input('first_name')))])
                        ->orWhereRaw('LOWER(TRIM(last_name)) = ?', [strtolower(trim($request->input('last_name')))]);
                })
                ->orderByDesc('id')
                ->first();

            if ($similarUser) {
                return response()->json([
                    'success' => false,
                    'message' => 'Similar user found',
                    'user' => $similarUser->only(['id', 'email', 'first_name', 'last_name', 'gender', 'dob']),
                ], 200);
            }
        }

        $code = random_int(1000, 9999);

        // Remove previous unused codes
        EmailVerificationCode::where('email', $email)
            ->whereNull('verified_at')->delete();

        // Save hashed code
        $record = EmailVerificationCode::create([
            'email' => $email,
            'code' => Hash::make($code),
            'expires_at' => now()->addMinutes(10),
        ]);

        // Send email
        // Code in the subject + a plain-text part is what lets Gmail offer its "Copy code" chip
        Mail::send(['html' => 'verify_mail', 'text' => 'verify_mail_text'], ['code' => $code, 'brand' => EmailBrand::forEmail($email)], function ($msg) use ($email, $code) {
            $msg->to($email)->subject("{$code} – your Tujitume verification code");
        });

        return response()->json([
            'success' => true,
            'message' => 'Verification code sent'
        ], 200);
    }

    public function verifyEmailCode(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'code' => 'required'
        ]);

        $record = EmailVerificationCode::where('email', $request->email)
            ->whereNull('verified_at')->latest()->first();

        if (!$record) {
            return response()->json(['verified' => false, 'error' => 'No verification request found'], 404);
        }

        // Check expiry
        if (now()->greaterThan($record->expires_at)) {
            return response()->json(['verified' => false, 'error' => 'Code expired'], 422);
        }

        if ($record->attempts >= 5) {
            return response()->json(['verified' => false, 'error' => 'Too many attempts'], 429);
        }

        // Check code
        if (!Hash::check($request->code, $record->code)) {
            $record->increment('attempts');
            return response()->json(['verified' => false, 'error' => 'Invalid code'], 422);
        }

        // Mark verified
        $record->update([ 'verified_at' => now() ]);

        return response()->json([
            'verified' => true,
            'message' => 'Email verified successfully',
            // Lets this address set a new password in the next few minutes (Forgot password, Settings › Security)
            'reset_token' => \App\Service\Account\PasswordResetToken::issue($record->email),
        ], 200);
    }


    public function login(LoginRequest $request)
    {
        if(!$request->browserLoginCheck)
        return response([
                'error' => '401! Unauthorized.',
            ],401);

        $data = $request->validated();

        if(!Auth::attempt($data)){
            $user = User::where('email', $data['email'])->first();

            $msg = $user ? 'Incorrect password.' : 'No account found with this email.';

            // Invited by an organization but never set a password: point them to the invitation, not "incorrect password"
            if ($user && empty($user->getAttributes()['password'] ?? null) && ($user->invited_at || $user->organization_id)) {
                $msg = 'Your account is not set up yet. Open the invitation email and use its link to accept the invitation and choose a password.';
            } elseif ($user && empty($user->getAttributes()['password'] ?? null)) {
                // An applicant brought in by a program import: the account exists, it only needs a password
                $msg = 'Your account has no password yet. Use "Forgot password" with this email to set one.';
            }

            return response([
                'message' => $msg, 'auth' => Auth::check()
            ], 200);
        }

        $user = Auth::user();

        // Deactivated team members, closed or ended demos, request-only accounts, and people outside the workspace
        // they are signing in through get a message instead of a session (the same rules for every way in)
        if ($refusal = SignInGate::refusal($user, $request->input('workspace'))) {
            Auth::logout();

            return response($refusal, 200);
        }

        // D e v i c e   V e r i f i c a t i o n
        $testingNow = false;

        if($testingNow){
            $deviceService = new DeviceVerificationService();
            $verification = $deviceService->createVerification($user, $request);
        }

        // Every account gets the same session rules: no long-lived tokens (see sanctum.idle_timeout)
        $token = $user->createToken('main')->plainTextToken;

        // The organization's audit log shows "Owen Smith signed in" (organization members only)
        \App\Service\Organization\OrganizationAudit::session($user, 'signed_in');

        return response()->json([
            'user' => new UserResource($user),
            'token' => $token,
            'auth' => Auth::check()
        ]);

    }

    public function verifyDevice(Request $request, DeviceVerificationService $deviceService)
    {
        $verify = $deviceService->verify($request);
        return $verify;
    }

    public function register(RegisterRequest $request, RegisterService $regService )
    {
        $request->validate([
            'user_type_id' => ['required', 'integer', 'in:1,2,3,4,5'],
        ]);

        if(isset($request->user_type_id) && $request->user_type_id == 1)
        {
            //$data = $request->all();
            $data = $request->validate([
                //Required Fields
                'first_name' => ['required', 'string', 'max:255'],
                'last_name' => ['required', 'string', 'max:255'],
                'gender' => ['required', 'in:Male,Female,Other'],
                'dob' => ['required', 'date'],
                'email' => ['required', 'email', 'max:255'],
                'password' => ['required', 'string', 'min:8'],
                'id_passport' => [
                    'required',
                    'file',
                    'mimes:pdf,docx,jpg,jpeg,png,gif,webp',
                    'mimetypes:image/*,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'max:2048',
                ],
                'pin' => [
                    'required',
                    'file',
                    'mimes:pdf,docx,jpg,jpeg,png,gif,webp',
                    'mimetypes:image/*,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'max:2048',
                ],
                // Arrays (casted in model)
                'inv_range' => ['required', 'array'],
                'turnover_range' => ['required', 'array'],
                'interested_cats' => ['required', 'array'],
                'stage' => ['required', 'array'],
                'social_impact_areas' => ['nullable', 'array', 'max:500'],
                'regions_focus' => ['required', 'array'],
                'id_no' => ['nullable', 'string', 'max:255'],
                'tax_pin' => ['nullable', 'string', 'max:255'],
                //Required Fields

                // Misc
                'mname' => ['nullable', 'string', 'max:255'],
                'user_type_id' => ['required', 'integer', 'in:1,2,3,4,5'],
                //'user_type_id' => ['nullable', 'integer'],
                'website' => ['nullable', 'url', 'max:255'],
                'phone' => ['nullable', 'string', 'max:50'],
                'past_investment' => ['nullable', 'string', 'max:1000'],
            ]);

            $register = $regService->investorRegister($data);
            return $register;
        }

        // G R A N T
        if(isset($request->user_type_id) && $request->user_type_id == 4)
        {

            if ($request->has('role_id')) {
                $data = $request->validate([
                    'role_id' => ['required', 'nullable', 'integer'], // optional, integer
                    'email' => ['required', 'email', 'max:255'],
                    'first_name' => ['required', 'string', 'max:255'],
                    'user_type_id' => ['required', 'integer', 'in:1,2,3,4,5'],
                    'organization_id' => ['required', 'integer', 'exists:organizations,id'],
                ]);
                $register = $regService->programRoleUserRegister($data);
                return $register;
            }

            $data = $request->validate([
                //Required Fields
                'first_name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'password' => ['required', 'string', 'min:8'],
                // Arrays (casted in model)
                'interested_cats' => ['required', 'array'],
                'stage' => ['required', 'array'],
                'social_impact_areas' => ['nullable', 'array', 'max:500'],
                'regions' => ['required', 'array'],
                'org_type' => ['required', 'string', 'max:255'],
                //Required Fields

                // Misc
                'user_type_id' => ['required', 'integer', 'in:1,2,3,4,5'],
                'website' => ['nullable', 'url', 'max:255'],
                'phone' => ['nullable', 'string', 'max:50'],
                'mission' => ['nullable', 'string', 'max:1000'],
                'document' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:2048'],
                //For adding role based users
                'role_id' => ['nullable', 'integer'], // optional, integer
                'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            ]);
            $register = $regService->programRegister($data);
            return $register;
        }

        // C A P I T A L
        if(isset($request->user_type_id) && $request->user_type_id == 3)
        {
            if ($request->has('role_id')) {
                $data = $request->validate([
                    'role_id' => ['required', 'nullable', 'integer'], // optional, integer
                    'email' => ['required', 'email', 'max:255'],
                    'first_name' => ['required', 'string', 'max:255'],
                    'user_type_id' => ['required', 'integer', 'in:1,2,3,4,5'],
                    'capital_owner_id' => ['required', 'integer'],
                ]);
                $register = $regService->capitalRoleUserRegister($data);
                return $register;
            }

            $data = $request->validate([
                //Required Fields
                'first_name' => ['required', 'string', 'max:255'],
                //'last_name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'password' => ['required', 'string', 'min:8'],
                // Arrays (casted in model)
                'inv_range' => ['required', 'array'],
                'turnover_range' => ['required', 'array'],
                'interested_cats' => ['required', 'array'],
                'stage' => ['required', 'array'],
                'social_impact_areas' => ['nullable', 'array', 'max:500'],
                'regions_focus' => ['required', 'array'],
                'org_type' => ['required', 'string', 'max:255'],
                'eng_prefer' => ['required', 'array'],
                //Required Fields

                // Misc
                'user_type_id' => ['required', 'integer', 'in:1,2,3,4,5'],
                'website' => ['nullable', 'url', 'max:255'],
                'phone' => ['nullable', 'string', 'max:50'],
                //For adding role based users
                'role_id' => ['nullable', 'integer'], // optional, integer
                'capital_owner_id' => ['nullable', 'integer'],
            ]);

            $register = $regService->invCapitalRegister($data);
            return $register;
        }


        //Regular User (Type 4 & 5) Register
        $data = $request->validate([
            //Required Fields
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'gender' => ['required', 'in:Male,Female,Other'],
            'dob' => ['required', 'date'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8'],
            'user_type_id' => ['required', 'integer', 'in:1,2,3,4,5'],
            //'user_type_id' => ['required', 'integer', 'in:1,2,3,4,5'],
            //Required Fields
            'mname' => ['nullable', 'string', 'max:255'],

            'supplier_type' => [
                'nullable',
                'string',
                Rule::in([
                    'material_goods', 'business_service', 'labor',
                ]),
            ]
        ]);

        $userExists = User::where('email', $data['email'])->first();
        if($userExists)
        {
            return response()->json([ 'message' => 'Email already exists.'], 400);
        }

        $user = User::create([
            'first_name' => $data['first_name'],
            'mname' => $request->mname,
            'last_name' => $data['last_name'],
            'user_type_id' => $request->user_type_id,
            'email' => $data['email'],
            'gender' => $request->gender,
            'dob' => $request->dob,
            'password' => bcrypt($data['password']),
            'supplier_type' => $data['supplier_type'],
        ]);

        $token = $user->createToken('main')->plainTextToken;

        return response()->json([
            'user' => $user,
            'token' => $token,
            'auth' => Auth::check()
        ]);
    }


    public function logout(Request $request)
    {
        // Public route (no auth middleware), so the token is read with the sanctum guard itself; an expired or revoked one
        // still counts as logged out
        $token = $request->user('sanctum')?->currentAccessToken();

        // The same sign-in on the other site (tujitume.com / business.tujitume.com) ends too
        if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
            if ($token->tokenable instanceof \App\Models\Auth\User) {
                \App\Service\Organization\OrganizationAudit::session($token->tokenable, 'signed_out');
            }
            SignInHandoff::endFamily($token);
        }

        return response('',204);
    }

    /** A one-time code for the same sign-in on the other site (tujitume.com <-> business.tujitume.com) */
    public function handoff(Request $request, SignInHandoff $handoff)
    {
        $token = $request->user()->currentAccessToken();
        $code = $token instanceof \Laravel\Sanctum\PersonalAccessToken ? $handoff->issue($token) : null;
        if (! $code) {
            return response()->json(['message' => 'This sign-in cannot be shared with the other site.'], 403);
        }

        return response()->json(['code' => $code, 'expires_in' => SignInHandoff::CODE_SECONDS]);
    }

    /** The other site trades the code for its own session, under the same sign-in rules as the password */
    public function redeemHandoff(Request $request, SignInHandoff $handoff)
    {
        $grant = $handoff->redeem($request->input('code'));
        if (! $grant) {
            return response()->json(['message' => 'This sign-in link has expired or was already used.', 'auth' => false], 403);
        }
        if ($refusal = SignInGate::refusal($grant['user'])) {
            return response($refusal, 200);
        }

        return response()->json([
            'user' => new UserResource($grant['user']),
            'token' => $handoff->sessionFor($grant['user'], $grant['family']),
            'auth' => true,
        ]);
    }


    # D e v i c e   V e r i f i c a t i o n

    /** Settings > Security > Log out of all devices: every sign-in of this account ends, this one included */
    public function logoutAll(Request $request)
    {
        $count = $request->user()->tokens()->delete();

        return response()->json(['success' => true, 'message' => 'Logged out from all devices', 'data' => ['signed_out' => $count]], 200);
    }

    // H E L P E R S


}
