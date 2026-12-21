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
        // Profile pictures always belong to the authenticated user.
        $user = $request->user();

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

            $highlight = isset($request['highlight']) && $request['highlight'] == 1 ? 1 : 0;

            $file = $user
                ->files()
                ->where('highlight', '=', $highlight)
                ->get()
                ->first();

            if ($file) {
                if (!Storage::delete($file->path . $file->name)) {
                    throw new Exception('Could not remove the previous picture from storage.');
                }

                $user->files()->detach($file);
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

            $user->files()->attach($file);

            DB::commit();

            $upload = $request->file('file')->storeAs('/public' . '/', $nameFile);

            if ($upload) {
                return [
                    'status' => true,
                    'id' => $user->id,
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
                'id' => $user->id,
            ];
        }
    }
}
