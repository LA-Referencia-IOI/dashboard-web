<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\NaanRequest;
use App\Models\Naan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NaanController extends Controller
{
    public function index()
    {
        $naans = Naan::withExists('authorities')->get();
        return view('dashboard.naan.index', compact('naans'));
    }

    public function create()
    {
        return view('dashboard.naan.form', ['naan' => new Naan(), 'linked' => false]);
    }

    public function store(NaanRequest $request)
    {
        Naan::create($request->validated());

        return redirect()->route('naans.index')->with('success', 'NAAN created successfully.');
    }

    public function edit(Naan $naan)
    {
        $linked = $naan->authorities()->exists();
        return view('dashboard.naan.form', compact('naan', 'linked'));
    }

    public function update(NaanRequest $request, Naan $naan)
    {
        $data = $request->validated();

        DB::transaction(function () use ($naan, $data) {
            $current = Naan::lockForUpdate()->findOrFail($naan->id);
            if ($data['naan'] !== $current->naan && $current->authorities()->exists()) {
                throw ValidationException::withMessages([
                    'naan' => 'The number cannot change while this NAAN is linked to an authority.',
                ]);
            }
            $current->update($data);
        });

        return redirect()->route('naans.index')->with('success', 'NAAN updated successfully.');
    }

    public function destroy(Naan $naan)
    {
        DB::transaction(function () use ($naan) {
            // The assignment and edit paths lock this same row. Recheck the
            // link here because the list may predate a new authorization.
            $current = Naan::lockForUpdate()->findOrFail($naan->id);
            if ($current->authorities()->exists()) {
                throw ValidationException::withMessages([
                    'naan' => "NAAN {$current->naan} cannot be deleted while linked to an authority.",
                ])->redirectTo(route('naans.index'));
            }
            $current->delete();
        });

        return redirect()->route('naans.index')->with('success', 'NAAN deleted successfully.');
    }
}
