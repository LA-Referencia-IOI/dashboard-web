<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\SettingType;
use App\Enums\StatusType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\SettingRequest;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class SettingController extends Controller
{
    public function index(): View
    {
        return view('dashboard.setting.index', ['user' => Auth::user()]);
    }

    public function update(SettingRequest $request, User $user): RedirectResponse
    {
        $user->update($request->attributesToSave());

        return redirect()->route('settings.index')
            ->with(['message' => 'Changes saved.', 'code' => 'success']);
    }

    public function changeMenu(): JsonResponse
    {
        $user = Auth::user();
        $name = SettingType::CollapseSidebar;
        $next = $user->settings($name) ? StatusType::Disabled : StatusType::Activated;

        Setting::updateOrCreate(['user_id' => $user->id, 'name' => $name], ['value' => $next]);

        return response()->json(['message' => 'Menu settings saved.']);
    }
}
