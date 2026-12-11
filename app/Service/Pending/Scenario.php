<?php

namespace App\Service\Pending;

use App\Models\Auth\User;
use Illuminate\Support\Facades\DB;

/**
 * One kind of waiting work for the Pending drawer. To add a case for a new feature, add ONE class that extends this
 * under Scenarios/<Area>/: it is found automatically, nothing else to register.
 *
 *   key()        a unique name, "area.what"
 *   userTypes()  the user_type_id values it applies to (null = every account)
 *   collect()    returns a list of groups built with $this->group(...) and $this->item(...)
 *
 * The rule: a scenario is something only THIS person can move on (a status waiting for their action), never something
 * merely interesting. Each item names the page that fixes it in `link` (the notification-link format, for example
 * "dashboard.programOrg.applicationsMultiRound::id=3::roundId=5"), so the person lands exactly there.
 * Item `type` values ("area.what") can be translated through the app's pendingType_* keys; without a translation
 * the English title you give is shown.
 *
 * Every item can also say WHEN it started waiting and WHO started it, so the drawer reads "Waiting since 2 days ago · from Duka Hub":
 *   since  an ISO-8601 time of the event that made this wait (report submitted, invitation sent, bid accepted, round closed, payout failed...)
 *   by     the readable name of the person / business / organization whose action started the wait; null when the system did it or it is unknown
 * Build `by` from columns already joined on the query (see withPerson / personName): never one query per row.
 * An organization's task can also say what it is about with about('program'|'application', $id, $this->item(...)).
 */
abstract class Scenario
{
    public const MAX_ITEMS = 15;

    /** The groups the drawer knows (and translates): programs, review, manage, investments, services, account. */
    public const GROUPS = ['programs', 'review', 'manage', 'investments', 'services', 'account'];

    protected User $user;
    protected int $type;
    /** The organization owner for program-team members; the person themselves otherwise. */
    protected int $ownerId;

    abstract public function key(): string;

    /** @return int[]|null */
    abstract public function userTypes(): ?array;

    /** @return array<int, array> a list of groups: ['group' => ..., 'count' => ..., 'items' => [...]] */
    abstract public function collect(): array;

    public function appliesTo(int $userType): bool
    {
        $types = $this->userTypes();

        return $types === null || in_array($userType, $types, true);
    }

    public function forUser(User $user): static
    {
        $this->user = $user;
        $this->type = (int) $user->user_type_id;
        $this->ownerId = $this->type === 4 ? (int) $user->organizationOwnerId() : (int) $user->id;

        return $this;
    }

    protected function group(string $group, $query, \Closure $map, ?int $count = null): array
    {
        $count ??= (int) (clone $query)->count();
        $items = $count > 0 ? (clone $query)->limit(self::MAX_ITEMS)->get()->map($map)->all() : [];

        return ['group' => $group, 'count' => $count, 'items' => $items];
    }

    protected function item(string $type, string $title, ?string $subtitle, string $link, $id, ?string $due = null, ?int $count = null, $since = null, ?string $by = null): array
    {
        return array_filter([
            'id' => $type.':'.$id, 'type' => $type, 'title' => $title, 'subtitle' => $subtitle, 'link' => $link,
            'due' => $due, 'count' => $count, 'since' => $this->at($since), 'by' => ($by !== null && trim($by) !== '') ? trim($by) : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Says which program or application a task is about ("program:12", "application:395"), so its "View more" can show
     * the activity behind it from the audit trail (for the owner and Super Admins). Nothing is added without an id.
     */
    protected function about(string $kind, $id, array $item): array
    {
        if (is_numeric($id) && (int) $id > 0) {
            $item['about'] = $kind.':'.(int) $id;
        }

        return $item;
    }

    protected function home(): string
    {
        return match ($this->type) {
            1 => 'dashboard.entrepreneur', 2 => 'dashboard.investor', 3 => 'dashboard.serviceProvider', 4 => 'dashboard.programOrg',
            5 => 'dashboard.capitalOrg', default => 'dashboard.reviewerGrantOrg',
        };
    }

    /** The Pending drawer itself, on one of its tabs (the drawer opens from the address on any page). */
    protected function drawer(string $tab): string
    {
        return $this->home().'?requests=1&requestsTab='.$tab;
    }

    /** Any timestamp as ISO-8601 (null stays null): the `since` of an item. */
    protected function at($value): ?string
    {
        return $value ? \Carbon\Carbon::parse($value)->toIso8601String() : null;
    }

    /**
     * Left-joins the person (and their organization) behind $column and selects their names as {alias}_first, {alias}_last,
     * {alias}_display and {alias}_org, so personName() can read them with no extra query. Pass $group for grouped queries.
     */
    protected function withPerson($query, string $alias, string $column, bool $group = false)
    {
        $query->leftJoin("users as {$alias}", "{$alias}.id", '=', $column)->leftJoin("organizations as {$alias}_o", "{$alias}_o.id", '=', "{$alias}.organization_id");
        $cols = ["{$alias}.first_name as {$alias}_first", "{$alias}.last_name as {$alias}_last", "{$alias}.display_name as {$alias}_display", "{$alias}_o.name as {$alias}_org"];
        $query->addSelect($cols);
        if ($group) $query->groupBy("{$alias}.first_name", "{$alias}.last_name", "{$alias}.display_name", "{$alias}_o.name");

        return $query;
    }

    /** The readable name read from a withPerson() join: the organization's name first when $org, otherwise the person's. */
    protected function personName($row, string $alias, bool $org = false): ?string
    {
        $person = trim(($row->{$alias.'_first'} ?? '').' '.($row->{$alias.'_last'} ?? '')) ?: ($row->{$alias.'_display'} ?? null);
        $organization = $row->{$alias.'_org'} ?? null;

        return ($org ? ($organization ?: $person) : ($person ?: $organization)) ?: null;
    }

    protected function date($value): ?string
    {
        return $value ? \Illuminate\Support\Carbon::parse($value)->toDateString() : null;
    }

    protected function ownerPrograms()
    {
        // ISSUE-38: the organization's programs, whoever on the team created them
        return DB::table('programs')->whereIn('id', \App\Models\Programs\Program::ofOrganization($this->user)->select('id'));
    }

    protected function applications()
    {
        return DB::table('program_applications as a')->join('programs as p', 'p.id', '=', 'a.program_id')->where('a.user_id', $this->user->id);
    }

    protected function bookingsLink(bool $asProvider): string
    {
        return match (true) {
            $this->type === 3 => $asProvider ? 'dashboard.serviceProvider.serviceBookings' : 'dashboard.serviceProvider.myBookings',
            $this->type === 1 => 'dashboard.entrepreneur.bookings',
            $this->type === 2 => 'dashboard.investor.bookings', $this->type === 4 => 'dashboard.grantOrg.bookings', $this->type === 5 => 'dashboard.capitalOrg.bookings',
            default => $this->home(),
        };
    }
}
