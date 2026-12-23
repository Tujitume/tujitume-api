<?php

namespace App\Http\Controllers\Program;

use App\Support\Options;
use App\Http\Controllers\Controller;
use App\Models\Auth\User;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\MilestoneSupplier;
use App\Models\Programs\SupplierDirectory;
use App\Service\Misc\ErrorLogService;
use App\Service\Notification\EmailBrand;
use App\Service\Notification\EmailService;
use App\Service\Notification\NotificationService;
use App\Service\Notification\ProgramNotificationService;
use App\Support\ApiContract;
use App\Support\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplierDirectoryController extends Controller
{
    /**
     * The signed-in person's supplier directory.
     * GET /program/supplier-directory
     *
     * The shared list language (App\Support\ListQuery): search, filters[status|category|payment|onboarding|id][],
     * filters[added]=from~to, sort (name, contact, payment, added), page / per_page for one page, export=1 for every
     * matching row. Without page / per_page / export the whole directory comes back (the supplier pickers need it).
     * `data` is always the rows (what existing callers read); a page also carries `pagination` and Laravel's
     * current_page / last_page / per_page / total.
     * The old ?is_active= and ?supplier_type= filters still work.
     */
    public function index(Request $request)
    {
        $userId = auth()->id();

        try {
            $query = SupplierDirectory::where(function ($q) use ($userId) {
                self::visibleTo($q, $userId);
            });

            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->has('supplier_type')) {
                $query->where('supplier_type', $request->supplier_type);
            }

            $list = ListQuery::for($query, $request)
                ->search(['legal_name', 'contact_person', 'email', 'phone', 'supplier_type'])
                ->filter('id', 'id')
                // Described filters: the program side's panel, chips and URL state come from `filter_schema`
                ->options('status', function (Builder $q, array $values) {
                    $active = in_array('active', $values, true);
                    $inactive = in_array('inactive', $values, true);
                    if ($active !== $inactive) {
                        $q->where('is_active', $active);
                    }
                }, label: 'grant:supplierDirectory.colStatus', fallback: 'Status', values: ['active', 'inactive'],
                    optionLabels: ['active' => 'grant:supplierDirectory.statusActive', 'inactive' => 'grant:supplierDirectory.statusInactive'],
                    countBy: fn (Builder $q) => $this->twoWay($q, fn (Builder $y) => $y->where('is_active', true), 'active', 'inactive'))
                ->options('category', 'supplier_type', label: 'grant:supplierDirectory.supplierType', fallback: 'Supplier type')
                ->options('payment', 'payment_method', label: 'grant:supplierDirectory.colPayment', fallback: 'Payment', values: array_keys(self::PAYMENT_LABEL_KEYS),
                    optionLabels: array_map(fn ($k) => 'grant:supplierDirectory.'.$k, self::PAYMENT_LABEL_KEYS))
                ->options('onboarding', function (Builder $q, array $values) {
                    $onboarded = in_array('onboarded', $values, true);
                    $invited = in_array('invited', $values, true);
                    if ($onboarded && ! $invited) {
                        $this->onboarded($q);
                    } elseif ($invited && ! $onboarded) {
                        $q->whereNot(fn (Builder $n) => $this->onboarded($n));
                    }
                }, label: 'grant:supplierDirectory.onboarding', fallback: 'On Tujitume', values: ['onboarded', 'invited'],
                    optionLabels: ['onboarded' => 'grant:supplierDirectory.onboarded', 'invited' => 'grant:supplierDirectory.invited'],
                    countBy: fn (Builder $q) => $this->twoWay($q, fn (Builder $y) => $this->onboarded($y), 'onboarded', 'invited'))
                ->numberRange('milestones', DB::raw('(select count(*) from milestone_suppliers where milestone_suppliers.supplier_id = supplier_directories.id)'),
                    label: 'app:listFilterMilestonesAssigned', fallback: 'Milestones assigned')
                ->boolean('payout_ready', fn (Builder $q, bool $yes) => $yes ? $this->payoutReady($q) : $q->whereNot(fn (Builder $n) => $this->payoutReady($n)),
                    label: 'app:listFilterPayoutReady', fallback: 'Payment details complete')
                ->dateRange('added', 'created_at', label: 'app:added')
                ->sortable(['name' => 'legal_name', 'contact' => 'contact_person', 'payment' => 'payment_method', 'added' => 'created_at'], default: 'name');

            [$suppliers, $page] = $list->fetch();
            $this->attachOnboardingStatus($suppliers);

            $facets = $list->facets(['category', 'payment']);
            $facets['status'] = $this->twoWay($list->query('status', sorted: false)->reorder(), fn (Builder $q) => $q->where('is_active', true), 'active', 'inactive');
            $facets['onboarding'] = $this->twoWay($list->query('onboarding', sorted: false)->reorder(), fn (Builder $q) => $this->onboarded($q), 'onboarded', 'invited');

            // The cards describe the whole directory, whatever the search or filters
            $all = fn () => (clone $query)->reorder();
            $total = $all()->count();
            $categories = $all()->whereNotNull('supplier_type')->where('supplier_type', '!=', '')
                ->select('supplier_type', DB::raw('count(*) as count'))->groupBy('supplier_type')->orderByDesc('count')->get();
            $stats = [
                'total' => $total,
                'active' => $all()->where('is_active', true)->count(),
                'onboarded' => $all()->tap(fn ($q) => $this->onboarded($q))->count(),
                'wallet' => $all()->where('payment_method', 'mpesa_lipr')->count(),
                'wallet_ready' => $all()->where('payment_method', 'mpesa_lipr')->whereNotNull('lipr_wallet')->where('lipr_wallet', '!=', '')->count(),
                'categories' => $categories->count(),
                'top_categories' => $categories->take(2)->map(fn ($c) => ['name' => $c->supplier_type, 'count' => (int) $c->count])->values(),
            ];

            $body = [
                'data' => $suppliers->values(),
                'facets' => $facets,
                'filter_schema' => $list->filterSchema(),
                'stats' => $stats,
                'export_truncated' => false,
            ];
            if ($page) {
                $body['pagination'] = ApiContract::pagination($page);
                $body += [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                    'from' => $page->firstItem(),
                    'to' => $page->lastItem(),
                ];
            }

            return response()->json($body, 200);

        } catch (\Exception $e) {
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /** The program side's label key (grant:supplierDirectory.*) for each payment method, in the order the form lists them. */
    private const PAYMENT_LABEL_KEYS = [
        'mpesa_lipr' => 'methodLiprWallet', 'mpesa_paybill' => 'methodMpesaPaybill', 'mpesa_till' => 'methodMpesaTill',
        'mpesa_mobile' => 'methodMpesaMobile', 'bank_transfer' => 'methodBankTransfer', 'other' => 'methodOther',
    ];

    /** The details the supplier's payment method needs are filled in (the account money would go to); "other" needs none. */
    /**
     * Suppliers this person may see and change: the ones they added or whose account they are (as before); with the
     * access engine on, the organization's one shared directory (Q-24).
     */
    private static function visibleTo($q, $userId): void
    {
        $user = auth()->user();
        if ($user && \App\Modules\Access\Access::on($user)) {
            $q->where('organization_id', \App\Modules\Access\Features::organizationOf($user))->orWhere('user_id', $userId);

            return;
        }
        $q->where('user_id', $userId)->orWhere('added_by', $userId);
    }

    /** The directory a new supplier is checked against: the person's own, or the organization's with the engine on */
    private static function directoryOf($q, $userId): void
    {
        $user = auth()->user();
        if ($user && \App\Modules\Access\Access::on($user)) {
            $q->where('organization_id', \App\Modules\Access\Features::organizationOf($user));

            return;
        }
        $q->where('added_by', $userId);
    }

    /** The program organization of the person adding a supplier (null for anyone else, or before the column exists) */
    private static function organizationOf($user): ?int
    {
        if (! $user || (int) $user->user_type_id !== 4 || ! \Illuminate\Support\Facades\Schema::hasColumn('supplier_directories', 'organization_id')) {
            return null;
        }

        return $user->organization_id ? (int) $user->organization_id
            : (\App\Models\Organizations\Organization::where('owner_user_id', $user->id)->value('id') ?: null);
    }

    private function payoutReady(Builder $q): void
    {
        $filled = fn (Builder $w, string $column) => $w->whereNotNull('supplier_directories.'.$column)->where('supplier_directories.'.$column, '!=', '');
        $q->where(function (Builder $any) use ($filled) {
            $any->where(fn (Builder $w) => $filled($w->where('supplier_directories.payment_method', 'mpesa_lipr'), 'lipr_wallet'))
                ->orWhere(fn (Builder $w) => $filled($w->where('supplier_directories.payment_method', 'mpesa_mobile'), 'lipr_mobile_number'))
                ->orWhere(fn (Builder $w) => $filled($filled($w->where('supplier_directories.payment_method', 'mpesa_paybill'), 'mpesa_paybill_number'), 'mpesa_paybill_account'))
                ->orWhere(fn (Builder $w) => $filled($w->where('supplier_directories.payment_method', 'mpesa_till'), 'mpesa_till_number'))
                ->orWhere(fn (Builder $w) => $filled($filled($w->where('supplier_directories.payment_method', 'bank_transfer'), 'bank_name'), 'bank_account_number'))
                ->orWhere('supplier_directories.payment_method', 'other');
        });
    }

    /** A supplier is on Tujitume when it is linked to an account, or an account has its email. */
    private function onboarded(Builder $q): void
    {
        $q->where(function (Builder $w) {
            $w->whereNotNull('supplier_directories.user_id')
                ->orWhereExists(fn ($u) => $u->from('users')->whereRaw('LOWER(users.email) = LOWER(supplier_directories.email)'));
        });
    }

    /** [{value, count}] for a yes/no filter, counted on $q (search and the other filters applied). */
    private function twoWay(Builder $q, \Closure $yes, string $yesValue, string $noValue): array
    {
        $all = (clone $q)->count();
        $count = (clone $q)->tap($yes)->count();

        return array_values(array_filter([
            ['value' => $yesValue, 'count' => $count],
            ['value' => $noValue, 'count' => $all - $count],
        ], fn ($o) => $o['count'] > 0));
    }

    /**
     * Get single supplier details
     * GET /program/supplier-directory/{supplier_id}
     */
    public function show($supplierId)
    {
        $userId = auth()->id();

        try {
            // The owner's suppliers, as the directory lists them: the ones they added, or their own supplier record
            $supplier = SupplierDirectory::where('id', $supplierId)
                ->where(function ($q) use ($userId) {
                    self::visibleTo($q, $userId);
                })
                ->findOrFail($supplierId);

            $this->attachOnboardingStatus(collect([$supplier]));
            $this->attachPaymentHistory($supplier);

            return response()->json(['data' => $supplier], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Supplier not found'], 404);

        } catch (\Exception $e) {
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /**
     * List milestones assigned to a supplier owned by the authenticated program user.
     * GET /program/supplier-directory/{supplierId}/assigned-milestones
     */
    public function assignedMilestones(Request $request, $supplierId)
    {
        try {
            $userId = auth()->id();
            $supplier = SupplierDirectory::where('id', $supplierId)
                ->where(function ($q) use ($userId) {
                    self::visibleTo($q, $userId);
                })
                ->findOrFail($supplierId);

            $assignments = $supplier->milestoneAssignments()
                ->with([
                    'milestone.budgetItems',
                    'milestone.application.program',
                    'milestone.application.business',
                ])
                ->latest()
                ->paginate($request->integer('per_page', 20));

            return response()->json($assignments, 200);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Supplier not found'], 404);
        } catch (\Exception $e) {
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Create new supplier
     * POST /program/supplier-directory
     */
    public function store(Request $request)
    {
        $userId = auth()->id();

        DB::beginTransaction();
        try {
            $validated = $request->validate([

                // Basic Identity
                'legal_name' => 'required|string|max:255',
                'contact_person' => 'nullable|string|max:150',
                'phone' => 'required|string|max:30',
                'email' => 'required|email|max:191',
                'supplier_type' => 'nullable|string|max:100',
                'user_id' => 'nullable|integer|exists:users,id',
                // Payment Method
                'payment_method' => ['required', Options::in('payout_methods')],

                // LIPR
                'lipr_wallet' => [
                    'nullable','numeric',  
                ],

                'lipr_mobile_number' => [
                    'nullable',
                    'string',
                    'max:30',
                ],

                // Paybill
                'mpesa_paybill_number' => [
                    'nullable',
                    'string',
                    'max:20',
                    'required_if:payment_method,mpesa_paybill',
                ],

                'mpesa_paybill_account' => [
                    'nullable',
                    'string',
                    'max:20',
                    'required_if:payment_method,mpesa_paybill',
                ],

                // Till
                'mpesa_till_number' => [
                    'nullable',
                    'string',
                    'max:20',
                    'required_if:payment_method,mpesa_till',
                ],

                'mpesa_account_reference' => [
                    'nullable',
                    'string',
                    'max:100',
                    'required_if:payment_method,mpesa_till',
                ],

                // Bank
                'bank_name' => [
                    'nullable',
                    'string',
                    'max:100',
                    'required_if:payment_method,bank_transfer',
                ],

                'bank_account_number' => [
                    'nullable',
                    'string',
                    'max:50',
                    'required_if:payment_method,bank_transfer',
                ],

                'bank_branch' => 'nullable|string|max:100',
                'bank_swift_code' => 'nullable|string|max:20',

                // Other
                'notes' => 'nullable|string',
                'is_active' => 'nullable|boolean',

                'city' => 'nullable|string',
                'country' => 'nullable|string',
                'address' => 'nullable|string',
            ]);

            // The same supplier cannot be added (and emailed) twice to one directory
            $alreadyAdded = SupplierDirectory::where(fn ($q) => self::directoryOf($q, $userId))
                ->whereRaw('LOWER(email) = ?', [strtolower($validated['email'])])
                ->exists();

            if ($alreadyAdded) {
                DB::rollBack();
                return response()->json([
                    'message' => 'A supplier with this email is already in your directory.',
                    'errors'  => ['email' => ['A supplier with this email is already in your directory.']],
                ], 422);
            }

            if ($validated['payment_method'] === 'mpesa_lipr' && empty($validated['lipr_wallet'])) {
                return response()->json([
                    'message' => 'lipr_wallet is required when payment method is mpesa_lipr.'
                ], 422);
            }

            if ($validated['payment_method'] === 'mpesa_mobile' && empty($validated['lipr_mobile_number'])) {
                return response()->json([
                    'message' => 'lipr_mobile_number is required when payment method is mpesa_mobile.'
                ], 422);
            }

            // Add added_by, and the organization whose directory it is (Q-24: kept always, read while the access engine is on)
            $validated['added_by'] = $userId;
            if ($organizationId = self::organizationOf(auth()->user())) {
                $validated['organization_id'] = $organizationId;
            }

            // Create supplier
            $supplier = SupplierDirectory::create($validated);

            // Sent as the adding organisation, not as Tujitume
            $adder = auth()->user();
            $orgName = $this->orgName($adder);
            (new EmailService())->send(
                "{$orgName} has added you as a supplier",
                'programs.supplier_welcome',
                [
                    'brand'          => $this->brandFor($adder),
                    'recipientName'  => $validated['contact_person'] ?? $validated['legal_name'],
                    'added_by'       => trim($adder->first_name . ' ' . $adder->last_name),
                    'org_name'       => $orgName,
                    'supplier_name'  => $validated['legal_name'],
                    'supplier_type'  => $validated['supplier_type'] ?? null,
                    // Already has a Tujitume account: tell them they were added, no sign-up pitch
                    'onboarded'      => User::whereRaw('LOWER(email) = ?', [strtolower($validated['email'])])->exists(),
                ],
                $validated['email']
            );

            $this->notifySupplier($supplier, "{$orgName} added you as a supplier on Tujitume.");

            DB::commit();

            return response()->json([
                'message' => 'Supplier added successfully',
                'data' => tap($supplier, fn ($sup) => $this->attachOnboardingStatus(collect([$sup]))),
            ], 201);

        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /**
     * Update supplier
     * PATCH /program/supplier-directory/{supplier_id}
     */
    public function update(Request $request, $supplierId)
    {
        $userId = auth()->id();

        DB::beginTransaction();
        try {
            $supplier = // Only the owner's own suppliers (same scope as the directory list)
                SupplierDirectory::where('id', $supplierId)
                ->where(function ($q) use ($userId) {
                    self::visibleTo($q, $userId);
                })
                ->findOrFail($supplierId);

            $validated = $request->validate([
                // Basic Identity
                'legal_name' => 'sometimes|string|max:255',
                'contact_person' => 'nullable|string|max:150',
                'phone' => 'nullable|string|max:30',
                'email' => 'nullable|email|max:191',
                'supplier_type' => 'nullable|string|max:100',

                // Payment Method
                'payment_method' => ['nullable', Options::in('payout_methods')],

                // LIPR Details
                'lipr_wallet' => 'nullable|string|max:30',
                'lipr_mobile_number' => 'nullable|string|max:30',

                // M-Pesa Paybill
                'mpesa_paybill_number' => 'nullable|string|max:20',
                'mpesa_paybill_account' => 'nullable|string|max:20',

                // M-Pesa Till
                'mpesa_till_number' => 'nullable|string|max:20',

                // M-Pesa General
                'mpesa_account_reference' => 'nullable|string|max:100',

                // Bank Details
                'bank_name' => 'nullable|string|max:100',
                'bank_account_number' => 'nullable|string|max:50',
                'bank_branch' => 'nullable|string|max:100',
                'bank_swift_code' => 'nullable|string|max:20',

                // Internal
                'notes' => 'nullable|string',
                'is_active' => 'nullable|boolean',
            ]);

            $before = $supplier->only(self::PAYMENT_FIELDS);
            $wasActive = (bool) $supplier->is_active;

            $supplier->update($validated);

            DB::commit();

            $this->notifyUpdate($supplier->fresh(), $before, $wasActive);

            return response()->json([
                'message' => 'Supplier updated successfully',
                'data' => tap($supplier->fresh(), fn ($sup) => $this->attachOnboardingStatus(collect([$sup]))),
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Supplier not found'], 404);

        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e, ['input' => request()->except(['password', 'token'])]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }

    /**
     * Delete (archive) supplier
     * DELETE /program/supplier-directory/{supplier_id}
     */
    public function destroy($supplierId)
    {
        $userId = auth()->id();

        DB::beginTransaction();
        try {
            $supplier = // Only the owner's own suppliers (same scope as the directory list)
                SupplierDirectory::where('id', $supplierId)
                ->where(function ($q) use ($userId) {
                    self::visibleTo($q, $userId);
                })
                ->findOrFail($supplierId);

            // Check if supplier is assigned to any milestones
            $assignedCount = DB::table('milestone_suppliers')
                ->where('supplier_id', $supplierId)
                ->count();

            if ($assignedCount > 0) {
                return response()->json([
                    'error' => "Supplier is assigned to {$assignedCount} milestone(s) and cannot be deleted. You can deactivate instead."
                ], 422);
            }

            // Safe to delete
            $supplier->delete();

            DB::commit();

            $this->notifyRemoved($supplier);

            return response()->json([
                'message' => 'Supplier deleted successfully'
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Supplier not found'], 404);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Deactivate supplier (soft archive)
     * POST /program/supplier-directory/{supplier_id}/deactivate
     */
    public function deactivate($supplierId)
    {
        $userId = auth()->id();

        DB::beginTransaction();
        try {
            // Only the owner's own suppliers (same scope as the directory list)
            $supplier = SupplierDirectory::where('id', $supplierId)
                ->where(function ($q) use ($userId) {
                    self::visibleTo($q, $userId);
                })
                ->findOrFail($supplierId);

            $supplier->update(['is_active' => false]);

            DB::commit();

            $this->notifyStatusChange($supplier, false);

            return response()->json([
                'message' => 'Supplier deactivated successfully',
                'data' => $supplier->fresh()
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Supplier not found'], 404);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /**
     * Reactivate supplier
     * POST /program/supplier-directory/{supplier_id}/activate
     */
    public function activate($supplierId)
    {
        $userId = auth()->id();

        DB::beginTransaction();
        try {
            // Only the owner's own suppliers (same scope as the directory list)
            $supplier = SupplierDirectory::where('id', $supplierId)
                ->where(function ($q) use ($userId) {
                    self::visibleTo($q, $userId);
                })
                ->findOrFail($supplierId);

            $supplier->update(['is_active' => true]);

            DB::commit();

            $this->notifyStatusChange($supplier, true);

            return response()->json([
                'message' => 'Supplier activated successfully',
                'data' => $supplier->fresh()
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Supplier not found'], 404);

        } catch (\Exception $e) {
            DB::rollBack();
            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    private const PAYMENT_FIELDS = [
        'payment_method', 'lipr_wallet', 'lipr_mobile_number',
        'mpesa_paybill_number', 'mpesa_paybill_account', 'mpesa_till_number', 'mpesa_account_reference',
        'bank_name', 'bank_account_number', 'bank_branch', 'bank_swift_code',
    ];

    private const PAYMENT_LABELS = [
        'mpesa_lipr'    => 'Tujitume Wallet Transfer',
        'mpesa_paybill' => 'M-Pesa Paybill',
        'mpesa_till'    => 'M-Pesa Till',
        'mpesa_mobile'  => 'M-Pesa Mobile',
        'bank_transfer' => 'Bank Transfer',
        'other'         => 'Other',
    ];


    /**
     * Tujitume service providers anyone building a supplier directory can look through (entrepreneurs
     * included). Nothing is listed until something is typed; searches by email, name or city, a page at a time.
     * GET /programs/supplier-directory/providers?search=&page=&per_page=
     */
    public function providers(Request $request)
    {
        try {
            $search = trim((string) $request->query('search', ''));
            $perPage = min(max((int) $request->query('per_page', 10), 1), 50);
            $page = max((int) $request->query('page', 1), 1);

            if ($search === '') {
                return response()->json([
                    'data' => [],
                    'meta' => ['page' => $page, 'per_page' => $perPage, 'has_more' => false],
                ], 200);
            }

            $like = '%' . $search . '%';
            $users = User::where('user_type_id', 3)
                ->where('id', '!=', auth()->id())
                ->where(function ($q) use ($like) {
                    $q->where('email', 'like', $like)
                        ->orWhere('display_name', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like])
                        ->orWhere('city', 'like', $like);
                })
                ->orderBy('first_name')
                ->orderBy('id')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage + 1) // one more than a page, to know whether there is a next page
                ->get(['id', 'first_name', 'last_name', 'display_name', 'email', 'phone', 'image', 'city', 'country']);

            $hasMore = $users->count() > $perPage;
            $users = $users->take($perPage)->values();

            // Already in this person's directory (matched by email)
            $added = SupplierDirectory::where(fn ($q) => self::directoryOf($q, (int) auth()->id()))
                ->pluck('email')
                ->map(fn($email) => strtolower((string) $email))
                ->all();

            $servicesByUser = \App\Models\Services\Services::whereIn('user_id', $users->pluck('id'))
                ->get(['id', 'user_id', 'name', 'category'])
                ->groupBy('user_id');

            return response()->json([
                'data' => $users->map(fn(User $user) => [
                    'id' => $user->id,
                    'name' => $user->display_name ?: trim($user->first_name . ' ' . $user->last_name),
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'image' => $user->image,
                    'location' => collect([$user->city, $user->country])->filter()->implode(', '),
                    'added' => in_array(strtolower((string) $user->email), $added, true),
                    'services' => ($servicesByUser->get($user->id) ?? collect())
                        ->map(fn($service) => ['id' => $service->id, 'name' => $service->name, 'category' => $service->category])
                        ->values(),
                ])->values(),
                'meta' => ['page' => $page, 'per_page' => $perPage, 'has_more' => $hasMore],
            ], 200);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['search' => $request->query('search')]);
            return response()->json(['message' => 'Something went wrong, please try again later.'], 500);
        }
    }
    
    /**
     * What the supplier drawer shows about how a supplier is paid: their milestones, how many payments reached them
     * and how much, when the last one was, the way they were paid most (from the payments themselves), and whether
     * they have a Tujitume wallet of their own (when they use Tujitume).
     */
    private function attachPaymentHistory(SupplierDirectory $supplier): void
    {
        $links = \App\Models\Programs\MilestoneSupplier::where('supplier_id', $supplier->id)->pluck('id');
        $paid = \App\Models\Programs\Disbursement::whereIn('supplier_id', $links)->where('status', 'completed');
        $mostUsed = (clone $paid)->whereNotNull('payment_method')->select('payment_method', DB::raw('COUNT(*) as uses'))
            ->groupBy('payment_method')->orderByDesc('uses')->value('payment_method');
        $account = $supplier->account_id ? User::find($supplier->account_id, ['id', 'lipr_wallet']) : null;

        $supplier->setAttribute('payment_history', [
            'milestones' => $links->count(),
            'payments' => (clone $paid)->count(),
            'total_paid' => round((float) (clone $paid)->sum('amount'), 2),
            'last_paid_at' => (clone $paid)->max('disbursed_at'),
            'most_used_method' => $mostUsed,
            'has_tujitume_wallet' => filled($account?->lipr_wallet),
        ]);
    }

    /**
     * Adds `status` to each supplier: "onboarded" once the supplier has a Tujitume
     * account (matched by email), otherwise "invited". One query for the whole page.
     */
    private function attachOnboardingStatus($suppliers): void
    {
        $emails = $suppliers->pluck('email')->filter()->map(fn ($e) => strtolower($e))->unique()->values()->all();
        $registered = [];
        if ($emails) {
            foreach (array_chunk($emails, 1000) as $batch) { // a whole-directory export stays a few queries, never one per row
                foreach (User::whereIn(DB::raw('LOWER(email)'), $batch)->get(['id', 'email', 'image']) as $user) {
                    $registered[strtolower($user->email)] = $user;
                }
            }
        }

        foreach ($suppliers as $supplier) {
            $account = $registered[strtolower((string) $supplier->email)] ?? null;
            $accountId = $supplier->user_id ?: $account?->id;
            $supplier->setAttribute('status', $accountId ? 'onboarded' : 'invited');
            $supplier->setAttribute('onboarded', (bool) $accountId);
            $supplier->setAttribute('account_id', $accountId ? (int) $accountId : null);
            $supplier->setAttribute('account_image', $account?->image);
        }
    }

    /**
     * Email branding for the organisation sending the email. When the organisation has no saved
     * logo/colours, the email still carries its name (header, sender, footer) instead of Tujitume's.
     */
    private function brandFor($user): array
    {
        $brand = EmailBrand::forUser($user);
        if (empty($brand['custom'])) {
            $brand['custom'] = true;
            $brand['name']   = $this->orgName($user);
        }

        return $brand;
    }

    private function orgName($user): string
    {
        return $user->organization?->display_name
            ?: $user->organization?->name
            ?: $user->display_name
            ?: trim($user->first_name . ' ' . $user->last_name);
    }

    private function supplierAccountId(SupplierDirectory $supplier)
    {
        return $supplier->user_id
            ?: User::whereRaw('LOWER(email) = ?', [strtolower((string) $supplier->email)])->value('id');
    }

    /** In-app notification for the supplier, when they already have an account. */
    private function notifySupplier(SupplierDirectory $supplier, string $text): void
    {
        try {
            if ($receiverId = $this->supplierAccountId($supplier)) {
                (new NotificationService())->create($receiverId, auth()->id(), $text, 'overview/account', 'supplier');
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e);
        }
    }

    /** Email (branded as the organisation) and in-app notification telling the supplier what changed. */
    private function notifyChange(SupplierDirectory $supplier, string $subject, string $title, string $message, array $details = [], bool $showAction = true): void
    {
        $adder = auth()->user();

        (new EmailService())->send(
            $subject,
            'programs.supplier_update',
            [
                'brand'         => $this->brandFor($adder),
                'title'         => $title,
                'recipientName' => $supplier->contact_person ?: $supplier->legal_name,
                'org_name'      => $this->orgName($adder),
                'summary'       => $message,
                'details'       => $details,
                'onboarded'     => (bool) $this->supplierAccountId($supplier),
                'show_action'   => $showAction,
            ],
            $supplier->email
        );

        $this->notifySupplier($supplier, $message);
    }

    private function notifyStatusChange(SupplierDirectory $supplier, bool $active): void
    {
        try {
            $orgName = $this->orgName(auth()->user());

            $this->notifyChange(
                $supplier,
                $active ? "You've been reactivated as a supplier at {$orgName}" : "You've been deactivated as a supplier at {$orgName}",
                $active ? 'Reactivated as a supplier' : 'Deactivated as a supplier',
                $active
                    ? "{$orgName} has reactivated {$supplier->legal_name} as a supplier. You can receive payments from them again."
                    : "{$orgName} has deactivated {$supplier->legal_name} as a supplier. You will not receive new payments from them unless they reactivate you.",
                ['Supplier' => $supplier->legal_name, 'Status' => $active ? 'Active' : 'Inactive']
            );
        } catch (\Throwable $e) {
            ErrorLogService::report($e);
        }
    }

    private function notifyRemoved(SupplierDirectory $supplier): void
    {
        try {
            $orgName = $this->orgName(auth()->user());

            $this->notifyChange(
                $supplier,
                "You've been removed as a supplier at {$orgName}",
                'Removed as a supplier',
                "{$orgName} has removed {$supplier->legal_name} from their supplier list. You will not receive further payments from them through Tujitume.",
                ['Supplier' => $supplier->legal_name],
                false
            );
        } catch (\Throwable $e) {
            ErrorLogService::report($e);
        }
    }

    private function notifyUpdate(SupplierDirectory $supplier, array $before, bool $wasActive): void
    {
        try {
            if ($wasActive !== (bool) $supplier->is_active) {
                $this->notifyStatusChange($supplier, (bool) $supplier->is_active);
            }

            if ($before != $supplier->only(self::PAYMENT_FIELDS)) {
                $orgName = $this->orgName(auth()->user());
                $this->notifyChange(
                    $supplier,
                    "{$orgName} updated your payment details",
                    'Payment details updated',
                    "{$orgName} has updated the payment details on file for {$supplier->legal_name}. If this is not what you expected, please contact them.",
                    array_merge(['Supplier' => $supplier->legal_name], $this->describePayment($supplier))
                );
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e);
        }
    }

    /** Payment details for the email, with account numbers masked to the last four digits. */
    private function describePayment(SupplierDirectory $s): array
    {
        $mask = fn ($v) => $v ? str_repeat('•', max(strlen($v) - 4, 0)) . substr($v, -4) : null;

        $rows = ['Payment method' => self::PAYMENT_LABELS[$s->payment_method] ?? $s->payment_method];
        $rows += match ($s->payment_method) {
            'mpesa_mobile'  => ['Mobile number' => $mask($s->lipr_mobile_number)],
            'mpesa_lipr'    => ['Tujitume wallet' => $mask($s->lipr_wallet)],
            'mpesa_paybill' => ['Paybill number' => $s->mpesa_paybill_number, 'Account number' => $mask($s->mpesa_paybill_account)],
            'mpesa_till'    => ['Till number' => $s->mpesa_till_number],
            'bank_transfer' => ['Bank' => $s->bank_name, 'Account number' => $mask($s->bank_account_number), 'Branch' => $s->bank_branch],
            default         => [],
        };

        return array_filter($rows, fn ($v) => $v !== null && $v !== '');
    }

    public function assignToMilestone(Request $request, ProgramMilestone $milestone)
    {
        DB::beginTransaction();

        try {
            if(!$milestone->application){
                DB::rollBack();
                return response()->json([
                    'message' => 'No application found for this milestone.'
                ], 404);
            }
            $applicantId = $milestone->application->user_id;

            $application = $milestone->application;
            $isOwner = \App\Service\Program\ProgramAccess::owns($application->program);
            $isApplicant = (int) $applicantId === (int) auth()->id();
            if (!$isOwner && !$isApplicant) {
                DB::rollBack();
                return response()->json(['message' => 'Unauthorized'], 403);
            }
            if ($application->funding_setup_status === 'completed') {
                DB::rollBack();
                return response()->json(['message' => 'Funding setup is completed. Suppliers cannot be added.'], 403);
            }
            if ($isApplicant && $application->funding_setup_status !== 'awaiting_applicant_revision') {
                DB::rollBack();
                return response()->json(['message' => 'Suppliers can only be added while the plan is being prepared or revised.'], 403);
            }
            $addedBy = $isOwner ? 'program_owner' : 'applicant';

            // 🔐 Authorization - only program owner or applicant can assign suppliers to a milestone
            if ($isApplicant) {

                if (!$milestone->canApplicantEdit('can_add_suppliers')) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'You are not permitted to add suppliers to this milestone'
                    ], 403);
                }
            }


            // ✅ Validation
            $validated = $request->validate([
                'supplier_id' => ['required', 'integer', 'exists:supplier_directories,id' ],
                'payment_route' => ['required', Rule::in(['direct_to_supplier', 'split', 'direct_to_applicant'])
                ],
                'quoted_amount' => ['required', 'numeric', 'min:0'],

                'assignment_type' => ['nullable', Rule::in(['primary', 'approved', 'preferred']) ],
            ]);

            if ((float) $validated['quoted_amount'] > (float) $milestone->amount) {
                throw ValidationException::withMessages([
                    'quoted_amount' => [
                        'The quoted amount cannot exceed the milestone amount of ' . number_format((float) $milestone->amount, 2, '.', '') . '.',
                    ],
                ]);
            }

            // A deactivated supplier is hidden from the deal room; their account is untouched
            $directoryEntry = SupplierDirectory::find($validated['supplier_id']);
            if ($directoryEntry && ! (bool) ($directoryEntry->is_active ?? true)) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'This supplier is deactivated. Activate them in the supplier directory before assigning them to a milestone.'
                ], 422);
            }

            $exists = MilestoneSupplier::where('milestone_id', $milestone->id)
                ->where('supplier_id', $validated['supplier_id'])->exists();

            if ($exists) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Supplier already assigned to this milestone'
                ], 422);
            }

            // Update record
            $supplier = MilestoneSupplier::create([
                'milestone_id'   => $milestone->id,
                'supplier_id'     =>$validated['supplier_id'],
                'assignment_type'=> $validated['assignment_type'] ?? 'approved',
                'payment_route'  => $validated['payment_route'],
                'quoted_amount'      => $validated['quoted_amount'],
                'added_by'       => $addedBy,
            ]);

            DB::commit();

            $this->notifyMilestoneSupplierAssigned($directoryEntry, $milestone, $supplier);

            return response()->json([
                'success' => true,
                'message' => 'Supplier assigned successfully',
                'data' => $supplier
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {

            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {

            DB::rollBack();

            ErrorLogService::report($e);
            return response()->json(['message' => 'Something went wrong'], 500);
        }
    }

    /** Notify the supplier after the milestone assignment has been committed. */
    private function notifyMilestoneSupplierAssigned(
        SupplierDirectory $directoryEntry,
        ProgramMilestone $milestone,
        MilestoneSupplier $assignment
    ): void {
        try {
            $application = $milestone->application;
            $program = $application?->program;
            $actor = auth()->user();
            $data = [
                'program_id' => $application?->program_id,
                'application_id' => $application?->id,
                'program_title' => $program?->program_title ?? 'the program',
                'milestone_id' => $milestone->id,
                'milestone_number' => $milestone->sequence_order,
                'supplier_name' => $directoryEntry->legal_name,
                'recipientName' => $directoryEntry->contact_person ?: $directoryEntry->legal_name,
                'org_name' => $actor ? $this->orgName($actor) : 'The program team',
                'quoted_amount' => $assignment->quoted_amount,
            ];

            $accountId = $this->supplierAccountId($directoryEntry);
            $supplierUser = $accountId ? User::find($accountId) : null;
            if ($supplierUser) {
                (new ProgramNotificationService())->send('supplier.added', [$supplierUser], $data);
                return;
            }

            if ($directoryEntry->email) {
                (new EmailService())->send(
                    'You Have Been Added to a Milestone',
                    'programs.supplier_added',
                    $data + ['brand' => EmailBrand::forData($data)],
                    $directoryEntry->email
                );
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, [
                'milestone_id' => $milestone->id,
                'milestone_supplier_id' => $assignment->id,
                'supplier_id' => $directoryEntry->id,
            ]);
        }
    }

}
