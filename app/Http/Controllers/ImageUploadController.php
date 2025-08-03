<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ImageUploadController extends Controller
{
    public function upload(Request $request)
    {
        if ($request->hasFile('file')) {
            $path = $request->file('file')->store('public/editor-images');

            // Make sure this returns a full URL
            $url = asset(Storage::url($path));

            return response()->json(['location' => $url]);
        }

        return response()->json(['error' => 'No image uploaded.'], 422);
    }

}
