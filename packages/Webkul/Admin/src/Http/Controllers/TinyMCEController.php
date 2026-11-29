<?php

namespace Webkul\Admin\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Webkul\Core\Traits\Sanitizer;

class TinyMCEController extends Controller
{
    use Sanitizer;

    /**
     * Storage folder path.
     */
    private string $storagePath = 'tinymce';

    /**
     * Allowed file extensions for editor uploads (images only).
     */
    private array $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];

    /**
     * Upload file from tinymce.
     */
    public function upload(): JsonResponse
    {
        $media = $this->storeMedia();

        if (! empty($media)) {
            return response()->json([
                'location' => $media['file_url'],
            ]);
        }

        return response()->json([]);
    }

    /**
     * Store media.
     */
    public function storeMedia(): array
    {
        if (! request()->hasFile('file')) {
            return [];
        }

        $file = request()->file('file');

        if (! $file instanceof UploadedFile) {
            return [];
        }

        $extension = strtolower($file->getClientOriginalExtension());

        /**
         * Reject anything that is not an allowed image before writing to the
         * public disk: the client extension must be in the allowlist and the
         * real content (MIME detected from the file bytes) must match it too.
         */
        if (! in_array($extension, $this->allowedExtensions, true)) {
            abort(422, trans('validation.mimes', [
                'attribute' => 'file',
                'values' => implode(', ', $this->allowedExtensions),
            ]));
        }

        Validator::make(['file' => $file], [
            'file' => ['required', 'file', 'mimes:'.implode(',', $this->allowedExtensions)],
        ])->validate();

        $filename = md5($file->getClientOriginalName().time()).'.'.$extension;

        $path = $file->storeAs($this->storagePath, $filename);

        $this->sanitizeSVG($path, $file);

        return [
            'file' => $path,
            'file_name' => $file->getClientOriginalName(),
            'file_url' => Storage::url($path),
        ];
    }
}
