<?php

namespace App\Sso;

use App\Enums\WorkspaceRole;
use App\Models\AccountEvent;
use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceJoinRequest;
use App\Sso\Models\SsoIdentity;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Support\Workspaces\RoleChoice;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SsoSignIn
{
    public function signIn(WorkspaceSsoConnection $connection, SsoProfile $profile): User
    {
        self::checkUsable($connection, $profile);

        $user = $this->account($connection, $profile);

        return $this->admit($connection, $user, $profile);
    }

    public function link(WorkspaceSsoConnection $connection, SsoProfile $profile, User $user, string $proof): User
    {
        self::checkUsable($connection, $profile);
        if (Str::lower($user->email) !== $profile->email) {
            throw new SsoException('That sign-in expired. Start again.', 'The account’s email changed while linking.');
        }
        if ($user->suspended_at !== null) {
            throw new SsoException('This account has been suspended. If you think that’s a mistake, email support@serveros.com.');
        }

        DB::transaction(function () use ($connection, $profile, $user): void {
            $taken = $connection->identities()->where('subject', $profile->subject)->lockForUpdate()->first();
            if ($taken !== null && $taken->user_id !== $user->id) {
                throw new SsoException('That sign-in is linked to a different ServerOS account. Ask an admin of '.$connection->workspace->name.' for help.');
            }
            if ($taken === null && $connection->identities()->where('user_id', $user->id)->exists()) {
                throw self::linkedElsewhere($connection);
            }
            if ($taken === null) {
                $connection->identities()->create([
                    'user_id' => $user->id,
                    'subject' => $profile->subject,
                    'email' => $profile->email,
                    'last_login_at' => now(),
                ]);
            }
        });

        Activity::record($connection->workspace, 'sso.identity_link', $connection->name, user: $user, meta: [
            'email' => $profile->email,
            'proof' => $proof,
        ]);
        AccountEvent::record($user, 'sso.linked', [
            'connection' => $connection->name,
            'workspace' => $connection->workspace->name,
            'proof' => $proof,
        ]);

        return $this->admit($connection, $user, $profile);
    }

    public static function needsProof(User $user, WorkspaceSsoConnection $connection): bool
    {
        return $user->password_set_at !== null
            || $user->is_admin
            || $user->hasEnabledTwoFactorAuthentication()
            || $user->passkeys()->exists()
            || $user->socialAccounts()->exists()
            || $user->ownedWorkspaces()->exists()
            || SsoIdentity::query()->where('user_id', $user->id)->where('connection_id', '!=', $connection->id)->exists();
    }

    private static function checkUsable(WorkspaceSsoConnection $connection, SsoProfile $profile): void
    {
        $workspace = $connection->workspace;
        if (! $workspace->hasSso() || ! $connection->enabled || ! $connection->isConfigured()) {
            throw new SsoException("SSO isn’t on for {$workspace->name} right now.");
        }
        self::checkDomain($connection, $profile);
    }

    private function admit(WorkspaceSsoConnection $connection, User $user, SsoProfile $profile): User
    {
        if ($user->suspended_at !== null) {
            throw new SsoException('This account has been suspended. If you think that’s a mistake, email support@serveros.com.');
        }

        $this->membership($connection, $user, $profile);

        $connection->forceFill(['last_used_at' => now()])->save();

        return $user;
    }

    private static function linkedElsewhere(WorkspaceSsoConnection $connection): SsoException
    {
        return new SsoException(
            "Your ServerOS account is already linked to a different {$connection->name} sign-in. Ask an admin of {$connection->workspace->name} for help.",
            'The account is linked to another subject on this connection.',
        );
    }

    /** @return array{domainVerified: bool, role: string, linked: bool} */
    public function preview(WorkspaceSsoConnection $connection, SsoProfile $profile): array
    {
        $workspace = $connection->workspace;
        $choice = GroupRoles::resolve($workspace, $profile->groups) ?? $connection->defaultRole();

        return [
            'domainVerified' => self::domainVerified($connection, $profile),
            'role' => $choice->label(),
            'linked' => $connection->identities()->where('subject', $profile->subject)->exists(),
        ];
    }

    public static function domainVerified(WorkspaceSsoConnection $connection, SsoProfile $profile): bool
    {
        return $profile->domain() !== '' && $connection->servesEmail($profile->email);
    }

    public static function checkDomain(WorkspaceSsoConnection $connection, SsoProfile $profile): void
    {
        if (! self::domainVerified($connection, $profile)) {
            throw new SsoException(
                "{$profile->email} isn’t on a domain {$connection->name} signs in for at {$connection->workspace->name}, so it can’t sign in with SSO here.",
                'Domains for this connection: '.(implode(', ', $connection->servedDomains()) ?: 'none').'.',
            );
        }
    }

    private function account(WorkspaceSsoConnection $connection, SsoProfile $profile): User
    {
        for ($try = 0; ; $try++) {
            try {
                return DB::transaction(fn () => $this->findOrLink($connection, $profile));
            } catch (UniqueConstraintViolationException $e) {
                if ($try > 0) {
                    throw $e;
                }
            }
        }
    }

    private function findOrLink(WorkspaceSsoConnection $connection, SsoProfile $profile): User
    {
        $identity = $connection->identities()->where('subject', $profile->subject)->first();
        if ($identity !== null) {
            $identity->forceFill(['email' => $profile->email, 'last_login_at' => now()])->save();

            return $identity->user;
        }

        $user = User::query()->whereRaw('lower(email) = ?', [$profile->email])->first();
        if ($user !== null && $connection->identities()->where('user_id', $user->id)->exists()) {
            throw self::linkedElsewhere($connection);
        }
        if ($user !== null && self::needsProof($user, $connection)) {
            throw new SsoLinkRequired($user);
        }

        $user ??= $this->createUser($profile);
        if ($user->email_verified_at === null && Str::lower($user->email) === $profile->email) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $connection->identities()->create([
            'user_id' => $user->id,
            'subject' => $profile->subject,
            'email' => $profile->email,
            'last_login_at' => now(),
        ]);

        return $user;
    }

    private function createUser(SsoProfile $profile): User
    {
        $user = User::create([
            'name' => Str::limit($profile->name ?? Str::before($profile->email, '@'), 255, ''),
            'email' => $profile->email,
            'password' => Str::random(64),
        ]);
        $user->forceFill(['email_verified_at' => now(), 'signup_source' => ['source' => 'sso']])->save();

        return $user;
    }

    private function membership(WorkspaceSsoConnection $connection, User $user, SsoProfile $profile): void
    {
        $workspace = $connection->workspace;
        $choice = GroupRoles::resolve($workspace, $profile->groups) ?? $connection->defaultRole();

        $pivot = $workspace->members()->whereKey($user->id)->first()?->pivot;
        if ($pivot === null) {
            if ($workspace->joinRequests()->where('user_id', $user->id)->where('state', WorkspaceJoinRequest::DENIED)->exists()) {
                throw new SsoException("You’re no longer in {$workspace->name}. Ask an admin there to invite you again.");
            }

            DB::transaction(function () use ($workspace, $user, $choice): void {
                $workspace->members()->attach($user, ['role' => $choice->role->value, 'custom_role_id' => $choice->custom?->id]);
                $workspace->joinRequests()->where('user_id', $user->id)->pending()->get()->each->decide(WorkspaceJoinRequest::APPROVED, null);
            });
            Activity::record($workspace, 'member.join', user: $user, meta: [
                'role' => $choice->label(),
                'via' => 'sso',
                'connection' => $connection->name,
            ]);

            return;
        }

        if (! $connection->sync_roles || $workspace->owner_id === $user->id || $pivot->role === WorkspaceRole::Owner->value) {
            return;
        }
        if ($choice->matches($pivot->role, $pivot->custom_role_id)) {
            return;
        }

        $from = $this->label($workspace, $pivot->role, $pivot->custom_role_id);
        $workspace->members()->updateExistingPivot($user->id, [
            'role' => $choice->role->value,
            'custom_role_id' => $choice->custom?->id,
        ]);
        Activity::record($workspace, 'member.role', user: $user, meta: [
            'role' => $choice->label(),
            'from' => $from,
            'via' => 'sso_sync',
        ]);
    }

    private function label(Workspace $workspace, string $role, ?int $customRoleId): string
    {
        $custom = $customRoleId === null ? null : $workspace->customRoles()->find($customRoleId);

        return $custom !== null ? RoleChoice::of(WorkspaceRole::Viewer, $custom)->label() : (WorkspaceRole::tryFrom($role)?->label() ?? $role);
    }
}
