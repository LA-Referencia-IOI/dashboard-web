<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\UserRequest;
use App\Models\PidTransferBatch;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $s = $request->query('s');
        $s = is_string($s) ? $s : '';
        $query = User::orderBy('name')->orderBy('id');
        if ($s !== '') {
            $query->where('name', 'LIKE', '%' . $s . '%');
        }

        // The gateway strips the public prefix before the request reaches Laravel.
        $users = $query->paginate(config('pagination.default'))
            ->withPath(route('users.index'));
        if ($s !== '') {
            $users->appends(['s' => $s]);
        }

        return view('dashboard.user.index', compact('users', 's'));
    }

    public function create()
    {
        return view('dashboard.user.form', ['user' => new User()]);
    }

    public function store(UserRequest $request)
    {
        User::create($request->attributesToSave());

        return redirect()->route('users.index')
            ->with(['message' => 'User created.', 'code' => 'success']);
    }

    public function edit(User $user)
    {
        return view('dashboard.user.form', ['user' => $user]);
    }

    public function update(UserRequest $request, User $user)
    {
        $data = $request->attributesToSave();
        DB::transaction(function () use ($user, $data) {
            if ((int) $data['profile'] !== UserType::Administrator) {
                $this->guardAdministratorRemoval($user);
            }
            $user->update($data);
        });

        return redirect()->route('users.index')
            ->with(['message' => 'Changes saved.', 'code' => 'success']);
    }

    public function destroy(User $user)
    {
        DB::transaction(function () use ($user) {
            $this->guardAdministratorRemoval($user);
            $user->delete();
        });

        return redirect()->route('users.index')
            ->with(['message' => 'User deleted.', 'code' => 'success']);
    }

    private function guardAdministratorRemoval(User $user): void
    {
        // Serialize concurrent removals so two requests cannot remove both admins.
        $admins = User::where('profile', UserType::Administrator)
            ->orderBy('id')->lockForUpdate()->pluck('id');

        abort_if($admins->count() === 1 && $admins->contains($user->id), 403,
            'At least one administrator must remain.');

        // The administrator rows are already locked. Read the latest state of
        // every open batch, including any prepared while waiting for that lock.
        $batches = PidTransferBatch::where('user_id', $user->id)->where('open', true)
            ->lockForUpdate()->get(['arks', 'receipts']);
        foreach ($batches as $batch) {
            if (!$batch->complete()) {
                throw ValidationException::withMessages([
                    'pid_batch' => 'This administrator has pending PID transfers. Ask them to finish or close each batch first.',
                ]);
            }
        }
    }
}
