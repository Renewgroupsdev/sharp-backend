<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Exceptions\MobileApiException;
use App\Support\MobileUploadStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Shared upload: send the file here first, then pass the returned id when saving the thing it belongs to. */
class UploadController extends MobileAppController
{
    public function store(Request $request): JsonResponse
    {
        return $this->write(function () use ($request) {
            $type = (string) $request->input('type', '');
            $limits = MobileUploadStore::TYPES[$type] ?? null;
            if ($limits === null) {
                throw MobileApiException::invalid('type', 'Type must be image, video or document.');
            }

            $this->validate($request, [
                'type' => ['required', 'in:image,video,document'],
                'file' => ['required', 'file', 'mimes:'.$limits['ext'], 'max:'.$limits['max_kb']],
            ], [
                'file.max' => "A {$type} must be ".round($limits['max_kb'] / 1024).' MB or smaller.',
                'file.mimes' => "A {$type} must be one of: ".str_replace(',', ', ', $limits['ext']).'.',
            ]);

            $saved = MobileUploadStore::save($this->actor($request), $request->file('file'), $type);

            return $this->created($saved, 'Uploaded.');
        });
    }

    /** Opens an uploaded file through its signed link (public route, no token). */
    public function show(string $owner, string $name): StreamedResponse
    {
        $path = MobileUploadStore::path((int) $owner, $name);
        abort_if($path === null, 404, 'File not found.');

        return Storage::disk('local')->response($path);
    }
}
