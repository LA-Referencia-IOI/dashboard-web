<?php

namespace App\Http\Controllers\Dashboard;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Repositories\ImageRepository;
use App\Models\File;
use Illuminate\Support\Facades\Storage;

class ImageController extends Controller
{
    protected $imageRep;

    public function __construct(ImageRepository $image)
    {
        $this->imageRep = $image;
    }

    public function upload(Request $request, $id)
    {
        abort_unless((string) $request->user()->id === $id, 403);
        $image = $this->imageRep->saveOrUpdate($request);

        return redirect()->back()->with(['message' => $image['message'], 'code' => $image['code']]);
    }

    public function destroy(File $file, Request $request)
    {
        abort_unless($request->user()->files()->whereKey($file->id)->exists(), 403);
        $file->delete();
        Storage::delete($file->path . $file->name);

        return redirect()->back()->with(['message' => 'Profile picture deleted.', 'code' => 'success']);
    }
}
