<?php

namespace App\Service\TestMode;

use App\Models\Auth\User;
use App\Models\Auth\UserSetting;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Applicant accounts for generated applications. Every account is a real entrepreneur account on one real mailbox:
 * name@domain gives name+01@domain, name+02@domain, ... (plus addressing: every email lands in name@domain). One
 * account applies once per program, so each generated application uses the next number not yet used in the program.
 */
class TestApplicants
{
    private string $local;
    private string $domain;
    /** @var array<string, User> */
    private array $existing = [];
    /** @var array<int, true> users that already applied to the program */
    private array $applied = [];
    private int $next = 1;

    /** @param ?string $phone the tester's own phone for every account (never a made-up number: payouts and messages may use it) */
    public function __construct(string $baseEmail, private Program $program, private string $password, private ?string $phone = null)
    {
        $baseEmail = strtolower(trim($baseEmail));
        if (! filter_var($baseEmail, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['email' => ['Enter a real email address, e.g. qa@yourcompany.com.']]);
        }
        [$local, $domain] = explode('@', $baseEmail, 2);
        // name+tag@domain: the numbers are added to name
        $this->local = explode('+', $local, 2)[0];
        $this->domain = $domain;

        $pattern = $this->local.'+%@'.$this->domain;
        foreach (User::whereRaw('LOWER(email) LIKE ?', [$pattern])->get() as $user) {
            $this->existing[strtolower($user->email)] = $user;
        }
        $ids = array_map(fn (User $u) => $u->id, $this->existing);
        if ($ids) {
            foreach (ProgramApplication::where('program_id', $program->id)->whereIn('user_id', $ids)->pluck('user_id') as $id) {
                $this->applied[(int) $id] = true;
            }
        }
    }

    public function emailFor(int $n): string
    {
        return $this->local.'+'.str_pad((string) $n, 2, '0', STR_PAD_LEFT).'@'.$this->domain;
    }

    /**
     * The next account that has not applied to the program: an existing one of this mailbox, or a new one.
     *
     * @return array{user: User, created: bool}
     */
    public function next(TestBusiness $business): array
    {
        for ($tries = 0; $tries < 1000; $tries++, $this->next++) {
            $email = $this->emailFor($this->next);
            $user = $this->existing[$email] ?? null;
            if ($user) {
                // Only entrepreneur accounts apply; another kind of account on this address is left alone
                if ((int) $user->user_type_id !== 1 || isset($this->applied[(int) $user->id])) continue;
                $this->applied[(int) $user->id] = true;
                $this->next++;

                return ['user' => $user, 'created' => false];
            }

            [$first, $last] = array_pad(explode(' ', $business->founder, 2), 2, 'Applicant');
            $user = User::create([
                'first_name' => $first,
                'last_name' => $last,
                'email' => $email,
                'password' => Hash::make($this->password),
                'phone' => $this->phone,
                'country' => 'KE',
                'city' => $business->county,
                'user_type_id' => 1,
                'email_verified_at' => now(),
            ]);
            UserSetting::firstOrCreate(['user_id' => $user->id], ['timezone' => 'Africa/Nairobi']);
            $this->existing[$email] = $user;
            $this->applied[(int) $user->id] = true;
            $this->next++;

            return ['user' => $user, 'created' => true];
        }

        throw ValidationException::withMessages(['email' => ['No free test address left for this mailbox in this program.']]);
    }
}
