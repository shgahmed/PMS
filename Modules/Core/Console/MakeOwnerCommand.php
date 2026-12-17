<?php

namespace Modules\Core\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Modules\Core\Database\Seeders\RolePermissionSeeder;

class MakeOwnerCommand extends Command
{
    protected $signature = 'cpms:make-owner {email : User email} {--name=Owner} {--password= : Required when the user does not exist yet}';

    protected $description = 'Give the owner role to a user (creates the user if missing).';

    public function handle(): int
    {
        $this->callSilent('db:seed', ['--class' => RolePermissionSeeder::class, '--force' => true]);

        $email = $this->argument('email');
        $user = User::where('email', $email)->first();

        if (! $user) {
            $password = $this->option('password');
            if (! $password) {
                $this->error('User not found. Pass --password=... to create it.');

                return self::FAILURE;
            }
            $user = User::create([
                'name' => $this->option('name'),
                'email' => $email,
                'password' => Hash::make($password),
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->info("User created: {$email}");
        }

        $user->forceFill(['user_type' => 'owner'])->save();
        $user->syncRoles([config('cpms.owner_role', 'owner')]);

        $this->info("{$email} is now owner.");

        return self::SUCCESS;
    }
}
