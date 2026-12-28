<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ApiAbility;
use App\Enums\Permission;
use App\Enums\TeamRole;
use App\Events\Account\AccountSessionsEnded;
use App\Notifications\ResetPasswordNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use SensitiveParameter;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $email_vouched_at set instead of email_verified_at when the account came from a copied invitation link: it opens the dashboard and proves nothing (docs/09 R10)
 * @property string|null $pending_email an e-mail change waiting for the new address to be confirmed (docs/09 R10)
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property Carbon|null $last_signed_in_at shown on Settings → Members to owners and admins (D124)
 * @property string|null $remember_token
 * @property int $session_epoch bumped on credential changes; older sessions are signed out (EnsureSessionIsCurrent)
 * @property int|null $current_team_id
 * @property bool $is_instance_owner
 * @property int|null $robot_team_id
 * @property int|null $robot_created_by_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team|null $currentTeam
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
final class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_instance_owner' => false,
        // A person, unless a robot token created it (docs/16 §1.4).
        'robot_team_id' => null,
        'session_epoch' => 0,
        'pending_email' => null,
        'email_vouched_at' => null,
    ];

    /**
     * Bumped by every membership write in this process (Membership's model
     * events), so a memoized role never outlives a change.
     */
    private static int $membershipVersion = 0;

    /**
     * Per-instance memo of team roles (team id => role|null); never persisted.
     *
     * @var array<int, TeamRole|null>
     */
    private array $teamRoles = [];

    private int $teamRolesVersion = 0;

    /**
     * Per-instance memo of individually granted permissions (team id => list).
     *
     * @var array<int, list<Permission>>
     */
    private array $teamGrants = [];

    /**
     * @return BelongsToMany<Team, $this, Membership, 'membership'>
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'team_user')
            ->using(Membership::class)
            ->as('membership')
            ->withPivot(['id', 'public_id', 'role'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function currentTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'current_team_id');
    }

    /**
     * A robot's team (docs/16 §1.4); null for people.
     *
     * @return BelongsTo<Team, $this>
     */
    public function robotTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'robot_team_id');
    }

    /**
     * Who created the robot; null for people and once that account is gone.
     *
     * @return BelongsTo<self, $this>
     */
    public function robotCreator(): BelongsTo
    {
        return $this->belongsTo(self::class, 'robot_created_by_id');
    }

    /**
     * A team-owned robot identity behind a robot token (docs/16 §1.4,
     * docs/09 R45): no membership, never signs in.
     */
    public function isRobot(): bool
    {
        return $this->robot_team_id !== null;
    }

    /**
     * Subquery of the ids of every team the user belongs to, for scoping
     * lookups of team-owned resources (docs/09 R7). A robot belongs to its
     * team only.
     *
     * @return Builder<Membership>|Builder<Team>
     */
    public function teamIdsQuery(): Builder
    {
        if ($this->robot_team_id !== null) {
            return Team::query()->select('id')->whereKey($this->robot_team_id);
        }

        $query = Membership::query()->select('team_id')->where('user_id', $this->id);
        $token = $this->currentApiToken();

        // A token reaches its own team only (docs/16 §1.1): everything that
        // scopes through here (route bindings, lists) narrows with it.
        return $token instanceof ApiToken ? $query->where('team_id', $token->team_id) : $query;
    }

    /**
     * The API token this request authenticated with, if any (never set for
     * dashboard sessions).
     */
    public function currentApiToken(): ?ApiToken
    {
        $token = $this->currentAccessToken();

        return $token instanceof ApiToken ? $token : null;
    }

    public function roleIn(Team|int $team): ?TeamRole
    {
        $teamId = $team instanceof Team ? $team->id : $team;
        $token = $this->currentApiToken();

        if ($token instanceof ApiToken && $token->team_id !== $teamId) {
            return null;
        }

        if ($this->teamRolesVersion !== self::$membershipVersion) {
            $this->forgetTeamRoles();
        }

        // A robot has no membership: the admin role in its own team is only
        // a ceiling, its token's abilities decide (docs/16 §1.4).
        if ($this->robot_team_id !== null) {
            return $teamId === $this->robot_team_id ? TeamRole::Admin : null;
        }

        if (! array_key_exists($teamId, $this->teamRoles)) {
            $membership = Membership::query()
                ->where('team_id', $teamId)
                ->where('user_id', $this->id)
                ->first(['role', 'permissions']);

            $this->teamRoles[$teamId] = $membership?->role;
            $this->teamGrants[$teamId] = $membership?->grantedPermissions() ?? [];
        }

        return $this->teamRoles[$teamId];
    }

    /**
     * Whether the member was granted $permission individually (docs/09 R33).
     */
    private function hasGrant(int $teamId, Permission $permission): bool
    {
        return $permission->isGrantable()
            && $this->roleIn($teamId) instanceof TeamRole
            && in_array($permission, $this->teamGrants[$teamId] ?? [], true);
    }

    public function belongsToTeam(Team|int $team): bool
    {
        return $this->roleIn($team) instanceof TeamRole;
    }

    /**
     * The role's permission, narrowed by the abilities of the API token the
     * request uses (docs/16 §1.2): every policy enforces token abilities
     * through here without knowing about tokens.
     */
    public function hasTeamPermission(Team|int $team, Permission $permission): bool
    {
        $teamId = $team instanceof Team ? $team->id : $team;

        if (! $this->roleAllows($teamId, $permission)) {
            return false;
        }

        $token = $this->currentApiToken();

        // A robot outside a request (a job finishing what its token started)
        // is still narrowed by its token, and can do nothing once it is revoked.
        if (! $token instanceof ApiToken && $this->robot_team_id !== null) {
            $token = ApiToken::query()->ownedBy($this)->latest('id')->first() ?? new ApiToken(['abilities' => []]);
        }

        return ! $token instanceof ApiToken || $token->reaches($permission);
    }

    /**
     * The role's permission in $team plus individual grants, without any
     * token narrowing: the ceiling of every token this user holds there.
     */
    public function roleAllows(Team|int $team, Permission $permission): bool
    {
        $teamId = $team instanceof Team ? $team->id : $team;

        return ($this->roleIn($teamId)?->can($permission) ?? false) || $this->hasGrant($teamId, $permission);
    }

    /**
     * Whether a token of this user may have $ability in $team: their role
     * plus individual grants must allow something it does (docs/16 §1.2).
     */
    public function mayHoldAbility(Team|int $team, ApiAbility $ability): bool
    {
        $permissions = $ability->permissions();

        return array_any($permissions === [] ? [Permission::View] : $permissions, fn (Permission $permission): bool => $this->roleAllows($team, $permission));
    }

    public static function membershipsChanged(): void
    {
        self::$membershipVersion++;
    }

    /**
     * Forget memoized roles. Writes in this process do it by themselves;
     * long-lived checks call it to see changes made elsewhere.
     */
    public function forgetTeamRoles(): void
    {
        $this->teamRoles = [];
        $this->teamGrants = [];
        $this->teamRolesVersion = self::$membershipVersion;
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /**
     * The one form of an account e-mail address: trimmed and lowercase
     * (docs/09 R10). Stored, compared and unique (`lower(email)`) like this.
     */
    public static function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    /**
     * The account with this address, compared like sign-in does.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withEmail(Builder $query, string $email): void
    {
        $query->whereRaw('lower(email) = ?', [self::normalizeEmail($email)]);
    }

    /**
     * Signs out every other session of this account after a credential
     * change (docs/09 R10): the session epoch moves on and "remember me"
     * cookies stop working. The session making the change keeps going,
     * because EnsureSessionIsCurrent stores the new epoch for it after the
     * request. Their realtime subscriptions are ended too (after commit,
     * AccountSessionsEnded): Reverb never re-checks a subscription.
     */
    public function endOtherSessions(): void
    {
        $this->forceFill([
            'session_epoch' => $this->session_epoch + 1,
            'remember_token' => Str::random(60),
        ])->save();

        event(new AccountSessionsEnded($this->id));
    }

    /**
     * Queued, so forgot-password answers as fast for an existing account
     * as for an unknown address (docs/09 R10).
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /**
     * An account from a copied invitation link never gets a verification
     * link: it would prove the address and leave the password and passkeys
     * of whoever made the account. It gets a reset link (ProveAddress).
     */
    public function sendEmailVerificationNotification(): void
    {
        if ($this->email_vouched_at !== null) {
            Password::sendResetLink(['email' => $this->email]);

            return;
        }

        parent::sendEmailVerificationNotification();
    }

    /**
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: static fn (string $value): string => self::normalizeEmail($value));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_vouched_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'last_signed_in_at' => 'datetime',
            'is_instance_owner' => 'boolean',
            'session_epoch' => 'integer',
        ];
    }
}
