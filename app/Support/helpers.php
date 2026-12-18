<?php

use App\Models\AdminPermissionGrant;
use App\Models\User;
use Illuminate\Support\Str;

if (! function_exists('app_effective_roles')) {
    function app_effective_roles(?User $user = null): array
    {
        $user ??= auth()->user();

        if (! $user) {
            return [];
        }

        $viewerRoles = app_role_viewer_selected_roles($user);

        if ($viewerRoles !== null) {
            return $viewerRoles;
        }

        return array_values(array_unique(array_filter([
            $user->role,
            ...$user->functionalRoleKeys(),
        ])));
    }
}

if (! function_exists('app_user_has_any_role')) {
    function app_user_has_any_role(?User $user, array $roles): bool
    {
        return $user !== null && array_intersect(app_effective_roles($user), $roles) !== [];
    }
}

if (! function_exists('app_can_access_videos')) {
    function app_can_access_videos(?User $user = null): bool
    {
        return app_user_has_admin_permission($user ?? auth()->user(), 'videos.view');
    }
}

if (! function_exists('app_can_access_hr_reports')) {
    function app_can_access_hr_reports(?User $user = null): bool
    {
        return app_user_has_admin_permission($user ?? auth()->user(), 'reports.hr.view');
    }
}

if (! function_exists('app_can_access_rankings')) {
    function app_can_access_rankings(?User $user = null): bool
    {
        return app_user_has_application_permission($user ?? auth()->user(), 'rankings.view');
    }
}

if (! function_exists('app_user_has_application_permission')) {
    function app_user_has_application_permission(?User $user, string $permissionKey): bool
    {
        $definition = app_admin_permission_definitions()[$permissionKey] ?? null;

        if (! is_array($definition) || ($definition['scope'] ?? 'backoffice') !== 'application') {
            return false;
        }

        return app_user_has_admin_permission($user, $permissionKey);
    }
}

if (! function_exists('app_can_open_rankings_pages')) {
    function app_can_open_rankings_pages(?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user) {
            return false;
        }

        return app_can_access_rankings($user);
    }
}

if (! function_exists('app_can_access_web')) {
    function app_can_access_web(?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user) {
            return false;
        }

        $allowedRoles = [
            User::ROLE_ADMIN,
            User::ROLE_COMMERCIAL,
            User::ROLE_STORE_MANAGER,
            User::ROLE_CALL_CENTER,
            User::ROLE_INFORMATION_TECHNOLOGY,
            User::ROLE_MARKETING,
            User::ROLE_AREA_MANAGER,
            User::ROLE_MANAGEMENT,
        ];

        if ($user->role === User::ROLE_ADMIN) {
            return ! app_role_viewer_active($user) || in_array(app_visible_role($user), $allowedRoles, true);
        }

        return app_user_has_any_role($user, $allowedRoles);
    }
}

if (! function_exists('app_can_access_chat_beta')) {
    function app_can_access_chat_beta(?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user) {
            return false;
        }

        return (bool) $user->is_active && ! $user->isDisabled();
    }
}

if (! function_exists('app_chat_role_label')) {
    function app_chat_role_label(?User $user = null): string
    {
        $user ??= auth()->user();

        if (! $user) {
            return 'Usuario';
        }

        return $user->chat_role_label;
    }
}

if (! function_exists('app_can_access_reviews')) {
    function app_can_access_reviews(?User $user = null): bool
    {
        return app_user_has_admin_permission($user ?? auth()->user(), 'reviews.view');
    }
}

if (! function_exists('app_can_access_curriculums')) {
    function app_can_access_curriculums(?User $user = null): bool
    {
        return app_user_has_admin_permission($user ?? auth()->user(), 'curricula.view');
    }
}

if (! function_exists('app_can_access_tickets')) {
    function app_can_access_tickets(?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user) {
            return false;
        }

        return app_visible_role($user) === User::ROLE_ADMIN
            || app_user_has_any_role($user, [User::ROLE_INFORMATION_TECHNOLOGY])
            || app_can_assign_tickets($user);
    }
}

if (! function_exists('app_can_see_tickets_navigation')) {
    function app_can_see_tickets_navigation(?User $user = null): bool
    {
        return app_can_access_tickets($user);
    }
}

