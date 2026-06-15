<?php

namespace JonHassall\HasUploadedFile;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use function abort;
use function now;
use function request;
use function response;

trait HasUploadedFile
{
    abstract protected function filePath(): Attribute;

    abstract protected function storageDiskName(): Attribute;

    protected function deleteUploadedFileOnSoftDelete(): bool
    {
        return false;
    }

    public static function bootHasUploadedFile(): void
    {
        static::deleted(function ($model): void {
            if (method_exists($model, 'isForceDeleting')
                && !$model->isForceDeleting()
                && !$model->deleteUploadedFileOnSoftDelete()) {
                return;
            }

            $model->deleteUploadedFile();
        });
    }

    protected function initializeHasUploadedFile(): void
    {
        $this->casts = array_merge($this->casts, [
            'uploaded_at' => 'datetime',
            'file_size' => 'integer',
        ]);
    }

    public function deleteUploadedFile(): bool
    {
        if (!$this->uploaded_at) {
            return true;
        }

        $disk = $this->uploadedFileDisk();
        if (!$disk->exists($this->file_path)) {
            return true;
        }

        return $disk->delete($this->file_path);
    }

    public function scopeUploaded(Builder $query): Builder
    {
        return $query->whereNotNull('uploaded_at');
    }

    public function scopeNotUploaded(Builder $query): Builder
    {
        return $query->whereNull('uploaded_at');
    }

    public function markAsUploaded(bool $saveModel = false): bool
    {
        $this->uploaded_at = now();

        if ($saveModel) {
            $this->save();
        }

        return true;
    }

    public function markAsNotUploaded(bool $saveModel = false): bool
    {
        $this->uploaded_at = null;

        if ($saveModel) {
            $this->save();
        }

        return true;
    }

