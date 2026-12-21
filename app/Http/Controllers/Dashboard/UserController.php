<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\UserRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    private $viewPath = 'dashboard.user.';

    public function index(Request $request)
    {
        $total = User::count();
        $s = isset($request['s']) ? $request['s'] : null;
        if ($s) {
            $users = User::where('name', 'LIKE', '%' . $s . '%')
                ->orderBy('name')
                ->paginate(config('pagination.default'));
        } else {
            $users = User::orderBy('name')->paginate(config('pagination.default'));
        }
        return view($this->viewPath . 'index', compact('users', 'total', 's'));
    }

    public function create()
    {
        return view($this->viewPath . 'create');
    }

    public function store(UserRequest $request)
    {
        User::create($request->attributesToSave());

        return redirect()->route('users.index')
            ->with(['message' => 'User created.', 'code' => 'success']);
    }

    public function edit(User $user)
    {
        return view($this->viewPath . 'edit', ['user' => $user]);
    }

    public function update(UserRequest $request, User $user)
    {
        $data = $request->attributesToSave();
        DB::transaction(function () use ($user, $data) {
            if ((int) $data['profile'] !== UserType::Administrator) {
                $this->guardLastAdministrator($user);
            }
            $user->update($data);
        });

        return redirect()->route('users.index')
            ->with(['message' => 'Changes saved.', 'code' => 'success']);
    }

    public function destroy(User $user)
    {
        DB::transaction(function () use ($user) {
            $this->guardLastAdministrator($user);
            $user->delete();
        });

        return redirect()->route('users.index')
            ->with(['message' => 'User deleted.', 'code' => 'success']);
    }

    private function guardLastAdministrator(User $user): void
    {
        // Serialize concurrent removals so two requests cannot remove both admins.
        $admins = User::where('profile', UserType::Administrator)
            ->orderBy('id')->lockForUpdate()->pluck('id');

        abort_if($admins->count() === 1 && $admins->contains($user->id), 403,
            'At least one administrator must remain.');
    }
}
