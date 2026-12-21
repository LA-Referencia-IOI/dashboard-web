<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Naan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NaanController extends Controller
{
    public function index()
    {
        $naans = Naan::all();
        return view('dashboard.naan.index', compact('naans'));
    }

    public function create()
    {
        return view('dashboard.naan.create');
    }

    public function store(Request $request)
    {
        $request->validate([
            'naan' => 'required|string|unique:naans,naan',
            'organization_name' => 'required|string',
            'organization_acronym' => 'nullable|string',
            'target_url_template' => 'nullable|string',
            'contact_name' => 'nullable|string',
            'contact_email' => 'nullable|email',
            'status' => 'nullable|string',
            'registered_at' => 'nullable|date',
        ]);

        Naan::create($request->all());

        return redirect()->route('naans.index')->with('success', 'NAAN created successfully.');
    }

    public function edit(Naan $naan)
    {
        $linked = $naan->authorities()->exists();
        return view('dashboard.naan.edit', compact('naan', 'linked'));
    }

    public function update(Request $request, Naan $naan)
    {
        $data = $request->validate([
            'naan' => 'required|string|unique:naans,naan,' . $naan->id,
            'organization_name' => 'required|string',
            'organization_acronym' => 'nullable|string',
            'target_url_template' => 'nullable|string',
            'contact_name' => 'nullable|string',
            'contact_email' => 'nullable|email',
            'status' => 'nullable|string',
            'registered_at' => 'nullable|date',
        ]);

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
        $naan->delete();
        return redirect()->route('naans.index')->with('success', 'NAAN deleted successfully.');
    }
}
