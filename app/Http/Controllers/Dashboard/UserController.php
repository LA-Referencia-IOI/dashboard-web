<?php

namespace App\Http\Controllers\Dashboard;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\User;

use App\Http\Requests\Dashboard\UserRequest;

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
        }else{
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
        $request['password'] = bcrypt($request['password']);

        $user = User::create($request->all());

        if ($user) {
            return redirect()
                ->route('users.index')
                ->with(['message' => 'User created.', 'code' => 'success']);
        } else {
            return redirect()
                ->route('users.create')
                ->with(['message' => 'Could not create the user. Please try again.', 'code' => 'danger']);
        }
    }

    public function edit(User $user)
    {
        return view($this->viewPath . 'edit', ['user' => $user]);
    }

    public function update(UserRequest $request, User $user)
    {
        $data = [];

        $data = $request->all();

        if (!empty($request['password'])) {
            $request['password'] = bcrypt($request['password']);
            $data = $request->all();
        } else {
            $data = $request->except(['password', 'password_confirmation']);
        }

        $user->fill($data)->update();

        if ($user) {
            return redirect()
                ->route('users.index')
                ->with(['message' => 'Changes saved.', 'code' => 'success']);
        } else {
            return redirect()
                ->route('users.create')
                ->with(['message' => 'Could not save your changes. Please try again.', 'code' => 'danger']);
        }
    }

    public function destroy(User $user)
    {

        $user->delete();

        if ($user) {
            return redirect()
                ->route('users.index')
                ->with(['message' => 'User deleted.', 'code' => 'success']);
        } else {
            return redirect()
                ->route('users.index')
                ->with(['message' => 'Could not delete the user. Please try again.', 'code' => 'danger']);
        }
    }

}
