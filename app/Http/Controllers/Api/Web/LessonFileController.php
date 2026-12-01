<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Api\ApiController;
use App\Support\LessonFileStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Uploads the file of a document / video / image lesson, and serves it through a signed link. */
class LessonFileController extends ApiController
{
    /** Staff-only route. Returns a signed link to open now; the lesson stores the stable link (CourseService normalizes it). */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:51200', 'mimes:pdf,doc,docx,txt,ppt,pptx,mp4,webm,mov,png,jpg,jpeg,gif,webp'],
        ]);
        $file = $request->file('file');
        $url = LessonFileStore::save($file);

        return $this->ok(['url' => LessonFileStore::sign($url), 'name' => $file->getClientOriginalName(), 'size' => $file->getSize()]);
    }

    /** Opened through the signed link (see routes); ranges are supported so videos can seek. */
    public function show(string $name)
    {
        [$disk, $path] = LessonFileStore::locate($name) ?? abort(404, 'File not found.');

        return response()->file(Storage::disk($disk)->path($path), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
