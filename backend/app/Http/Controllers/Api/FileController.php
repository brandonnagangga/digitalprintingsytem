<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\File;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class FileController extends Controller
{
    /**
     * Handle secure file uploads for print jobs.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'file' => 'required|file|max:51200', // 50MB
            'user_id' => 'nullable|exists:users,id',
        ]);

        /** @var UploadedFile $uploaded */
        $uploaded = $validated['file'];

        $allowedExtensions = [
            'pdf', 'doc', 'docx', 'ppt', 'pptx', 'png', 'jpg', 'jpeg'
        ];

        $extension = strtolower($uploaded->getClientOriginalExtension());

        if (! in_array($extension, $allowedExtensions, true)) {
            return response()->json([
                'message' => 'Unsupported file type. Allowed types: '.implode(', ', $allowedExtensions),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $disk = config('filesystems.default');
        $timestamp = now()->format('Y/m/d');
        $uuid = (string) Str::uuid();
        $safeName = $uuid.'.'.$extension;
        $relativePath = "secure-uploads/{$timestamp}";

        $storedPath = $uploaded->storeAs($relativePath, $safeName, $disk);

        $fileRecord = File::create([
            'user_id' => Arr::get($validated, 'user_id', $request->user()?->id),
            'filename' => $uploaded->getClientOriginalName(),
            'storage_path' => $storedPath,
            'file_size' => $uploaded->getSize(),
            'pages' => null,
            'mime_type' => $uploaded->getClientMimeType(),
            'uploaded_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        AuditLog::create([
            'user_id' => $fileRecord->user_id,
            'action' => 'file_uploaded',
            'meta' => [
                'file_id' => $fileRecord->id,
                'filename' => $fileRecord->filename,
                'size' => $fileRecord->file_size,
            ],
            'created_at' => now(),
        ]);

        return response()->json([
            'file' => $fileRecord,
            'url' => Storage::disk($disk)->temporaryUrl($storedPath, now()->addMinutes(5)),
        ], Response::HTTP_CREATED);
    }
}
