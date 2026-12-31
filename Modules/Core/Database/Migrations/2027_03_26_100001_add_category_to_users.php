<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\PermissionCatalog;

/** Staff / Management / Customer is kept on the user, so it can be changed apart from the roles. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('category', 20)->nullable()->after('user_type');
        });

        $roles = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', (new App\Models\User)->getMorphClass())
            ->get(['model_has_roles.model_id', 'roles.name'])
            ->groupBy('model_id');

        foreach (DB::table('users')->pluck('id') as $id) {
            $names = ($roles[$id] ?? collect())->pluck('name')->values()->all();
            DB::table('users')->where('id', $id)->update(['category' => PermissionCatalog::categoryOf($names)]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('category');
        });
    }
};
