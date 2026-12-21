<?php

namespace App\Http\Controllers\Dashboard;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Repositories\ImageRepository;
use App\Models\File;
use Illuminate\Support\Facades\Auth;
use Storage;

class ImageController extends Controller
{
    protected $imageRep;

    public function __construct(ImageRepository $image)
    {
        $this->imageRep = $image;
    }

    public function upload(Request $request)
    {
        if (Auth::user()->id != $request['userId']) {
            return redirect()
                ->back()
                ->with(['message' => 'You do not have permission to change this picture.', 'code' => 'danger']);
        }

        $image = $this->imageRep->saveOrUpdate($request);

        if ($image['status']) {
            return redirect()
                ->back()
                ->with(['message' => $image['message'], 'code' => $image['code']]);
        } else {
            return redirect()
                ->back()
                ->with(['message' => $image['message'], 'code' => $image['code']]);
        }
    }

    public function destroy(File $file, Request $request)
    {
        $class = 'App\\Models\\' . $request['model'];
        $model = new $class();
        $objClass = $model::find($request['id']);

        if (
            !$objClass
                ->files()
                ->where('files.id', '=', $file->id)
                ->first()
        ) {
            return redirect()
                ->back()
                ->with(['message' => 'You do not have permission to delete this picture.', 'code' => 'danger']);
        }

        $file->delete();

        if ($file) {
            Storage::delete($file->path . $file->name);

            return redirect()
                ->back()
                ->with(['message' => 'Profile picture deleted.', 'code' => 'success']);
        } else {
            return redirect()
                ->back()
                ->with(['message' => 'Could not delete the picture. Please try again.', 'code' => 'danger']);
        }
    }
}
