<?php

namespace App\Console\Commands;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class BootstrapAdministrator extends Command
{
    protected $signature = 'dashboard:bootstrap-admin';
    protected $description = 'Initialize a new Dashboard database from deployer input on stdin';

    public function handle(): int
    {
        $request = json_decode(stream_get_contents(STDIN, 4097), true);
        if (!is_array($request) || Validator::make($request, ['dataset_id' => 'required|uuid'])->fails()) {
            return self::FAILURE;
        }

        // Never print the request or include it in a validation exception.
        $state = DB::transaction(function () use ($request) {
            $receipt = DB::table('dashboard_bootstrap')->find(1);
            if ($receipt) {
                return $receipt->dataset_id === $request['dataset_id'] ? 'initialized' : 'conflict';
            }
            if (User::exists()) {
                return 'conflict';
            }
            if (!isset($request['password'])) {
                return 'empty';
            }
            if (Validator::make($request, [
                'name' => 'required|string|max:191',
                'email' => 'required|string|email:rfc|max:254',
                'password' => 'required|string|regex:/^[A-Za-z0-9_-]{43}$/',
            ])->fails()) {
                return 'invalid';
            }

            // The singleton key arbitrates competing initializers. A failed
            // insert of either row rolls the entire transaction back.
            DB::table('dashboard_bootstrap')->insert(['id' => 1, 'dataset_id' => $request['dataset_id']]);
            $user = new User([
                'name' => $request['name'],
                'email' => $request['email'],
                'password' => Hash::make($request['password']),
                'profile' => UserType::Administrator,
            ]);
            $user->must_change_password = true;
            $user->saveOrFail();

            return 'created';
        });

        $this->line($state);
        return self::SUCCESS;
    }
}