if (! function_exists('app_can_access_tools_management')) {
    function app_can_access_tools_management(?User $user = null): bool
    {
        return app_user_has_admin_permission($user ?? auth()->user(), 'tools.manage');
    }
}

if (! function_exists('app_can_assign_tickets')) {
    function app_can_assign_tickets(?User $user = null): bool
    {
        return app_user_has_admin_permission($user ?? auth()->user(), 'tickets-it.assign');
    }
}

if (! function_exists('app_can_view_ticket_reports')) {
    function app_can_view_ticket_reports(?User $user = null): bool
    {
        return app_user_has_admin_permission($user ?? auth()->user(), 'tickets-it.reports.view');
    }
}

if (! function_exists('app_admin_permission_definitions')) {
    function app_admin_permission_definitions(): array
    {
        return config('admin_permissions.permissions', []);
    }
}

if (! function_exists('app_admin_permission_keys')) {
    function app_admin_permission_keys(): array
    {
        return array_keys(app_admin_permission_definitions());
    }
}

if (! function_exists('app_backoffice_permission_keys')) {
    function app_backoffice_permission_keys(): array
    {
        $applicationOnlyPermissions = [
            'roles.view',
            'tickets-it.assign',
            'tickets-it.reports.view',
            'call-audits.view',
        ];

        return collect(app_admin_permission_definitions())
            ->reject(fn (array $definition, string $permissionKey): bool => in_array($permissionKey, $applicationOnlyPermissions, true))
            ->reject(fn (array $definition): bool => ($definition['scope'] ?? 'backoffice') !== 'backoffice')
            ->keys()
            ->all();
    }
}

if (! function_exists('app_default_admin_permissions_for')) {
    function app_default_admin_permissions_for(?User $user = null): array
    {
        $user ??= auth()->user();

        if (! $user) {
            return [];
        }

        if ($user->role === User::ROLE_ADMIN) {
            return app_admin_permission_keys();
        }

        return collect(app_admin_permission_definitions())
            ->filter(function (array $definition) use ($user): bool {
                return array_intersect(
                    array_values(array_filter([$user->role, ...$user->functionalRoleKeys()])),
                    $definition['default_roles'] ?? [],
                ) !== [];
            })
            ->keys()
            ->values()
            ->all();
    }
}

if (! function_exists('app_user_has_admin_permission')) {
    function app_user_has_admin_permission(?User $user, string $permissionKey): bool
    {
        if (! $user) {
            return false;
        }

        $viewerRoles = app_role_viewer_selected_roles($user);

        if ($viewerRoles !== null) {
            return app_effective_permission_for_roles($viewerRoles, $permissionKey);
        }

        return app_user_has_admin_permission_for_real_identity($user, $permissionKey);
    }
}

if (! function_exists('app_user_has_admin_permission_for_real_identity')) {
    function app_user_has_admin_permission_for_real_identity(?User $user, string $permissionKey): bool
    {
        if (! $user) {
            return false;
        }

        if (! in_array($permissionKey, app_admin_permission_keys(), true)) {
            return false;
        }

        if ($user->role === User::ROLE_ADMIN) {
            return true;
        }

        if ($user->adminPermissionGrants()
            ->where('permission_key', $permissionKey)
            ->where('is_revoked', false)
            ->exists()) {
            return true;
        }

        $roles = array_values(array_filter([
            $user->role,
            ...$user->functionalRoleKeys(),
        ], static fn (?string $role): bool => filled($role)));
        $roleOverrides = AdminPermissionGrant::query()
            ->where('permission_key', $permissionKey)
            ->whereIn('group_role', $roles)
            ->get(['group_role', 'is_revoked']);

        if ($roleOverrides->contains('is_revoked', true)) {
            return false;
        }

        if ($roleOverrides->contains('is_revoked', false)) {
            return true;
        }

        return in_array($permissionKey, app_default_admin_permissions_for($user), true);
    }
}

