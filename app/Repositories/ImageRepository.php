<?php

namespace App\Repositories;

use App\Models\File;
use Exception;
use Validator;
use Storage;
use DB;

class ImageRepository
{
    public function saveOrUpdate($request)
    {
        $class = 'App\\Models\\' . $request['model'];
        $model = new $class();

        try {
            DB::beginTransaction();

            $validator = Validator::make($request->all(), [
                'file' =>
                    'required|mimes:' .
                    config('seed.profile_pic_mimes') .
                    '|max:' .
                    config('seed.profile_pic_max_size'),
            ]);

            if ($validator->fails()) {
                throw new Exception($validator->errors()->first('file'));
            }

            $objClass = $model::find($request['id']);

            $highlight = isset($request['highlight']) && $request['highlight'] == 1 ? 1 : 0;

            $file = $objClass
                ->files()
                ->where('highlight', '=', $highlight)
                ->get()
                ->first();

            if ($file) {
                if (!Storage::delete($file->path . $file->name)) {
                    throw new Exception('Could not remove the previous picture from storage.');
                }

                $objClass->files()->detach($file);
                $file->delete();
            }

            $name = uniqid(date('HisYmd'));
            $extension = $request->file('file')->extension();
            $nameFile = "{$name}.{$extension}";

            $file = File::create([
                'type' => $request->file('file')->getMimeType(),
                'name' => $nameFile,
                'extension' => $request->file('file')->getClientOriginalExtension(),
                'size' => $request->file('file')->getSize(),
                'path' => '/',
                'highlight' => $highlight,
            ]);

            $objClass->files()->attach($file);

            DB::commit();

            $upload = $request->file('file')->storeAs('/public' . '/', $nameFile);

            if ($upload) {
                return [
                    'status' => true,
                    'id' => $request['id'],
                    'message' => 'Profile picture uploaded.',
                    'code' => 'success',
                ];
            } else {
                throw new Exception('Could not upload the picture. Please try again.');
            }
        } catch (Exception $e) {
            DB::rollBack();
            return [
                'status' => false,
                'message' => 'Could not upload the picture. Please try again.',
                'exception' => $e->getMessage(),
                'code' => 'danger',
                'id' => $request['id'],
            ];
        }
    }
}
