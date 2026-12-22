<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Authority;
use App\Models\PidTransferBatch;
use App\Models\User;
use App\Services\AdminAuthorityApi;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PidTransferController extends Controller
{
    public function index(Request $request, Authority $authority, AdminAuthorityApi $api)
    {
        $batch = PidTransferBatch::current($request->user()->id, $authority->id);
        $page = max(1, (int) $request->query('page', 1));
        $ownership = null;
        $targets = collect();
        // Confirmed PIDs disappear from the source inventory. Resume from the saved list.
        if (!$batch) {
            try {
                $ownership = $api->pids($authority->id, $page);
            } catch (ConnectionException | RuntimeException $error) {
                // Render the unavailable state without exposing upstream details.
            }
            $targets = Authority::where('id', '!=', $authority->id)->where('status', 'active')->orderBy('name')->get();
        }

        return response()->view('dashboard.authority.pids', compact('authority', 'batch', 'page', 'ownership', 'targets'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function prepare(Request $request, Authority $authority)
    {
        $data = $request->validate([
            'target_authority_id' => ['nullable', 'uuid', 'required_without:external_target_authority_id'],
            'external_target_authority_id' => ['nullable', 'uuid', 'required_without:target_authority_id'],
            'arks' => ['required', 'array', 'min:1', 'max:50'],
            'arks.*' => ['required', 'string', 'max:255', 'regex:/\Aark:\/?[^\/\s]+\/\S+\z/u'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        if (!empty($data['target_authority_id']) && !empty($data['external_target_authority_id'])) {
            throw ValidationException::withMessages(['external_target_authority_id' => 'Choose only one destination.']);
        }
        $target = strtolower($data['target_authority_id'] ?? $data['external_target_authority_id']);
        if ($target === strtolower($authority->id)) {
            throw ValidationException::withMessages(['target_authority_id' => 'Choose a different destination authority.']);
        }
        $arks = preg_replace('~^ark:/~', 'ark:', array_values($data['arks']));
        if (count($arks) !== count(array_unique($arks))) {
            throw ValidationException::withMessages(['arks' => 'Select each PID only once.']);
        }

        $admin = $request->user()->id;
        try {
            DB::transaction(function () use ($admin, $authority, $target, $data, $arks) {
                // A removal can win after middleware authorizes this request.
                // Recheck the locked account before creating work only it can resume.
                $owner = User::whereKey($admin)->lockForUpdate()->first();
                abort_unless($owner && $owner->can('administer-dashboard'), 403);
                PidTransferBatch::create([
                    'user_id' => $admin, 'source_authority_id' => $authority->id, 'target_authority_id' => $target,
                    'reason' => $data['reason'], 'arks' => $arks, 'receipts' => [], 'token' => (string) Str::uuid(),
                ]);
            });
        } catch (QueryException $error) {
            // Two tabs may prepare concurrently. Keep the existing selection intact.
            if (!PidTransferBatch::current($admin, $authority->id)) {
                throw $error;
            }
            return redirect()->route('authorities.pids', $authority)->withErrors(['arks' => 'Review the existing batch first.']);
        }
        return redirect()->route('authorities.pids', $authority);
    }

    public function step(Request $request, Authority $authority, AdminAuthorityApi $api)
    {
        $data = $request->validate(['token' => ['required', 'uuid']]);
        $batch = PidTransferBatch::current($request->user()->id, $authority->id);
        abort_unless($batch, 409);
        return response()->json($batch->transferNext($data['token'], $api));
    }

    public function close(Request $request, Authority $authority)
    {
        $data = $request->validate(['token' => ['required', 'uuid'], 'confirm' => ['accepted']]);
        $batch = PidTransferBatch::current($request->user()->id, $authority->id);
        abort_unless($batch, 409);
        $batch->close($data['token']);
        return redirect()->route('authorities.pids', $authority);
    }
}
