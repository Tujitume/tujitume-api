<?php

namespace App\Http\Controllers\Account;


use Exception;
use App\Http\Controllers\Controller;
use App\Http\Resources\User\UserResource;
use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Business\AcceptedBids;
use App\Models\Business\BusinessBids;
use App\Models\Business\Listing;
use App\Models\Capital\CapitalOffer;
use App\Models\Capital\CapitalProfile;
use App\Models\Communication\Messages;
use App\Models\Finance\BalanceLog;
use App\Models\Organizations\Organization;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Services\ServiceBooking;
use App\Models\Services\ServiceBookingMilestone;
use App\Models\Services\ServiceMessages;
use App\Models\Services\Services;
use App\Models\Services\Smilestones;
use App\Service\Account\AccountDeletionEligibilityService;
use App\Service\Account\ActionAcknowledgement;
use App\Service\Account\CalculateUserFunds;
use App\Service\Misc\ErrorLogService;
use App\Service\Organization\TeamMemberList;
use App\Service\Organization\TeamMemberNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        try {
            $users = User::orderBy('id', 'desc')->get();

            return response()->json(['users' => $users], 200);
        } catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(User $user)
    {
        if (! $user) {
            return response()->json(['status' => 400, 'message' => 'User not found.'], 404);
        }
        $authId = Auth::id();

        try {

            $data = $user->only(['email', 'id', 'first_name', 'last_name', 'gender', 'image']);
            $data['from_id'] = $authId;
            $data['to_id'] = $user->id;
            $data['sender'] = "{$user->first_name} {$user->last_name}";
            $data['messages'] = [];
            $data['service_id'] = 0;

            return response()->json(['user' => $data, 'status' => 200]);

        } catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    public function update(Request $request, User $user)
    {
        //
    }

    /** Friendly label for a user type, as shown on a chat profile. */
    private function chatRoleLabel(User $user): string
    {
        return match ((int) $user->user_type_id) {
            1 => 'Entrepreneur',
            2 => 'Investor',
            3 => 'Service Provider',
            4 => 'Program Organization',
            5 => 'Capital Provider',
            6 => 'External Reviewer',
            7 => 'Admin',
            default => 'Member',
        };
    }

    /** The business / company a person is known by, depending on who they are. */
    private function chatAffiliation(User $user): ?string
    {
        $name = match ((int) $user->user_type_id) {
            1 => $user->listings()->value('name'),              // entrepreneur: their business
            3 => $user->services()->value('name'),              // service provider: their service
            4, 6 => $user->organization?->name,                 // organization staff and reviewers
            default => null,
        };

        return $name ?: ($user->organization?->name ?: $user->display_name);
    }

    /**
     * Public contact card used by chat: name, photo and a small profile.
     * No email or phone; any signed-in user can call this.
     */
    public function contact($id)
    {
        $user = User::with('organization')->find($id);
        if (! $user) {
            return response()->json(['message' => 'User not found. The account may have been deleted.'], 404);
        }

        return response()->json([
            'status' => 200,
            'user' => [
                'id' => $user->id,
                'fname' => $user->first_name,
                'lname' => $user->last_name,
                'image' => $user->image,
                'role' => $this->chatRoleLabel($user),
                'affiliation' => $this->chatAffiliation($user),
                'city' => $user->city,
                'country' => $user->country,
                'member_since' => $user->created_at,
            ],
        ], 200);
    }

    public function me(CalculateUserFunds $funds)
    {
        $user = Auth::user();

        try {
            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            $user->loadMissing('settings', 'user_type');

            switch ($user->user_type_id) {
                case 1: // Business Owner
                    return response()->json($funds->calculateSMEFunds($user), 200);

                case 2: // Investor
                    return response()->json($funds->calculateProgramFunds($user), 200);

                case 4: // Org / Internal Reviewer (with role_id = 10004)
                    // The same reply as before, plus the organization's program funds for the Wallet & Funds section
                    $programFunds = $funds->calculateProgramFunds($user);

                    $reply = [
                        'data' => new UserResource($user),
                        'total_funds' => $programFunds['total_funds'],
                        'available_funds' => $programFunds['available_funds'],
                    ];
                    // A4: the person's roles and permissions while the access engine is on for their organization (a new field only)
                    if (\App\Modules\Access\Access::on($user)) {
                        $reply['access'] = \App\Modules\Access\BrowserAccess::for($user);
                    }

                    return response()->json($reply, 200);

                case 5: // Capital provider (owner or team): the capital owner's offers
                    return response()->json($funds->calculateCapitalFunds($user), 200);

                case 3: // Service Provider
                    // return $funds->calculateServiceProviderFunds($user);

                case 6: // External Reviewer
                    // return $this->getExternalReviewerDashboard($user);

                default:
                    return response()->json([
                        'user' => new UserResource($user),
                        'role' => 'N/A',
                        'total_funds' => 0,
                        'available_funds' => 0,
                    ], 200);
            }
        } catch (\Exception $e) {
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            return response()->json([
                'message' => 'Something went wrong, please try again later.',
            ], 500);
        }
    }

    public function organizationTeamMembers(Request $request)
    {
        $user = $request->user();

        if (! $user?->organization_id) {
            return response()->json(['message' => 'You are not a member of an organization.'], 403);
        }

        if (! \App\Modules\Access\TeamSeams::allows($user, (int) $user->organization_id, 'team.view', fn () => $this->isOrganizationSuperAdmin($user))) {
            return response()->json(['message' => 'Only an organization super admin can view team members.'], 403);
        }

        try {
            // ?page / per_page / search / filters / sort / export: the Team page's server list (TeamMemberList);
            // without them, every member as before (the team pickers read this)
            if (TeamMemberList::wanted($request)) {
                return (new TeamMemberList(Organization::findOrFail($user->organization_id)))->respond($request);
            }

            $memberships = OrganizationUserRole::query()
                ->where('organization_id', $user->organization_id)
                ->with([
                    'role:id,name,access_types',
                    'user:id,first_name,last_name,display_name,email,phone,image,user_type_id,organization_id',
                ])
                ->orderBy('created_at')
                ->get();

            $members = $memberships->map(fn (OrganizationUserRole $membership) => TeamMemberList::payload($membership))->values();
            // Access engine on: department, job title, last sign-in and extra roles (new fields only)
            if (\App\Modules\Access\Access::on($user)) {
                $members = collect(\App\Modules\Access\TeamExtras::enrich((int) $user->organization_id, $members->all()));
            }

            return response()->json([
                'organization_id' => $user->organization_id,
                'users' => $members,
            ], 200);
        } catch (\Exception $e) {
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            return response()->json([
                'message' => 'Something went wrong, please try again later.',
            ], 500);
        }
    }

    public function checkEmailExists(string $email)
    {
        try {
            $exists = User::where('email', $email)->exists();

            if ($exists) {
                return response()->json(['status' => 400, 'message' => 'Email already exists.'], 400);
            }

            return response()->json(['status' => 200], 200);

        } catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);

            return response()->json([
                'message' => 'Something went wrong, please try again later.',
            ], 500);
        }
    }

    public function resetPassword(Request $request)
    {
        try {
            $validated = $request->validate([
                'email' => 'required|email',
                'password' => 'required|string|min:8',
                'reset_token' => 'required|string',
            ]);

            // Only someone who has just entered the code emailed to this address may set its password
            if (! \App\Service\Account\PasswordResetToken::consume($validated['email'], $validated['reset_token'])) {
                return response()->json(['message' => 'This reset has expired. Ask for a new code and try again.'], 403);
            }

            $user = User::whereRaw('LOWER(email) = ?', [strtolower(trim($validated['email']))])->first();

            if (! $user) {
                return response()->json(['status' => 400, 'message' => 'User does not exist'], 400);
            }

            $user->password = bcrypt($validated['password']);
            $success = $user->save();

            // Activating role based users: an invited member who sets their password this way. Never a deactivated
            // or declined membership: only the organization brings those back (reactivate or re-invite), or a
            // removed person could let themselves back in with "forgot password" (S-16)
            if ($user->user_type_id == 4) {
                $user->organizationRole()->whereIn('role_id', [10001, 10002, 10003])->where('status', 'pending')
                    ->update(['status' => 'active', 'accepted_at' => now()]);
            }

            $message = $success ? 'Password reset Success!' : 'Password reset Failed!';

            return response()->json(['message' => $message], 200);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);

            return response()->json([
                'message' => 'Something went wrong, please try again later.',
            ], 500);
        }
    }

    public function partiesInfo($listing_id)
    {
        $listing = listing::select('user_id')->where('id', $listing_id)->first();

        $owner = User::select('email')->where('id', $listing->user_id)->first();

        return response()->json([
            'user' => Auth::user(),
            'owner' => $owner,
        ]);
    }

    public function getServiceOwner($repMileId)
    {
        try {
            $milestoneBooking = ServiceBookingMilestone::find($repMileId);
            if (! $milestoneBooking) {
                return response()->json(['message' => 'Milestone booking not found.'], 404);
            }

            $milestone = Smilestones::select('id', 'user_id')->find($milestoneBooking->mile_id);
            if (! $milestone) {
                return response()->json(['message' => 'Milestone not found.'], 404);
            }

            $owner = User::select('paystack_acc_id')->find($milestone->user_id);
            if (! $owner) {
                return response()->json(['message' => 'Owner not found.'], 404);
            }

            $owner->true_mile_id = $milestone->id;

            return response()->json([
                'user' => Auth::user(),
                'owner' => $owner,
            ]);

        } catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);

            return response()->json([
                'message' => 'Something went wrong, please try again later.',
            ], 500);
        }
    }

    // Maybe unused
    public function updateProfile(Request $request)
    {
        $uploadedFiles = [];

        try {
            $validated = $request->validate([
                'first_name' => 'sometimes|required|string|max:100',
                'last_name' => 'sometimes|required|string|max:100',
                'display_name' => 'sometimes|required|string|max:100',
                'organization_name' => 'sometimes|required|string|max:150',
                'country' => 'sometimes|required|string|max:100',
                'city' => 'sometimes|required|string|max:100',
                'website' => 'sometimes|required|url|max:255',
                'dob' => 'sometimes|date',
                'phone' => 'sometimes|required|string|max:20',
                'gender' => 'sometimes|required|string|in:Male,Female,other',
                'image' => 'sometimes|file|mimes:jpg,jpeg,png,webp|max:2048',
            ]);

            $user = Auth::user();
            $data = collect($validated)->except(['image', 'organization_name'])->filter()->all();

            // The owner of an organization account can rename the organization itself (team members cannot)
            if (isset($validated['organization_name']) && $user->organization_id) {
                $organization = $user->organization;
                if ($organization && (int) $organization->owner_user_id === (int) $user->id) {
                    $organization->update(['name' => $validated['organization_name']]);
                }
            }

            if ($request->hasFile('image')) {
                $newImage = $this->imageUpload->save($request->file('image'), 'images/users');
                $uploadedFiles[] = $newImage;
                $data['image'] = $newImage;

                if ($user->image && file_exists(public_path($user->image))) {
                    unlink(public_path($user->image));
                }
            }

            $user->update($data);

            return response()->json(['message' => 'Profile updated successfully.'], 200);

        } catch (Exception $e) {
            foreach ($uploadedFiles as $file) {
                if ($file && file_exists(public_path($file))) {
                    unlink(public_path($file));
                }
            }
            ErrorLogService::report($e, ['input' => $request->except(['password', 'token'])]);

            return response()->json([
                'message' => 'Something went wrong, please try again later.',
            ], 500);
        }
    }

    public function destroyOrgTeamMember(Request $request, User $teamMember)
    {
        $user = $request->user();

        if (! $user?->organization_id) {
            return response()->json(['message' => 'You are not a member of an organization.'], 403);
        }

        if (! \App\Modules\Access\TeamSeams::allows($user, (int) $user->organization_id, 'team.delete', fn () => $this->isOrganizationSuperAdmin($user))) {
            return response()->json(['message' => 'Only an organization super admin can remove team members.'], 403);
        }

        $membership = OrganizationUserRole::query()
            ->where('organization_id', $user->organization_id)
            ->where('user_id', $teamMember->id)
            ->first();

        // External reviewers belong to an organization only through users.organization_id and have no membership row.
        $isExternalReviewer = (int) $teamMember->user_type_id === 6
            && (int) $teamMember->organization_id === (int) $user->organization_id;

        if (! $membership && ! $isExternalReviewer) {
            return response()->json(['message' => 'Team member not found in your organization.'], 404);
        }

        if ($teamMember->id === $user->id) {
            return response()->json(['message' => 'You cannot remove your own account from the organization.'], 422);
        }

        if (Organization::whereKey($user->organization_id)
            ->where('owner_user_id', $teamMember->id)
            ->exists()) {
            return response()->json(['message' => 'The organization owner cannot be removed as a team member.'], 422);
        }
        // Access engine on: Super Admins only by the owner or a Super Admin, never the last one
        if ($refusal = \App\Modules\Access\TeamSeams::touchRefusal($user, $teamMember)) {
            return $refusal;
        }

        try {
            // Their account is about to be deleted, so tell them first (email only: there is no inbox left for a notification)
            $roleName = $membership?->loadMissing('role')->role?->name ?? 'External Reviewer';
            $memberSnapshot = $teamMember->replicate(['password']);
            $memberSnapshot->email = $teamMember->email;

            DB::transaction(function () use ($teamMember): void {
                // organization_user_roles.user_id cascades with the user deletion.
                $teamMember->delete();
            });
            // Their open browser signs out (engine on), and their extra roles and profile go with the account
            \App\Modules\Access\TeamSeams::changed($user, $teamMember, true);
            \App\Modules\Access\TeamSeams::forget((int) $user->organization_id, (int) $teamMember->id);

            TeamMemberNotifier::notify($memberSnapshot, $user, 'removed', $roleName, notify: false);

            return response()->json(['message' => 'Team member deleted.'], 200);
        } catch (\Exception $e) {
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            return response()->json([
                'message' => 'Something went wrong, please try again later.',
            ], 500);
        }
    }

    public function updateOrgTeamMemberStatus(Request $request, User $teamMember)
    {
        $data = $request->validate([
            'status' => ['required', 'in:pending,revoked,active'],
        ]);

        $user = $request->user();

        if (! $user?->organization_id || ! \App\Modules\Access\TeamSeams::allows($user, (int) $user->organization_id, 'team.edit', fn () => $this->isOrganizationSuperAdmin($user))) {
            return response()->json(['message' => 'Only an organization super admin can update team-member status.'], 403);
        }

        $membership = OrganizationUserRole::query()
            ->where('organization_id', $user->organization_id)
            ->where('user_id', $teamMember->id)
            ->first();

        if (! $membership) {
            return response()->json(['message' => 'Team member not found in your organization.'], 404);
        }

        if ($teamMember->id === $user->id || Organization::whereKey($user->organization_id)
            ->where('owner_user_id', $teamMember->id)
            ->exists()) {
            return response()->json(['message' => 'The organization owner cannot have their membership status changed.'], 422);
        }

        // Activate restores someone who accepted before and was deactivated: no new invitation is needed.
        // A person who never accepted has to be re-invited instead.
        if ($data['status'] === 'active') {
            if ($membership->status !== 'revoked') {
                return response()->json(['message' => 'Only a deactivated team member can be activated.'], 422);
            }
            if (! $membership->accepted_at) {
                return response()->json(['message' => 'This person never accepted their invitation. Resend the invitation instead.'], 422);
            }
        }
        // Access engine on: Super Admins only by the owner or a Super Admin, never the last one; giving access back
        // (activate, re-invite) follows the rules for giving their roles
        if ($data['status'] !== 'active' && ($refusal = \App\Modules\Access\TeamSeams::touchRefusal($user, $teamMember))) {
            return $refusal;
        }
        if ($data['status'] !== 'revoked' && ($refusal = \App\Modules\Access\TeamSeams::restoreRefusal($user, $teamMember))) {
            return $refusal;
        }

        try {
            $invitationToken = null;

            DB::transaction(function () use ($data, $membership, $user, &$invitationToken): void {
                if ($data['status'] === 'active') {
                    $membership->update([
                        'status' => 'active',
                        'revoked_at' => null,
                    ]);

                    return;
                }

                if ($data['status'] === 'pending') {
                    $invitationToken = \Illuminate\Support\Str::random(64);
                    $membership->update([
                        'status' => 'pending',
                        'invited_by_user_id' => $user->id,
                        'invited_at' => now(),
                        'accepted_at' => null,
                        'revoked_at' => null,
                        'invitation_token_hash' => hash('sha256', $invitationToken),
                        'invitation_expires_at' => now()->addDays(7),
                    ]);

                    return;
                }

                $membership->update([
                    'status' => 'revoked',
                    'revoked_at' => now(),
                    'invitation_token_hash' => null,
                    'invitation_expires_at' => null,
                ]);
            });

            $membership->refresh()->load('role');

            // A deactivated member must not stay signed in on a device they already used
            if ($membership->status === 'revoked') {
                $teamMember->tokens()->delete();
            }
            // Access engine on: their open browser signs out (deactivated) or reloads its permissions
            \App\Modules\Access\TeamSeams::changed($user, $teamMember, $membership->status === 'revoked');
            if ($membership->status !== 'revoked') {
                \App\Modules\Access\TeamSeams::restored((int) $user->organization_id, (int) $teamMember->id);
            }

            TeamMemberNotifier::notify(
                $teamMember,
                $user,
                match ($membership->status) {
                    'pending' => 'reinvited', 'active' => 'activated', default => 'revoked'
                },
                $membership->role?->name ?? 'Team member',
                $invitationToken ? \App\Service\Notification\RecipientUrl::url('organization-invitations/accept?token='.$invitationToken, $teamMember) : null,
            );

            return response()->json([
                'message' => match ($membership->status) {
                    'pending' => 'Team-member invitation reopened.',
                    'active' => 'Team-member access restored.',
                    default => 'Team-member access deactivated.',
                },
                'membership' => $this->organizationMembershipPayload($membership),
                // Send this only to the intended recipient through the invitation email.
                'invitation_token' => $invitationToken,
            ]);
        } catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => $request->except(['token', 'password'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /** GET organization-invitations/{token} (public): who the link is for, so the page can greet them and ask only what is missing */
    public function organizationInvitation(string $token)
    {
        $membership = $this->invitedMembership($token);
        $reviewer = $membership ? null : User::where('invitation_token_hash', hash('sha256', $token))->first();
        if (! $reviewer && $membership?->status !== 'pending') {
            return response()->json(['message' => 'This link is not valid or was already used.', 'code' => 'invitation_invalid'], 404);
        }

        $user = $membership?->user ?? $reviewer;
        $expires = $membership ? $membership->invitation_expires_at : ($reviewer->invitation_expires_at ? \Illuminate\Support\Carbon::parse($reviewer->invitation_expires_at) : null);
        // Commercial module seam: an account opened by a website request only needs a password, then goes on to its form
        $extra = $membership && app()->bound('commercial.invitation_info') ? app('commercial.invitation_info')($membership) : null;

        return response()->json(['data' => [
            'email' => $user?->email,
            'first_name' => $user?->first_name,
            'organization_name' => $membership?->organization?->display_name ?: $membership?->organization?->name,
            'expired' => (bool) $expires?->isPast(),
            'password_only' => $this->invitedOwner($membership) && (bool) ($extra['password_only'] ?? false),
            'can_resend' => (bool) ($extra['can_resend'] ?? false),
            'next' => $extra['next'] ?? null,
        ]]);
    }

    /** POST organization-invitations/resend (public, throttled): a new link for an expired one, to the account's own address */
    public function resendOrganizationInvitation(Request $request)
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:64']]);
        $membership = $this->invitedMembership($data['token']);
        $sent = $membership?->status === 'pending' && app()->bound('commercial.invitation_resend') && app('commercial.invitation_resend')($membership);

        return $sent
            ? response()->json(['message' => 'We emailed you a new link. It can take a few minutes to arrive.'])
            : response()->json(['message' => 'This link cannot be renewed. Please ask the person who invited you for a new one.', 'code' => 'invitation_not_renewable'], 422);
    }

    private function invitedMembership(?string $token): ?OrganizationUserRole
    {
        return is_string($token) && strlen($token) === 64
            ? OrganizationUserRole::with(['user', 'organization:id,name,display_name,owner_user_id'])->where('invitation_token_hash', hash('sha256', $token))->first()
            : null;
    }

    /** The owner of the organization itself (an account opened for them), not a person they invited */
    private function invitedOwner(?OrganizationUserRole $membership): bool
    {
        return $membership !== null && (int) $membership->organization?->owner_user_id === (int) $membership->user_id;
    }

    public function acceptOrgTeamInvitation(Request $request)
    {
        // An owner already gave their name with the request that opened the account: only the password is needed
        $owner = $this->invitedOwner($this->invitedMembership($request->input('token')));
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'display_name' => [$owner ? 'nullable' : 'required', 'string', 'max:255'],
            'image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'phone' => [$owner ? 'nullable' : 'required', 'string', 'max:20'],
            'password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()],
            'accept_terms' => ['required', 'accepted'],
            'consent_locale' => ['nullable', 'in:en,sw'],
        ]);

        try {

            $user = null;

            $membership = DB::transaction(function () use ($data, &$user, $owner) {
                $membership = OrganizationUserRole::query()
                    ->with('user')
                    ->where('invitation_token_hash', hash('sha256', $data['token']))
                    ->lockForUpdate()
                    ->first();

                $uploadedImage = null;

                $image = $data['image'] ?? null;

                if ($image) {
                    $uploadedImage = $this->imageUpload->save($image, 'images/users');
                }

                // External Reviewer
                if (! $membership) {
                    $user = User::where(
                        'invitation_token_hash',
                        hash('sha256', $data['token'])
                    )->lockForUpdate()->first();

                    if (! $user || ($user->invitation_expires_at && \Illuminate\Support\Carbon::parse($user->invitation_expires_at)->isPast())) {
                        abort(422, 'This invitation is invalid or has expired.');
                    }

                    $user->update([
                        'display_name' => $data['display_name'],
                        'phone' => $data['phone'],
                        'image' => $uploadedImage,
                        'password' => Hash::make($data['password']),
                        // One use only
                        'invitation_token_hash' => null,
                        'invitation_expires_at' => null,
                    ]);
                    ActionAcknowledgement::record($user->id, 'account_activation', ($data['consent_locale'] ?? 'en') === 'sw' ? ActionAcknowledgement::ACCOUNT_STATEMENT_SW : ActionAcknowledgement::ACCOUNT_STATEMENT, ActionAcknowledgement::accountPolicies(), 'user', $user->id);

                    return [
                        'external' => true,
                        'message' => 'Invitation accepted successfully.',
                    ];
                }

                // Organization User
                if ($membership->status !== 'pending' || $membership->invitation_expires_at?->isPast()) {
                    abort(422, 'This invitation is invalid or has expired.');
                }

                $profile = ['display_name' => $data['display_name'] ?? null, 'phone' => $data['phone'] ?? null, 'image' => $uploadedImage];
                $membership->user->update(($owner ? array_filter($profile) : $profile) + [
                    'password' => Hash::make($data['password']),
                    // The link was opened from their own inbox
                    'email_verified_at' => $membership->user->email_verified_at ?? now(),
                ]);

                $membership->update([
                    'status' => 'active',
                    'accepted_at' => now(),
                    'revoked_at' => null,
                    'invitation_token_hash' => null,
                    'invitation_expires_at' => null,
                ]);
                ActionAcknowledgement::record($membership->user_id, 'account_activation', ($data['consent_locale'] ?? 'en') === 'sw' ? ActionAcknowledgement::ACCOUNT_STATEMENT_SW : ActionAcknowledgement::ACCOUNT_STATEMENT, ActionAcknowledgement::accountPolicies(), 'user', $membership->user_id);

                return $membership->fresh(['user.organizationRole.role']);
            });

            return response()->json([
                'message' => $owner ? 'Your account is ready.' : 'Organization invitation accepted successfully.',
                'user' => new UserResource($membership->user ?? $user),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Exception $e) {
            ErrorLogService::report($e, ['input' => $request->except(['token', 'password', 'password_confirmation'])]);

            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    private function isOrganizationSuperAdmin(User $user): bool
    {
        return OrganizationUserRole::query()
            ->where('organization_id', $user->organization_id)
            ->where('user_id', $user->id)
            // A deactivated or declined super admin manages nothing
            ->whereNotIn('status', ['revoked', 'declined'])
            ->whereHas('role', fn ($query) => $query->where('name', 'super_admin'))
            ->exists();
    }

    private function organizationMembershipPayload(OrganizationUserRole $membership): array
    {
        return [
            'id' => $membership->id,
            'organization_id' => $membership->organization_id,
            'user_id' => $membership->user_id,
            'status' => $membership->status,
            'invited_at' => $membership->invited_at?->toISOString(),
            'accepted_at' => $membership->accepted_at?->toISOString(),
            'revoked_at' => $membership->revoked_at?->toISOString(),
            'invitation_expires_at' => $membership->invitation_expires_at?->toISOString(),
            'role' => $membership->role?->only(['id', 'name', 'access_types']),
        ];
    }

    // Delete account
    public function destroy($id)
    {
        $user = User::with('balance')->find($id);

        if (! $user) {
            return response(['message' => 'User not found.'], 404);
        }

        $type = $user->user_type_id;

        if ($id != Auth::id()) {
            return response(['message' => 'Unauthorized.'], 403);
        }

        if ($user->balance?->balance > 0) {
            return response(['message' => 'Account deletion not allowed. Please withdraw your balance first.'], 400);
        }

        // deletion eligibility checks
        $checker = new AccountDeletionEligibilityService($user);

        if (! $checker->isDeletable()) {
            return response()->json([
                'message' => 'Account deletion is not allowed',
                'reasons' => $checker->preventingReason(),
            ], 400);
        }

        // return response(['message' => 'Deletion begins...'],200);

        DB::beginTransaction();
        try {

            // Balance logs
            BalanceLog::where('changed_by', $user->id)->delete();
            (new \App\Service\Account\ProgramDataPurger())->forUser($user);

            if ($type == 1) {
                // Delete all investor files & active investment
                BusinessBids::where('investor_id', $id)->delete();
                AcceptedBids::where('investor_id', $id)->delete();

                ServiceBooking::where('booker_id', $id)->delete();
                ServiceMessages::where('to_id', $id)->orWhere('from_id', $id)->delete();

                if ($user->id_passport) {
                    $this->deleteLocalFile($user->id_passport);
                }

                if ($user->pin) {
                    $this->deleteLocalFile($user->pin);
                }
            } elseif ($type == 2) {
                ServiceBooking::where('booker_id', $id)->delete();
                ServiceMessages::where('to_id', $id)->orWhere('from_id', $id)->delete();
            } elseif ($type == 3) {
                // Delete all Capital owner files & Capital profile
                $cap = CapitalProfile::where('user_id', $id)->first();
                if ($cap && $cap->document) {
                    $this->deleteLocalFile($cap->document);
                }
                $cap?->delete();
                $capitals = CapitalOffer::where('user_id', $id)->get();
                foreach ($capitals as $capital) {
                    $this->deleteLocalFile($capital->offer_brief_pdf);
                    $capital->delete();
                }

                ServiceBooking::where('booker_id', $id)->delete();
                ServiceMessages::where('to_id', $id)->orWhere('from_id', $id)->delete();
            } elseif ($type == 4 || $type == 5) {
                // Delete Business owner documents
                ServiceBooking::where('booker_id', $id)->delete();
                ServiceMessages::where('to_id', $id)->orWhere('from_id', $id)->delete();
                Messages::where('to_id', $id)->orWhere('from_id', $id)->delete();

                if ($type == 4) {
                    $this->deleteOrganizationDataForUser($user);
                }

                $listings = Listing::where('user_id', $id)->get();
                $services = Services::where('user_id', $id)->get();
                foreach ($listings as $listing) {
                    $this->deleteLocalFile($listing->pin);
                    $this->deleteLocalFile($listing->identification);
                    $this->deleteLocalFile($listing->document);
                    $this->deleteLocalFile($listing->video);

                    $listing->delete();
                }
                BusinessBids::where('owner_id', $id)->delete();
                AcceptedBids::where('owner_id', $id)
                    ->whereNotIn('status', ['Confirmed', 'awaiting_payment', 'under_verification'])
                    ->delete();

                foreach ($services as $service) {
                    $this->deleteLocalFile($service->pin);
                    $this->deleteLocalFile($service->identification);
                    $this->deleteLocalFile($service->document);
                    $this->deleteLocalFile($service->video);

                    $service->delete();
                }
                ServiceBooking::where('service_owner_id', $id)->delete();
            }

            $this->deleteS3File($user->image);
            $this->deleteLocalFile($user->image);
            User::where('id', $id)->delete();
            DB::commit();

            return response(['message' => 'Account deleted. All documents deleted.'], 200);
        } catch (\Exception $e) {
            DB::rollBack();

            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            return response()->json([
                'message' => 'Something went wrong, please try again later.',
            ], 500);
        }
    }

    private function deleteOrganizationDataForUser(User $user): void
    {
        // Only organizations this person owns. A team member deleting their own account leaves the organization (and
        // everyone else in it) untouched: their membership goes with their account.
        $organizationIds = Organization::query()
            ->where('owner_user_id', $user->id)
            ->pluck('id');

        OrganizationUserRole::where('user_id', $user->id)->whereNotIn('organization_id', $organizationIds)->delete();

        if ($organizationIds->isEmpty()) {
            return;
        }

        DB::table('workspaces')
            ->whereIn('organization_id', $organizationIds)
            ->delete();

        Organization::whereIn('id', $organizationIds)->delete();
    }

    private function deleteLocalFile(?string $path): void
    {
        if (! $path) {
            return;
        }

        $filePath = public_path($path);

        if (is_file($filePath)) {
            unlink($filePath);
        }
    }

    private function deleteS3File(?string $path): void
    {
        if (! $path) {
            return;
        }

        $baseUrl = rtrim((string) config('filesystems.disks.s3.url'), '/');
        $key = str_starts_with($path, $baseUrl.'/')
            ? substr($path, strlen($baseUrl) + 1)
            : ltrim((string) parse_url($path, PHP_URL_PATH), '/');

        if ($key) {
            Storage::disk('s3')->delete($key);
        }
    }
}
