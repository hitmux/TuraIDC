<?php

declare(strict_types=1);

use App\Support\AdminPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        $roles = DB::table('roles')
            ->whereNotIn('name', AdminPermissions::builtInRoleNames())
            ->select(['id', 'permissions'])
            ->lazyById();

        foreach ($roles as $role) {
            $permissions = json_decode((string) $role->permissions, true);
            if (! is_array($permissions)
                || ! in_array(AdminPermissions::PRODUCT_LIST, $permissions, true)
                || in_array(AdminPermissions::ALL, $permissions, true)
                || in_array(AdminPermissions::SERVICE_VIEW, $permissions, true)
                || in_array(AdminPermissions::SERVICE_MANAGE, $permissions, true)) {
                continue;
            }

            $permissions[] = AdminPermissions::SERVICE_VIEW;
            DB::table('roles')->where('id', $role->id)->update([
                'permissions' => json_encode(array_values($permissions), JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // 保留已回填的只读权限，避免撤销后来由管理员独立授予的权限。
    }
};
