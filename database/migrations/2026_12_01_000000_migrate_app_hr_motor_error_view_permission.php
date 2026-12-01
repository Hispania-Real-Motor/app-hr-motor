<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LEGACY_PERMISSION = 'app-hr-motor-errors.unresolved-salesforce-users.view';

    private const GENERAL_PERMISSION = 'app-hr-motor-errors.view';

    public function up(): void
    {
        DB::transaction(function (): void {
            $legacyGrants = DB::table('admin_permission_grants')
                ->where('permission_key', self::LEGACY_PERMISSION)
                ->get();

            foreach ($legacyGrants as $legacyGrant) {
                if ((bool) $legacyGrant->is_revoked) {
                    DB::table('admin_permission_grants')->where('id', $legacyGrant->id)->delete();

                    continue;
                }

                $matchingGeneralGrant = DB::table('admin_permission_grants')
                    ->where('permission_key', self::GENERAL_PERMISSION)
                    ->when($legacyGrant->user_id === null, fn ($query) => $query->whereNull('user_id'), fn ($query) => $query->where('user_id', $legacyGrant->user_id))
                    ->when($legacyGrant->group_id === null, fn ($query) => $query->whereNull('group_id'), fn ($query) => $query->where('group_id', $legacyGrant->group_id))
                    ->when($legacyGrant->group_role === null, fn ($query) => $query->whereNull('group_role'), fn ($query) => $query->where('group_role', $legacyGrant->group_role))
                    ->first();

                if ($matchingGeneralGrant) {
                    if ((bool) $matchingGeneralGrant->is_revoked) {
                        DB::table('admin_permission_grants')
                            ->where('id', $matchingGeneralGrant->id)
                            ->update(['is_revoked' => false, 'updated_at' => now()]);
                    }

                    DB::table('admin_permission_grants')->where('id', $legacyGrant->id)->delete();

                    continue;
                }

                DB::table('admin_permission_grants')
                    ->where('id', $legacyGrant->id)
                    ->update([
                        'permission_key' => self::GENERAL_PERMISSION,
                        'updated_at' => now(),
                    ]);
            }
        });
    }

    public function down(): void
    {
        // The specific permission is intentionally not restored. It is no
        // longer part of the permission catalogue.
    }
};
