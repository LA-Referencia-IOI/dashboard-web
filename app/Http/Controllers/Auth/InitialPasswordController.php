<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class InitialPasswordController extends Controller
{
    public function edit(Request $request)
    {
        abort_unless($request->user()->must_change_password, 403);
        return view('auth.initial-password');
    }

    public function update(Request $request)
    {
        $user = $request->user();
        abort_unless($user->must_change_password, 403);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'confirmed', 'min:6', 'different:current_password'],
        ]);
        // A second tab must not overwrite an already completed rotation.
        $hash = Hash::make($data['password']);
        $changed = User::whereKey($user->id)
            ->where('must_change_password', true)
            ->where('password', $user->getAuthPassword())
            ->update(['password' => $hash, 'must_change_password' => false, 'remember_token' => Str::random(60)]);
        abort_unless($changed === 1, 409);

        $user->refresh();
        $request->session()->regenerate();
        $request->session()->forget(['url.intended', 'initial_login']);
        return redirect()->route('home.index');
    }
}