    protected function isUploaded(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->uploaded_at !== null,
        );
    }

    public function getFileUrl(): ?string
    {
        if (!$this->uploaded_at) {
            return null;
        }

        return $this->uploadedFileDisk()->url($this->file_path);
    }

    public function fileExists(bool $checkDisk = false): bool
    {
        if (!$checkDisk) {
            return $this->is_uploaded;
        }

        return $this->uploadedFileDisk()->exists($this->file_path);
    }

    public function isFileOnLocalStorage(): bool
    {
        return Storage::disk($this->storage_disk_name)->getAdapter() instanceof LocalFilesystemAdapter;
    }

    public function getFileSize(bool $saveModel = false): ?int
    {
        if (!$this->uploaded_at) {
            return null;
        }

        $fileSize = $this->file_size;
        if ($fileSize) {
            return $fileSize;
        }

        $disk = $this->uploadedFileDisk();
        $filePath = $this->file_path;

        if (!$disk->exists($filePath)) {
            $this->file_size = null;
            return null;
        }

        $fileSize = $disk->size($filePath);
        $this->file_size = $fileSize;

        if ($saveModel) {
            $this->save();
        }

        return $fileSize;
    }

    public static function addUploadedFileColumns(Blueprint $table): void
    {
        if (!Schema::hasColumn($table->getTable(), 'uploaded_at')) {
            $table->timestamp('uploaded_at')->nullable();
        }

        if (!Schema::hasColumn($table->getTable(), 'file_size')) {
            $table->unsignedBigInteger('file_size')->nullable();
        }
    }

    public static function removeUploadedFileColumns(Blueprint $table): void
    {
        $table->dropColumn(['uploaded_at', 'file_size']);
    }

    public function downloadFile(?string $filename = null, ?string $mimeType = null): mixed
    {
        if (!$this->uploaded_at) {
            abort(404, 'File not uploaded');
        }

        return $this->uploadedFileDisk()->download(
            $this->file_path,
            $filename,
            $mimeType ? ['Content-Type' => $mimeType] : []
        );
    }

    public function streamDownload(?string $filename = null, ?string $mimeType = null): StreamedResponse
    {
        if (!$this->uploaded_at) {
            abort(404, 'File not uploaded');
        }

        $disk = $this->uploadedFileDisk();
        $resolvedMimeType = $mimeType ?: $disk->mimeType($this->file_path);

        return response()->streamDownload(function () use ($disk): void {
            $stream = $disk->readStream($this->file_path);
            if ($stream === false) {
                abort(404, 'Unable to read file stream');
            }

            try {
                while (!feof($stream) && !connection_aborted()) {
                    echo fread($stream, 65536);
                    flush();
                }
            } finally {
                fclose($stream);
            }
        }, $filename, [
            'Content-Type' => $resolvedMimeType,
        ]);
    }

    public function viewFile(?string $filename = null, ?string $mimeType = null): StreamedResponse
    {
        if (!$this->uploaded_at) {
            abort(404, 'File not uploaded');
        }

        $disk = $this->uploadedFileDisk();
        $stream = $disk->readStream($this->file_path);
        if ($stream === false) {
            abort(404, 'Unable to read file stream');
        }

        $resolvedMimeType = $mimeType ?: $disk->mimeType($this->file_path);

        return response()->stream(
            function () use ($stream): void {
                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            },
            200,
            [
                'Content-Type' => $resolvedMimeType,
                'Content-Disposition' => 'inline' . ($filename ? '; filename="' . $filename . '"' : ''),
            ]
        );
    }

    public function streamWithRanges(?string $filename = null, ?string $mimeType = null): BinaryFileResponse|StreamedResponse
    {
        if (!$this->uploaded_at) {
            abort(404, 'File not uploaded');
        }

        $disk = $this->uploadedFileDisk();
        if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return response()->file($disk->path($this->file_path), [
                'Content-Type' => $mimeType ?: $disk->mimeType($this->file_path),
                'Content-Disposition' => $filename
                    ? 'attachment; filename="' . $filename . '"'
                    : 'inline',
            ]);
        }

        $fileSize = $this->getFileSize() ?? 0;
        $resolvedMimeType = $mimeType ?: $disk->mimeType($this->file_path);
        $headers = [
            'Content-Type' => $resolvedMimeType,
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => $filename
                ? 'attachment; filename="' . $filename . '"'
                : 'inline',
        ];

        $range = request()->header('Range');
        if ($range && preg_match('/bytes=(\d+)-(\d*)/', $range, $matches)) {
            $start = (int) $matches[1];
            $end = $matches[2] !== '' ? (int) $matches[2] : max(0, $fileSize - 1);
            $length = max(0, $end - $start + 1);

            return response()->stream(function () use ($disk, $start, $length): void {
                $stream = $disk->readStream($this->file_path);
                if ($stream === false) {
                    abort(404, 'Unable to read file stream');
                }

                $meta = stream_get_meta_data($stream);
                if (!($meta['seekable'] ?? false)) {
                    try {
                        while (!feof($stream) && !connection_aborted()) {
                            echo fread($stream, 65536);
                            flush();
                        }
                    } finally {
                        fclose($stream);
                    }

                    return;
                }

                try {
                    fseek($stream, $start);
                    $remaining = $length;

                    while ($remaining > 0 && !feof($stream) && !connection_aborted()) {
                        $chunkSize = min(65536, $remaining);
                        echo fread($stream, $chunkSize);
                        $remaining -= $chunkSize;
                        flush();
                    }
                } finally {
                    fclose($stream);
                }
            }, 206, $headers + [
                'Content-Range' => 'bytes ' . $start . '-' . $end . '/' . $fileSize,
                'Content-Length' => $length,
            ]);
        }

        return response()->stream(function () use ($disk): void {
            $stream = $disk->readStream($this->file_path);
            if ($stream === false) {
                abort(404, 'Unable to read file stream');
            }

            try {
                while (!feof($stream) && !connection_aborted()) {
                    echo fread($stream, 65536);
                    flush();
                }
            } finally {
                fclose($stream);
            }
        }, 200, $headers + [
            'Content-Length' => $fileSize,
        ]);
    }

    public function getFileResponse(?string $filename = null, ?string $mimeType = null): mixed
    {
        if (!$this->uploaded_at) {
            abort(404, 'File not uploaded');
        }

        return $this->uploadedFileDisk()->response(
            $this->file_path,
            $filename,
            [
                'Content-Type' => $mimeType ?: $this->uploadedFileDisk()->mimeType($this->file_path),
            ]
        );
    }

    public function moveFileToDisk(string $targetDiskName, ?callable $beforeDelete = null): bool
    {
        if (!$this->uploaded_at) {
            return false;
        }

        $sourceDisk = $this->uploadedFileDisk();
        $targetDisk = Storage::disk($targetDiskName);
        $filePath = $this->file_path;

        if (!$sourceDisk->exists($filePath)) {
            return false;
        }

        $readStream = $sourceDisk->readStream($filePath);
        if ($readStream === false) {
            return false;
        }

        try {
            $targetDisk->writeStream($filePath, $readStream);
        } finally {
            fclose($readStream);
        }

        if (!$targetDisk->exists($filePath)) {
            return false;
        }

        if ($beforeDelete) {
            $beforeDelete($this, $targetDiskName);
        }

        return $sourceDisk->delete($filePath);
    }

    protected function uploadedFileDisk(): mixed
    {
        return Storage::disk($this->storage_disk_name);
    }
}