if (! function_exists('app_role_has_admin_permission')) {
    function app_role_has_admin_permission(?string $role, string $permissionKey): bool
    {
        if (! is_string($role) || $role === '') {
            return false;
        }

        if (! in_array($permissionKey, app_admin_permission_keys(), true)) {
            return false;
        }

        if ($role === User::ROLE_ADMIN) {
            return true;
        }

        $override = AdminPermissionGrant::query()
            ->where('permission_key', $permissionKey)
            ->where('group_role', $role)
            ->first(['is_revoked']);

        if ($override?->is_revoked) {
            return false;
        }

        if ($override) {
            return true;
        }

        $definition = app_admin_permission_definitions()[$permissionKey] ?? [];
        $defaultRoles = $definition['default_roles'] ?? [];

        if (in_array($role, $defaultRoles, true)) {
            return true;
        }

        return AdminPermissionGrant::query()
            ->where('permission_key', $permissionKey)
            ->where('group_role', $role)
            ->exists();
    }
}

if (! function_exists('app_user_has_any_admin_permission')) {
    function app_user_has_any_admin_permission(?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user) {
            return false;
        }

        return collect(app_backoffice_permission_keys())
            ->contains(fn (string $permissionKey): bool => app_user_has_admin_permission($user, $permissionKey));
    }
}

if (! function_exists('app_user_can_access_admin_panel')) {
    function app_user_can_access_admin_panel(?User $user = null): bool
    {
        $user ??= auth()->user();

        return app_user_has_any_admin_permission($user);
    }
}

if (! function_exists('app_user_can_view_admin_logs')) {
    function app_user_can_view_admin_logs(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && $user->role === User::ROLE_ADMIN;
    }
}

if (! function_exists('app_user_can_manage_admin_tool')) {
    function app_user_can_manage_admin_tool(?User $user, string $permissionKey): bool
    {
        return app_user_has_admin_permission($user, $permissionKey);
    }
}

if (! function_exists('app_user_can_manage_admin_permissions')) {
    function app_user_can_manage_admin_permissions(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && $user->role === User::ROLE_ADMIN;
    }
}

if (! function_exists('app_admin_permission_key_for_route')) {
    function app_admin_permission_key_for_route(?string $routeName): ?string
    {
        if (! is_string($routeName) || $routeName === '') {
            return null;
        }

        return match (true) {
            Str::startsWith($routeName, ['users.']) => 'users.manage',
            Str::startsWith($routeName, ['dealerships.']) => 'dealerships.manage',
            Str::startsWith($routeName, ['tickets.reports']) => 'tickets-it.reports.view',
            Str::startsWith($routeName, ['tickets.assign']) => 'tickets-it.assign',
            Str::startsWith($routeName, ['tickets.']) => 'tickets-it.assign',
            default => null,
        };
    }
}

if (! function_exists('app_visible_role')) {
    function app_visible_role(?User $user = null): ?string
    {
        $user ??= auth()->user();

        if (! $user) {
            return null;
        }

        $viewerRoles = app_role_viewer_selected_roles($user);

        if ($viewerRoles !== null) {
            return $viewerRoles[0] ?? null;
        }

        return $user->role;
    }
}

if (! function_exists('app_real_role')) {
    function app_real_role(?User $user = null): ?string
    {
        return ($user ?? auth()->user())?->role;
    }
}

if (! function_exists('app_role_viewer_active')) {
    function app_role_viewer_active(?User $user = null): bool
    {
        $user ??= auth()->user();

        return app_role_viewer_selected_roles($user) !== null;
    }
}

if (! function_exists('app_visible_role_label')) {
    function app_visible_role_label(?User $user = null): string
    {
        $viewerRoles = app_role_viewer_selected_roles($user);
        if ($viewerRoles !== null) {
            return collect($viewerRoles)
                ->map(fn (string $role): string => User::roleLabels()[$role] ?? $role)
                ->implode(' · ');
        }

        return User::roleLabels()[app_visible_role($user)] ?? 'Admin';
    }
}

if (! function_exists('app_role_viewer_enabled')) {
    function app_role_viewer_enabled(?User $user = null): bool
    {
        $user ??= auth()->user();

        return app_user_has_admin_permission_for_real_identity($user, 'roles.view');
    }
}

if (! function_exists('app_role_viewer_options')) {
    function app_role_viewer_options(?User $user = null): array
    {
        $user ??= auth()->user();

        if (! $user) {
            return [];
        }

        if (! app_role_viewer_enabled($user)) {
            return [];
        }

        $options = $user->role === User::ROLE_ADMIN
            ? User::roleLabels()
            : User::extraRoleLabels();

        foreach (app_role_viewer_combination_options($user) as $key => $label) {
            $options[$key] = $label;
        }

        return $options;
    }
}

