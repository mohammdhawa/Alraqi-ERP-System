<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\HR\Exceptions\PaperException;
use App\Modules\HR\Models\Employee;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The files of the employee file, on the record or waiting: the private disk,
 * a name the server chose, never a URL. It decides nothing about who.
 *
 * A FILE IS NOT IN THE TRANSACTION (as `AttachmentStore`): whoever stores one
 * and then fails deletes it, and one is deleted only once its row is saved.
 */
class PaperFiles
{
    public const DISK = 'local';

    /**
     * @return array{file_path: string, original_name: string, mime_type: string, size_bytes: int} the columns of either table
     *
     * @throws PaperException it could not be written: nothing else may then change
     */
    public function store(UploadedFile $file, Employee $employee): array
    {
        $extension = strtolower($file->extension() ?: $file->getClientOriginalExtension() ?: 'bin');
        $path = $file->storeAs('employee-documents/'.$employee->getKey(), Str::uuid().'.'.$extension, self::DISK);

        // The disk answers false when it cannot write, and does not throw.
        if ($path === false || $path === '') {
            throw new PaperException('تعذّر حفظ الملف. حاول مرة أخرى.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return [
            'file_path'     => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime_type'     => (string) $file->getMimeType(),
            'size_bytes'    => (int) $file->getSize(),
        ];
    }

    public function delete(?string ...$paths): void
    {
        $paths = array_values(array_filter($paths));

        if ($paths !== []) {
            Storage::disk(self::DISK)->delete($paths);
        }
    }

    /** Inline and never cached; 404 when the file is gone. */
    public function stream(?string $path, ?string $mimeType): StreamedResponse
    {
        abort_if($path === null || ! Storage::disk(self::DISK)->exists($path), 404);

        return Storage::disk(self::DISK)->response($path, headers: [
            'Content-Type'        => $mimeType,
            'Content-Disposition' => 'inline',
            'Cache-Control'       => 'private, no-store',
        ]);
    }
}