if (! function_exists('app_role_viewer_selected_role')) {
    function app_role_viewer_selected_role(?User $user = null): ?string
    {
        $user ??= auth()->user();

        if (! $user || ! app_role_viewer_enabled($user)) {
            return null;
        }

        $viewerRole = session('role_viewer.active_role');
        $allowedRoles = array_keys(app_role_viewer_options($user));

        return is_string($viewerRole) && in_array($viewerRole, $allowedRoles, true)
            ? $viewerRole
            : null;
    }
}

if (! function_exists('app_role_viewer_combination_options')) {
    function app_role_viewer_combination_options(?User $user = null): array
    {
        $user ??= auth()->user();

        if (! $user || ! app_role_viewer_enabled($user)) {
            return [];
        }

        return User::query()
            ->whereHas('functionalRoles')
            ->with('functionalRoles')
            ->get(['id', 'role'])
            ->map(function (User $candidate): ?array {
                $roles = $candidate->functionalRoleKeys();
                if (count($roles) < 2) {
                    return null;
                }

                sort($roles);
                $key = 'combo:' . $candidate->role . '|' . implode('|', $roles);
                $labels = collect($roles)
                    ->map(fn (string $role): string => User::extraRoleLabels()[$role] ?? $role)
                    ->implode(' + ');

                return [$key, (User::baseRoleLabels()[$candidate->role] ?? $candidate->role) . ' · ' . $labels];
            })
            ->filter()
            ->unique(fn (array $option): string => $option[0])
            ->sortBy(fn (array $option): string => $option[1])
            ->mapWithKeys(fn (array $option): array => [$option[0] => $option[1]])
            ->all();
    }
}

if (! function_exists('app_role_viewer_selected_roles')) {
    /** @return array<int, string>|null */
    function app_role_viewer_selected_roles(?User $user = null): ?array
    {
        $user ??= auth()->user();

        if (! $user || ! app_role_viewer_enabled($user)) {
            return null;
        }

        $activeRoles = session('role_viewer.active_roles');
        if (is_array($activeRoles) && $activeRoles !== []) {
            return array_values(array_filter($activeRoles, 'is_string'));
        }

        $activeRole = session('role_viewer.active_role');
        if (! is_string($activeRole) || ! array_key_exists($activeRole, app_role_viewer_options($user))) {
            return null;
        }

        if (str_starts_with($activeRole, 'combo:')) {
            $parts = explode('|', substr($activeRole, 6));
            return array_values(array_filter($parts, 'is_string'));
        }

        return [$activeRole];
    }
}

if (! function_exists('app_effective_permission_for_roles')) {
    function app_effective_permission_for_roles(array $roles, string $permissionKey): bool
    {
        if (! in_array($permissionKey, app_admin_permission_keys(), true)) {
            return false;
        }

        if (in_array(User::ROLE_ADMIN, $roles, true)) {
            return true;
        }

        $overrides = AdminPermissionGrant::query()
            ->where('permission_key', $permissionKey)
            ->whereIn('group_role', $roles)
            ->get(['group_role', 'is_revoked']);

        if ($overrides->contains('is_revoked', true)) {
            return false;
        }

        if ($overrides->contains('is_revoked', false)) {
            return true;
        }

        $definitions = app_admin_permission_definitions();
        $defaultRoles = $definitions[$permissionKey]['default_roles'] ?? [];

        return array_intersect($roles, $defaultRoles) !== [];
    }
}

if (! function_exists('app_salesforce_url_for')) {
    function app_salesforce_url_for(?User $user = null): string
    {
        if (app_user_has_any_role($user, [User::ROLE_STORE_MANAGER, User::ROLE_AREA_MANAGER])) {
            return 'https://hrmotor.lightning.force.com/lightning/n/Veh_culos';
        }

        return config('portal.links.tools.salesforce_comunidad');
    }
}

if (! function_exists('app_it_support_url_for')) {
    function app_it_support_url_for(?User $user = null): string
    {
        return route('it-tickets.index');
    }
}
